//! Keeps the Windows App Control policies in line with the Gatekin policy.
//! The agent stays the enforcer; WDAC adds an OS layer beneath it.

use crate::state::Shared;
use gatekin_client::{AgentEvent, Outbox};
use gatekin_core::wdac::{WdacMode, WdacPlan, remove_script};
use gatekin_core::{Action, Identity, evaluate};
use std::collections::BTreeMap;

/// Approved files the agent has seen run: path -> (sha256, publisher).
type Files = BTreeMap<String, (String, Option<String>)>;

const FILES_KEY: &str = "wdac_files";
const APPLIED_KEY: &str = "wdac_applied";
const MAX_FILES: usize = 5000;

fn load(outbox: &Outbox) -> Files {
    outbox
        .get_state(FILES_KEY)
        .ok()
        .flatten()
        .and_then(|s| serde_json::from_str(&s).ok())
        .unwrap_or_default()
}

/// Note a file that ran because a rule allowed it, for the supplemental policy.
pub fn remember(shared: &Shared, identity: &Identity) {
    let outbox = shared.outbox();
    let mut files = load(&outbox);
    let path = identity.path.to_string_lossy().into_owned();
    let entry = (identity.sha256.clone(), identity.publisher.clone());
    if files.get(&path) == Some(&entry) || files.len() >= MAX_FILES {
        return;
    }
    files.insert(path, entry);
    if let Ok(json) = serde_json::to_string(&files) {
        let _ = outbox.set_state(FILES_KEY, &json);
    }
}

/// Deploy, update or remove the WDAC policies when anything changed.
pub fn enforce(shared: &Shared) {
    if !cfg!(windows) {
        return;
    }
    let (mode, approved) = {
        let active = shared.active();
        let now = jiff::Timestamp::now();
        let outbox = shared.outbox();
        // Only files a rule still allows; revoked approvals drop out on the next deploy.
        let approved: Vec<String> = load(&outbox)
            .into_iter()
            .filter(|(path, (sha256, publisher))| {
                let identity = Identity {
                    path: path.into(),
                    sha256: sha256.clone(),
                    publisher: publisher.clone(),
                    team_id: None,
                };
                let verdict = evaluate(&active.policy, &identity, now);
                verdict.action == Action::Allowed && verdict.rule_id.is_some()
            })
            .map(|(path, _)| path)
            .collect();
        (active.policy.wdac.mode, approved)
    };
    let outbox = shared.outbox();
    let applied = outbox
        .get_state(APPLIED_KEY)
        .ok()
        .flatten()
        .unwrap_or_default();

    if mode == WdacMode::Off {
        if !applied.is_empty() {
            remove(&outbox);
        }
        return;
    }
    let install_dir = crate::paths::install_dir().to_string_lossy().into_owned();
    let plan = WdacPlan::new(mode, &install_dir, &approved);
    let fingerprint = plan.fingerprint();
    if fingerprint == applied {
        return;
    }
    let work = crate::paths::default_data_dir()
        .join("wdac")
        .to_string_lossy()
        .into_owned();
    let Some(script) = plan.deploy_script(&work) else {
        return;
    };
    let mut event = AgentEvent::new("wdac");
    event.data = Some(serde_json::json!({ "mode": mode, "files": plan.files.len() }));
    match gatekin_platform::powershell(&script) {
        Ok(_) => {
            event.action = Some("applied".into());
            let _ = outbox.set_state(APPLIED_KEY, &fingerprint);
            tracing::info!(
                ?mode,
                files = plan.files.len(),
                "Windows App Control policy deployed"
            );
        }
        Err(e) => {
            event.action = Some("failed".into());
            event.severity = "warning".into();
            event.data = Some(serde_json::json!({ "mode": mode, "error": format!("{e:#}") }));
            tracing::error!("could not deploy Windows App Control policy: {e:#}");
        }
    }
    let _ = outbox.push(&event);
}

/// Take the Gatekin WDAC policies off this computer.
pub fn remove(outbox: &Outbox) {
    if !cfg!(windows) {
        return;
    }
    match gatekin_platform::powershell(&remove_script()) {
        Ok(_) => {
            let _ = outbox.set_state(APPLIED_KEY, "");
            let mut event = AgentEvent::new("wdac");
            event.action = Some("removed".into());
            let _ = outbox.push(&event);
        }
        Err(e) => tracing::warn!("could not remove Windows App Control policy: {e:#}"),
    }
}
