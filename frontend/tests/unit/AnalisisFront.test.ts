// Análisis externo (21/12): enlaces con datos solo http/https o rutas del sitio; archivos abiertos como página sin HTML
// ni SVG activos; valores del certificado escapados en plantillas HTML; fallos pasajeros al subir fotos no las borran.
import { describe, expect, it, vi } from "vitest";

vi.mock("@/lib/api", () => {
  class ApiError extends Error {
    constructor(public status: number, public code: string, public title: string, public detail?: string) {
      super(title);
    }
  }
  return { ApiError, api: vi.fn(), API_URL: "" };
});

import { ApiError } from "@/lib/api";
import { inertBlob, safeHttpUrl, safeSitePath } from "@/lib/safeUrl";
import { fillTemplate, type CertData } from "@/components/records/CertificateView";
import { isTransientUploadError } from "@/lib/offline";

describe("enlaces armados con datos", () => {
  it("solo http y https", () => {
    expect(safeHttpUrl("https://www.gob.pe/norma")).toBe("https://www.gob.pe/norma");
    expect(safeHttpUrl("http://empresa.pe")).toBe("http://empresa.pe/");
    for (const bad of ["javascript:alert(1)", " JaVaScRiPt:alert(1)", "data:text/html,<script>x</script>", "vbscript:x", "//otro.com", "/ruta", "", null, undefined]) {
      expect(safeHttpUrl(bad as string)).toBeUndefined();
    }
  });
  it("rutas del mismo sitio", () => {
    expect(safeSitePath("/precios?x=1")).toBe("/precios?x=1");
    for (const bad of ["javascript:alert(1)", "//otro.com", "/\\otro.com", "https://otro.com", "precios", "/a\nb"]) {
      expect(safeSitePath(bad)).toBeUndefined();
    }
  });
});

describe("archivos abiertos como página", () => {
  it("HTML o SVG se entregan como descarga; PDF e imágenes se muestran", () => {
    expect(inertBlob(new Blob(["<script>x</script>"], { type: "text/html" })).type).toBe("application/octet-stream");
    expect(inertBlob(new Blob(["<svg onload=x>"], { type: "image/svg+xml" })).type).toBe("application/octet-stream");
    expect(inertBlob(new Blob(["%PDF"], { type: "application/pdf" })).type).toBe("application/pdf");
    expect(inertBlob(new Blob(["x"], { type: "image/png" })).type).toBe("image/png");
  });
  it("con el tipo guardado del archivo (PDF) se fuerza ese tipo aunque el servidor responda HTML", () => {
    expect(inertBlob(new Blob(["<script>x</script>"], { type: "text/html" }), "application/pdf").type).toBe("application/pdf");
    expect(inertBlob(new Blob(["<svg>"], { type: "image/svg+xml" }), "image/svg+xml").type).toBe("application/octet-stream");
  });
});

describe("certificado con plantilla HTML", () => {
  const c = {
    certificate_code: "C-1", holder_name: '<img src=x onerror="alert(1)">', holder_document_masked: null, course_title: "Trabajo en altura & rescate",
    hours: 8, score: null, issued_on: "2026-12-01", expires_on: null, status: "valid", instructor: null,
    company: { name: "E", legal_name: "E", ruc: "20000000001" }, verify_url: "https://escudosst.com/verificar/x", signature: null, signer_name: null,
  } as CertData;
  it("los valores se escapan en una plantilla HTML", () => {
    const out = fillTemplate("<p>Otorgado a {{holder_name}} por {{ course_title }}</p>", c);
    expect(out).not.toContain("<img");
    expect(out).toContain("&lt;img src=x onerror=&quot;alert(1)&quot;&gt;");
    expect(out).toContain("Trabajo en altura &amp; rescate");
  });
  it("en texto simple se dejan tal cual (se pinta como texto)", () => {
    expect(fillTemplate("Otorgado a {{holder_name}}", c)).toBe(`Otorgado a ${c.holder_name}`);
  });
});

describe("subida de fotos guardadas sin señal", () => {
  it("sin señal, sesión vencida, límite de pedidos o error del servidor: la foto se queda para reintentar", () => {
    expect(isTransientUploadError(new TypeError("Failed to fetch"))).toBe(true);
    for (const s of [0, 401, 408, 429, 500, 502, 503]) expect(isTransientUploadError(new ApiError(s, "e", "e"))).toBe(true);
  });
  it("rechazo definitivo del archivo (tipo, tamaño, datos)", () => {
    for (const s of [400, 403, 413, 415, 422]) expect(isTransientUploadError(new ApiError(s, "e", "e"))).toBe(false);
  });
});
