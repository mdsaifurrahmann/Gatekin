use anyhow::{Context, Result, bail};
use gatekin_client::{AgentEvent, Client, EnrollRequest, NewRequest, Outbox, PendingRequest};
use gatekin_core::sha256_file;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{self, Receiver};
use std::time::Duration;

use crate::RunArgs;
use crate::guard::{agent_spec, seal, sealed_binary, watch, watchdog_spec};
use crate::monitor::{Monitor, MonitorOptions};
use crate::paths::{AGENT_SERVICE, WATCHDOG_SERVICE, install_dir, installed_binary};
use crate::state::{Shared, load_cached_policy, load_config, outbox_path};
use crate::storage::StorageGuard;
use crate::sync::Syncer;

pub(crate) fn harden(dir: &Path) -> Result<()> {
    std::fs::create_dir_all(dir)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(dir, std::fs::Permissions::from_mode(0o700))?;
    }
    #[cfg(windows)]
    {
        let status = std::process::Command::new("icacls.exe")
            .arg(dir)
            .args([
                "/inheritance:r",
                "/grant:r",
                "*S-1-5-18:(OI)(CI)F",
                "/grant:r",
                "*S-1-5-32-544:(OI)(CI)F",
            ])
            .status()?;
        if !status.success() {
            bail!("could not restrict access to {}", dir.display());
        }
    }
    Ok(())
}

pub fn enroll(data_dir: &Path, server: &str, token: &str) -> Result<()> {
    let info = gatekin_platform::system_info();
    let config = Client::new(server, None)?.enroll(&EnrollRequest {
        token,
        hostname: &info.hostname,
        os: info.os,
        os_version: info.os_version.as_deref(),
        arch: info.arch,
        agent_version: env!("CARGO_PKG_VERSION"),
    })?;
    std::fs::create_dir_all(data_dir)?;
    config.save(data_dir)?;
    println!("Enrolled {} as {}", info.hostname, config.device_id);
    Ok(())
}

pub fn install(data_dir: &Path, server: Option<&str>, token: Option<&str>) -> Result<()> {
    if gatekin_platform::current_uid().is_some_and(|uid| uid != 0) {
        bail!("run install as root (sudo)");
    }
    harden(data_dir)?;
    if load_config(data_dir).is_err() {
        let (Some(server), Some(token)) = (server, token) else {
            bail!("this computer is not enrolled yet: pass --server and --token");
        };
        enroll(data_dir, server, token)?;
    }

    let target = installed_binary();
    let current = std::env::current_exe()?.canonicalize()?;
    if target.canonicalize().ok().as_deref() != Some(current.as_path()) {
        if let Some(parent) = target.parent() {
            std::fs::create_dir_all(parent)?;
        }
        // Seal first: a running guard restores the installed binary from the
        // sealed copy, so sealing second would let it put the old one back.
        seal(&current, &sealed_binary(data_dir))?;
        crate::guard::install_file(&current, &target)
            .with_context(|| format!("copying agent to {}", target.display()))?;
    } else {
        seal(&target, &sealed_binary(data_dir))?;
    }
    // Also repairs an install made before binaries were locked down.
    crate::guard::lock_down(&target)?;

    let mut event = AgentEvent::new("agent.installed");
    event.data = Some(serde_json::json!({ "version": env!("CARGO_PKG_VERSION") }));
    let outbox = Outbox::open(&outbox_path(data_dir))?;
    outbox.push(&event)?;
    // Reinstalling restarts the running agent; that is not tamper.
    crate::guard::expect_stop(&outbox);
    drop(outbox);

    gatekin_platform::service::install(&watchdog_spec(data_dir))?;
    gatekin_platform::service::install(&agent_spec(data_dir))?;
    println!(
        "Gatekin is installed and running. It starts in the mode set for its group in the cockpit."
    );
    Ok(())
}

fn stop_flag(
    stop: Option<Receiver<()>>,
    on_stop: impl FnOnce() + Send + 'static,
) -> Arc<AtomicBool> {
    let flag = Arc::new(AtomicBool::new(false));
    if let Some(rx) = stop {
        let flag = Arc::clone(&flag);
        std::thread::spawn(move || {
            let _ = rx.recv();
            flag.store(true, Ordering::Relaxed);
            on_stop();
        });
    }
    flag
}

pub fn run(data_dir: PathBuf, args: RunArgs, stop: Option<Receiver<()>>) -> Result<()> {
    let config = load_config(&data_dir)?;
    let (wake_tx, wake_rx) = mpsc::channel();
    let shared = Arc::new(Shared::new(data_dir.clone(), config, wake_tx)?);
    let waker = Arc::clone(&shared);
    let stop = stop_flag(stop, move || waker.wake());

    let mut started = AgentEvent::new("agent.started");
    started.data = Some(
        serde_json::json!({ "version": env!("CARGO_PKG_VERSION"), "mode": shared.active().policy.mode.as_str() }),
    );
    shared.record(&started);
    crate::guard::note_start(&shared.outbox());
    tracing::info!(device = %shared.config.device_id, mode = shared.active().policy.mode.as_str(), "agent started");

    let monitor = Monitor::new(
        Arc::clone(&shared),
        MonitorOptions {
            user_mode: args.user_mode,
            only_under: args.only_under.map(|p| p.canonicalize().unwrap_or(p)),
            prompt: !args.no_prompt,
            scan_interval: Duration::from_millis(args.scan_ms.clamp(20, 5000)),
        },
    );
    let monitor_stop = Arc::clone(&stop);
    let monitor = std::thread::Builder::new()
        .name("monitor".into())
        .spawn(move || monitor.run(&monitor_stop))?;

    let storage_stop = Arc::clone(&stop);
    let storage = StorageGuard::new(Arc::clone(&shared));
    std::thread::Builder::new()
        .name("storage".into())
        .spawn(move || storage.run(&storage_stop))?;

    let resolver_stop = Arc::clone(&stop);
    let resolver = crate::resolver::Resolver::new(Arc::clone(&shared));
    std::thread::Builder::new()
        .name("resolver".into())
        .spawn(move || resolver.run(&resolver_stop))?;

    #[cfg(unix)]
    {
        let elevate_stop = Arc::clone(&stop);
        let elevator = crate::elevate::Elevator::new(Arc::clone(&shared), &data_dir);
        std::thread::Builder::new()
            .name("elevate".into())
            .spawn(move || elevator.run(&elevate_stop))?;
    }

    let installs_stop = Arc::clone(&stop);
    let installs = crate::installs::InstallWatcher::new(Arc::clone(&shared));
    std::thread::Builder::new()
        .name("installs".into())
        .spawn(move || installs.run(&installs_stop))?;

    if args.guard {
        let guard_stop = Arc::clone(&stop);
        let dir = data_dir.clone();
        std::thread::Builder::new()
            .name("guard".into())
            .spawn(move || watch(watchdog_spec(&dir), &dir, &guard_stop))?;
    }

    Syncer::new(Arc::clone(&shared))?.run(wake_rx, &stop);
    let _ = monitor.join();
    crate::guard::note_clean_stop(&shared.outbox());
    Ok(())
}

pub fn watchdog(data_dir: &Path, stop: Option<Receiver<()>>) -> Result<()> {
    let stop = stop_flag(stop, || {});
    watch(agent_spec(data_dir), data_dir, &stop);
    Ok(())
}

pub fn status(data_dir: &Path) -> Result<()> {
    let config = load_config(data_dir)?;
    let active = load_cached_policy(data_dir, &config);
    let outbox = Outbox::open(&outbox_path(data_dir))?;
    let requests = outbox.requests()?;
    let waiting = requests
        .iter()
        .filter(|r| r.status == "pending" || r.status == "queued")
        .count();
    let row = |label: &str, value: &str| println!("{label:<12}{value}");

    row("Version", env!("CARGO_PKG_VERSION"));
    row("Server", &config.server_url);
    row("Device", &config.device_id);
    row(
        "Mode",
        &format!(
            "{} ({} rules)",
            active.policy.mode.as_str(),
            active.policy.rules.len()
        ),
    );
    row(
        "Policy",
        active
            .hash
            .as_deref()
            .map(|h| &h[..h.len().min(12)])
            .unwrap_or("not synced yet"),
    );
    let last_sync = outbox
        .get_state("last_sync")?
        .and_then(|at| at.parse::<jiff::Timestamp>().ok())
        .map(|at| {
            let ago = jiff::Timestamp::now().duration_since(at).as_secs().max(0);
            format!(
                "{} ({})",
                at.to_zoned(jiff::tz::TimeZone::system())
                    .strftime("%Y-%m-%d %H:%M:%S"),
                human_ago(ago)
            )
        })
        .unwrap_or_else(|| "never".into());
    row("Last sync", &last_sync);
    row(
        "Outbox",
        &format!("{} events, {} open requests", outbox.len()?, waiting),
    );
    if outbox.get_state("released")?.as_deref() == Some("1") {
        row("State", "released for uninstall");
    }
    if let Some(until) = outbox
        .get_state("unlocked_until")?
        .and_then(|t| t.parse::<jiff::Timestamp>().ok())
        .filter(|t| *t > jiff::Timestamp::now())
    {
        row(
            "Unlocked",
            &format!(
                "until {} (break-glass)",
                until
                    .to_zoned(jiff::tz::TimeZone::system())
                    .strftime("%H:%M")
            ),
        );
    }
    Ok(())
}

fn human_ago(seconds: i64) -> String {
    match seconds {
        0..=59 => format!("{seconds}s ago"),
        60..=3599 => format!("{}m ago", seconds / 60),
        3600..=86_399 => format!("{}h ago", seconds / 3600),
        _ => format!("{}d ago", seconds / 86_400),
    }
}

pub fn request(data_dir: &Path, path: &Path, reason: Option<&str>) -> Result<()> {
    let config = load_config(data_dir)?;
    let path = path
        .canonicalize()
        .with_context(|| format!("{} does not exist", path.display()))?;
    let sha256 = sha256_file(&path)?;
    let signature = gatekin_platform::read_signature(&path, true);
    let uuid = uuid::Uuid::new_v4().to_string();
    let username = gatekin_platform::console_user().map(|(_, name)| name);
    let path_text = path.to_string_lossy().into_owned();

    let decision = Client::from_config(config)?.create_request(&NewRequest {
        uuid: &uuid,
        username: username.as_deref(),
        path: &path_text,
        sha256: &sha256,
        publisher: signature.authority.as_deref(),
        reason,
    })?;
    Outbox::open(&outbox_path(data_dir))?.track_request(&PendingRequest {
        uuid: decision.id.clone(),
        path: path_text,
        sha256,
        status: decision.status.clone(),
        note: decision.note.clone(),
        username,
        publisher: signature.authority,
        reason: reason.map(str::to_string),
    })?;
    println!("Request {} is {}", decision.id, decision.status);
    Ok(())
}

/// How long a printed challenge stays valid.
const CHALLENGE_TTL: i64 = 30 * 60;

pub fn unlock(data_dir: &Path, code: Option<&str>, end: bool) -> Result<()> {
    let config = load_config(data_dir)?;
    let outbox = Outbox::open(&outbox_path(data_dir))?;
    let now = jiff::Timestamp::now();
    let username = gatekin_platform::console_user().map(|(_, name)| name);

    if end {
        outbox.set_state("unlocked_until", "")?;
        let mut event = AgentEvent::new("agent.relocked");
        event.username = username;
        outbox.push(&event)?;
        println!("Unlock ended. Gatekin enforces the policy again.");
        return Ok(());
    }

    let pending = outbox.get_state("unlock_challenge")?.and_then(|v| {
        let (challenge, at) = v.split_once(' ')?;
        let at = at.parse::<jiff::Timestamp>().ok()?;
        (now.duration_since(at).as_secs() < CHALLENGE_TTL).then(|| challenge.to_string())
    });

    let Some(code) = code else {
        let challenge = pending.unwrap_or_else(|| {
            let fresh = gatekin_client::signing::new_challenge();
            let _ = outbox.set_state("unlock_challenge", &format!("{fresh} {now}"));
            fresh
        });
        println!("Challenge: {challenge}");
        println!();
        println!(
            "Read this to IT. They enter it on this computer's page in the cockpit and read back a response."
        );
        println!("Then run: gatekin unlock --code <response>");
        println!("The challenge is valid for 30 minutes.");
        return Ok(());
    };

    let Some(challenge) = pending else {
        bail!("there is no open challenge. Run `gatekin unlock` first to get one.");
    };
    let Some(minutes) =
        gatekin_client::signing::check_unlock_response(&config.device_secret, &challenge, code)
    else {
        bail!("that response does not match the challenge {challenge}. Check it with IT.");
    };
    let until = now + jiff::SignedDuration::from_mins(i64::from(minutes));
    outbox.set_state("unlocked_until", &until.to_string())?;
    outbox.set_state("unlock_challenge", "")?;
    let mut event = AgentEvent::new("agent.unlocked");
    event.severity = "warning".into();
    event.username = username;
    event.data = Some(serde_json::json!({
        "challenge": challenge,
        "minutes": minutes,
        "until": until.to_string(),
    }));
    outbox.push(&event)?;
    println!(
        "Unlocked for {minutes} minutes, until {}. Apps run without approval and are logged.",
        until
            .to_zoned(jiff::tz::TimeZone::system())
            .strftime("%H:%M")
    );
    Ok(())
}

pub fn uninstall(data_dir: &Path, code: &str) -> Result<()> {
    let config = load_config(data_dir)?;
    if !gatekin_client::signing::check_uninstall_code(&config.device_secret, code) {
        bail!(
            "the uninstall code is not valid for this computer. Find it on the computer's page in the cockpit."
        );
    }
    let outbox = Outbox::open(&outbox_path(data_dir))?;
    outbox.set_state("released", "1")?;
    // Hand web settings back before the services go away.
    crate::web_dns::restore(&outbox);
    crate::wdac::remove(&outbox);
    if let Err(e) = gatekin_platform::apply_network_block(&[]) {
        tracing::warn!("could not remove firewall rules: {e:#}");
    }
    if gatekin_platform::hosts_override().is_none() {
        let _ = gatekin_platform::apply_hosts(&gatekin_platform::hosts_path(), &[]);
        let _ = gatekin_platform::set_browser_doh(false);
    }
    let mut event = AgentEvent::new("agent.uninstalled");
    event.severity = "warning".into();
    event.username = gatekin_platform::console_user().map(|(_, name)| name);
    outbox.push(&event)?;
    if let Ok(client) = Client::from_config(config) {
        if let Ok(pending) = outbox.pending(500) {
            let _ = client.send_events(&pending);
        }
    }
    drop(outbox);

    gatekin_platform::service::remove(WATCHDOG_SERVICE)?;
    gatekin_platform::service::remove(AGENT_SERVICE)?;
    std::fs::remove_dir_all(data_dir).ok();
    if cfg!(windows) {
        let dir = install_dir();
        let _ = std::process::Command::new("cmd.exe")
            .args([
                "/C",
                &format!(
                    "ping -n 3 127.0.0.1 >NUL & rmdir /S /Q \"{}\"",
                    dir.display()
                ),
            ])
            .spawn();
    } else if installed_binary().exists() {
        std::fs::remove_dir_all(install_dir()).ok();
    }
    println!("Gatekin was removed from this computer.");
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::human_ago;

    #[test]
    fn formats_relative_times() {
        assert_eq!(human_ago(5), "5s ago");
        assert_eq!(human_ago(125), "2m ago");
        assert_eq!(human_ago(7200), "2h ago");
        assert_eq!(human_ago(200_000), "2d ago");
    }
}
