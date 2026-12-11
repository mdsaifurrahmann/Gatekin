use gatekin_client::{AgentEvent, PendingRequest};
use gatekin_core::ringfence::Ringfence;
use gatekin_core::{Action, Identity, Mode, Verdict, evaluate, sha256_file};
use gatekin_platform::{BlockNotice, ProcessInfo};
use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime};

use crate::state::{Shared, lock};

#[derive(Debug, Clone, Default)]
pub struct MonitorOptions {
    pub user_mode: bool,
    pub only_under: Option<PathBuf>,
    pub prompt: bool,
    pub scan_interval: Duration,
}

type FileKey = (PathBuf, u64, Option<SystemTime>, u64);

pub struct Monitor {
    shared: Arc<Shared>,
    options: MonitorOptions,
    me: Option<PathBuf>,
    uid: Option<u32>,
    /// pid -> (start time, executable). The path is part of the key because a
    /// forked child shows its parent's executable until it calls exec.
    seen: HashMap<u32, (u64, PathBuf)>,
    identities: HashMap<FileKey, Identity>,
    policy_hash: Option<String>,
    reported: HashMap<(String, &'static str), Instant>,
    prompting: Arc<std::sync::Mutex<HashMap<String, Instant>>>,
    installers: HashMap<u32, (u64, Instant)>,
    fence: Option<(Option<String>, Ringfence)>,
}

const BLOCK_REPORT_EVERY: Duration = Duration::from_secs(60);
const DETECT_REPORT_EVERY: Duration = Duration::from_secs(3600);
const PROMPT_EVERY: Duration = Duration::from_secs(300);
const IDENTITY_CACHE_LIMIT: usize = 20_000;
const INSTALLER_WATCH: Duration = Duration::from_secs(30);

fn file_key(path: &Path) -> Option<FileKey> {
    let meta = std::fs::metadata(path).ok()?;
    #[cfg(unix)]
    let change = {
        use std::os::unix::fs::MetadataExt;
        (meta.ino() ^ (meta.ctime() as u64).rotate_left(20)) ^ meta.ctime_nsec() as u64
    };
    #[cfg(not(unix))]
    let change = meta
        .created()
        .ok()
        .and_then(|t| t.duration_since(SystemTime::UNIX_EPOCH).ok())
        .map(|d| d.as_nanos() as u64)
        .unwrap_or(0);
    Some((path.to_path_buf(), meta.len(), meta.modified().ok(), change))
}

impl Monitor {
    pub fn new(shared: Arc<Shared>, options: MonitorOptions) -> Self {
        Monitor {
            shared,
            options,
            me: std::env::current_exe()
                .ok()
                .and_then(|p| p.canonicalize().ok()),
            uid: gatekin_platform::current_uid(),
            seen: HashMap::new(),
            identities: HashMap::new(),
            policy_hash: None,
            reported: HashMap::new(),
            prompting: Arc::default(),
            installers: HashMap::new(),
            fence: None,
        }
    }

    pub fn run(mut self, stop: &AtomicBool) {
        tracing::info!(
            interval_ms = self.options.scan_interval.as_millis() as u64,
            "process monitor started"
        );
        while !stop.load(Ordering::Relaxed) {
            self.tick();
            std::thread::sleep(self.options.scan_interval);
        }
    }

    pub fn tick(&mut self) {
        let processes = gatekin_platform::list_processes();
        let paths: HashMap<u32, &Path> = processes
            .iter()
            .map(|p| (p.pid, p.path.as_path()))
            .collect();
        let mut current = HashMap::with_capacity(processes.len());
        for process in &processes {
            let key = (process.start, process.path.clone());
            let new = self.seen.get(&process.pid) != Some(&key);
            current.insert(process.pid, key);
            if new {
                // Ringfencing runs first: script hosts are OS-trusted and skipped below.
                if self.ringfence(process, &paths) {
                    continue;
                }
                if gatekin_platform::is_installer(&process.path) && self.owns(process) {
                    self.installers
                        .insert(process.pid, (process.start, Instant::now()));
                }
                self.inspect(process);
            }
        }
        self.seen = current;
        self.watch_installers(&processes);
    }

    /// Kill (or, outside secure mode, report) a child that a ringfence rule
    /// forbids its parent to launch. Returns true when the child was killed.
    fn ringfence(&mut self, process: &ProcessInfo, paths: &HashMap<u32, &Path>) -> bool {
        let mode = {
            let active = self.shared.active();
            if active.policy.ringfence.is_empty() {
                return false;
            }
            if self.fence.as_ref().is_none_or(|(h, _)| *h != active.hash) {
                self.fence = Some((
                    active.hash.clone(),
                    Ringfence::new(&active.policy.ringfence),
                ));
            }
            active.policy.mode
        };
        let Some(parent) = paths.get(&process.ppid).copied() else {
            return false;
        };
        if self.shared.released()
            || !self.owns(process)
            || self
                .options
                .only_under
                .as_ref()
                .is_some_and(|root| !parent.starts_with(root))
        {
            return false;
        }
        let Some((rule_id, rule_name)) = self
            .fence
            .as_ref()
            .and_then(|(_, fence)| fence.violation(parent, &process.path))
            .map(|(id, name)| (id, name.to_string()))
        else {
            return false;
        };
        let unlocked = self.shared.unlocked_until().is_some();
        let kill = mode == Mode::Secure && !unlocked;
        if kill {
            gatekin_platform::kill(process.pid);
        }
        let child = process.path.to_string_lossy().into_owned();
        let parent = parent.to_string_lossy().into_owned();
        if self.should_report(
            &format!("{parent}\n{child}"),
            "ringfence",
            Some(BLOCK_REPORT_EVERY),
        ) {
            let mut event = AgentEvent::new("ringfence");
            event.action = Some(if kill { "blocked" } else { "allowed" }.into());
            event.severity = "warning".into();
            event.username = self.username(process);
            event.path = Some(child);
            event.data = Some(serde_json::json!({
                "pid": process.pid,
                "parent": parent,
                "rule_id": rule_id,
                "rule": rule_name,
                "would_block": !kill,
            }));
            self.shared.record(&event);
            self.shared.wake();
        }
        kill
    }

    fn owns(&self, process: &ProcessInfo) -> bool {
        !(self.options.user_mode && process.uid.is_some() && process.uid != self.uid)
    }

    fn watch_installers(&mut self, processes: &[ProcessInfo]) {
        if self.installers.is_empty() {
            return;
        }
        self.installers.retain(|pid, (start, since)| {
            since.elapsed() < INSTALLER_WATCH
                && processes.iter().any(|p| p.pid == *pid && p.start == *start)
        });
        let watching: Vec<ProcessInfo> = processes
            .iter()
            .filter(|p| self.installers.contains_key(&p.pid))
            .cloned()
            .collect();
        for installer in watching {
            let Some(package) = gatekin_platform::installer_package(&installer) else {
                continue;
            };
            self.installers.remove(&installer.pid);
            if self
                .options
                .only_under
                .as_ref()
                .is_some_and(|root| !package.starts_with(root))
                || self.shared.released()
            {
                continue;
            }
            tracing::info!(package = %package.display(), "installer opened a package");
            self.enforce(&ProcessInfo {
                path: package,
                ..installer
            });
        }
    }

    fn in_scope(&self, process: &ProcessInfo) -> bool {
        if process.pid == std::process::id() || process.pid <= 1 {
            return false;
        }
        if self.me.as_deref() == Some(process.path.as_path())
            || gatekin_platform::is_os_trusted(&process.path)
        {
            return false;
        }
        if !self.owns(process) {
            return false;
        }
        match &self.options.only_under {
            Some(root) => process.path.starts_with(root),
            None => true,
        }
    }

    fn inspect(&mut self, process: &ProcessInfo) {
        if !self.in_scope(process) || self.shared.released() {
            return;
        }
        self.enforce(process);
    }

    fn enforce(&mut self, process: &ProcessInfo) {
        let (mode, uses_signers, hash) = {
            let active = self.shared.active();
            (
                active.policy.mode,
                active.policy.uses_signers(),
                active.hash.clone(),
            )
        };
        if hash != self.policy_hash {
            self.identities.clear();
            self.policy_hash = hash;
        }
        // A break-glass unlock turns secure mode into monitor mode until it ends.
        let unlocked = self.shared.unlocked_until().is_some();
        let mode = if unlocked && mode == Mode::Secure {
            Mode::Monitor
        } else {
            mode
        };
        let enforcing = mode == Mode::Secure;
        let paused = enforcing && gatekin_platform::suspend(process.pid);

        let identity = match self.identify(&process.path, uses_signers) {
            Some(identity) => identity,
            None => {
                if enforcing {
                    gatekin_platform::kill(process.pid);
                    self.report_unreadable(process);
                } else if paused {
                    gatekin_platform::resume(process.pid);
                }
                return;
            }
        };

        if identity.publisher.as_deref() == Some("Software Signing") {
            if paused {
                gatekin_platform::resume(process.pid);
            }
            return;
        }

        let verdict = evaluate(
            &self.shared.active().policy,
            &identity,
            jiff::Timestamp::now(),
        );
        if cfg!(windows) && verdict.action == Action::Allowed && verdict.rule_id.is_some() {
            crate::wdac::remember(&self.shared, &identity);
        }
        if verdict.should_kill() && !unlocked {
            gatekin_platform::kill(process.pid);
        } else if paused {
            gatekin_platform::resume(process.pid);
        }
        self.report(process, &identity, &verdict, mode);
    }

    fn identify(&mut self, path: &Path, uses_signers: bool) -> Option<Identity> {
        let key = file_key(path)?;
        if let Some(identity) = self.identities.get(&key) {
            return Some(identity.clone());
        }
        let sha256 = sha256_file(path).ok()?;
        let mut signature = gatekin_platform::read_signature(path, uses_signers);
        if signature.platform && !signature.verified {
            signature = gatekin_platform::read_signature(path, true);
        }
        let identity = Identity {
            path: path.to_path_buf(),
            sha256,
            publisher: if signature.platform && signature.verified {
                Some("Software Signing".into())
            } else {
                signature.authority
            },
            team_id: signature.team_id,
        };
        if self.identities.len() >= IDENTITY_CACHE_LIMIT {
            self.identities.clear();
        }
        self.identities.insert(key, identity.clone());
        Some(identity)
    }

    fn should_report(&mut self, sha256: &str, kind: &'static str, every: Option<Duration>) -> bool {
        let key = (sha256.to_string(), kind);
        let now = Instant::now();
        match (self.reported.get(&key), every) {
            (Some(_), None) => false,
            (Some(at), Some(every)) if now.duration_since(*at) < every => false,
            _ => {
                self.reported.insert(key, now);
                true
            }
        }
    }

    fn username(&self, process: &ProcessInfo) -> Option<String> {
        process
            .uid
            .and_then(gatekin_platform::user_name)
            .or_else(|| gatekin_platform::console_user().map(|(_, name)| name))
    }

    fn report(
        &mut self,
        process: &ProcessInfo,
        identity: &Identity,
        verdict: &Verdict,
        mode: Mode,
    ) {
        let (action, severity) = match (verdict.action, verdict.would_block, mode) {
            (Action::Blocked, _, _) => ("blocked", "warning"),
            (Action::Learned, _, _) => ("learned", "info"),
            (Action::Allowed, true, Mode::Monitor) => ("detected", "warning"),
            _ => return,
        };
        let every = match action {
            "blocked" => Some(BLOCK_REPORT_EVERY),
            "detected" => Some(DETECT_REPORT_EVERY),
            _ => None,
        };
        if !self.should_report(&identity.sha256, action, every) {
            return;
        }

        let username = self.username(process);
        let mut event = AgentEvent::new("execution");
        event.action = Some(action.into());
        event.severity = severity.into();
        event.username = username.clone();
        event.path = Some(process.path.to_string_lossy().into_owned());
        event.sha256 = Some(identity.sha256.clone());
        event.publisher = identity.display_publisher();
        event.data = Some(serde_json::json!({
            "pid": process.pid,
            "ppid": process.ppid,
            "mode": mode.as_str(),
            "rule_id": verdict.rule_id,
        }));
        self.shared.record(&event);

        if action == "blocked" {
            tracing::info!(path = %process.path.display(), "blocked");
            self.shared.wake();
            if self.options.prompt {
                self.prompt(identity, username);
            }
        }
    }

    fn report_unreadable(&mut self, process: &ProcessInfo) {
        let path = process.path.to_string_lossy().into_owned();
        if !self.should_report(&path, "unreadable", Some(BLOCK_REPORT_EVERY)) {
            return;
        }
        let mut event = AgentEvent::new("execution");
        event.action = Some("blocked".into());
        event.severity = "warning".into();
        event.username = self.username(process);
        event.path = Some(path);
        event.data = Some(serde_json::json!({ "pid": process.pid, "reason": "unreadable" }));
        self.shared.record(&event);
        self.shared.wake();
    }

    fn prompt(&self, identity: &Identity, username: Option<String>) {
        {
            let mut prompting = lock(&self.prompting);
            if prompting
                .get(&identity.sha256)
                .is_some_and(|at| at.elapsed() < PROMPT_EVERY)
            {
                return;
            }
            prompting.insert(identity.sha256.clone(), Instant::now());
        }
        let already = self
            .shared
            .outbox()
            .requests()
            .map(|r| {
                r.iter().any(|r| {
                    r.sha256 == identity.sha256 && (r.status == "pending" || r.status == "queued")
                })
            })
            .unwrap_or(false);
        if already {
            return;
        }

        let shared = Arc::clone(&self.shared);
        let identity = identity.clone();
        std::thread::spawn(move || {
            let notice = BlockNotice {
                app_name: app_name(&identity.path),
                publisher: identity.display_publisher(),
            };
            let console = gatekin_platform::console_user();
            let Some(reason) = gatekin_platform::prompt_block(&notice, console.clone()) else {
                return;
            };
            let request = PendingRequest {
                uuid: uuid::Uuid::new_v4().to_string(),
                path: identity.path.to_string_lossy().into_owned(),
                sha256: identity.sha256.clone(),
                status: "queued".into(),
                note: None,
                username: username.or(console.map(|(_, name)| name)),
                publisher: identity.display_publisher(),
                reason: (!reason.trim().is_empty()).then(|| reason.trim().to_string()),
            };
            if let Err(e) = shared.outbox().track_request(&request) {
                tracing::error!("could not queue request: {e:#}");
                return;
            }
            shared.wake();
        });
    }
}

pub fn app_name(path: &Path) -> String {
    let bundle = path
        .ancestors()
        .find(|p| p.extension().is_some_and(|e| e.eq_ignore_ascii_case("app")))
        .and_then(|p| p.file_stem());
    bundle
        .or_else(|| path.file_name())
        .map(|n| n.to_string_lossy().into_owned())
        .unwrap_or_else(|| path.display().to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn names_apps_by_bundle_or_file() {
        assert_eq!(
            app_name(Path::new(
                "/Applications/Steam.app/Contents/MacOS/steam_osx"
            )),
            "Steam"
        );
        assert_eq!(
            app_name(Path::new("/Users/sam/Downloads/crack-tool")),
            "crack-tool"
        );
    }
}
