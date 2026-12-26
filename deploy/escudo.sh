#!/usr/bin/env bash
# Atajos para producción de EscudoSST (se ejecuta desde la carpeta del proyecto en el servidor).
#   ./deploy/escudo.sh build            construir imágenes (api y web)
#   ./deploy/escudo.sh pull [etiqueta]  descargar imágenes construidas en CI desde IMAGE_REGISTRY (GHCR)
#   ./deploy/escudo.sh up               levantar o actualizar todo
#   ./deploy/escudo.sh migrate          migraciones de la base principal (rol dueño) y de la base médica
#   ./deploy/escudo.sh smoke            prueba rápida: bases, migraciones, Redis, archivos, llaves y páginas (la corre «update»)
#   ./deploy/escudo.sh artisan <cmd>    cualquier comando de Laravel (como www-data)
#   ./deploy/escudo.sh logs [servicio]  registros (Ctrl+C para salir)
#   ./deploy/escudo.sh ps               estado de los contenedores
#   ./deploy/escudo.sh watchdog         reinicia el programador si se trabó (lo corre el cron cada 5 min)
#   ./deploy/escudo.sh update [versión] copia previa + git pull + build + up + migrate + smoke (sin copia buena no sigue);
#                                       con una versión (etiqueta prod-… o commit) despliega esa, aprobada, en vez de la última
#   ./deploy/escudo.sh versions         versiones desplegadas (etiquetas prod-…) y la que está en uso
#   ./deploy/escudo.sh rollback [vers.] vuelve a la versión anterior (o a la indicada) sin tocar la base (docs/15 §8 paso 7)
#   ./deploy/escudo.sh restore-test     prueba de restauración de la última copia en una base temporal (queda registrada)
#   ./deploy/escudo.sh field-key-rotate nueva llave de campos: la actual pasa a anterior y se re-cifra todo por la cola
#   ./deploy/escudo.sh pitr-backup      copia base del respaldo continuo (completa el domingo, diferencial el resto; va en el cron)
#   ./deploy/escudo.sh pitr-info        copias del respaldo continuo y hasta qué minuto se puede volver
#   ./deploy/escudo.sh pitr-test        prueba de restauración del respaldo continuo en un contenedor aparte (no toca la base)
#   ./deploy/escudo.sh domain <dominio> publica el dominio propio (ya verificado) de una consultora, con su certificado
#   ./deploy/escudo.sh content-domain <dominio> publica el dominio de los paquetes SCORM (solo responde esas rutas), con su certificado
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

# Servidor compartido (activa): el 443 lo reparte por dominio la «puerta» de nginx stream entre ActivaCRM y EscudoSST.
PUERTA=/etc/nginx/stream.d/puerta-443.conf
DOMINIOS_MAP=/etc/nginx/stream.d/escudo-dominios.map

# Con la puerta 443 compartida, certbot --nginx no sirve (agregaría un «listen 443» que choca con la puerta): el certificado
# se saca por webroot desde el bloque :80, el sitio https escucha en 127.0.0.1:8444 como escudosst.com y el dominio se
# suma a la lista de la puerta (un archivo aparte que la puerta incluye). Si algo falla, se retira todo lo agregado.
publish_domain_shared() {
  local D="$1" KIND="${2:-cliente}" WHAT="Dominio propio de una consultora (M-CON RN-CON-05), publicado por ./deploy/escudo.sh domain." ROUTE="/" REST=""
  if [ "$KIND" = "contenido" ]; then
    WHAT="Dominio de los paquetes SCORM (M-AUL RN-AUL-47), publicado por ./deploy/escudo.sh content-domain."
    ROUTE="/api/v1/public/scorm/"
    REST="location / { return 404; }"
  fi
  local CONF="/etc/nginx/sites-available/escudo-$KIND-$D" LINK="/etc/nginx/sites-enabled/escudo-$KIND-$D"
  # Una sola vez: la puerta incluye la lista de dominios de las consultoras.
  if ! sudo grep -q "include $DOMINIOS_MAP;" "$PUERTA"; then
    sudo touch "$DOMINIOS_MAP"
    sudo cp "$PUERTA" "$PUERTA.antes-dominios"
    sudo sed -i "s|^\(map \$ssl_preread_server_name \$destino_443 {\)$|\1\n    include $DOMINIOS_MAP;|" "$PUERTA"
    if ! sudo grep -q "include $DOMINIOS_MAP;" "$PUERTA" || ! sudo nginx -t; then
      sudo mv "$PUERTA.antes-dominios" "$PUERTA"
      echo "No se pudo preparar la puerta 443 para los dominios de consultoras." >&2
      return 1
    fi
    sudo systemctl reload nginx
  fi
  undo() {
    sudo rm -f "$LINK" "$CONF"
    sudo sed -i "/^    $D 127.0.0.1:8444;$/d" "$DOMINIOS_MAP"
    sudo nginx -t && sudo systemctl reload nginx
  }
  sudo tee "$CONF" >/dev/null <<NGINX
# $WHAT
server {
    listen 80;
    listen [::]:80;
    server_name $D;
    location /.well-known/acme-challenge/ { root /var/www/certbot; }
    location / { return 301 https://$D\$request_uri; }
}
NGINX
  sudo ln -sf "$CONF" "$LINK"
  if ! { sudo nginx -t && sudo systemctl reload nginx \
      && sudo certbot certonly --webroot -w /var/www/certbot -d "$D" --non-interactive --agree-tos --keep-until-expiring; }; then
    undo
    return 1
  fi
  sudo tee -a "$CONF" >/dev/null <<NGINX

server {
    listen 127.0.0.1:8444 ssl http2 proxy_protocol;
    server_name $D;
    ssl_certificate     /etc/letsencrypt/live/$D/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$D/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    set_real_ip_from 127.0.0.1;
    real_ip_header proxy_protocol;
    server_tokens off;
    add_header Strict-Transport-Security "max-age=31536000" always;
    client_max_body_size 64M;
    $REST
    location $ROUTE {
        proxy_pass http://127.0.0.1:8096;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Host \$host;
        proxy_set_header X-Forwarded-Port 443;
        proxy_read_timeout 120s;
    }
}
NGINX
  sudo grep -q "^    $D 127.0.0.1:8444;$" "$DOMINIOS_MAP" || echo "    $D 127.0.0.1:8444;" | sudo tee -a "$DOMINIOS_MAP" >/dev/null
  if ! { sudo nginx -t && sudo systemctl reload nginx; }; then
    undo
    return 1
  fi
  echo "Publicado: https://$D"
}

# M-CON RN-CON-05: publica el dominio propio (ya verificado por DNS) de una consultora, con su certificado.
publish_domain() {
  local D="$1"
  [[ "$D" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$ ]] || { echo "Dominio no válido: $D" >&2; return 1; }
  "${DC[@]}" exec -T -u www-data api php artisan escudo:con-domain "$D" || return 1
  if [ -f "$PUERTA" ]; then
    publish_domain_shared "$D"
    return
  fi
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

# M-AUL RN-AUL-47: publica el dominio aparte donde se abren los paquetes SCORM. Solo deja pasar esas rutas; lo demás responde 404.
# El dominio ya debe apuntar a este servidor (registro A). Después el Dueño lo escribe en Panel › Proveedores y claves › Aula virtual.
publish_content_domain() {
  local D="$1"
  [[ "$D" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$ ]] || { echo "Dominio no válido: $D" >&2; return 1; }
  if [ ! -f "$PUERTA" ]; then
    echo "Este servidor no tiene la puerta 443: publica $D a mano (deploy/DESPLIEGUE.md, dominio de los paquetes SCORM)." >&2
    return 1
  fi
  if sudo grep -rqsE "server_name[^;]* $D( |;)" /etc/nginx/sites-enabled/ && [ ! -e "/etc/nginx/sites-enabled/escudo-contenido-$D" ]; then
    echo "$D ya lo usa otro sitio de este servidor: elige otro dominio." >&2
    return 1
  fi
  publish_domain_shared "$D" contenido
}

# docs/15 §2.3: rol escudo_readonly (reportes internos, sujeto a RLS: sin BYPASSRLS y sin inicio de sesión hasta que se
# necesite) y pg_stat_statements activo en la base principal. Idempotente: se corre en cada actualización.
main_roles() {
  "${DC[@]}" exec -T pg-main psql -v ON_ERROR_STOP=1 -U postgres -d escudo_main -q <<'SQL'
DO $$ BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'escudo_readonly') THEN CREATE ROLE escudo_readonly NOLOGIN NOBYPASSRLS; END IF;
END $$;
GRANT USAGE ON SCHEMA public TO escudo_readonly;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO escudo_readonly;
ALTER DEFAULT PRIVILEGES FOR ROLE escudo_owner IN SCHEMA public GRANT SELECT ON TABLES TO escudo_readonly;
DO $$ BEGIN
  IF current_setting('shared_preload_libraries') LIKE '%pg_stat_statements%' THEN CREATE EXTENSION IF NOT EXISTS pg_stat_statements; END IF;
END $$;
SQL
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

# Llave de los campos cifrados (docs/10 §3): cambia una variable de deploy/backend.env sin tocar las demás.
set_env() {
  local tmp
  tmp="$(mktemp)"
  grep -v "^$1=" "$ENV_FILE" > "$tmp" || true
  printf '%s=%s\n' "$1" "$2" >> "$tmp"
  cat "$tmp" > "$ENV_FILE"
  rm -f "$tmp"
}
env_value() { (grep -E "^$1=" "$ENV_FILE" || true) | tail -1 | cut -d= -f2- ; }

# Si no hay FIELD_KEY la crea (los campos se siguen leyendo con APP_KEY y se re-cifran después con «fields_reencrypt»).
ensure_field_key() {
  if [ -z "$(env_value FIELD_KEY)" ]; then
    set_env FIELD_KEY "base64:$(openssl rand -base64 32)"
    grep -qE '^FIELD_PREVIOUS_KEYS=' "$ENV_FILE" || set_env FIELD_PREVIOUS_KEYS ""
    echo ">> Se creó FIELD_KEY (llave de los campos cifrados) en $ENV_FILE."
    echo "   Guárdala también fuera del servidor, junto a BACKUP_KEY: sin ella no se leen esos campos."
  fi
}

fields_reencrypt() {
  "${DC[@]}" exec -T -u www-data api php artisan escudo:fields-reencrypt
}

# Respaldo continuo de la base principal (pgBackRest, docs/10 §8 y docs/15 §9). La configuración va en las variables
# PGBACKREST_* del servicio pg-main (compose.prod.yml), así que cada comando de aquí corre dentro de ese contenedor.
PGBR=("${DC[@]}" exec -T -u postgres pg-main pgbackrest)

# Crea el «stanza» la primera vez (si ya existe y coincide, no hace nada), comprueba que el WAL llega al repositorio y,
# si aún no hay ninguna copia base, hace la primera completa. Lo corre «update»; sin esto el WAL se acumularía en el disco.
pitr_setup() {
  echo ">> Respaldo continuo (pgBackRest): preparar y comprobar"
  "${PGBR[@]}" stanza-create
  "${PGBR[@]}" check
  if ! "${PGBR[@]}" info --output=json | grep -q '"backup":\[{'; then
    echo ">> Primera copia base completa del respaldo continuo"
    "${PGBR[@]}" backup --type=full
  fi
}

pitr_backup() {
  local type=diff
  [ "$(date +%u)" = "7" ] && type=full
  if "${PGBR[@]}" backup --type="$type" >> "$ROOT/deploy/pitr.log" 2>&1; then
    echo "$(date '+%F %T') copia $type del respaldo continuo: bien" >> "$ROOT/deploy/pitr.log"
  else
    echo "$(date '+%F %T') copia $type del respaldo continuo: FALLÓ (ver arriba)" >> "$ROOT/deploy/pitr.log"
    return 1
  fi
}

# Prueba de restauración (docs/15 §9): en un contenedor aparte, con el repositorio montado de solo lectura, restaura la
# última copia y le aplica todo el WAL archivado, arranca PostgreSQL sobre esa copia, cuenta tablas y filas de
# empresas y borra todo al salir. La base de producción no se toca. El resultado se anota en deploy/pitr.log.
pitr_test() {
  local vol img
  vol="$(docker volume ls -q --filter name=_pg_main_pitr | head -1)"
  img="$("${DC[@]}" images -q pg-main | head -1)"
  [ -n "$vol" ] && [ -n "$img" ] || { echo "No se encontró el repositorio o la imagen de pg-main" >&2; return 1; }
  # La llave sale del entorno del contenedor en marcha (no se escribe en la línea de comandos).
  if docker run --rm -u postgres --network none -v "$vol":/var/lib/pgbackrest:ro \
      --env-file <("${DC[@]}" exec -T pg-main env | grep '^PGBACKREST_' | grep -v '^PGBACKREST_PG1_PATH=') \
      -e PGBACKREST_PG1_PATH=/tmp/prueba -e PGBACKREST_LOCK_PATH=/tmp/pgbr-lock "$img" sh -ec '
        t0=$(date +%s)
        pgbackrest restore --archive-mode=off
        postgres -D /tmp/prueba -c archive_mode=off -c listen_addresses= -c shared_preload_libraries= -k /tmp >/tmp/pg.log 2>&1 &
        for i in $(seq 1 120); do
          [ "$(psql -h /tmp -U postgres -d escudo_main -Atc "select pg_is_in_recovery()" 2>/dev/null)" = "f" ] && break
          sleep 1
        done
        tablas=$(psql -h /tmp -U postgres -d escudo_main -Atc "select count(*) from pg_tables where schemaname = '"'"'public'"'"'")
        empresas=$(psql -h /tmp -U postgres -d escudo_main -Atc "select count(*) from companies")
        ultimo=$(psql -h /tmp -U postgres -d escudo_main -Atc "select to_char(max(created_at) at time zone '"'"'America/Lima'"'"', '"'"'YYYY-MM-DD HH24:MI'"'"') from audit_logs")
        [ "$tablas" -gt 100 ] && [ "$empresas" -gt 0 ]
        echo "Restauración bien: $tablas tablas, $empresas empresas, último registro de la bitácora $ultimo, $(( $(date +%s) - t0 )) s"
      ' | tee -a "$ROOT/deploy/pitr.log"; then
    return 0
  fi
  echo "$(date '+%F %T') prueba de restauración del respaldo continuo: FALLÓ" | tee -a "$ROOT/deploy/pitr.log" >&2
  return 1
}

# Prueba rápida después de levantar una versión: el comando de Laravel revisa bases, migraciones, Redis, archivos y
# llaves; luego se piden la portada, el login y /up por el proxy local. Si algo falla lo dice claro y sale con 1.
# docs/15 §8: cada versión que pasa la prueba rápida queda con su etiqueta prod-AAAAMMDD-HHMMSS (en el git del servidor) y
# una línea en deploy/versiones.log; «rollback» vuelve a una de ellas.
VERSIONS_LOG="$ROOT/deploy/versiones.log"
current_version() { git describe --tags --exact-match --match 'prod-*' HEAD 2>/dev/null || git rev-parse --short HEAD; }
mark_version() {
  local tag
  tag="prod-$(date +%Y%m%d-%H%M%S)"
  git tag -f "$tag" HEAD >/dev/null
  printf '%s | %s | %s | %s | %s\n' "$(date '+%F %T')" "$1" "$tag" "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s | cut -c1-90)" >> "$VERSIONS_LOG"
  echo ">> Versión en uso: $tag ($(git rev-parse --short HEAD))"
}
# Antes de desplegar otra versión: vuelve a la rama main (tras una reversión el código queda en una etiqueta).
to_main() {
  if [ "$(git rev-parse --abbrev-ref HEAD)" != "main" ]; then git checkout -q main; fi
}
# Migraciones aplicadas en la base que no existen en el código en uso (quedan aplicadas: deben ser compatibles hacia atrás).
newer_migrations() {
  local applied
  applied="$("${DC[@]}" exec -T pg-main sh -c 'psql -X -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select migration from migrations order by migration"' 2>/dev/null || true)"
  for m in $applied; do
    [ -f "backend/database/migrations/main/$m.php" ] || echo "     $m"
  done
}

# Antivirus (Panel › Proveedores y claves › Antivirus): si el Dueño lo encendió, levanta el contenedor «clamav»; si lo
# apagó, lo detiene y libera la memoria. Lo corren el vigilante (cada 5 minutos) y «update». Con CLAMAV_HOST en
# deploy/backend.env manda el servidor (COMPOSE_PROFILES) y el panel no lo toca.
antivirus_sync() {
  [ -n "$(env_value CLAMAV_HOST)" ] && return 0
  local want running
  want="$("${DC[@]}" exec -T -u www-data api php artisan escudo:antivirus:wanted 2>/dev/null | tr -d '\r' | tail -1)"
  running="$("${DC[@]}" --profile antivirus ps -q clamav 2>/dev/null)"
  if [ "$want" = "on" ] && [ -z "$running" ]; then
    echo "$(date '+%F %T') antivirus encendido desde el panel: se levanta clamav" >> "$ROOT/deploy/watchdog.log"
    "${DC[@]}" --profile antivirus up -d clamav >> "$ROOT/deploy/watchdog.log" 2>&1
  elif [ "$want" = "off" ] && [ -n "$running" ]; then
    echo "$(date '+%F %T') antivirus apagado desde el panel: se detiene clamav" >> "$ROOT/deploy/watchdog.log"
    "${DC[@]}" --profile antivirus rm -s -f clamav >> "$ROOT/deploy/watchdog.log" 2>&1
  fi
  return 0
}

smoke() {
  local ok=0 u code
  "${DC[@]}" exec -T -u www-data api php artisan escudo:smoke || ok=1
  if "${PGBR[@]}" check >/dev/null 2>&1; then echo "  OK     respaldo continuo: el WAL llega al repositorio"; else echo "  FALLA  respaldo continuo: el WAL no llega (./deploy/escudo.sh pitr-info)"; ok=1; fi
  for u in /up / /login; do
    code="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "http://127.0.0.1:8096$u" || true)"
    if [ "$code" = "200" ]; then echo "  OK     página $u"; else echo "  FALLA  página $u (HTTP $code)"; ok=1; fi
  done
  if [ "$ok" -ne 0 ]; then
    echo "!! La prueba rápida encontró fallas: la versión quedó levantada, revisa los mensajes de arriba." >&2
    return 1
  fi
}

# docs/15 §2.2 y §8: si IMAGE_REGISTRY está definido en deploy/backend.env (p. ej. ghcr.io/intelectalab),
# descarga las imágenes construidas en GitHub Actions para este commit (sha-<corto>) en lugar de compilar en el VPS.
# Si no está configurado o la imagen aún no existe en el registro, compila localmente como respaldo.
prepare_images() {
  local reg tag
  reg="$(env_value IMAGE_REGISTRY)"
  reg="${reg%/}"
  if [ -n "$reg" ]; then
    tag="${IMAGE_TAG:-sha-$(git rev-parse --short HEAD)}"
    export API_IMAGE="${reg}/escudosst-api:${tag}"
    export WEB_IMAGE="${reg}/escudosst-web:${tag}"
    export PG_MAIN_IMAGE="${reg}/escudosst-pg-main:${tag}"
    echo ">> Descargando imágenes de CI (${reg}/escudosst-*:${tag})"
    if "${DC[@]}" pull api web pg-main; then
      return 0
    fi
    echo ">> Aviso: aún no está disponible ${tag} en ${reg}; se compila localmente en el servidor."
    unset API_IMAGE WEB_IMAGE PG_MAIN_IMAGE
  fi
  "${DC[@]}" build
}

case "${1:-}" in
  build)   "${DC[@]}" build ;;
  pull)
    IMAGE_TAG="${2:-}" prepare_images
    ;;
  up)      "${DC[@]}" up -d --remove-orphans ;;
  migrate)
    "${DC[@]}" exec -T -u www-data api php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
    main_roles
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
    to_main
    git pull --ff-only
    if [ -n "${2:-}" ]; then
      # Despliegue de una versión aprobada (etiqueta o commit), no de la última de main.
      git rev-parse -q --verify "${2}^{commit}" >/dev/null || { echo "No existe la versión ${2} (./deploy/escudo.sh versions)." >&2; exit 1; }
      git -c advice.detachedHead=false checkout -q "${2}"
    fi
    ensure_field_key
    prepare_images
    "${DC[@]}" up -d --remove-orphans
    # El proxy recibe docker/nginx/escudo.conf montado como archivo: git lo reemplaza por uno nuevo y el contenedor seguiría
    # viendo el anterior. Se recrea para que tome la configuración al día (corte de 1–2 segundos).
    "${DC[@]}" up -d --force-recreate --no-deps proxy
    # El volumen de archivos médicos nace vacío y de root: que lo pueda escribir la aplicación.
    "${DC[@]}" exec -T -u root api sh -c 'chown www-data:www-data storage/app/private/medical && chmod 700 storage/app/private/medical'
    "${DC[@]}" exec -T -u www-data api php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
    main_roles
    migrate_medical
    pitr_setup
    # Una migración pudo cambiar los módulos de una empresa directo en la base: el caché por empresa se recalcula.
    "${DC[@]}" exec -T -u www-data api php artisan escudo:flags-forget
    # Lo que aún esté cifrado con otra llave pasa a FIELD_KEY por la cola (si no hay nada pendiente, no hace nada).
    fields_reencrypt
    # Tras reiniciar los contenedores, ninguna tarea programada (p. ej. la copia diaria) queda trabada por un bloqueo viejo.
    "${DC[@]}" exec -T -u www-data api php artisan schedule:clear-cache
    # Vigilante del programador en el cron del servidor (una sola vez; si ya está, no se duplica).
    CRON_LINE="*/5 * * * * $ROOT/deploy/escudo.sh watchdog >/dev/null 2>&1"
    # «|| true»: con el cron vacío, grep no encuentra líneas y no debe cortar la actualización (pasó en el servidor nuevo).
    # Copia base diaria del respaldo continuo, después de la copia lógica de las 02:30.
    PITR_LINE="40 3 * * * $ROOT/deploy/escudo.sh pitr-backup >/dev/null 2>&1"
    ( crontab -l 2>/dev/null | grep -v -e 'escudo.sh watchdog' -e 'escudo.sh pitr-backup' || true; echo "$CRON_LINE"; echo "$PITR_LINE" ) | crontab -
    antivirus_sync
    "${DC[@]}" ps
    # Al final, para que el resultado sea lo último que se lee. Solo una versión que pasa queda etiquetada.
    smoke
    mark_version "actualización"
    ;;
  versions)
    echo "En uso: $(current_version) — $(git log -1 --format='%h %s' | cut -c1-100)"
    if [ -f "$VERSIONS_LOG" ]; then echo "Últimos despliegues (fecha | tipo | versión | commit | cambio):"; tail -n 15 "$VERSIONS_LOG"; else echo "Aún no hay versiones registradas (se registran desde la próxima actualización)."; fi
    ;;
  rollback)
    # docs/15 §8 paso 7: vuelve el código a la versión anterior. La base no se toca: las migraciones son compatibles con la
    # versión anterior (no destructivas). Si hiciera falta volver también los datos, ver «Respaldo continuo» en DESPLIEGUE.md.
    CUR="$(git rev-parse HEAD)"
    if [ -n "${2:-}" ]; then
      TARGET="$2"
    else
      TARGET="$(git tag -l 'prod-*' --sort=-creatordate | while read -r t; do [ "$(git rev-parse "$t^{commit}")" != "$CUR" ] && { echo "$t"; break; }; done)"
    fi
    [ -n "$TARGET" ] || { echo "No hay una versión anterior registrada a la que volver (./deploy/escudo.sh versions)." >&2; exit 1; }
    git rev-parse -q --verify "${TARGET}^{commit}" >/dev/null || { echo "No existe la versión $TARGET." >&2; exit 1; }
    echo ">> Reversión: de $(current_version) a $TARGET"
    echo ">> Copia de seguridad previa (base principal y médica)"
    "${DC[@]}" exec -T -u www-data api php artisan escudo:backup --target=all
    git -c advice.detachedHead=false checkout -q "$TARGET"
    prepare_images
    "${DC[@]}" up -d --remove-orphans
    "${DC[@]}" exec -T -u www-data api php artisan escudo:flags-forget
    "${DC[@]}" exec -T -u www-data api php artisan schedule:clear-cache
    NEWER="$(newer_migrations)"
    if [ -n "$NEWER" ]; then
      echo ">> Quedan aplicadas en la base estas migraciones de la versión que se dejó (compatibles con la anterior):"
      echo "$NEWER"
    fi
    smoke
    printf '%s | %s | %s | %s | %s\n' "$(date '+%F %T')" "reversión" "$TARGET" "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s | cut -c1-90)" >> "$VERSIONS_LOG"
    echo ">> En uso: $TARGET. Para volver a la última: ./deploy/escudo.sh update"
    ;;
  watchdog)
    # Vigilante del programador (cada 5 minutos en el cron del servidor, lo instala «update»): si lleva más de 10 minutos
    # sin latir, aunque el contenedor siga en pie, lo reinicia y lo deja anotado en deploy/watchdog.log.
    if ! "${DC[@]}" exec -T -u www-data scheduler php artisan escudo:scheduler:check --minutes=10 >/dev/null 2>&1; then
      echo "$(date '+%F %T') programador sin latido: se reinicia" >> "$ROOT/deploy/watchdog.log"
      "${DC[@]}" restart scheduler >> "$ROOT/deploy/watchdog.log" 2>&1
    fi
    # Igual con la cola: si Horizon no está corriendo (detenido o en pausa), se reinicia el servicio «worker».
    if ! "${DC[@]}" exec -T -u www-data worker php artisan horizon:status >/dev/null 2>&1; then
      echo "$(date '+%F %T') Horizon sin correr: se reinicia el worker" >> "$ROOT/deploy/watchdog.log"
      "${DC[@]}" restart worker >> "$ROOT/deploy/watchdog.log" 2>&1
    fi
    antivirus_sync
    ;;
  restore-test)
    # docs/15 §9: restaura la última copia buena en una base temporal, la revisa, la borra y deja el resultado en el panel.
    "${DC[@]}" exec -T -u www-data api php artisan escudo:backup:restore-test "${@:2}"
    ;;
  field-key-rotate)
    # docs/10 §3: la llave actual pasa a FIELD_PREVIOUS_KEYS, se crea una nueva, se reinician la API, la cola y el
    # programador con ella y se re-cifra todo. Cuando «artisan escudo:fields-reencrypt --dry-run» muestre 0 pendientes
    # (salvo filas inalterables), la anterior se puede quitar de FIELD_PREVIOUS_KEYS.
    "${DC[@]}" exec -T -u www-data api php artisan escudo:backup --target=main
    OLD="$(env_value FIELD_KEY)"; PREV="$(env_value FIELD_PREVIOUS_KEYS)"
    [ -n "$OLD" ] || { echo "No hay FIELD_KEY: corre primero ./deploy/escudo.sh update" >&2; exit 1; }
    set_env FIELD_PREVIOUS_KEYS "$OLD${PREV:+,$PREV}"
    set_env FIELD_KEY "base64:$(openssl rand -base64 32)"
    "${DC[@]}" up -d --force-recreate api worker scheduler
    fields_reencrypt
    echo ">> Nueva FIELD_KEY puesta. Guárdala fuera del servidor (la anterior quedó en FIELD_PREVIOUS_KEYS)."
    ;;
  pitr-backup) pitr_backup ;;
  pitr-info)   "${PGBR[@]}" info ;;
  pitr-test)   pitr_test ;;
  b2-cors)
    # docs/09 §1: aplica (o muestra con --dry-run) las reglas CORS de subida directa en el bucket S3/Backblaze B2.
    "${DC[@]}" exec -T -u www-data api php artisan escudo:b2-cors "${@:2}"
    ;;
  hardening-check)
    # docs/15 §2.1: comprueba en solo lectura UFW, fail2ban, actualizaciones, SSH, sysctl y LUKS.
    bash "$ROOT/deploy/harden-vps.sh" --check
    ;;
  domain)
    publish_domain "${2:?Indica el dominio, por ejemplo: ./deploy/escudo.sh domain sst.miconsultora.pe}"
    ;;
  content-domain)
    publish_content_domain "${2:?Indica el dominio, por ejemplo: ./deploy/escudo.sh content-domain sst.miconsultora.pe}"
    ;;
  domains-sync)
    # Publica solos los dominios que las consultoras verificaron en la página (se programa una vez en el cron del servidor).
    "${DC[@]}" exec -T -u www-data api php artisan escudo:con-domains | while read -r D; do
      [ -z "$D" ] && continue
      [ -e "/etc/nginx/sites-enabled/escudo-cliente-$D" ] && continue
      publish_domain "$D" || echo "Aún no se pudo publicar $D (¿el CNAME ya apunta a este servidor?). Se reintenta en la próxima vuelta."
    done
    ;;
  *) sed -n '2,22p' "$0"; exit 1 ;;
esac
