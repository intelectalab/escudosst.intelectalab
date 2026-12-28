#!/usr/bin/env bash
# Atajos para producción de EscudoSST (se ejecuta desde la carpeta del proyecto en el servidor).
#   ./deploy/escudo.sh build            construir imágenes (api y web)
#   ./deploy/escudo.sh pull [etiqueta]  descargar imágenes construidas en CI desde IMAGE_REGISTRY (GHCR)
#   ./deploy/escudo.sh up               levantar o actualizar todo
#   ./deploy/escudo.sh migrate          migraciones de la base principal y de la médica (programa de mantenimiento)
#   ./deploy/escudo.sh smoke            prueba rápida: bases, migraciones, Redis, archivos, llaves y páginas (la corre «update»)
#   ./deploy/escudo.sh artisan <cmd>    cualquier comando de Laravel (como www-data), con las claves de la API
#   ./deploy/escudo.sh copias <cmd>     un comando de Laravel en el programa de copias (escudo:backup, escudo:fields-reencrypt...)
#   ./deploy/escudo.sh logs [servicio]  registros (Ctrl+C para salir)
#   ./deploy/escudo.sh ps               estado de los contenedores
#   ./deploy/escudo.sh watchdog         reinicia el programador si se trabó (lo corre el cron cada 5 min)
#   ./deploy/escudo.sh update [versión] copia previa + git pull + build + up + migrate + smoke (sin copia buena no sigue);
#                                       con una versión (etiqueta prod-… o commit) despliega esa, aprobada, en vez de la última
#   ./deploy/escudo.sh versions         versiones desplegadas (etiquetas prod-…) y la que está en uso
#   ./deploy/escudo.sh rollback [vers.] vuelve a la versión anterior (o a la indicada) sin tocar la base (docs/15 §8 paso 7)
#   ./deploy/escudo.sh restore-test     prueba de restauración de la última copia en una base temporal (queda registrada)
#   ./deploy/escudo.sh restore <main|medical> [archivo]   restauración REAL de una copia lógica (pide confirmar; guarda la base de antes)
#   ./deploy/escudo.sh restore-undo <main|medical> <base> vuelve a la base que «restore» dejó guardada
#   ./deploy/escudo.sh restore-files <files|medical_files> [archivo]   recupera los archivos subidos o los médicos de una copia
#   ./deploy/escudo.sh db-rotate        contraseñas nuevas para las dos bases (todas a la vez; corte de un minuto)
#   ./deploy/escudo.sh db-roles         vuelve a poner usuarios, contraseñas y dueños según deploy/backend.env
#   ./deploy/escudo.sh keys-check       qué claves recibe cada programa (solo nombres) y que ninguno tenga de más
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

# Reparto de claves (docs/10 §2): deploy/env/<programa>.env = deploy/backend.env sin las claves que ese programa no usa
# (deploy/claves-por-programa.conf). Se rehacen en cada uso para que siempre sigan a backend.env; solo los lee root.
KEYS_FILE=deploy/claves-por-programa.conf
PROGRAMS=(api worker scheduler copias mantenimiento)
env_split() {
  local p tmp
  mkdir -p deploy/env && chmod 700 deploy/env
  for p in "${PROGRAMS[@]}"; do
    tmp="$(mktemp deploy/env/.XXXXXX)"
    awk -v prog="$p" '
      { sub(/\r$/, "") }
      NR == FNR { if ($0 !~ /^[ \t]*(#|$)/) { k = $1; listed[k] = 1; for (i = 2; i <= NF; i++) if ($i == prog) allowed[k] = 1 } next }
      /^[A-Za-z_][A-Za-z0-9_]*=/ {
        k = substr($0, 1, index($0, "=") - 1)
        if (k ~ /^POSTGRES_/) next
        secret = (k in listed) || k ~ /(PASSWORD|PASS|SECRET|TOKEN|KEY|KEYS|KEY_ID|DSN|WEBHOOK_URL)$/ || k ~ /^(DB|DB_MEDICAL|REDIS|MAIL)_URL$/
        if (!secret || (k in allowed)) print
      }' "$KEYS_FILE" "$ENV_FILE" > "$tmp"
    chmod 600 "$tmp"
    if cmp -s "$tmp" "deploy/env/$p.env"; then rm -f "$tmp"; else mv -f "$tmp" "deploy/env/$p.env"; fi
  done
}
# Claves de backend.env que nadie recibe porque faltan en la lista (solo nombres).
unlisted_keys() {
  awk '{ sub(/\r$/, "") }
    NR == FNR { if ($0 !~ /^[ \t]*(#|$)/) listed[$1] = 1; next }
    /^[A-Za-z_][A-Za-z0-9_]*=./ { k = substr($0, 1, index($0, "=") - 1)
      if (k !~ /^POSTGRES_/ && !(k in listed) && (k ~ /(PASSWORD|PASS|SECRET|TOKEN|KEY|KEYS|KEY_ID|DSN|WEBHOOK_URL)$/ || k ~ /^(DB|DB_MEDICAL|REDIS|MAIL)_URL$/)) print k }' "$KEYS_FILE" "$ENV_FILE"
}
env_split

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

# Programa de mantenimiento: el único con las claves de los dueños de las tablas. Se levanta para una orden y se borra al terminar.
maintenance() { "${DC[@]}" run --rm -T mantenimiento "$@"; }

migrate_all() {
  maintenance php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
  main_roles
  maintenance php artisan escudo:medical-migrate
}

# Dónde corren las copias: en el programa «copias» o, si el servidor aún tiene la versión anterior levantada, en la API.
copies_service() { if [ -n "$("${DC[@]}" ps -q copias 2>/dev/null)" ]; then echo copias; else echo api; fi; }
backup_now() { "${DC[@]}" exec -T -u www-data "$(copies_service)" php artisan escudo:backup "$@"; }

# Llave de los campos cifrados (docs/10 §3): cambia una variable de deploy/backend.env sin tocar las demás.
set_env() {
  local tmp
  tmp="$(mktemp)"
  grep -v "^$1=" "$ENV_FILE" > "$tmp" || true
  printf '%s=%s\n' "$1" "$2" >> "$tmp"
  cat "$tmp" > "$ENV_FILE"
  rm -f "$tmp"
}
env_value() { (grep -E "^$1=" "$ENV_FILE" || true) | tail -1 | cut -d= -f2- | tr -d '\r' ; }

# ---------- Claves que se crean solas en el servidor (nunca se muestran) ----------
new_password() { openssl rand -hex 24; }
DB_PASSWORDS=(POSTGRES_SUPERUSER_PASSWORD POSTGRES_MEDICAL_SUPERUSER_PASSWORD DB_PASSWORD DB_PLATFORM_PASSWORD DB_OWNER_PASSWORD
  DB_PURGE_PASSWORD DB_BACKUP_PASSWORD BACKUP_RESTORE_DB_PASSWORD DB_MEDICAL_PASSWORD DB_MEDICAL_OWNER_PASSWORD
  DB_MEDICAL_BACKUP_PASSWORD BACKUP_RESTORE_MEDICAL_DB_PASSWORD)

# Instalación nueva: crea lo que falte. Las llaves que cifran datos solo se crean si están vacías; nunca se cambian aquí.
ensure_keys() {
  local k made=""
  [ -n "$(env_value REDIS_PASSWORD)" ] || set_env REDIS_PASSWORD "$(new_password)"
  for k in APP_KEY MEDICAL_FIELD_KEY BACKUP_KEY BACKUP_MEDICAL_KEY; do
    if [ -z "$(env_value "$k")" ]; then set_env "$k" "base64:$(openssl rand -base64 32)"; made="$made $k"; fi
  done
  # La clave maestra de la base médica no se crea aquí: aparece junto con el cambio de todas (db_new_passwords).
  for k in "${DB_PASSWORDS[@]}"; do
    [ "$k" = POSTGRES_MEDICAL_SUPERUSER_PASSWORD ] || [ -n "$(env_value "$k")" ] || set_env "$k" "$(new_password)"
  done
  # La prueba de restauración deja de usar la clave maestra: usuario propio, que solo crea bases temporales.
  case "$(env_value BACKUP_RESTORE_DB_USERNAME)" in ""|postgres) set_env BACKUP_RESTORE_DB_USERNAME escudo_restore ;; esac
  ensure_field_key
  if [ -n "$made" ]; then
    echo ">> Se crearon en $ENV_FILE:$made"
    echo "   Guárdalas también fuera del servidor: sin ellas no se leen los datos cifrados ni se restauran las copias."
  fi
}

db_new_passwords() {
  local k
  for k in "${DB_PASSWORDS[@]}"; do set_env "$k" "$(new_password)"; done
  set_env DB_KEYS_ROTATED_ON "$(date +%F)"
  echo ">> Contraseñas nuevas para los usuarios de las dos bases (guardadas en $ENV_FILE)."
}

# Pone en cada base los usuarios, sus contraseñas y el dueño de las tablas (docker/postgres/roles-*.sql). Entra por dentro del
# contenedor de la base; las contraseñas van por la entrada, no por la línea de comandos ni a los registros.
psql_var() { printf "\\\\set %s '%s'\n" "$1" "$(env_value "$2" | sed "s/'/''/g")"; }
db_roles() {
  { psql_var api DB_PASSWORD; psql_var platform DB_PLATFORM_PASSWORD; psql_var owner DB_OWNER_PASSWORD; psql_var purge DB_PURGE_PASSWORD
    psql_var backup DB_BACKUP_PASSWORD; psql_var restore BACKUP_RESTORE_DB_PASSWORD; psql_var super POSTGRES_SUPERUSER_PASSWORD
    cat docker/postgres/roles-main.sql; } | "${DC[@]}" exec -T pg-main psql -X -q -v ON_ERROR_STOP=1 -U postgres -d escudo_main
  { psql_var api DB_MEDICAL_PASSWORD; psql_var owner DB_MEDICAL_OWNER_PASSWORD; psql_var backup DB_MEDICAL_BACKUP_PASSWORD
    psql_var restore BACKUP_RESTORE_MEDICAL_DB_PASSWORD; psql_var super POSTGRES_MEDICAL_SUPERUSER_PASSWORD
    cat docker/postgres/roles-medical.sql; } | "${DC[@]}" exec -T pg-medical psql -X -q -v ON_ERROR_STOP=1 -U postgres -d escudo_medical
  echo ">> Usuarios y dueños de las dos bases al día."
}

# Versiones anteriores a la separación usan en la base médica las mismas contraseñas de copias y maestra que en la principal: antes de
# volver a una de ellas se igualan. La siguiente «update» las separa otra vez (db_roles).
db_roles_legacy() {
  { psql_var backup DB_BACKUP_PASSWORD; psql_var super POSTGRES_SUPERUSER_PASSWORD
    echo "SET log_statement = 'none'; ALTER ROLE escudo_backup PASSWORD :'backup'; ALTER ROLE postgres PASSWORD :'super';"
  } | "${DC[@]}" exec -T pg-medical psql -X -q -v ON_ERROR_STOP=1 -U postgres -d escudo_medical
}
has_split_keys() { git cat-file -e "$1:$KEYS_FILE" 2>/dev/null; }

# Lo que cada programa encendido tiene de verdad en su entorno, contra la lista. Solo nombres, nunca valores.
keys_check() {
  local bad=0 p extra names k
  for p in api worker scheduler copias; do
    names="$("${DC[@]}" exec -T -u www-data "$p" env 2>/dev/null | cut -d= -f1 | tr -d '\r')"
    [ -n "$names" ] || { echo "  FALLA  claves de $p: el programa no responde"; bad=1; continue; }
    extra="$(printf '%s\n' "$names" | awk -v prog="$p" '
      NR == FNR { if ($0 !~ /^[ \t]*(#|$)/) { listed[$1] = 1; for (i = 2; i <= NF; i++) if ($i == prog) allowed[$1] = 1 } next }
      /^POSTGRES_/ || (($0 in listed) && !($0 in allowed)) { printf "%s ", $0 }' "$KEYS_FILE" -)"
    if [ -z "$extra" ]; then echo "  OK     claves de $p: solo las suyas"; else echo "  FALLA  claves de $p: tiene de más $extra"; bad=1; fi
  done
  if [ -n "$("${DC[@]}" --profile mantenimiento ps -q mantenimiento 2>/dev/null)" ]; then echo "  FALLA  el programa de mantenimiento quedó encendido"; bad=1; else echo "  OK     mantenimiento apagado"; fi
  for k in $(unlisted_keys); do echo "  FALLA  $k no está en $KEYS_FILE: ningún programa la recibe"; bad=1; done
  return "$bad"
}

# ---------- Restauración real de una copia lógica ----------
APPS=(api worker scheduler copias)
target_db() { case "$1" in main) echo "pg-main escudo_main" ;; medical) echo "pg-medical escudo_medical" ;; *) echo "Indica main o medical." >&2; return 1 ;; esac; }
psql_as_admin() { local svc="$1"; shift; "${DC[@]}" exec -T "$svc" psql -X -q -v ON_ERROR_STOP=1 -U postgres "$@"; }

confirm() {
  [ "${CONFIRMO:-}" = "RESTAURAR" ] && return 0
  local a
  printf '%s\nEscribe RESTAURAR para seguir: ' "$1"
  read -r a || true
  [ "$a" = "RESTAURAR" ] || { echo "No se cambió nada."; exit 1; }
}

# La copia pedida (ruta dentro de la carpeta de copias) o la última buena de esa base o de esos archivos.
backup_path() {
  if [ -n "${2:-}" ]; then echo "$2"; return 0; fi
  # Los archivos se buscan en la carpeta: si antes se restauró la base, su lista de copias no tiene las más nuevas.
  if [ "$1" = files ] || [ "$1" = medical_files ]; then
    "${DC[@]}" exec -T -u www-data copias sh -c 'cd storage/app/private/backups && find "$1" -type f -name "*.enc" | sort | tail -1' _ "$1" </dev/null | tr -d '\r'
    return 0
  fi
  "${DC[@]}" exec -T pg-main psql -X -At -U postgres -d escudo_main -c "select path from backup_runs where target = '$1' and status = 'ok' and deleted_at is null order by started_at desc limit 1" </dev/null | tr -d '\r'   # sin </dev/null, «exec» se llevaría lo que se escribe para confirmar
}

# Cambia de nombre las bases con todo detenido: la que está en uso queda guardada y entra la otra.
swap_db() {
  local svc="$1" db="$2" from="$3" keep="$4"
  psql_as_admin "$svc" -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname IN ('$db', '$from') AND pid <> pg_backend_pid()" >/dev/null
  psql_as_admin "$svc" -d postgres -c "ALTER DATABASE \"$db\" RENAME TO \"$keep\""
  psql_as_admin "$svc" -d postgres -c "ALTER DATABASE \"$from\" RENAME TO \"$db\""
}

restore_db() {
  local target="$1" svc db path stamp new keep tmp ok
  read -r svc db <<< "$(target_db "$target")"
  path="$(backup_path "$target" "${2:-}")"
  [[ "$path" =~ ^[A-Za-z0-9_./-]+$ ]] && [[ "$path" != *..* ]] || { echo "No hay una copia buena de $target (o el nombre no es válido)." >&2; return 1; }
  confirm "Se va a restaurar «$path» sobre la base $db. El sistema se detiene unos minutos y se pierde lo registrado después de esa copia (la base actual queda guardada con otro nombre)."
  stamp="$(date +%Y%m%d_%H%M%S)"; new="${db}_nueva_$stamp"; keep="${db}_antes_$stamp"; tmp="/tmp/restaurar-$stamp.dump"
  echo ">> 1/6 Copia de la base actual, por si acaso"
  backup_now --target="$target" || echo "   Aviso: no se pudo copiar la base actual; se sigue porque queda guardada como $keep."
  echo ">> 2/6 Descifrar la copia y cargarla en una base nueva (el sistema sigue en línea)"
  "${DC[@]}" exec -T -u www-data copias php artisan escudo:backup:decrypt "storage/app/private/backups/$path" "$tmp" --target="$target" >/dev/null
  psql_as_admin "$svc" -d postgres -c "CREATE DATABASE \"$new\" TEMPLATE template0"
  ok=1
  # Pasa de un contenedor al otro sin tocar el disco del servidor. Con dueños y permisos, como estaban al hacer la copia.
  "${DC[@]}" exec -T -u www-data copias cat "$tmp" | "${DC[@]}" exec -T "$svc" pg_restore --exit-on-error -U postgres -d "$new" || ok=0
  "${DC[@]}" exec -T -u www-data copias rm -f "$tmp"
  # Las copias hechas antes de guardar dueños y permisos cargan, pero la aplicación no podría leerlas: no se ponen en uso.
  if [ "$ok" = 1 ] && [ "$(psql_as_admin "$svc" -d "$new" -At -c "select count(*) > 0 from pg_class c, aclexplode(c.relacl) a join pg_roles r on r.oid = a.grantee where c.relnamespace = 'public'::regnamespace and r.rolname in ('escudo_app', 'escudo_med_app')" | tr -d '\r')" != "t" ]; then
    echo "   Esta copia no trae los permisos de las tablas (es de una versión anterior): usa una más nueva o el respaldo continuo." >&2; ok=0
  fi
  if [ "$ok" != 1 ]; then
    psql_as_admin "$svc" -d postgres -c "DROP DATABASE IF EXISTS \"$new\" WITH (FORCE)"
    echo "La copia no se pudo restaurar: se borró la base a medio cargar y el sistema sigue igual." >&2
    return 1
  fi
  echo ">> 3/6 Detener el sistema y poner la base restaurada"
  "${DC[@]}" stop "${APPS[@]}"
  swap_db "$svc" "$db" "$new" "$keep"
  echo ">> 4/6 Usuarios, dueños y migraciones que falten"
  db_roles
  migrate_all
  echo ">> 5/6 Encender y comprobar"
  start_apps
  smoke || echo "!! Revisa las fallas. Para volver a la base de antes: ./deploy/escudo.sh restore-undo $target $keep" >&2
  echo ">> 6/6 Listo. La base de antes quedó guardada como «$keep» (ocupa disco)."
  echo "   Volver a ella:   ./deploy/escudo.sh restore-undo $target $keep"
  if [ "$target" = main ]; then echo "   Haz una copia base nueva del respaldo continuo: ./deploy/escudo.sh pitr-backup"; fi
}

restore_undo() {
  local target="$1" keep="$2" svc db out
  read -r svc db <<< "$(target_db "$target")"
  [[ "$keep" =~ ^${db}_(antes|descartada)_[0-9_]+$ ]] || { echo "El nombre debe ser el que dejó «restore» (${db}_antes_...)." >&2; return 1; }
  [ "$(psql_as_admin "$svc" -d postgres -At -c "select 1 from pg_database where datname = '$keep'" </dev/null | tr -d '\r')" = 1 ] || { echo "No existe la base $keep." >&2; return 1; }
  confirm "Se va a volver a la base guardada «$keep». El sistema se detiene un momento."
  out="${db}_descartada_$(date +%Y%m%d_%H%M%S)"
  "${DC[@]}" stop "${APPS[@]}"
  swap_db "$svc" "$db" "$keep" "$out"
  db_roles
  migrate_all
  start_apps
  smoke
  echo ">> En uso la base de antes. La que se quitó quedó como «$out»."
}

restore_files() {
  local target="$1" path tmp dir vol
  case "$target" in files) dir=storage/app/private ;; medical_files) dir=storage/app/private/medical ;; *) echo "Indica files o medical_files." >&2; return 1 ;; esac
  path="$(backup_path "$target" "${2:-}")"
  [[ "$path" =~ ^[A-Za-z0-9_./-]+$ ]] && [[ "$path" != *..* ]] || { echo "No hay una copia buena de $target (o el nombre no es válido)." >&2; return 1; }
  confirm "Se van a recuperar los archivos de «$path». Los que existan con el mismo nombre se reemplazan por los de la copia; ninguno se borra."
  tmp="/tmp/restaurar-$$.tar.gz"
  "${DC[@]}" exec -T -u www-data copias php artisan escudo:backup:decrypt "storage/app/private/backups/$path" "$tmp" --target="$target" >/dev/null
  # Los escribe la API, que es la dueña de los archivos: el programa de copias los tiene de solo lectura (médicos).
  "${DC[@]}" exec -T -u www-data copias cat "$tmp" | "${DC[@]}" exec -T -u www-data api tar --extract --gzip --no-same-permissions --directory="$dir"
  "${DC[@]}" exec -T -u www-data copias rm -f "$tmp"
  echo ">> Archivos recuperados en $dir."
}

# Levanta todo con la configuración al día y deja los permisos de siempre.
start_apps() {
  "${DC[@]}" up -d --remove-orphans
  # El proxy recibe docker/nginx/escudo.conf montado como archivo: git lo reemplaza por uno nuevo y el contenedor seguiría
  # viendo el anterior. Se recrea para que tome la configuración al día (corte de 1–2 segundos).
  "${DC[@]}" up -d --force-recreate --no-deps proxy
  # El volumen de archivos médicos nace vacío y de root: que lo pueda escribir la aplicación.
  "${DC[@]}" exec -T -u root api sh -c 'chown www-data:www-data storage/app/private/medical && chmod 700 storage/app/private/medical'
  # Espera a que la API y las copias respondan (arman su configuración al arrancar).
  local i
  for i in $(seq 1 60); do
    [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:${PROXY_PORT:-8096}/up" || true)" = 200 ] \
      && "${DC[@]}" exec -T -u www-data copias php artisan escudo:copias:check >/dev/null 2>&1 && break
    sleep 2
  done
}

db_start() { "${DC[@]}" up -d --wait pg-main pg-medical redis; }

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
  # Busca los campos con el usuario de copias (el único que ve todas las empresas); el cambio lo hace la cola.
  "${DC[@]}" exec -T -u www-data "$(copies_service)" php artisan escudo:fields-reencrypt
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
  vol="$("${DC[@]}" config --format json | tr -d '\n' | sed -n 's/.*"pg_main_pitr": *{ *"name": *"\([^"]*\)".*/\1/p')"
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
  "${DC[@]}" exec -T -u www-data copias php artisan escudo:smoke || ok=1
  keys_check || ok=1
  if "${PGBR[@]}" check >/dev/null 2>&1; then echo "  OK     respaldo continuo: el WAL llega al repositorio"; else echo "  FALLA  respaldo continuo: el WAL no llega (./deploy/escudo.sh pitr-info)"; ok=1; fi
  for u in /up / /login; do
    code="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "http://127.0.0.1:${PROXY_PORT:-8096}$u" || true)"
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

# Un cambio a la vez: el vigilante del cron no reenciende programas mientras se actualiza, se restaura o se cambian claves.
if [ "${ESCUDO_LOCKED:-0}" != 1 ]; then
  exec 9>"$ROOT/deploy/.en-curso"
  case "${1:-}" in
    update|rollback|migrate|restore|restore-undo|restore-files|db-roles|db-rotate|field-key-rotate)
      flock -w 60 9 || { echo "Hay otra actualización o restauración en marcha: espera a que termine." >&2; exit 1; }
      export ESCUDO_LOCKED=1 ;;
    watchdog)
      flock -n 9 || exit 0 ;;
  esac
fi

case "${1:-}" in
  build)   "${DC[@]}" build ;;
  pull)
    IMAGE_TAG="${2:-}" prepare_images
    ;;
  up)      "${DC[@]}" up -d --remove-orphans ;;
  migrate) db_roles; migrate_all ;;
  smoke)   smoke ;;
  artisan) shift; "${DC[@]}" exec -u www-data api php artisan "$@" ;;
  copias)  shift; "${DC[@]}" exec -u www-data copias php artisan "$@" ;;
  logs)    shift; "${DC[@]}" logs -f --tail=100 "$@" ;;
  ps)      "${DC[@]}" ps ;;
  update)
    # Va en dos partes: la primera baja la versión nueva y le pasa el mando a su propio «escudo.sh», para que cada versión se
    # instale con sus instrucciones y no con las de la anterior.
    if [ "${ESCUDO_UPDATE_STEP:-1}" = 1 ]; then
      # docs/15 §8 paso 2: copia de seguridad previa de las bases antes de tocar nada. Si falla, no se actualiza.
      # (Solo para la primera instalación, cuando aún no hay contenedores: SKIP_BACKUP=1 ./deploy/escudo.sh update)
      if [ "${SKIP_BACKUP:-0}" = "1" ]; then
        echo ">> Sin copia previa (SKIP_BACKUP=1)."
      else
        echo ">> Copia de seguridad previa (base principal y médica)"
        if ! backup_now --target=all; then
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
        has_split_keys "$2" || { echo "La versión ${2} es anterior a la separación de claves: usa ./deploy/escudo.sh rollback ${2}" >&2; exit 1; }
        git -c advice.detachedHead=false checkout -q "${2}"
      fi
      ESCUDO_UPDATE_STEP=2 exec "$ROOT/deploy/escudo.sh" update
    fi
    ensure_keys
    env_split
    prepare_images   # lo más lento, con el sistema todavía en línea
    # Primera vez con las claves separadas: las contraseñas de las bases estaban en todos los programas, así que se cambian todas.
    ROTATED=0
    if [ -z "$(env_value DB_KEYS_ROTATED_ON)" ]; then db_new_passwords; env_split; ROTATED=1; fi
    db_start
    db_roles
    migrate_all
    start_apps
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
    # Las copias de antes no guardaban dueños ni permisos: se hace ya una completa para que la restauración real tenga de dónde.
    if [ "$ROTATED" = 1 ]; then echo ">> Primera copia completa con los usuarios nuevos"; backup_now --target=all; fi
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
    backup_now --target=all
    LEGACY=0
    has_split_keys "$TARGET" || LEGACY=1
    git -c advice.detachedHead=false checkout -q "$TARGET"
    prepare_images
    if [ "$LEGACY" = 1 ]; then db_roles_legacy; fi
    "${DC[@]}" up -d --remove-orphans
    if [ "$LEGACY" = 1 ]; then
      # Desde aquí manda el «escudo.sh» de esa versión (sin programa de copias ni reparto de claves).
      sleep 10
      "${DC[@]}" exec -T -u www-data api php artisan schedule:clear-cache
      ./deploy/escudo.sh smoke
      printf '%s | %s | %s | %s | %s\n' "$(date '+%F %T')" "reversión" "$TARGET" "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s | cut -c1-90)" >> "$VERSIONS_LOG"
      echo ">> En uso: $TARGET. Para volver a la última: git checkout main && git pull && ./deploy/escudo.sh update"
      exit 0
    fi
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
    # Igual con el programa de copias.
    if ! "${DC[@]}" exec -T -u www-data copias php artisan escudo:copias:check --minutes=10 >/dev/null 2>&1; then
      echo "$(date '+%F %T') programa de copias sin latido: se reinicia" >> "$ROOT/deploy/watchdog.log"
      "${DC[@]}" restart copias >> "$ROOT/deploy/watchdog.log" 2>&1 || true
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
    "${DC[@]}" exec -T -u www-data copias php artisan escudo:backup:restore-test "${@:2}"
    ;;
  restore)       restore_db "${2:?Indica main o medical}" "${3:-}" ;;
  restore-undo)  restore_undo "${2:?Indica main o medical}" "${3:?Indica la base guardada}" ;;
  restore-files) restore_files "${2:?Indica files o medical_files}" "${3:-}" ;;
  db-roles)      db_roles ;;
  keys-check)    keys_check ;;
  db-rotate)
    # Contraseñas nuevas para todos los usuarios de las dos bases, a la vez. Las llaves que cifran datos y copias no se tocan.
    backup_now --target=all
    db_new_passwords
    env_split
    db_start
    db_roles
    start_apps
    smoke
    ;;
  field-key-rotate)
    # docs/10 §3: la llave actual pasa a FIELD_PREVIOUS_KEYS, se crea una nueva, se reinician la API, la cola y el
    # programador con ella y se re-cifra todo. Cuando «artisan escudo:fields-reencrypt --dry-run» muestre 0 pendientes
    # (salvo filas inalterables), la anterior se puede quitar de FIELD_PREVIOUS_KEYS.
    backup_now --target=main
    OLD="$(env_value FIELD_KEY)"; PREV="$(env_value FIELD_PREVIOUS_KEYS)"
    [ -n "$OLD" ] || { echo "No hay FIELD_KEY: corre primero ./deploy/escudo.sh update" >&2; exit 1; }
    set_env FIELD_PREVIOUS_KEYS "$OLD${PREV:+,$PREV}"
    set_env FIELD_KEY "base64:$(openssl rand -base64 32)"
    env_split
    "${DC[@]}" up -d --force-recreate "${APPS[@]}"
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
  *) sed -n '2,31p' "$0"; exit 1 ;;
esac
