# Gatekin features

This is the feature map against ThreatLocker's published capabilities, plus the refinements Gatekin adds.
Status column: `MVP` ships in v1.0, `v1.x` follows the pilot, `Later` is on the backlog.

## 1. Parity map

| ThreatLocker capability | Gatekin feature | Status | Notes |
| --- | --- | --- | --- |
| Allowlisting (deny by default) | Application control with hash, publisher, path and application rules | MVP | Works for standard users and local admins. |
| Built-in application catalog (17,000+ apps) | Community catalog as JSON in the repo, importable from the dashboard | MVP | Seeded with common business apps. Contributions by pull request. |
| Learning mode | Learning mode that baselines existing software, then hands over to secure mode | MVP | Default 7 days, configurable per group. |
| Installation / maintenance mode | Installation mode for N minutes, new binaries are auto-learned into a computer rule | MVP | Every learned file is listed for review. |
| Approval request popup | Block dialog with "Request approval" and a reason field | MVP | Works offline, queues until the server is reachable. |
| Approval center / mobile app | Requests inbox with keyboard shortcuts, installable PWA with Web Push | MVP | No app store needed. |
| Cyber Hero approvals (outsourced) | Auto-approval rules: approve known catalog apps with a minimum publisher trust, deny known-bad, escalate the rest | v1.x | Replaces a paid human team with explicit policy. |
| Policy expirations and schedules | `expires_at` and weekly schedules on every rule | MVP | Time-boxed approvals: once, 1 hour, 1 day, 7 days, permanent. |
| Ringfencing | Child-process rules and per-app network block (Windows Firewall) | v1.x | macOS per-app network needs a network extension, documented gap. |
| Privileged Access Management (elevation) | Approved elevation for named apps, with time limits | Later | Lets IT remove local admin rights entirely. |
| Storage control / External storage device control | USB mass storage block with per-device allowlist, read-only option | v1.x | |
| Data storage access control (file audit) | Audit of installs, launches and USB copies | v1.x | Full file read/write audit needs a filter driver, not planned. |
| Web content control | Domain and category blocking at the agent (hosts + browser policies) | v1.x | Social media, gaming, warez and crack sites as presets. |
| Network control / endpoint firewall | Windows Firewall rule management | Later | |
| Unified audit | Every execution decision, install, request, admin action, tamper event | MVP | Searchable, exportable, retention setting. |
| Insights (reputation) | Hash reputation lookup (VirusTotal, optional API key) on the approval screen | v1.x | |
| Patch management | Inventory with outdated version flags | Later | Detection only, no patch deployment. |
| Configuration management / DAC | Hardening checks: local admin present, Gatekeeper, SmartScreen, firewall, disk encryption | v1.x | Report only. |
| EDR / MDR | Alert rules on agent events (crack tool names, keygen patterns, mass blocks) | v1.x | Not a replacement for an EDR. |
| Tamper protection | Watchdog pair, hardened ACLs, signed policies, uninstall code, tamper alerts | MVP | |
| Offline / break-glass | Challenge-response unlock code | MVP | |
| Policy hierarchy | Global, group, computer scopes with priority | MVP | |
| Computer groups | Groups with their own mode, policies and enrollment tokens | MVP | |
| Multi-tenant (MSP) portal | Organizations | Later | Single organization in v1. |
| Reports | Weekly digest email, CSV exports, compliance summary | MVP (CSV, digest), v1.x (PDF) | |

## 2. Refinements beyond parity

- **One-line enrollment.** Copy a single command per OS from the Groups page. No MDM needed.
- **Fast approvals without push to agents.** Agents poll every 30 s and switch to 5 s for 10 minutes after filing a request.
- **Approve with scope in one step.** "Allow for this computer / this group / everyone" and "once / 1 h / 1 day / always" in the same dialog.
- **Crack and game presets.** Built-in deny rules and alerts for common crack tools, keygens, torrent clients and game launchers, matching the main reason this product exists.
- **Plain-language block dialog.** The worker sees what was blocked, why, and the status of their request, so IT gets fewer tickets.
- **Signed policies.** Policies are Ed25519-signed, so editing local files never loosens enforcement.
- **No vendor lock.** MySQL schema, JSON catalog, documented agent API, AGPL-ready open source.
- **Shared hosting friendly.** One cron line, no daemons, no Redis, no websockets.

## 3. Roles

| Role | Can do |
| --- | --- |
| Owner | Everything, including users, keys and deleting data |
| Admin | Manage computers, groups, policies, settings except users and keys |
| Approver | Decide approval requests, issue unlock codes |
| Auditor | Read-only access to everything, export reports |

## 4. Non-goals for v1

- Kernel-level enforcement (needs signing we do not have).
- Linux agent.
- Patch deployment.
- Full file-access auditing.
