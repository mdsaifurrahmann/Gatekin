//! Install watcher: records every app that appears, changes version or
//! disappears, whether or not it was allowed to run.

use gatekin_client::AgentEvent;
use gatekin_platform::InstalledApp;
use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use crate::state::Shared;

const SCAN: Duration = Duration::from_secs(10);
const STATE_KEY: &str = "install_snapshot";

/// Apps are identified by where they live, falling back to their name.
fn key(app: &InstalledApp) -> String {
    app.path
        .clone()
        .or_else(|| app.bundle_id.clone())
        .unwrap_or_else(|| app.name.clone())
}

pub type Snapshot = BTreeMap<String, InstalledApp>;

pub fn snapshot(apps: Vec<InstalledApp>) -> Snapshot {
    apps.into_iter().map(|a| (key(&a), a)).collect()
}

/// The events that turn `before` into `after`.
pub fn diff(before: &Snapshot, after: &Snapshot) -> Vec<AgentEvent> {
    let mut events = Vec::new();
    for (k, app) in after {
        match before.get(k) {
            None => events.push(event("install.detected", app, None)),
            Some(old) if old.version != app.version => {
                events.push(event("install.updated", app, old.version.as_deref()));
            }
            Some(_) => {}
        }
    }
    for (k, app) in before {
        if !after.contains_key(k) {
            events.push(event("install.removed", app, None));
        }
    }
    events
}

fn event(kind: &str, app: &InstalledApp, previous: Option<&str>) -> AgentEvent {
    let mut event = AgentEvent::new(kind);
    event.action = Some("detected".into());
    event.path = app.path.clone();
    event.publisher = app.publisher.clone();
    event.data = Some(serde_json::json!({
        "name": app.name,
        "version": app.version,
        "publisher": app.publisher,
        "bundle_id": app.bundle_id,
        "path": app.path,
        "previous_version": previous,
    }));
    event
}

pub struct InstallWatcher {
    shared: Arc<Shared>,
    last: Option<Snapshot>,
}

impl InstallWatcher {
    pub fn new(shared: Arc<Shared>) -> Self {
        InstallWatcher { shared, last: None }
    }

    pub fn run(mut self, stop: &AtomicBool) {
        while !stop.load(Ordering::Relaxed) {
            self.tick();
            std::thread::sleep(SCAN);
        }
    }

    /// Mark an installed app whose main executable the current policy would
    /// block. The bundle stays in place: execution is already stopped by the
    /// allowlist, and the user needs it there to request approval.
    fn flag_unapproved(&self, event: &mut AgentEvent) {
        let Some(exe) = event
            .path
            .as_deref()
            .and_then(|p| gatekin_platform::bundle_executable(std::path::Path::new(p)))
        else {
            return;
        };
        let Ok(sha256) = gatekin_core::sha256_file(&exe) else {
            return;
        };
        let signature = gatekin_platform::read_signature(&exe, true);
        let identity = gatekin_core::Identity {
            path: exe.clone(),
            sha256: sha256.clone(),
            publisher: signature.authority,
            team_id: signature.team_id,
        };
        let verdict = gatekin_core::evaluate(
            &self.shared.active().policy,
            &identity,
            jiff::Timestamp::now(),
        );
        let approved = verdict.rule_id.is_some() && !verdict.would_block;
        if !approved {
            event.severity = "warning".into();
        }
        event.sha256 = Some(sha256);
        event.publisher = event.publisher.take().or(identity.publisher);
        if let Some(serde_json::Value::Object(data)) = event.data.as_mut() {
            data.insert("approved".into(), approved.into());
            data.insert(
                "executable".into(),
                exe.to_string_lossy().into_owned().into(),
            );
        }
    }

    fn tick(&mut self) {
        let current = snapshot(gatekin_platform::installed_software());
        let previous = match self.last.take() {
            Some(last) => Some(last),
            // After a restart, compare with what was stored so offline installs are caught.
            None => self
                .shared
                .outbox()
                .get_state(STATE_KEY)
                .ok()
                .flatten()
                .and_then(|json| serde_json::from_str::<Snapshot>(&json).ok()),
        };
        if let Some(previous) = &previous {
            let mut events = diff(previous, &current);
            for event in &mut events {
                if event.kind != "install.removed" {
                    self.flag_unapproved(event);
                }
            }
            for event in &events {
                self.shared.record(event);
            }
            if !events.is_empty() {
                tracing::info!(changes = events.len(), "installed software changed");
            }
        }
        if previous.as_ref() != Some(&current)
            && let Ok(json) = serde_json::to_string(&current)
            && let Err(e) = self.shared.outbox().set_state(STATE_KEY, &json)
        {
            tracing::warn!("could not store the install snapshot: {e:#}");
        }
        self.last = Some(current);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn app(path: &str, version: &str) -> InstalledApp {
        InstalledApp {
            name: path.trim_end_matches(".app").to_string(),
            version: Some(version.into()),
            publisher: None,
            bundle_id: None,
            path: Some(path.into()),
        }
    }

    #[test]
    fn reports_installs_updates_and_removals() {
        let before = snapshot(vec![app("A.app", "1"), app("B.app", "1")]);
        let after = snapshot(vec![app("A.app", "2"), app("C.app", "1")]);

        let events: Vec<(String, Option<serde_json::Value>)> = diff(&before, &after)
            .into_iter()
            .map(|e| {
                (
                    e.kind,
                    e.data.and_then(|d| d.get("previous_version").cloned()),
                )
            })
            .collect();
        assert_eq!(
            events,
            vec![
                ("install.updated".into(), Some(serde_json::json!("1"))),
                ("install.detected".into(), Some(serde_json::Value::Null)),
                ("install.removed".into(), Some(serde_json::Value::Null)),
            ]
        );
        assert!(diff(&after, &after).is_empty());
    }
}
