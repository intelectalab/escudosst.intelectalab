"use client";

import { useCallback, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";

type Comment = {
  id: string;
  body: string;
  author_name: string;
  author_role: string;
  created_at: string;
  mine: boolean;
};

const fmtDateTime = (iso: string) => {
  try {
    return new Date(iso).toLocaleString("es-PE", { dateStyle: "short", timeStyle: "short" });
  } catch {
    return iso.slice(0, 16).replace("T", " ");
  }
};

/** Caja de comentarios/observaciones del Comité SST sobre una versión de la Política SST (M-POL Punto 2). */
export function PolicyCommentsPanel({
  policyId,
  status,
  canComment,
  compact = false,
  onAdded,
}: {
  policyId: string;
  status: string;
  canComment?: boolean;
  compact?: boolean;
  onAdded?: () => void;
}) {
  const [items, setItems] = useState<Comment[]>([]);
  const [loading, setLoading] = useState(true);
  const [body, setBody] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const openForComments = ["draft", "in_review", "review_required"].includes(status);

  const load = useCallback(() => {
    setLoading(true);
    api<{ data: Comment[] }>(`/pol/policies/${policyId}/comments`, { withCompany: true })
      .then((r) => setItems(r.data))
      .catch(() => setItems([]))
      .finally(() => setLoading(false));
  }, [policyId]);

  useEffect(() => { void load(); }, [load]);

  async function submit() {
    if (body.trim().length < 2) {
      setError("Escribe una observación antes de enviarla.");
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const r = await api<{ data: Comment }>(`/pol/policies/${policyId}/comments`, {
        method: "POST",
        withCompany: true,
        body: { body: body.trim() },
      });
      setItems((prev) => [...prev, r.data]);
      setBody("");
      onAdded?.();
    } catch (e) {
      const err = e as ApiError;
      setError(err.errors ? Object.values(err.errors).flat()[0] : (err.detail ?? err.title));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className={`rounded-xl border border-line bg-bg/60 ${compact ? "p-3" : "p-4"} space-y-3`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm font-semibold">Observaciones del Comité SST ({items.length})</p>
        {!openForComments && <span className="text-xs text-muted">Cerrado para nuevos comentarios</span>}
      </div>

      {loading ? (
        <p className="text-xs text-muted">Cargando observaciones…</p>
      ) : items.length === 0 ? (
        <p className="text-xs text-muted">
          {openForComments
            ? "Aún no hay observaciones registradas. El Comité SST puede dejar sus comentarios antes de la aprobación."
            : "Esta versión no registró observaciones previas."}
        </p>
      ) : (
        <ul className="space-y-2">
          {items.map((c) => (
            <li key={c.id} className="rounded-lg border border-line bg-surface px-3 py-2 text-sm">
              <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
                <span><b className="text-ink">{c.author_name}</b> · {c.author_role}</span>
                <span>{fmtDateTime(c.created_at)}</span>
              </div>
              <p className="mt-1 whitespace-pre-line text-sm">{c.body}</p>
            </li>
          ))}
        </ul>
      )}

      {openForComments && canComment !== false && (
        <div className="space-y-2 pt-1">
          <textarea
            className="input min-h-[4.5rem] py-2 text-sm"
            placeholder="Escribe aquí una observación o sugerencia del Comité SST sobre esta política…"
            value={body}
            onChange={(e) => setBody(e.target.value)}
            maxLength={2000}
            aria-label="Observación del Comité SST"
          />
          {error && <p role="alert" className="text-xs text-bad">{error}</p>}
          <div className="flex justify-end">
            <Button size="sm" variant="primary" loading={busy} onClick={submit}>
              Registrar observación
            </Button>
          </div>
        </div>
      )}
    </section>
  );
}
