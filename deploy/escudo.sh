#!/usr/bin/env bash
# Atajos para producción de EscudoSST (se ejecuta desde la carpeta del proyecto en el servidor).
#   ./deploy/escudo.sh build            construir imágenes (api y web)
#   ./deploy/escudo.sh up               levantar o actualizar todo
#   ./deploy/escudo.sh migrate          migraciones de la base principal (rol dueño) y de la base médica
#   ./deploy/escudo.sh smoke            prueba rápida: bases, migraciones, Redis, archivos, llaves y páginas (la corre «update»)
#   ./deploy/escudo.sh artisan <cmd>    cualquier comando de Laravel (como www-data)
#   ./deploy/escudo.sh logs [servicio]  registros (Ctrl+C para salir)
#   ./deploy/escudo.sh ps               estado de los contenedores
#   ./deploy/escudo.sh watchdog         reinicia el programador si se trabó (lo corre el cron cada 5 min)
#   ./deploy/escudo.sh update           copia previa + git pull + build + up + migrate + smoke (sin copia buena no sigue)
#   ./deploy/escudo.sh restore-test     prueba de restauración de la última copia en una base temporal (queda registrada)
#   ./deploy/escudo.sh domain <dominio> publica el dominio propio (ya verificado) de una consultora, con su certificado
#   ./deploy/escudo.sh domains-sync     publica solos los dominios verificados en la página (va en el cron, cada 10 min)
# Nunca usar «down -v»: borra las bases de datos.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"

ENV_FILE=deploy/backend.env
if [ ! -f "$ENV_FILE" ]; then
  echo "Falta $ENV_FILE. Cópialo desde deploy/backend.env.example y complétalo." >&2
  exit 1
fi
DC=(docker compose -f compose.prod.yml --env-file "$ENV_FILE")

# M-CON RN-CON-05: publica el dominio propio (ya verificado por DNS) de una consultora, con su certificado.
publish_domain() {
  local D="$1"
  [[ "$D" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$ ]] || { echo "Dominio no válido: $D" >&2; return 1; }
  "${DC[@]}" exec -T -u www-data api php artisan escudo:con-domain "$D" || return 1
  local CONF="/etc/nginx/sites-available/escudo-cliente-$D"
  sed -e "s/server_name escudosst.intelectalab.com;/server_name $D;/" -e '/Strict-Transport-Security/d'     deploy/nginx-escudosst.intelectalab.com.conf | sudo tee "$CONF" >/dev/null
  sudo ln -sf "$CONF" "/etc/nginx/sites-enabled/escudo-cliente-$D"
  if ! { sudo nginx -t && sudo systemctl reload nginx && sudo certbot --nginx -d "$D" --redirect --non-interactive --agree-tos --keep-until-expiring; }; then
    # Si falla (por ejemplo el CNAME aún no apunta aquí), se retira para no dejar un sitio a medias.
    sudo rm -f "/etc/nginx/sites-enabled/escudo-cliente-$D" "$CONF"
    sudo nginx -t && sudo systemctl reload nginx
    return 1
  fi
  echo "Publicado: https://$D"
}

# Migraciones de la base médica: cada backend/database/migrations/medical/*.sql que aún no figure en medical_migrations
# se aplica una sola vez, en una transacción, como escudo_med_owner (el dueño de las tablas médicas, sin inicio de
# sesión: se asume desde el superusuario del contenedor). Deben ser idempotentes, como las de la base principal,
# porque una instalación nueva ya trae database/schema_medical.sql y luego pasa por aquí.
migrate_medical() {
  local PSQL=("${DC[@]}" exec -T pg-medical psql -v ON_ERROR_STOP=1 -U postgres -d escudo_medical -q)
  "${PSQL[@]}" -c "CREATE TABLE IF NOT EXISTS medical_migrations (migration text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now()); GRANT SELECT ON medical_migrations TO escudo_med_app;"
  local f name
  for f in "$ROOT"/backend/database/migrations/medical/*.sql; do
    [ -e "$f" ] || continue
    name="$(basename "$f" .sql)"
    [[ "$name" =~ ^[0-9a-z_]+$ ]] || { echo "Nombre de migración médica no válido: $name" >&2; return 1; }
    if [ "$("${PSQL[@]}" -At -c "select 1 from medical_migrations where migration = '$name'")" = "1" ]; then continue; fi
    echo ">> Base médica: $name"
    { echo "BEGIN; SET LOCAL ROLE escudo_med_owner;"; cat "$f"; echo ";"; echo "RESET ROLE; INSERT INTO medical_migrations (migration) VALUES ('$name'); COMMIT;"; } | "${PSQL[@]}"
  done
}

# Prueba rápida después de levantar una versión: el comando de Laravel revisa bases, migraciones, Redis, archivos y
# llaves; luego se piden la portada, el login y /up por el proxy local. Si algo falla lo dice claro y sale con 1.
smoke() {
  local ok=0 u code
  "${DC[@]}" exec -T -u www-data api php artisan escudo:smoke || ok=1
  for u in /up / /login; do
    code="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "http://127.0.0.1:8096$u" || true)"
    if [ "$code" = "200" ]; then echo "  OK     página $u"; else echo "  FALLA  página $u (HTTP $code)"; ok=1; fi
  done
  if [ "$ok" -ne 0 ]; then
    echo "!! La prueba rápida encontró fallas: la versión quedó levantada, revisa los mensajes de arriba." >&2
    return 1
  fi
}

case "${1:-}" in
  build)   "${DC[@]}" build ;;
  up)      "${DC[@]}" up -d --remove-orphans ;;
  migrate)
    "${DC[@]}" exec -T -u www-data api php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
    migrate_medical
    ;;
  smoke)   smoke ;;
  artisan) shift; "${DC[@]}" exec -u www-data api php artisan "$@" ;;
  logs)    shift; "${DC[@]}" logs -f --tail=100 "$@" ;;
  ps)      "${DC[@]}" ps ;;
  update)
    # docs/15 §8 paso 2: copia de seguridad previa de las bases antes de tocar nada. Si falla, no se actualiza.
    # (Solo para la primera instalación, cuando aún no hay contenedores: SKIP_BACKUP=1 ./deploy/escudo.sh update)
    if [ "${SKIP_BACKUP:-0}" = "1" ]; then
      echo ">> Sin copia previa (SKIP_BACKUP=1)."
    else
      echo ">> Copia de seguridad previa (base principal y médica)"
      if ! "${DC[@]}" exec -T -u www-data api php artisan escudo:backup --target=all; then
        echo "La copia de seguridad previa falló: la actualización se detuvo y no se cambió nada." >&2
        echo "Revisa el error de arriba (o «Salud del sistema › Copias de seguridad») y vuelve a intentarlo." >&2
        exit 1
      fi
    fi
    git pull --ff-only
    "${DC[@]}" build
    "${DC[@]}" up -d --remove-orphans
    # El volumen de archivos médicos nace vacío y de root: que lo pueda escribir la aplicación.
    "${DC[@]}" exec -T -u root api sh -c 'chown www-data:www-data storage/app/private/medical && chmod 700 storage/app/private/medical'
    "${DC[@]}" exec -T -u www-data api php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
    migrate_medical
    # Tras reiniciar los contenedores, ninguna tarea programada (p. ej. la copia diaria) queda trabada por un bloqueo viejo.
    "${DC[@]}" exec -T -u www-data api php artisan schedule:clear-cache
    # Vigilante del programador en el cron del servidor (una sola vez; si ya está, no se duplica).
    CRON_LINE="*/5 * * * * $ROOT/deploy/escudo.sh watchdog >/dev/null 2>&1"
    ( crontab -l 2>/dev/null | grep -v 'escudo.sh watchdog'; echo "$CRON_LINE" ) | crontab -
    "${DC[@]}" ps
    # Al final, para que el resultado sea lo último que se lee.
    smoke
    ;;
  watchdog)
    # Vigilante del programador (cada 5 minutos en el cron del servidor, lo instala «update»): si lleva más de 10 minutos
    # sin latir, aunque el contenedor siga en pie, lo reinicia y lo deja anotado en deploy/watchdog.log.
    if ! "${DC[@]}" exec -T -u www-data scheduler php artisan escudo:scheduler:check --minutes=10 >/dev/null 2>&1; then
      echo "$(date '+%F %T') programador sin latido: se reinicia" >> "$ROOT/deploy/watchdog.log"
      "${DC[@]}" restart scheduler >> "$ROOT/deploy/watchdog.log" 2>&1
    fi
    ;;
  restore-test)
    # docs/15 §9: restaura la última copia buena en una base temporal, la revisa, la borra y deja el resultado en el panel.
    "${DC[@]}" exec -T -u www-data api php artisan escudo:backup:restore-test "${@:2}"
    ;;
  domain)
    publish_domain "${2:?Indica el dominio, por ejemplo: ./deploy/escudo.sh domain sst.miconsultora.pe}"
    ;;
  domains-sync)
    # Publica solos los dominios que las consultoras verificaron en la página (se programa una vez en el cron del servidor).
    "${DC[@]}" exec -T -u www-data api php artisan escudo:con-domains | while read -r D; do
      [ -z "$D" ] && continue
      [ -e "/etc/nginx/sites-enabled/escudo-cliente-$D" ] && continue
      publish_domain "$D" || echo "Aún no se pudo publicar $D (¿el CNAME ya apunta a este servidor?). Se reintenta en la próxima vuelta."
    done
    ;;
  *) sed -n '2,15p' "$0"; exit 1 ;;
esac
