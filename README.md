# Gatekin

Open-source application allowlisting for macOS and Windows.
Nothing new runs or installs on a managed computer until IT approves it, whether the worker has a standard or an administrator account, and every decision is recorded.

Gatekin is a self-hosted alternative to commercial zero-trust endpoint products.
It is built for small and mid-sized teams that want to stop cracked software, games and unapproved tools without paying per-seat enterprise prices.

## How it works

1. IT creates a group in the cockpit and runs its one-line install command on each computer.
2. The agent starts in learning mode and records what people already use.
3. IT switches the group to secure mode. Anything not approved is stopped the moment it starts.
4. A blocked worker sees why and can ask for approval with a reason.
5. IT gets an email and a browser push notification, then approves or rejects in one click, for one computer, a group or everyone, for an hour, a day, a week or always.
6. The worker is told within seconds and the app opens.

## Parts

| Folder | What | Stack |
| --- | --- | --- |
| [`server/`](server) | Agent API and admin cockpit | Laravel 13, PHP 8.4, MySQL, Inertia, React, Tailwind |
| [`agent/`](agent) | Endpoint agent (`gatekin`) | Rust |
| [`docs/`](docs) | Architecture, features, testing, threat model | |
| [`plane/`](plane) | Backlog and Plane sync script | Python |

The agent needs no Apple Developer ID and no Windows code-signing certificate.
See [docs/architecture.md](docs/architecture.md) for how enforcement works without them and [docs/threat-model.md](docs/threat-model.md) for what that means.

## Run the server locally

```bash
cd server
composer setup
php artisan gatekin:keys
composer run dev
```

Open http://localhost:8000 and register.
The first account becomes the owner and registration closes after it.
`php artisan db:seed` adds demo groups, computers and requests.

## Hosting on shared hosting

The server runs on plain PHP hosting such as Hostinger.
[docs/deploy.md](docs/deploy.md) walks through building a release, deploying it over SSH, the document root and the cron job.
In short:

- Point the domain at `server/public` and use MySQL.
- Set `APP_URL`, the database and mail settings, and `GATEKIN_SIGNING_KEY` (from `php artisan gatekin:keys --show`) in `.env`.
- For browser push notifications, add the keys from `php artisan gatekin:vapid --show`.
- To post alerts to chat, set any of `GATEKIN_SLACK_WEBHOOK_URL`, `GATEKIN_TELEGRAM_BOT_TOKEN` with `GATEKIN_TELEGRAM_CHAT_ID`, or `GATEKIN_WEBHOOK_URL` (generic JSON).
- To show VirusTotal results next to approval requests, set `GATEKIN_VIRUSTOTAL_KEY` (a free key works).
- Offline and block spike alerts use `GATEKIN_ALERT_OFFLINE_HOURS` (default 24) and `GATEKIN_ALERT_SPIKE_PER_HOUR` (default 20).
- Add one cron job: `* * * * * cd ~/gatekin/current && php artisan schedule:run`.
  It sends queued emails, checks alerts every five minutes, sends the Monday 08:00 weekly digest, and prunes audit events older than `GATEKIN_EVENT_RETENTION_DAYS`.

Agents only make outgoing HTTPS requests, so no open ports, websockets or workers are needed.

## Install the agent

Copy the command from the group card in the cockpit.
It downloads the latest release, checks its SHA-256, and runs `gatekin install`.

```bash
curl -fsSL https://gatekin.example.com/install/macos.sh | sudo sh -s -- --server https://gatekin.example.com --token gk_...
```

```powershell
& ([scriptblock]::Create((irm https://gatekin.example.com/install/windows.ps1))) -Server https://gatekin.example.com -Token gk_...
```

Set `GATEKIN_AGENT_DOWNLOAD_URL` if you host the binaries yourself.

## Tests

```bash
cd server && composer test              # Pint, Larastan, Pest
cd server && npm run check && npm run types:check
cd agent && cargo clippy --all-targets -- -D warnings && cargo test
./scripts/e2e.sh                        # live server + real agent, no root needed
```

See [docs/testing.md](docs/testing.md) and [docs/uat.md](docs/uat.md).

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md) and the [code of conduct](CODE_OF_CONDUCT.md).
Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## Licence

Gatekin is free software under the [GNU Affero General Public License v3.0 or later](LICENSE).
You can use, change and self-host it freely, including inside a company.
If you offer a modified version to others, including as a hosted service, you must publish your changes under the same licence.
