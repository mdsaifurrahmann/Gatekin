#[derive(Debug, Clone, PartialEq, Eq, PartialOrd, Ord, serde::Serialize, serde::Deserialize)]
pub struct InstalledApp {
    pub name: String,
    pub version: Option<String>,
    pub publisher: Option<String>,
    pub bundle_id: Option<String>,
    pub path: Option<String>,
}

pub fn installed_software() -> Vec<InstalledApp> {
    let mut apps = scan();
    apps.retain(|a| !a.name.trim().is_empty());
    apps.sort();
    apps.dedup_by(|a, b| a.name == b.name && a.version == b.version);
    apps
}

#[cfg(target_os = "macos")]
fn scan() -> Vec<InstalledApp> {
    use std::path::PathBuf;

    let mut roots = vec![
        PathBuf::from("/Applications"),
        PathBuf::from("/Applications/Utilities"),
    ];
    if let Ok(users) = std::fs::read_dir("/Users") {
        roots.extend(users.flatten().map(|u| u.path().join("Applications")));
    }
    // Debug builds only: scan a test folder too, so E2E can install an app without root.
    if cfg!(debug_assertions)
        && let Some(extra) = std::env::var_os("GATEKIN_APPS_DIR")
    {
        roots.push(PathBuf::from(extra));
    }

    roots
        .iter()
        .filter_map(|root| std::fs::read_dir(root).ok())
        .flat_map(|dir| dir.flatten())
        .map(|entry| entry.path())
        .filter(|p| p.extension().is_some_and(|e| e == "app"))
        .filter_map(|p| read_bundle(&p))
        .collect()
}

#[cfg(target_os = "macos")]
fn read_bundle(app: &std::path::Path) -> Option<InstalledApp> {
    let info = plist::Value::from_file(app.join("Contents/Info.plist")).ok()?;
    let dict = info.as_dictionary()?;
    let text = |key: &str| {
        dict.get(key)
            .and_then(|v| v.as_string())
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .map(String::from)
    };
    let stem = app.file_stem()?.to_string_lossy().into_owned();
    Some(InstalledApp {
        name: text("CFBundleDisplayName")
            .or_else(|| text("CFBundleName"))
            .unwrap_or(stem),
        version: text("CFBundleShortVersionString").or_else(|| text("CFBundleVersion")),
        publisher: None,
        bundle_id: text("CFBundleIdentifier"),
        path: Some(app.to_string_lossy().into_owned()),
    })
}

/// The main executable inside a macOS .app bundle.
#[cfg(target_os = "macos")]
pub fn bundle_executable(app: &std::path::Path) -> Option<std::path::PathBuf> {
    let info = plist::Value::from_file(app.join("Contents/Info.plist")).ok()?;
    let name = info
        .as_dictionary()?
        .get("CFBundleExecutable")?
        .as_string()?;
    let exe = app.join("Contents/MacOS").join(name);
    exe.is_file().then_some(exe)
}

#[cfg(not(target_os = "macos"))]
pub fn bundle_executable(_app: &std::path::Path) -> Option<std::path::PathBuf> {
    None
}

#[cfg(windows)]
fn scan() -> Vec<InstalledApp> {
    use winreg::RegKey;
    use winreg::enums::{HKEY_LOCAL_MACHINE, HKEY_USERS, KEY_READ};

    const UNINSTALL: &str = r"Software\Microsoft\Windows\CurrentVersion\Uninstall";
    const UNINSTALL_32: &str = r"Software\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall";

    let hklm = RegKey::predef(HKEY_LOCAL_MACHINE);
    let mut keys: Vec<RegKey> = [UNINSTALL, UNINSTALL_32]
        .iter()
        .filter_map(|p| hklm.open_subkey_with_flags(p, KEY_READ).ok())
        .collect();
    let users = RegKey::predef(HKEY_USERS);
    for sid in users.enum_keys().flatten() {
        if let Ok(key) = users.open_subkey_with_flags(format!(r"{sid}\{UNINSTALL}"), KEY_READ) {
            keys.push(key);
        }
    }

    keys.iter()
        .flat_map(|root| {
            root.enum_keys()
                .flatten()
                .filter_map(|name| root.open_subkey_with_flags(name, KEY_READ).ok())
                .collect::<Vec<_>>()
        })
        .filter(|entry| entry.get_value::<u32, _>("SystemComponent").unwrap_or(0) != 1)
        .filter(|entry| entry.get_value::<String, _>("ParentKeyName").is_err())
        .filter_map(|entry| {
            let text = |key: &str| {
                entry
                    .get_value::<String, _>(key)
                    .ok()
                    .map(|s| s.trim().to_string())
                    .filter(|s| !s.is_empty())
            };
            Some(InstalledApp {
                name: text("DisplayName")?,
                version: text("DisplayVersion"),
                publisher: text("Publisher"),
                bundle_id: None,
                path: text("InstallLocation"),
            })
        })
        .collect()
}

#[cfg(target_os = "linux")]
fn scan() -> Vec<InstalledApp> {
    Vec::new()
}

#[cfg(all(test, target_os = "macos"))]
mod tests {
    use super::*;

    #[test]
    fn reads_bundle_metadata() -> anyhow::Result<()> {
        let dir = tempfile::tempdir()?;
        let app = dir.path().join("Notes Pro.app");
        std::fs::create_dir_all(app.join("Contents"))?;
        std::fs::write(
            app.join("Contents/Info.plist"),
            r#"<?xml version="1.0" encoding="UTF-8"?>
<plist version="1.0"><dict>
<key>CFBundleName</key><string>Notes Pro</string>
<key>CFBundleShortVersionString</key><string>4.2.1</string>
<key>CFBundleIdentifier</key><string>com.example.notes</string>
</dict></plist>"#,
        )?;

        let found = read_bundle(&app).ok_or_else(|| anyhow::anyhow!("not read"))?;
        assert_eq!(found.name, "Notes Pro");
        assert_eq!(found.version.as_deref(), Some("4.2.1"));
        assert_eq!(found.bundle_id.as_deref(), Some("com.example.notes"));
        Ok(())
    }

    #[test]
    fn lists_this_macs_applications() {
        assert!(installed_software().iter().any(|a| a.name == "Safari"));
    }
}
