// Textos largos con formato (barra tipo Word): solo pasa HTML seguro, igual que en el servidor.
import { describe, expect, it } from "vitest";
import { diffLines } from "@/lib/diff";
import { htmlToText, safeStyle, sanitizeHtml, toSafeHtml, stripActiveHtml } from "@/lib/richText";

describe("limpieza del texto con formato", () => {
  it("quita scripts, eventos y enlaces javascript:", () => {
    const out = sanitizeHtml('<p onclick="x()">Hola<script>alert(1)</script> <a href="javascript:alert(1)">mal</a> <a href="https://ley.pe" target="_blank">bien</a></p>');
    expect(out).not.toMatch(/script|onclick|javascript:/i);
    expect(out).toContain('href="https://ley.pe"');
    expect(out).toContain('rel="noopener noreferrer nofollow"');
  });

  it("deja solo color y fondo válidos en el estilo y las clases del editor", () => {
    expect(safeStyle("color: #ff0000; position: fixed; background-color: rgb(1, 2, 3)")).toBe("color: #ff0000; background-color: rgb(1, 2, 3)");
    expect(safeStyle("color: url(x)")).toBe("");
    expect(sanitizeHtml('<p class="ql-align-center otra">x</p>')).toBe('<p class="ql-align-center">x</p>');
  });

  it("una etiqueta no permitida se quita pero su texto queda", () => {
    expect(sanitizeHtml("<div><strong>Uno</strong> dos</div>")).toBe("<strong>Uno</strong> dos");
  });

  it("texto simple se escapa y se vuelve párrafos; texto visible para contar caracteres", () => {
    expect(toSafeHtml("a < b")).toContain("a &lt; b");
    expect(htmlToText("<p>Uno</p><ul><li>dos</li></ul>")).toContain("Uno");
    expect(htmlToText("<p>Uno</p><ul><li>dos</li></ul>")).toContain("- dos");
    expect(htmlToText(null)).toBe("");
  });
});

describe("comparación de versiones de una política", () => {
  it("marca las líneas iguales, quitadas y agregadas", () => {
    expect(diffLines("a\nb\nc", "a\nx\nc")).toEqual([
      { type: "same", text: "a" },
      { type: "removed", text: "b" },
      { type: "added", text: "x" },
      { type: "same", text: "c" },
    ]);
  });
});

describe("stripActiveHtml (texto legal armado en el servidor)", () => {
  it("quita elementos activos, atributos on* y enlaces javascript:", () => {
    const out = stripActiveHtml('<p onclick="x()">Hola</p><svg onload=alert(1)><circle/></svg><script>alert(1)</script><a href="javascript:alert(1)">a</a><img src=x onerror=alert(1)>');
    expect(out).not.toMatch(/<svg|<script|onload|onerror|onclick|javascript:/i);
    expect(out).toContain("<p>Hola</p>");
  });
});
