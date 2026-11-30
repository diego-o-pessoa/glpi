#!/usr/bin/env bash
# Rotacao dos logs do Apache do conteiner do GLPI (glpi_web).
# Compacta cada log para fora do conteiner, esvazia o original e apaga as
# copias antigas. Feito para rodar 1x por semana pelo cron do servidor:
#   30 3 * * 0 /opt/glpi/rotate-apache-logs.sh >> /var/log/glpi-rotate-logs.log 2>&1
set -Eeuo pipefail

container="${GLPI_WEB_CONTAINER:-glpi_web}"
archive_dir="${GLPI_LOG_ARCHIVE_DIR:-/opt/backups_glpi/apache_logs}"
keep_days="${GLPI_LOG_KEEP_DAYS:-28}"
timestamp="$(date +%Y%m%d_%H%M%S)"
logs=(access-ssl-glpi.log access-glpi.log error-ssl-glpi.log error.log other_vhosts_access.log access.log)

if ! docker inspect "$container" >/dev/null 2>&1; then
    echo "ERRO: o container $container nao existe." >&2
    exit 1
fi

mkdir -p -- "$archive_dir"
echo "$(date '+%F %T') Rotacao dos logs do Apache ($container)"

for log in "${logs[@]}"; do
    path="/var/log/apache2/${log}"
    size="$(docker exec "$container" sh -c "[ -f '$path' ] && stat -c %s '$path' || echo 0")"
    if [ "${size:-0}" -le 0 ]; then
        continue
    fi
    target="${archive_dir}/${log%.log}_${timestamp}.log.gz"
    # Copia compactada para fora do conteiner e so entao esvazia o original
    # (o Apache continua escrevendo no mesmo arquivo, sem precisar reiniciar).
    if docker exec "$container" cat "$path" | gzip -6 > "${target}.partial"; then
        mv -- "${target}.partial" "$target"
        docker exec "$container" sh -c ": > '$path'"
        echo "  $log: $(numfmt --to=iec "$size" 2>/dev/null || echo "$size bytes") -> $(du -h "$target" | cut -f1) em $target"
    else
        rm -f -- "${target}.partial"
        echo "  ERRO ao copiar $log; o original foi mantido." >&2
    fi
done

# Apaga copias com mais de $keep_days dias.
find "$archive_dir" -maxdepth 1 -type f -name '*.log.gz' -mtime +"$keep_days" -print -delete | sed 's/^/  removido: /'
echo "$(date '+%F %T') Concluido. Espaco usado pelas copias: $(du -sh "$archive_dir" | cut -f1)"
