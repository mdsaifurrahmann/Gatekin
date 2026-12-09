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
        }
    }
}
