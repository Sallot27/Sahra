#!/usr/bin/env bash
# سهرة: our own WebSocket server (Laravel Reverb) on one cheap Linux box — Oracle Cloud Always Free in
# Jeddah/Riyadh (0 SAR) or any Ubuntu 22.04/24.04 VPS. No per-message or per-connection fees.
#
#   sudo REVERB_APP_ID=... REVERB_APP_KEY=... REVERB_APP_SECRET=... WS_HOST=ws.example.com \
#        APP_URLS="https://sahra-production-5pbfil.laravel.cloud" bash setup.sh
#
# WS_HOST: a DNS name pointing at this box (no domain? use <ip-with-dashes>.sslip.io, e.g. 141-147-1-2.sslip.io).
# The three REVERB_APP_* values must be the same ones the Laravel app uses (it signs every room join with them).
set -euo pipefail
: "${REVERB_APP_ID:?}" "${REVERB_APP_KEY:?}" "${REVERB_APP_SECRET:?}" "${WS_HOST:?}" "${APP_URLS:?}"
REPO="${REPO:-https://github.com/Sallot27/Sahra.git}"
# One Reverb process holds many thousands of connections (with the uv event loop). WORKERS>1 runs several,
# joined through Redis; keep 1 until a load test shows one core is full.
WORKERS="${WORKERS:-1}"

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq software-properties-common curl git unzip redis-server debian-keyring debian-archive-keyring apt-transport-https
add-apt-repository -y ppa:ondrej/php
curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt > /etc/apt/sources.list.d/caddy-stable.list
apt-get update -q
apt-get install -yq php8.4-cli php8.4-mbstring php8.4-xml php8.4-curl php8.4-redis php8.4-sqlite3 php8.4-intl php8.4-zip php8.4-dev libuv1-dev caddy
pecl list | grep -q '^uv ' || (yes '' | pecl install uv-beta && echo "extension=uv.so" > /etc/php/8.4/mods-available/uv.ini && phpenmod uv) || true
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

id sahra >/dev/null 2>&1 || useradd -r -m -d /opt/sahra -s /usr/sbin/nologin sahra
[ -d /opt/sahra/app/.git ] || sudo -u sahra git clone --depth 1 "$REPO" /opt/sahra/app
cd /opt/sahra/app && sudo -u sahra git pull -q
sudo -u sahra composer install -q --no-dev --optimize-autoloader --no-interaction

# allowed origins: the site's own addresses only
ORIGINS=$(echo "$APP_URLS" | tr ',' '\n' | sed -E 's#https?://##; s#/.*##' | paste -sd, -)
cat > /opt/sahra/app/.env <<ENV
APP_NAME=sahra-realtime
APP_ENV=production
APP_KEY=base64:$(head -c32 /dev/urandom | base64)
APP_DEBUG=false
LOG_CHANNEL=stderr
DB_CONNECTION=sqlite
DB_DATABASE=/opt/sahra/app/database/realtime.sqlite
CACHE_STORE=array
BROADCAST_CONNECTION=reverb
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_HOST=${WS_HOST}
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_APP_ID=${REVERB_APP_ID}
REVERB_APP_KEY=${REVERB_APP_KEY}
REVERB_APP_SECRET=${REVERB_APP_SECRET}
REVERB_APP_ALLOWED_ORIGINS=${ORIGINS}
# only room members may send into a room, and a flooding connection is cut off (a phone of ours sends ~8/s at most)
REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM=members
REVERB_APP_RATE_LIMITING_ENABLED=true
REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS=200
REVERB_APP_RATE_LIMIT_DECAY_SECONDS=10
REVERB_APP_RATE_LIMIT_TERMINATE=true
REVERB_APP_MAX_MESSAGE_SIZE=10000
REVERB_SCALING_ENABLED=$([ "$WORKERS" -gt 1 ] && echo true || echo false)
REDIS_HOST=127.0.0.1
ENV
chown sahra:sahra /opt/sahra/app/.env && chmod 600 /opt/sahra/app/.env
sudo -u sahra touch /opt/sahra/app/database/realtime.sqlite

# many connections: lift the open-file limit
cat > /etc/security/limits.d/sahra.conf <<LIM
sahra soft nofile 200000
sahra hard nofile 200000
LIM
sysctl -w net.core.somaxconn=8192 >/dev/null; echo "net.core.somaxconn=8192" > /etc/sysctl.d/90-sahra.conf

# one Reverb process per core on ports 8080, 8081, …; Caddy spreads connections over them
UPSTREAMS=""
for i in $(seq 0 $((WORKERS-1))); do
  PORT=$((8080+i)); UPSTREAMS="$UPSTREAMS 127.0.0.1:$PORT"
  cat > /etc/systemd/system/sahra-reverb@$PORT.service <<UNIT
[Unit]
Description=سهرة Reverb (port $PORT)
After=network.target redis-server.service
[Service]
User=sahra
WorkingDirectory=/opt/sahra/app
ExecStart=/usr/bin/php artisan reverb:start --host=127.0.0.1 --port=$PORT --no-interaction
Restart=always
RestartSec=2
LimitNOFILE=200000
[Install]
WantedBy=multi-user.target
UNIT
  systemctl enable --now sahra-reverb@$PORT
done

cat > /etc/caddy/Caddyfile <<CADDY
${WS_HOST} {
  reverse_proxy${UPSTREAMS} {
    lb_policy least_conn
  }
}
CADDY
systemctl reload caddy || systemctl restart caddy

# Oracle images block ports in iptables as well as in the cloud firewall
iptables -C INPUT -p tcp --dport 443 -j ACCEPT 2>/dev/null || iptables -I INPUT -p tcp --dport 443 -j ACCEPT
iptables -C INPUT -p tcp --dport 80 -j ACCEPT 2>/dev/null || iptables -I INPUT -p tcp --dport 80 -j ACCEPT
command -v netfilter-persistent >/dev/null && netfilter-persistent save || true

echo
echo "✓ Reverb is running on wss://${WS_HOST} with ${WORKERS} process(es)."
echo "  On Laravel Cloud set: REVERB_HOST=${WS_HOST} REVERB_PORT=443 REVERB_SCHEME=https (and the same REVERB_APP_*),"
echo "  SAHRA_WS_MAX_CONNECTIONS=20000, SAHRA_WS_DAILY_MESSAGES=0 (no daily cap), then redeploy."
