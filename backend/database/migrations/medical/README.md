# Migraciones de la base médica

Cada cambio de `escudo_medical` va aquí como un archivo `.sql` con nombre `AAAA_MM_DD_NNNNNN_descripcion.sql`
(solo minúsculas, números y guiones bajos). `deploy/escudo.sh update` (y `migrate`) aplica cada uno **una sola vez**,
en una transacción, como `escudo_med_owner`, y lo anota en la tabla `medical_migrations`. Si falla, se revierte y el
despliegue se detiene.

- Deben ser **idempotentes** (`IF NOT EXISTS`, `DROP ... IF EXISTS`): una instalación nueva carga
  `database/schema_medical.sql` y después pasa por aquí.
- Copia el mismo SQL al final de `database/schema_medical.sql`.
- Toda tabla nueva con datos de personas lleva RLS habilitado y forzado, como las demás de la base médica.
