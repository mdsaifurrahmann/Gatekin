# Deploying the server to Hostinger

Gatekin's server is a plain Laravel app.
It runs on Hostinger shared hosting with PHP, MySQL and one cron job.
No daemons, websockets or open ports are needed.

## One-time setup in hPanel

1. Under **Advanced → PHP Configuration**, choose PHP 8.4.
2. Under **Databases → MySQL Databases**, create a database and a user, and note the name, user and password.
3. Under **Advanced → SSH Access**, enable SSH and add your public key.
   Note the host, port (usually `65002`) and user (such as `u123456789`).
4. Check that `ssh -p 65002 u123456789@HOST php -v` prints PHP 8.4.
   If it prints an older version, use the full path Hostinger shows, such as `/opt/alt/php84/usr/bin/php`, by adding `alias php=...` to `~/.bashrc` on the server.

## Build and deploy

Releases are built on your machine, so the server never runs Composer or npm.

```bash
./scripts/build-server.sh
```

This writes `dist/gatekin-server-<version>.zip` with production `vendor/` and built assets.
It packs the last commit only, so commit first.

```bash
DEPLOY_HOST=u123456789@HOST DEPLOY_PORT=65002 DEPLOY_PATH=gatekin ./scripts/deploy-server.sh
```

The script uploads the release into `~/gatekin/releases/<version>/` and links it to the shared `.env` and `storage/`.
It then runs the migrations and caches the configuration.
Only after that succeeds does it switch `~/gatekin/current` to the new release, so a failed migration never takes the site down.
The last three releases are kept.

### First deploy

The first run creates `~/gatekin/shared/.env`, an app key and the policy signing key, then stops.
Edit that file on the server and set at least:

- `APP_URL` to the cockpit address, such as `https://gatekin.example.com`
- `DB_CONNECTION=mysql` and the `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from step 2
- `MAIL_*` for approval and alert emails
- `APP_ENV=production`, `APP_DEBUG=false` and `SESSION_SECURE_COOKIE=true`
- `GATEKIN_AGENT_DOWNLOAD_URL` if the agent binaries are not on a public GitHub release (see below)

Run the deploy command again.
This time it migrates and goes live.
Open `/register` and create the first account, which becomes the owner.
Sign-up closes as soon as one account exists; add everyone else under **Settings → Users**.
Keep `GATEKIN_SIGNING_KEY` safe: if it changes, every agent must enroll again.

### Rolling back

Point `current` at the previous release:

```bash
ssh -p 65002 u123456789@HOST 'cd gatekin && ls -1t releases && ln -sfn releases/<previous> current'
```

Migrations are not rolled back, so only do this when the newer release added no breaking schema change.

## Document root

Make the domain serve `~/gatekin/current/public`.
On Hostinger the domain's root is `~/domains/<domain>/public_html`, which cannot be pointed elsewhere in hPanel, so replace it with a link once:

```bash
cd ~/domains/gatekin.example.com
mv public_html public_html.old
ln -s ~/gatekin/current/public public_html
```

Because the link goes through `current`, it follows every deploy.
Turn on **Force HTTPS** for the domain under **SSL**, since agents send their device secret's signatures and enrollment tokens to this address.

## Cron

Under **Advanced → Cron Jobs**, add one job that runs every minute:

```
* * * * * cd ~/gatekin/current && php artisan schedule:run >> /dev/null 2>&1
```

It sends queued mail, checks alerts, sends the weekly digest and prunes old events.

## Agent downloads

The install commands in the cockpit download the agent from `GATEKIN_AGENT_DOWNLOAD_URL`.
The default points at the public Gatekin releases on GitHub.
If your releases live in a private repository, download the assets yourself and host them where the computers can reach them, for example in `~/gatekin/shared/downloads` served from a subdomain, then set the variable to that address.
The folder must contain `gatekin-macos-universal`, `gatekin-windows-x64.exe` and `SHA256SUMS`.

## Testing the deploy script

`DEPLOY_HOST=local DEPLOY_PATH=/tmp/gatekin-deploy ./scripts/deploy-server.sh` runs the same steps against a folder on your machine.
