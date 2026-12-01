#!/bin/bash
set -e

# Defaults from environment variables.
# Export so PHP subprocesses can read them via getenv().
export MOODLE_URL=${MOODLE_URL:-http://localhost}
export DB_HOST=${DB_HOST:-mariadb}
export DB_NAME=${DB_NAME:-moodle}
export DB_USER=${DB_USER:-moodleuser}
export DB_PASS=${DB_PASS:-moodlepass}
export ADMIN_USER=${ADMIN_USER:-admin}
export ADMIN_PASS=${ADMIN_PASS:-Admin123!}
export ADMIN_EMAIL=${ADMIN_EMAIL:-admin@example.com}

echo "========================================="
echo "Moodle Docker container starting"
echo "========================================="
echo "Moodle URL: $MOODLE_URL"
echo "Web docroot: ${MOODLE_DOCROOT:-/var/www/html/public}"
echo "Database host: $DB_HOST"
echo "Database name: $DB_NAME"
echo "========================================="

# Wait for MariaDB
echo "Waiting for MariaDB..."
RETRIES=30
until php -r "new mysqli(getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_NAME'));" &> /dev/null || [ $RETRIES -eq 0 ]; do
    echo "Waiting for MariaDB, $((RETRIES--)) remaining attempts..."
    sleep 2
done

if [ $RETRIES -eq 0 ]; then
    echo "ERROR: Could not connect to MariaDB"
    exit 1
fi

echo "MariaDB is ready."

# Install Moodle if not already done
if [ ! -f /var/www/html/config.php ]; then
    echo "========================================="
    echo "Installing Moodle..."
    echo "========================================="
    cd /var/www/html

    # Check if database tables already exist (previous install without config.php)
    DB_EXISTS=$(php -r "
        \$m = new mysqli(getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_NAME'));
        \$r = \$m->query('SHOW TABLES');
        echo \$r->num_rows;
    " 2>/dev/null || echo "0")

    SKIP_DB=""
    if [ "$DB_EXISTS" -gt 0 ]; then
        echo "Database tables found, skipping database setup..."
        SKIP_DB="--skip-database"
    fi

    php admin/cli/install.php \
        --wwwroot="${MOODLE_URL}" \
        --dataroot="/var/moodledata" \
        --dbtype="mariadb" \
        --dbhost="${DB_HOST}" \
        --dbname="${DB_NAME}" \
        --dbuser="${DB_USER}" \
        --dbpass="${DB_PASS}" \
        --fullname="Moodle Site" \
        --shortname="Moodle" \
        --adminuser="${ADMIN_USER}" \
        --adminpass="${ADMIN_PASS}" \
        --adminemail="${ADMIN_EMAIL}" \
        --non-interactive \
        --agree-license \
        $SKIP_DB

    # Only fix config.php ownership - Dockerfile already set correct permissions
    # on the rest of /var/www/html. No need to chown the entire tree at runtime.
    chown www-data:www-data /var/www/html/config.php
    chmod 644 /var/www/html/config.php

    echo "========================================="
    echo "Moodle installed successfully."
    echo "========================================="
    echo "URL: $MOODLE_URL"
    echo "Admin: $ADMIN_USER"
    echo "========================================="
else
    echo "Moodle already installed, skipping."
fi

# Inject reverse proxy settings when MOODLE_URL is HTTPS.
# nginx terminates SSL and forwards plain HTTP to Apache; without these
# settings Moodle sees HTTP, compares against https:// wwwroot, and loops.
# Each setting is checked independently so a partial config (only one
# of the two present) is repaired rather than skipped.
if [[ "$MOODLE_URL" == https://* ]] && [ -f "/var/www/html/config.php" ]; then
    INJECTED=0
    # The address pattern requires an actual assignment to $CFG->wwwroot
    # (anchored on `=`, allowing leading whitespace). Without the `=`
    # anchor the previous version also matched lines like
    # `$CFG->wwwroot_backup = ...` and would inject after each match.
    if ! grep -Eq '^\s*\$CFG->reverseproxy\s*=' "/var/www/html/config.php"; then
        sed -i "/^\s*\$CFG->wwwroot\s*=/a \$CFG->reverseproxy = true;" "/var/www/html/config.php"
        INJECTED=1
    fi
    if ! grep -Eq '^\s*\$CFG->sslproxy\s*=' "/var/www/html/config.php"; then
        sed -i "/^\s*\$CFG->wwwroot\s*=/a \$CFG->sslproxy     = true;" "/var/www/html/config.php"
        INJECTED=1
    fi
    if [ "$INJECTED" -eq 1 ]; then
        echo "Reverse proxy settings ensured in config.php."
    fi
fi

# Fix Moodle HTTP security for Docker integration.
# By default Moodle blocks curl to 172.16.0.0/12 (Docker network range)
# and only allows ports 443 and 80. We unblock Docker IPs and add port 8000
# so the plugin can reach the Vektra API on the internal Docker network.
#
# These values are written on EVERY container start, so changes made in the
# Moodle admin UI do not survive a restart. To use other values (for example a
# Vektra API on host.docker.internal:8443, which needs port 8443 allowed and
# 192.168.0.0/16 unblocked on Docker Desktop), set them in the environment as
# comma-separated lists; unset or empty keeps the defaults below:
#   MOODLE_CURL_ALLOWED_PORTS   e.g. "443,80,8000,8443"
#   MOODLE_CURL_BLOCKED_HOSTS   e.g. "127.0.0.0/8,10.0.0.0/8,0.0.0.0,localhost,169.254.169.254,0000::1"
# An invalid port list is ignored with a warning and the default ports are used.
if [ -f /var/www/html/config.php ]; then
    php -r '
        define("CLI_SCRIPT", true);
        require("/var/www/html/config.php");
        $list = function (string $name): array {
            $raw = (string) getenv($name);
            return array_values(array_filter(array_map("trim", explode(",", $raw)), "strlen"));
        };
        $ports = $list("MOODLE_CURL_ALLOWED_PORTS");
        foreach ($ports as $port) {
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                echo "WARNING: MOODLE_CURL_ALLOWED_PORTS has an invalid port ($port): using the defaults.\n";
                $ports = [];
                break;
            }
        }
        $blocked = $list("MOODLE_CURL_BLOCKED_HOSTS");
        if (!$ports) {
            $ports = ["443", "80", "8000"];
        }
        if (!$blocked) {
            $blocked = ["127.0.0.0/8", "192.168.0.0/16", "10.0.0.0/8", "0.0.0.0", "localhost",
                "169.254.169.254", "0000::1"];
        }
        set_config("curlsecurityallowedport", implode("\n", $ports));
        set_config("curlsecurityblockedhosts", implode("\n", $blocked));
        echo "Allowed ports: " . implode(",", $ports) . "\n";
    ' 2>/dev/null && echo "HTTP security configured for Docker integration." || true
fi

# Ensure n8n WS token exists in Moodle DB.
# The token must match MOODLE_WS_TOKEN in the n8n stack .env.
# tokentype=0 (EXTERNAL_TOKEN_PERMANENT) is required — omitting it causes insert failure.
#
# N8N_WS_TOKEN is a provisioning input, not the source of truth for token existence.
# Unsetting it is a no-op: any pre-existing token row stays active. To revoke, delete
# the token via Moodle admin UI (Site administration → Server → Web services → Manage
# tokens) or disable the n8n_ingestion external service. Auto-revoke on empty env was
# considered and rejected: an accidental deploy without the env (missing .env, unset
# variable) would silently destroy a working production credential.
if [ -n "${N8N_WS_TOKEN:-}" ] && [ -f /var/www/html/config.php ]; then
    php -r "
        define('CLI_SCRIPT', true);
        require('/var/www/html/config.php');
        \$token_value = getenv('N8N_WS_TOKEN');
        \$service = \$DB->get_record('external_services', ['shortname' => 'n8n_ingestion']);
        if (!\$service) { echo \"n8n_ingestion WS service not found, skipping token setup.\n\"; exit(0); }
        \$admin = \$DB->get_record('user', ['username' => getenv('ADMIN_USER') ?: 'admin']);
        if (!\$admin) { echo \"Admin user not found, skipping token setup.\n\"; exit(0); }
        // Use get_records (plural) to recover from pre-existing duplicates left by an
        // earlier buggy version of this script (lookup keyed on token value would insert
        // a new row on every rotation). Keep oldest, delete the rest.
        \$rows = \$DB->get_records('external_tokens', ['externalserviceid' => \$service->id, 'userid' => \$admin->id, 'tokentype' => 0], 'timecreated ASC, id ASC');
        \$existing = false;
        if (count(\$rows) > 0) {
            \$existing = array_shift(\$rows);
            if (count(\$rows) > 0) {
                \$dup_count = count(\$rows);
                foreach (\$rows as \$dup) { \$DB->delete_records('external_tokens', ['id' => \$dup->id]); }
                echo \"n8n WS token: removed \" . \$dup_count . \" duplicate(s).\n\";
            }
        }
        if (\$existing) {
            if (\$existing->token !== \$token_value) {
                \$existing->token = \$token_value;
                \$DB->update_record('external_tokens', \$existing);
                echo \"n8n WS token updated.\n\";
            } else {
                echo \"n8n WS token already present and matches.\n\";
            }
        } else {
            \$r = new stdClass();
            \$r->token              = \$token_value;
            \$r->tokentype          = 0;
            \$r->userid             = \$admin->id;
            \$r->externalserviceid  = \$service->id;
            \$r->contextid          = context_system::instance()->id;
            \$r->creatorid          = \$admin->id;
            \$r->timecreated        = time();
            \$r->validuntil         = 0;
            \$DB->insert_record('external_tokens', \$r);
            echo \"n8n WS token created.\n\";
        }
    " || echo "WARNING: n8n WS token setup failed (non-fatal)."
fi

echo "Starting Apache..."
exec "$@"
