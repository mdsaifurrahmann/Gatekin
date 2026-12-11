#!/usr/bin/env bash
# Full loop against a live server: enroll, block, request, approve, run.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
PORT="${GATEKIN_E2E_PORT:-8099}"
URL="http://127.0.0.1:$PORT"
AGENT="$ROOT/agent/target/debug/gatekin"
DATA="$WORK/agent"
APPS="$WORK/apps"
DB="$WORK/e2e.sqlite"
PIDS=()

cleanup() {
    if [ -n "${RELEASE_FILE:-}" ]; then rm -f "$RELEASE_FILE"; fi
    for pid in "${PIDS[@]:-}"; do
        [ -n "$pid" ] || continue
        pkill -P "$pid" 2>/dev/null || true
        kill "$pid" 2>/dev/null || true
    done
    if [ "${KEEP_WORK:-0}" = "1" ]; then echo "Kept $WORK"; else rm -rf "$WORK"; fi
}
trap cleanup EXIT

step() { printf '\n\033[1m%s\033[0m\n' "$*"; }
pass() { printf '  \033[32m✓\033[0m %s\n' "$*"; }
fail() {
    printf '  \033[31m✗ %s\033[0m\n' "$*"
    echo "--- agent log"; tail -n 40 "$WORK/agent.log" 2>/dev/null || true
    echo "--- server log"; tail -n 40 "$WORK/server.log" 2>/dev/null || true
    exit 1
}
eventually() {
    local tries="$1"; shift
    for _ in $(seq "$tries"); do
        if "$@"; then return 0; fi
        sleep 0.5
    done
    return 1
}
sql() { php -r '$p = new PDO("sqlite:".$argv[1]); echo $p->query($argv[2])->fetchColumn();' "$DB" "$1"; }
sql_exec() { php -r '$p = new PDO("sqlite:".$argv[1]); $p->exec($argv[2]);' "$DB" "$1"; }

step "Build agent"
# A throwaway release key: the agent embeds the public half, the server signs with the private half.
RELEASE_PAIR="$(php -r '$k = sodium_crypto_sign_keypair(); echo base64_encode(sodium_crypto_sign_secretkey($k)), " ", base64_encode(sodium_crypto_sign_publickey($k));')"
export GATEKIN_RELEASE_SIGNING_KEY="${RELEASE_PAIR% *}" GATEKIN_RELEASE_PUBLIC_KEY="${RELEASE_PAIR#* }"
(cd "$ROOT/agent" && GATEKIN_RELEASE_KEY="$GATEKIN_RELEASE_PUBLIC_KEY" cargo build --quiet)
pass "built $AGENT"

step "Start server"
if curl -fsS -o /dev/null "$URL" 2>/dev/null; then fail "port $PORT is already in use"; fi
cd "$ROOT/server"
export APP_ENV=testing APP_DEBUG=true APP_URL="$URL"
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=sqlite DB_DATABASE="$DB"
export CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync MAIL_MAILER=log
export GATEKIN_POLL_INTERVAL=2 GATEKIN_FAST_POLL_INTERVAL=1
export GATEKIN_SIGNING_KEY="$(php artisan gatekin:keys --show)"
touch "$DB"
php artisan migrate --force --quiet
php artisan db:seed --force --quiet
TOKEN="$(php artisan gatekin:group E2E --mode=secure --token)"
php artisan serve --host=127.0.0.1 --port="$PORT" >"$WORK/server.log" 2>&1 &
PIDS+=($!)
disown
eventually 40 curl -fsS -o /dev/null "$URL/up" 2>/dev/null || fail "server did not start"
pass "server on $URL with group E2E in secure mode"

step "Enroll agent"
"$AGENT" enroll --server "$URL" --token "$TOKEN" --data-dir "$DATA" | sed 's/^/  /'
[ "$(sql "select count(*) from computers")" -ge 1 ] || fail "computer not registered"
pass "computer registered"

step "Compile an unsigned test program"
mkdir -p "$APPS"
printf '#include <unistd.h>\nint main(void) { sleep(60); return 0; }\n' >"$WORK/game.c"
cc -o "$APPS/crack-game" "$WORK/game.c"
pass "$APPS/crack-game"

step "Run agent (user mode, scoped to the test folder)"
# Debug builds manage this scratch file instead of /etc/hosts.
export GATEKIN_HOSTS_FILE="$WORK/hosts"
printf '127.0.0.1\tlocalhost\n::1\tlocalhost\n' >"$GATEKIN_HOSTS_FILE"
# Debug builds treat disk images named GKE2E* as USB sticks.
export GATEKIN_STORAGE_TEST_IMAGES=GKE2E
export GATEKIN_APPS_DIR="$WORK/Applications"
export GATEKIN_DNS_ADDR=127.0.0.1:5399
export GATEKIN_ELEVATE_SOCKET="$WORK/elevate.sock"
# Forward through this Mac's own DNS server, as the agent would on a real network.
GATEKIN_DNS_UPSTREAM="$(scutil --dns 2>/dev/null | awk '/nameserver\[0\]/{print $3; exit}')"
export GATEKIN_DNS_UPSTREAM
mkdir -p "$GATEKIN_APPS_DIR"
"$AGENT" run --data-dir "$DATA" --user-mode --only-under "$APPS" --no-prompt --scan-ms 50 >"$WORK/agent.log" 2>&1 &
PIDS+=($!)
disown
agent_status() { "$AGENT" status --data-dir "$DATA" 2>/dev/null || true; }
synced_secure() { [[ "$(agent_status)" =~ Mode\ +secure ]]; }
eventually 40 synced_secure || fail "agent never received the secure policy"
pass "agent enforces secure mode"

step "Unapproved program is killed"
"$APPS/crack-game" &
GAME=$!
set +e
wait "$GAME" 2>/dev/null
CODE=$?
set -e
[ "$CODE" -eq 137 ] || fail "expected SIGKILL (137), got exit $CODE"
pass "killed with SIGKILL"
blocked_reported() { [ "$(sql "select count(*) from events where action = 'blocked' and path like '%crack-game'")" -ge 1 ]; }
eventually 40 blocked_reported || fail "blocked event never reached the server"
pass "blocked event is in the audit log"

step "Worker asks for approval"
OUT="$("$AGENT" request "$APPS/crack-game" --reason "E2E: needed for the client demo" --data-dir "$DATA")"
UUID="$(echo "$OUT" | awk '{print $2}')"
[ "$(sql "select status from approval_requests where uuid = '$UUID'")" = "pending" ] || fail "request not pending on server"
pass "request $UUID is pending"

step "IT approves"
php artisan gatekin:approve "$UUID" | sed 's/^/  /'

step "Approved program runs"
runs_now() {
    "$APPS/crack-game" &
    local pid=$!
    # The monitor polls and hashes new binaries, so allow a few seconds under load.
    sleep 3
    if kill -0 "$pid" 2>/dev/null; then kill "$pid"; wait "$pid" 2>/dev/null || true; return 0; fi
    wait "$pid" 2>/dev/null || true
    return 1
}
eventually 20 runs_now 2>/dev/null || fail "approved program is still blocked"
pass "program stays running after approval"
resolved() { [[ "$(agent_status)" == *"0 open requests"* ]]; }
eventually 20 resolved || fail "agent did not record the decision"
pass "agent recorded the decision"

step "Break-glass unlock works offline"
cp "$APPS/crack-game" "$WORK/offline-tool" && printf 'x' >>"$WORK/offline-tool" && mv "$WORK/offline-tool" "$APPS/offline-tool"
runs() {
    "$1" 2>/dev/null &
    local pid=$!
    # The monitor polls and hashes new binaries, so allow a few seconds under load.
    sleep 3
    if kill -0 "$pid" 2>/dev/null; then kill "$pid"; wait "$pid" 2>/dev/null || true; return 0; fi
    wait "$pid" 2>/dev/null || true
    return 1
}
runs "$APPS/offline-tool" 2>/dev/null && fail "unapproved tool ran before the unlock"
CHALLENGE="$("$AGENT" unlock --data-dir "$DATA" | awk '/^Challenge:/{print $2}')"
[ -n "$CHALLENGE" ] || fail "no challenge printed"
DEVICE_ID="$(agent_status | awk '/^ *Device/{print $2}')"
RESPONSE="$(php artisan tinker --execute "echo App\\Models\\Computer::where('uuid', '$DEVICE_ID')->sole()->unlockResponse('$CHALLENGE', 15);")"
"$AGENT" unlock --data-dir "$DATA" --code "WRONG-CODE-0000" >/dev/null 2>&1 && fail "a wrong response unlocked the agent"
"$AGENT" unlock --data-dir "$DATA" --code "$RESPONSE" | sed 's/^/  /'
runs "$APPS/offline-tool" 2>/dev/null || fail "tool was still blocked during the unlock"
pass "unapproved tool runs during the unlock"
unlock_reported() { [ "$(sql "select count(*) from events where type = 'agent.unlocked'")" -ge 1 ]; }
eventually 20 unlock_reported || fail "unlock was not reported"
pass "unlock is in the audit log"
"$AGENT" unlock --data-dir "$DATA" --end >/dev/null
runs "$APPS/offline-tool" 2>/dev/null && fail "tool still ran after the unlock ended"
pass "ending the unlock blocks again"

step "Agent downloads and verifies a signed update"
PLATFORM="$(uname | tr '[:upper:]' '[:lower:]' | sed 's/darwin/macos/')-$(uname -m | sed 's/arm64/aarch64/')"
php artisan gatekin:release "$AGENT" --agent-version=9.9.9 --platform="$PLATFORM" | sed 's/^/  /'
RELEASE_FILE="$ROOT/server/storage/app/private/releases/$PLATFORM/gatekin-9.9.9"
staged() { [ "$(sql "select count(*) from events where type = 'agent.update_staged'")" -ge 1 ]; }
eventually 30 staged || fail "agent did not stage the update"
[ "$(sql "select count(*) from events where type = 'agent.update_rejected'")" = "0" ] || fail "agent rejected a valid release"
cmp -s "$AGENT" "$DATA/updates/gatekin-9.9.9" || fail "staged binary differs from the release"
pass "release verified with the embedded key and staged"

step "Install watcher records installs, updates and removals"
fake_app() {
    mkdir -p "$GATEKIN_APPS_DIR/E2E Notes.app/Contents/MacOS"
    printf '#!/bin/sh\necho %s\n' "$1" >"$GATEKIN_APPS_DIR/E2E Notes.app/Contents/MacOS/notes"
    chmod +x "$GATEKIN_APPS_DIR/E2E Notes.app/Contents/MacOS/notes"
    printf '<?xml version="1.0" encoding="UTF-8"?>\n<plist version="1.0"><dict><key>CFBundleExecutable</key><string>notes</string><key>CFBundleName</key><string>E2E Notes</string><key>CFBundleShortVersionString</key><string>%s</string><key>CFBundleIdentifier</key><string>test.gatekin.notes</string></dict></plist>\n' "$1" >"$GATEKIN_APPS_DIR/E2E Notes.app/Contents/Info.plist"
}
install_reported() { [ "$(sql "select count(*) from events where type = '$1' and json_extract(data, '$.name') = 'E2E Notes'")" = 1 ]; }
fake_app 1.0
eventually 60 install_reported install.detected || fail "install was not reported"
[ "$(sql "select json_extract(data, '$.approved') from events where type = 'install.detected' and json_extract(data, '$.name') = 'E2E Notes'")" = "0" ] || fail "unapproved install was not flagged"
fake_app 2.0
eventually 60 install_reported install.updated || fail "update was not reported"
rm -rf "$GATEKIN_APPS_DIR/E2E Notes.app"
eventually 60 install_reported install.removed || fail "removal was not reported"
pass "install, update to 2.0 and removal of E2E Notes all reported"

step "Ringfence stops an approved app from starting a child"
# An approved launcher that runs sleep as a child and reports how it ended.
printf '#include <unistd.h>\n#include <sys/wait.h>\nint main(void) { pid_t p = fork(); if (p == 0) { execl("/bin/sleep", "sleep", "3", (char *)0); _exit(1); } int s = 0; waitpid(p, &s, 0); return WIFSIGNALED(s) ? 9 : 0; }\n' >"$WORK/launcher.c"
cc -o "$APPS/launcher" "$WORK/launcher.c"
LAUNCHER_HASH="$(shasum -a 256 "$APPS/launcher" | awk '{print $1}')"
sql_exec "insert into policies (name, scope, matcher, value, effect, priority, created_at, updated_at) values ('E2E launcher', 'global', 'sha256', '$LAUNCHER_HASH', 'allow', 100, datetime('now'), datetime('now'))"
sql_exec "insert into ringfence_rules (name, parents, children, enabled, created_at, updated_at) values ('E2E fence', '[\"launcher\"]', '[\"sleep\"]', 1, datetime('now'), datetime('now'))"
fence_works() {
    set +e
    "$APPS/launcher"
    local code=$?
    set -e
    [ "$code" -eq 9 ]
}
eventually 30 fence_works || fail "the fenced child was not stopped"
fence_reported() { [ "$(sql "select count(*) from events where type = 'ringfence' and action = 'blocked' and path like '%sleep'")" -ge 1 ]; }
eventually 20 fence_reported || fail "ringfence block was not reported"
pass "approved launcher could not start sleep, and the block was reported"

step "Approved elevation runs only approved admin tools"
printf '#include <stdio.h>\n#include <stdlib.h>\nint main(int c, char **v) { printf("elevated %%s by %%s\\n", c > 1 ? v[1] : "-", getenv("GATEKIN_ELEVATED_BY")); return 3; }\n' >"$WORK/admin-tool.c"
cc -o "$WORK/admin-tool" "$WORK/admin-tool.c"
elevate_socket() { [ -S "$GATEKIN_ELEVATE_SOCKET" ]; }
eventually 20 elevate_socket || fail "elevation socket never appeared"
if "$AGENT" elevate "$WORK/admin-tool" repair >/dev/null 2>"$WORK/elevate.err"; then fail "unapproved tool was elevated"; fi
grep -q "not approved to run with admin rights" "$WORK/elevate.err" || fail "unexpected refusal: $(cat "$WORK/elevate.err")"
TOOL_HASH="$(shasum -a 256 "$WORK/admin-tool" | awk '{print $1}')"
BEFORE="$(agent_status | awk '/Policy/{print $2}')"
sql_exec "insert into policies (name, scope, matcher, value, effect, priority, expires_at, created_at, updated_at) values ('E2E admin tool', 'global', 'sha256', '$TOOL_HASH', 'elevate', 100, datetime('now', '+1 hour'), datetime('now'), datetime('now'))"
elevated() {
    set +e
    OUT="$("$AGENT" elevate "$WORK/admin-tool" repair 2>/dev/null)"
    local code=$?
    set -e
    [ "$code" -eq 3 ] && [ "$OUT" = "elevated repair by $(id -u)" ]
}
eventually 40 elevated || fail "approved tool was not run through the agent"
elevation_audited() { [ "$(sql "select count(*) from events where type = 'elevation' and action = 'allowed'")" -ge 1 ] && [ "$(sql "select count(*) from events where type = 'elevation' and action = 'denied'")" -ge 1 ]; }
eventually 20 elevation_audited || fail "elevation attempts were not reported"
pass "unapproved tool refused, approved tool ran with its exit code, both audited"

step "Web control blocks a category through the hosts file"
sql_exec "insert into web_categories (group_id, category, created_at, updated_at) values (null, 'social', datetime('now'), datetime('now'))"
hosts_blocked() { grep -q '^0.0.0.0 facebook.com$' "$GATEKIN_HOSTS_FILE"; }
eventually 20 hosts_blocked || fail "hosts file never got the social block list"
grep -q '^127.0.0.1' "$GATEKIN_HOSTS_FILE" || fail "existing hosts entries were lost"
pass "$(grep -c '^0.0.0.0 ' "$GATEKIN_HOSTS_FILE") hosts entries blocked, existing entries kept"
grep -v 'facebook.com' "$GATEKIN_HOSTS_FILE" >"$WORK/hosts.edited" && cp "$WORK/hosts.edited" "$GATEKIN_HOSTS_FILE"
eventually 20 hosts_blocked || fail "agent did not restore the hand-edited hosts file"
restored_reported() { [ "$(sql "select count(*) from events where type = 'web.hosts_restored'")" -ge 1 ]; }
eventually 20 restored_reported || fail "hosts restore was not reported"
pass "hand edit was reverted and reported as tamper"

step "DNS resolver refuses blocked domains and reports them"
answer="$(dig @127.0.0.1 -p 5399 +tries=1 +time=2 www.facebook.com A 2>/dev/null | awk '/status:/{print $6}' | tr -d ,)"
[ "$answer" = "NXDOMAIN" ] || fail "resolver answered '$answer' for a blocked domain"
dns_reported() { [ "$(sql "select count(*) from events where type = 'web.blocked' and json_extract(data, '$.domain') = 'facebook.com'")" -ge 1 ]; }
eventually 20 dns_reported || fail "blocked lookup was not reported"
pass "www.facebook.com got NXDOMAIN and a web.blocked event"
if [ -n "$GATEKIN_DNS_UPSTREAM" ] && dig @"$GATEKIN_DNS_UPSTREAM" +tries=1 +time=2 example.com A >/dev/null 2>&1; then
    answer="$(dig @127.0.0.1 -p 5399 +tries=1 +time=4 example.com A 2>/dev/null | awk '/status:/{print $6}' | tr -d ,)"
    [ "$answer" = "NOERROR" ] || fail "resolver answered '$answer' for an allowed domain"
    pass "example.com forwarded to $GATEKIN_DNS_UPSTREAM"
else
    echo "  (offline: forwarding not checked)"
fi

if [ "$(uname)" = "Darwin" ]; then
    step "USB storage: block, approve, read-only"
    STICK="$WORK/stick.dmg"
    hdiutil create -quiet -size 8m -fs HFS+ -volname GKE2E "$STICK"
    detach_stick() { hdiutil detach -quiet -force "$(hdiutil info | awk '/GKE2E/{print prev} {prev=$1}' | head -1)" 2>/dev/null || true; }
    trap 'detach_stick; cleanup' EXIT
    attach_stick() { diskutil image attach --mountOptions nobrowse "$STICK" >/dev/null 2>&1 || hdiutil attach -quiet -nobrowse "$STICK"; }
    mounted() { mount | grep -q '/Volumes/GKE2E'; }
    # Wait until the agent reports the new policy, so the stick is never attached under the old one.
    ME="$(agent_status | awk '/Device/{print $2}')"
    BEFORE="$(sql "select policy_hash from computers where uuid = '$ME'")"
    sql_exec "update groups set storage_mode = 'block'"
    policy_moved() { [ "$(sql "select policy_hash from computers where uuid = '$ME'")" != "$BEFORE" ]; }
    eventually 40 policy_moved || fail "agent did not pick up the block policy"
    # Attaching an image and the 2 s scan can take well over 10 s on a busy machine.
    attach_stick
    unmounted() { ! mounted; }
    eventually 40 unmounted || { detach_stick; fail "blocked stick stayed mounted"; }
    stick_reported() { [ "$(sql "select count(*) from events where type = 'storage.connected' and action = 'blocked'")" -ge 1 ]; }
    eventually 40 stick_reported || { detach_stick; fail "blocked stick was not reported"; }
    pass "stick was unmounted and reported"
    DEVICE="$(sql "select json_extract(data, '$.device_id') from events where type = 'storage.connected' limit 1")"
    sql_exec "insert into storage_devices (group_id, device_id, name, created_at, updated_at) values (null, '$DEVICE', 'GKE2E', datetime('now'), datetime('now'))"
    detach_stick
    sleep 5
    attach_stick
    sleep 6
    mounted || { detach_stick; fail "approved stick was unmounted"; }
    pass "approved stick stays mounted"
    detach_stick
    sql_exec "delete from storage_devices"
    sql_exec "update groups set storage_mode = 'read_only'"
    sleep 5
    attach_stick
    read_only() { mount | grep '/Volumes/GKE2E' | grep -q 'read-only'; }
    eventually 40 read_only || { detach_stick; fail "stick was not remounted read-only"; }
    pass "stick remounted read-only"
    detach_stick
    sql_exec "update groups set storage_mode = 'allow'"

    step "Inventory"
    inventory() { [ "$(sql "SELECT COUNT(*) FROM software WHERE name = 'Safari'")" -ge 1 ]; }
    eventually 20 inventory || fail "installed apps did not reach the server"
    pass "$(sql 'SELECT COUNT(*) FROM software') installed apps reported"
    [ -n "$(sql 'SELECT hardening FROM computers WHERE inventory_at IS NOT NULL')" ] || fail "hardening report missing"
    pass "hardening: $(sql 'SELECT hardening FROM computers WHERE inventory_at IS NOT NULL')"
fi

if [ "$(uname)" = "Darwin" ] && [ "${E2E_GUI:-1}" = "1" ]; then
    step "Unapproved .pkg is stopped in Installer"
    mkdir -p "$WORK/pkgroot/tmp" && echo e2e >"$WORK/pkgroot/tmp/gatekin-e2e.txt"
    pkgbuild --quiet --root "$WORK/pkgroot" --identifier dev.gatekin.e2e --version 1 --install-location / "$APPS/Unapproved-Tool.pkg"
    open -g -a Installer "$APPS/Unapproved-Tool.pkg"
    pkg_blocked() { [ "$(sql "select count(*) from events where action = 'blocked' and path like '%Unapproved-Tool.pkg'")" -ge 1 ]; }
    eventually 60 pkg_blocked || { pkill -x Installer || true; fail "package was not blocked"; }
    installer_gone() { ! pgrep -x Installer >/dev/null; }
    eventually 10 installer_gone || { pkill -x Installer || true; fail "Installer kept running"; }
    pass "Installer was closed and the package block is in the audit log"
fi

step "Status"
"$AGENT" status --data-dir "$DATA" | sed 's/^/  /'
printf '\n\033[32mE2E passed\033[0m\n'
