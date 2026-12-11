//! Windows App Control (WDAC) as a preventive layer under the agent.
//!
//! The base policy is Microsoft's DefaultWindows template (Windows and
//! Microsoft-signed code) with supplemental policies allowed. The supplemental
//! policy lists the files Gatekin has approved, as FilePublisher rules with a
//! hash fallback, plus Gatekin's own install folder so the agent is never
//! blocked. WDAC hashes are Authenticode hashes, so rules are built on the
//! computer from the real files rather than from the policy's SHA-256 values.

use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

/// Fixed ids so each deployment replaces the previous one.
pub const BASE_POLICY_ID: &str = "{6A1D7E0C-3F1B-4C8E-9B57-0D2E5A4C1B11}";
pub const SUPPLEMENTAL_POLICY_ID: &str = "{6A1D7E0C-3F1B-4C8E-9B57-0D2E5A4C1B12}";

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum WdacMode {
    #[default]
    Off,
    Audit,
    Enforce,
}

#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct WdacPolicy {
    #[serde(default)]
    pub mode: WdacMode,
}

/// What to deploy: the mode, Gatekin's install folder and approved files.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct WdacPlan {
    pub mode: WdacMode,
    pub install_dir: String,
    pub files: Vec<String>,
}

impl WdacPlan {
    pub fn new(mode: WdacMode, install_dir: &str, files: &[String]) -> Self {
        let mut files: Vec<String> = files.iter().filter(|f| safe(f)).cloned().collect();
        files.sort_by_key(|f| f.to_lowercase());
        files.dedup_by(|a, b| a.eq_ignore_ascii_case(b));
        WdacPlan {
            mode,
            install_dir: install_dir.trim_end_matches('\\').to_string(),
            files,
        }
    }

    /// Changes whenever a redeploy is needed.
    pub fn fingerprint(&self) -> String {
        let mut hasher = Sha256::new();
        hasher.update(format!("{:?}\n{}\n", self.mode, self.install_dir));
        for file in &self.files {
            hasher.update(file.to_lowercase());
            hasher.update(b"\n");
        }
        hex::encode(hasher.finalize())
    }

    /// PowerShell that builds both policies in `work_dir` and deploys them with CiTool.
    pub fn deploy_script(&self, work_dir: &str) -> Option<String> {
        if self.mode == WdacMode::Off || !safe(work_dir) || !safe(&self.install_dir) {
            return None;
        }
        let files = self
            .files
            .iter()
            .map(|f| quote(f))
            .collect::<Vec<_>>()
            .join(",");
        let audit = if self.mode == WdacMode::Audit {
            "Set-RuleOption -FilePath $base -Option 3"
        } else {
            "Set-RuleOption -FilePath $base -Option 3 -Delete"
        };
        Some(format!(
            r#"$ErrorActionPreference = 'Stop'
$dir = {work}
New-Item -ItemType Directory -Force -Path $dir | Out-Null
$base = Join-Path $dir 'base.xml'
$supp = Join-Path $dir 'supplemental.xml'
Copy-Item "$env:windir\schemas\CodeIntegrity\ExamplePolicies\DefaultWindows_Audit.xml" $base -Force
Set-CIPolicyIdInfo -FilePath $base -PolicyName 'Gatekin base' -ResetPolicyID | Out-Null
[xml]$x = Get-Content $base; $x.SiPolicy.PolicyID = '{base_id}'; $x.SiPolicy.BasePolicyID = '{base_id}'; $x.Save($base)
Set-RuleOption -FilePath $base -Option 17
{audit}
$rules = @(New-CIPolicyRule -FilePathRule ({install} + '\*'))
foreach ($f in @({files})) {{
    if (Test-Path -LiteralPath $f) {{ $rules += New-CIPolicyRule -DriverFilePath $f -Level FilePublisher -Fallback Hash -UserWriteablePaths }}
}}
New-CIPolicy -Rules $rules -FilePath $supp -UserPEs -MultiplePolicyFormat | Out-Null
Set-CIPolicyIdInfo -FilePath $supp -PolicyName 'Gatekin approved apps' -SupplementsBasePolicyID '{base_id}' | Out-Null
[xml]$y = Get-Content $supp; $y.SiPolicy.PolicyID = '{supp_id}'; $y.Save($supp)
ConvertFrom-CIPolicy -XmlFilePath $base -BinaryFilePath (Join-Path $dir 'base.cip') | Out-Null
ConvertFrom-CIPolicy -XmlFilePath $supp -BinaryFilePath (Join-Path $dir 'supplemental.cip') | Out-Null
CiTool.exe --update-policy (Join-Path $dir 'base.cip') -json | Out-Null
CiTool.exe --update-policy (Join-Path $dir 'supplemental.cip') -json | Out-Null
"#,
            work = quote(work_dir),
            install = quote(&self.install_dir),
            base_id = BASE_POLICY_ID,
            supp_id = SUPPLEMENTAL_POLICY_ID,
        ))
    }
}

/// PowerShell that removes both Gatekin policies, supplemental first.
pub fn remove_script() -> String {
    format!(
        "foreach ($id in '{SUPPLEMENTAL_POLICY_ID}','{BASE_POLICY_ID}') {{ CiTool.exe --remove-policy $id -json | Out-Null }}"
    )
}

/// Paths we put into a script: no line breaks or nulls; quotes are escaped by [`quote`].
fn safe(path: &str) -> bool {
    !path.is_empty() && !path.contains(['\n', '\r', '\0'])
}

/// A PowerShell single-quoted literal.
fn quote(text: &str) -> String {
    format!("'{}'", text.replace('\'', "''"))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn plan(mode: WdacMode, files: &[&str]) -> WdacPlan {
        let files: Vec<String> = files.iter().map(|f| f.to_string()).collect();
        WdacPlan::new(mode, r"C:\Program Files\Gatekin\", &files)
    }

    #[test]
    fn off_deploys_nothing_and_modes_differ() {
        assert!(plan(WdacMode::Off, &[]).deploy_script(r"C:\x").is_none());
        let audit = plan(WdacMode::Audit, &[])
            .deploy_script(r"C:\x")
            .unwrap_or_default();
        let enforce = plan(WdacMode::Enforce, &[])
            .deploy_script(r"C:\x")
            .unwrap_or_default();
        assert!(audit.contains("-Option 3\n") && !audit.contains("-Option 3 -Delete"));
        assert!(enforce.contains("-Option 3 -Delete"));
        assert!(enforce.contains(r"'C:\Program Files\Gatekin' + '\*'"));
        assert!(
            enforce.contains(SUPPLEMENTAL_POLICY_ID)
                && enforce.contains("CiTool.exe --update-policy")
        );
    }

    #[test]
    fn quotes_paths_and_drops_unsafe_ones() {
        let p = plan(
            WdacMode::Audit,
            &[
                r"C:\Apps\O'Brien\tool.exe",
                "C:\\evil\n.exe",
                r"c:\apps\o'brien\TOOL.exe",
            ],
        );
        assert_eq!(p.files.len(), 1);
        let script = p.deploy_script(r"C:\x").unwrap_or_default();
        assert!(script.contains(r"'C:\Apps\O''Brien\tool.exe'"));
        assert!(!script.contains("evil"));
    }

    #[test]
    fn fingerprint_tracks_mode_and_files_but_not_case_or_order() {
        let a = plan(WdacMode::Audit, &[r"C:\a.exe", r"C:\b.exe"]);
        let b = plan(WdacMode::Audit, &[r"c:\B.exe", r"C:\a.exe"]);
        assert_eq!(a.fingerprint(), b.fingerprint());
        assert_ne!(
            a.fingerprint(),
            plan(WdacMode::Enforce, &[r"C:\a.exe", r"C:\b.exe"]).fingerprint()
        );
        assert_ne!(
            a.fingerprint(),
            plan(WdacMode::Audit, &[r"C:\a.exe"]).fingerprint()
        );
    }
}
