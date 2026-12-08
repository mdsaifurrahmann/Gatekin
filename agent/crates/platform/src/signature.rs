use std::path::Path;

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Signature {
    pub verified: bool,
    pub team_id: Option<String>,
    pub authority: Option<String>,
    pub platform: bool,
}

#[cfg(target_os = "macos")]
pub fn read_signature(path: &Path, verify: bool) -> Signature {
    use std::process::Command;

    if path
        .extension()
        .is_some_and(|e| e.eq_ignore_ascii_case("pkg") || e.eq_ignore_ascii_case("mpkg"))
    {
        return Command::new("/usr/sbin/pkgutil")
            .arg("--check-signature")
            .arg(path)
            .output()
            .ok()
            .filter(|o| o.status.success())
            .map(|o| parse_pkgutil(&String::from_utf8_lossy(&o.stdout)))
            .unwrap_or_default();
    }

    let Ok(output) = Command::new("/usr/bin/codesign")
        .args(["-dv", "--verbose=2"])
        .arg(path)
        .output()
    else {
        return Signature::default();
    };
    let mut sig = parse_codesign(&String::from_utf8_lossy(&output.stderr));
    if verify && (sig.team_id.is_some() || sig.authority.is_some()) {
        sig.verified = Command::new("/usr/bin/codesign")
            .args(["--verify", "--strict"])
            .arg(path)
            .output()
            .map(|o| o.status.success())
            .unwrap_or(false);
        if !sig.verified {
            return Signature::default();
        }
    }
    sig
}

#[cfg(windows)]
pub fn read_signature(path: &Path, verify: bool) -> Signature {
    use std::os::windows::process::CommandExt;
    use std::process::Command;

    if !verify {
        return Signature::default();
    }
    let script = "$s = Get-AuthenticodeSignature -LiteralPath $env:GATEKIN_TARGET; \"$($s.Status)|$($s.SignerCertificate.Subject)\"";
    Command::new("powershell.exe")
        .args([
            "-NoProfile",
            "-NonInteractive",
            "-ExecutionPolicy",
            "Bypass",
            "-Command",
            script,
        ])
        .env("GATEKIN_TARGET", path)
        .creation_flags(0x0800_0000)
        .output()
        .map(|o| parse_authenticode(&String::from_utf8_lossy(&o.stdout)))
        .unwrap_or_default()
}

#[cfg(target_os = "linux")]
pub fn read_signature(_path: &Path, _verify: bool) -> Signature {
    Signature::default()
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
fn parse_codesign(text: &str) -> Signature {
    let field = |key: &str| {
        text.lines()
            .find_map(|line| line.strip_prefix(key))
            .map(|v| v.trim().to_string())
            .filter(|v| !v.is_empty() && v != "not set")
    };
    let authority = field("Authority=");
    let platform = text.lines().any(|l| l.starts_with("Platform identifier="))
        || authority.as_deref() == Some("Software Signing");

    let team_id = field("TeamIdentifier=");
    let authority = authority.map(|a| {
        let name = a
            .trim_start_matches("Developer ID Application: ")
            .trim_start_matches("Apple Development: ")
            .trim_start_matches("Apple Distribution: ");
        match &team_id {
            Some(team) => name
                .strip_suffix(&format!(" ({team})"))
                .unwrap_or(name)
                .to_string(),
            None => name.to_string(),
        }
    });

    Signature {
        verified: false,
        team_id,
        authority,
        platform,
    }
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
fn parse_pkgutil(text: &str) -> Signature {
    let status = text
        .lines()
        .find_map(|l| l.trim().strip_prefix("Status: "))
        .unwrap_or_default();
    if !status.starts_with("signed") {
        return Signature::default();
    }
    let leaf = text
        .lines()
        .find_map(|l| l.trim().strip_prefix("1. "))
        .unwrap_or_default();
    let (name, team_id) = match leaf.rsplit_once(" (") {
        Some((name, rest)) if rest.ends_with(')') => {
            (name, Some(rest.trim_end_matches(')').to_string()))
        }
        _ => (leaf, None),
    };
    let name = name
        .trim_start_matches("Developer ID Installer: ")
        .trim_start_matches("3rd Party Mac Developer Installer: ");
    Signature {
        verified: true,
        team_id,
        authority: (!name.is_empty()).then(|| name.to_string()),
        platform: status.contains("Apple Software"),
    }
}

#[cfg_attr(not(windows), allow(dead_code))]
fn parse_authenticode(text: &str) -> Signature {
    let Some((status, subject)) = text.trim().split_once('|') else {
        return Signature::default();
    };
    if status != "Valid" {
        return Signature::default();
    }
    let cn = subject.split_once("CN=").map(|(_, rest)| {
        if let Some(quoted) = rest.strip_prefix('"') {
            quoted.split('"').next().unwrap_or_default().to_string()
        } else {
            rest.split(", ")
                .next()
                .unwrap_or_default()
                .trim()
                .to_string()
        }
    });
    Signature {
        verified: true,
        team_id: None,
        platform: cn.as_deref() == Some("Microsoft Windows"),
        authority: cn.filter(|c| !c.is_empty()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_package_signatures() {
        let zoom = parse_pkgutil(
            "Package \"Zoom.pkg\":\n   Status: signed by a developer certificate issued by Apple for distribution\n   Certificate Chain:\n    1. Developer ID Installer: Zoom Video Communications, Inc. (BJ4HAAB9B3)\n       Expires: 2027\n    2. Developer ID Certification Authority\n",
        );
        assert!(zoom.verified);
        assert_eq!(zoom.team_id.as_deref(), Some("BJ4HAAB9B3"));
        assert_eq!(
            zoom.authority.as_deref(),
            Some("Zoom Video Communications, Inc.")
        );
        assert!(!zoom.platform);

        assert!(
            parse_pkgutil(
                "Package \"x.pkg\":\n   Status: signed Apple Software\n    1. Software Update\n"
            )
            .platform
        );
        assert_eq!(parse_pkgutil("Status: no signature"), Signature::default());
    }

    #[test]
    fn parses_developer_id_output() {
        let sig = parse_codesign(
            "Executable=/Applications/Slack.app/Contents/MacOS/Slack\nAuthority=Developer ID Application: Slack Technologies, Inc. (BQR82RBBHL)\nAuthority=Developer ID Certification Authority\nTeamIdentifier=BQR82RBBHL\n",
        );
        assert_eq!(sig.team_id.as_deref(), Some("BQR82RBBHL"));
        assert_eq!(sig.authority.as_deref(), Some("Slack Technologies, Inc."));
        assert!(!sig.platform);
        assert!(!sig.verified);
    }

    #[test]
    fn detects_apple_platform_binaries() {
        let sig = parse_codesign(
            "Executable=/bin/ls\nAuthority=Software Signing\nTeamIdentifier=not set\nPlatform identifier=15\n",
        );
        assert!(sig.platform);
        assert_eq!(sig.team_id, None);
    }

    #[test]
    fn parses_authenticode_subjects() {
        let quoted = parse_authenticode(
            "Valid|CN=\"Slack Technologies, Inc.\", O=\"Slack Technologies, Inc.\", L=San Francisco, C=US\r\n",
        );
        assert!(quoted.verified);
        assert_eq!(
            quoted.authority.as_deref(),
            Some("Slack Technologies, Inc.")
        );

        let plain = parse_authenticode("Valid|CN=Microsoft Windows, O=Microsoft Corporation, C=US");
        assert!(plain.platform);

        assert_eq!(parse_authenticode("NotSigned|"), Signature::default());
        assert_eq!(
            parse_authenticode("HashMismatch|CN=Evil"),
            Signature::default()
        );
    }

    #[test]
    #[cfg(target_os = "macos")]
    fn verifies_a_real_system_binary() {
        let sig = read_signature(Path::new("/bin/ls"), true);
        assert!(sig.platform);
        assert!(sig.verified);
    }

    #[test]
    #[cfg(target_os = "macos")]
    fn an_unsigned_copy_is_not_verified() -> std::io::Result<()> {
        let dir = tempfile::tempdir()?;
        let path = dir.path().join("tool");
        std::fs::write(&path, b"#!/bin/sh\necho hi\n")?;
        let sig = read_signature(&path, true);
        assert!(!sig.verified);
        assert_eq!(sig.authority, None);
        Ok(())
    }
}
