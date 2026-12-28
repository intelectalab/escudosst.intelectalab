#!/bin/sh
# Programador de tareas en producción (reemplaza a «schedule:work»).
# Del 21 al 30/11/2026 el programador quedó vivo pero trabado (sin copias ni avisos) y Docker no lo reinició porque no se
# cayó. Aquí no hay un proceso largo que se pueda trabar: cada minuto arranca un «schedule:run» nuevo y, si una vuelta
# pasa de 5 minutos, se corta y sigue la siguiente. Las tareas largas (copia, boletín, CRM) corren aparte en segundo plano
# y no se cortan. Todo queda en storage/logs/scheduler-AAAA-MM-DD.log (se guardan 14 días) para ver la causa si algo falla.
cd /var/www/backend || exit 1
LOG_PREFIX="${LOG_PREFIX:-scheduler}"   # el programa de copias usa esta misma vuelta con su propio registro

while true; do
  log="storage/logs/$LOG_PREFIX-$(date +%F).log"
  timeout --foreground -k 30 300 php artisan schedule:run --no-interaction >>"$log" 2>&1
  code=$?
  if [ "$code" -eq 124 ] || [ "$code" -eq 137 ]; then
    echo "$(date '+%F %T') una vuelta del programador pasó de 5 minutos: se cortó y sigue la siguiente" >>"$log"
  fi
  find storage/logs -name "$LOG_PREFIX-*.log" -mtime +14 -delete 2>/dev/null
  # Espera al inicio del minuto siguiente.
  sleep "$(expr 60 - "$(date +%S)")"
done
