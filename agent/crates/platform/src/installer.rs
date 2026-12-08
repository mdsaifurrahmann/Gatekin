use std::path::{Path, PathBuf};

use crate::ProcessInfo;

pub fn is_installer(path: &Path) -> bool {
    let text = path.to_string_lossy();
    if cfg!(windows) {
        text.to_lowercase().ends_with("\\msiexec.exe")
    } else {
        text.ends_with("/Installer.app/Contents/MacOS/Installer") || text == "/usr/sbin/installer"
    }
}

pub fn installer_package(process: &ProcessInfo) -> Option<PathBuf> {
    arguments(process.pid)
        .and_then(|args| package_in(&args))
        .or_else(|| open_package(process.pid))
}

fn is_package(s: &str) -> bool {
    let lower = s.to_lowercase();
    [".pkg", ".mpkg", ".msi"]
        .iter()
        .any(|ext| lower.trim_end_matches(['/', '\\']).ends_with(ext))
}

fn package_in(args: &[String]) -> Option<PathBuf> {
    args.iter()
        .skip(1)
        .map(|a| {
            a.trim_matches('"')
                .trim_start_matches("/i")
                .trim_start_matches("/I")
                .trim_start_matches("/package")
        })
        .find(|a| is_package(a))
        .map(PathBuf::from)
        .filter(|p| p.is_absolute() && p.exists())
}

#[cfg(target_os = "macos")]
fn arguments(pid: u32) -> Option<Vec<String>> {
    let mut mib = [libc::CTL_KERN, libc::KERN_PROCARGS2, pid as libc::c_int];
    let mut size: libc::size_t = 0;
    let ok = unsafe {
        libc::sysctl(
            mib.as_mut_ptr(),
            3,
            std::ptr::null_mut(),
            &mut size,
            std::ptr::null_mut(),
            0,
        )
    };
    if ok != 0 || size == 0 {
        return None;
    }
    let mut buf = vec![0u8; size];
    let ok = unsafe {
        libc::sysctl(
            mib.as_mut_ptr(),
            3,
            buf.as_mut_ptr().cast(),
            &mut size,
            std::ptr::null_mut(),
            0,
        )
    };
    if ok != 0 {
        return None;
    }
    parse_procargs(&buf[..size])
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
fn parse_procargs(buf: &[u8]) -> Option<Vec<String>> {
    let argc = i32::from_ne_bytes(buf.get(..4)?.try_into().ok()?) as usize;
    let rest = &buf[4..];
    let exec_end = rest.iter().position(|b| *b == 0)?;
    let mut parts = rest[exec_end..]
        .split(|b| *b == 0)
        .filter(|s| !s.is_empty())
        .map(|s| String::from_utf8_lossy(s).into_owned());
    Some(parts.by_ref().take(argc).collect())
}

#[cfg(target_os = "macos")]
fn open_package(pid: u32) -> Option<PathBuf> {
    let output = std::process::Command::new("/usr/sbin/lsof")
        .args(["-n", "-P", "-Fn", "-p", &pid.to_string()])
        .output()
        .ok()?;
    String::from_utf8_lossy(&output.stdout)
        .lines()
        .filter_map(|l| l.strip_prefix('n'))
        .find_map(|name| {
            let lower = name.to_lowercase();
            [".pkg", ".mpkg"].iter().find_map(|ext| {
                lower
                    .find(&format!("{ext}/"))
                    .map(|i| &name[..i + ext.len()])
                    .or_else(|| lower.ends_with(ext).then_some(name))
            })
        })
        .map(PathBuf::from)
}

#[cfg(windows)]
fn arguments(pid: u32) -> Option<Vec<String>> {
    use std::os::windows::process::CommandExt;
    let script = format!("(Get-CimInstance Win32_Process -Filter \"ProcessId={pid}\").CommandLine");
    let output = std::process::Command::new("powershell.exe")
        .args(["-NoProfile", "-NonInteractive", "-Command", &script])
        .creation_flags(0x0800_0000)
        .output()
        .ok()?;
    Some(split_command_line(&String::from_utf8_lossy(&output.stdout)))
}

#[cfg_attr(not(windows), allow(dead_code))]
fn split_command_line(line: &str) -> Vec<String> {
    let mut args = Vec::new();
    let mut current = String::new();
    let mut quoted = false;
    for c in line.trim().chars() {
        match c {
            '"' => quoted = !quoted,
            ' ' if !quoted => {
                if !current.is_empty() {
                    args.push(std::mem::take(&mut current));
                }
            }
            _ => current.push(c),
        }
    }
    if !current.is_empty() {
        args.push(current);
    }
    args
}

#[cfg(windows)]
fn open_package(_pid: u32) -> Option<PathBuf> {
    None
}

#[cfg(target_os = "linux")]
fn arguments(_pid: u32) -> Option<Vec<String>> {
    None
}

#[cfg(target_os = "linux")]
fn open_package(_pid: u32) -> Option<PathBuf> {
    None
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn recognises_installers() {
        if cfg!(windows) {
            assert!(is_installer(Path::new(
                "C:\\Windows\\System32\\msiexec.exe"
            )));
        } else {
            assert!(is_installer(Path::new(
                "/System/Library/CoreServices/Installer.app/Contents/MacOS/Installer"
            )));
            assert!(is_installer(Path::new("/usr/sbin/installer")));
            assert!(!is_installer(Path::new(
                "/Applications/Zoom.app/Contents/MacOS/zoom.us"
            )));
        }
    }

    #[test]
    fn finds_the_package_argument() -> anyhow::Result<()> {
        let dir = tempfile::tempdir()?;
        let pkg = dir.path().join("Zoom Setup.pkg");
        std::fs::write(&pkg, b"x")?;
        let args = vec![
            "/usr/sbin/installer".to_string(),
            "-pkg".into(),
            pkg.to_string_lossy().into_owned(),
            "-target".into(),
            "/".into(),
        ];
        assert_eq!(package_in(&args), Some(pkg));
        assert_eq!(
            package_in(&["installer".into(), "-pkg".into(), "missing.pkg".into()]),
            None
        );
        Ok(())
    }

    #[test]
    fn splits_windows_command_lines() {
        assert_eq!(
            split_command_line(
                r#""C:\Windows\System32\msiexec.exe" /i "C:\Users\m\Down loads\setup.msi" /qn"#
            ),
            vec![
                r"C:\Windows\System32\msiexec.exe".to_string(),
                "/i".into(),
                r"C:\Users\m\Down loads\setup.msi".into(),
                "/qn".into()
            ]
        );
    }

    #[test]
    fn parses_procargs_buffer() {
        let mut buf = 3i32.to_ne_bytes().to_vec();
        buf.extend_from_slice(b"/usr/sbin/installer\0\0\0installer\0-pkg\0/tmp/a.pkg\0PATH=/bin\0");
        assert_eq!(
            parse_procargs(&buf),
            Some(vec!["installer".into(), "-pkg".into(), "/tmp/a.pkg".into()])
        );
    }

    #[test]
    #[cfg(target_os = "macos")]
    fn reads_this_process_arguments() {
        let args = arguments(std::process::id()).unwrap_or_default();
        assert!(!args.is_empty());
    }
}
