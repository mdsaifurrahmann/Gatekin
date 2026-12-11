use anyhow::Result;
use gatekin_client::{AgentEvent, ApiError, Client, NewRequest, SoftwareItem, SyncReport};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError};
use std::time::{Duration, Instant};

use crate::monitor::app_name;
use crate::state::Shared;

const EVENT_BATCH: usize = 500;
const MAX_BACKOFF: Duration = Duration::from_secs(300);
const INVENTORY_SCAN: Duration = Duration::from_secs(15 * 60);
const INVENTORY_RESEND: Duration = Duration::from_secs(24 * 3600);

pub struct Syncer {
    shared: Arc<Shared>,
    client: Client,
    failures: u32,
    inventory_scanned: Option<Instant>,
}

impl Syncer {
    pub fn new(shared: Arc<Shared>) -> Result<Self> {
        let client = Client::from_config(shared.config.clone())?;
        Ok(Syncer {
            shared,
            client,
            failures: 0,
            inventory_scanned: None,
        })
    }

    pub fn run(mut self, wake: Receiver<()>, stop: &AtomicBool) {
        while !stop.load(Ordering::Relaxed) {
            let wait = match self.sync_once() {
                Ok(interval) => {
                    self.failures = 0;
                    interval
                }
                Err(e) => {
                    self.failures += 1;
                    let wait = Duration::from_secs(5u64.saturating_mul(1 << self.failures.min(6)))
                        .min(MAX_BACKOFF);
                    tracing::warn!("sync failed, retrying in {}s: {e:#}", wait.as_secs());
                    wait
                }
            };
            match wake.recv_timeout(wait) {
                Ok(()) => {
                    std::thread::sleep(Duration::from_millis(250));
                    while wake.try_recv().is_ok() {}
                }
                Err(RecvTimeoutError::Timeout) => {}
                Err(RecvTimeoutError::Disconnected) => break,
            }
        }
    }

    pub fn sync_once(&mut self) -> Result<Duration> {
        self.send_requests()?;
        self.flush_events()?;

        let report = {
            let active = self.shared.active();
            let info = gatekin_platform::system_info();
            SyncReport {
                hostname: Some(info.hostname),
                os_version: info.os_version,
                agent_version: env!("CARGO_PKG_VERSION").into(),
                mode: Some(active.policy.mode.as_str().into()),
                policy_hash: active.hash.clone(),
                logged_in_user: gatekin_platform::console_user().map(|(_, name)| name),
                requests: self.shared.outbox().pending_request_ids()?,
                platform: Some(gatekin_core::release::platform()),
            }
        };
        let response = match self.client.sync(&report) {
            Err(e) if e.is_auth() => {
                tracing::error!("server no longer accepts this computer: {e}");
                return Err(e.into());
            }
            other => other?,
        };

        if let Some(bundle) = &response.policy {
            if let Err(e) = self.shared.apply_bundle(bundle) {
                tracing::error!("rejected policy from server: {e:#}");
            }
        }
        self.enforce_web();
        self.enforce_network();
        crate::wdac::enforce(&self.shared);
        self.handle_update(response.update.as_ref());
        for decision in &response.requests {
            self.shared.outbox().resolve_request(
                &decision.id,
                &decision.status,
                decision.note.as_deref(),
            )?;
            self.announce(&decision.id, &decision.status, decision.note.as_deref());
        }
        self.shared
            .outbox()
            .set_state("last_sync", &jiff::Timestamp::now().to_string())?;
        if let Err(e) = self.send_inventory() {
            tracing::warn!("inventory upload failed: {e:#}");
        }
        Ok(Duration::from_secs(response.poll_interval.clamp(2, 3600)))
    }

    /// Confirm a just-installed update, or install a newer one the server offers.
    fn handle_update(&self, offer: Option<&gatekin_client::UpdateOffer>) {
        match crate::update::confirm(
            &self.shared.outbox(),
            &self.shared.data_dir,
            env!("CARGO_PKG_VERSION"),
        ) {
            Ok(true) => {
                tracing::info!("update confirmed healthy");
                crate::update::restart_peer(true);
            }
            Ok(false) => {}
            Err(e) => tracing::error!("could not confirm the update: {e:#}"),
        }
        let Some(offer) = offer else { return };
        if crate::update::RELEASE_KEY.is_none() {
            tracing::debug!("update offered but this build has no release key");
            return;
        }
        match crate::update::apply(&self.shared, &self.client, offer) {
            Ok(crate::update::Outcome::Swapped) => {
                // Exit non-zero so launchd or the Windows service manager starts the new binary.
                let _ = self.flush_events();
                std::process::exit(75);
            }
            Ok(_) => {}
            Err(e) => tracing::error!("update failed: {e:#}"),
        }
    }

    /// Keep the hosts file and browser DoH policies in line with the policy.
    /// Runs every sync, so a hand-edited hosts file is put back within one poll.
    /// Keep the firewall's Gatekin rules in line with the policy. Rules that
    /// disappear between syncs were removed by hand and are reported as tamper.
    fn enforce_network(&self) {
        if !gatekin_platform::network_block_supported() {
            return;
        }
        let programs = self.shared.active().policy.network_block.clone();
        let outbox = self.shared.outbox();
        let applied = outbox
            .get_state("network_block")
            .ok()
            .flatten()
            .unwrap_or_default();
        let change = match gatekin_platform::apply_network_block(&programs) {
            Ok(change) => change,
            Err(e) => {
                tracing::error!("could not update firewall rules: {e:#}");
                return;
            }
        };
        let was: Vec<&str> = applied.split('\n').filter(|p| !p.is_empty()).collect();
        let restored: Vec<&String> = change
            .added
            .iter()
            .filter(|p| was.contains(&p.as_str()))
            .collect();
        if !restored.is_empty() {
            let mut event = AgentEvent::new("network.rules_restored");
            event.severity = "warning".into();
            event.data = Some(serde_json::json!({ "programs": restored }));
            if let Err(e) = outbox.push(&event) {
                tracing::error!("could not store event: {e:#}");
            }
            tracing::warn!("firewall rules were removed outside Gatekin, restored");
        }
        let mut now: Vec<String> = programs
            .iter()
            .filter_map(|p| gatekin_platform::normalize_program(p))
            .collect();
        now.sort();
        now.dedup();
        let now = now.join("\n");
        if now != applied {
            let _ = outbox.set_state("network_block", &now);
        }
    }

    fn enforce_web(&self) {
        let block = self.shared.active().policy.web.block.clone();
        let outbox = self.shared.outbox();
        let applied = outbox.get_state("web_hosts").ok().flatten();
        // With the resolver in charge, blocked names must reach it, so the hosts file stands down.
        let hosts_block: &[String] = if crate::web_dns::active(&block) {
            &[]
        } else {
            &block
        };
        let change =
            match gatekin_platform::apply_hosts(&gatekin_platform::hosts_path(), hosts_block) {
                Ok(change) => change,
                Err(e) => {
                    tracing::error!("could not update the hosts file: {e:#}");
                    return;
                }
            };
        let before = change.before.join(",");
        let after = change.after.join(",");
        if change.changed && applied.as_deref().is_some_and(|a| a != before) {
            let mut event = AgentEvent::new("web.hosts_restored");
            event.severity = "warning".into();
            event.data = Some(serde_json::json!({
                "found": change.before,
                "restored": change.after,
            }));
            if let Err(e) = outbox.push(&event) {
                tracing::error!("could not store event: {e:#}");
            }
            tracing::warn!("hosts file was edited outside Gatekin, restored");
        } else if change.changed {
            tracing::info!(domains = block.len(), "web block list applied");
        }
        if applied.as_deref() != Some(after.as_str()) {
            let _ = outbox.set_state("web_hosts", &after);
        }
        if gatekin_platform::hosts_override().is_some() {
            return;
        }
        crate::web_dns::enforce(&outbox, &block);
        let doh_off = !block.is_empty();
        if outbox.get_state("web_doh_off").ok().flatten().as_deref()
            != Some(if doh_off { "1" } else { "0" })
        {
            match gatekin_platform::set_browser_doh(doh_off) {
                Ok(()) => {
                    let _ = outbox.set_state("web_doh_off", if doh_off { "1" } else { "0" });
                }
                Err(e) => tracing::warn!("could not set browser DoH policy: {e:#}"),
            }
        }
    }

    fn send_inventory(&mut self) -> Result<()> {
        if self
            .inventory_scanned
            .is_some_and(|at| at.elapsed() < INVENTORY_SCAN)
        {
            return Ok(());
        }
        self.inventory_scanned = Some(Instant::now());

        let software: Vec<SoftwareItem> = gatekin_platform::installed_software()
            .into_iter()
            .map(|a| SoftwareItem {
                name: a.name,
                version: a.version,
                publisher: a.publisher,
                bundle_id: a.bundle_id,
                path: a.path,
            })
            .collect();
        let hardening = gatekin_platform::hardening();
        let fingerprint = format!("{}:{hardening:?}", SoftwareItem::fingerprint(&software));
        let outbox = self.shared.outbox();
        let unchanged =
            outbox.get_state("inventory_hash")?.as_deref() == Some(fingerprint.as_str());
        let recent = outbox
            .get_state("inventory_sent_at")?
            .and_then(|t| t.parse::<jiff::Timestamp>().ok())
            .is_some_and(|t| {
                jiff::Timestamp::now().duration_since(t).unsigned_abs() < INVENTORY_RESEND
            });
        if unchanged && recent {
            return Ok(());
        }

        self.client.send_inventory(&software, &hardening)?;
        outbox.set_state("inventory_hash", &fingerprint)?;
        outbox.set_state("inventory_sent_at", &jiff::Timestamp::now().to_string())?;
        tracing::info!(apps = software.len(), "inventory sent");
        Ok(())
    }

    fn send_requests(&self) -> Result<(), ApiError> {
        let queued = self
            .shared
            .outbox()
            .requests_with_status("queued")
            .unwrap_or_default();
        for request in queued {
            let decision = self.client.create_request(&NewRequest {
                uuid: &request.uuid,
                username: request.username.as_deref(),
                path: &request.path,
                sha256: &request.sha256,
                publisher: request.publisher.as_deref(),
                reason: request.reason.as_deref(),
            })?;
            let status = if decision.id == request.uuid {
                decision.status.as_str()
            } else {
                "merged"
            };
            let _ = self.shared.outbox().resolve_request(
                &request.uuid,
                status,
                decision.note.as_deref(),
            );
            if decision.id != request.uuid {
                let mut merged = request.clone();
                merged.uuid = decision.id.clone();
                merged.status = decision.status.clone();
                let _ = self.shared.outbox().track_request(&merged);
            }
            gatekin_platform::notify(
                "Request sent",
                &format!(
                    "IT will review {}. You will get a notification here.",
                    app_name(std::path::Path::new(&request.path))
                ),
                gatekin_platform::console_user(),
            );
        }
        Ok(())
    }

    fn flush_events(&self) -> Result<()> {
        loop {
            let batch = self.shared.outbox().pending(EVENT_BATCH)?;
            if batch.is_empty() {
                return Ok(());
            }
            let accepted = match self.client.send_events(&batch) {
                Ok(accepted) => accepted,
                // One event the server cannot store must not hold back every later one:
                // retry one by one and drop only the events refused on their own.
                Err(e) if e.is_invalid() => {
                    let mut accepted = Vec::new();
                    for event in &batch {
                        match self.client.send_events(std::slice::from_ref(event)) {
                            Ok(ids) => accepted.extend(ids),
                            Err(e) if e.is_invalid() => {
                                tracing::error!(kind = %event.kind, "server refused event, dropping it: {e}");
                                accepted.push(event.uuid.clone());
                            }
                            Err(e) => return Err(e.into()),
                        }
                    }
                    accepted
                }
                Err(e) => return Err(e.into()),
            };
            self.shared.outbox().ack(&accepted)?;
            if batch.len() < EVENT_BATCH {
                return Ok(());
            }
        }
    }

    fn announce(&self, id: &str, status: &str, note: Option<&str>) {
        let path = self
            .shared
            .outbox()
            .requests()
            .ok()
            .and_then(|all| all.into_iter().find(|r| r.uuid == id))
            .map(|r| r.path);
        let name = path
            .map(|p| app_name(std::path::Path::new(&p)))
            .unwrap_or_else(|| "Your request".into());
        let (title, mut body) = match status {
            "approved" => (
                "Approved by IT",
                format!("{name} is approved. You can open it now."),
            ),
            "rejected" => ("Request declined", format!("IT declined {name}.")),
            _ => return,
        };
        if let Some(note) = note.filter(|n| !n.trim().is_empty()) {
            body.push_str(&format!(" Note: {note}"));
        }
        gatekin_platform::notify(title, &body, gatekin_platform::console_user());
    }
}
