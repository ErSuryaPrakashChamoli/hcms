#!/usr/bin/env bash
# Messages and calls: sets up the live line (instant ringing) and the call server (big calls, calls from any network) on this
# server, once (docs/operations/chat-and-calls.md). Both are open source, run here and cost nothing; no account anywhere.
# Run as root from anywhere, after a deploy. Safe to run again: keys already in .env stay.
#
# Usage: sudo bash deploy/calls-setup.sh [--ip PUBLIC_IP] [--file livekit_….tar.gz]
#   --ip     this server's public address (default: what the address in APP_URL points to)
#   --file   the LiveKit download, already on this server, when it cannot reach github.com
set -euo pipefail

VERSION=1.14.1
declare -A SHA=([amd64]=29343c0fec9fd0ef87e68fd339eb7aae4b8c9c22217db7b5695bb0290f91eb54 [arm64]=b1c0e69aee187f43b31bf819abd269458a1d592cea10a6b2e7b839739740d21b)
APP="$(cd "$(dirname "$0")/.." && pwd)"
ROOT="${HUMIQ_SETUP_ROOT:-}" # a test writes below this folder
IP="" FILE=""
while [ $# -gt 0 ]; do
  case "$1" in
    --ip) IP="$2"; shift 2 ;;
    --file) FILE="$2"; shift 2 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done
step() { printf '\n==> %s\n' "$*"; }
stop() { echo "$*" >&2; exit 2; }

# ---------------------------------------------------------------- nothing is changed until these pass
[ "$(id -u)" -eq 0 ] || [ -n "$ROOT" ] || stop "Run this as root: sudo bash deploy/calls-setup.sh"
[ -f "$APP/.env" ] || stop "No .env in $APP."
[ -d "$APP/vendor/laravel/reverb" ] || stop "Deploy this release first (./deploy.sh): the live line is not installed yet."
for tool in curl tar sha256sum openssl systemctl php; do command -v $tool > /dev/null || stop "$tool is needed."; done
env_get() { grep -E "^$1=" "$APP/.env" | tail -n 1 | cut -d= -f2- | tr -d "\"'\r" || true; }
URL="$(env_get APP_URL)"
case "$URL" in https://*) ;; *) stop "APP_URL in .env must be the https address: browsers give the microphone to https sites only." ;; esac
SITE="$(printf '%s' "$URL" | sed -E 's#^https://([^/:]+).*#\1#')"
private() { [[ "$1" =~ ^(10\.|127\.|169\.254\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]; }
[ -n "$IP" ] || IP="$(getent ahostsv4 "$SITE" | awk 'NR == 1 { print $1 }' || true)"
[[ "$IP" =~ ^[0-9]+(\.[0-9]+){3}$ ]] || stop "This server's public address was not found. Give it: --ip 203.0.113.10"
! private "$IP" || stop "$SITE points to the private address $IP here. Give the public one: --ip 203.0.113.10"
LOCAL="$(ip -4 route get "$IP" 2> /dev/null | grep -oP 'src \K\S+' | head -1 || true)"
[ "$LOCAL" != 127.0.0.1 ] || LOCAL="$IP"
if ! ip -4 -o addr show 2> /dev/null | grep -q " $IP/" && ! private "$LOCAL"; then
  stop "$SITE points to $IP, which is not this server (a proxy in front of it?). Give this server's own public address: --ip 203.0.113.10"
fi
case "$(uname -m)" in x86_64) ARCH=amd64 ;; aarch64 | arm64) ARCH=arm64 ;; *) stop "No call server for $(uname -m)." ;; esac

WEB_USER="${WEB_USER:-}"
for name in php-fpm apache2 httpd nginx; do
  [ -n "$WEB_USER" ] || WEB_USER="$(ps -eo user=,comm= | awk -v n="$name" 'index($2, n) == 1 && $1 != "root" { print $1; exit }')"
done
WEB_USER="${WEB_USER:-www-data}"
SERVER=""
for name in httpd apache2 nginx; do
  [ -n "$SERVER" ] || ! systemctl is-active --quiet "$name" || SERVER="$name"
done
[ -n "$SERVER" ] || stop "No running Apache or nginx was found."

free() { ! ss -ltnH "sport = :$1" | grep -q .; }
LIVE_PORT="$(env_get REVERB_SERVER_PORT)"
if [ -z "$LIVE_PORT" ]; then
  for port in 8080 8090 8180 8280; do
    if [ -z "$LIVE_PORT" ] && { free "$port" || systemctl is-active --quiet humiq-live; }; then LIVE_PORT="$port"; fi
  done
fi
[ -n "$LIVE_PORT" ] || stop "Ports 8080, 8090, 8180 and 8280 are all taken. Set REVERB_SERVER_PORT in .env to a free one."
systemctl is-active --quiet humiq-calls || for port in 7880 7881; do free "$port" || stop "Port $port is taken by another program."; done

echo "Website:     $URL ($SERVER, account $WEB_USER)"
echo "Server:      $IP$([ "$LOCAL" = "$IP" ] || echo " (inside: $LOCAL)")"
[ "$LOCAL" = "$IP" ] || echo "             If a CDN or load balancer stands in front of the website, run this again with --ip and this server's own address."

step "Call server: LiveKit $VERSION"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
if [ -z "$FILE" ]; then
  FILE="$WORK/livekit.tar.gz"
  curl -fsSL --retry 3 -o "$FILE" "https://github.com/livekit/livekit/releases/download/v$VERSION/livekit_${VERSION}_linux_$ARCH.tar.gz"
fi
echo "${SHA[$ARCH]}  $FILE" | sha256sum -c --quiet - || stop "The download is not the expected file. Nothing was installed."
tar -xzf "$FILE" -C "$WORK" livekit-server
mkdir -p "$ROOT/usr/local/bin" "$ROOT/etc/humiq-calls" "$ROOT/etc/systemd/system"
install -m 755 "$WORK/livekit-server" "$ROOT/usr/local/bin/humiq-livekit"
id humiq-calls > /dev/null 2>&1 || useradd --system --no-create-home --shell "$(command -v nologin || echo /bin/false)" humiq-calls

step "Keys in .env (the file as it was: /root/humiq-env.before-calls)"
mkdir -p "$ROOT/root"
[ -f "$ROOT/root/humiq-env.before-calls" ] || install -m 600 "$APP/.env" "$ROOT/root/humiq-env.before-calls"
env_keep() { # writes a setting unless it has a value
  [ -z "$(env_get "$1")" ] || return 0
  if grep -qE "^$1=" "$APP/.env"; then sed -i "s#^$1=.*#$1=$2#" "$APP/.env"; else
    [ -z "$(tail -c 1 "$APP/.env")" ] || echo >> "$APP/.env"
    echo "$1=$2" >> "$APP/.env"
  fi
}
env_keep REVERB_APP_KEY "$(openssl rand -hex 16)"
env_keep REVERB_APP_SECRET "$(openssl rand -hex 32)"
env_keep REVERB_SERVER_PORT "$LIVE_PORT"
env_keep REVERB_PORT "$LIVE_PORT"
env_keep HUMIQ_CALL_SERVER_KEY "humiq$(openssl rand -hex 6)"
env_keep HUMIQ_CALL_SERVER_SECRET "$(openssl rand -hex 32)"

step "Services: humiq-live, humiq-calls"
C="$ROOT/etc/humiq-calls"
{
  cat << YAML
# Written by deploy/calls-setup.sh. Only the web server on this machine reaches port 7880; browsers reach the others.
port: 7880
bind_addresses: ["127.0.0.1"]
rtc:
  port_range_start: 50000
  port_range_end: 60000
  tcp_port: 7881
  use_external_ip: false
  node_ip: $IP
  # Our own, never a public one.
  stun_servers: ["$IP:3478"]
YAML
  [ "$LOCAL" = "$IP" ] || echo "  advertise_internal_ip: true"
  cat << YAML
turn:
  enabled: true
  udp_port: 3478
  relay_range_start: 30000
  relay_range_end: 40000
YAML
  # The relay refuses private addresses; behind an address translator the call server itself has one.
  [ "$LOCAL" = "$IP" ] || echo "  allow_restricted_peer_cidrs: [\"$LOCAL/32\"]"
  cat << YAML
room:
  empty_timeout: 60
  enabled_codecs:
    - mime: audio/opus
    - mime: audio/red
keys:
  $(env_get HUMIQ_CALL_SERVER_KEY): $(env_get HUMIQ_CALL_SERVER_SECRET)
logging:
  level: warn
YAML
} > "$WORK/livekit.yaml"
install -m 640 "$WORK/livekit.yaml" "$C/livekit.yaml"
chgrp -R humiq-calls "$C"
chmod 750 "$C"
cat > "$ROOT/etc/systemd/system/humiq-calls.service" << UNIT
[Unit]
Description=HumIQ call server (LiveKit)
After=network-online.target
Wants=network-online.target
[Service]
User=humiq-calls
ExecStart=/usr/local/bin/humiq-livekit --config /etc/humiq-calls/livekit.yaml
Restart=always
RestartSec=3
LimitNOFILE=65536
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
[Install]
WantedBy=multi-user.target
UNIT
cat > "$ROOT/etc/systemd/system/humiq-live.service" << UNIT
[Unit]
Description=HumIQ live line (Laravel Reverb)
After=network.target
[Service]
User=$WEB_USER
WorkingDirectory=$APP
ExecStart=$(command -v php) artisan reverb:start
Restart=always
RestartSec=3
LimitNOFILE=65536
[Install]
WantedBy=multi-user.target
UNIT
(cd "$APP" && php artisan config:cache > /dev/null)
systemctl daemon-reload
systemctl enable humiq-live humiq-calls
systemctl restart humiq-live humiq-calls

# Only /media/rtc is the call server's: the rest of /media/ is the website's pictures, HumIQ's logo among them.
step "Website: /app/ (live line) and /media/rtc (call server) through $SERVER"
if [ "$SERVER" = nginx ]; then
  mkdir -p "$ROOT/etc/nginx/snippets"
  SNIPPET=/etc/nginx/snippets/humiq-calls.conf
  : > "$ROOT$SNIPPET"
  for pair in "app/ $LIVE_PORT/app/" "media/rtc 7880/rtc"; do
    set -- $pair
    cat >> "$ROOT$SNIPPET" << NGINX
location ^~ /$1 {
    proxy_pass http://127.0.0.1:$2;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host \$host;
    proxy_read_timeout 300s;
}
NGINX
  done
  if nginx -T 2> /dev/null | grep -qF "include $SNIPPET"; then
    nginx -t && systemctl reload nginx
  else
    echo "One line is yours to add, inside the https server { } block of $SITE:"
    echo "    include $SNIPPET;"
    echo "then: nginx -t && systemctl reload nginx, and run this script again to check."
  fi
else
  if [ "$SERVER" = apache2 ]; then
    a2enmod -q proxy proxy_http proxy_wstunnel > /dev/null
    CONF="$ROOT/etc/apache2/conf-enabled/humiq-calls.conf" TEST=apache2ctl
  else
    CONF="$ROOT/etc/httpd/conf.d/humiq-calls.conf" TEST=httpd
  fi
  AT="$("$TEST" -v | grep -oP 'Apache/\K[0-9.]+' | head -1)"
  mkdir -p "$(dirname "$CONF")"
  {
    echo "# Written by deploy/calls-setup.sh: HumIQ's live line and call server."
    if [ "$(printf '%s\n2.4.47\n' "$AT" | sort -V | head -1)" = 2.4.47 ]; then
      echo "ProxyPass \"/app/\" \"http://127.0.0.1:$LIVE_PORT/app/\" upgrade=websocket timeout=300"
      echo 'ProxyPass "/media/rtc" "http://127.0.0.1:7880/rtc" upgrade=websocket timeout=300'
    else
      # Older: the WebSocket addresses go over ws, the rest over http.
      echo "ProxyPass \"/app/\" \"ws://127.0.0.1:$LIVE_PORT/app/\" timeout=300"
      echo 'ProxyPassMatch "^/media/(rtc(/v[0-9]+)?)$" "ws://127.0.0.1:7880/$1" timeout=300'
      echo 'ProxyPass "/media/rtc" "http://127.0.0.1:7880/rtc" timeout=300'
    fi
  } > "$CONF"
  if ! "$TEST" -t; then
    rm -f "$CONF"
    stop "Apache refused the new settings; they were taken out again. The website was not touched."
  fi
  systemctl reload "$SERVER"
fi
if command -v getenforce > /dev/null && [ "$(getenforce)" != Disabled ]; then setsebool -P httpd_can_network_connect 1; fi

step "Firewall of this server"
OPEN=(3478/udp 7881/tcp 50000-60000/udp)
if systemctl is-active --quiet firewalld; then
  for port in "${OPEN[@]}"; do firewall-cmd -q --permanent --add-port="$port"; done
  firewall-cmd -q --reload
  echo "Opened in firewalld: ${OPEN[*]}"
elif command -v ufw > /dev/null && ufw status | grep -q "Status: active"; then
  for port in "${OPEN[@]}"; do ufw allow "${port/-/:}" > /dev/null; done
  echo "Opened in ufw: ${OPEN[*]}"
else
  echo "No firewall is running here."
fi

step "Checks"
bad=0
check() { # both services need a moment to come up
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    if "${@:2}" > /dev/null 2>&1; then echo "OK    $1"; return; fi
    sleep 1
  done
  echo "FAIL  $1"; bad=1
}
handshake() { # a WebSocket is answered with 101 and then stays open, so curl ends on its time limit
  local code
  code="$(curl -s -o /dev/null -m 2 -w '%{http_code}' --http1.1 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
    -H 'Sec-WebSocket-Key: aHVtaXEtY2FsbHMtY2hlaw==' -H "Origin: https://$SITE" "$1" || true)"
  [[ "$code" =~ ^($2)$ ]]
}
pictures() { # the call server answers a picture with its own "404 page not found"
  local body
  body="$(curl -sS -m 10 "${URL%/}/media/000000000000000000000000.png" | tr -d '\0')" && [[ "$body" != "404 page not found"* ]]
}
check "The live line runs (journalctl -u humiq-live)" systemctl is-active humiq-live
check "The call server runs (journalctl -u humiq-calls)" systemctl is-active humiq-calls
check "The website passes the live line on" handshake "$URL/app/$(env_get REVERB_APP_KEY)?protocol=7" 101
check "The website passes the call server on" handshake "${URL%/}/media/rtc" '401|400'
check "The website still serves its own pictures" pictures

echo
echo "Last step, only you can do it: open these in the firewall of your hosting provider (security group), for everyone:"
printf '    %s\n' "${OPEN[@]}"
echo "Then call a colleague who is on mobile data."
exit $bad
