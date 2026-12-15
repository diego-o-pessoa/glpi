#!/bin/bash
set -e

# SQL Server driver (pdo_sqlsrv) for the Ativa Usuarios plugin (employee lookup
# in the Protheus database). The container is rebuilt from the image, so the
# extension is installed again on each start, in the background (never blocks
# or breaks GLPI; log in /var/log/ativa-sqlsrv.log). Run it now without
# restarting: docker exec glpi_web bash /opt/glpi-start-ssl.sh --sqlsrv-only
install_sqlsrv_run() {
    set +e
    # Only one install at a time (the background one at start and a manual run)
    exec 9>/var/lock/ativa-sqlsrv.lock
    if ! flock -w 900 9; then
        echo "outra instalacao do pdo_sqlsrv ainda esta rodando"
        return 0
    fi
    phpv=$(php -n -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
    extdir=$(php -n -r 'echo ini_get("extension_dir");')
    # A failed earlier run may have enabled the module without the .so: every
    # php call then prints a startup warning. Disable it until the build works.
    if [ ! -f "${extdir}/pdo_sqlsrv.so" ] && [ -f "/etc/php/${phpv}/mods-available/pdo_sqlsrv.ini" ]; then
        phpdismod -v "${phpv}" pdo_sqlsrv 2>/dev/null
        rm -f "/etc/php/${phpv}/mods-available/pdo_sqlsrv.ini"
    fi
    if php -m 2>/dev/null | grep -qi '^pdo_sqlsrv$'; then
        echo "pdo_sqlsrv ja instalado"
        return 0
    fi
    . /etc/os-release
    echo "== $(date) instalando pdo_sqlsrv para PHP ${phpv} (${ID} ${VERSION_ID})"
    export DEBIAN_FRONTEND=noninteractive
    # Wait for another apt/dpkg instead of failing on the lock
    apt_get() { apt-get -o DPkg::Lock::Timeout=600 "$@"; }
    # The image ships the packages.sury.org (PHP) key, which expires: apt then
    # refuses that repository and php-dev/pecl cannot be installed. Refresh
    # the key in the classic location and in any signed-by file of the list.
    if grep -rqs 'packages.sury.org' /etc/apt/sources.list /etc/apt/sources.list.d/; then
        sury_key=$(mktemp)
        if curl -fsSL https://packages.sury.org/php/apt.gpg -o "$sury_key" && [ -s "$sury_key" ]; then
            install -m 0644 "$sury_key" /etc/apt/trusted.gpg.d/php.gpg
            for kf in $(grep -rhos 'signed-by=[^] ]*' /etc/apt/sources.list /etc/apt/sources.list.d/ | sed 's/signed-by=//' | sort -u); do
                if grep -rqs "signed-by=${kf}.*packages.sury.org" /etc/apt/sources.list /etc/apt/sources.list.d/; then
                    install -m 0644 "$sury_key" "$kf"
                fi
            done
            echo "chave do packages.sury.org renovada"
        fi
        rm -f "$sury_key"
    fi
    apt_get update
    apt_get install -y curl gnupg ca-certificates
    curl -fsSL https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor --yes -o /usr/share/keyrings/microsoft-prod.gpg
    echo "deb [signed-by=/usr/share/keyrings/microsoft-prod.gpg] https://packages.microsoft.com/${ID}/${VERSION_ID%%.*}/prod ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/mssql-release.list
    apt_get update
    ACCEPT_EULA=Y apt_get install -y msodbcsql18 unixodbc-dev
    apt_get install -y "php${phpv}-dev" php-pear build-essential
    pecl channel-update pecl.php.net
    printf '\n' | pecl install -f pdo_sqlsrv
    if [ ! -f "${extdir}/pdo_sqlsrv.so" ]; then
        echo "== FALHOU: o pecl nao gerou ${extdir}/pdo_sqlsrv.so"
        return 0
    fi
    echo 'extension=pdo_sqlsrv.so' > "/etc/php/${phpv}/mods-available/pdo_sqlsrv.ini"
    phpenmod -v "${phpv}" pdo_sqlsrv
    if php -m 2>/dev/null | grep -qi '^pdo_sqlsrv$'; then
        # Apache may still be starting: wait for it before reloading
        for _ in $(seq 1 60); do pgrep -x apache2 >/dev/null && break; sleep 2; done
        apache2ctl graceful
        echo "== pdo_sqlsrv instalado"
    else
        echo "== FALHOU: pdo_sqlsrv nao carregou"
    fi
}

# Roda a instalacao sem deixar o apt reiniciar o Apache: um pacote do PHP
# atualizado reinicia o apache2 no postinst, isso derruba o Apache em primeiro
# plano e o container reinicia (GLPI fora do ar por ~1 min). Depois de uma
# falha so tenta de novo depois de 12 h, para nao repetir a cada reinicio.
install_sqlsrv() {
    local mark=/var/lib/ativa-sqlsrv.failed
    if [ -f "$mark" ] && [ -n "$(find "$mark" -mmin -720 2>/dev/null)" ]; then
        echo "pdo_sqlsrv falhou ha menos de 12 h; nova tentativa depois"
        return 0
    fi
    printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d
    chmod 0755 /usr/sbin/policy-rc.d
    install_sqlsrv_run
    rm -f /usr/sbin/policy-rc.d
    if php -m 2>/dev/null | grep -qi '^pdo_sqlsrv$'; then
        rm -f "$mark"
    else
        touch "$mark"
    fi
    return 0
}

if [ "${1:-}" = "--sqlsrv-only" ]; then
    install_sqlsrv 2>&1 | tee -a /var/log/ativa-sqlsrv.log
    exit 0
fi
if [ "${ATIVA_SQLSRV:-1}" != "0" ]; then
    ( install_sqlsrv >> /var/log/ativa-sqlsrv.log 2>&1 & )
fi

a2enmod ssl
a2disconf glpi-plugins || true
rm -f /var/www/html/glpi/public/plugins
a2ensite default-ssl

# Update packages can contain the official GLPI Agent MSI. Keep the PHP limit
# slightly above the 250 MB limit enforced by the plugin itself.
#
# Sessions: the Debian PHP packages ship with session.gc_probability=0 and rely
# on a host cron (/etc/cron.d/php) that never runs inside this container, so
# expired session files were never removed (hundreds of thousands piled up in
# files/_sessions). Turn PHP's own garbage collector on. A session idle for
# more than 8 hours expires (users have to log in again after that).
session_lifetime=28800
for php_conf_dir in /etc/php/*/apache2/conf.d; do
    [ -d "$php_conf_dir" ] || continue
    printf '%s\n' 'upload_max_filesize=256M' 'post_max_size=260M' 'memory_limit=512M' > "$php_conf_dir/99-ativa-uploads.ini"
    printf '%s\n' 'session.gc_probability=1' 'session.gc_divisor=1000' "session.gc_maxlifetime=${session_lifetime}" > "$php_conf_dir/99-ativa-sessions.ini"
    # OPcache: GLPI compiles thousands of PHP files on every request without it.
    # With the bytecode cached each request takes a fraction of the time, so a
    # worker is free again much sooner (more users with the same 50 workers).
    # Files are rechecked every 2 s: a git pull shows up almost at once.
    printf '%s\n' 'opcache.enable=1' 'opcache.memory_consumption=256' 'opcache.interned_strings_buffer=32' \
        'opcache.max_accelerated_files=40000' 'opcache.validate_timestamps=1' 'opcache.revalidate_freq=2' \
        'realpath_cache_size=4096K' 'realpath_cache_ttl=600' > "$php_conf_dir/99-ativa-opcache.ini"
done

# Apache workers: each one loads GLPI (tens of MB). The default limit (150)
# exceeds the host memory (8 GB, no swap, shared with MySQL and other
# containers): a burst of requests - e.g. every computer downloading the
# unified installer after "Verificar agora" - made the whole server freeze.
# Requests above the limit wait in the queue instead of exhausting memory.
apache_workers="${APACHE_MAX_WORKERS:-50}"
# KeepAlive: with prefork, a kept-alive connection holds a whole worker idle
# until the timeout (Debian default 5 s). The agents (Guardian every ~12 s,
# Updater, Wallpaper, Workspace), the Ativa Atendimento app (every 5 s) and the
# live ticket list (every 15 s) poll all the time, so most of the 50 workers
# sat idle waiting on those connections and real users hit "server reached
# MaxRequestWorkers" (timeout). A short timeout frees the worker right away.
keepalive_timeout="${APACHE_KEEPALIVE_TIMEOUT:-2}"
cat > /etc/apache2/conf-available/ativa-workers.conf <<CONF
KeepAlive On
KeepAliveTimeout ${keepalive_timeout}
MaxKeepAliveRequests 100
<IfModule mpm_prefork_module>
    ServerLimit ${apache_workers}
    MaxRequestWorkers ${apache_workers}
    MaxConnectionsPerChild 2000
</IfModule>
<IfModule mpm_event_module>
    MaxRequestWorkers ${apache_workers}
    MaxConnectionsPerChild 2000
</IfModule>
CONF
# A copy edited by hand inside conf-enabled (sed -i turns the symlink into a
# real file) makes a2enconf fail and, with set -e, the container restarts in a
# loop. Always recreate the link from conf-available.
rm -f /etc/apache2/conf-enabled/ativa-workers.conf
a2enconf ativa-workers

# The GLPI tree is a bind mount. Files created by maintenance commands on the
# host may therefore arrive with an owner that Apache/PHP cannot write as.
glpi_files_dir=/var/www/html/glpi/files
if [ -d "$glpi_files_dir" ]; then
    # Drop sessions that already expired before fixing permissions: the
    # recursive pass below would otherwise walk every stale session file.
    if [ -d "$glpi_files_dir/_sessions" ]; then
        find "$glpi_files_dir/_sessions" -maxdepth 1 -type f -name 'sess_*' -mmin +$((session_lifetime / 60)) -delete
    fi
    chown -R www-data:www-data "$glpi_files_dir"
    find "$glpi_files_dir" -type d -exec chmod 0750 {} +
    find "$glpi_files_dir" -type f -exec chmod 0640 {} +
fi

exec /opt/glpi-start.sh
