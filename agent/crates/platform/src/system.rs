use std::process::Command;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SystemInfo {
    pub hostname: String,
    pub os: &'static str,
    pub os_version: Option<String>,
    pub arch: &'static str,
}

fn run(cmd: &str, args: &[&str]) -> Option<String> {
    Command::new(cmd)
        .args(args)
        .output()
        .ok()
        .filter(|o| o.status.success())
        .map(|o| String::from_utf8_lossy(&o.stdout).trim().to_string())
        .filter(|s| !s.is_empty())
}

pub fn system_info() -> SystemInfo {
    let arch = match std::env::consts::ARCH {
        "aarch64" => "arm64",
        other => other,
    };

    #[cfg(target_os = "macos")]
    return SystemInfo {
        hostname: run("/usr/sbin/scutil", &["--get", "ComputerName"])
            .or_else(|| run("hostname", &[]))
            .unwrap_or_else(|| "unknown".into()),
        os: "macos",
        os_version: run("/usr/bin/sw_vers", &["-productVersion"]),
        arch,
    };

    #[cfg(windows)]
    return SystemInfo {
        hostname: std::env::var("COMPUTERNAME").unwrap_or_else(|_| "unknown".into()),
        os: "windows",
        os_version: run("cmd", &["/C", "ver"])
            .map(|v| v.trim_start_matches("Microsoft Windows ").to_string()),
        arch,
    };

    #[cfg(target_os = "linux")]
    return SystemInfo {
        hostname: run("hostname", &[]).unwrap_or_else(|| "unknown".into()),
        os: "linux",
        os_version: run("uname", &["-r"]),
        arch,
    };
}

#[cfg(unix)]
pub fn current_uid() -> Option<u32> {
    Some(unsafe { libc::getuid() })
}

#[cfg(windows)]
pub fn current_uid() -> Option<u32> {
    None
}

#[cfg(target_os = "macos")]
pub fn console_user() -> Option<(u32, String)> {
    use std::os::unix::fs::MetadataExt;
    let uid = std::fs::metadata("/dev/console").ok()?.uid();
    if uid == 0 {
        return None;
    }
    user_name(uid).map(|name| (uid, name))
}

#[cfg(target_os = "linux")]
pub fn console_user() -> Option<(u32, String)> {
    let uid = unsafe { libc::getuid() };
    user_name(uid).map(|name| (uid, name))
}

#[cfg(windows)]
pub fn console_user() -> Option<(u32, String)> {
    use windows_sys::Win32::System::RemoteDesktop::{
        WTSFreeMemory, WTSGetActiveConsoleSessionId, WTSQuerySessionInformationW, WTSUserName,
    };
    unsafe {
        let mut buf: *mut u16 = std::ptr::null_mut();
        let mut bytes = 0u32;
        if WTSQuerySessionInformationW(
            std::ptr::null_mut(),
            WTSGetActiveConsoleSessionId(),
            WTSUserName,
            &mut buf,
            &mut bytes,
        ) == 0
            || buf.is_null()
        {
            return None;
        }
        let len = (bytes as usize / 2).saturating_sub(1);
        let name = String::from_utf16_lossy(std::slice::from_raw_parts(buf, len));
        WTSFreeMemory(buf.cast());
        (!name.is_empty()).then_some((0, name))
    }
}

#[cfg(unix)]
pub fn user_name(uid: u32) -> Option<String> {
    let pw = unsafe { libc::getpwuid(uid) };
    if pw.is_null() {
        return None;
    }
    let name = unsafe { std::ffi::CStr::from_ptr((*pw).pw_name) };
    Some(name.to_string_lossy().into_owned())
}

#[cfg(windows)]
pub fn user_name(_uid: u32) -> Option<String> {
    None
}

/// The user id of the process on the other end of a local socket.
#[cfg(unix)]
pub fn peer_uid(stream: &std::os::unix::net::UnixStream) -> Option<u32> {
    use std::os::fd::AsRawFd;
    let mut uid: libc::uid_t = 0;
    let mut gid: libc::gid_t = 0;
    // SAFETY: the fd is a live socket owned by `stream`, and both out-params are valid.
    let rc = unsafe { libc::getpeereid(stream.as_raw_fd(), &mut uid, &mut gid) };
    (rc == 0).then_some(uid)
}

/// Identifies the current boot, so a restart after a reboot can be told apart
/// from one after the agent was stopped while the computer kept running.
#[cfg(target_os = "macos")]
pub fn boot_id() -> Option<String> {
    let mut tv = libc::timeval {
        tv_sec: 0,
        tv_usec: 0,
    };
    let mut size = std::mem::size_of::<libc::timeval>();
    // SAFETY: the name is NUL-terminated and `tv`/`size` describe a valid buffer.
    let rc = unsafe {
        libc::sysctlbyname(
            c"kern.boottime".as_ptr(),
            (&mut tv as *mut libc::timeval).cast(),
            &mut size,
            std::ptr::null_mut(),
            0,
        )
    };
    (rc == 0 && tv.tv_sec > 0).then(|| tv.tv_sec.to_string())
}

#[cfg(all(unix, not(target_os = "macos")))]
pub fn boot_id() -> Option<String> {
    std::fs::read_to_string("/proc/sys/kernel/random/boot_id")
        .ok()
        .map(|s| s.trim().to_string())
}

#[cfg(windows)]
pub fn boot_id() -> Option<String> {
    use windows_sys::Win32::System::SystemInformation::GetTickCount64;
    // SAFETY: no arguments, no side effects.
    let up = unsafe { GetTickCount64() } / 1000;
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .ok()?
        .as_secs();
    // Rounded so clock jitter between calls does not look like a new boot.
    Some(((now - up) / 60).to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reports_basic_system_facts() {
        let info = system_info();
        assert!(!info.hostname.is_empty());
        assert!(["macos", "windows", "linux"].contains(&info.os));
    }
}
