use anyhow::Result;
use chrono::{DateTime, Utc};
use rusqlite::{Connection, OptionalExtension, params};
use serde::{Deserialize, Serialize};
use std::path::Path;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct AgentEvent {
    pub uuid: String,
    #[serde(rename = "type")]
    pub kind: String,
    pub action: Option<String>,
    pub severity: String,
    pub occurred_at: DateTime<Utc>,
    pub username: Option<String>,
    pub path: Option<String>,
    pub sha256: Option<String>,
    pub publisher: Option<String>,
    pub data: Option<serde_json::Value>,
}

impl AgentEvent {
    pub fn new(kind: &str) -> Self {
        AgentEvent {
            uuid: uuid::Uuid::new_v4().to_string(),
            kind: kind.into(),
            action: None,
            severity: "info".into(),
            occurred_at: Utc::now(),
            username: None,
            path: None,
            sha256: None,
            publisher: None,
            data: None,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PendingRequest {
    pub uuid: String,
    pub path: String,
    pub sha256: String,
    pub status: String,
    pub note: Option<String>,
    #[serde(default)]
    pub username: Option<String>,
    #[serde(default)]
    pub publisher: Option<String>,
    #[serde(default)]
    pub reason: Option<String>,
}

pub struct Outbox {
    db: Connection,
}

impl Outbox {
    pub fn open(path: &Path) -> Result<Self> {
        Self::init(Connection::open(path)?)
    }

    pub fn in_memory() -> Result<Self> {
        Self::init(Connection::open_in_memory()?)
    }

    fn init(db: Connection) -> Result<Self> {
        db.execute_batch(
            "PRAGMA journal_mode = WAL;
             PRAGMA busy_timeout = 5000;
             CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, uuid TEXT UNIQUE NOT NULL, body TEXT NOT NULL);
             CREATE TABLE IF NOT EXISTS requests (uuid TEXT PRIMARY KEY, path TEXT NOT NULL, sha256 TEXT NOT NULL, status TEXT NOT NULL, note TEXT, username TEXT, publisher TEXT, reason TEXT, created_at TEXT NOT NULL);
             CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value TEXT NOT NULL);",
        )?;
        Ok(Outbox { db })
    }

    pub fn push(&self, event: &AgentEvent) -> Result<()> {
        self.db.execute(
            "INSERT OR IGNORE INTO events (uuid, body) VALUES (?1, ?2)",
            params![event.uuid, serde_json::to_string(event)?],
        )?;
        Ok(())
    }

    pub fn pending(&self, limit: usize) -> Result<Vec<AgentEvent>> {
        let mut stmt = self
            .db
            .prepare("SELECT body FROM events ORDER BY id LIMIT ?1")?;
        let rows = stmt.query_map([limit as i64], |row| row.get::<_, String>(0))?;
        rows.map(|body| Ok(serde_json::from_str(&body?)?)).collect()
    }

    pub fn ack(&self, uuids: &[String]) -> Result<()> {
        let tx = self.db.unchecked_transaction()?;
        for uuid in uuids {
            tx.execute("DELETE FROM events WHERE uuid = ?1", [uuid])?;
        }
        tx.commit()?;
        Ok(())
    }

    pub fn len(&self) -> Result<usize> {
        Ok(self
            .db
            .query_row("SELECT COUNT(*) FROM events", [], |r| r.get::<_, i64>(0))?
            as usize)
    }

    pub fn is_empty(&self) -> Result<bool> {
        Ok(self.len()? == 0)
    }

    pub fn track_request(&self, request: &PendingRequest) -> Result<()> {
        self.db.execute(
            "INSERT OR REPLACE INTO requests (uuid, path, sha256, status, note, username, publisher, reason, created_at) VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9)",
            params![
                request.uuid,
                request.path,
                request.sha256,
                request.status,
                request.note,
                request.username,
                request.publisher,
                request.reason,
                Utc::now().to_rfc3339()
            ],
        )?;
        Ok(())
    }

    pub fn requests(&self) -> Result<Vec<PendingRequest>> {
        let mut stmt = self.db.prepare("SELECT uuid, path, sha256, status, note, username, publisher, reason FROM requests ORDER BY created_at DESC LIMIT 100")?;
        let rows = stmt.query_map([], |r| {
            Ok(PendingRequest {
                uuid: r.get(0)?,
                path: r.get(1)?,
                sha256: r.get(2)?,
                status: r.get(3)?,
                note: r.get(4)?,
                username: r.get(5)?,
                publisher: r.get(6)?,
                reason: r.get(7)?,
            })
        })?;
        Ok(rows.collect::<Result<_, _>>()?)
    }

    pub fn pending_request_ids(&self) -> Result<Vec<String>> {
        Ok(self
            .requests_with_status("pending")?
            .into_iter()
            .map(|r| r.uuid)
            .collect())
    }

    pub fn requests_with_status(&self, status: &str) -> Result<Vec<PendingRequest>> {
        Ok(self
            .requests()?
            .into_iter()
            .filter(|r| r.status == status)
            .collect())
    }

    pub fn resolve_request(&self, uuid: &str, status: &str, note: Option<&str>) -> Result<()> {
        self.db.execute(
            "UPDATE requests SET status = ?2, note = ?3 WHERE uuid = ?1",
            params![uuid, status, note],
        )?;
        Ok(())
    }

    pub fn get_state(&self, key: &str) -> Result<Option<String>> {
        Ok(self
            .db
            .query_row("SELECT value FROM state WHERE key = ?1", [key], |r| {
                r.get(0)
            })
            .optional()?)
    }

    pub fn set_state(&self, key: &str, value: &str) -> Result<()> {
        self.db.execute(
            "INSERT OR REPLACE INTO state (key, value) VALUES (?1, ?2)",
            params![key, value],
        )?;
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keeps_events_until_acknowledged() -> Result<()> {
        let outbox = Outbox::in_memory()?;
        let first = AgentEvent::new("execution");
        let second = AgentEvent::new("execution");
        outbox.push(&first)?;
        outbox.push(&second)?;
        outbox.push(&first)?;

        assert_eq!(outbox.len()?, 2);
        assert_eq!(outbox.pending(1)?, vec![first.clone()]);

        outbox.ack(&[first.uuid])?;
        assert_eq!(outbox.pending(10)?, vec![second]);
        Ok(())
    }

    #[test]
    fn survives_reopen() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let path = dir.path().join("gatekin.db");
        Outbox::open(&path)?.push(&AgentEvent::new("execution"))?;

        assert_eq!(Outbox::open(&path)?.len()?, 1);
        Ok(())
    }

    #[test]
    fn tracks_request_lifecycle() -> Result<()> {
        let outbox = Outbox::in_memory()?;
        outbox.track_request(&PendingRequest {
            uuid: "r1".into(),
            path: "/tmp/x".into(),
            sha256: "aa".into(),
            status: "queued".into(),
            note: None,
            username: Some("sam".into()),
            publisher: None,
            reason: Some("Need it for the client deck".into()),
        })?;
        assert!(outbox.pending_request_ids()?.is_empty());
        let queued = outbox.requests_with_status("queued")?;
        assert_eq!(
            queued[0].reason.as_deref(),
            Some("Need it for the client deck")
        );

        outbox.resolve_request("r1", "pending", None)?;
        assert_eq!(outbox.pending_request_ids()?, vec!["r1".to_string()]);

        outbox.resolve_request("r1", "approved", Some("ok"))?;
        assert!(outbox.pending_request_ids()?.is_empty());
        assert_eq!(outbox.requests()?[0].note.as_deref(), Some("ok"));
        Ok(())
    }
}
