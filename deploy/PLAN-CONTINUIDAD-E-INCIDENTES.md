# Plan de continuidad y respuesta a incidentes de seguridad

Plan escrito que pide docs/10 §1.5 («se mantiene un plan de respuesta con responsables y un simulacro periódico») y
docs/15 §9 («procedimiento escrito de recuperación ante desastre»). Solo describe lo que el sistema ya tiene; lo que
todavía no está definido va marcado **«a confirmar»** y no se debe completar sin la decisión del negocio o del abogado.

## 1. Responsables y contactos

| Rol | Qué hace | Persona |
|---|---|---|
| Responsable del incidente | Decide, coordina y cierra el incidente; habla con los clientes afectados | a confirmar |
| Responsable técnico | Contiene, restaura y deja el sistema funcionando (acceso SSH al servidor) | a confirmar |
| Asesor legal de datos personales | Define si hay que comunicar a la ANPD y a los titulares, y en qué plazo | a confirmar (abogado) |

Contactos fuera del sistema (teléfono y correo de cada uno, y del proveedor del VPS): a confirmar. Deben estar
guardados fuera del servidor, porque si el servidor cae no se pueden leer desde ahí.

Llaves que deben estar guardadas fuera del servidor (sin ellas no se lee una copia restaurada): `BACKUP_KEY`, `BACKUP_MEDICAL_KEY`,
`FIELD_KEY` y `MEDICAL_FIELD_KEY` (ver `deploy/DESPLIEGUE.md`, «Llave de los campos cifrados»).

## 2. Tipos de incidente

| Tipo | Ejemplo | Sección |
|---|---|---|
| A. Caída o lentitud | La web no abre, la cola o el programador se detienen | 3 |
| B. Versión con fallas | Después de subir una versión algo dejó de funcionar | 4 |
| C. Datos borrados o dañados | Un borrado por error, una migración que dañó datos | 5 |
| D. Pérdida del servidor | El VPS no arranca, disco dañado, cuenta suspendida | 6 |
| E. Brecha de seguridad | Acceso indebido a datos, fuga, robo de credenciales | 7 |

En todos los casos, si el servicio se ve afectado para los clientes, se publica en **Panel de la plataforma › Sitio web
› Estado del servicio** (incidente nuevo → publicar → actualizaciones → resuelto). Quienes se suscribieron a los avisos
del estado del servicio reciben el aviso.

## 3. Caída o lentitud (A)

1. `./deploy/escudo.sh ps` — qué contenedor está caído o sin «healthy».
2. `./deploy/escudo.sh smoke` — prueba rápida: bases, migraciones, Redis, archivos, copias, llaves, `/up`, portada y
   `/login`. Cada línea dice OK o FALLA.
3. `./deploy/escudo.sh logs <servicio>` — el error del contenedor que falla.
4. El vigilante (`./deploy/escudo.sh watchdog`, cada 5 minutos por el cron) ya reinicia solo el programador si deja de
   latir, el de copias y la cola si Horizon se detiene; lo deja en `deploy/watchdog.log`.
5. Si un contenedor se reinicia por memoria (`docker inspect` muestra `OOMKilled`), subir su límite con las variables
   `MEM_*` de `deploy/backend.env` (ver «Cuidados» en `deploy/DESPLIEGUE.md`).
6. Revisar también **Panel de la plataforma › Salud del sistema**.

## 4. Versión con fallas (B)

1. `./deploy/escudo.sh versions` — versión en uso y los últimos despliegues.
2. `./deploy/escudo.sh rollback` (o `rollback <etiqueta>`) — copia de seguridad, código de la versión anterior,
   construcción, reinicio y prueba rápida. La base no se toca; si alguna migración de la versión retirada quedó
   aplicada, el comando la nombra.
3. Correr la revisión acumulada (`REVISION_HOST=activa bash tools/revision-prod/revision.sh`) y anotar el resultado.

## 5. Datos borrados o dañados (C)

Pérdida máxima de datos de la base principal: **5 minutos** (el WAL se guarda a los 5 minutos como máximo,
`archive_timeout`). Tiempo máximo para volver a funcionar: a confirmar.

1. Hacer primero una copia lógica: `./deploy/escudo.sh copias escudo:backup --target=main`.
2. `./deploy/escudo.sh pitr-info` — comprobar que hay copia y WAL hasta la hora anterior al problema.
3. Volver la base a ese minuto con los comandos de «Volver la base a un minuto dado» en `deploy/DESPLIEGUE.md`.
4. `./deploy/escudo.sh smoke` y, enseguida, `./deploy/escudo.sh pitr-backup` (empieza una línea de tiempo nueva).
5. La base médica se recupera de su copia diaria cifrada con `./deploy/escudo.sh restore medical`; los archivos, con
   `./deploy/escudo.sh restore-files files` y `restore-files medical_files` («Restaurar de verdad» en `deploy/DESPLIEGUE.md`).

## 6. Pérdida del servidor (D)

**Limitación actual:** las copias (lógica diaria y continua) están en el mismo servidor. Protegen contra errores en los
datos, no contra la pérdida del servidor. Para eso falta la cuenta del almacenamiento externo Backblaze B2
(Panel de la plataforma › Proveedores y claves › Copias de seguridad externas, o `BACKUP_S3_*`). Hasta que se cargue, este procedimiento solo sirve si el disco del servidor
se puede recuperar.

Con la copia externa disponible:

1. Contratar un VPS nuevo y endurecerlo con `deploy/ENDURECIMIENTO-VPS.md` (firewall, SSH con llave, LUKS).
2. Instalar con «Primera vez» de `deploy/DESPLIEGUE.md` y poner `deploy/backend.env` con las llaves guardadas fuera
   del servidor (`APP_KEY`, `FIELD_KEY`, `MEDICAL_FIELD_KEY`, `BACKUP_KEY`, `BACKUP_MEDICAL_KEY`). Las contraseñas de las
   bases se crean solas.
3. Restaurar la base principal, la médica y los archivos desde la copia externa con «Restaurar de verdad» de
   `deploy/DESPLIEGUE.md` y comprobar con `./deploy/escudo.sh smoke`.
4. Cambiar el DNS de escudosst.com a la IP nueva.
5. Correr la revisión acumulada y publicar el cierre en Estado del servicio.

## 7. Brecha de seguridad (E)

Pasos de docs/10 §1.5. EscudoSST es encargado del tratamiento: el responsable es la empresa cliente.

1. **Detección:** alerta, aviso de un cliente o de un proveedor.
2. **Contención y evaluación:** cerrar el acceso (cambiar llaves o contraseñas afectadas; las de las bases, todas a la vez
   con `./deploy/escudo.sh db-rotate`; revocar sesiones), ver qué
   datos y qué empresas se afectaron y si incluye datos sensibles (salud). Los accesos a datos médicos quedan en el
   registro inalterable de accesos sensibles.
3. **Aviso al cliente** sin demora indebida, con los datos que necesita para notificar.
4. **Registro:** la empresa registra la brecha en **Trabajadores › Brechas de seguridad**. El sistema calcula el plazo
   para comunicarla a la ANPD (`data_breach_notification_hours`, parámetro a confirmar con el abogado) y avisa.
5. **Apoyo a la comunicación** a la ANPD y a los titulares (quién la hace, formato y plazo: a confirmar con el abogado).
6. **Revisión posterior:** causa, medidas y acciones correctivas, anotadas en la misma brecha.

## 8. Pruebas periódicas

| Prueba | Cómo | Frecuencia |
|---|---|---|
| Restauración de la copia lógica | `./deploy/escudo.sh restore-test` (resultado en Salud del sistema › Copias de seguridad) | Automática, domingos 04:00 |
| Restauración a un minuto (WAL) | `./deploy/escudo.sh pitr-test` (resultado en `deploy/pitr.log`) | a confirmar |
| Estado del servidor | `./deploy/escudo.sh hardening-check` | a confirmar |
| Simulacro de este plan (un caso de las secciones 3 a 7, con acta) | Responsables de la sección 1 | a confirmar |

Sin una prueba de restauración vigente no se publica una versión (docs/12 §9).

## 9. Después de cada incidente

Acta corta: qué pasó, desde y hasta cuándo, qué datos y clientes se afectaron, qué se hizo, causa y qué se cambia para
que no vuelva a pasar. Si fue una brecha, la misma información queda en Trabajadores › Brechas de seguridad.
