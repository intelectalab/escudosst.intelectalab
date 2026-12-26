# M-VTA · 5.8 Venta de cursos y pagos

## 1. Encabezado

| Campo | Valor |
|---|---|
| Código | `VTA` |
| Número | 5.8 |
| Nombre | Venta de cursos y pagos |
| Grupo | 5. Personas y salud ocupacional |
| Plan | P · Profesional |
| Fase | 3 · Diferenciadores (cierra la versión 1) |
| Origen | Mercado |
| Resuelve | Catálogo de venta, pasarela de pagos, cupos para empresas y matrícula automática |
| Tablas del catálogo | `course_offers`, `coupons`, `orders`, `order_items`, `payment_gateways`, `payment_transactions`, `course_licenses`, `license_assignments`, `sales_documents`, `external_learners` |
| Dependencias | [AUL](M-AUL.md) (Aula virtual SST), [CAP](M-CAP.md) (Capacitaciones e inducciones), [SUS](M-SUS.md) (Suscripciones y facturación), [TEN](M-TEN.md) (Empresas, sedes y áreas), [USR](M-USR.md) (Usuarios, roles y permisos), [NOT](M-NOT.md) (Alertas y notificaciones) |
| Prefijo de permisos | `vta.<tabla>.<acción>` |

## 2. Objetivo y problema que resuelve

**Objetivo.** Permitir que una empresa con aula virtual (típicamente un instituto o una consultora SST) venda sus cursos: catálogo público propio, ficha del curso con precio definido por la empresa, cupones, carrito y pedido, cobro por una pasarela de pagos, matrícula automática al confirmarse el pago, matrícula manual para pagos fuera de la pasarela, venta de cupos (licencias) a empresas que los asignan a sus trabajadores, portal de participantes externos, comprobantes electrónicos de la empresa vendedora, reembolsos, reportes de ventas y recomendaciones de cursos a clientes y empresas compradoras (en el catálogo público y por campañas), usando el motor de recomendación de [AUL](M-AUL.md).

**Problema que resuelve.** Los institutos de seguridad venden cursos por WhatsApp y transferencias, matriculan a mano, pierden pagos sin conciliar y emiten certificados sin control; las empresas que compran cupos para su personal no ven quién avanzó. Sin un módulo de venta integrado al aula, cada venta exige trabajo manual y deja expuestos datos de pago y personales.

## 3. Base normativa

- Código de Protección y Defensa del Consumidor (Ley 29571): información previa del precio total, condiciones y política de devolución; Libro de Reclamaciones cuando se vende a consumidores (validar con abogado).
- Normativa SUNAT de comprobantes de pago electrónicos (boleta, factura, nota de crédito) a través de un proveedor por definir; tratamiento del IGV de los cursos (validar con contador).
- Ley 29733 y D.S. 016-2024-JUS: los participantes externos son titulares de datos de la empresa vendedora; aviso de privacidad, consentimiento para finalidades no necesarias (publicidad) y derechos ARCO.
- Estándar PCI DSS: EscudoSST no almacena, procesa ni transmite datos de tarjeta; la captura la hace el formulario o la página segura de la pasarela.

> Todo valor legal citado (plazos, periodicidades, umbrales, factores) se implementa como parámetro con vigencia y queda «a confirmar por especialista SST/legal»; nunca como constante en código.

## 4. Roles y permisos

| Rol | Qué hace en el módulo | Permisos |
|---|---|---|
| Administrador de cuenta (`account_admin`) | Activa o desactiva la venta para la empresa; configura pasarela, proveedor de comprobantes y políticas de venta y reembolso | `vta.payment_gateways.create`, `vta.payment_gateways.update`, `vta.sales_documents.view`, `vta.orders.view` |
| Jefe SST / Responsable del SG-SST (`sst_manager`) | Administra la venta: ofertas, precios definidos por la empresa, cupones, cupos corporativos, matrícula manual y reembolsos | `vta.course_offers.create`, `vta.course_offers.update`, `vta.coupons.create`, `vta.coupons.update`, `vta.orders.view`, `vta.orders.update`, `vta.payment_transactions.view`, `vta.payment_transactions.refund`, `vta.course_licenses.create`, `vta.course_licenses.update`, `vta.sales_documents.create`, `vta.external_learners.view`, `vta.external_learners.update` |
| Gerencia (`management`) | Consulta reportes de ventas | `vta.orders.view`, `vta.payment_transactions.view` |
| Capacitador (`trainer`) | Consulta los participantes externos de sus cursos | `vta.external_learners.view` |
| Participante externo (`external_learner`) | Compra, paga, ve sus pedidos y comprobantes; si representa a una empresa compradora, asigna los cupos a sus trabajadores | `vta.orders.create`, `vta.orders.view`, `vta.sales_documents.view`, `vta.license_assignments.create`, `vta.license_assignments.update`, `vta.external_learners.update` |

Roles no listados no tienen acceso al módulo. Los permisos se acotan además por `membership_scopes` (sede/área) y por el plan contratado (feature flag del módulo).

## 5. Tablas

| Tabla | Base | Propósito | Campos (del modelo de datos) |
|---|---|---|---|
| `course_offers` | principal | Oferta de venta de un curso del aula | `course_id` → `courses`, `slug`, `title`, `short_description`, `currency`, `list_price`, `sale_price`, `price_includes_igv`, `igv_affectation` (taxed, exempt, unaffected), `sale_starts_at`, `sale_ends_at`, `access_days`, `seats_total`, `seats_sold`, `allows_company_purchase`, `min_company_seats`, `is_public`, `published_at`, `status` (draft, published, paused, archived) |
| `coupons` | principal | Cupón de descuento | `code`, `description`, `discount_type` (percent, fixed), `discount_value`, `currency`, `applies_to` (all, offers), `course_offer_ids`, `min_order_total`, `max_redemptions`, `max_redemptions_per_buyer`, `redemptions_count`, `valid_from`, `valid_until`, `is_active` |
| `orders` | principal | Pedido (carrito confirmado) | `order_number`, `buyer_type` (person, company), `external_learner_id` → `external_learners`, `buyer_document_type` (DNI, CE, PTP, PASSPORT, RUC, OTHER), `buyer_document_number`, `buyer_name`, `buyer_email`, `buyer_phone`, `buyer_ruc`, `buyer_legal_name`, `buyer_fiscal_address`, `billing_document_type` (receipt, invoice), `coupon_id` → `coupons`, `payment_gateway_id` → `payment_gateways`, `currency`, `subtotal`, `discount_total`, `igv_rate`, `igv_total`, `total`, `idempotency_key`, `source` (public_catalog, admin, api), `status` (pending, paid, failed, voided, refunded), `expires_at`, `paid_at`, `voided_at`, `void_reason`, `refunded_at`, `customer_ip_hash`, `notes` |
| `order_items` | principal | Línea del pedido | `order_id` → `orders`, `course_offer_id` → `course_offers`, `course_id` → `courses`, `description`, `item_type` (individual, license), `quantity`, `unit_price`, `discount_amount`, `subtotal`, `igv_amount`, `total`, `course_license_id` → `course_licenses` |
| `payment_gateways` | principal | Pasarela configurada por la empresa | `provider` (culqi, niubiz, izipay, mercadopago), `name`, `mode` (test, production), `public_key`, `secret_key_ref`, `webhook_secret_ref`, `merchant_id`, `allowed_methods`, `settings`, `is_active`, `is_default`, `last_tested_at`, `last_test_status` (ok, failed) |
| `payment_transactions` | principal | Cobro o reembolso en la pasarela | `order_id` → `orders`, `payment_gateway_id` → `payment_gateways`, `provider` (culqi, niubiz, izipay, mercadopago), `external_id`, `provider_reference`, `kind` (charge, refund, chargeback), `status` (pending, succeeded, failed, refunded, cancelled), `amount`, `currency`, `method` (card, yape, plin, pagoefectivo, transfer, other), `card_brand`, `card_last4`, `idempotency_key`, `gateway_token_ref`, `cip_code`, `payload`, `payload_sha256`, `signature_verified`, `source` (webhook, api_response, reconciliation), `received_at`, `ip_hash` |
| `course_licenses` | principal | Cupos comprados por una empresa compradora | `order_item_id` → `order_items`, `course_id` → `courses`, `course_offer_id` → `course_offers`, `buyer_ruc`, `buyer_legal_name`, `buyer_contact_email`, `manager_user_id` → `users`, `license_code`, `seats_purchased`, `seats_used`, `access_days`, `expires_at`, `status` (active, exhausted, expired, voided) |
| `license_assignments` | principal | Asignación de un cupo a una persona | `course_license_id` → `course_licenses`, `external_learner_id` → `external_learners`, `assigned_by` → `users`, `assigned_at`, `enrollment_id` → `course_enrollments`, `status` (assigned, consumed, revoked), `revoked_at`, `revoke_reason` |
| `sales_documents` | principal | Comprobante electrónico emitido por la empresa vendedora | `order_id` → `orders`, `document_type` (receipt, invoice, credit_note, debit_note), `series`, `number`, `issue_date`, `related_document_id` → `sales_documents`, `note_reason_code`, `customer_document_type` (DNI, CE, RUC, PASSPORT, OTHER), `customer_document_number`, `customer_name`, `customer_address`, `currency`, `taxable_amount`, `igv_amount`, `total`, `lines`, `provider`, `provider_document_id`, `sunat_status` (pending, sent, accepted, observed, rejected, voided, …), `sunat_response_code`, `sunat_description`, `sent_at`, `accepted_at`, `hash_code`, `xml_file_id` → `files`, `cdr_file_id` → `files`, `pdf_file_id` → `files`, `status` (draft, issued, voided) |
| `external_learners` | principal | Participante externo (no trabajador de la empresa) | `user_id` → `users`, `document_type` (DNI, CE, PTP, PASSPORT, OTHER), `document_number`, `document_number_hash`, `document_last4`, `first_name`, `last_name`, `email`, `phone_e164`, `buyer_company_ruc`, `buyer_company_name`, `data_consent_at`, `consent_text_version`, `marketing_consent`, `marketing_consent_at`, `source` (purchase, manual, import, license), `status` (active, blocked, anonymized), `anonymized_at` |

Todas las tablas de empresa llevan las columnas estándar (`id` UUID v7, `company_id`, `created_at`, `updated_at`, `created_by`, `updated_by`, `deleted_at`) salvo las inalterables, y quedan bajo RLS por `app.company_id`.

Los nombres de columna de esta sección se generan desde `tools/db/modelo_main.txt` y `tools/db/modelo_medical.txt`: son los del esquema, no una redacción aparte. Tipos, valores por defecto, índices y restricciones completos en [`docs/04-modelo-de-datos.md`](../04-modelo-de-datos.md) y en `database/schema_main.sql`.

## 6. Pantallas

| ID | Pantalla | Propósito | Elementos principales |
|---|---|---|---|
| SCR-VTA-01 | Panel de ventas | Indicadores | Ventas del periodo, pedidos pagados, pendientes y reembolsados, ticket promedio, cupos vendidos y asignados, cursos más vendidos, cupones usados; montos en la moneda de la empresa |
| SCR-VTA-02 | Ofertas de cursos | Catálogo de venta | Lista de ofertas con curso, precio definido por la empresa, vigencia de venta, aforo y vendidos, estado; publicar, pausar, cerrar |
| SCR-VTA-03 | Ficha de oferta | Configuración | Curso del aula, texto público, temario, imagen, precio e impuesto incluido sí/no, aforo, acceso, cupos corporativos sí/no, mínimo de cupos, visibilidad, política de reembolso; vista previa pública |
| SCR-VTA-04 | Cupones | Descuentos | Código, tipo y valor, ofertas, vigencia, usos máximos y por comprador, usos realizados; activar o desactivar |
| SCR-VTA-05 | Pedidos | Gestión | Lista con número, comprador, canal, total, estado, comprobante; filtros; detalle con líneas, transacciones, matrículas o cupos generados y bitácora |
| SCR-VTA-06 | Registrar pago manual | Matrícula por pago fuera de la pasarela | Comprador, oferta, cantidad, medio (transferencia, depósito, efectivo), referencia y evidencia; genera pedido pagado, matrícula o cupos y comprobante |
| SCR-VTA-07 | Reembolsos | Devoluciones | Solicitudes con motivo, importe total o parcial, efecto en la matrícula y el certificado; confirmar reembolso en la pasarela o manual; nota de crédito |
| SCR-VTA-08 | Cupos corporativos | Licencias | Empresas compradoras con cupos comprados, asignados, disponibles, fecha límite de asignación; avance de sus asignados |
| SCR-VTA-09 | Participantes externos | Gestión | Lista con documento enmascarado, correo, tipo, cursos, consentimientos; bloquear; exportar para solicitud ARCO |
| SCR-VTA-10 | Pasarela de pagos | Integración | Elegir proveedor, entorno, llave pública, llave secreta y secreto del webhook guardados como referencia a secreto, URL del webhook, probar en entorno de pruebas, medios habilitados |
| SCR-VTA-11 | Comprobantes electrónicos | Facturación de la empresa vendedora | Series, proveedor, estado de envío y aceptación, reintentos, descarga PDF/XML; aviso «validar con contador» |
| SCR-VTA-12 | Catálogo público de cursos | Vitrina de la empresa (sin sesión) | Página con la marca de la empresa, cursos en venta con imagen, horas, precio definido por la empresa, certificado; búsqueda y filtros por categoría |
| SCR-VTA-13 | Recomendados en el catálogo público | Venta cruzada | Al iniciar sesión, bloque «Recomendados para ti» con los cursos recomendados al participante o a su empresa compradora; en la ficha del curso, «También te puede interesar» con los complementarios |
| SCR-VTA-14 | Campañas de recomendación | Envío a clientes | Elegir curso u oferta y audiencia (participantes que aprobaron un curso, empresas compradoras con cupos de un curso, perfil similar); vista previa del alcance excluyendo a quienes no tienen consentimiento o ya lo compraron; envío por correo o WhatsApp vía la recomendación manual de [AUL](M-AUL.md) |
| SCR-VTA-15 | Ficha pública del curso | Detalle y compra | Temario, capacitador, horas, modalidad, certificado verificable, precio, condiciones y política de reembolso; «Comprar» y «Comprar cupos para mi empresa» |
| SCR-VTA-16 | Carrito y pago | Checkout | Líneas, cupón, datos de comprobante (boleta o factura con RUC), aceptación de términos y aviso de privacidad, consentimiento de publicidad opcional; formulario de la pasarela embebido o página de la pasarela |
| SCR-VTA-17 | Resultado del pago | Confirmación | Pagado (acceso al curso), pendiente de confirmación o rechazado con opción de reintentar; nunca muestra datos de tarjeta |
| SCR-VTA-18 | Portal del participante externo | Inicio | Mis cursos con avance, Mis certificados, Mis pedidos y comprobantes, Mis datos y consentimientos |
| SCR-VTA-19 | Asignar cupos (representante de empresa compradora) | Gestión de licencias | Cupos disponibles, asignar por documento y correo o importar Excel, liberar un cupo no iniciado, avance y certificados de sus asignados |
| SCR-VTA-20 | Reportes de ventas | Exportación | Ventas por curso, periodo, canal, cupón y comprador; conciliación con la pasarela; comprobantes emitidos; Excel |

## 7. Flujos principales

```mermaid
flowchart TD
  A[Catálogo público de la empresa] --> B[Ficha del curso con precio definido por la empresa]
  B --> C[Carrito: cupón, datos de comprobante, términos]
  C --> D[Pedido pendiente de pago con reserva de aforo]
  D --> E[Formulario de la pasarela: tokeniza en el navegador]
  E --> F[Servidor crea el cargo con el token e idempotency_key]
  F --> G[Webhook firmado de la pasarela]
  G --> H{Firma válida y evento no procesado?}
  H -- No --> X[Se descarta y se registra]
  H -- Sí --> I{Pago confirmado?}
  I -- Sí --> J[Pedido pagado]
  J --> K{Tipo de línea}
  K -- Matrícula individual --> L[Matrícula automática en AUL]
  K -- Paquete de cupos --> M[Cupos para la empresa compradora]
  M --> N[Representante asigna cupos]
  N --> L
  J --> O[Comprobante electrónico]
  I -- No --> P[Pedido rechazado; puede reintentar]
  D -- Vence sin pago --> Q[Pedido vencido; libera aforo]
```

**Compra individual**
1. El visitante abre el catálogo público de la empresa, elige un curso y pulsa «Comprar».
2. Se registra o inicia sesión como participante externo (documento, nombres, correo), acepta el aviso de privacidad y los términos; el consentimiento de publicidad es opcional y separado.
3. Elige boleta o factura (con RUC), aplica un cupón y confirma; se crea el pedido `pending_payment` con el precio vigente y se reserva el aforo hasta `expires_at`.
4. El formulario de la pasarela captura la tarjeta o Yape y entrega un token; el servidor crea el cargo con ese token y una `idempotency_key` del pedido.
5. La confirmación definitiva llega por webhook firmado; al validarse, el pedido pasa a `paid`, se crea la matrícula en [AUL](M-AUL.md) y se emite el comprobante.

**Venta de cupos a una empresa**
1. Un representante de la empresa compradora compra N cupos de una oferta que los permite (factura con RUC).
2. Al pagarse, se crea `course_licenses` con la cantidad; el representante asigna cupos a sus trabajadores por documento y correo (cada uno queda como participante externo con `buyer_company_ruc`).
3. Cada asignación crea la matrícula; el representante ve el avance y los certificados de sus asignados.

**Matrícula manual (pago fuera de la pasarela)**
1. El administrador de ventas registra el pago (transferencia, depósito, efectivo) con referencia y evidencia.
2. Se crea un pedido `paid` con canal manual, la matrícula o los cupos y el comprobante; todo queda en `audit_logs`.

**Reembolso**
1. El administrador registra la solicitud con motivo e importe (total o parcial) según la política de la oferta.
2. Se ejecuta el reembolso en la pasarela (o se registra el reembolso manual); al confirmarse, se emite nota de crédito, la matrícula pasa a `cancelled` y, si había certificado, se anula en [CAP](M-CAP.md) con motivo «reembolso».

## 8. Reglas de negocio

- **RN-VTA-01.** El módulo viene desactivado por defecto; se activa por empresa ([SUS](M-SUS.md)) solo si el plan lo incluye y [AUL](M-AUL.md) está activo en esa empresa. Una empresa que capacita solo a su personal mantiene VTA desactivado y usa el aula sin pasarela.
- **RN-VTA-02.** Los precios de los cursos los define cada empresa en `course_offers.price`; no son precios de EscudoSST y no se relacionan con los planes de la suscripción.
- **RN-VTA-03.** Jamás se almacenan, registran en logs ni transmiten por el servidor datos de tarjeta (número, fecha de vencimiento, código de seguridad): la pasarela tokeniza en el navegador y EscudoSST guarda solo el token de un solo uso al crear el cargo y la referencia externa del cargo.
- **RN-VTA-04.** Las llaves secretas de la pasarela y el secreto del webhook se guardan como referencia a un secreto (`secret_key_ref`, `webhook_secret_ref`), nunca en claro; solo la llave pública se guarda como dato.
- **RN-VTA-05.** Las pasarelas se integran detrás de la interfaz `PaymentGateway` (crear cargo, consultar, reembolsar, verificar webhook); la elección entre Culqi, Niubiz, Izipay o Mercado Pago no cambia el módulo. Yape se cobra a través de la pasarela, no por integración directa.
- **RN-VTA-06.** El webhook es un endpoint público por empresa y pasarela que exige firma válida (HMAC o el mecanismo de la pasarela) con el secreto configurado; una firma inválida se rechaza, se registra y no cambia ningún estado.
- **RN-VTA-07.** El procesamiento del webhook es idempotente: un evento ya incluido en la restricción única por (pasarela, id externo) de `payment_transactions`, o que lleva a un estado igual o anterior al actual, se responde como recibido sin efectos; los eventos se aplican en orden de estado (un `paid` no retrocede a `pending`).
- **RN-VTA-08.** La creación del cargo usa una `idempotency_key` por pedido e intento; reintentar no genera un segundo cobro. El estado se confirma por webhook o por consulta a la pasarela, nunca solo por la redirección del navegador.
- **RN-VTA-09.** Un job de conciliación consulta a la pasarela los pedidos `pending_payment` sin webhook dentro de `vta_reconcile_after_minutes` y aplica el resultado con las mismas reglas de idempotencia.
- **RN-VTA-10.** El pedido guarda el precio unitario vigente al crearse; cambiar el precio de la oferta no altera pedidos existentes. El total = subtotal − descuentos + impuestos según el tratamiento configurado (validar con contador).
- **RN-VTA-11.** El cupón se valida en el servidor (vigencia, ofertas, cantidad mínima, usos totales y por comprador); su uso se cuenta solo cuando el pedido queda pagado.
- **RN-VTA-12.** El aforo (`seats_total`) se reserva al crear el pedido pendiente y se libera si vence (`expires_at` según `order_payment_ttl_minutes`) o se cancela; no se vende por encima del aforo.
- **RN-VTA-13.** Al quedar pagado el pedido se crea la matrícula en [AUL](M-AUL.md) (o los cupos) en la misma transacción lógica; si falla, el pedido queda `paid` con alerta y un reintento idempotente por `order_item_id`.
- **RN-VTA-14.** La matrícula manual exige medio, referencia y evidencia del pago; queda con canal manual en `audit_logs` y aparece separada en la conciliación.
- **RN-VTA-15.** Los cupos asignados no pueden superar `quantity`; un cupo se puede liberar y reasignar solo si el asignado no inició el curso; después de `assign_until` no se asignan cupos nuevos.
- **RN-VTA-16.** El representante de la empresa compradora solo ve a las personas a las que asignó cupos, su avance, nota y certificado; no ve a otros participantes de la empresa vendedora.
- **RN-VTA-17.** Los comprobantes electrónicos son de la empresa vendedora (su RUC y sus series), no de EscudoSST; se emiten detrás de la interfaz `ElectronicInvoiceProvider` con proveedor por definir; boleta o factura según los datos del comprador; nota de crédito en reembolsos. Montos e impuestos se validan con el contador de la empresa.
- **RN-VTA-18.** Un reembolso se ejecuta contra la transacción de cobro original; el total reembolsado no supera lo cobrado; al confirmarse se cancela la matrícula o se descuentan cupos no asignados según la política, y se anula el certificado si existía.
- **RN-VTA-19.** El participante externo acepta el aviso de privacidad de la empresa vendedora antes de comprar; el consentimiento de publicidad es separado, opcional y revocable; puede ejercer ARCO desde su portal.
- **RN-VTA-20.** Los participantes externos no son trabajadores: no aparecen en [TRB](M-TRB.md), en la matriz por cargo ni en los indicadores legales de SST de la empresa vendedora.
- **RN-VTA-21.** Desactivar VTA no borra datos: pedidos, comprobantes y participantes quedan en solo lectura; las matrículas pagadas siguen activas hasta su `access_until` y el catálogo público deja de mostrarse.
- **RN-VTA-22.** Las recomendaciones a participantes externos y a representantes de empresas compradoras se crean en `course_recommendations` de [AUL](M-AUL.md) con la oferta vinculada; una campaña es una recomendación manual masiva y cumple las mismas reglas: solo con `marketing_consent` vigente para correo o WhatsApp, límite de envíos, exclusión de quienes ya compraron o aprobaron el curso y nunca datos médicos.
- **RN-VTA-23.** Un pedido de un curso recomendado registra la conversión de la recomendación (clic o vista dentro del periodo de atribución); a una empresa compradora se le puede recomendar la recompra de cupos para recapacitar a sus asignados cuyos certificados vencen.
- **RN-VTA-24.** El catálogo público, la ficha y el checkout tienen límite de uso por IP y protección contra automatización; no exponen datos de participantes.

## 9. Estados y transiciones

| Entidad | Estados | Transiciones |
|---|---|---|
| orders | draft → pending_payment → paid → fulfilled; pending_payment → expired / cancelled / failed; failed → pending_payment (reintento); paid / fulfilled → partially_refunded → refunded | `fulfilled` cuando todas las líneas generaron matrícula o cupos; `expired` por `order_payment_ttl_minutes` |
| payment_transactions | created → pending → succeeded / failed; succeeded → refunded / partially_refunded (en el cobro, por transacciones de reembolso) | Solo avanzan; un evento que llevaría a un estado anterior se ignora |
| course_offers | draft → published ↔ paused → closed | `closed` al vencer `sale_ends_at` o agotarse el aforo |
| course_licenses | active → exhausted / expired; active → refunded | `exhausted` al asignar todos los cupos; `expired` al pasar `assign_until` |
| license_assignments | assigned → started → completed; assigned → released | `released` solo antes de iniciar el curso |
| sales_documents | pending → sent → accepted / rejected → voided | Según respuesta del proveedor; reintentos ante error de envío |

## 10. Notificaciones y alertas

| Evento | Destinatario | Canal | Anticipación / momento (parámetro) |
|---|---|---|---|
| Pedido pagado y acceso al curso | Comprador y participante | Correo | Al confirmarse el pago |
| Pago rechazado | Comprador | Correo | Al recibir el evento |
| Pedido por vencer sin pago | Comprador | Correo | `order_expiry_notice_minutes` antes de `expires_at` |
| Pago confirmado sin matrícula creada | Administrador de ventas | App, correo | Inmediato |
| Webhook con firma inválida reiterado | Administrador de cuenta | Correo | Al superar `webhook_invalid_signature_threshold` |
| Cupos comprados disponibles | Representante de la empresa compradora | Correo | Al pagarse |
| Cupo asignado | Persona asignada | Correo | Al asignar |
| Cupos sin asignar por vencer | Representante | Correo | `license_assign_notice_days` antes de `assign_until` |
| Comprobante rechazado por el proveedor | Administrador de ventas | App, correo | Al recibir el rechazo |
| Reembolso confirmado | Comprador | Correo | Al confirmarse |

Los envíos se hacen mediante el módulo [NOT](M-NOT.md); cada regla es configurable por empresa y respeta las preferencias del usuario.

## 11. Reportes y exportaciones

- Ventas por curso, periodo, canal (en línea, manual), cupón y comprador.
- Conciliación de pedidos pagados con transacciones de la pasarela y con comprobantes emitidos.
- Cupos vendidos, asignados y completados por empresa compradora.
- Reembolsos y notas de crédito del periodo.
- Conversión de recomendaciones y campañas en ventas (pedidos atribuidos por curso, campaña y empresa compradora).
- Exportación Excel; ninguna exportación incluye datos de tarjeta.

## 12. Integración con otros módulos

**Consume:**

- [AUL](M-AUL.md): cursos, matrículas, avance; [CAP](M-CAP.md): certificados; [SUS](M-SUS.md): activación del módulo por empresa; [TEN](M-TEN.md): datos de la empresa vendedora y marca; [USR](M-USR.md): cuentas de participantes externos.
- Pasarela de pagos (`PaymentGateway`) y proveedor de comprobantes (`ElectronicInvoiceProvider`), por definir.

**Produce:**

- Matrículas por compra y por cupo en [AUL](M-AUL.md); anulaciones de certificados por reembolso en [CAP](M-CAP.md); indicadores de ventas en [DSH](M-DSH.md).

## 13. Criterios de aceptación clave

1. **Dado** una empresa con VTA desactivado, **cuando** se abre la URL de su catálogo público, **entonces** responde «no disponible» y no muestra cursos.
2. **Dado** un pedido pendiente, **cuando** llega el webhook de pago confirmado con firma válida, **entonces** el pedido pasa a pagado, se crea una matrícula y se emite el comprobante.
3. **Dado** el mismo evento de pago, **cuando** llega tres veces, **entonces** el pedido tiene una sola matrícula, un solo comprobante y una sola transacción exitosa.
4. **Dado** un webhook con firma inválida, **cuando** se recibe, **entonces** se rechaza, se registra y el pedido no cambia de estado.
5. **Dado** un comprador que vuelve del formulario de pago a la página de resultado, **cuando** aún no llega el webhook, **entonces** ve «pendiente de confirmación» y no se crea matrícula hasta confirmar.
6. **Dado** una oferta con aforo 30 y 30 cupos reservados o vendidos, **cuando** un nuevo comprador intenta pagar, **entonces** no puede crear el pedido y ve «sin cupos».
7. **Dado** un cupón con un uso máximo por comprador ya usado, **cuando** el mismo comprador lo aplica, **entonces** se rechaza.
8. **Dado** una empresa compradora con 10 cupos, **cuando** su representante intenta asignar el cupo 11, **entonces** se rechaza.
9. **Dado** un cupo asignado a una persona que ya inició el curso, **cuando** el representante intenta liberarlo, **entonces** se rechaza.
10. **Dado** un reembolso total confirmado, **cuando** se procesa, **entonces** se emite nota de crédito, la matrícula queda cancelada y el certificado, si existía, queda anulado.
11. **Dado** una campaña de un curso complementario, **cuando** se envía a quienes aprobaron el curso base, **entonces** se excluyen quienes no tienen consentimiento de publicidad y quienes ya compraron el complementario.
12. **Dado** la base de datos y los logs, **cuando** se revisan después de un pago con tarjeta, **entonces** no contienen número, vencimiento ni código de seguridad de la tarjeta.
13. **Dado** un pago por transferencia, **cuando** el administrador lo registra con evidencia, **entonces** se crea un pedido pagado de canal manual con su matrícula y queda en la bitácora.

## 14. Fuera de alcance y preguntas abiertas

**Fuera de alcance:**

- Pasarela propia o almacenamiento de tarjetas para cobros recurrentes.
- Suscripciones o membresías de cursos con cobro periódico.
- Marketplace de cursos entre empresas de EscudoSST (cada empresa vende solo sus cursos en su catálogo).
- Cobro de la suscripción de EscudoSST (se gestiona en [SUS](M-SUS.md)).

**Preguntas abiertas:**

- ¿Qué pasarela se integra primero: Culqi, Niubiz, Izipay o Mercado Pago? (decisión abierta).
- ¿Qué proveedor de comprobantes electrónicos se integra? Validar con contador el tratamiento del IGV de los cursos.
- ¿La empresa que vende cursos a consumidores debe ofrecer un Libro de Reclamaciones virtual dentro de su catálogo? Validar con abogado. Es distinto del Libro de Reclamaciones de EscudoSST como proveedor, que vive en [WEB](M-WEB.md); si se decide ofrecerlo, podría reutilizar su diseño con tablas propias por empresa.
- ¿Se aceptarán compras de menores de edad? Validar con abogado y oficial de datos personales.
