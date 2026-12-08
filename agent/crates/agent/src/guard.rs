use gatekin_client::{AgentEvent, Outbox};
use gatekin_platform::service::{Health, ServiceSpec, ensure};
use std::path::Path;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use crate::paths::{AGENT_SERVICE, WATCHDOG_SERVICE, installed_binary};
use crate::state::outbox_path;

pub fn agent_spec(data_dir: &Path) -> ServiceSpec {
    let mut args = vec!["run".to_string(), "--guard".to_string()];
    args.extend(service_args(data_dir, "agent.log"));
    ServiceSpec {
        name: AGENT_SERVICE,
        display: "Gatekin Agent",
        program: installed_binary(),
        args,
    }
}

pub fn watchdog_spec(data_dir: &Path) -> ServiceSpec {
    let mut args = vec!["watchdog".to_string()];
    args.extend(service_args(data_dir, "watchdog.log"));
    ServiceSpec {
        name: WATCHDOG_SERVICE,
        display: "Gatekin Watchdog",
        program: installed_binary(),
        args,
    }
}

fn service_args(data_dir: &Path, log: &str) -> Vec<String> {
    let mut args = Vec::new();
    if data_dir != crate::paths::default_data_dir() {
        args.push(format!("--data-dir={}", data_dir.display()));
    }
    if cfg!(windows) {
        args.push("--service".into());
        args.push(format!("--log-file={}", data_dir.join(log).display()));
    }
    args
}

pub fn watch(peer: ServiceSpec, data_dir: &Path, stop: &AtomicBool) {
    tracing::info!(peer = peer.name, "guard started");
    while !stop.load(Ordering::Relaxed) {
        let outbox = Outbox::open(&outbox_path(data_dir));
        let released = outbox
            .as_ref()
            .ok()
            .and_then(|o| o.get_state("released").ok().flatten())
            .as_deref()
            == Some("1");
        if !released {
            match ensure(&peer) {
                Ok(Health::Repaired(detail)) => {
                    tracing::warn!(peer = peer.name, %detail, "repaired");
                    if let Ok(outbox) = &outbox {
                        let mut event = AgentEvent::new("agent.tamper");
                        event.action = Some("detected".into());
                        event.severity = "critical".into();
                        event.data =
                            Some(serde_json::json!({ "service": peer.name, "detail": detail }));
                        let _ = outbox.push(&event);
                    }
                }
                Ok(Health::Healthy) => {}
                Err(e) => tracing::error!(peer = peer.name, "could not check: {e:#}"),
            }
        }
        drop(outbox);
        for _ in 0..10 {
            if stop.load(Ordering::Relaxed) {
                return;
            }
            std::thread::sleep(Duration::from_millis(300));
        }
    }
}
