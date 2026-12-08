#!/bin/sh
set -eu

SERVER=""
TOKEN=""
DOWNLOAD_URL="__DOWNLOAD_URL__"
ASSET="gatekin-macos-universal"

while [ $# -gt 0 ]; do
    case "$1" in
        --server) SERVER="$2"; shift 2 ;;
        --token) TOKEN="$2"; shift 2 ;;
        --download-url) DOWNLOAD_URL="$2"; shift 2 ;;
        *) echo "Unknown option: $1" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "Run this command with sudo." >&2
    exit 1
fi
if [ -z "$SERVER" ] || [ -z "$TOKEN" ]; then
    echo "Usage: install.sh --server URL --token TOKEN" >&2
    exit 2
fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

echo "Downloading the Gatekin agent..."
curl -fsSL "$DOWNLOAD_URL/$ASSET" -o "$WORK/gatekin"
curl -fsSL "$DOWNLOAD_URL/SHA256SUMS" -o "$WORK/SHA256SUMS"

EXPECTED="$(awk -v a="$ASSET" '$2 == a || $2 == "*"a {print $1}' "$WORK/SHA256SUMS")"
ACTUAL="$(shasum -a 256 "$WORK/gatekin" | awk '{print $1}')"
if [ -z "$EXPECTED" ] || [ "$EXPECTED" != "$ACTUAL" ]; then
    echo "The download does not match its checksum. Nothing was installed." >&2
    exit 1
fi

chmod 755 "$WORK/gatekin"
xattr -c "$WORK/gatekin" 2>/dev/null || true
codesign --force --sign - "$WORK/gatekin" >/dev/null 2>&1 || true

"$WORK/gatekin" install --server "$SERVER" --token "$TOKEN"
