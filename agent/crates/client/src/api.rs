use gatekin_core::SignedBundle;
use rand::RngCore;
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use crate::config::AgentConfig;
use crate::outbox::AgentEvent;
use crate::signing;

#[derive(Debug, thiserror::Error)]
pub enum ApiError {
    #[error("server rejected the request ({status}): {body}")]
    Status { status: u16, body: String },
    #[error("server unreachable: {0}")]
    Transport(String),
    #[error("unexpected response: {0}")]
    Decode(String),
    #[error("invalid server url: {0}")]
    Url(String),
}

impl ApiError {
    pub fn is_auth(&self) -> bool {
        matches!(
            self,
            ApiError::Status {
                status: 401 | 403,
                ..
            }
        )
    }

    /// The server understood the request and refused its content (422).
    pub fn is_invalid(&self) -> bool {
        matches!(self, ApiError::Status { status: 422, .. })
    }
}

#[derive(Debug, Serialize)]
pub struct EnrollRequest<'a> {
    pub token: &'a str,
    pub hostname: &'a str,
    pub os: &'a str,
    pub os_version: Option<&'a str>,
    pub arch: &'a str,
    pub agent_version: &'a str,
}

#[derive(Debug, Deserialize)]
pub struct EnrollResponse {
    pub device_id: String,
    pub device_secret: String,
    pub public_key: String,
    pub poll_interval: u64,
}

#[derive(Debug, Serialize, Default)]
pub struct SyncReport {
    pub hostname: Option<String>,
    pub os_version: Option<String>,
    pub agent_version: String,
    pub mode: Option<String>,
    pub policy_hash: Option<String>,
    pub logged_in_user: Option<String>,
    pub requests: Vec<String>,
    /// Such as `macos-aarch64`; tells the server which release to offer.
    pub platform: Option<String>,
}

/// A newer signed agent release the server offers.
#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct UpdateOffer {
    pub version: String,
    pub platform: String,
    pub sha256: String,
    pub signature: String,
    pub size: u64,
    pub url: String,
}

#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct RequestDecision {
    pub id: String,
    pub status: String,
    pub note: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct SyncResponse {
    pub poll_interval: u64,
    pub policy: Option<SignedBundle>,
    pub policy_hash: String,
    #[serde(default)]
    pub requests: Vec<RequestDecision>,
    #[serde(default)]
    pub update: Option<UpdateOffer>,
}

#[derive(Debug, Serialize)]
pub struct NewRequest<'a> {
    pub uuid: &'a str,
    pub username: Option<&'a str>,
    pub path: &'a str,
    pub sha256: &'a str,
    pub publisher: Option<&'a str>,
    pub reason: Option<&'a str>,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct SoftwareItem {
    pub name: String,
    pub version: Option<String>,
    pub publisher: Option<String>,
    pub bundle_id: Option<String>,
    pub path: Option<String>,
}

impl SoftwareItem {
    pub fn fingerprint(items: &[SoftwareItem]) -> String {
        use sha2::{Digest, Sha256};
        let mut hasher = Sha256::new();
        for item in items {
            hasher.update(serde_json::to_vec(item).unwrap_or_default());
            hasher.update([0]);
        }
        hex::encode(hasher.finalize())
    }
}

#[derive(Debug, Deserialize)]
struct Accepted {
    accepted: Vec<String>,
}

pub struct Client {
    http: ureq::Agent,
    base: url::Url,
    config: Option<AgentConfig>,
}

impl Client {
    pub fn new(server_url: &str, config: Option<AgentConfig>) -> Result<Self, ApiError> {
        let mut base = url::Url::parse(server_url).map_err(|e| ApiError::Url(e.to_string()))?;
        if !base.path().ends_with('/') {
            base.set_path(&format!("{}/", base.path()));
        }
        let http = ureq::AgentBuilder::new()
            .timeout_connect(Duration::from_secs(10))
            .timeout(Duration::from_secs(30))
            .user_agent(concat!("gatekin-agent/", env!("CARGO_PKG_VERSION")))
            .build();
        Ok(Client { http, base, config })
    }

    pub fn from_config(config: AgentConfig) -> Result<Self, ApiError> {
        let url = config.server_url.clone();
        Self::new(&url, Some(config))
    }

    pub fn enroll(&self, request: &EnrollRequest) -> Result<AgentConfig, ApiError> {
        let url = self.url("api/agent/v1/enroll")?;
        let body = serde_json::to_vec(request).map_err(|e| ApiError::Decode(e.to_string()))?;
        let response: EnrollResponse = self.send("POST", &url, Some(body), false)?;
        Ok(AgentConfig {
            server_url: self.base.as_str().trim_end_matches('/').to_string(),
            device_id: response.device_id,
            device_secret: response.device_secret,
            public_key: response.public_key,
            poll_interval: response.poll_interval,
        })
    }

    pub fn sync(&self, report: &SyncReport) -> Result<SyncResponse, ApiError> {
        self.post_json("api/agent/v1/sync", report)
    }

    pub fn send_events(&self, events: &[AgentEvent]) -> Result<Vec<String>, ApiError> {
        #[derive(Serialize)]
        struct Batch<'a> {
            events: &'a [AgentEvent],
        }
        let accepted: Accepted = self.post_json("api/agent/v1/events", &Batch { events })?;
        Ok(accepted.accepted)
    }

    pub fn send_inventory(
        &self,
        software: &[SoftwareItem],
        hardening: &std::collections::BTreeMap<&'static str, bool>,
    ) -> Result<(), ApiError> {
        #[derive(Serialize)]
        struct Inventory<'a> {
            software: &'a [SoftwareItem],
            hardening: &'a std::collections::BTreeMap<&'static str, bool>,
        }
        #[derive(Deserialize)]
        struct Ack {}
        let _: Ack = self.post_json(
            "api/agent/v1/inventory",
            &Inventory {
                software,
                hardening,
            },
        )?;
        Ok(())
    }

    pub fn create_request(&self, request: &NewRequest) -> Result<RequestDecision, ApiError> {
        self.post_json("api/agent/v1/requests", request)
    }

    /// Download a release to `dest`, refusing anything larger than `max_bytes`.
    pub fn download(
        &self,
        path: &str,
        dest: &std::path::Path,
        max_bytes: u64,
    ) -> Result<u64, ApiError> {
        let url = self.url(path.trim_start_matches('/'))?;
        let request = self.prepare("GET", &url, &[], true)?;
        let response = match request.call() {
            Ok(response) => response,
            Err(ureq::Error::Status(status, response)) => {
                return Err(ApiError::Status {
                    status,
                    body: response
                        .into_string()
                        .unwrap_or_default()
                        .chars()
                        .take(500)
                        .collect(),
                });
            }
            Err(e) => return Err(ApiError::Transport(e.to_string())),
        };
        let mut file =
            std::fs::File::create(dest).map_err(|e| ApiError::Transport(e.to_string()))?;
        let copied = std::io::copy(
            &mut std::io::Read::take(response.into_reader(), max_bytes + 1),
            &mut file,
        )
        .map_err(|e| ApiError::Transport(e.to_string()))?;
        if copied > max_bytes {
            let _ = std::fs::remove_file(dest);
            return Err(ApiError::Decode("release is larger than announced".into()));
        }
        Ok(copied)
    }

    fn post_json<T: Serialize, R: DeserializeOwned>(
        &self,
        path: &str,
        payload: &T,
    ) -> Result<R, ApiError> {
        let url = self.url(path)?;
        let body = serde_json::to_vec(payload).map_err(|e| ApiError::Decode(e.to_string()))?;
        self.send("POST", &url, Some(body), true)
    }

    fn url(&self, path: &str) -> Result<url::Url, ApiError> {
        self.base
            .join(path)
            .map_err(|e| ApiError::Url(e.to_string()))
    }

    fn send<R: DeserializeOwned>(
        &self,
        method: &str,
        url: &url::Url,
        body: Option<Vec<u8>>,
        signed: bool,
    ) -> Result<R, ApiError> {
        let body = body.unwrap_or_default();
        let request = self.prepare(method, url, &body, signed)?;

        match request.send_bytes(&body) {
            Ok(response) => response
                .into_json::<R>()
                .map_err(|e| ApiError::Decode(e.to_string())),
            Err(ureq::Error::Status(status, response)) => Err(ApiError::Status {
                status,
                body: response
                    .into_string()
                    .unwrap_or_default()
                    .chars()
                    .take(500)
                    .collect(),
            }),
            Err(e) => Err(ApiError::Transport(e.to_string())),
        }
    }

    fn prepare(
        &self,
        method: &str,
        url: &url::Url,
        body: &[u8],
        signed: bool,
    ) -> Result<ureq::Request, ApiError> {
        let mut request = self
            .http
            .request_url(method, url)
            .set("Accept", "application/json")
            .set("Content-Type", "application/json");

        if signed {
            let config = self
                .config
                .as_ref()
                .ok_or_else(|| ApiError::Url("agent is not enrolled".into()))?;
            let timestamp = SystemTime::now()
                .duration_since(UNIX_EPOCH)
                .map(|d| d.as_secs())
                .unwrap_or_default()
                .to_string();
            let mut nonce = [0u8; 16];
            rand::thread_rng().fill_bytes(&mut nonce);
            let nonce = hex::encode(nonce);
            let signature = signing::sign(
                &config.device_secret,
                method,
                url.path(),
                &timestamp,
                &nonce,
                body,
            );
            request = request
                .set("X-Gatekin-Device", &config.device_id)
                .set("X-Gatekin-Timestamp", &timestamp)
                .set("X-Gatekin-Nonce", &nonce)
                .set("X-Gatekin-Signature", &signature);
        }

        Ok(request)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use mockito::Matcher;

    fn config(server: &str) -> AgentConfig {
        AgentConfig {
            server_url: server.into(),
            device_id: "device-1".into(),
            device_secret: "secret".into(),
            public_key: "k".into(),
            poll_interval: 60,
        }
    }

    #[test]
    fn enrolls_and_builds_a_config() -> anyhow::Result<()> {
        let mut server = mockito::Server::new();
        let mock = server
            .mock("POST", "/api/agent/v1/enroll")
            .match_body(Matcher::PartialJson(
                serde_json::json!({"token": "gk_x", "os": "macos"}),
            ))
            .with_status(201)
            .with_body(
                r#"{"device_id":"d","device_secret":"s","public_key":"pk","poll_interval":30}"#,
            )
            .create();

        let client = Client::new(&server.url(), None)?;
        let config = client.enroll(&EnrollRequest {
            token: "gk_x",
            hostname: "MBP",
            os: "macos",
            os_version: None,
            arch: "arm64",
            agent_version: "0.1.0",
        })?;

        mock.assert();
        assert_eq!(config.device_id, "d");
        assert_eq!(config.poll_interval, 30);
        assert_eq!(config.server_url, server.url());
        Ok(())
    }

    #[test]
    fn signs_requests_with_device_headers() -> anyhow::Result<()> {
        let mut server = mockito::Server::new();
        let mock = server
            .mock("POST", "/api/agent/v1/sync")
            .match_header("X-Gatekin-Device", "device-1")
            .match_header("X-Gatekin-Signature", Matcher::Regex("^[0-9a-f]{64}$".into()))
            .match_header("X-Gatekin-Nonce", Matcher::Regex("^[0-9a-f]{32}$".into()))
            .with_body(r#"{"poll_interval":5,"policy":null,"policy_hash":"h","requests":[{"id":"r","status":"approved","note":null}]}"#)
            .create();

        let response = Client::from_config(config(&server.url()))?.sync(&SyncReport::default())?;

        mock.assert();
        assert_eq!(response.poll_interval, 5);
        assert_eq!(response.requests[0].status, "approved");
        Ok(())
    }

    #[test]
    fn keeps_a_path_prefix_for_subdirectory_installs() -> anyhow::Result<()> {
        let mut server = mockito::Server::new();
        let mock = server
            .mock("POST", "/gatekin/api/agent/v1/sync")
            .with_body(r#"{"poll_interval":60,"policy":null,"policy_hash":"h"}"#)
            .create();

        Client::from_config(config(&format!("{}/gatekin", server.url())))?
            .sync(&SyncReport::default())?;
        mock.assert();
        Ok(())
    }

    #[test]
    fn surfaces_auth_failures() -> anyhow::Result<()> {
        let mut server = mockito::Server::new();
        server
            .mock("POST", "/api/agent/v1/sync")
            .with_status(401)
            .with_body(r#"{"error":"bad_signature"}"#)
            .create();

        let error = Client::from_config(config(&server.url()))?
            .sync(&SyncReport::default())
            .err();
        assert!(error.is_some_and(|e| e.is_auth()));
        Ok(())
    }

    #[test]
    fn reports_unreachable_servers_as_transport_errors() -> anyhow::Result<()> {
        let error = Client::from_config(config("http://127.0.0.1:9"))?
            .sync(&SyncReport::default())
            .err();
        assert!(matches!(error, Some(ApiError::Transport(_))));
        Ok(())
    }
}
