//! Points system DNS at the local resolver while a web block list is active,
//! and hands the original servers back when it is not.

use gatekin_client::{AgentEvent, Outbox};
use gatekin_platform::dns::SavedDns;

use crate::state::Shared;

const SAVED: &str = "dns_saved";
const APPLIED: &str = "dns_applied";

pub fn saved_in(outbox: &Outbox) -> SavedDns {
    outbox
        .get_state(SAVED)
        .ok()
        .flatten()
        .and_then(|json| serde_json::from_str(&json).ok())
        .unwrap_or_default()
}

pub fn saved(shared: &Shared) -> SavedDns {
    saved_in(&shared.outbox())
}

/// Whether DNS-based blocking is in charge (so the hosts file can stand down).
pub fn active(block: &[String]) -> bool {
    !block.is_empty()
        && crate::resolver::RUNNING.load(std::sync::atomic::Ordering::SeqCst)
        && gatekin_platform::dns::resolver_override().is_none()
}

pub fn enforce(outbox: &Outbox, block: &[String]) {
    let applied = outbox.get_state(APPLIED).ok().flatten().as_deref() == Some("1");
    if active(block) {
        let previous = applied.then(|| saved_in(outbox));
        match gatekin_platform::dns::point_to_resolver(previous.as_ref()) {
            Ok(Some(saved)) => {
                if let Ok(json) = serde_json::to_string(&saved) {
                    let _ = outbox.set_state(SAVED, &json);
                }
                if applied {
                    let mut event = AgentEvent::new("web.dns_restored");
                    event.severity = "warning".into();
                    let _ = outbox.push(&event);
                    tracing::warn!(
                        "system DNS was changed outside Gatekin, pointed back at the resolver"
                    );
                } else {
                    tracing::info!("system DNS now goes through the Gatekin resolver");
                }
                let _ = outbox.set_state(APPLIED, "1");
            }
            Ok(None) => {}
            Err(e) => tracing::error!("could not point DNS at the resolver: {e:#}"),
        }
    } else if applied {
        restore(outbox);
    }
}

/// Put the original DNS servers back.
pub fn restore(outbox: &Outbox) {
    if outbox.get_state(APPLIED).ok().flatten().as_deref() != Some("1") {
        return;
    }
    match gatekin_platform::dns::restore(&saved_in(outbox)) {
        Ok(()) => {
            let _ = outbox.set_state(APPLIED, "0");
            tracing::info!("system DNS handed back");
        }
        Err(e) => tracing::error!("could not restore DNS: {e:#}"),
    }
}
