//! Approved elevation: a worker without admin rights runs `gatekin elevate
//! <tool>`, and the agent (running as root) runs the tool for them when an
//! active `elevate` rule matches it. Every attempt is reported.
//!
//! The tool is copied into a root-only folder and the copy is hashed and run,
//! so the caller cannot swap the file between the check and the launch.

// Windows has only the client stub for now; the protocol types are Unix-side.
#![cfg_attr(not(unix), allow(dead_code, unused_imports))]

#[cfg(unix)]
use anyhow::Context;
use anyhow::{Result, bail};
use gatekin_client::AgentEvent;
use serde::{Deserialize, Serialize};
use std::path::{Path, PathBuf};

/// Largest request we read, and most output we send back per stream.
const MAX_REQUEST: u64 = 64 * 1024;
const MAX_OUTPUT: usize = 1024 * 1024;

#[derive(Debug, Serialize, Deserialize)]
pub struct ElevateRequest {
    pub path: PathBuf,
    #[serde(default)]
    pub args: Vec<String>,
    #[serde(default)]
    pub cwd: Option<PathBuf>,
}

#[derive(Debug, Default, Serialize, Deserialize)]
pub struct ElevateReply {
    pub allowed: bool,
    pub message: String,
    pub code: Option<i32>,
    pub stdout: String,
    pub stderr: String,
}

/// Where the agent listens. Debug builds honour `GATEKIN_ELEVATE_SOCKET` for the E2E run.
pub fn socket_path() -> PathBuf {
    if cfg!(debug_assertions)
        && let Ok(path) = std::env::var("GATEKIN_ELEVATE_SOCKET")
    {
        return PathBuf::from(path);
    }
    PathBuf::from("/var/run/gatekin-elevate.sock")
}

/// Ask the agent to run `path` with admin rights; prints its output and returns its exit code.
#[cfg(unix)]
pub fn client(path: &Path, args: &[String]) -> Result<i32> {
    use std::io::{BufRead, Write};
    let path = path
        .canonicalize()
        .with_context(|| format!("{} does not exist", path.display()))?;
    let mut stream = std::os::unix::net::UnixStream::connect(socket_path())
        .context("the Gatekin agent is not running")?;
    let request = ElevateRequest {
        path,
        args: args.to_vec(),
        cwd: std::env::current_dir().ok(),
    };
    serde_json::to_writer(&mut stream, &request)?;
    stream.write_all(b"\n")?;
    let mut line = String::new();
    std::io::BufReader::new(stream).read_line(&mut line)?;
    let reply: ElevateReply = serde_json::from_str(&line).context("no answer from the agent")?;
    if !reply.allowed {
        bail!("{}", reply.message);
    }
    print!("{}", reply.stdout);
    eprint!("{}", reply.stderr);
    Ok(reply.code.unwrap_or(1))
}

#[cfg(not(unix))]
pub fn client(_path: &Path, _args: &[String]) -> Result<i32> {
    bail!("approved elevation is not available on Windows yet")
}

#[cfg(unix)]
pub use server::Elevator;

#[cfg(unix)]
mod server {
    use super::*;
    use crate::state::Shared;
    use gatekin_core::{Identity, elevation, sha256_file};
    use std::io::{BufRead, Read, Write};
    use std::os::unix::fs::PermissionsExt;
    use std::os::unix::net::{UnixListener, UnixStream};
    use std::sync::Arc;
    use std::sync::atomic::{AtomicBool, Ordering};

    pub struct Elevator {
        shared: Arc<Shared>,
        staging: PathBuf,
    }

    impl Elevator {
        pub fn new(shared: Arc<Shared>, data_dir: &Path) -> Self {
            Elevator {
                shared,
                staging: data_dir.join("elevate"),
            }
        }

        pub fn run(self, stop: &AtomicBool) {
            let path = socket_path();
            let _ = std::fs::remove_file(&path);
            let listener = match UnixListener::bind(&path) {
                Ok(listener) => listener,
                Err(e) => {
                    tracing::warn!(path = %path.display(), "elevation is unavailable: {e}");
                    return;
                }
            };
            // Anyone may ask; the policy decides.
            let _ = std::fs::set_permissions(&path, std::fs::Permissions::from_mode(0o666));
            let _ = listener.set_nonblocking(true);
            tracing::info!(path = %path.display(), "elevation socket listening");
            let this = Arc::new(self);
            while !stop.load(Ordering::Relaxed) {
                match listener.accept() {
                    Ok((stream, _)) => {
                        let this = Arc::clone(&this);
                        std::thread::spawn(move || this.serve(stream));
                    }
                    Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                        std::thread::sleep(std::time::Duration::from_millis(100));
                    }
                    Err(e) => tracing::warn!("elevation accept failed: {e}"),
                }
            }
            let _ = std::fs::remove_file(&path);
        }

        fn serve(&self, mut stream: UnixStream) {
            let _ = stream.set_nonblocking(false);
            let reply = match self.handle(&stream) {
                Ok(reply) => reply,
                Err(e) => ElevateReply {
                    message: format!("{e:#}"),
                    ..Default::default()
                },
            };
            if let Ok(mut body) = serde_json::to_vec(&reply) {
                body.push(b'\n');
                let _ = stream.write_all(&body);
            }
        }

        fn handle(&self, stream: &UnixStream) -> Result<ElevateReply> {
            let uid =
                gatekin_platform::peer_uid(stream).context("could not identify the caller")?;
            let mut line = String::new();
            std::io::BufReader::new(stream.take(MAX_REQUEST)).read_line(&mut line)?;
            let request: ElevateRequest =
                serde_json::from_str(&line).context("malformed request")?;
            let username = gatekin_platform::user_name(uid);

            // Resolve links here; never trust the caller's view of the path.
            let path = request
                .path
                .canonicalize()
                .context("the tool does not exist")?;
            if !path.is_file() {
                bail!("{} is not a file", path.display());
            }
            if only_root_can_change(&path) {
                // Nobody but root can swap it, so run it where it is. Apple's own
                // tools must run in place: macOS kills copies of platform binaries.
                return self.check_and_run(&path, &request, uid, username);
            }
            let staged = self.stage(&path)?;
            let result = self.check_and_run(&staged, &request, uid, username);
            if let Some(dir) = staged.parent() {
                let _ = std::fs::remove_dir_all(dir);
            }
            result
        }

        /// Copy the tool somewhere only root can write.
        fn stage(&self, path: &Path) -> Result<PathBuf> {
            if !path.is_absolute() || !path.is_file() {
                bail!("{} is not a file", path.display());
            }
            std::fs::create_dir_all(&self.staging)?;
            std::fs::set_permissions(&self.staging, std::fs::Permissions::from_mode(0o700))?;
            let name = path.file_name().context("no file name")?;
            let dir = self.staging.join(uuid::Uuid::new_v4().to_string());
            std::fs::create_dir(&dir)?;
            let staged = dir.join(name);
            std::fs::copy(path, &staged).context("could not read the tool")?;
            std::fs::set_permissions(&staged, std::fs::Permissions::from_mode(0o700))?;
            Ok(staged)
        }

        fn check_and_run(
            &self,
            staged: &Path,
            request: &ElevateRequest,
            uid: u32,
            username: Option<String>,
        ) -> Result<ElevateReply> {
            let signature = gatekin_platform::read_signature(staged, true);
            let identity = Identity {
                path: request.path.clone(),
                sha256: sha256_file(staged)?,
                publisher: signature.authority,
                team_id: signature.team_id,
            };
            let rule = elevation(
                &self.shared.active().policy,
                &identity,
                jiff::Timestamp::now(),
            );

            let mut event = AgentEvent::new("elevation");
            event.username = username;
            event.path = Some(request.path.to_string_lossy().into_owned());
            event.severity = if rule.is_some() { "info" } else { "warning" }.into();
            event.action = Some(if rule.is_some() { "allowed" } else { "denied" }.into());
            let mut data = serde_json::json!({
                "uid": uid,
                "sha256": identity.sha256,
                "publisher": identity.publisher,
                "rule_id": rule,
                "args": request.args,
            });

            let Some(_) = rule else {
                event.data = Some(data);
                self.shared.record(&event);
                self.shared.wake();
                return Ok(ElevateReply {
                    message: format!(
                        "{} is not approved to run with admin rights. Ask IT to approve elevation for it.",
                        request.path.display()
                    ),
                    ..Default::default()
                });
            };

            let cwd = request
                .cwd
                .as_deref()
                .filter(|d| d.is_dir())
                .unwrap_or(Path::new("/"));
            let output = std::process::Command::new(staged)
                .args(&request.args)
                .current_dir(cwd)
                .env_clear()
                .env("PATH", "/usr/bin:/bin:/usr/sbin:/sbin:/usr/local/bin")
                .env("GATEKIN_ELEVATED_BY", uid.to_string())
                .stdin(std::process::Stdio::null())
                .output()
                .context("could not start the tool")?;
            let code = output.status.code();
            let signal = std::os::unix::process::ExitStatusExt::signal(&output.status);
            data["exit_code"] = serde_json::json!(code);
            data["signal"] = serde_json::json!(signal);
            event.data = Some(data);
            self.shared.record(&event);
            self.shared.wake();

            let text = |bytes: &[u8]| {
                String::from_utf8_lossy(&bytes[..bytes.len().min(MAX_OUTPUT)]).into_owned()
            };
            Ok(ElevateReply {
                allowed: true,
                message: String::new(),
                code,
                stdout: text(&output.stdout),
                stderr: match signal {
                    Some(signal) => format!(
                        "{}the tool was stopped by signal {signal}\n",
                        text(&output.stderr)
                    ),
                    None => text(&output.stderr),
                },
            })
        }
    }

    /// True when the file and every folder above it belong to root and are
    /// not writable by group or others, so the caller cannot replace it.
    pub(super) fn only_root_can_change(path: &Path) -> bool {
        use std::os::unix::fs::MetadataExt;
        path.ancestors().all(|p| {
            std::fs::symlink_metadata(p).is_ok_and(|m| m.uid() == 0 && m.mode() & 0o022 == 0)
        })
    }
}

#[cfg(all(test, unix))]
mod tests {
    use super::server::only_root_can_change;
    use std::path::Path;

    #[test]
    fn system_tools_run_in_place_but_user_files_do_not() -> anyhow::Result<()> {
        if cfg!(target_os = "macos") {
            assert!(only_root_can_change(Path::new("/usr/bin/id")));
        }
        let dir = tempfile::tempdir()?;
        let tool = dir.path().join("tool");
        std::fs::write(&tool, b"#!/bin/sh\n")?;
        assert!(!only_root_can_change(&tool));
        assert!(!only_root_can_change(Path::new("/does/not/exist")));
        Ok(())
    }
}
