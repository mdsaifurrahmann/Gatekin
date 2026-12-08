use std::path::PathBuf;

pub const AGENT_SERVICE: &str = if cfg!(windows) {
    "GatekinAgent"
} else {
    "com.gatekin.agent"
};
pub const WATCHDOG_SERVICE: &str = if cfg!(windows) {
    "GatekinWatchdog"
} else {
    "com.gatekin.watchdog"
};

pub fn default_data_dir() -> PathBuf {
    if cfg!(windows) {
        PathBuf::from(std::env::var("ProgramData").unwrap_or_else(|_| "C:\\ProgramData".into()))
            .join("Gatekin")
    } else if cfg!(target_os = "macos") {
        PathBuf::from("/Library/Gatekin/data")
    } else {
        PathBuf::from("/var/lib/gatekin")
    }
}

pub fn install_dir() -> PathBuf {
    if cfg!(windows) {
        PathBuf::from(std::env::var("ProgramFiles").unwrap_or_else(|_| "C:\\Program Files".into()))
            .join("Gatekin")
    } else if cfg!(target_os = "macos") {
        PathBuf::from("/Library/Gatekin")
    } else {
        PathBuf::from("/opt/gatekin")
    }
}

pub fn installed_binary() -> PathBuf {
    let dir = install_dir();
    if cfg!(windows) {
        dir.join("gatekin.exe")
    } else {
        dir.join("bin").join("gatekin")
    }
}
