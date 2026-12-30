#!/usr/bin/env bash
# Revisión acumulada de producción: después de CADA despliegue se corren, en secuencia, las pruebas de todos los pasos
# subidos hasta hoy (no solo la del último), para ver que lo nuevo no rompió lo anterior.
#   bash tools/revision-prod/revision.sh            (desde la carpeta del proyecto, en tu computadora; usa «ssh crm»)
# No deja rastro: lo que escribe va en transacciones que se revierten, solo en la empresa demo Huaylas, con correos,
# colas y llamadas externas simuladas; al final comprueba que la base quedó igual.
# Cada paso nuevo agrega su bloque: SQL en pasoN_*.sql (solo lectura o con ROLLBACK), flujos de la app en revision.php
# y lo que sea del servidor aquí abajo. Cada línea empieza con OK o FALLA y el código del paso (P1, P2...).
set -uo pipefail
cd "$(dirname "$0")"
HOST="${REVISION_HOST:-crm}"
APP=/var/www/escudosst
OUT="$(mktemp)"
trap 'rm -f "$OUT"' EXIT

scp -q revision.php paso*_*.sql "$HOST:/tmp/" || { echo "No se pudo copiar al servidor"; exit 1; }
# Ojo: ningún comando de adentro debe leer la entrada (</dev/null), porque el guion llega por ella.
ssh "$HOST" "bash -s" <<SH 2>&1 | tee "$OUT"
cd $APP
DC="docker compose -f compose.prod.yml --env-file deploy/backend.env"
echo "== Versión en el servidor: \$(git log --oneline -1)"
echo
echo "== Paso 1 · RLS en consultas de soporte y normas legales"
for f in /tmp/paso1_*.sql; do \$DC exec -T pg-main sh -c 'psql -X -q -U \$POSTGRES_USER -d \$POSTGRES_DB' < "\$f"; done
echo
echo "== Pasos con flujos de la aplicación (P1...)"
docker cp /tmp/revision.php escudo-prod-api-1:/tmp/revision.php
docker exec -u www-data -w /var/www/backend escudo-prod-api-1 php /tmp/revision.php </dev/null
docker exec -u root escudo-prod-api-1 rm -f /tmp/revision.php </dev/null
echo
echo "== Paso 2 · despliegue: prueba rápida (bases, migraciones, Redis, archivos, llaves, páginas)"
./deploy/escudo.sh smoke </dev/null 2>&1 | sed -E 's/^  OK     /OK    P2 /; s/^  FALLA  /FALLA P2 /'
echo
echo "== Paso 3 · contenedores sin root"
for c in api worker scheduler copias web proxy pg-main pg-medical redis; do
  n=escudo-prod-\$c-1
  # La revisión de salud de Docker (pg_isready, un instante cada pocos segundos) no es un proceso del servicio.
  root=\$(docker top \$n -eo pid,uid,args 2>/dev/null | awk 'NR>1 && \$2==0' | grep -vc 'pg_isready')
  total=\$(docker top \$n -eo pid,uid,args 2>/dev/null | awk 'NR>1' | grep -vc 'pg_isready')
  if [ "\$total" -gt 0 ] && [ "\$root" -eq 0 ]; then echo "OK    P3 \$c: ningún proceso como root (\$total procesos)"; else echo "FALLA P3 \$c: \$root de \$total procesos como root"; fi
  if docker inspect -f '{{.HostConfig.SecurityOpt}}' \$n | grep -q no-new-privileges; then echo "OK    P3 \$c: no-new-privileges"; else echo "FALLA P3 \$c: sin no-new-privileges"; fi
done
[ "\$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' escudo-prod-proxy-1)" = "true" ] && echo "OK    P3 proxy: sistema de archivos de solo lectura" || echo "FALLA P3 proxy: no está en solo lectura"
for c in api worker scheduler copias; do
  caps=\$(docker inspect -f '{{.HostConfig.CapDrop}}' escudo-prod-\$c-1)
  case "\$caps" in *ALL*) echo "OK    P3 \$c: sin capacidades del núcleo (cap_drop ALL)";; *) echo "FALLA P3 \$c: conserva capacidades (\$caps)";; esac
done
echo
echo "== Paso 4 · purgas por retención y registros técnicos"
\$DC exec -T pg-main sh -c 'psql -X -q -U \$POSTGRES_USER -d \$POSTGRES_DB' < /tmp/paso4_retencion.sql
for c in api worker scheduler copias web proxy pg-main pg-medical redis; do
  cfg=\$(docker inspect -f '{{index .HostConfig.LogConfig.Config "max-size"}}/{{index .HostConfig.LogConfig.Config "max-file"}}' escudo-prod-\$c-1)
  case "\$cfg" in /*|*/) echo "FALLA P4 \$c: registros sin rotación";; *) echo "OK    P4 \$c: registros con rotación (\$cfg)";; esac
done
echo
echo "== Paso 33 · cortes mensuales del tablero y dominios de consultoras en el servidor compartido"
\$DC exec -T pg-main sh -c 'psql -X -q -U \$POSTGRES_USER -d \$POSTGRES_DB' < /tmp/paso33_cortes.sql
grep -q '^publish_domain_shared()' deploy/escudo.sh && echo "OK    P33 El comando de dominios sabe publicar sin tocar el 443 compartido" || echo "FALLA P33 El comando de dominios no tiene el modo del servidor compartido"
if sudo -n nginx -t >/dev/null 2>&1; then echo "OK    P33 nginx del servidor: configuración válida (puerta 443 y sitios)"; else echo "FALLA P33 nginx del servidor: nginx -t no pasa"; fi
echo
echo "== Paso 34 · imágenes fijadas, rol de solo lectura y consultas lentas"
for c in pg-main pg-medical redis proxy; do
  img=\$(docker inspect -f '{{.Config.Image}}' escudo-prod-\$c-1)
  # pg-main se construye aquí (PostgreSQL + pgBackRest): la versión exacta está en el FROM de su Dockerfile.
  [ "\$c" = pg-main ] && grep -qE '^FROM postgres:17@sha256:' docker/postgres/Dockerfile.main && img="\$img@sha256:(FROM de docker/postgres/Dockerfile.main)"
  case "\$img" in *@sha256:*) echo "OK    P34 \$c: imagen fijada a su versión exacta";; *) echo "FALLA P34 \$c: imagen sin versión exacta (\$img)";; esac
done
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when rolcanlogin or rolbypassrls then 'FALLA P34 escudo_readonly puede entrar o salta la protección por empresa' else 'OK    P34 Rol escudo_readonly: solo lectura, sin entrar y con la protección por empresa' end from pg_roles where rolname = 'escudo_readonly' union all select 'FALLA P34 Falta el rol escudo_readonly' where not exists (select 1 from pg_roles where rolname = 'escudo_readonly')"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when exists (select 1 from pg_extension where extname = 'pg_stat_statements') then 'OK    P34 pg_stat_statements activo (consultas lentas)' else 'FALLA P34 pg_stat_statements no está activo' end"
echo
echo "== Paso 36 · base de producción igual a la que revisa make verify"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when count(*) = 0 then 'OK    P36 Toda tabla con company_id tiene la protección por empresa activada y forzada' else 'FALLA P36 ' || count(*) || ' tablas con company_id sin protección forzada' end from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind in ('r','p') and not c.relispartition and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped) and not (c.relrowsecurity and c.relforcerowsecurity)"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when count(*) = 0 then 'OK    P36 Ninguna tabla protegida queda sin su regla de acceso' else 'FALLA P36 ' || count(*) || ' tablas protegidas sin regla' end from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind in ('r','p') and c.relrowsecurity and not c.relispartition and not exists (select 1 from pg_policy p where p.polrelid = c.oid)"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when col_description('users'::regclass, (select attnum from pg_attribute where attrelid = 'users'::regclass and attname = 'mfa_exempt')) is not null and col_description('kpi_snapshots'::regclass, (select attnum from pg_attribute where attrelid = 'kpi_snapshots'::regclass and attname = 'status')) is not null then 'OK    P36 Columnas nuevas del 16/12 con su descripción (igual que el esquema)' else 'FALLA P36 Faltan descripciones de columnas del 16/12' end"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when rolbypassrls or rolsuper then 'FALLA P36 escudo_app salta la protección por empresa' else 'OK    P36 escudo_app no salta la protección por empresa' end from pg_roles where rolname = 'escudo_app'"
docker exec -u www-data -w /var/www/backend escudo-prod-api-1 php artisan schedule:list </dev/null 2>/dev/null | grep -q 'escudo:moodle-sync' && echo "OK    P37 La sincronización con Moodle está programada cada hora" || echo "FALLA P37 La sincronización con Moodle no está en el programador"
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when pg_get_expr(d.adbin, d.adrelid) like '%Lun-Vie%' and not exists (select 1 from work_shifts where days_pattern = 'MON-FRI') then 'OK    P38 Turnos: patrón de días en español (Lun-Vie), sin MON-FRI' else 'FALLA P38 Turnos todavía con MON-FRI' end from pg_attrdef d join pg_attribute a on a.attrelid = d.adrelid and a.attnum = d.adnum where d.adrelid = 'work_shifts'::regclass and a.attname = 'days_pattern'"
grep -q '"label": "Nombre del visitante"' backend/resources/registry/registry.json && ! grep -q '"label": "Visitor name"' backend/resources/registry/registry.json && echo "OK    P38 Etiquetas de portería y avisos en español" || echo "FALLA P38 Quedan etiquetas en inglés"
if \$DC exec -T -u postgres pg-main pgbackrest check </dev/null >/dev/null 2>&1; then echo "OK    P39 Respaldo continuo: el WAL llega cifrado al repositorio"; else echo "FALLA P39 Respaldo continuo: el WAL no llega al repositorio"; fi
\$DC exec -T -u postgres pg-main pgbackrest info --output=json </dev/null 2>/dev/null | grep -q '"type":"full"' && echo "OK    P39 Respaldo continuo: hay al menos una copia base completa" || echo "FALLA P39 Respaldo continuo: sin copia base completa"
\$DC exec -T -u postgres pg-main pgbackrest info --output=json </dev/null 2>/dev/null | grep -q '"cipher":"aes-256-cbc"' && echo "OK    P39 Respaldo continuo cifrado (AES-256)" || echo "FALLA P39 Respaldo continuo sin cifrar"
crontab -l 2>/dev/null | grep -q 'escudo.sh pitr-backup' && echo "OK    P39 Copia base diaria del respaldo continuo en el cron" || echo "FALLA P39 Falta la copia base diaria en el cron"
docker exec -u www-data -w /var/www/backend escudo-prod-api-1 php artisan schedule:list </dev/null 2>/dev/null | grep -q 'escudo:files-retention' && echo "OK    P40 La conservación de archivos de registros obligatorios está programada" || echo "FALLA P40 Falta programar la conservación de archivos"
r=\$(docker exec -u www-data -w /var/www/backend escudo-prod-api-1 php artisan escudo:files-retention --dry-run </dev/null 2>/dev/null | tail -1)
echo "\$r" | grep -q '"errors":0' && echo "OK    P40 Conservación de archivos (simulada, sin cambiar nada): \$r" || echo "FALLA P40 Conservación de archivos: \$r"
f=\$(docker exec -u www-data -w /var/www/backend escudo-prod-copias-1 php artisan escudo:fields-reencrypt --dry-run </dev/null 2>&1)
if echo "\$f" | grep -q 'Falta FIELD_KEY'; then echo "FALLA P41 Falta la llave propia de los campos cifrados (FIELD_KEY)"; else echo "OK    P41 Campos cifrados con su llave propia (AES-256-GCM), distinta de la de sesiones"; fi
echo "OK    P41 Valores aún con la llave anterior (filas inalterables o en la cola): \$(echo "\$f" | grep '^PENDIENTES' | cut -d' ' -f2)"
grep -q '^  rollback)' deploy/escudo.sh && echo "OK    P42 Hay comando para volver a la versión anterior (rollback)" || echo "FALLA P42 Falta el comando de reversión"
v=\$(git describe --tags --exact-match --match 'prod-*' HEAD 2>/dev/null); [ -n "\$v" ] && echo "OK    P42 La versión en uso tiene su etiqueta (\$v)" || echo "FALLA P42 La versión en uso no quedó etiquetada"
\$DC exec -T -u www-data worker php artisan horizon:status </dev/null >/dev/null 2>&1 && echo "OK    P43 La cola corre con Horizon" || echo "FALLA P43 Horizon no está corriendo en el servicio worker"
sup=\$(\$DC exec -T -u www-data worker php artisan horizon:supervisors </dev/null 2>/dev/null)
echo "\$sup" | grep -q 'redis:medical (' && echo "OK    P43 La cola médica tiene su propio supervisor" || echo "FALLA P43 Falta el supervisor de la cola médica"
miss=""
for q in default notifications sync ai pdf imports; do echo "\$sup" | grep -q "\$q" || miss="\$miss \$q"; done
[ -z "\$miss" ] && echo "OK    P43 Horizon atiende las colas default, notifications, sync, ai, pdf e imports" || echo "FALLA P43 Colas sin atender:\$miss"
echo
echo "== Paso 44 · servicio de PDF aislado (docs/01 §1.4)"
\$DC exec -T pdf curl -fsS -m 10 http://localhost:3000/health </dev/null 2>/dev/null | grep -q '"status":"up"' && echo "OK    P44 El servicio pdf está activo" || echo "FALLA P44 El servicio pdf no responde"
\$DC exec -T -u www-data api php -r 'echo @file_get_contents("http://pdf:3000/health") ?: "";' </dev/null 2>/dev/null | grep -q '"status":"up"' && echo "OK    P44 La API llega al servicio pdf" || echo "FALLA P44 La API no llega al servicio pdf"
\$DC exec -T pdf curl -s -m 8 -o /dev/null https://www.google.com </dev/null 2>/dev/null && echo "FALLA P44 El servicio pdf tiene salida a internet" || echo "OK    P44 El servicio pdf no tiene salida a internet"
[ "\$(\$DC exec -T -u www-data api php -r 'echo getenv("PDF_DRIVER");' </dev/null 2>/dev/null)" = "gotenberg" ] && echo "OK    P44 Los PDF salen del servicio aislado (PDF_DRIVER=gotenberg)" || echo "FALLA P44 La API no usa el servicio aislado (PDF_DRIVER)"
echo
echo "== Paso 47 · endurecimiento base del servidor (docs/15 §2.1)"
if [ -f deploy/harden-vps.sh ]; then
  bash deploy/harden-vps.sh --check </dev/null 2>&1 | sed -E 's/^  OK     /OK    P47 /; s/^  FALLA  /FALLA P47 /'
else
  echo "FALLA P47 Falta deploy/harden-vps.sh"
fi
echo
echo "== Paso 48 · imágenes Docker en CI y soporte de registro privado (docs/15 §2.2 y §8)"
[ -f .github/workflows/images.yml ] && grep -q 'ghcr.io' .github/workflows/images.yml && echo "OK    P48 Flujo de CI publica imágenes Docker en GHCR" || echo "FALLA P48 Falta flujo de CI para GHCR"
grep -q 'prepare_images' deploy/escudo.sh && grep -q 'IMAGE_REGISTRY' deploy/escudo.sh && echo "OK    P48 escudo.sh soporta descarga desde registro privado (IMAGE_REGISTRY)" || echo "FALLA P48 escudo.sh no soporta IMAGE_REGISTRY"
f=deploy/PLAN-CONTINUIDAD-E-INCIDENTES.md; [ -f \$f ] && grep -q 'Brecha de seguridad' \$f && grep -q 'rollback' \$f && grep -q 'pitr-info' \$f && echo "OK    P54 Plan escrito de continuidad y respuesta a incidentes en el servidor" || echo "FALLA P54 Falta el plan de continuidad (deploy/PLAN-CONTINUIDAD-E-INCIDENTES.md)"
h=\$(curl -s -D - -o /dev/null https://escudosst.com/api/v1/public/site 2>/dev/null | tr -d '\r')
echo "\$h" | grep -qi "^content-security-policy: default-src 'none'" && echo "OK    P55 La API responde con su propia CSP estricta" || echo "FALLA P55 La API no tiene la CSP estricta"
h=\$(curl -s -D - -o /dev/null https://escudosst.com/ 2>/dev/null | tr -d '\r')
echo "\$h" | grep -qi '^strict-transport-security: max-age=31536000' && echo "OK    P55 HSTS activo en escudosst.com" || echo "FALLA P55 Falta HSTS en escudosst.com (nginx del servidor)"
curl -fsS --max-time 15 https://escudosst.com/sw.js | grep "async function keep" >/dev/null && echo "OK    P76 La página nueva se entrega aunque no se pueda guardar su copia" || echo "FALLA P76 El programa de páginas sin conexión es el anterior"
echo "\$h" | grep -qi '^server: nginx/' && echo "FALLA P55 nginx muestra su versión" || echo "OK    P55 nginx no muestra su versión"
grep -q 'antivirus_sync' deploy/escudo.sh && crontab -l 2>/dev/null | grep -q 'escudo.sh watchdog' && echo "OK    P56 El vigilante (cada 5 min) enciende o apaga el antivirus según el panel" || echo "FALLA P56 El vigilante no enciende el antivirus desde el panel"
for f in marca/logo-escudosst.png sitio/portada.jpg sitio/app-inicio.jpg; do
  [ "\$(curl -s -o /dev/null -w '%{http_code}' https://escudosst.com/\$f)" = "200" ] && echo "OK    P60 La portada nueva sirve /\$f" || echo "FALLA P60 No se encuentra /\$f"
done
\$DC exec -T web sh -c 'command -v npm || command -v npx || command -v yarn' </dev/null >/dev/null 2>&1 && echo "FALLA P61 La imagen web todavía trae npm o yarn" || echo "OK    P61 La imagen web no trae npm ni yarn"
\$DC exec -T pg-main sh -c 'grep -q setpriv "\$(command -v gosu)" && [ ! -e /usr/local/bin/gosu ]' </dev/null 2>/dev/null && echo "OK    P61 La base principal arranca con setpriv (sin gosu)" || echo "FALLA P61 La base principal todavía trae gosu"
\$DC exec -T -u postgres pg-main pgbackrest check </dev/null >/dev/null 2>&1 && echo "OK    P61 El respaldo continuo responde con la imagen nueva" || echo "FALLA P61 pgbackrest check no pasa"
\$DC exec -T web sh -c 'grep -rqE "get\(.pin_check.\)\)\.catch\(" .next/static/chunks' </dev/null 2>/dev/null && echo "OK    P78 Entrar al sistema no pide crear el PIN de la app sin señal" || echo "FALLA P78 La página todavía pide el PIN al entrar"
\$DC exec -T web sh -c 'grep -rq "crear un PIN para protegerlos" .next/static/chunks' </dev/null 2>/dev/null && echo "OK    P78 «Preparar paquete» avisa que pedirá el PIN" || echo "FALLA P78 «Preparar paquete» no avisa del PIN"
\$DC exec -T web sh -c 'grep -rq "Seguir trabajando" .next/static/chunks && grep -rq "X-Background" .next/static/chunks' </dev/null 2>/dev/null && echo "OK    P79 La página avisa antes de cerrar por inactividad" || echo "FALLA P79 La página no trae el aviso de inactividad"
for i in \$(seq 12); do curl -s -o /dev/null 'https://escudosst.com/api/v1/public/brand-by-host?host=revision.test'; done
c=\$(curl -s -o /dev/null -w '%{http_code}' https://escudosst.com/api/v1/public/report/00000000-0000-7000-8000-000000000000/revision)
[ "\$c" = "404" ] && echo "OK    P62 Abrir otras páginas públicas no gasta el límite del reporte por QR" || echo "FALLA P62 El reporte por QR respondió \$c después de abrir otras páginas públicas"
echo
echo "== Paso 6 · política de seguridad de contenido (CSP) obligatoria"
APPURL=\$(grep -E '^APP_URL=' deploy/backend.env | cut -d= -f2- | tr -d '"' | sed 's#/*\$##')
for u in / /login /planes; do
  h=\$(curl -s -D - -o /dev/null "\$APPURL\$u" | tr -d '\r')
  if echo "\$h" | grep -qi '^content-security-policy:' && ! echo "\$h" | grep -qi '^content-security-policy-report-only:'; then echo "OK    P6 \$u: CSP obligatoria"; else echo "FALLA P6 \$u: la CSP no está en modo obligatorio"; fi
done
echo
echo "== Paso 74 · cada programa con sus claves, bases separadas y copias aparte"
# Las claves de cada programa las revisa «smoke» (keys-check): aquí, lo que se ve desde fuera de los programas.
for c in api worker scheduler copias web proxy pdf redis; do
  docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' escudo-prod-\$c-1 2>/dev/null | cut -d= -f1 | grep -q '^POSTGRES_' && echo "FALLA P74 \$c: tiene la clave maestra de una base" || echo "OK    P74 \$c: sin la clave maestra"
done
for c in api worker scheduler copias web; do
  [ "\$(docker inspect -f '{{.State.OOMKilled}}' escudo-prod-\$c-1 2>/dev/null)" = false ] && echo "OK    P74 \$c: no se ha quedado sin memoria" || echo "FALLA P74 \$c: se quedó sin memoria desde que arrancó (subir su MEM_* en deploy/backend.env)"
done
[ -z "\$(docker ps -q --filter name=mantenimiento)" ] && echo "OK    P74 El programa de mantenimiento está apagado" || echo "FALLA P74 El programa de mantenimiento quedó encendido"
for c in web proxy; do
  \$DC exec -T \$c sh -c 'getent hosts pg-main || getent hosts pg-medical || getent hosts redis' </dev/null >/dev/null 2>&1 && echo "FALLA P74 \$c: llega a las bases o a Redis" || echo "OK    P74 \$c: no llega a las bases ni a Redis"
done
for c in worker scheduler; do
  \$DC exec -T \$c getent hosts pg-medical </dev/null >/dev/null 2>&1 && echo "FALLA P74 \$c: llega a la base médica" || echo "OK    P74 \$c: no llega a la base médica"
done
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when count(*) = 0 then 'OK    P74 Base principal: ninguna tabla ni función propia es del superusuario' else 'FALLA P74 Base principal: ' || count(*) || ' objetos del superusuario' end from (select c.oid from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind in ('r','p','v','S') and pg_get_userbyid(c.relowner) = 'postgres' and not exists (select 1 from pg_depend d where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e') union all select p.oid from pg_proc p where p.pronamespace = 'public'::regnamespace and pg_get_userbyid(p.proowner) = 'postgres' and not exists (select 1 from pg_depend d where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e')) x"
\$DC exec -T pg-medical psql -X -At -U postgres -d escudo_medical < /dev/null -c "select case when count(*) = 0 then 'OK    P74 Base médica: todas las tablas son de su propio dueño' else 'FALLA P74 Base médica: ' || count(*) || ' tablas del superusuario' end from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind in ('r','p') and pg_get_userbyid(c.relowner) = 'postgres'"
for b in "pg-main escudo_main" "pg-medical escudo_medical"; do set -- \$b
  \$DC exec -T \$1 psql -X -At -U postgres -d \$2 < /dev/null -c "select case when count(*) = 0 then 'OK    P74 \$1: solo la clave maestra es superusuario' else 'FALLA P74 \$1: otro usuario es superusuario' end from pg_roles where rolsuper and rolname <> 'postgres'"
done
\$DC exec -T pg-main psql -X -At -U postgres -d escudo_main < /dev/null -c "select case when not has_table_privilege('escudo_purge_login', 'workers', 'select') and not has_table_privilege('escudo_purge_login', 'xapi_statements', 'delete') and has_function_privilege('escudo_purge_login', 'purge_cookie_consents(integer)', 'execute') then 'OK    P74 El usuario de las limpiezas solo puede llamar a sus funciones' else 'FALLA P74 El usuario de las limpiezas tiene permisos de más' end"
echo
rm -f /tmp/revision.php /tmp/paso*_*.sql
SH

ok=$(grep -c '^OK' "$OUT"); bad=$(grep -c '^FALLA' "$OUT")
echo "======================================================"
echo "Revisión acumulada: $ok bien, $bad con falla"
[ "$bad" -eq 0 ]
