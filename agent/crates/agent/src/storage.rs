//! Removable storage control: applies the policy's storage mode to every USB
//! or SD device and reports each connection to the server.

use gatekin_client::AgentEvent;
use gatekin_core::{StorageMode, StoragePolicy};
use gatekin_platform::StorageDevice;
use std::collections::HashSet;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use crate::state::Shared;

const SCAN: Duration = Duration::from_secs(2);

pub struct StorageGuard {
    shared: Arc<Shared>,
    /// Devices (by OS handle and id) already reported since they were connected.
    seen: HashSet<(String, String)>,
    /// The device-wide mode last applied through OS policy.
    applied: Option<StorageMode>,
}

impl StorageGuard {
    pub fn new(shared: Arc<Shared>) -> Self {
        StorageGuard {
            shared,
            seen: HashSet::new(),
            applied: None,
        }
    }

    pub fn run(mut self, stop: &AtomicBool) {
        while !stop.load(Ordering::Relaxed) {
            self.tick();
            std::thread::sleep(SCAN);
        }
    }

    pub fn tick(&mut self) {
        let policy = self.shared.active().policy.storage.clone();
        if self.applied != Some(policy.mode) {
            match gatekin_platform::apply_storage_policy(policy.mode.as_str()) {
                Ok(()) => self.applied = Some(policy.mode),
                Err(e) => tracing::error!("could not apply storage policy: {e:#}"),
            }
        }

        let devices = gatekin_platform::removable_devices();
        let present: HashSet<(String, String)> = devices
            .iter()
            .map(|d| (d.disk.clone(), d.id.clone()))
            .collect();
        for device in &devices {
            let action = policy.decide(&device.id);
            if let Err(e) = enforce(device, action) {
                tracing::warn!(disk = %device.disk, "could not enforce storage policy: {e:#}");
            }
            if self.seen.insert((device.disk.clone(), device.id.clone())) {
                self.report(device, action, &policy);
            }
        }
        self.seen.retain(|key| present.contains(key));
    }

    fn report(&self, device: &StorageDevice, action: StorageMode, policy: &StoragePolicy) {
        let console = gatekin_platform::console_user();
        let mut event = AgentEvent::new("storage.connected");
        event.action = Some(
            match action {
                StorageMode::Allow => "allowed",
                StorageMode::ReadOnly => "read_only",
                StorageMode::Block => "blocked",
            }
            .into(),
        );
        event.severity = if action == StorageMode::Allow {
            "info"
        } else {
            "warning"
        }
        .into();
        event.username = console.as_ref().map(|(_, name)| name.clone());
        event.data = Some(serde_json::json!({
            "device_id": device.id,
            "name": device.name,
            "bus": device.bus,
            "size": device.size,
            "policy": policy.mode.as_str(),
        }));
        self.shared.record(&event);
        self.shared.wake();
        tracing::info!(name = %device.name, id = %device.id, action = action.as_str(), "storage device connected");

        let body = match action {
            StorageMode::Allow => return,
            StorageMode::ReadOnly => format!(
                "{} is read-only on this computer. Ask IT if you need to save files to it.",
                device.name
            ),
            StorageMode::Block => format!(
                "{} was disconnected. USB storage is blocked on this computer. Ask IT to approve the device.",
                device.name
            ),
        };
        gatekin_platform::notify("Storage device restricted", &body, console);
    }
}

fn enforce(device: &StorageDevice, action: StorageMode) -> anyhow::Result<()> {
    match action {
        StorageMode::Allow => Ok(()),
        StorageMode::Block if device.volumes.iter().any(|v| v.mount.is_some()) => {
            gatekin_platform::block_device(device)
        }
        StorageMode::ReadOnly if gatekin_platform::has_writable_volume(device) => {
            gatekin_platform::make_read_only(device)
        }
        _ => Ok(()),
    }
}
