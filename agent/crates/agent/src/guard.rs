use anyhow::{Context, Result};
use gatekin_client::{AgentEvent, Outbox};
use gatekin_platform::service::{Health, ServiceSpec, ensure};
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, SystemTime};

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

/// Where the sealed copy of the installed binary lives, inside the root-only data dir.
pub fn sealed_binary(data_dir: &Path) -> PathBuf {
    let name = installed_binary()
        .file_name()
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("gatekin"));
    data_dir.join("sealed").join(name)
}

/// Keep a sealed copy of `binary` that the guard restores from.
pub fn seal(binary: &Path, sealed: &Path) -> Result<()> {
    if let Some(dir) = sealed.parent() {
        std::fs::create_dir_all(dir)?;
    }
    install_file(binary, sealed).with_context(|| format!("sealing {}", sealed.display()))
}

/// Make an agent binary owned by root and writable only by root. On macOS a
/// copy keeps the source file's owner, so without this a binary copied from a
/// user's folder stays replaceable by that user while it runs as root.
pub fn lock_down(path: &Path) -> Result<()> {
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        if gatekin_platform::current_uid() == Some(0) {
            std::os::unix::fs::chown(path, Some(0), Some(0))
                .with_context(|| format!("making {} owned by root", path.display()))?;
        }
        std::fs::set_permissions(path, std::fs::Permissions::from_mode(0o755))?;
    }
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

/// Copy `source` over `target` without leaving a half-written file behind.
pub fn install_file(source: &Path, target: &Path) -> Result<()> {
    let staged = target.with_extension("restore");
    std::fs::copy(source, &staged)?;
    lock_down(&staged)?;
    #[cfg(windows)]
    if target.exists() {
        // A running executable cannot be overwritten on Windows, but it can be renamed.
        let aside = target.with_extension("old");
        let _ = std::fs::remove_file(&aside);
        std::fs::rename(target, &aside)?;
    }
    std::fs::rename(&staged, target)?;
    Ok(())
}

/// Watches the installed binary and puts the sealed copy back when it is
/// deleted or altered. Hashes only when the file's size or time changes.
#[derive(Default)]
pub struct BinaryGuard {
    sealed: Option<((u64, SystemTime), String)>,
    seen: Option<(u64, SystemTime)>,
}

fn stamp(path: &Path) -> Result<(u64, SystemTime)> {
    let meta = std::fs::metadata(path)?;
    Ok((meta.len(), meta.modified()?))
}

impl BinaryGuard {
    /// Returns what was repaired, if anything.
    pub fn check(&mut self, target: &Path, sealed: &Path) -> Result<Option<String>> {
        if !sealed.exists() {
            return Ok(None);
        }
        // The sealed copy changes on update and rollback, so re-hash it when it does.
        let sealed_stamp = stamp(sealed)?;
        let sealed_hash = match &self.sealed {
            Some((at, hash)) if *at == sealed_stamp => hash.clone(),
            _ => {
                let hash = gatekin_core::sha256_file(sealed)?;
                self.sealed = Some((sealed_stamp, hash.clone()));
                self.seen = None;
                hash
            }
        };
        let detail = match std::fs::metadata(target) {
            Err(_) => "agent binary was missing",
            Ok(meta) => {
                let stamp = (meta.len(), meta.modified()?);
                if self.seen == Some(stamp) {
                    return Ok(None);
                }
                if gatekin_core::sha256_file(target).ok().as_deref() == Some(sealed_hash.as_str()) {
                    self.seen = Some(stamp);
                    return Ok(None);
                }
                "agent binary was modified"
            }
        };
        install_file(sealed, target).with_context(|| format!("restoring {}", target.display()))?;
        self.seen = None;
        Ok(Some(detail.into()))
    }
}

const RUNNING_KEY: &str = "running_boot";
const STOP_EXPECTED_KEY: &str = "stop_expected";
/// How long a stop announced by install or uninstall stays expected.
const STOP_GRACE_SECS: i64 = 15 * 60;

/// Whether the previous run ended without a clean stop while the computer
/// kept running: same boot, and no install or update announced the stop.
fn stopped_uncleanly(previous: Option<&str>, current: Option<&str>, announced: bool) -> bool {
    !announced && current.is_some() && previous == current
}

/// Mark that a stop is coming from Gatekin itself (install, reinstall).
pub fn expect_stop(outbox: &Outbox) {
    let _ = outbox.set_state(
        STOP_EXPECTED_KEY,
        &jiff::Timestamp::now().as_second().to_string(),
    );
}

/// Call once at agent start. Reports a kill or crash that launchd or the
/// service manager recovered from too quickly for the watchdog to notice.
pub fn note_start(outbox: &Outbox) {
    let state = |key: &str| {
        outbox
            .get_state(key)
            .ok()
            .flatten()
            .filter(|v| !v.is_empty())
    };
    let now = jiff::Timestamp::now().as_second();
    let announced = state(STOP_EXPECTED_KEY)
        .and_then(|at| at.parse::<i64>().ok())
        .is_some_and(|at| (0..=STOP_GRACE_SECS).contains(&(now - at)))
        || state("update_expect").is_some()
        || state("update_from").is_some();
    let current = gatekin_platform::boot_id();
    if stopped_uncleanly(state(RUNNING_KEY).as_deref(), current.as_deref(), announced) {
        tracing::warn!("the agent was stopped without a clean shutdown");
        tamper(
            outbox,
            "agent",
            "the agent was stopped without a clean shutdown and restarted",
        );
    }
    let _ = outbox.set_state(STOP_EXPECTED_KEY, "");
    let _ = outbox.set_state(RUNNING_KEY, current.as_deref().unwrap_or(""));
}

/// Call when the agent stops cleanly (Windows service stop).
pub fn note_clean_stop(outbox: &Outbox) {
    let _ = outbox.set_state(RUNNING_KEY, "");
}

fn tamper(outbox: &Outbox, subject: &str, detail: &str) {
    let mut event = AgentEvent::new("agent.tamper");
    event.action = Some("detected".into());
    event.severity = "critical".into();
    event.data = Some(serde_json::json!({ "service": subject, "detail": detail }));
    let _ = outbox.push(&event);
}

pub fn watch(peer: ServiceSpec, data_dir: &Path, stop: &AtomicBool) {
    tracing::info!(peer = peer.name, "guard started");
    let mut binary = BinaryGuard::default();
    let sealed = sealed_binary(data_dir);
    while !stop.load(Ordering::Relaxed) {
        let outbox = Outbox::open(&outbox_path(data_dir));
        let released = outbox
            .as_ref()
            .ok()
            .and_then(|o| o.get_state("released").ok().flatten())
            .as_deref()
            == Some("1");
        if !released && peer.name == AGENT_SERVICE {
            if let Ok(outbox) = &outbox {
                match crate::update::rollback_if_unhealthy(outbox, data_dir, &installed_binary()) {
                    Ok(Some(version)) => {
                        tracing::error!(%version, "new agent did not check in, rolled back");
                        crate::update::restart_peer(false);
                    }
                    Ok(None) => {}
                    Err(e) => tracing::error!("could not roll back the update: {e:#}"),
                }
            }
        }
        if !released {
            match binary.check(&installed_binary(), &sealed) {
                Ok(Some(detail)) => {
                    tracing::warn!(%detail, "restored the agent binary from the sealed copy");
                    if let Ok(outbox) = &outbox {
                        tamper(
                            outbox,
                            "binary",
                            &format!("{detail}, restored from the sealed copy"),
                        );
                    }
                }
                Ok(None) => {}
                Err(e) => tracing::error!("could not check the agent binary: {e:#}"),
            }
            match ensure(&peer) {
                Ok(Health::Repaired(detail)) => {
                    tracing::warn!(peer = peer.name, %detail, "repaired");
                    // A restart into a new version is expected, not tampering.
                    let updating = outbox.as_ref().is_ok_and(|o| {
                        o.get_state("update_expect")
                            .ok()
                            .flatten()
                            .is_some_and(|v| !v.is_empty())
                    });
                    if let Ok(outbox) = &outbox
                        && !updating
                    {
                        tamper(outbox, peer.name, &detail);
                    }
                }
                Ok(Health::Healthy) => {}
                Err(e) => tracing::error!(peer = peer.name, "could not check: {e:#}"),
            }
        }
        drop(outbox);
        // Check every 2 s, waking quickly when asked to stop.
        for _ in 0..10 {
            if stop.load(Ordering::Relaxed) {
                return;
            }
            std::thread::sleep(Duration::from_millis(200));
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn restores_a_deleted_or_altered_binary() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let target = dir.path().join("gatekin");
        let sealed = dir.path().join("sealed").join("gatekin");
        std::fs::write(&target, b"real agent")?;
        seal(&target, &sealed)?;
        let mut guard = BinaryGuard::default();

        assert_eq!(guard.check(&target, &sealed)?, None);
        assert_eq!(guard.check(&target, &sealed)?, None);

        std::fs::remove_file(&target)?;
        assert_eq!(
            guard.check(&target, &sealed)?.as_deref(),
            Some("agent binary was missing")
        );
        assert_eq!(std::fs::read(&target)?, b"real agent");

        std::fs::write(&target, b"evil agent!")?;
        assert_eq!(
            guard.check(&target, &sealed)?.as_deref(),
            Some("agent binary was modified")
        );
        assert_eq!(std::fs::read(&target)?, b"real agent");
        assert_eq!(guard.check(&target, &sealed)?, None);
        Ok(())
    }

    #[test]
    fn does_nothing_without_a_sealed_copy() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let mut guard = BinaryGuard::default();
        assert_eq!(
            guard.check(&dir.path().join("gatekin"), &dir.path().join("sealed"))?,
            None
        );
        Ok(())
    }

    #[test]
    fn unclean_stop_only_within_one_boot_and_without_notice() {
        assert!(super::stopped_uncleanly(Some("100"), Some("100"), false));
        assert!(!super::stopped_uncleanly(Some("100"), Some("100"), true));
        assert!(!super::stopped_uncleanly(Some("90"), Some("100"), false));
        assert!(!super::stopped_uncleanly(None, Some("100"), false));
        assert!(!super::stopped_uncleanly(None, None, false));
    }
}
