use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::fs::File;
use std::io::{self, Read};
use std::path::{Path, PathBuf};

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Identity {
    pub path: PathBuf,
    pub sha256: String,
    pub publisher: Option<String>,
    pub team_id: Option<String>,
}

impl Identity {
    pub fn matches_publisher(&self, value: &str) -> bool {
        let value = normalize_publisher(value);
        [self.team_id.as_deref(), self.publisher.as_deref()]
            .into_iter()
            .flatten()
            .any(|candidate| candidate.eq_ignore_ascii_case(value))
    }

    pub fn display_publisher(&self) -> Option<String> {
        match (&self.publisher, &self.team_id) {
            (Some(p), Some(t)) if !p.contains(t.as_str()) => Some(format!("{p} ({t})")),
            (Some(p), _) => Some(p.clone()),
            (None, Some(t)) => Some(t.clone()),
            (None, None) => None,
        }
    }
}

pub fn normalize_publisher(value: &str) -> &str {
    let value = value.trim();
    let value = value
        .strip_prefix("CN=")
        .or_else(|| value.strip_prefix("cn="))
        .unwrap_or(value);
    value.trim_matches('"').trim()
}

pub fn sha256_file(path: &Path) -> io::Result<String> {
    let mut file = File::open(path)?;
    let mut hasher = Sha256::new();
    let mut buf = vec![0u8; 64 * 1024];
    loop {
        let n = file.read(&mut buf)?;
        if n == 0 {
            break;
        }
        hasher.update(&buf[..n]);
    }
    Ok(hex::encode(hasher.finalize()))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::io::Write;

    #[test]
    fn hashes_files_in_streaming_chunks() -> io::Result<()> {
        let mut file = tempfile::NamedTempFile::new()?;
        file.write_all(&vec![b'a'; 200_000])?;

        assert_eq!(
            sha256_file(file.path())?,
            hex::encode(Sha256::digest(vec![b'a'; 200_000]))
        );
        Ok(())
    }

    #[test]
    fn matches_publisher_by_team_id_or_name() {
        let identity = Identity {
            path: "/Applications/Slack.app".into(),
            sha256: String::new(),
            publisher: Some("Slack Technologies, Inc.".into()),
            team_id: Some("BQR82RBBHL".into()),
        };

        assert!(identity.matches_publisher("bqr82rbbhl"));
        assert!(identity.matches_publisher("Slack Technologies, Inc."));
        assert!(!identity.matches_publisher("Slack"));
        assert!(identity.matches_publisher("CN=\"Slack Technologies, Inc.\""));
        assert!(identity.matches_publisher("  cn=Slack Technologies, Inc. "));
        assert_eq!(
            identity.display_publisher().as_deref(),
            Some("Slack Technologies, Inc. (BQR82RBBHL)")
        );
    }
}
