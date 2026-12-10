use anyhow::Result;
use std::path::PathBuf;

#[derive(Debug, Clone)]
pub struct ServiceSpec {
    pub name: &'static str,
    pub display: &'static str,
    pub program: PathBuf,
    pub args: Vec<String>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Health {
    Healthy,
    Repaired(String),
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
fn xml_escape(s: &str) -> String {
    s.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
pub fn launchd_plist(spec: &ServiceSpec) -> String {
    let mut args = vec![spec.program.to_string_lossy().into_owned()];
    args.extend(spec.args.iter().cloned());
    let args = args
        .iter()
        .map(|a| format!("        <string>{}</string>", xml_escape(a)))
        .collect::<Vec<_>>()
        .join("\n");
    format!(
        r#"<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>{label}</string>
    <key>ProgramArguments</key>
    <array>
{args}
    </array>
    <key>RunAtLoad</key>
    <true/>
    <key>KeepAlive</key>
    <true/>
    <key>ThrottleInterval</key>
    <integer>5</integer>
    <key>ProcessType</key>
    <string>Interactive</string>
    <key>StandardErrorPath</key>
    <string>/Library/Logs/Gatekin/{label}.log</string>
</dict>
</plist>
"#,
        label = xml_escape(spec.name),
    )
}

#[cfg(target_os = "macos")]
mod imp {
    use super::*;
    use std::process::Command;

    fn plist_path(name: &str) -> PathBuf {
        PathBuf::from(format!("/Library/LaunchDaemons/{name}.plist"))
    }

    fn launchctl(args: &[&str]) -> bool {
        Command::new("/bin/launchctl")
            .args(args)
            .output()
            .map(|o| o.status.success())
            .unwrap_or(false)
    }

    pub fn install(spec: &ServiceSpec) -> Result<()> {
        std::fs::create_dir_all("/Library/Logs/Gatekin")?;
        std::fs::write(plist_path(spec.name), launchd_plist(spec))?;
        let path = plist_path(spec.name);
        let path = path.to_string_lossy();
        launchctl(&["bootout", &format!("system/{}", spec.name)]);
        launchctl(&["enable", &format!("system/{}", spec.name)]);
        if !launchctl(&["bootstrap", "system", &path]) {
            anyhow::bail!("launchctl could not load {}", spec.name);
        }
        Ok(())
    }

    pub fn ensure(spec: &ServiceSpec) -> Result<Health> {
        let path = plist_path(spec.name);
        let expected = launchd_plist(spec);
        let mut repairs = Vec::new();
        if std::fs::read_to_string(&path).ok().as_deref() != Some(expected.as_str()) {
            std::fs::write(&path, &expected)?;
            repairs.push("launch daemon definition was missing or modified");
        }
        let target = format!("system/{}", spec.name);
        match Command::new("/bin/launchctl")
            .args(["print", &target])
            .output()
        {
            Ok(out) if out.status.success() => {
                // Loaded but killed: start it now instead of waiting out launchd's throttle.
                if !String::from_utf8_lossy(&out.stdout).contains("state = running") {
                    launchctl(&["kickstart", &target]);
                    repairs.push("service was not running");
                }
            }
            _ => {
                launchctl(&["enable", &target]);
                launchctl(&["bootstrap", "system", &path.to_string_lossy()]);
                repairs.push("service was unloaded");
            }
        }
        Ok(if repairs.is_empty() {
            Health::Healthy
        } else {
            Health::Repaired(repairs.join("; "))
        })
    }

    pub fn restart(name: &str) -> Result<()> {
        if !launchctl(&["kickstart", "-k", &format!("system/{name}")]) {
            anyhow::bail!("launchctl could not restart {name}");
        }
        Ok(())
    }

    pub fn remove(name: &str) -> Result<()> {
        launchctl(&["bootout", &format!("system/{name}")]);
        let path = plist_path(name);
        if path.exists() {
            std::fs::remove_file(path)?;
        }
        Ok(())
    }
}

#[cfg(windows)]
mod imp {
    use super::*;
    use std::os::windows::process::CommandExt;
    use std::process::{Command, Output};

    fn sc(args: &[&str]) -> Option<Output> {
        Command::new("sc.exe")
            .args(args)
            .creation_flags(0x0800_0000)
            .output()
            .ok()
    }

    fn bin_path(spec: &ServiceSpec) -> String {
        let mut line = format!("\"{}\"", spec.program.display());
        for arg in &spec.args {
            line.push(' ');
            line.push_str(arg);
        }
        line
    }

    pub fn install(spec: &ServiceSpec) -> Result<()> {
        let bin = bin_path(spec);
        let created = sc(&[
            "create",
            spec.name,
            "binPath=",
            &bin,
            "start=",
            "auto",
            "DisplayName=",
            spec.display,
        ]);
        if !created.is_some_and(|o| o.status.success()) {
            sc(&["config", spec.name, "binPath=", &bin, "start=", "auto"]);
        }
        sc(&[
            "description",
            spec.name,
            "Gatekin application control. Managed by your IT team.",
        ]);
        sc(&[
            "failure",
            spec.name,
            "reset=",
            "86400",
            "actions=",
            "restart/1000/restart/1000/restart/5000",
        ]);
        sc(&["failureflag", spec.name, "1"]);
        sc(&["sidtype", spec.name, "unrestricted"]);
        sc(&["start", spec.name]);
        Ok(())
    }

    pub fn ensure(spec: &ServiceSpec) -> Result<Health> {
        let Some(query) = sc(&["query", spec.name]) else {
            return Ok(Health::Healthy);
        };
        let text = String::from_utf8_lossy(&query.stdout);
        if query.status.code() == Some(1060) || text.contains("1060") {
            install(spec)?;
            return Ok(Health::Repaired("service was deleted".into()));
        }
        if !text.contains("RUNNING") && !text.contains("START_PENDING") {
            sc(&["config", spec.name, "start=", "auto"]);
            sc(&["start", spec.name]);
            return Ok(Health::Repaired("service was stopped".into()));
        }
        Ok(Health::Healthy)
    }

    pub fn restart(name: &str) -> Result<()> {
        sc(&["stop", name]);
        for _ in 0..20 {
            let stopped = sc(&["query", name])
                .is_some_and(|q| String::from_utf8_lossy(&q.stdout).contains("STOPPED"));
            if stopped {
                break;
            }
            std::thread::sleep(std::time::Duration::from_millis(500));
        }
        sc(&["start", name]);
        Ok(())
    }

    pub fn remove(name: &str) -> Result<()> {
        sc(&["stop", name]);
        sc(&["delete", name]);
        Ok(())
    }

    static BODY: std::sync::OnceLock<fn(std::sync::mpsc::Receiver<()>) -> Result<()>> =
        std::sync::OnceLock::new();
    static NAME: std::sync::OnceLock<&'static str> = std::sync::OnceLock::new();

    windows_service::define_windows_service!(ffi_service_main, service_main);

    fn service_main(_args: Vec<std::ffi::OsString>) {
        use std::time::Duration;
        use windows_service::service::{
            ServiceControl, ServiceControlAccept, ServiceExitCode, ServiceState, ServiceStatus,
            ServiceType,
        };
        use windows_service::service_control_handler::{self, ServiceControlHandlerResult};

        let (tx, rx) = std::sync::mpsc::channel();
        let name = NAME.get().copied().unwrap_or("Gatekin");
        let Ok(handle) = service_control_handler::register(name, move |control| match control {
            ServiceControl::Stop | ServiceControl::Shutdown => {
                let _ = tx.send(());
                ServiceControlHandlerResult::NoError
            }
            ServiceControl::Interrogate => ServiceControlHandlerResult::NoError,
            _ => ServiceControlHandlerResult::NotImplemented,
        }) else {
            return;
        };
        let status = |state, accept| ServiceStatus {
            service_type: ServiceType::OWN_PROCESS,
            current_state: state,
            controls_accepted: accept,
            exit_code: ServiceExitCode::Win32(0),
            checkpoint: 0,
            wait_hint: Duration::from_secs(5),
            process_id: None,
        };
        let _ = handle.set_service_status(status(
            ServiceState::Running,
            ServiceControlAccept::STOP | ServiceControlAccept::SHUTDOWN,
        ));
        let result = BODY.get().map(|body| body(rx));
        if let Some(Err(e)) = result {
            tracing::error!("service stopped with error: {e:#}");
        }
        let _ =
            handle.set_service_status(status(ServiceState::Stopped, ServiceControlAccept::empty()));
    }

    pub fn run_as_service(
        name: &'static str,
        body: fn(std::sync::mpsc::Receiver<()>) -> Result<()>,
    ) -> Result<()> {
        let _ = NAME.set(name);
        let _ = BODY.set(body);
        windows_service::service_dispatcher::start(name, ffi_service_main)?;
        Ok(())
    }
}

#[cfg(target_os = "linux")]
mod imp {
    use super::*;

    pub fn install(_spec: &ServiceSpec) -> Result<()> {
        anyhow::bail!("installing as a service is only supported on macOS and Windows")
    }

    pub fn ensure(_spec: &ServiceSpec) -> Result<Health> {
        Ok(Health::Healthy)
    }

    pub fn restart(_name: &str) -> Result<()> {
        Ok(())
    }

    pub fn remove(_name: &str) -> Result<()> {
        Ok(())
    }
}

pub use imp::*;

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn renders_a_keep_alive_launch_daemon() {
        let plist = launchd_plist(&ServiceSpec {
            name: "com.gatekin.agent",
            display: "Gatekin Agent",
            program: PathBuf::from("/Library/Gatekin/bin/gatekin"),
            args: vec!["run".into(), "--note=<a&b>".into()],
        });
        assert!(plist.contains("<string>com.gatekin.agent</string>"));
        assert!(plist.contains(
            "<string>/Library/Gatekin/bin/gatekin</string>\n        <string>run</string>"
        ));
        assert!(plist.contains("<key>KeepAlive</key>\n    <true/>"));
        assert!(plist.contains("--note=&lt;a&amp;b&gt;"));
    }
}
