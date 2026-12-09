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
docker exec -u www-data -w /var/www/backend escudo-prod-api-1 php /tmp/revision.php
docker exec -u root escudo-prod-api-1 rm -f /tmp/revision.php
echo
echo "== Paso 2 · despliegue: prueba rápida (bases, migraciones, Redis, archivos, llaves, páginas)"
./deploy/escudo.sh smoke 2>&1 | sed -E 's/^  OK     /OK    P2 /; s/^  FALLA  /FALLA P2 /'
echo
rm -f /tmp/revision.php /tmp/paso*_*.sql
SH

ok=$(grep -c '^OK' "$OUT"); bad=$(grep -c '^FALLA' "$OUT")
echo "======================================================"
echo "Revisión acumulada: $ok bien, $bad con falla"
[ "$bad" -eq 0 ]
