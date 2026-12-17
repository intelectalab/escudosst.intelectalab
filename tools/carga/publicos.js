// Carga en endpoints públicos (docs/12 §7) con k6. Criterio: ningún 5xx, los límites de uso actúan (429) y el resto del
// sistema sigue respondiendo. No crea datos reales: usa tokens y códigos inventados, firmas inválidas y formularios que la
// defensa anti-robots rechaza. Los umbrales de tiempo son de partida (los fija el área de desarrollo).
//
//   bash tools/carga/correr.sh                      contra la API local (http://localhost:8000)
//   BASE=https://staging.ejemplo.pe bash tools/carga/correr.sh   contra un entorno de pruebas (nunca producción sin aviso)
//   VUS=40 DURACION=2m bash tools/carga/correr.sh   más intensidad; P95_MS=… cambia el umbral de tiempo (1500 ms)
// La API local de desarrollo usa el servidor integrado de PHP (una petición a la vez): ahí solo vale el criterio de 5xx y
// límites; los tiempos se miden en un entorno como el de producción (php-fpm detrás de nginx).
import http from "k6/http";
import { check, sleep } from "k6";
import { Counter, Rate } from "k6/metrics";

const BASE = (__ENV.BASE || "http://localhost:8000").replace(/\/$/, "") + "/api/v1";
const VUS = Number(__ENV.VUS || 10);
const DUR = __ENV.DURACION || "45s";

const P95 = Number(__ENV.P95_MS || 1500);

const err5xx = new Rate("errores_5xx");
const sinRespuesta = new Rate("sin_respuesta");
const limitados = new Counter("respuestas_429");

export const options = {
  scenarios: {
    // Portería al inicio de turno: muchos QR de fotocheck seguidos desde la misma IP.
    fotocheck: { executor: "constant-vus", vus: VUS, duration: DUR, exec: "fotocheck" },
    // Enumeración de códigos de certificado: debe frenarse con 429.
    certificados: { executor: "constant-vus", vus: Math.max(2, VUS / 2), duration: DUR, exec: "certificados" },
    // Picos de visitas al sitio público (precios, módulos, catálogo de cursos).
    sitio: { executor: "ramping-vus", startVUs: 1, stages: [{ duration: "10s", target: VUS }, { duration: DUR, target: VUS }, { duration: "5s", target: 0 }], exec: "sitio" },
    // Reportes por QR en ráfaga y con abuso: el punto inexistente y el exceso no deben dar 5xx.
    reportes: { executor: "constant-arrival-rate", rate: 20, timeUnit: "1s", duration: DUR, preAllocatedVUs: VUS, exec: "reportes" },
    // Avisos de la pasarela de pagos y de WhatsApp repetidos y con firma inválida: se rechazan sin 5xx.
    avisos: { executor: "constant-arrival-rate", rate: 15, timeUnit: "1s", duration: DUR, preAllocatedVUs: VUS, exec: "avisos" },
  },
  thresholds: {
    errores_5xx: ["rate==0"],
    sin_respuesta: ["rate<0.01"],
    "http_req_duration{escenario:sitio}": [`p(95)<${P95}`],
    "http_req_duration{escenario:fotocheck}": [`p(95)<${P95}`],
    respuestas_429: ["count>0"],
  },
};

const al = (n) => Array.from({ length: n }, () => "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"[Math.floor(Math.random() * 32)]).join("");
const uuid = () => "xxxxxxxx-xxxx-7xxx-8xxx-xxxxxxxxxxxx".replace(/x/g, () => Math.floor(Math.random() * 16).toString(16));

function mide(res, escenario, esperados) {
  err5xx.add(res.status >= 500);
  sinRespuesta.add(res.status === 0);
  if (res.status === 429) limitados.add(1);
  if (!check(res, { [`${escenario}: ${esperados.join("/")}`]: (r) => esperados.includes(r.status) })) {
    console.warn(`Respuesta inesperada en ${escenario}: ${res.status} ${res.request.url}`);
  }
}

export function fotocheck() {
  const r = http.get(`${BASE}/public/verify/credential/${al(16)}`, { tags: { escenario: "fotocheck" } });
  mide(r, "fotocheck", [200, 429]);
  if (r.status === 200) check(r, { "fotocheck inexistente = no habilitado (no se puede enumerar)": (x) => x.json("data.result") === "not_enabled" });
  sleep(0.2);
}

export function certificados() {
  mide(http.get(`${BASE}/public/verify/certificate/CERT-${al(8)}`, { tags: { escenario: "certificados" } }), "certificados", [200, 404, 429]);
  sleep(0.1);
}

export function sitio() {
  const rutas = ["/public/site", "/public/pricing", "/public/modules", "/public/home", "/public/blog-posts", "/public/resources"];
  const r = http.get(BASE + rutas[Math.floor(Math.random() * rutas.length)], { tags: { escenario: "sitio" } });
  mide(r, "sitio", [200, 404, 429]);
  sleep(1);
}

// 201 = la defensa anti-robots (PublicFormShield) responde «recibido» sin guardar nada, para no enseñarle al robot a esquivarla.
export function reportes() {
  const url = `${BASE}/public/report/${uuid()}/${al(24)}`;
  const body = JSON.stringify({ description: "Prueba de carga: no es un reporte real", kind: "condition" });
  mide(http.post(url, body, { headers: { "Content-Type": "application/json", Accept: "application/json" }, tags: { escenario: "reportes" } }),
    "reportes", [201, 403, 404, 410, 419, 422, 429]);
}

export function avisos() {
  const evento = JSON.stringify({ id: "evt_carga_repetido", type: "payment.succeeded", data: { order: "PED-2026-00001" } });
  const h = { "Content-Type": "application/json", Accept: "application/json", "X-Signature": "firma-invalida", "X-Hub-Signature-256": "sha256=00" };
  // Mismo evento repetido (reintento de la pasarela): debe rechazarse por firma o tratarse una sola vez, nunca 5xx.
  mide(http.post(`${BASE}/webhooks/payments/${uuid()}`, evento, { headers: h, tags: { escenario: "avisos" } }), "pagos", [200, 202, 400, 401, 403, 404, 422, 429]);
  mide(http.post(`${BASE}/webhooks/whatsapp`, JSON.stringify({ entry: [] }), { headers: h, tags: { escenario: "avisos" } }), "whatsapp", [200, 202, 400, 401, 403, 404, 422, 429]);
}

export function handleSummary(data) {
  const m = data.metrics;
  const v = (k, f) => (m[k] && m[k].values ? m[k].values[f] : 0);
  const lineas = [
    "",
    "Carga en endpoints públicos (docs/12 §7)",
    `  Peticiones: ${v("http_reqs", "count")}  ·  respuestas 5xx: ${(v("errores_5xx", "rate") * 100).toFixed(2)} %  ·  sin respuesta: ${(v("sin_respuesta", "rate") * 100).toFixed(2)} %  ·  límites (429): ${v("respuestas_429", "count")}`,
    `  Respuestas con el código esperado: ${(v("checks", "rate") * 100).toFixed(1)} %`,
    `  Tiempo p95: ${v("http_req_duration", "p(95)").toFixed(0)} ms (mediana ${v("http_req_duration", "med").toFixed(0)} ms)`,
    `  Resultado: ${Object.values(data.metrics).every((x) => !x.thresholds || Object.values(x.thresholds).every((t) => t.ok)) ? "sin 5xx, límites activos y tiempos dentro de lo esperado" : "REVISAR: algún criterio no se cumplió"}`,
    "",
  ];
  return { stdout: lineas.join("\n") };
}
