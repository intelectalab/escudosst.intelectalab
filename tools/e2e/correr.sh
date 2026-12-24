#!/usr/bin/env bash
# Pruebas de punta a punta (Playwright) y de accesibilidad (axe) en un entorno desechable (docs/12 §1, §5 y §8).
# Lo usan «make e2e» y el trabajo «e2e» de la revisión de GitHub (.github/workflows/ci.yml).
#
#  1. Levanta compose.e2e.yml (bases, Redis, Mailpit, API en el puerto 8100 y cola), sin tocar el entorno de desarrollo.
#  2. Migraciones y datos de demostración (php artisan db:seed --class=DemoSeeder): empresas de cada plan, consultora
#     con marca blanca y clientes, instituto con cursos y ventas, y los usuarios que usan las pruebas.
#  3. Compila el frontend apuntando a esa API en otra carpeta (.next-e2e) y lo sirve en el puerto 3100.
#  4. Corre los recorridos de punta a punta (e2e/journeys), axe (e2e/a11y.spec.ts) y la prueba de rendimiento del sitio
#     (e2e/web-vitals.spec.ts). Otras pruebas: E2E_SPECS="e2e/login.spec.ts e2e/public.spec.ts".
#  5. Apaga y borra el entorno (con E2E_KEEP=1 lo deja arriba para revisar; la bandeja de correo está en :8126).
#
# El informe de Playwright queda en frontend/e2e-report y las capturas de los fallos en frontend/test-results.
set -euo pipefail
export MSYS_NO_PATHCONV=1

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
DC="docker compose -f compose.e2e.yml"
WEB_PORT="${E2E_WEB_PORT:-3100}"
API="http://localhost:8100"
WEB_PID=""

fin() {
  local code=$?
  [ -n "$WEB_PID" ] && kill "$WEB_PID" 2>/dev/null || true
  [ "$code" -ne 0 ] && $DC logs --tail=150 api worker 2>/dev/null || true
  if [ -z "${E2E_KEEP:-}" ]; then
    $DC down -v --remove-orphans >/dev/null 2>&1 || true
  else
    echo "Entorno de pruebas arriba (E2E_KEEP): API $API, correo http://localhost:8126. Para apagarlo: $DC down -v"
  fi
  exit "$code"
}
trap fin EXIT

paso() { printf '\n== %s\n' "$*"; }

esperar() {   # esperar <url> <segundos>
  for _ in $(seq 1 "$2"); do
    if curl -sf -o /dev/null "$1"; then return 0; fi
    sleep 1
  done
  echo "No responde: $1" >&2
  return 1
}

if [ ! -f backend/.env ]; then
  paso "backend/.env de prueba (llaves generadas aquí)"
  cp backend/.env.example backend/.env
  key() { echo "base64:$(openssl rand -base64 32)"; }
  for k in APP_KEY FIELD_KEY MEDICAL_FIELD_KEY BACKUP_KEY BACKUP_MEDICAL_KEY; do
    if grep -q "^$k=" backend/.env; then sed -i "s|^$k=.*|$k=$(key)|" backend/.env; else echo "$k=$(key)" >> backend/.env; fi
  done
fi

paso "Levantar el entorno de pruebas (compose.e2e.yml)"
$DC build api worker
$DC up -d --wait pg-main pg-medical redis mailpit
$DC run --rm --no-deps -e HOME=/tmp api composer install --no-interaction --prefer-dist --no-progress
$DC up -d api worker
esperar "$API/up" 120

paso "Migraciones y datos de demostración"
$DC exec -T -e HOME=/tmp api php artisan migrate --database=pgsql_owner --path=database/migrations/main --force
$DC exec -T -e HOME=/tmp api php artisan db:seed --class=DemoSeeder --force

paso "Compilar y servir el frontend en el puerto $WEB_PORT"
cd frontend
[ -d node_modules ] || npm ci
export NEXT_DIST_DIR=.next-e2e
NEXT_PUBLIC_API_URL="$API" npx next build
npx next start -p "$WEB_PORT" > "$ROOT/frontend/.next-e2e/servidor.log" 2>&1 &
WEB_PID=$!
esperar "http://localhost:$WEB_PORT/login" 120

paso "Playwright: recorridos, accesibilidad y rendimiento"
export E2E_BASE_URL="http://localhost:$WEB_PORT" E2E_API_URL="$API/api/v1" E2E_API_CONTAINER=e2e_api E2E_DB_CONTAINER=e2e_pg_main
# shellcheck disable=SC2086
npx playwright test ${E2E_SPECS:-e2e/journeys e2e/a11y.spec.ts e2e/web-vitals.spec.ts}
