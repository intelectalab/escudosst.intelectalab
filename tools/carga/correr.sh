#!/usr/bin/env bash
# Corre tools/carga/publicos.js con k6 en Docker (no hace falta instalar k6). Ver los comentarios del script para las variables.
# Sin BASE, apunta a la API local de desarrollo por la red de docker compose (contenedor escudo_api).
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
RED=()
if [ -z "${BASE:-}" ]; then
  BASE="http://escudo_api:8000"
  RED=(--network "$(docker inspect escudo_api --format '{{range $k, $v := .NetworkSettings.Networks}}{{$k}}{{end}}')")
fi
exec docker run --rm -i "${RED[@]}" \
  -e BASE="$BASE" -e VUS="${VUS:-10}" -e DURACION="${DURACION:-45s}" -e P95_MS="${P95_MS:-1500}" \
  -v "$(pwd -W 2>/dev/null || pwd):/carga:ro" grafana/k6:1.4.2 run --quiet /carga/publicos.js
