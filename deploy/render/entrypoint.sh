#!/usr/bin/env bash
set -euo pipefail

cd /var/www/retail-erp

PORT_VALUE="${PORT:-10000}"
if [[ ! "$PORT_VALUE" =~ ^[0-9]+$ ]] || (( PORT_VALUE < 1 || PORT_VALUE > 65535 )); then
  echo "PORT no válido." >&2
  exit 1
fi
sed -i -E "s/^Listen 80$/Listen ${PORT_VALUE}/" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT_VALUE}>/" /etc/apache2/sites-available/000-default.conf

export APP_ENV="${APP_ENV:-production}"
export APP_DEMO_PUBLIC_ACCESS="${APP_DEMO_PUBLIC_ACCESS:-1}"
export APP_DB_PATH="${APP_DB_PATH:-/var/data/system16.sqlite}"
export APP_BUSY_TIMEOUT_MS="${APP_BUSY_TIMEOUT_MS:-5000}"

if [[ -z "${APP_PUBLIC_BASE_URL:-}" ]]; then
  if [[ -n "${RENDER_EXTERNAL_URL:-}" ]]; then
    export APP_PUBLIC_BASE_URL="${RENDER_EXTERNAL_URL%/}"
  elif [[ -n "${RENDER_EXTERNAL_HOSTNAME:-}" ]]; then
    export APP_PUBLIC_BASE_URL="https://${RENDER_EXTERNAL_HOSTNAME}"
  fi
fi

if [[ -z "${APP_QR_HMAC_KEY:-}" ]]; then
  export APP_QR_HMAC_KEY="$(php -r 'echo bin2hex(random_bytes(32));')"
fi

mkdir -p "$(dirname "$APP_DB_PATH")" var/log var/private/reports var/private/keys
chown -R www-data:www-data "$(dirname "$APP_DB_PATH")" var/log var/private

runuser -u www-data -- php bin/init.php
runuser -u www-data -- php bin/migrate.php
runuser -u www-data -- php bin/seed_render_demo.php

# El proxy de la plataforma termina HTTPS. La aplicación usa X-Forwarded-Proto
# para emitir cookies seguras y validar el origen público.
cat > /usr/local/etc/php/conf.d/99-retail-erp-demo.ini <<'PHPINI'
display_errors=Off
log_errors=On
expose_php=Off
session.use_strict_mode=1
session.use_only_cookies=1
session.cookie_httponly=1
session.cookie_samesite=Lax
PHPINI

apache2-foreground
