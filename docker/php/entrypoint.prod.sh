#!/bin/sh
# Arranque de la API en producción: prepara la configuración en caché con las claves que recibe este programa y luego ejecuta el comando
# del servicio (php-fpm, queue:work o schedule:work). No corre migraciones: eso se hace a mano en cada versión.
set -e
cd /var/www/backend

if [ -z "$APP_KEY" ]; then
  echo "Faltan las claves de este programa: las reparte ./deploy/escudo.sh (deploy/claves-por-programa.conf)." >&2
  exit 1
fi

# Carpetas que viven en el volumen de archivos (pueden venir vacías la primera vez).
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/private
# En producción el contenedor ya arranca como www-data (compose.prod.yml «user», docs/10 «contenedores sin root»):
# los chown solo hacen falta si alguien lo levanta como root (por ejemplo, una imagen local sin «user»).
[ "$(id -u)" = "0" ] && chown -R www-data:www-data storage 2>/dev/null || true

php artisan config:cache >/dev/null
php artisan route:cache >/dev/null
php artisan event:cache >/dev/null
# Las vistas compiladas van al volumen compartido (storage): las compila solo la API, para que la cola y el
# programador no choquen con ella al arrancar juntos (rename: No such file or directory).
if [ "$1" = "php-fpm" ]; then
  php artisan view:cache >/dev/null
fi
[ "$(id -u)" = "0" ] && chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# Sin root (lo normal en producción): todo ya corre como www-data, incluido el proceso principal de php-fpm.
if [ "$(id -u)" != "0" ] || [ "$1" = "php-fpm" ]; then
  exec "$@"
fi
# Si se arrancó como root: la cola, el programador y artisan bajan a www-data para que los archivos que crean se
# puedan seguir escribiendo (php-fpm baja solos sus procesos de trabajo).
exec setpriv --reuid=www-data --regid=www-data --init-groups "$@"
