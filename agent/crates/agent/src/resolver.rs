//! Local DNS resolver: answers NXDOMAIN for blocked domains (and reports
//! them), forwards everything else to the network's own servers.

use gatekin_client::AgentEvent;
use gatekin_core::dns::{is_blocked, nxdomain, parse_query};
use std::collections::{HashMap, HashSet};
use std::net::{SocketAddr, UdpSocket};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use crate::state::Shared;

/// True while the resolver is bound and answering.
pub static RUNNING: AtomicBool = AtomicBool::new(false);

const UPSTREAM_TIMEOUT: Duration = Duration::from_secs(3);
const REPORT_EVERY: Duration = Duration::from_secs(60);
const MAX_IN_FLIGHT: usize = 128;

struct Blocklist {
    source: Vec<String>,
    set: HashSet<String>,
}

pub struct Resolver {
    shared: Arc<Shared>,
    blocklist: Mutex<Blocklist>,
    reported: Mutex<HashMap<String, Instant>>,
    upstreams: Mutex<(Instant, Vec<SocketAddr>)>,
    in_flight: AtomicUsize,
}

impl Resolver {
    pub fn new(shared: Arc<Shared>) -> Arc<Self> {
        Arc::new(Resolver {
            shared,
            blocklist: Mutex::new(Blocklist {
                source: Vec::new(),
                set: HashSet::new(),
            }),
            reported: Mutex::new(HashMap::new()),
            upstreams: Mutex::new((Instant::now() - Duration::from_secs(3600), Vec::new())),
            in_flight: AtomicUsize::new(0),
        })
    }

    pub fn run(self: Arc<Self>, stop: &AtomicBool) {
        let addr = gatekin_platform::dns::resolver_addr();
        let socket = match UdpSocket::bind(addr) {
            Ok(socket) => socket,
            Err(e) => {
                tracing::warn!(%addr, "DNS resolver not started, the hosts file blocks instead: {e}");
                return;
            }
        };
        let _ = socket.set_read_timeout(Some(Duration::from_secs(1)));
        RUNNING.store(true, Ordering::SeqCst);
        tracing::info!(%addr, "DNS resolver listening");
        let mut buf = [0u8; 4096];
        while !stop.load(Ordering::Relaxed) {
            let (len, from) = match socket.recv_from(&mut buf) {
                Ok(got) => got,
                Err(_) => continue,
            };
            let query = buf[..len].to_vec();
            if self.in_flight.load(Ordering::Relaxed) >= MAX_IN_FLIGHT {
                continue;
            }
            let Ok(reply_socket) = socket.try_clone() else {
                continue;
            };
            let this = Arc::clone(&self);
            this.in_flight.fetch_add(1, Ordering::Relaxed);
            std::thread::spawn(move || {
                if let Some(answer) = this.answer(&query) {
                    let _ = reply_socket.send_to(&answer, from);
                }
                this.in_flight.fetch_sub(1, Ordering::Relaxed);
            });
        }
        RUNNING.store(false, Ordering::SeqCst);
    }

    fn answer(&self, query: &[u8]) -> Option<Vec<u8>> {
        let question = parse_query(query)?;
        if let Some(domain) = self.blocked(&question.name) {
            self.report(&domain, &question.name);
            return Some(nxdomain(query, &question));
        }
        self.forward(query)
    }

    fn blocked(&self, name: &str) -> Option<String> {
        let block = self.shared.active().policy.web.block.clone();
        let mut list = self.blocklist.lock().ok()?;
        if list.source != block {
            list.set = block
                .iter()
                .map(|d| d.trim().to_ascii_lowercase())
                .collect();
            list.source = block;
        }
        is_blocked(name, &list.set)
    }

    fn report(&self, domain: &str, name: &str) {
        if let Ok(mut reported) = self.reported.lock() {
            let now = Instant::now();
            if reported
                .get(domain)
                .is_some_and(|at| now.duration_since(*at) < REPORT_EVERY)
            {
                return;
            }
            reported.retain(|_, at| now.duration_since(*at) < REPORT_EVERY);
            reported.insert(domain.to_string(), now);
        }
        let mut event = AgentEvent::new("web.blocked");
        event.action = Some("blocked".into());
        event.username = gatekin_platform::console_user().map(|(_, name)| name);
        event.data = Some(serde_json::json!({ "domain": domain, "query": name }));
        self.shared.record(&event);
    }

    fn upstreams(&self) -> Vec<SocketAddr> {
        let Ok(mut cached) = self.upstreams.lock() else {
            return Vec::new();
        };
        if cached.0.elapsed() > Duration::from_secs(30) || cached.1.is_empty() {
            let saved = crate::web_dns::saved(&self.shared);
            cached.1 = gatekin_platform::dns::upstreams(&saved);
            cached.0 = Instant::now();
            if cached.1.is_empty() {
                tracing::warn!("no upstream DNS servers found");
            }
        }
        cached.1.clone()
    }

    fn forward(&self, query: &[u8]) -> Option<Vec<u8>> {
        let bind: SocketAddr = ([0, 0, 0, 0], 0).into();
        let socket = UdpSocket::bind(bind).ok()?;
        socket.set_read_timeout(Some(UPSTREAM_TIMEOUT)).ok()?;
        let mut buf = [0u8; 4096];
        for upstream in self.upstreams() {
            if socket.send_to(query, upstream).is_err() {
                continue;
            }
            while let Ok((len, from)) = socket.recv_from(&mut buf) {
                // Only accept the answer from the server asked, with the same id.
                if from == upstream && len >= 2 && buf[..2] == query[..2] {
                    return Some(buf[..len].to_vec());
                }
            }
        }
        None
    }
}
