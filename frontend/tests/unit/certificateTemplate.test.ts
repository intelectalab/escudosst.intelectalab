import { describe, expect, it } from "vitest";
import { CERT_VARIABLES, fillTemplate, type CertData } from "@/components/records/CertificateView";
import { CERTIFICATE_TEMPLATE_HTML } from "@/lib/certificateTemplate";

const c = { certificate_code: "CERT-1", holder_name: "Ana <b>", holder_document_masked: "****1", course_title: "Altura", hours: 8, score: 17, issued_on: "2026-12-23", expires_on: null, verify_url: "https://x" } as CertData;

describe("plantilla de certificado", () => {
  it("el texto base se llena completo y escapa los datos", () => {
    const out = fillTemplate(CERTIFICATE_TEMPLATE_HTML, c);
    expect(out).not.toContain("{{");
    expect(out).toContain("Ana &lt;b&gt;");
    expect(out).toContain("23/12/2026");
  });
  it("acepta los nombres en español y los antiguos", () => {
    for (const [k] of CERT_VARIABLES) expect(fillTemplate(`<p>{{${k}}}</p>`, c)).not.toContain("{{");
    expect(fillTemplate("<p>{{nombre}}</p>", c)).toBe(fillTemplate("<p>{{holder_name}}</p>", c));
    expect(fillTemplate("<p>{{otra}}</p>", c)).toContain("{{otra}}");
  });
});
