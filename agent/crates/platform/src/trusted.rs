use std::path::Path;

#[cfg(target_os = "macos")]
const TRUSTED: &[&str] = &[
    "/System/",
    "/usr/bin/",
    "/usr/sbin/",
    "/usr/libexec/",
    "/usr/lib/",
    "/bin/",
    "/sbin/",
    "/Library/Apple/",
    "/private/var/db/com.apple.",
];

#[cfg(target_os = "linux")]
const TRUSTED: &[&str] = &[
    "/usr/bin/",
    "/usr/sbin/",
    "/usr/lib/",
    "/usr/libexec/",
    "/bin/",
    "/sbin/",
    "/lib/",
];

#[cfg(windows)]
const TRUSTED: &[&str] = &[
    "c:\\windows\\system32\\",
    "c:\\windows\\syswow64\\",
    "c:\\windows\\winsxs\\",
    "c:\\windows\\systemapps\\",
    "c:\\windows\\immersivecontrolpanel\\",
    "c:\\windows\\explorer.exe",
    "c:\\program files\\windows defender\\",
];

pub fn is_os_trusted(path: &Path) -> bool {
    let text = path.to_string_lossy();
    if cfg!(windows) {
        let lower = text.to_lowercase();
        TRUSTED.iter().any(|p| lower.starts_with(p))
    } else {
        TRUSTED.iter().any(|p| text.starts_with(p))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    #[cfg(unix)]
    fn trusts_sealed_system_locations_only() {
        assert!(is_os_trusted(Path::new("/usr/bin/true")));
        assert!(!is_os_trusted(Path::new("/usr/local/bin/brew")));
        assert!(!is_os_trusted(Path::new("/tmp/usr/bin/x")));
        assert!(!is_os_trusted(Path::new(
            "/Applications/Steam.app/Contents/MacOS/steam_osx"
        )));
    }

    #[test]
    #[cfg(windows)]
    fn trusts_system32_but_not_temp() {
        assert!(is_os_trusted(Path::new(
            "C:\\Windows\\System32\\svchost.exe"
        )));
        assert!(!is_os_trusted(Path::new("C:\\Windows\\Temp\\evil.exe")));
    }
}
