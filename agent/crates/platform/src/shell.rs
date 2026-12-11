//! Running PowerShell scripts on Windows.

use anyhow::Result;

/// Run a script with Windows PowerShell and return its standard output.
#[cfg(windows)]
pub fn powershell(script: &str) -> Result<String> {
    use anyhow::{Context, bail};
    let out = std::process::Command::new("powershell.exe")
        .args([
            "-NoProfile",
            "-NonInteractive",
            "-ExecutionPolicy",
            "Bypass",
            "-Command",
            script,
        ])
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

#[cfg(not(windows))]
pub fn powershell(_script: &str) -> Result<String> {
    anyhow::bail!("PowerShell is only available on Windows")
}
