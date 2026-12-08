use std::collections::BTreeMap;
use std::process::Command;

pub type Hardening = BTreeMap<&'static str, bool>;

fn output(cmd: &str, args: &[&str]) -> Option<String> {
    Command::new(cmd)
        .args(args)
        .output()
        .ok()
        .map(|o| {
            let mut text = String::from_utf8_lossy(&o.stdout).into_owned();
            text.push_str(&String::from_utf8_lossy(&o.stderr));
            text
        })
        .filter(|s| !s.trim().is_empty())
}

fn insert(map: &mut Hardening, key: &'static str, value: Option<bool>) {
    if let Some(v) = value {
        map.insert(key, v);
    }
}

#[cfg(target_os = "macos")]
pub fn hardening() -> Hardening {
    let mut map = Hardening::new();
    insert(
        &mut map,
        "firewall",
        output(
            "/usr/libexec/ApplicationFirewall/socketfilterfw",
            &["--getglobalstate"],
        )
        .map(|s| parse::mac_firewall(&s)),
    );
    insert(
        &mut map,
        "disk_encryption",
        output("/usr/bin/fdesetup", &["status"]).map(|s| s.contains("FileVault is On")),
    );
    insert(
        &mut map,
        "app_protection",
        output("/usr/sbin/spctl", &["--status"]).map(|s| s.contains("assessments enabled")),
    );
    insert(
        &mut map,
        "system_integrity",
        output("/usr/bin/csrutil", &["status"]).map(|s| parse::sip(&s)),
    );
    if let Some((_, user)) = crate::console_user() {
        insert(
            &mut map,
            "user_is_admin",
            output(
                "/usr/sbin/dseditgroup",
                &["-o", "checkmember", "-m", &user, "admin"],
            )
            .map(|s| s.trim_start().starts_with("yes")),
        );
    }
    map
}

#[cfg(windows)]
pub fn hardening() -> Hardening {
    let mut map = Hardening::new();
    insert(
        &mut map,
        "firewall",
        output("netsh", &["advfirewall", "show", "allprofiles", "state"])
            .map(|s| parse::windows_firewall(&s)),
    );
    insert(
        &mut map,
        "disk_encryption",
        output("manage-bde", &["-status", "C:"]).map(|s| s.contains("Protection On")),
    );
    insert(
        &mut map,
        "app_protection",
        output(
            "reg",
            &[
                "query",
                r"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer",
                "/v",
                "SmartScreenEnabled",
            ],
        )
        .map(|s| !s.contains("Off"))
        .or(Some(true)),
    );
    insert(
        &mut map,
        "system_integrity",
        output(
            "powershell",
            &[
                "-NoProfile",
                "-Command",
                "(Get-MpComputerStatus).RealTimeProtectionEnabled",
            ],
        )
        .map(|s| s.trim().eq_ignore_ascii_case("true")),
    );
    if let Some(user) = std::env::var("USERNAME").ok().filter(|u| !u.ends_with('$')) {
        insert(
            &mut map,
            "user_is_admin",
            output("net", &["localgroup", "Administrators"])
                .map(|s| parse::windows_admin(&s, &user)),
        );
    }
    map
}

#[cfg(target_os = "linux")]
pub fn hardening() -> Hardening {
    Hardening::new()
}

#[cfg_attr(not(test), allow(dead_code))]
mod parse {
    pub fn mac_firewall(s: &str) -> bool {
        s.contains("enabled") || s.contains("State = 1") || s.contains("State = 2")
    }

    pub fn sip(s: &str) -> bool {
        s.contains("status: enabled")
    }

    pub fn windows_firewall(s: &str) -> bool {
        let states: Vec<&str> = s
            .lines()
            .filter(|l| l.trim_start().starts_with("State"))
            .collect();
        !states.is_empty() && states.iter().all(|l| l.trim_end().ends_with("ON"))
    }

    pub fn windows_admin(s: &str, user: &str) -> bool {
        s.lines().any(|l| {
            let name = l.trim();
            name.eq_ignore_ascii_case(user)
                || name
                    .rsplit('\\')
                    .next()
                    .is_some_and(|n| n.eq_ignore_ascii_case(user))
        })
    }
}

#[cfg(test)]
mod tests {
    use super::parse::*;

    #[test]
    fn reads_firewall_output() {
        assert!(mac_firewall("Firewall is enabled. (State = 1)"));
        assert!(!mac_firewall("Firewall is disabled. (State = 0)"));
        let on = "Domain Profile Settings:\nState                                 ON\nPrivate Profile Settings:\nState                                 ON\n";
        assert!(windows_firewall(on));
        assert!(!windows_firewall(&on.replacen(
            "ON\nPrivate",
            "OFF\nPrivate",
            1
        )));
        assert!(!windows_firewall(""));
    }

    #[test]
    fn reads_sip_and_admin_membership() {
        assert!(sip("System Integrity Protection status: enabled."));
        assert!(!sip("System Integrity Protection status: disabled."));
        let group =
            "Members\n-------\nAdministrator\nCORP\\maria\nThe command completed successfully.";
        assert!(windows_admin(group, "maria"));
        assert!(!windows_admin(group, "rafi"));
    }
}
