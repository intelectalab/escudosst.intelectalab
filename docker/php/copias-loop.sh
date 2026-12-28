#!/bin/sh
# Programa de copias en producción: dos vueltas a la vez.
#  - Atiende los botones «Hacer copia ahora» y «Probar restauración ahora» del panel (se renueva cada 5 minutos).
#  - Corre sus tareas programadas (copia diaria, prueba semanal, archivo de la bitácora, vigilante), como el programador.
cd /var/www/backend || exit 1

(
  while true; do
    php artisan escudo:copias:atender --segundos=300 --no-interaction || sleep 5
  done
) &

LOG_PREFIX=copias exec escudo-scheduler
