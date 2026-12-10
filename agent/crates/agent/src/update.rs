//! Self-update: download a signed release, verify it, swap it in, and let the
//! watchdog roll back if the new version does not check in.
//!
//! State kept in the outbox:
//! - `update_expect`: version being installed, set right before the swap
//! - `update_from`: version it replaces
//! - `update_started`: when the swap happened
//! - `update_failed`: last version that was rolled back, never retried

use anyhow::{Context, Result, bail};
use gatekin_client::{AgentEvent, Client, Outbox, UpdateOffer};
use gatekin_core::release::{Release, verify};
use std::path::{Path, PathBuf};

use crate::guard::{install_file, seal, sealed_binary};
use crate::paths::{AGENT_SERVICE, WATCHDOG_SERVICE, installed_binary};
use crate::state::Shared;

/// Public release key embedded at build time. Builds without it never update.
pub const RELEASE_KEY: Option<&str> = option_env!("GATEKIN_RELEASE_KEY");
/// How long a new version has to check in before the watchdog rolls back.
pub const HEALTH_WINDOW_SECS: i64 = 60;
const MAX_SIZE: u64 = 200 * 1024 * 1024;

pub enum Outcome {
    /// Nothing to do, or this offer was skipped.
    Skipped,
    /// Downloaded and verified, but this process is not the installed service.
    Staged,
    /// The installed binary now holds the new version; restart to run it.
    Swapped,
}

fn updates_dir(data_dir: &Path) -> PathBuf {
    data_dir.join("updates")
}

fn backup_path(data_dir: &Path) -> PathBuf {
    updates_dir(data_dir).join("previous")
}

fn state(outbox: &Outbox, key: &str) -> Option<String> {
    outbox
        .get_state(key)
        .ok()
        .flatten()
        .filter(|v| !v.is_empty())
}

fn clear(outbox: &Outbox) -> Result<()> {
    for key in ["update_expect", "update_from", "update_started"] {
        outbox.set_state(key, "")?;
    }
    Ok(())
}

pub fn apply(shared: &Shared, client: &Client, offer: &UpdateOffer) -> Result<Outcome> {
    {
        let outbox = shared.outbox();
        if state(&outbox, "update_failed").as_deref() == Some(offer.version.as_str())
            || state(&outbox, "update_expect").is_some()
            || state(&outbox, "update_staged").as_deref() == Some(offer.version.as_str())
        {
            return Ok(Outcome::Skipped);
        }
    }
    if offer.size > MAX_SIZE {
        bail!(
            "release {} is {} bytes, over the limit",
            offer.version,
            offer.size
        );
    }

    let dir = updates_dir(&shared.data_dir);
    std::fs::create_dir_all(&dir)?;
    let staged = dir.join(format!("gatekin-{}", offer.version));
    client
        .download(&offer.url, &staged, offer.size)
        .with_context(|| format!("downloading {}", offer.version))?;
    let hash = gatekin_core::sha256_file(&staged)?;
    let release = Release {
        version: &offer.version,
        platform: &offer.platform,
        sha256: &offer.sha256,
        signature: &offer.signature,
    };
    if let Err(e) = verify(RELEASE_KEY, &release, &hash) {
        let _ = std::fs::remove_file(&staged);
        let mut event = AgentEvent::new("agent.update_rejected");
        event.severity = "critical".into();
        event.data = Some(serde_json::json!({ "version": offer.version, "reason": e.to_string() }));
        shared.record(&event);
        bail!("refused release {}: {e}", offer.version);
    }
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(&staged, std::fs::Permissions::from_mode(0o755))?;
    }

    let installed = installed_binary();
    let running = std::env::current_exe().and_then(|p| p.canonicalize()).ok();
    if running.is_none() || running != installed.canonicalize().ok() {
        shared.outbox().set_state("update_staged", &offer.version)?;
        let mut event = AgentEvent::new("agent.update_staged");
        event.data = Some(serde_json::json!({ "version": offer.version, "path": staged }));
        shared.record(&event);
        tracing::info!(version = %offer.version, "release verified and staged; not running as the installed service, so not swapping");
        return Ok(Outcome::Staged);
    }

    swap(
        &shared.data_dir,
        &installed,
        &staged,
        &shared.outbox(),
        &offer.version,
    )?;
    tracing::info!(version = %offer.version, "update installed, restarting");
    Ok(Outcome::Swapped)
}

/// Back up the installed binary, put the staged one in its place and seal it.
pub fn swap(
    data_dir: &Path,
    installed: &Path,
    staged: &Path,
    outbox: &Outbox,
    version: &str,
) -> Result<()> {
    install_file(installed, &backup_path(data_dir))?;
    outbox.set_state("update_expect", version)?;
    outbox.set_state("update_from", env!("CARGO_PKG_VERSION"))?;
    outbox.set_state("update_started", &jiff::Timestamp::now().to_string())?;
    let mut event = AgentEvent::new("agent.updating");
    event.data = Some(serde_json::json!({ "from": env!("CARGO_PKG_VERSION"), "to": version }));
    outbox.push(&event)?;
    install_file(staged, installed)?;
    seal(staged, &sealed_binary(data_dir))?;
    Ok(())
}

/// Called by the new version after its first successful sync.
pub fn confirm(outbox: &Outbox, data_dir: &Path, version: &str) -> Result<bool> {
    if state(outbox, "update_expect").as_deref() != Some(version) {
        return Ok(false);
    }
    let from = state(outbox, "update_from");
    clear(outbox)?;
    outbox.set_state("update_staged", "")?;
    let mut event = AgentEvent::new("agent.updated");
    event.data = Some(serde_json::json!({ "from": from, "to": version }));
    outbox.push(&event)?;
    let _ = std::fs::remove_file(backup_path(data_dir));
    if let Ok(entries) = std::fs::read_dir(updates_dir(data_dir)) {
        for entry in entries.flatten() {
            let _ = std::fs::remove_file(entry.path());
        }
    }
    Ok(true)
}

/// Called by the watchdog: put the previous binary back when the new version
/// has not checked in within the health window. Returns the failed version.
pub fn rollback_if_unhealthy(
    outbox: &Outbox,
    data_dir: &Path,
    installed: &Path,
) -> Result<Option<String>> {
    let Some(version) = state(outbox, "update_expect") else {
        return Ok(None);
    };
    let started = state(outbox, "update_started").and_then(|t| t.parse::<jiff::Timestamp>().ok());
    if started
        .is_some_and(|at| jiff::Timestamp::now().duration_since(at).as_secs() < HEALTH_WINDOW_SECS)
    {
        return Ok(None);
    }
    let backup = backup_path(data_dir);
    if backup.exists() {
        install_file(&backup, installed)?;
        seal(&backup, &sealed_binary(data_dir))?;
    }
    clear(outbox)?;
    outbox.set_state("update_failed", &version)?;
    let mut event = AgentEvent::new("agent.update_failed");
    event.severity = "critical".into();
    event.data = Some(serde_json::json!({
        "version": version,
        "detail": format!("did not check in within {HEALTH_WINDOW_SECS} s, rolled back"),
    }));
    outbox.push(&event)?;
    Ok(Some(version))
}

/// Restart the services so both run the binary now installed.
pub fn restart_peer(watchdog: bool) {
    let name = if watchdog {
        WATCHDOG_SERVICE
    } else {
        AGENT_SERVICE
    };
    if let Err(e) = gatekin_platform::service::restart(name) {
        tracing::warn!("could not restart {name}: {e:#}");
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn setup() -> Result<(tempfile::TempDir, PathBuf, PathBuf, Outbox)> {
        let dir = tempfile::tempdir()?;
        let installed = dir.path().join("bin-gatekin");
        let staged = dir.path().join("staged");
        std::fs::write(&installed, b"old")?;
        std::fs::write(&staged, b"new")?;
        std::fs::create_dir_all(updates_dir(dir.path()))?;
        let outbox = Outbox::in_memory()?;
        Ok((dir, installed, staged, outbox))
    }

    #[test]
    fn swap_then_confirm_keeps_the_new_version() -> Result<()> {
        let (dir, installed, staged, outbox) = setup()?;
        swap(dir.path(), &installed, &staged, &outbox, "9.0.0")?;

        assert_eq!(std::fs::read(&installed)?, b"new");
        assert_eq!(std::fs::read(sealed_binary(dir.path()))?, b"new");
        assert!(!confirm(&outbox, dir.path(), "8.0.0")?);
        assert!(confirm(&outbox, dir.path(), "9.0.0")?);
        assert_eq!(
            rollback_if_unhealthy(&outbox, dir.path(), &installed)?,
            None
        );
        assert_eq!(std::fs::read(&installed)?, b"new");
        Ok(())
    }

    #[test]
    fn rolls_back_when_the_new_version_never_checks_in() -> Result<()> {
        let (dir, installed, staged, outbox) = setup()?;
        swap(dir.path(), &installed, &staged, &outbox, "9.0.0")?;

        assert_eq!(
            rollback_if_unhealthy(&outbox, dir.path(), &installed)?,
            None
        );
        let past = jiff::Timestamp::now() - jiff::SignedDuration::from_secs(HEALTH_WINDOW_SECS + 1);
        outbox.set_state("update_started", &past.to_string())?;

        assert_eq!(
            rollback_if_unhealthy(&outbox, dir.path(), &installed)?.as_deref(),
            Some("9.0.0")
        );
        assert_eq!(std::fs::read(&installed)?, b"old");
        assert_eq!(std::fs::read(sealed_binary(dir.path()))?, b"old");
        assert_eq!(state(&outbox, "update_failed").as_deref(), Some("9.0.0"));
        assert_eq!(state(&outbox, "update_expect"), None);
        Ok(())
    }
}
