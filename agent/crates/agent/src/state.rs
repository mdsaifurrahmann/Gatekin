use anyhow::{Context, Result};
use gatekin_client::{AgentConfig, AgentEvent, Outbox};
use gatekin_core::{Policy, SignedBundle};
use std::path::{Path, PathBuf};
use std::sync::mpsc::Sender;
use std::sync::{Mutex, MutexGuard, RwLock, RwLockReadGuard, RwLockWriteGuard};

pub struct Active {
    pub policy: Policy,
    pub hash: Option<String>,
}

pub struct Shared {
    pub data_dir: PathBuf,
    pub config: AgentConfig,
    active: RwLock<Active>,
    outbox: Mutex<Outbox>,
    wake: Mutex<Sender<()>>,
}

pub fn read<T>(lock: &RwLock<T>) -> RwLockReadGuard<'_, T> {
    lock.read().unwrap_or_else(|e| e.into_inner())
}

pub fn write<T>(lock: &RwLock<T>) -> RwLockWriteGuard<'_, T> {
    lock.write().unwrap_or_else(|e| e.into_inner())
}

pub fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|e| e.into_inner())
}

pub fn outbox_path(data_dir: &Path) -> PathBuf {
    data_dir.join("agent.db")
}

fn bundle_path(data_dir: &Path) -> PathBuf {
    data_dir.join("policy.json")
}

pub fn load_config(data_dir: &Path) -> Result<AgentConfig> {
    AgentConfig::load(data_dir)?.with_context(|| {
        format!(
            "this computer is not enrolled yet (no config in {})",
            data_dir.display()
        )
    })
}

pub fn load_cached_policy(data_dir: &Path, config: &AgentConfig) -> Active {
    let cached = std::fs::read_to_string(bundle_path(data_dir))
        .ok()
        .and_then(|text| serde_json::from_str::<SignedBundle>(&text).ok())
        .and_then(
            |bundle| match bundle.verify(&config.public_key, &config.device_id) {
                Ok(policy) => Some(Active {
                    policy,
                    hash: Some(bundle.hash),
                }),
                Err(e) => {
                    tracing::warn!("ignoring cached policy: {e}");
                    None
                }
            },
        );
    cached.unwrap_or_else(|| Active {
        policy: Policy::fallback(&config.device_id),
        hash: None,
    })
}

impl Shared {
    pub fn new(data_dir: PathBuf, config: AgentConfig, wake: Sender<()>) -> Result<Self> {
        let active = load_cached_policy(&data_dir, &config);
        let outbox = Outbox::open(&outbox_path(&data_dir))?;
        Ok(Shared {
            data_dir,
            config,
            active: RwLock::new(active),
            outbox: Mutex::new(outbox),
            wake: Mutex::new(wake),
        })
    }

    pub fn active(&self) -> RwLockReadGuard<'_, Active> {
        read(&self.active)
    }

    pub fn outbox(&self) -> MutexGuard<'_, Outbox> {
        lock(&self.outbox)
    }

    pub fn wake(&self) {
        let _ = lock(&self.wake).send(());
    }

    pub fn record(&self, event: &AgentEvent) {
        if let Err(e) = self.outbox().push(event) {
            tracing::error!("could not store event: {e:#}");
        }
    }

    pub fn apply_bundle(&self, bundle: &SignedBundle) -> Result<()> {
        let policy = bundle.verify(&self.config.public_key, &self.config.device_id)?;
        let tmp = bundle_path(&self.data_dir).with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec(bundle)?)?;
        std::fs::rename(&tmp, bundle_path(&self.data_dir))?;
        let mut active = write(&self.active);
        tracing::info!(
            mode = policy.mode.as_str(),
            rules = policy.rules.len(),
            "policy updated"
        );
        *active = Active {
            policy,
            hash: Some(bundle.hash.clone()),
        };
        Ok(())
    }

    /// When a break-glass unlock is active, the time it ends.
    pub fn unlocked_until(&self) -> Option<jiff::Timestamp> {
        self.outbox()
            .get_state("unlocked_until")
            .ok()
            .flatten()
            .and_then(|t| t.parse::<jiff::Timestamp>().ok())
            .filter(|until| *until > jiff::Timestamp::now())
    }

    pub fn released(&self) -> bool {
        self.outbox()
            .get_state("released")
            .ok()
            .flatten()
            .as_deref()
            == Some("1")
    }
}
