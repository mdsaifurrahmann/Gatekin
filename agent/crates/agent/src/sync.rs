use anyhow::Result;
use gatekin_client::{ApiError, Client, NewRequest, SyncReport};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError};
use std::time::Duration;

use crate::monitor::app_name;
use crate::state::Shared;

const EVENT_BATCH: usize = 500;
const MAX_BACKOFF: Duration = Duration::from_secs(300);

pub struct Syncer {
    shared: Arc<Shared>,
    client: Client,
    failures: u32,
}

impl Syncer {
    pub fn new(shared: Arc<Shared>) -> Result<Self> {
        let client = Client::from_config(shared.config.clone())?;
        Ok(Syncer {
            shared,
            client,
            failures: 0,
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
            .set_state("last_sync", &chrono::Utc::now().to_rfc3339())?;
        Ok(Duration::from_secs(response.poll_interval.clamp(2, 3600)))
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
            let accepted = self.client.send_events(&batch)?;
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
