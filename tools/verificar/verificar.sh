#!/usr/bin/env bash
# «make verify» (docs/12 §3 y 02 §1): lo mismo que revisa GitHub, en el equipo de desarrollo, antes de subir un cambio.
#
#   bash tools/verificar/verificar.sh            todo: esquema, backend y frontend
#   bash tools/verificar/verificar.sh esquema    solo la base (PG=16 bash … para probar en PostgreSQL 16)
#   bash tools/verificar/verificar.sh backend    Larastan y Pest (contenedor escudo_api)
#   bash tools/verificar/verificar.sh frontend   TypeScript, ESLint y pruebas unitarias (Vitest)
#
# Esquema: levanta un PostgreSQL desechable (sin tocar la base de desarrollo), carga schema_main.sql, las semillas y
# schema_medical.sql, corre database/tests/pruebas_aislamiento.sql (toda tabla de empresa con RLS forzado y su política,
# empresas que no se ven entre sí, tablas inalterables, base médica aparte) y compara la huella de ese esquema con la
# de la base de desarrollo ya migrada (database/tools/structure.sql): si difieren, schema_main.sql quedó atrasado.
set -uo pipefail
export MSYS_NO_PATHCONV=1   # Git Bash en Windows: no cambiar las rutas del contenedor (/database/…)
cd "$(dirname "$0")/../.."
QUE="${1:-todo}"
PG="${PG:-17}"
API="${API_CONTAINER:-escudo_api}"
DEV_PG="${DEV_PG_CONTAINER:-escudo_pg_main}"
FALLAS=0
paso() { printf '\n== %s\n' "$1"; }
bien() { printf 'OK    %s\n' "$1"; }
mal() { printf 'FALLA %s\n' "$1"; FALLAS=$((FALLAS + 1)); }

esquema() {
  paso "Esquema en PostgreSQL $PG"
  local c="escudo_verificar_$$"
  MSYS_NO_PATHCONV=1 docker run -d --rm --name "$c" -e POSTGRES_PASSWORD=verificar -v "$(pwd -W 2>/dev/null || pwd)/database:/database:ro" "postgres:$PG" >/dev/null || { mal "no se pudo levantar postgres:$PG"; return; }
  trap 'docker rm -f '"$c"' >/dev/null 2>&1' RETURN
  for _ in $(seq 1 60); do docker exec "$c" pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1 && break; sleep 1; done
  local q=(docker exec -i "$c" psql -q -v ON_ERROR_STOP=1 -U postgres)
  if "${q[@]}" -c "CREATE DATABASE escudo_main" -c "CREATE DATABASE escudo_medical" >/dev/null \
     && "${q[@]}" -d escudo_main -f /database/schema_main.sql >/dev/null \
     && for f in database/seeds/*.sql; do "${q[@]}" -d escudo_main -f "/$f" >/dev/null || exit 1; done \
     && "${q[@]}" -d escudo_medical -f /database/schema_medical.sql >/dev/null; then
    bien "schema_main.sql, semillas y schema_medical.sql cargan"
  else
    mal "el esquema o las semillas no cargan"; return
  fi
  if MSYS_NO_PATHCONV=1 docker exec "$c" psql -v ON_ERROR_STOP=1 -U postgres -d escudo_main -v medical_db=escudo_medical -f /database/tests/pruebas_aislamiento.sql >/tmp/escudo_aislamiento.txt 2>&1; then
    bien "aislamiento multiempresa, RLS por tabla e inalterabilidad ($(grep -c 'OK ' /tmp/escudo_aislamiento.txt) comprobaciones)"
  else
    mal "pruebas de aislamiento: $(grep -m1 FALLA /tmp/escudo_aislamiento.txt)"
  fi
  if [ "$PG" != "17" ]; then
    printf 'Aviso: la comparación con la base migrada se hace en PostgreSQL 17 (la de desarrollo); en %s solo se carga y se prueba.\n' "$PG"
  elif docker ps --format '{{.Names}}' | grep -qx "$DEV_PG"; then
    "${q[@]}" -c "CREATE DATABASE escudo_schema_check" >/dev/null
    "${q[@]}" -d escudo_schema_check -f /database/schema_main.sql >/dev/null
    MSYS_NO_PATHCONV=1 docker exec -i "$c" psql -X -U postgres -d escudo_schema_check -f /database/tools/structure.sql > /tmp/escudo_esquema.txt
    # escudo_readonly lo crea deploy/escudo.sh fuera del esquema (docs/15 §2.3): no cuenta en la comparación. Las funciones
    # SECURITY DEFINER del rol escudo_definer se actualizan aparte (DESPLIEGUE.md), así que tampoco se comparan aquí.
    MSYS_NO_PATHCONV=1 docker exec -i "$DEV_PG" psql -X -U postgres -d escudo_main < database/tools/structure.sql | sed 's/,escudo_readonly=r//' | grep -v ' owner=escudo_definer$' > /tmp/escudo_migrada.txt
    grep -v ' owner=escudo_definer$' /tmp/escudo_esquema.txt > /tmp/escudo_esquema.f && mv /tmp/escudo_esquema.f /tmp/escudo_esquema.txt
    if diff -q /tmp/escudo_esquema.txt /tmp/escudo_migrada.txt >/dev/null; then
      bien "schema_main.sql arma la misma base que las migraciones"
    else
      mal "schema_main.sql no coincide con la base migrada (diff /tmp/escudo_esquema.txt /tmp/escudo_migrada.txt)"
    fi
  else
    printf 'Aviso: sin el contenedor %s no se compara con la base migrada.\n' "$DEV_PG"
  fi
}

backend() {
  paso "Backend (contenedor $API)"
  MSYS_NO_PATHCONV=1 docker exec -e HOME=/tmp -w /var/www/backend "$API" php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress >/tmp/escudo_phpstan.txt 2>&1 \
    && bien "Larastan sin errores" || mal "Larastan: ver /tmp/escudo_phpstan.txt"
  MSYS_NO_PATHCONV=1 docker exec -w /var/www/backend "$API" php vendor/bin/pest >/tmp/escudo_pest.txt 2>&1 \
    && bien "Pest: $(grep -a 'Tests:' /tmp/escudo_pest.txt | sed 's/\x1b\[[0-9;]*m//g' | xargs)" || mal "Pest: $(grep -a 'Tests:' /tmp/escudo_pest.txt | sed 's/\x1b\[[0-9;]*m//g' | xargs)"
}

frontend() {
  paso "Frontend"
  (cd frontend && npx tsc --noEmit -p . >/tmp/escudo_tsc.txt 2>&1) && bien "TypeScript sin errores" || mal "TypeScript: ver /tmp/escudo_tsc.txt"
  (cd frontend && npx eslint . >/tmp/escudo_eslint.txt 2>&1) && bien "ESLint sin errores" || mal "ESLint: ver /tmp/escudo_eslint.txt"
  (cd frontend && npx vitest run >/tmp/escudo_vitest.txt 2>&1) \
    && bien "Vitest: $(grep -a 'Tests ' /tmp/escudo_vitest.txt | sed 's/\x1b\[[0-9;]*m//g' | xargs)" || mal "Vitest: ver /tmp/escudo_vitest.txt"
}

case "$QUE" in
  esquema) esquema ;;
  backend) backend ;;
  frontend) frontend ;;
  todo) esquema; backend; frontend ;;
  *) echo "Uso: $0 [todo|esquema|backend|frontend]"; exit 2 ;;
esac
printf '\n%s\n' "$([ "$FALLAS" -eq 0 ] && echo 'Verificación: todo bien.' || echo "Verificación: $FALLAS con falla.")"
[ "$FALLAS" -eq 0 ]
