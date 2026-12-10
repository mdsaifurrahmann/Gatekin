//! Web control: a Gatekin-managed section of the system hosts file, plus
//! browser policies that turn off DNS-over-HTTPS so the hosts file is honoured.

use anyhow::{Context, Result};
use std::path::{Path, PathBuf};

const BEGIN: &str = "# BEGIN GATEKIN - managed by Gatekin, changes here are overwritten";
const END: &str = "# END GATEKIN";

/// What changed when the managed section was applied.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct HostsChange {
    /// The file was rewritten.
    pub changed: bool,
    /// Domains the managed section held before this call.
    pub before: Vec<String>,
    /// Domains the managed section holds now.
    pub after: Vec<String>,
}

/// A domain we are willing to write into the hosts file.
pub fn is_valid_domain(domain: &str) -> bool {
    domain.len() <= 253
        && domain.contains('.')
        && !domain.starts_with(['.', '-'])
        && !domain.ends_with(['.', '-'])
        && domain
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'.' || b == b'-')
}

/// Hosts names to block for a list of domains: each domain and its `www.` twin.
fn expand(domains: &[String]) -> Vec<String> {
    let mut names: Vec<String> = domains
        .iter()
        .map(|d| d.trim().to_ascii_lowercase())
        .filter(|d| is_valid_domain(d))
        .flat_map(|d| {
            let www = (!d.starts_with("www.")).then(|| format!("www.{d}"));
            std::iter::once(d).chain(www)
        })
        .collect();
    names.sort();
    names.dedup();
    names
}

/// Domains listed in the managed section of a hosts file.
pub fn managed_domains(hosts: &str) -> Vec<String> {
    let mut inside = false;
    let mut names = Vec::new();
    for line in hosts.lines() {
        let line = line.trim();
        if line == BEGIN {
            inside = true;
        } else if line == END {
            inside = false;
        } else if inside && line.starts_with("0.0.0.0 ") {
            names.extend(line.split_whitespace().skip(1).map(str::to_string));
        }
    }
    names.sort();
    names.dedup();
    names
}

/// The hosts file with its managed section replaced by one for `domains`.
/// Everything outside the section is kept as it was.
pub fn render_hosts(hosts: &str, domains: &[String]) -> String {
    let mut out = String::with_capacity(hosts.len());
    let mut inside = false;
    for line in hosts.lines() {
        match line.trim() {
            BEGIN => inside = true,
            END => inside = false,
            _ if !inside => {
                out.push_str(line);
                out.push('\n');
            }
            _ => {}
        }
    }
    let names = expand(domains);
    if names.is_empty() {
        return if hosts.contains(BEGIN) {
            out
        } else {
            hosts.to_string()
        };
    }
    if !out.is_empty() && !out.ends_with("\n\n") {
        out.push('\n');
    }
    out.push_str(BEGIN);
    out.push('\n');
    for name in &names {
        out.push_str(&format!("0.0.0.0 {name}\n:: {name}\n"));
    }
    out.push_str(END);
    out.push('\n');
    out
}

/// The hosts file to manage. Debug builds honour `GATEKIN_HOSTS_FILE` so the
/// E2E run can exercise web control without touching the real file.
pub fn hosts_path() -> PathBuf {
    hosts_override().unwrap_or_else(system_hosts_path)
}

/// Set when a debug build is pointed at a scratch hosts file.
pub fn hosts_override() -> Option<PathBuf> {
    if cfg!(debug_assertions) {
        std::env::var_os("GATEKIN_HOSTS_FILE").map(PathBuf::from)
    } else {
        None
    }
}

fn system_hosts_path() -> PathBuf {
    #[cfg(windows)]
    {
        let root = std::env::var("SystemRoot").unwrap_or_else(|_| r"C:\Windows".into());
        PathBuf::from(root).join(r"System32\drivers\etc\hosts")
    }
    #[cfg(not(windows))]
    {
        PathBuf::from("/etc/hosts")
    }
}

/// Make the managed section of `path` block exactly `domains`.
pub fn apply_hosts(path: &Path, domains: &[String]) -> Result<HostsChange> {
    let current = std::fs::read_to_string(path).unwrap_or_default();
    let before = managed_domains(&current);
    let next = render_hosts(&current, domains);
    let after = managed_domains(&next);
    if next == current {
        return Ok(HostsChange {
            changed: false,
            before,
            after,
        });
    }
    let tmp = path.with_extension("gatekin.tmp");
    std::fs::write(&tmp, &next).with_context(|| format!("writing {}", tmp.display()))?;
    std::fs::rename(&tmp, path).with_context(|| format!("replacing {}", path.display()))?;
    flush_dns();
    Ok(HostsChange {
        changed: true,
        before,
        after,
    })
}

pub(crate) fn flush_dns() {
    #[cfg(target_os = "macos")]
    {
        let _ = std::process::Command::new("/usr/bin/dscacheutil")
            .arg("-flushcache")
            .status();
        let _ = std::process::Command::new("/usr/bin/killall")
            .args(["-HUP", "mDNSResponder"])
            .status();
    }
    #[cfg(windows)]
    {
        let _ = std::process::Command::new("ipconfig")
            .arg("/flushdns")
            .status();
    }
}

/// Turn browser DNS-over-HTTPS off (or hand the setting back) through each
/// browser's machine policy, so name lookups go through the hosts file.
pub fn set_browser_doh(disable: bool) -> Result<()> {
    imp::set_browser_doh(disable)
}

/// Merge `{"policies": {"DNSOverHTTPS": ...}}` into a Firefox policies.json.
/// Firefox on Windows reads the same policy from the registry instead.
#[cfg(any(target_os = "macos", test))]
pub fn firefox_policies(existing: Option<&str>, disable: bool) -> Result<Option<String>> {
    let mut root: serde_json::Value = match existing {
        Some(text) if !text.trim().is_empty() => {
            serde_json::from_str(text).context("policies.json is not valid JSON")?
        }
        _ => serde_json::json!({}),
    };
    let Some(obj) = root.as_object_mut() else {
        anyhow::bail!("policies.json is not a JSON object");
    };
    let policies = obj
        .entry("policies")
        .or_insert_with(|| serde_json::json!({}));
    let Some(policies) = policies.as_object_mut() else {
        anyhow::bail!("policies.json \"policies\" is not an object");
    };
    let want = serde_json::json!({"Enabled": false, "Locked": true});
    let had = policies.get("DNSOverHTTPS").cloned();
    if disable {
        policies.insert("DNSOverHTTPS".into(), want);
    } else if had.as_ref() == Some(&want) {
        policies.remove("DNSOverHTTPS");
    }
    if policies.get("DNSOverHTTPS") == had.as_ref() {
        return Ok(None);
    }
    Ok(Some(serde_json::to_string_pretty(&root)? + "\n"))
}

#[cfg(target_os = "macos")]
mod imp {
    use anyhow::Result;
    use std::path::Path;

    const CHROMIUM_PREFS: [&str; 2] = [
        "/Library/Managed Preferences/com.google.Chrome.plist",
        "/Library/Managed Preferences/com.microsoft.Edge.plist",
    ];
    const FIREFOX: &str = "/Applications/Firefox.app/Contents/Resources/distribution";

    pub fn set_browser_doh(disable: bool) -> Result<()> {
        for path in CHROMIUM_PREFS {
            if let Err(e) = chromium(Path::new(path), disable) {
                tracing::warn!("could not set DoH policy in {path}: {e:#}");
            }
        }
        if Path::new(FIREFOX).parent().is_some_and(Path::exists) {
            let dir = Path::new(FIREFOX);
            let file = dir.join("policies.json");
            let existing = std::fs::read_to_string(&file).ok();
            if let Some(next) = super::firefox_policies(existing.as_deref(), disable)? {
                std::fs::create_dir_all(dir)?;
                std::fs::write(&file, next)?;
            }
        }
        Ok(())
    }

    fn chromium(path: &Path, disable: bool) -> Result<()> {
        let mut dict = if path.exists() {
            plist::Value::from_file(path)?
                .into_dictionary()
                .unwrap_or_default()
        } else if disable {
            plist::Dictionary::new()
        } else {
            return Ok(());
        };
        let had = dict.get("DnsOverHttpsMode").cloned();
        if disable {
            dict.insert("DnsOverHttpsMode".into(), "off".into());
        } else if had.as_ref().and_then(plist::Value::as_string) == Some("off") {
            dict.remove("DnsOverHttpsMode");
        }
        if dict.get("DnsOverHttpsMode") == had.as_ref() {
            return Ok(());
        }
        if let Some(dir) = path.parent() {
            std::fs::create_dir_all(dir)?;
        }
        plist::Value::Dictionary(dict).to_file_xml(path)?;
        Ok(())
    }
}

#[cfg(windows)]
mod imp {
    use anyhow::Result;
    use winreg::RegKey;
    use winreg::enums::HKEY_LOCAL_MACHINE;

    const CHROMIUM_KEYS: [&str; 2] = [
        r"SOFTWARE\Policies\Google\Chrome",
        r"SOFTWARE\Policies\Microsoft\Edge",
    ];
    const FIREFOX_KEY: &str = r"SOFTWARE\Policies\Mozilla\Firefox\DNSOverHTTPS";

    pub fn set_browser_doh(disable: bool) -> Result<()> {
        let hklm = RegKey::predef(HKEY_LOCAL_MACHINE);
        for path in CHROMIUM_KEYS {
            let (key, _) = hklm.create_subkey(path)?;
            if disable {
                key.set_value("DnsOverHttpsMode", &"off")?;
            } else if key
                .get_value::<String, _>("DnsOverHttpsMode")
                .ok()
                .as_deref()
                == Some("off")
            {
                key.delete_value("DnsOverHttpsMode")?;
            }
        }
        if disable {
            let (key, _) = hklm.create_subkey(FIREFOX_KEY)?;
            key.set_value("Enabled", &0u32)?;
            key.set_value("Locked", &1u32)?;
        } else {
            let _ = hklm.delete_subkey(FIREFOX_KEY);
        }
        Ok(())
    }
}

#[cfg(not(any(target_os = "macos", windows)))]
mod imp {
    pub fn set_browser_doh(_disable: bool) -> anyhow::Result<()> {
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn list(items: &[&str]) -> Vec<String> {
        items.iter().map(|s| s.to_string()).collect()
    }

    const STOCK: &str =
        "127.0.0.1\tlocalhost\n255.255.255.255\tbroadcasthost\n::1             localhost\n";

    #[test]
    fn adds_a_managed_section_and_keeps_the_rest() {
        let out = render_hosts(STOCK, &list(&["facebook.com"]));

        assert!(out.starts_with(STOCK));
        assert!(out.contains("0.0.0.0 facebook.com\n:: facebook.com\n"));
        assert!(out.contains("0.0.0.0 www.facebook.com\n"));
        assert_eq!(
            managed_domains(&out),
            list(&["facebook.com", "www.facebook.com"])
        );
    }

    #[test]
    fn replaces_an_existing_section_in_place() {
        let first = render_hosts(STOCK, &list(&["facebook.com"]));
        let second = render_hosts(&first, &list(&["x.com"]));

        assert!(!second.contains("facebook"));
        assert_eq!(managed_domains(&second), list(&["www.x.com", "x.com"]));
        assert_eq!(second.matches(BEGIN).count(), 1);
    }

    #[test]
    fn rendering_is_stable() {
        let once = render_hosts(STOCK, &list(&["x.com"]));
        assert_eq!(render_hosts(&once, &list(&["x.com"])), once);
    }

    #[test]
    fn an_empty_list_removes_the_section() {
        let with = render_hosts(STOCK, &list(&["x.com"]));
        assert_eq!(render_hosts(&with, &[]).trim_end(), STOCK.trim_end());
    }

    #[test]
    fn drops_anything_that_is_not_a_plain_domain() {
        let out = render_hosts(
            "",
            &list(&[
                "evil.com\n1.2.3.4 bank.com",
                "-x.com",
                "localhost",
                "ok.com",
            ]),
        );
        assert_eq!(managed_domains(&out), list(&["ok.com", "www.ok.com"]));
        assert!(!out.contains("bank"));
    }

    #[test]
    fn apply_reports_what_the_section_held() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let path = dir.path().join("hosts");
        std::fs::write(&path, STOCK)?;

        let first = apply_hosts(&path, &list(&["x.com"]))?;
        assert!(first.changed);
        assert!(first.before.is_empty());

        let again = apply_hosts(&path, &list(&["x.com"]))?;
        assert!(!again.changed);
        assert_eq!(again.before, list(&["www.x.com", "x.com"]));
        Ok(())
    }

    #[test]
    fn firefox_policy_merges_and_reverts() -> Result<()> {
        let existing = r#"{"policies":{"DisableAppUpdate":true}}"#;
        let on = firefox_policies(Some(existing), true)?.context("expected a change")?;
        let parsed: serde_json::Value = serde_json::from_str(&on)?;
        assert_eq!(parsed["policies"]["DisableAppUpdate"], true);
        assert_eq!(parsed["policies"]["DNSOverHTTPS"]["Enabled"], false);

        assert_eq!(firefox_policies(Some(&on), true)?, None);
        let off = firefox_policies(Some(&on), false)?.context("expected a change")?;
        assert!(!off.contains("DNSOverHTTPS"));
        assert_eq!(firefox_policies(None, false)?, None);
        Ok(())
    }
}
