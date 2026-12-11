use jiff::Timestamp;
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Mode {
    Learning,
    Monitor,
    Secure,
    Installation,
}

impl Mode {
    pub fn as_str(self) -> &'static str {
        match self {
            Mode::Learning => "learning",
            Mode::Monitor => "monitor",
            Mode::Secure => "secure",
            Mode::Installation => "installation",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Effect {
    Allow,
    Deny,
    /// Allowed, and may be run with admin rights through `gatekin elevate`.
    Elevate,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Matcher {
    Sha256,
    Publisher,
    Path,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Rule {
    pub id: i64,
    pub scope: String,
    pub matcher: Matcher,
    pub value: String,
    pub signer: Option<String>,
    pub effect: Effect,
    pub expires_at: Option<Timestamp>,
}

impl Rule {
    pub fn is_active(&self, now: Timestamp) -> bool {
        self.expires_at.is_none_or(|at| at > now)
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Policy {
    pub v: u32,
    pub computer: String,
    pub mode: Mode,
    pub rules: Vec<Rule>,
    #[serde(default)]
    pub web: WebPolicy,
    #[serde(default)]
    pub storage: StoragePolicy,
    #[serde(default)]
    pub ringfence: Vec<crate::ringfence::RingfenceRule>,
    /// Programs (full paths) cut off from the network.
    #[serde(default)]
    pub network_block: Vec<String>,
    #[serde(default)]
    pub wdac: crate::wdac::WdacPolicy,
}

/// What happens when a removable storage device is connected.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum StorageMode {
    #[default]
    Allow,
    ReadOnly,
    Block,
}

impl StorageMode {
    pub fn as_str(self) -> &'static str {
        match self {
            StorageMode::Allow => "allow",
            StorageMode::ReadOnly => "read_only",
            StorageMode::Block => "block",
        }
    }
}

#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct StoragePolicy {
    #[serde(default)]
    pub mode: StorageMode,
    /// Device ids that are always allowed, whatever the mode.
    #[serde(default)]
    pub allowed: Vec<String>,
}

impl StoragePolicy {
    pub fn decide(&self, device_id: &str) -> StorageMode {
        if self
            .allowed
            .iter()
            .any(|a| a.eq_ignore_ascii_case(device_id))
        {
            StorageMode::Allow
        } else {
            self.mode
        }
    }
}

/// Domains the agent blocks through the managed section of the hosts file.
#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct WebPolicy {
    #[serde(default)]
    pub block: Vec<String>,
}

impl Policy {
    pub fn uses_signers(&self) -> bool {
        self.rules
            .iter()
            .any(|r| r.matcher == Matcher::Publisher || r.signer.is_some())
    }

    pub fn fallback(computer: &str) -> Self {
        Policy {
            v: 1,
            computer: computer.to_string(),
            mode: Mode::Learning,
            rules: Vec::new(),
            web: WebPolicy::default(),
            storage: StoragePolicy::default(),
            ringfence: Vec::new(),
            network_block: Vec::new(),
            wdac: Default::default(),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn allowed_devices_skip_the_storage_mode() {
        let policy = StoragePolicy {
            mode: StorageMode::Block,
            allowed: vec!["ABC-1".into()],
        };
        assert_eq!(policy.decide("abc-1"), StorageMode::Allow);
        assert_eq!(policy.decide("other"), StorageMode::Block);
    }

    #[test]
    fn older_bundles_without_storage_allow_everything() {
        let policy: Policy =
            serde_json::from_str(r#"{"v":1,"computer":"c","mode":"secure","rules":[]}"#)
                .expect("parses");
        assert_eq!(policy.storage.decide("any"), StorageMode::Allow);
    }
}
