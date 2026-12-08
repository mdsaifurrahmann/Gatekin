use anyhow::{Context, Result};
use serde::{Deserialize, Serialize};
use std::fs;
use std::path::{Path, PathBuf};

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AgentConfig {
    pub server_url: String,
    pub device_id: String,
    pub device_secret: String,
    pub public_key: String,
    pub poll_interval: u64,
}

impl AgentConfig {
    pub fn path(data_dir: &Path) -> PathBuf {
        data_dir.join("agent.toml")
    }

    pub fn load(data_dir: &Path) -> Result<Option<Self>> {
        let path = Self::path(data_dir);
        if !path.exists() {
            return Ok(None);
        }
        let text =
            fs::read_to_string(&path).with_context(|| format!("reading {}", path.display()))?;
        Ok(Some(toml::from_str(&text).context("parsing agent.toml")?))
    }

    pub fn save(&self, data_dir: &Path) -> Result<()> {
        fs::create_dir_all(data_dir)?;
        let path = Self::path(data_dir);
        let tmp = path.with_extension("toml.tmp");
        fs::write(&tmp, toml::to_string_pretty(self)?)?;
        restrict(&tmp)?;
        fs::rename(&tmp, &path)?;
        Ok(())
    }
}

#[cfg(unix)]
fn restrict(path: &Path) -> Result<()> {
    use std::os::unix::fs::PermissionsExt;
    fs::set_permissions(path, fs::Permissions::from_mode(0o600))?;
    Ok(())
}

#[cfg(not(unix))]
fn restrict(_path: &Path) -> Result<()> {
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn round_trips_through_disk_with_private_permissions() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let config = AgentConfig {
            server_url: "https://gatekin.example".into(),
            device_id: "d".into(),
            device_secret: "s".into(),
            public_key: "k".into(),
            poll_interval: 60,
        };
        config.save(dir.path())?;

        assert_eq!(AgentConfig::load(dir.path())?, Some(config));
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let mode = fs::metadata(AgentConfig::path(dir.path()))?
                .permissions()
                .mode();
            assert_eq!(mode & 0o777, 0o600);
        }
        Ok(())
    }

    #[test]
    fn missing_config_is_none() -> Result<()> {
        let dir = tempfile::tempdir()?;
        assert_eq!(AgentConfig::load(dir.path())?, None);
        Ok(())
    }
}
