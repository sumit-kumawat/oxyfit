#!/usr/bin/env bash
# OxyFit local server. Usage: ./start.sh [port]   (default 8000, or the next free port)
# Always runs through router.php so /api works and data/config files stay blocked.
set -e
cd "$(dirname "$0")"
PORT="${1:-${PORT:-8000}}"

if ! command -v php >/dev/null 2>&1; then
  echo "PHP 8.1+ is required. Install it (macOS: brew install php) and run this again." >&2
  exit 1
fi

# Another app on the port (on any interface) would answer "localhost" instead of OxyFit.
tries=0
while lsof -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; do
  if [ -n "$1" ] || [ "$tries" -ge 20 ]; then
    echo "Port $PORT is already in use by:" >&2
    lsof -iTCP:"$PORT" -sTCP:LISTEN -P | tail -n +2 >&2
    echo "Stop that process or choose another port, e.g. ./start.sh 8081" >&2
    exit 1
  fi
  PORT=$((PORT + 1)); tries=$((tries + 1))
done

if [ -d whatsapp-bridge/node_modules ] && command -v node >/dev/null 2>&1 \
   && ! lsof -iTCP:3001 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "Starting WhatsApp Web bridge on 127.0.0.1:3001 (log: logs/whatsapp-bridge.log)"
  mkdir -p logs
  (cd whatsapp-bridge && nohup node server.js >> ../logs/whatsapp-bridge.log 2>&1 &)
fi

echo "OxyFit running at http://localhost:$PORT   (public website: http://localhost:$PORT/public/)"
echo "Press Ctrl+C to stop."
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}" exec php -S "127.0.0.1:$PORT" router.php
