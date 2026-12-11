# Gatekin architecture

Gatekin is an open-source, default-deny application control suite for macOS and Windows.
Nothing runs or installs on a managed computer unless IT has approved it, and every decision is recorded.

## 1. Goals and constraints

| Constraint | Consequence for the design |
| --- | --- |
| Server runs on Hostinger shared hosting (PHP + MySQL, cron, no daemons, no websockets) | Agents talk to the server with short HTTPS polls. Background work runs from the per-minute cron. |
| No Apple Developer ID, no Windows code-signing certificate | No kernel extension, no Endpoint Security entitlement, no kernel driver. Enforcement is done from a privileged user-mode service, layered with built-in OS controls that need no signing. |
| Must hold against local administrators | Agent runs as `root` / `SYSTEM`, guarded by a watchdog pair, hardened file and service ACLs, signed policies, and server-side tamper alerts. A determined admin can still remove it, so removing local admin rights is part of the rollout (see [threat-model.md](threat-model.md)). |
| Must never stop being enforced when force-closed | `launchd` `KeepAlive` and Windows service recovery restart the service, and two processes watch each other. |
| Open source | No proprietary dependencies, reproducible builds, release artifacts verified with our own Ed25519 key. |

## 2. System overview

```mermaid
flowchart LR
    subgraph Endpoint["Managed computer (macOS / Windows)"]
        direction TB
        SVC["gatekin run<br/>root / SYSTEM"]
        WD["gatekin watchdog<br/>root / SYSTEM"]
        UI["Block dialog + notifications<br/>shown in the user's session"]
        DB[("local SQLite<br/>event outbox, requests, state")]
        SVC <-->|"mutual liveness"| WD
        SVC -->|"osascript / WTSSendMessage"| UI
        SVC --- DB
    end

    subgraph Hostinger["Hostinger shared hosting"]
        direction TB
        API["Laravel: Agent API /api/agent/v1"]
        WEB["Laravel: Admin cockpit (Inertia + React)"]
        CRON["cron: schedule:run + queue:work --stop-when-empty"]
        MYSQL[("MySQL")]
        API --- MYSQL
        WEB --- MYSQL
        CRON --- MYSQL
    end

    SVC -->|"HTTPS poll: sync, events, requests"| API
    ADMIN(["IT admin browser / PWA"]) --> WEB
    CRON -->|"Web Push, email, webhooks"| ADMIN
```

## 3. Repository layout

```
gatekin/
  server/              Laravel 13 app: agent API, admin cockpit, scheduler
    resources/install/ install.sh and install.ps1 served at /install/*
  agent/               Rust workspace
    crates/core        policy model, rule evaluation, hashing, bundle verification
    crates/client      HTTPS sync client, request signing, SQLite outbox, config
    crates/platform    OS layer: processes, signatures, dialogs, launchd and Windows services
    crates/agent       the single `gatekin` binary and its subcommands
  scripts/e2e.sh       live end-to-end test: enroll, block, request, approve, run
  docs/                architecture, features, testing, UAT, threat model
  plane/               backlog.json + sync script for the Plane GATEKIN project
  .github/workflows/   Release pipeline (tests run locally)
```

## 4. Agent

### 4.1 Processes

One binary, `gatekin`, runs in every role:

| Command | Runs as | Started by | Job |
| --- | --- | --- | --- |
| `gatekin run --guard` | root / SYSTEM | launchd daemon `com.gatekin.agent` / Windows service `GatekinAgent` (auto start, recovery: restart) | Process monitor, rule engine, sync, event outbox, block dialog, guards the watchdog |
| `gatekin watchdog` | root / SYSTEM | launchd daemon `com.gatekin.watchdog` / Windows service `GatekinWatchdog` | Re-registers and restarts the agent if it is unloaded, deleted or stopped, and records `agent.tamper` |
| `gatekin install` | admin shell | the install one-liner | Enrolls, copies the binary, hardens the data folder, registers both services |
| `gatekin status`, `request`, `uninstall --code` | admin shell | manual | Inspect state, file a request, remove with the code from the cockpit |

There is no separate tray process.
The agent shows the block dialog and decision notifications in the console user's session itself (`launchctl asuser` + `osascript` on macOS, `WTSSendMessage` on Windows), so a user cannot stop the dialog without stopping enforcement too.
A tray icon with request history is planned on top of the same commands.

### 4.2 Enforcement pipeline

```mermaid
sequenceDiagram
    participant OS
    participant Mon as Process monitor
    participant Eng as Rule engine
    participant Out as Outbox (SQLite)
    participant Tray
    OS->>Mon: new process (ETW on Windows, proc scan + audit pipe on macOS)
    Mon->>OS: suspend (SIGSTOP / NtSuspendProcess)
    Mon->>Eng: identity {path, sha256, signer, team id, parent, user, cmdline}
    Eng-->>Mon: Allow | Deny | Install-gate
    alt Allow
        Mon->>OS: resume
    else Deny
        Mon->>OS: terminate
        Mon->>Out: execution.blocked event
        Mon->>Tray: show block dialog
    end
    Out-->>Out: flushed to server on next sync
```

Identity is cached by `(path, size, mtime, inode and ctime)` so a hash is computed once per binary version; ctime cannot be forged from user space, so swapping a binary in place invalidates the cache.

Rule evaluation order, first match wins:

1. Agent's own binaries and the OS critical set (Apple platform binaries, Windows signed by Microsoft Windows publisher in `%SystemRoot%`).
2. Active break-glass or installation-mode window.
3. Computer-scoped rules, then group-scoped, then global, each sorted by explicit priority.
4. Default action of the current mode: `learning` allows and records, `monitor` allows and alerts, `secure` denies.

Rule matchers: `sha256`, `publisher` (Windows Authenticode subject, macOS Team ID + signing identifier), `path` (with signer requirement so a copied binary in an allowed path still fails), and `application` (a named catalog entry that bundles the above).
Rule effects: `allow`, `deny` and `elevate` (allow, and runnable with admin rights through `gatekin elevate` until a required expiry of at most 30 days; macOS and Linux for now).
Ringfence rules and per-app network blocks are separate lists in the policy.
Rules can carry `expires_at` and a weekly schedule.

### 4.3 Installation control

Default-deny execution already blocks every unknown installer binary, `.app`, game and crack tool.
OS-signed installer hosts need an extra gate because they are trusted binaries that install arbitrary payloads:

| Host | Gate |
| --- | --- |
| macOS `Installer.app`, `/usr/sbin/installer`, `pkgutil` | Read the argument vector, hash the `.pkg`, allow only if the package is approved. |
| macOS drag-and-drop `.app`, `.dmg` | The app's main executable is unknown, so it is denied at launch. The filesystem watcher records "new software appeared" and can quarantine it. |
| Windows `msiexec.exe` | Hash the `.msi` / `.msp` from the command line, allow only if approved. Windows Installer policy `DisableMSI` and `DisableUserInstalls` are also set. |
| Windows Store / `AppInstaller` / `winget` | Gated by publisher rules, denied by default for unapproved packages. |
| Script hosts (PowerShell, `cmd`, `wscript`, Python, Node, `osascript`) | Allowed for the OS, but ringfence rules can block them from launching unapproved children and from downloading. |

Install watchers on `Program Files`, `%LOCALAPPDATA%\Programs`, the Uninstall registry keys, `/Applications`, `~/Applications` and `/Library/LaunchDaemons` turn every install into an `install.detected` audit event, approved or not.

### 4.4 Platform enforcement layers without signing

| Layer | Windows | macOS |
| --- | --- | --- |
| Execution events | ETW `Microsoft-Windows-Kernel-Process` real-time session as SYSTEM (user mode, no driver) | `proc_listallpids` scan every 100 ms plus `/dev/auditpipe` exec events where available. Endpoint Security needs an Apple entitlement, so it is an optional build flag for forks that have one. |
| Preventive OS control | Optional App Control for Business (WDAC) supplemental policy generated from approved rules, applied with `CiTool` (Windows 11 22H2+). Audit first, then enforce. | Gatekeeper set to App Store + identified developers, `spctl` assessments recorded. |
| Signature checks | `WinVerifyTrust` + signer subject | `SecStaticCodeCheckValidity` + Team ID |
| Installer gate | `msiexec` command line + Installer policies | `installer` / `Installer.app` argv |
| USB storage | `RemovableStorageDevices` policy + `USBSTOR` start type, per-serial allowlist | `DiskArbitration` mount approval callback, per-serial allowlist |
| Web control | hosts file managed block, browser policies disabling DoH bypass | same, plus `/etc/resolver` |
| Per-app network | Windows Firewall program rules | not available without a network extension, documented gap |

### 4.5 Persistence and tamper protection

- Windows: two services set to `Automatic`, recovery `restart/restart/restart`, and `%ProgramData%\Gatekin` limited to SYSTEM and Administrators so standard users cannot read the device secret.
  A service DACL that denies `SERVICE_STOP` to Administrators is planned once remote uninstall exists, because today the uninstall command runs as an administrator.
- macOS: two `LaunchDaemons` with `KeepAlive`, `RunAtLoad` and a 5 s throttle, the binary in `/Library/Gatekin/bin` owned by root, the data folder `0700` root.
- Each process checks the other every 3 s.
  If the peer's plist was edited or deleted, it is rewritten; if the job was unloaded or the service stopped or deleted, it is registered and started again; every repair is recorded as an `agent.tamper` event and raises a tamper alert in the cockpit.
- The local policy cache is an Ed25519-signed bundle from the server.
  Editing it on disk makes it invalid, and the agent falls back to the last valid bundle, never to "allow all".
- Uninstall needs the per-computer code shown on the computer's page in the cockpit (`HMAC(device secret, "gatekin-uninstall")`, 12 hex digits).
  The agent sets a `released` flag first so the guards stand down, sends a final `agent.uninstalled` event, then removes both services and its folders.
- Offline break-glass: the tray shows a challenge, the admin reads it to the dashboard, the dashboard returns an HMAC response that unlocks the computer for a chosen number of minutes.
- The server raises `agent.tamper` when heartbeats stop without a clean shutdown, when the watchdog reports a restore, or when the reported policy hash does not match.

### 4.6 Local storage

`/Library/Gatekin/data` or `%ProgramData%\Gatekin`, readable only by root / SYSTEM (and Administrators on Windows):

- `agent.toml` server URL, device id, device secret, pinned server public key (`0600`)
- `policy.json` last valid signed policy bundle, verified again on every load
- `agent.db` SQLite (WAL): event outbox, approval requests, small state such as the last sync time

The identity cache lives in memory, keyed by `(path, size, mtime, inode and ctime)`, and is cleared whenever the policy changes.
Moving the device secret into the Keychain (macOS) and DPAPI machine scope (Windows) is planned.

Events are written to the outbox first and deleted only after the server acknowledges them, so nothing is lost while offline.

### 4.7 Auto-update

The sync response announces the latest agent version and its download URL.
The agent downloads it, verifies the Ed25519 release signature against the key embedded at build time, stages it, and the watchdog swaps binaries and restarts the service.
Rollback happens automatically if the new service does not report healthy within 60 s.

## 5. Server

### 5.1 Stack

- Laravel 13, PHP 8.4, MySQL 8 (SQLite and MySQL in CI).
- Admin cockpit: Inertia 2 + React 19 + TypeScript + Tailwind 4 + shadcn/ui, Phosphor icons, Geist fonts.
- Auth: Fortify with TOTP two-factor, roles `owner`, `admin`, `approver`, `auditor`.
- Notifications: Web Push (VAPID, PWA service worker), mail, optional Slack / Telegram / generic webhooks.
- Queue and scheduler: database queue, both driven by the Hostinger cron every minute.

### 5.2 Agent API (`/api/agent/v1`)

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/enroll` | Exchange an enrollment token for a device id and device secret. Returns the server's public key. |
| POST | `/sync` | Heartbeat with status, policy hash, mode and versions. Returns policy bundle if changed, request decisions, commands (mode change, unlock, uninstall, update). |
| POST | `/events` | Batch upload of gzipped audit events, idempotent by event UUID. |
| POST | `/requests` | Create an approval request for a blocked item, with the user's reason. |
| GET | `/requests/{id}` | Request status for the tray. |
| POST | `/inventory` | Installed applications snapshot (diffed server side). |

Every request carries `X-Gatekin-Device`, `X-Gatekin-Timestamp`, `X-Gatekin-Nonce` and an HMAC-SHA256 signature over method, path, timestamp, nonce and body hash, keyed with the device secret.
Requests older than 5 minutes or with a reused nonce are rejected.
Poll interval is 30 s by default and drops to 5 s for 10 minutes after the agent files a request, so approvals land quickly without push infrastructure.

### 5.3 Data model

```mermaid
erDiagram
    GROUPS ||--o{ COMPUTERS : contains
    GROUPS ||--o{ ENROLLMENT_TOKENS : issues
    COMPUTERS ||--o{ EVENTS : reports
    COMPUTERS ||--o{ APPROVAL_REQUESTS : files
    COMPUTERS ||--o{ INSTALLED_APPS : has
    APPLICATIONS ||--o{ APPLICATION_FILES : identifies
    POLICIES }o--|| APPLICATIONS : "may target"
    POLICIES }o--o| GROUPS : "scoped to"
    POLICIES }o--o| COMPUTERS : "scoped to"
    APPROVAL_REQUESTS }o--o| POLICIES : "results in"
    USERS ||--o{ AUDIT_LOGS : performs
    USERS ||--o{ PUSH_SUBSCRIPTIONS : has
```

- `computers`: hostname, os, os_version, agent_version, mode (`learning`, `monitor`, `secure`, `installation`), mode_until, last_seen_at, policy_hash, status, group_id, secret hash.
- `policies`: name, scope (`global`, `group`, `computer`), matcher (`sha256`, `publisher`, `path`, `application`), value json, effect, priority, expires_at, schedule, created_by, source request.
- `applications` + `application_files`: the catalog, including the community catalog shipped as JSON.
- `events`: uuid, computer, type, occurred_at, user, process identity json, action, severity. Partitioned logically by month and pruned by retention setting.
- `approval_requests`: computer, user, file identity, reason, status, decided_by, decision scope and duration, note.
- `audit_logs`: every admin action (who approved what, mode changes, unlock codes issued).

### 5.4 Policy bundles

When a rule changes, a queued job rebuilds the bundle for each affected scope, canonical-JSON encodes it, and signs it with the server's Ed25519 key (libsodium in PHP).
The bundle hash is stored on the computer row, and `/sync` returns the bundle only when the agent's hash differs.

### 5.5 Hosting on Hostinger

- Document root points at `server/public`.
- Release artifact built in CI with `vendor/` and `public/build` included, deployed by SSH + `rsync` or Hostinger Git deploy.
- One cron entry: `* * * * * php artisan schedule:run`, which also runs `queue:work --stop-when-empty --max-time=50`.
- `APP_KEY`, VAPID keys and the policy signing key live in `.env`, never in Git.

## 6. Admin cockpit

| Page | What IT does there |
| --- | --- |
| Overview | Protected computers, blocks today, pending requests, offline and tamper alerts, top blocked apps |
| Requests | Inbox with one-key approve (`A`) or reject (`R`), scope and duration pickers, hash reputation and catalog match |
| Computers | Status, mode switch (learning, monitor, secure, installation mode for N minutes), inventory, events, unlock and uninstall codes |
| Groups | Group policies and enrollment tokens with copy-paste install one-liners |
| Applications | Catalog of approved apps by publisher or hash, import community definitions |
| Policies | Ordered rules per scope, expiry, schedule, effect |
| Audit | Unified, filterable timeline of agent and admin events, CSV export |
| Storage | USB device allowlist and storage policies |
| Web | Blocked categories and domains |
| Alerts | Tamper, offline, crack-tool indicators, excessive blocks |
| Settings | Users, roles, 2FA, notifications, retention, keys, agent releases |

## 7. Simple workflow

1. IT installs the server and creates the first admin.
2. IT opens Groups, copies the one-line installer, and runs it on each computer.
3. Each computer starts in learning mode for 7 days and builds a baseline of the software it already runs.
4. IT reviews the baseline, then switches the group to secure mode.
5. A worker launches anything new, Gatekin blocks it and offers "Request approval".
6. IT gets a push notification, approves or rejects in one click, and the worker's tray confirms within seconds.
7. Everything above is in the audit log.
