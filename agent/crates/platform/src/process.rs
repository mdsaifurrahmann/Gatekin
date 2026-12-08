use std::path::PathBuf;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ProcessInfo {
    pub pid: u32,
    pub ppid: u32,
    pub uid: Option<u32>,
    pub start: u64,
    pub path: PathBuf,
}

#[cfg(target_os = "macos")]
pub fn list_processes() -> Vec<ProcessInfo> {
    use std::ffi::c_void;
    use std::os::unix::ffi::OsStrExt;

    let mut pids = vec![0i32; 8192];
    let bytes = (pids.len() * std::mem::size_of::<i32>()) as i32;
    let count = unsafe { libc::proc_listallpids(pids.as_mut_ptr() as *mut c_void, bytes) };
    if count <= 0 {
        return Vec::new();
    }
    pids.truncate(count as usize);

    pids.into_iter()
        .filter(|pid| *pid > 0)
        .filter_map(|pid| {
            let mut buf = vec![0u8; libc::PROC_PIDPATHINFO_MAXSIZE as usize];
            let len = unsafe {
                libc::proc_pidpath(pid, buf.as_mut_ptr() as *mut c_void, buf.len() as u32)
            };
            if len <= 0 {
                return None;
            }
            buf.truncate(len as usize);

            let mut info: libc::proc_bsdinfo = unsafe { std::mem::zeroed() };
            let size = std::mem::size_of::<libc::proc_bsdinfo>() as i32;
            let got = unsafe {
                libc::proc_pidinfo(
                    pid,
                    libc::PROC_PIDTBSDINFO,
                    0,
                    &mut info as *mut _ as *mut c_void,
                    size,
                )
            };
            let (uid, ppid, start) = if got == size {
                (
                    Some(info.pbi_uid),
                    info.pbi_ppid,
                    info.pbi_start_tvsec * 1_000_000 + info.pbi_start_tvusec,
                )
            } else {
                (None, 0, 0)
            };

            Some(ProcessInfo {
                pid: pid as u32,
                ppid,
                uid,
                start,
                path: PathBuf::from(std::ffi::OsStr::from_bytes(&buf)),
            })
        })
        .collect()
}

#[cfg(target_os = "linux")]
pub fn list_processes() -> Vec<ProcessInfo> {
    use std::fs;
    use std::os::unix::fs::MetadataExt;

    let Ok(entries) = fs::read_dir("/proc") else {
        return Vec::new();
    };

    entries
        .flatten()
        .filter_map(|entry| {
            let pid: u32 = entry.file_name().to_str()?.parse().ok()?;
            let path = fs::read_link(entry.path().join("exe")).ok()?;
            let uid = fs::metadata(entry.path()).ok().map(|m| m.uid());
            let stat = fs::read_to_string(entry.path().join("stat")).ok()?;
            let after = stat.rsplit_once(')')?.1;
            let fields: Vec<&str> = after.split_whitespace().collect();
            Some(ProcessInfo {
                pid,
                ppid: fields.get(1)?.parse().ok()?,
                uid,
                start: fields.get(19)?.parse().ok()?,
                path,
            })
        })
        .collect()
}

#[cfg(windows)]
pub fn list_processes() -> Vec<ProcessInfo> {
    use std::os::windows::ffi::OsStringExt;
    use windows_sys::Win32::Foundation::{CloseHandle, INVALID_HANDLE_VALUE};
    use windows_sys::Win32::System::Diagnostics::ToolHelp::{
        CreateToolhelp32Snapshot, PROCESSENTRY32W, Process32FirstW, Process32NextW,
        TH32CS_SNAPPROCESS,
    };
    use windows_sys::Win32::System::Threading::{
        GetProcessTimes, OpenProcess, PROCESS_QUERY_LIMITED_INFORMATION, QueryFullProcessImageNameW,
    };

    let mut out = Vec::new();
    unsafe {
        let snapshot = CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0);
        if snapshot == INVALID_HANDLE_VALUE {
            return out;
        }
        let mut entry: PROCESSENTRY32W = std::mem::zeroed();
        entry.dwSize = std::mem::size_of::<PROCESSENTRY32W>() as u32;
        let mut ok = Process32FirstW(snapshot, &mut entry);
        while ok != 0 {
            let pid = entry.th32ProcessID;
            if pid > 4 {
                let handle = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, 0, pid);
                if !handle.is_null() {
                    let mut buf = vec![0u16; 32768];
                    let mut len = buf.len() as u32;
                    let mut created = std::mem::zeroed();
                    let mut a = std::mem::zeroed();
                    let mut b = std::mem::zeroed();
                    let mut c = std::mem::zeroed();
                    let start =
                        if GetProcessTimes(handle, &mut created, &mut a, &mut b, &mut c) != 0 {
                            ((created.dwHighDateTime as u64) << 32) | created.dwLowDateTime as u64
                        } else {
                            0
                        };
                    if QueryFullProcessImageNameW(handle, 0, buf.as_mut_ptr(), &mut len) != 0 {
                        buf.truncate(len as usize);
                        out.push(ProcessInfo {
                            pid,
                            ppid: entry.th32ParentProcessID,
                            uid: None,
                            start,
                            path: std::ffi::OsString::from_wide(&buf).into(),
                        });
                    }
                    CloseHandle(handle);
                }
            }
            ok = Process32NextW(snapshot, &mut entry);
        }
        CloseHandle(snapshot);
    }
    out
}

#[cfg(unix)]
fn signal(pid: u32, sig: i32) -> bool {
    unsafe { libc::kill(pid as i32, sig) == 0 }
}

#[cfg(unix)]
pub fn suspend(pid: u32) -> bool {
    signal(pid, libc::SIGSTOP)
}

#[cfg(unix)]
pub fn resume(pid: u32) -> bool {
    signal(pid, libc::SIGCONT)
}

#[cfg(unix)]
pub fn kill(pid: u32) -> bool {
    signal(pid, libc::SIGKILL)
}

#[cfg(windows)]
mod nt {
    use windows_sys::Win32::Foundation::HANDLE;
    #[link(name = "ntdll")]
    unsafe extern "system" {
        pub fn NtSuspendProcess(handle: HANDLE) -> i32;
        pub fn NtResumeProcess(handle: HANDLE) -> i32;
    }
}

#[cfg(windows)]
fn with_process(
    pid: u32,
    access: u32,
    f: impl FnOnce(windows_sys::Win32::Foundation::HANDLE) -> bool,
) -> bool {
    use windows_sys::Win32::Foundation::CloseHandle;
    use windows_sys::Win32::System::Threading::OpenProcess;
    unsafe {
        let handle = OpenProcess(access, 0, pid);
        if handle.is_null() {
            return false;
        }
        let ok = f(handle);
        CloseHandle(handle);
        ok
    }
}

#[cfg(windows)]
pub fn suspend(pid: u32) -> bool {
    with_process(
        pid,
        windows_sys::Win32::System::Threading::PROCESS_SUSPEND_RESUME,
        |h| unsafe { nt::NtSuspendProcess(h) >= 0 },
    )
}

#[cfg(windows)]
pub fn resume(pid: u32) -> bool {
    with_process(
        pid,
        windows_sys::Win32::System::Threading::PROCESS_SUSPEND_RESUME,
        |h| unsafe { nt::NtResumeProcess(h) >= 0 },
    )
}

#[cfg(windows)]
pub fn kill(pid: u32) -> bool {
    with_process(
        pid,
        windows_sys::Win32::System::Threading::PROCESS_TERMINATE,
        |h| unsafe { windows_sys::Win32::System::Threading::TerminateProcess(h, 1) != 0 },
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::process::Command;

    #[test]
    fn lists_the_current_process_with_its_executable() {
        let me = std::process::id();
        let exe = std::env::current_exe()
            .ok()
            .and_then(|p| p.canonicalize().ok());
        let found = list_processes().into_iter().find(|p| p.pid == me);

        assert!(found.is_some(), "current process should be listed");
        if let (Some(found), Some(exe)) = (found, exe) {
            assert_eq!(found.path.canonicalize().ok(), Some(exe));
        }
    }

    #[test]
    #[cfg(unix)]
    fn suspends_resumes_and_kills_a_child() -> std::io::Result<()> {
        let mut child = Command::new("sleep").arg("30").spawn()?;
        let pid = child.id();

        assert!(suspend(pid));
        assert!(resume(pid));
        assert!(kill(pid));
        let status = child.wait()?;
        assert!(!status.success());
        Ok(())
    }
}
