// Cola de la app sin señal (docs/16): lo guardado en el equipo va cifrado con la llave de la sesión y el PIN de la persona
// (§8); el PIN se vuelve a pedir tras los minutos sin uso y cuenta los intentos fallidos.
import { afterAll, beforeAll, describe, expect, it, vi } from "vitest";

vi.mock("@/lib/api", () => {
  class ApiError extends Error {
    constructor(public status: number, public code: string, public title: string, public detail?: string) {
      super(title);
    }
  }
  return { ApiError, api: vi.fn(() => Promise.reject(new ApiError(0, "network_error", "Sin conexión"))) };
});

import { api } from "@/lib/api";
import {
  captureBlockedDays, checkIdleLock, enqueue, listOutbox, pinProblem, preparePackage, pullChanges, readPackage, setOfflineContext, subscribePin, submitPin, uuidv7,
  type PinRequest,
} from "@/lib/offline";

const PIN = "482913";
const requests: PinRequest[] = [];
const answers: string[] = [];

beforeAll(() => {
  const material = btoa(String.fromCharCode(...crypto.getRandomValues(new Uint8Array(32))));
  sessionStorage.setItem("escudo.off_key.escudo_u1_c1", JSON.stringify({ m: material, v: 1 }));
  // La «pantalla del PIN» de la prueba: contesta cada pedido con el siguiente PIN de la lista.
  subscribePin((r) => {
    if (!r) return;
    requests.push(r);
    const next = answers.shift();
    if (next) queueMicrotask(() => submitPin(next));
  });
});

afterAll(() => vi.restoreAllMocks());

function rawOutbox(): Promise<{ data: ArrayBuffer }[]> {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open("escudo_u1_c1");
    req.onsuccess = () => {
      const g = req.result.transaction("outbox", "readonly").objectStore("outbox").getAll();
      g.onsuccess = () => { req.result.close(); resolve(g.result as { data: ArrayBuffer }[]); };
      g.onerror = () => reject(g.error);
    };
    req.onerror = () => reject(req.error);
  });
}

describe("PIN de la app sin señal", () => {
  it("6 números, sin repetidos ni seguidos", () => {
    expect(pinProblem("12345")).toBe("El PIN tiene 6 números.");
    expect(pinProblem("12a456")).toBe("El PIN tiene 6 números.");
    expect(pinProblem("111111")).toMatch(/repetidos ni seguidos/);
    expect(pinProblem("123456")).toMatch(/repetidos ni seguidos/);
    expect(pinProblem("654321")).toMatch(/repetidos ni seguidos/);
    expect(pinProblem(PIN)).toBeNull();
  });
});

describe("entrar al sistema con internet", () => {
  const cambios = { data: { changes: [{ entity: "sites", id: "s1", op: "upsert", ts: "2026-12-28T10:00:00Z", data: { id: "s1", name: "Planta" } }], next_since: "m1", has_more: false } };

  it("sin PIN en el equipo no descarga listas ni pide crear uno; con el PIN creado sí las trae", async () => {
    sessionStorage.setItem("escudo.off_key.escudo_u2_c1", sessionStorage.getItem("escudo.off_key.escudo_u1_c1")!);
    setOfflineContext({ userId: "u2", companyId: "c1", enabled: true });
    vi.mocked(api).mockClear();
    requests.length = 0;
    expect(await pullChanges()).toBe(0);
    expect(api).not.toHaveBeenCalled();
    expect(requests).toEqual([]);

    answers.push(PIN);
    await enqueue({ entity: "substandard_reports", payload: { description: "Piso mojado" } });
    expect(requests.map((r) => r.mode)).toEqual(["create"]);
    vi.mocked(api).mockResolvedValueOnce(cambios);
    expect(await pullChanges()).toBe(1);
    expect(requests).toHaveLength(1);
    requests.length = 0;
  });
});

describe("preparar el equipo", () => {
  it("pide el PIN antes de descargar, y las listas quedan en el orden del servidor", async () => {
    sessionStorage.setItem("escudo.off_key.escudo_u3_c1", sessionStorage.getItem("escudo.off_key.escudo_u1_c1")!);
    setOfflineContext({ userId: "u3", companyId: "c1", enabled: true });
    const a = { id: "e1", name: "Arnés" }, b = { id: "e2", name: "Botas" };
    const up = (d: typeof a) => ({ entity: "ppe_items", id: d.id, op: "upsert", ts: "2026-12-28T10:00:00Z", data: d });
    requests.length = 0;
    answers.push(PIN);
    // La primera descarga trae todo en el orden en que se modificó (Botas antes que Arnés); las siguientes, nada nuevo.
    let first = true;
    vi.mocked(api).mockImplementation(async (path: string) => {
      if (path.startsWith("/sync/package")) return { data: { ppe_items: [a, b] }, meta: { size_bytes: 1, counts: {}, scoped: false } };
      const changes = first ? [up(b), up(a)] : [];
      first = false;
      return { data: { changes, next_since: "m1", has_more: false } };
    });
    await preparePackage();
    await pullChanges();
    expect(requests.map((r) => r.mode)).toEqual(["create"]);
    expect((await readPackage<{ ppe_items: { name: string }[] }>())?.ppe_items.map((x) => x.name)).toEqual(["Arnés", "Botas"]);
    vi.mocked(api).mockImplementation(() => Promise.reject(new Error("Sin conexión")));
    requests.length = 0;
  });
});

describe("cola cifrada", () => {
  it("la primera vez pide crear el PIN, guarda el registro y en el equipo no queda nada legible", async () => {
    answers.push(PIN);
    setOfflineContext({ userId: "u1", companyId: "c1", enabled: true });
    const op = await enqueue({ entity: "substandard_reports", payload: { description: "Extintor sin carga en almacén" } });
    expect(requests[0]?.mode).toBe("create");
    expect(op.entity_id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);

    const queued = await listOutbox();
    expect(queued.map((o) => o.payload.description)).toContain("Extintor sin carga en almacén");

    const raw = await rawOutbox();
    expect(raw.length).toBeGreaterThan(0);
    for (const r of raw) expect(new TextDecoder().decode(r.data)).not.toContain("Extintor");
  });

  it("tras los minutos sin uso pide el PIN; uno equivocado avisa los intentos que quedan y el correcto abre", async () => {
    localStorage.setItem("escudo.offline_pin_lock_minutes", "1");
    const now = Date.now();
    vi.spyOn(Date, "now").mockReturnValue(now + 2 * 60_000);
    checkIdleLock();
    requests.length = 0;
    answers.push("909192", PIN);
    const queued = await listOutbox();
    expect(requests.map((r) => r.mode)).toEqual(["unlock", "unlock"]);
    expect(requests[0].error).toBeUndefined();
    expect(requests[1].error).toBe("PIN incorrecto. Te quedan 4 intentos.");
    expect(queued).toHaveLength(1);
    expect(localStorage.getItem("escudo.off_pin_fails.escudo_u1_c1")).toBeNull();
  });
});

describe("días sin sincronizar (RN-OFF-07)", () => {
  it("bloquea nuevas capturas pasados los días que fija la empresa", () => {
    localStorage.setItem("escudo.offline_max_days", "7");
    localStorage.removeItem("escudo.last_sync");
    const hace = (d: number) => new Date(Date.now() - d * 86_400_000).toISOString();
    expect(captureBlockedDays([])).toBeNull();
    expect(captureBlockedDays([{ created_at_device: hace(2) }])).toBeNull();
    expect(captureBlockedDays([{ created_at_device: hace(9) }, { created_at_device: hace(1) }])).toBe(9);
  });

  it("cada registro tiene su id desde el equipo (UUID v7, distinto cada vez)", () => {
    const a = uuidv7();
    expect(a).not.toBe(uuidv7());
    expect(a[14]).toBe("7");
  });
});
