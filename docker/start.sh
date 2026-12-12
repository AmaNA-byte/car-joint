#!/bin/sh
# Runs as root when the container starts, before Apache drops to www-data.
# Render mounts secret files under /etc/secrets (readable by root only), so copy them to a
# private folder the website can read, then start Apache.
set -e
PRIV=/var/car_hub_private
echo "Car Joint: secret files present: $(ls -A /etc/secrets 2>/dev/null | tr '\n' ' ')"
if [ -f /etc/secrets/.env ]; then
    cp /etc/secrets/.env "$PRIV/.env"
    if [ -f /etc/secrets/aiven-ca.pem ]; then
        cp /etc/secrets/aiven-ca.pem "$PRIV/aiven-ca.pem"
        sed -i "s#/etc/secrets/aiven-ca.pem#$PRIV/aiven-ca.pem#" "$PRIV/.env"
    fi
    chown root:www-data "$PRIV/.env" "$PRIV"/*.pem 2>/dev/null || true
    chmod 640 "$PRIV/.env" "$PRIV"/*.pem 2>/dev/null || true
else
    echo "Car Joint: WARNING /etc/secrets/.env is missing - add it under Environment > Secret Files"
fi
exec apache2-foreground
