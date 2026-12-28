# Despliegue de EscudoSST en el servidor (Contabo)

Guía paso a paso para subir y actualizar EscudoSST en `escudosst.intelectalab.com`. No contiene secretos: las contraseñas y llaves van solo en `deploy/backend.env` **dentro del servidor**.

## Cómo queda armado

```
Internet ─HTTPS→ nginx del servidor (certbot) ─→ 127.0.0.1:8096 ─→ contenedor «proxy» (nginx interno)
                                                                   ├─ /api/…  → «api» (Laravel, php-fpm)
                                                                   └─ el resto → «web» (Next.js)
Contenedores internos, sin puertos hacia afuera: pg-main, pg-medical, redis, worker (cola), scheduler (tareas programadas),
copias (copias de seguridad). «mantenimiento» no queda encendido: se levanta solo para las migraciones y se borra.
```

- Archivos: `compose.prod.yml`, `docker/php/Dockerfile.prod`, `frontend/Dockerfile`, `docker/nginx/escudo.conf`.
- Atajos: `deploy/escudo.sh`.
- Los otros sistemas del servidor (CRM, n8n, etc.) **no se tocan**. Solo se agrega un sitio nuevo en nginx.

## Primera vez

1. **Bajar el código.** En el servidor, en `/var/www`:
   ```
   git clone https://github.com/intelectalab/escudosst.intelectalab.git escudosst
   cd escudosst
   ```
   Si el repositorio es privado, usa una llave de despliegue (deploy key) de solo lectura.

2. **Secretos.**
   ```
   cp deploy/backend.env.example deploy/backend.env
   chmod 600 deploy/backend.env
   ```
   Completa `APP_URL`, `FRONTEND_URL` y `MAIL_PASSWORD` (la clave del correo escudosst@intelectalab.com). Las contraseñas de
   las bases, de Redis y las llaves de cifrado déjalas vacías: las crea el paso siguiente, sin mostrarlas.

3. **Construir, levantar y migrar.**
   ```
   SKIP_BACKUP=1 ./deploy/escudo.sh update
   ```
   Crea las claves, carga el esquema y las semillas **sin datos ficticios**, corre las migraciones, enciende todo y termina
   con la prueba rápida. Se puede repetir si algo se corta.

4. **Guarda fuera del servidor** `APP_KEY`, `FIELD_KEY`, `MEDICAL_FIELD_KEY`, `BACKUP_KEY` y `BACKUP_MEDICAL_KEY` (están en
   `deploy/backend.env`): sin ellas no se leen los datos cifrados ni se restauran las copias. Las contraseñas de las bases
   no hace falta guardarlas: se pueden crear otras (`./deploy/escudo.sh db-rotate`).

5. **Primer Dueño de la plataforma.** Llega un correo para crear la contraseña:
   ```
   ./deploy/escudo.sh artisan escudo:create-owner tu.correo@dominio.com "Tu nombre"
   ```

6. **nginx del servidor y HTTPS.**
   ```
   sudo cp deploy/nginx-escudosst.intelectalab.com.conf /etc/nginx/sites-available/escudosst.intelectalab.com
   sudo ln -s /etc/nginx/sites-available/escudosst.intelectalab.com /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   sudo certbot --nginx -d escudosst.intelectalab.com --redirect
   ```

7. **Comprobar.**
   - https://escudosst.intelectalab.com abre el sitio.
   - `/login` permite entrar con el Dueño.
   - `./deploy/escudo.sh ps` muestra todo «running».
   - `./deploy/escudo.sh logs api` no muestra errores.

8. **En el panel** (Sitio web): revisa Contacto y WhatsApp, logo, políticas, y activa la agenda y el chatbot cuando quieras (arrancan apagados).

## Actualizar a una versión nueva

1. En tu computadora: commit y push a `main`.
2. En el servidor:
   ```
   cd /var/www/escudosst
   git checkout -q main && git pull -q origin main
   ./deploy/escudo.sh update
   ```
   Primero hace una **copia de seguridad cifrada** de la base principal y la médica (`escudo:backup`). Si la copia
   falla, **se detiene sin cambiar nada** y muestra el error (también queda en «Salud del sistema › Copias de seguridad»).
   Con la copia lista hace `git pull`, le pasa el mando al `escudo.sh` de la versión nueva, construye con el sistema en línea,
   corre las migraciones de las dos bases en el programa de mantenimiento (la médica, desde
   `backend/database/migrations/medical/*.sql`, cada una una sola vez y en una transacción) y recién ahí cambia los programas.
   Al final corre la **prueba rápida** (`./deploy/escudo.sh smoke`, también se puede correr sola): revisa las tres
   conexiones a las bases, que no queden migraciones pendientes, Redis, que se pueda escribir en los archivos y en las
   copias, las llaves, y pide `/up`, la portada y `/login`. Cada línea dice OK o FALLA; si algo falla, el comando
   termina con error y lo dice al final.
   Solo en la primera instalación, cuando aún no hay contenedores levantados, se puede saltar la copia con
   `SKIP_BACKUP=1 ./deploy/escudo.sh update`.

## Versiones y reversión

- Cada actualización que pasa la prueba rápida queda con una etiqueta `prod-AAAAMMDD-HHMMSS` en el git del servidor y
  una línea en `deploy/versiones.log`. `./deploy/escudo.sh versions` muestra la versión en uso y los últimos despliegues.
- **Desplegar una versión aprobada** (y no la última de main): `./deploy/escudo.sh update <etiqueta o commit>`.
- **Volver a la versión anterior** si algo salió mal: `./deploy/escudo.sh rollback` (o `rollback <etiqueta>`). Hace una
  copia de seguridad, pone el código de esa versión, construye, reinicia y corre la prueba rápida. **La base no se
  toca**: las migraciones se hacen compatibles con la versión anterior (docs/15 §8), y si alguna de la versión que se
  dejó queda aplicada, el comando la nombra. Si también hubiera que devolver los datos a un minuto anterior, se usa el
  respaldo continuo (sección de abajo) con la hora de la línea de `versiones.log`.
- Tras una reversión el código queda en esa etiqueta. Para volver a la última versión:
  `git checkout main && git pull && ./deploy/escudo.sh update`.
- Si se vuelve a una versión anterior a la separación de claves, el comando iguala antes las contraseñas de la base médica que
  esa versión espera; la siguiente `update` las separa otra vez.

## Claves: cada programa con las suyas

`deploy/backend.env` es el único lugar donde se escriben las claves y ningún programa lo recibe entero. `escudo.sh` arma con él
un archivo por programa en `deploy/env/` (solo los lee root; se rehacen solos) según la lista `deploy/claves-por-programa.conf`.

| Programa | Qué puede hacer | Qué no tiene |
|---|---|---|
| api | Las pantallas: base principal, base médica y llave de los datos médicos | Dueños de las tablas, copias, clave maestra |
| worker | La cola de trabajos, en la base principal | Base médica, dueños, copias, clave maestra |
| scheduler | Las tareas programadas; para las limpiezas usa un usuario que solo puede borrar lo vencido | Base médica, dueños, copias, clave maestra |
| copias | Leer las dos bases y los archivos para copiarlos, y probar que se restauran | Dueños, llave de los datos médicos, clave maestra |
| mantenimiento | Las migraciones, como dueño de las tablas. Se borra al terminar | Copias, clave maestra |
| pg-main y pg-medical | Cada una con su propia clave maestra | Las claves de los demás |

- La web y el proxy están en otra red: no llegan a las bases ni a Redis. A la base médica solo llegan api, copias y
  mantenimiento.
- **Clave nueva:** al agregar a `backend.env` una clave que no esté en la lista, `./deploy/escudo.sh keys-check` (lo corre también
  la prueba rápida) avisa que nadie la recibe. Se agrega su línea en `deploy/claves-por-programa.conf`.
- **Cambiar un valor de `backend.env`:** `./deploy/escudo.sh up` lo reparte y reinicia solo los programas que lo usan. Las
  contraseñas de las bases no se cambian a mano: `./deploy/escudo.sh db-rotate` las cambia todas a la vez, con una copia antes y
  un corte de un minuto.
- Las llaves que cifran datos y copias (`APP_KEY`, `FIELD_KEY`, `MEDICAL_FIELD_KEY`, `BACKUP_KEY`, `BACKUP_MEDICAL_KEY`) no se
  cambian con ese comando.

## Contenedores sin root

Ningún contenedor corre como root (docs/10 y docs/15): api, cola y programador como `www-data` y sin capacidades del
núcleo; la web como `node`; nginx como su usuario (101) y con el sistema de archivos de solo lectura; PostgreSQL y
Redis como sus usuarios. Todos con `no-new-privileges`. Para revisarlo:
`docker top escudo-prod-api-1 -eo pid,uid,args` (la columna UID no debe tener 0).

## Endurecimiento del servidor (VPS)

El procedimiento completo de firewall (`ufw`), `fail2ban`, SSH solo con llave y segundo factor (MFA), actualizaciones
automáticas de seguridad y cifrado de volumen con LUKS + desbloqueo remoto está en [`deploy/ENDURECIMIENTO-VPS.md`](ENDURECIMIENTO-VPS.md).
Para comprobar el estado del servidor en solo lectura sin cambiar nada:

```bash
./deploy/escudo.sh hardening-check
```

## Prueba de restauración

`./deploy/escudo.sh restore-test` (o `./deploy/escudo.sh restore-test --target=main`) toma la última copia buena,
comprueba su huella, la descifra, la restaura en una base temporal `escudo_restore_test_…` del mismo servidor de
PostgreSQL, revisa que tenga tablas, tablas con RLS forzado, el registro de migraciones (base principal) y filas en las
tablas clave, borra la base temporal y deja el resultado y la duración en «Salud del sistema › Copias de seguridad ›
Pruebas de restauración». Sale con error si alguna prueba falla.

- Corre sola una vez por semana (domingo 04:00, hora de Lima): `BACKUP_RESTORE_TEST_DAY` (0 = domingo … 6 = sábado) y
  `BACKUP_RESTORE_TEST_AT` la cambian. Si no hay una prueba buena en `BACKUP_RESTORE_MAX_AGE_DAYS` días (8), el panel la
  marca «vencida»: sin prueba vigente no se publica una versión (docs/12 §9).
- La corre el programa de copias con `escudo_restore`, un usuario de cada base que solo puede crear y borrar esas bases
  temporales (no es superusuario ni puede leer la base real). Para restaurar en un servidor aislado,
  `BACKUP_RESTORE_DB_HOST` y `BACKUP_RESTORE_DB_PORT` (ese servidor debe tener los mismos roles `escudo_*`).
- La restauración temporal ocupa disco y CPU unos minutos: el horario por defecto es de madrugada.

## Restaurar de verdad

La prueba de arriba no toca la base real. Esto sí: reemplaza la base en uso por la de una copia. Usarlo cuando la base se dañó
o en un servidor nuevo. Si solo hay que volver unos minutos atrás en la base principal, conviene el respaldo continuo (más abajo).

```bash
./deploy/escudo.sh restore main                 # la última copia buena de la base principal
./deploy/escudo.sh restore medical              # la última copia buena de la base médica
./deploy/escudo.sh restore main main/2026/12/escudo-main-20261228-023001.dump.enc   # una copia concreta
```

1. Pide escribir `RESTAURAR` y hace una copia de la base actual.
2. Descifra la copia y la carga en una base nueva **con el sistema en línea**. Si algo falla aquí, borra lo cargado y nada cambia.
3. Detiene los programas, guarda la base actual con otro nombre (`escudo_main_antes_…`) y pone la restaurada.
4. Pone los usuarios y dueños de las tablas, corre las migraciones que falten a esa copia, enciende todo y corre la prueba rápida.

- **Arrepentirse:** `./deploy/escudo.sh restore-undo main escudo_main_antes_…` (el nombre exacto lo muestra al terminar).
- La base guardada ocupa disco. Cuando ya no haga falta, se borra a mano:
  `docker compose -f compose.prod.yml --env-file deploy/backend.env exec pg-main dropdb -U postgres escudo_main_antes_…`.
- Después de restaurar la principal: `./deploy/escudo.sh pitr-backup`.
- Las dos bases son independientes: si se vuelve una a un día anterior, conviene restaurar también la otra del mismo día.
- **Archivos:** `./deploy/escudo.sh restore-files files` y `restore-files medical_files`. Reponen los de la copia; no borran ninguno.
- **Servidor nuevo:** instalar con «Primera vez» poniendo antes en `backend.env` las cinco llaves guardadas, dejar los archivos de
  la copia externa en la carpeta de copias (`docker compose … cp <archivo> copias:/var/www/backend/storage/app/private/backups/…`)
  y correr `restore` con el nombre del archivo.
- Las copias hechas antes de separar las claves no guardaban los permisos de las tablas: `restore` lo detecta y no las pone en uso.

## Llave de los campos cifrados

Los campos sensibles de la base principal (número de documento, celular y contacto de emergencia del trabajador, datos
de contacto de contratistas y de reportantes, secretos del doble factor, tokens y secretos de proveedores) se cifran con
AES-256-GCM y una llave propia, `FIELD_KEY`, distinta de `APP_KEY` (docs/10 §2 y §3).

- Si `FIELD_KEY` está vacía, `./deploy/escudo.sh update` la crea en `deploy/backend.env` y avisa. **Hay que guardarla
  fuera del servidor junto a `BACKUP_KEY`**: sin ella no se leen esos campos, tampoco en una copia restaurada.
- Lo que estaba cifrado antes con `APP_KEY` se sigue leyendo; `update` lo pasa a `FIELD_KEY` por la cola
  (`copias escudo:fields-reencrypt`). `./deploy/escudo.sh copias escudo:fields-reencrypt --dry-run` muestra cada columna cifrada y cuántos
  valores faltan. Las filas inalterables por diseño (por ejemplo, un consentimiento firmado) conservan su cifrado y se
  siguen leyendo.
- **Rotar la llave:** `./deploy/escudo.sh field-key-rotate` hace una copia, pasa la llave actual a `FIELD_PREVIOUS_KEYS`,
  crea otra, reinicia la API, la cola y el programador y re-cifra todo. Cuando `--dry-run` muestre 0 pendientes (salvo
  filas inalterables), la anterior se puede quitar de `FIELD_PREVIOUS_KEYS`; si quedan filas inalterables cifradas con
  ella, se deja.

## Respaldo continuo de la base principal (volver a cualquier minuto)

Además de la copia lógica diaria, la base principal tiene una copia física con WAL continuo hecha por **pgBackRest**,
dentro del contenedor `pg-main` (imagen `docker/postgres/Dockerfile.main`, la misma de PostgreSQL 17 con pgBackRest):

- Cada segmento de WAL se guarda cifrado (AES-256 con `BACKUP_KEY`) en el volumen `pg_main_pitr` en cuanto se llena, o a
  los 5 minutos como máximo (`archive_timeout`). Así se puede volver la base a cualquier minuto.
- Copia base diaria a las 03:40 por el cron del servidor (`./deploy/escudo.sh pitr-backup`): completa el domingo,
  diferencial el resto. Se conservan `PITR_RETENTION_FULL` copias completas (2 = unas dos semanas); al pasar, pgBackRest
  borra solo las copias y el WAL vencidos. El resultado queda en `deploy/pitr.log`.
- `./deploy/escudo.sh update` prepara el repositorio la primera vez, comprueba que el WAL llega y hace la primera copia
  completa. La prueba rápida (`smoke`) avisa si el WAL deja de llegar: si eso pasa, PostgreSQL acumula el WAL en su disco.
- `./deploy/escudo.sh pitr-info`: copias guardadas y desde/hasta qué WAL se puede volver.
- `./deploy/escudo.sh pitr-test`: prueba de restauración en un contenedor aparte, sin red y con el repositorio de solo
  lectura: restaura la última copia, le aplica todo el WAL, arranca PostgreSQL, cuenta tablas y empresas y lo borra todo.
  La base de producción no se toca. El resultado queda en `deploy/pitr.log`.
- Por ahora el repositorio está en el mismo disco del servidor: protege contra borrados o errores en los datos, no contra
  la pérdida del servidor. Para eso falta la cuenta del almacenamiento externo (B2), que es la misma que espera la copia
  lógica (`BACKUP_S3_*`).

**Volver la base a un minuto dado** (por ejemplo, antes de un borrado por error a las 10:15 del 20/12/2026). Detiene la
aplicación unos minutos; hacer antes una copia lógica (`./deploy/escudo.sh copias escudo:backup --target=main`):

```bash
./deploy/escudo.sh pitr-info                                   # comprobar que hay copia y WAL hasta esa hora
docker compose -f compose.prod.yml --env-file deploy/backend.env stop api worker scheduler copias web pg-main
docker compose -f compose.prod.yml --env-file deploy/backend.env run --rm --no-deps -u postgres pg-main \
  pgbackrest restore --delta --type=time "--target=2026-12-20 10:14:00-05" --target-action=promote
docker compose -f compose.prod.yml --env-file deploy/backend.env up -d --wait pg-main
./deploy/escudo.sh db-roles     # la base volvió con las contraseñas de ese día: se ponen las de ahora
./deploy/escudo.sh up
./deploy/escudo.sh smoke
```

Después de volver atrás, PostgreSQL empieza una línea de tiempo nueva: hacer enseguida `./deploy/escudo.sh pitr-backup`.

## Cuidados

- **Nunca** `docker compose ... down -v`: borra las bases de datos.
- Copia de seguridad cifrada diaria a las 02:30 en el volumen `api_storage`, y otra antes de cada `update`.
- **Límites de memoria por contenedor** en `compose.prod.yml` (`mem_limit`): pg-main 2 GB, pg-medical 1 GB, redis 512 MB,
  api 1 GB, worker 768 MB, scheduler 768 MB (a la hora en punto arrancan varias tareas a la vez), copias 768 MB (la copia y la prueba de restauración corren ahí), web 768 MB, proxy 128 MB.
  Son valores de partida para un VPS de 8 GB: se ajustan con las variables `MEM_*` de `deploy/backend.env` (por ejemplo
  `MEM_PG_MAIN=3g`). Si un contenedor llega a su límite, Docker lo reinicia (`docker inspect` muestra `OOMKilled`).
- **Dominios propios de consultoras (automático):** una sola vez, agrega al cron de root del servidor (`sudo crontab -e`) la línea `*/10 * * * * cd /var/www/escudosst && ./deploy/escudo.sh domains-sync >> /var/log/escudo-dominios.log 2>&1`. Desde ahí, cuando una consultora verifica su dominio en la página (y su CNAME apunta a este servidor), se publica solo con su certificado en unos 10 minutos. Sin esa línea, se publica a mano con `./deploy/escudo.sh domain <dominio>`. En un servidor donde el 443 lo reparte por dominio una «puerta» de nginx stream (`/etc/nginx/stream.d/puerta-443.conf`, como en el servidor compartido con ActivaCRM), el comando lo detecta solo: saca el certificado por webroot sin tocar el 443, crea el sitio en `127.0.0.1:8444` y suma el dominio a `/etc/nginx/stream.d/escudo-dominios.map`, que la puerta incluye (la línea `include` se agrega una vez, con copia `puerta-443.conf.antes-dominios`).
- **Dominio de los paquetes SCORM:** un dominio aparte, comprado para eso y apuntado a este servidor (registro A). Se publica con `./deploy/escudo.sh content-domain <dominio>`: saca su certificado y solo deja pasar `/api/v1/public/scorm/`; lo demás responde 404. Después el Dueño lo escribe en Panel › Proveedores y claves › Aula virtual y presiona «Comprobar dominio». Sin la puerta 443 se publica a mano: un sitio de nginx con su certificado que reenvíe solo esa ruta a la aplicación, con `Host` y `X-Forwarded-Proto https`.
- **Vigilante:** cada hora `escudo:watch` revisa que haya copia de seguridad de las últimas 26 horas (si falta, la hace y avisa al correo de contacto del sitio) y avisa si el disco pasa el 85 % (`DISK_ALERT_PCT`).
- **Archivos médicos aparte:** los resultados de EMO, certificados de descanso médico y copias de registros médicos van cifrados con `MEDICAL_FIELD_KEY` en su propio volumen `medical_files` (no en `api_storage`). La base médica también está aparte (`pg_medical_data`). `update` deja el volumen con permisos solo para la aplicación. Para respaldarlo fuera del servidor: `docker run --rm -v escudo-prod_medical_files:/m -v "$PWD":/out alpine tar czf /out/medicos-$(date +%F).tgz -C /m .` (los archivos ya van cifrados; guarda la copia en un lugar privado).
- **Copia externa (fuera del servidor):** completa `BACKUP_S3_ENDPOINT`, `BACKUP_S3_BUCKET`, `BACKUP_S3_KEY`, `BACKUP_S3_SECRET` y `BACKUP_S3_REGION` en `deploy/backend.env` (Backblaze B2 o cualquier almacenamiento compatible con S3). Cada copia cifrada se sube también allí y se borra al pasar `BACKUP_REMOTE_RETENTION_DAYS` días (30 por defecto). En B2 crea el bucket privado `escudosst-prod-backups` con bloqueo de objetos y una llave de aplicación solo para ese bucket (leer, escribir, listar y borrar). Si se deja vacío, no se sube y el panel muestra «Copia externa: sin configurar». Comprueba con `./deploy/escudo.sh artisan escudo:backup`.
- **Archivos en Backblaze B2 y CORS de subida directa (docs/09 §1):** las claves de archivo siguen el formato `<company_id>/<module>/<entity>/<uuid>.<ext>` (sin nombres ni DNI). Cuando se active B2 para archivos generales (`FILESYSTEM_DISK=s3` y `AWS_*` en `deploy/backend.env`), aplica las reglas CORS del bucket (`deploy/b2-cors.json`) para permitir subidas directas desde el navegador (`PUT` con URL firmada) corriendo una sola vez `./deploy/escudo.sh b2-cors` (puedes previsualizar con `./deploy/escudo.sh b2-cors --dry-run`; si una consultora usa dominio propio, agrégalo con `--origin=https://sst.consultora.pe`).
- **Imágenes Docker desde GitHub CI (GHCR, docs/15 §2.2 y §8):** en cada cambio a `main`, el flujo `.github/workflows/images.yml` construye, escanea con Trivy y publica `escudosst-api`, `escudosst-web` y `escudosst-pg-main` en `ghcr.io/<organización>` etiquetadas como `sha-<commit>` y `latest`. Para que `./deploy/escudo.sh update` descargue las imágenes listas en ~1 minuto sin compilar en el VPS: (1) inicia sesión una sola vez con `echo "<TOKEN_READ_PACKAGES>" | docker login ghcr.io -u <usuario> --password-stdin`, y (2) agrega `IMAGE_REGISTRY=ghcr.io/intelectalab` en `deploy/backend.env`. Si aún no se terminó de publicar la imagen de un commit, `escudo.sh update` compila localmente como respaldo automático.
- **Cola de trabajos con Horizon:** el servicio `worker` corre `php artisan horizon` con colas separadas
  (`backend/config/horizon.php`): `general` (2 procesos: default, notifications, sync, ai), `heavy` (1 proceso: pdf del
  expediente e imports de la carga masiva) y `medical` (1 proceso solo para la cola médica). Se ve en Panel de la
  plataforma › Salud del sistema › «Cola de trabajos» (cola por cola y si Horizon está activo). Desde el servidor:
  `./deploy/escudo.sh artisan horizon:status` y `./deploy/escudo.sh artisan horizon:supervisors`. Si Horizon se detiene
  o queda en pausa, el contenedor queda «unhealthy» y el vigilante (`watchdog`, cada 5 minutos) lo reinicia y lo anota en
  `deploy/watchdog.log`. El tablero web `/horizon` está cerrado a propósito.
- **Servicio de PDF aislado:** los PDF (IPERC, plan anual, charlas, cotizaciones, autodiagnóstico, libro de
  reclamaciones) los arma el servicio `pdf` (Gotenberg, imagen fijada por su huella) en la red `pdf_red`, que no tiene
  salida a internet; además Chromium corre sin JavaScript, solo lee archivos de `/tmp` y bloquea direcciones públicas y
  privadas. La API lo usa con `PDF_DRIVER=gotenberg` (por defecto en `compose.prod.yml`); si el servicio no responde, el
  PDF sale igual con el motor interno y queda un aviso en el registro de la API. Memoria máxima: `MEM_PDF` (1g). Se ve en
  Panel de la plataforma › Salud del sistema › «Generador de PDF». Desde el servidor: `./deploy/escudo.sh logs pdf`;
  si se queda colgado: `docker compose -f compose.prod.yml restart pdf`. La revisión P44 comprueba que esté activo, que
  la API llegue a él y que no tenga internet.
- Para ver los registros de un servicio: `./deploy/escudo.sh logs worker` (o `api`, `web`, `scheduler`, `proxy`).
