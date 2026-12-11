//! Per-app network block. On Windows each blocked program gets an outbound and
//! an inbound Windows Firewall rule in the "Gatekin" group. macOS has no
//! per-app firewall without a network extension, so it is not supported there.

use anyhow::Result;

#[cfg_attr(not(windows), allow(dead_code))]
pub const RULE_GROUP: &str = "Gatekin";

/// Whether this platform can block a program's network access.
pub fn network_block_supported() -> bool {
    cfg!(windows)
}

/// What [`apply_network_block`] did.
#[derive(Debug, Default, Clone, PartialEq, Eq)]
pub struct FirewallChange {
    pub added: Vec<String>,
    pub removed: Vec<String>,
}

/// Normalised program paths, so `C:\X\a.exe` and `c:/x/A.EXE` are one rule.
pub fn normalize_program(path: &str) -> Option<String> {
    let p = path.trim().replace('/', "\\").to_lowercase();
    // Only absolute paths, with or without an environment variable prefix.
    let absolute =
        p.len() > 3 && (p.as_bytes()[1] == b':' || p.starts_with('%') || p.starts_with("\\\\"));
    (absolute && !p.contains('"') && !p.contains('\'') && !p.contains('\n')).then_some(p)
}

/// Programs to add and remove so `current` becomes `wanted`.
#[cfg_attr(not(windows), allow(dead_code))]
pub fn diff(current: &[String], wanted: &[String]) -> FirewallChange {
    let want: std::collections::BTreeSet<String> =
        wanted.iter().filter_map(|p| normalize_program(p)).collect();
    let have: std::collections::BTreeSet<String> = current
        .iter()
        .filter_map(|p| normalize_program(p))
        .collect();
    FirewallChange {
        added: want.difference(&have).cloned().collect(),
        removed: have.difference(&want).cloned().collect(),
    }
}

/// Make the Gatekin firewall rules block exactly `programs`.
#[cfg(windows)]
pub fn apply_network_block(programs: &[String]) -> Result<FirewallChange> {
    let current = imp::blocked_programs()?;
    let change = diff(&current, programs);
    for program in &change.removed {
        imp::remove(program)?;
    }
    for program in &change.added {
        imp::add(program)?;
    }
    Ok(change)
}

#[cfg(not(windows))]
pub fn apply_network_block(programs: &[String]) -> Result<FirewallChange> {
    if !programs.is_empty() {
        tracing::debug!("per-app network block is Windows only");
    }
    Ok(FirewallChange::default())
}

#[cfg(windows)]
mod imp {
    use super::RULE_GROUP;
    use anyhow::{Context, Result, bail};
    use std::process::Command;

    fn powershell(script: &str) -> Result<String> {
        let out = Command::new("powershell.exe")
            .args(["-NoProfile", "-NonInteractive", "-Command", script])
            .output()
            .context("could not run PowerShell")?;
        if !out.status.success() {
            bail!(
                "PowerShell failed: {}",
                String::from_utf8_lossy(&out.stderr).trim()
            );
        }
        Ok(String::from_utf8_lossy(&out.stdout).into_owned())
    }

    /// Programs blocked by a rule in our group (paths are already validated, no quotes).
    pub fn blocked_programs() -> Result<Vec<String>> {
        let out = powershell(&format!(
            "Get-NetFirewallRule -Group '{RULE_GROUP}' -ErrorAction SilentlyContinue | Get-NetFirewallApplicationFilter | ForEach-Object {{ $_.Program }}"
        ))?;
        let mut programs: Vec<String> = out
            .lines()
            .map(|l| l.trim().to_string())
            .filter(|l| !l.is_empty())
            .collect();
        programs.sort();
        programs.dedup();
        Ok(programs)
    }

    pub fn add(program: &str) -> Result<()> {
        powershell(&format!(
            "foreach ($d in 'Outbound','Inbound') {{ New-NetFirewallRule -DisplayName \"Gatekin: block $d '{program}'\" -Group '{RULE_GROUP}' -Direction $d -Program '{program}' -Action Block -Profile Any | Out-Null }}"
        ))
        .map(|_| ())
    }

    pub fn remove(program: &str) -> Result<()> {
        powershell(&format!(
            "Get-NetFirewallRule -Group '{RULE_GROUP}' | Where-Object {{ ($_ | Get-NetFirewallApplicationFilter).Program -eq '{program}' }} | Remove-NetFirewallRule"
        ))
        .map(|_| ())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn normalizes_and_rejects_unsafe_paths() {
        assert_eq!(
            normalize_program(" C:/Games/Steam.EXE ").as_deref(),
            Some(r"c:\games\steam.exe")
        );
        assert_eq!(
            normalize_program(r"%ProgramFiles%\x.exe").as_deref(),
            Some(r"%programfiles%\x.exe")
        );
        assert_eq!(normalize_program("steam.exe"), None);
        assert_eq!(normalize_program(r"C:\a'; Remove-Item C:\ -r; '.exe"), None);
    }

    #[test]
    fn diff_adds_missing_and_removes_extra() {
        let change = diff(
            &[r"c:\old.exe".into(), r"c:\keep.exe".into()],
            &[r"C:\Keep.exe".into(), r"C:\new.exe".into()],
        );
        assert_eq!(change.added, vec![r"c:\new.exe".to_string()]);
        assert_eq!(change.removed, vec![r"c:\old.exe".to_string()]);
    }
}
