"use client";

// Revisar evidencias del diagnóstico (LBA/EvidenceReviewController): el sistema comprueba el tipo y el peso del archivo, no
// su contenido. Aquí una persona abre cada archivo y lo da por conforme o lo observa. Sin eso, no se aprueba.

import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Chip } from "@/components/ui/Display";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { FileViewer } from "./CtrShared";
import { errorText } from "./Wizard";

type Ev = {
  id: string; item_code: string; lineament_name: string | null; question: string; evidence_notes: string | null; file_id: string; file_name: string | null; file_mime: string | null;
  status: "pending" | "accepted" | "observed"; review_notes: string | null; reviewed_at: string | null; uploaded_by_name: string | null; reviewed_by_name: string | null; mine: boolean; self_reviewed: boolean;
};
const ST: Record<Ev["status"], [string, "amber" | "ok" | "bad"]> = { pending: ["Por revisar", "amber"], accepted: ["Conforme", "ok"], observed: ["Observada", "bad"] };

export function LbaEvidence({ assessmentId, canReview: open_, onChanged }: { assessmentId: string; canReview: boolean; onChanged?: () => void }) {
  const [rows, setRows] = useState<Ev[] | null>(null);
  // Revisa quien aprueba el diagnóstico (comité, supervisor, Jefe SST o administrador), y no quien subió el archivo si hay otra persona.
  const [who, setWho] = useState<{ can: boolean; others: string[] }>({ can: false, others: [] });
  const [open, setOpen] = useState(false);
  const [sel, setSel] = useState<string | null>(null);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const load = useCallback(() => api<{ data: Ev[]; can_review: boolean; others: string[] }>(`/lba/assessments/${assessmentId}/evidence`, { withCompany: true }).then((r) => { setRows(r.data); setWho({ can: r.can_review, others: r.others }); return r.data; }).catch(() => { setRows([]); return [] as Ev[]; }), [assessmentId]);
  useEffect(() => { void load(); }, [load]);

  if (!rows || rows.length === 0) return null;
  const canReview = open_ && who.can;
  const names = who.others.join(", ");
  const mineLeft = rows.some((r) => r.mine && r.status !== "accepted");
  const left = rows.filter((r) => r.status !== "accepted").length;
  const cur = rows.find((r) => r.id === sel) ?? null;
  const pick = (id: string | null) => { setSel(id); setNotes(""); setError(null); };
  const decide = async (decision: "accepted" | "observed") => {
    if (!cur) return;
    if (decision === "observed" && notes.trim().length < 5) return setError("Falta escribir qué se debe corregir.");
    setBusy(true);
    setError(null);
    try {
      await api(`/lba/items/${cur.id}/evidence-review`, { method: "POST", withCompany: true, body: { decision, notes: notes.trim() || null } });
      const fresh = await load();
      const i = fresh.findIndex((r) => r.id === cur.id);
      pick([...fresh.slice(i + 1), ...fresh.slice(0, i)].find((r) => r.status === "pending")?.id ?? null);
      onChanged?.();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className={`flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3 text-sm ${left ? "bg-amber-soft/60" : "bg-ok-soft"}`}>
      <span className="min-w-0 flex-1">
        <b className="block">{left ? `${left} de ${rows.length} evidencia${rows.length === 1 ? "" : "s"} por dar conforme` : "Todas las evidencias están conformes"}</b>
        {left > 0 && <span className="text-xs text-muted">
          Antes de aprobar, una persona abre cada archivo y confirma que es el correcto. Lo hace quien aprueba el diagnóstico: el comité o el supervisor SST, el Jefe SST o el administrador.
          {" "}{mineLeft && (names ? <b>Los archivos que subiste tú los revisa otra persona: {names}.</b> : <b>Hoy nadie más en tu empresa puede hacerlo: podrás revisar los tuyos escribiendo el motivo.</b>)}
        </span>}
      </span>
      <Button size="sm" variant={left && canReview ? "primary" : "secondary"} icon="eye" onClick={() => { setOpen(true); pick(rows.find((r) => r.status === "pending")?.id ?? null); }}>
        {left && canReview ? "Revisar evidencias" : "Ver evidencias"}
      </Button>
      {open && (
        <Modal title={cur ? `Evidencia ${rows.indexOf(cur) + 1} de ${rows.length}` : "Evidencias del diagnóstico"} subtitle={cur?.lineament_name ?? undefined} icon="eye" size="lg" onClose={() => setOpen(false)}
          footer={cur ? (
            <>
              <Button onClick={() => pick(null)} disabled={busy}>Ver lista</Button>
              {canReview && <Button variant="danger-ghost" disabled={busy} onClick={() => decide("observed")}>Observar</Button>}
              {canReview && !(cur.mine && names) && <Button variant="primary" icon="check" loading={busy} onClick={() => decide("accepted")}>Conforme</Button>}
            </>
          ) : <Button onClick={() => setOpen(false)}>Cerrar</Button>}>
          {cur ? (
            <div className="space-y-3">
              <p className="font-semibold">{cur.question}</p>
              <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
                <Chip tone={ST[cur.status][1]}>{ST[cur.status][0]}</Chip>
                <span>Subida por {cur.uploaded_by_name ?? "—"}</span>
                {cur.reviewed_by_name && <span>· Revisada por {cur.reviewed_by_name}</span>}
              </div>
              {cur.mine && canReview && <p className="flex gap-2 rounded-lg bg-amber-soft px-3 py-2 text-xs text-amber-ink"><Icon name="alert" size={14} />{names ? `Tú subiste este archivo: da la conformidad otra persona (${names}).` : "Tú subiste este archivo y nadie más puede revisarlo. Si le das conformidad, te pediremos el motivo y quedará en el historial."}</p>}
              {cur.evidence_notes && <p className="text-sm"><span className="text-muted">Comentario: </span>{cur.evidence_notes}</p>}
              {cur.review_notes && <p className="text-sm text-bad">Observación: {cur.review_notes}</p>}
              <FileViewer key={cur.file_id} fileId={cur.file_id} name={cur.file_name} mime={cur.file_mime} />
              {canReview && (
                <label className="block text-sm">
                  <span className="mb-1 block font-semibold">Qué se debe corregir <span className="font-normal text-muted">(solo si la observas)</span></span>
                  <textarea className="input min-h-16" maxLength={1000} value={notes} onChange={(e) => { setNotes(e.target.value); setError(null); }} />
                </label>
              )}
              {error && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>}
            </div>
          ) : (
            <ul className="divide-y divide-line rounded-xl border border-line text-sm">
              {rows.map((r) => (
                <li key={r.id}>
                  <button type="button" onClick={() => pick(r.id)} className="flex w-full items-start justify-between gap-3 px-3 py-2.5 text-left hover:bg-brand-soft/40">
                    <span className="min-w-0">
                      <span className="block font-medium">{r.question}</span>
                      <span className="block truncate text-xs text-muted">{r.file_name}{r.self_reviewed ? " · la revisó la misma persona que la subió" : ""}</span>
                      {r.status === "observed" && r.review_notes && <span className="block text-xs text-bad">{r.review_notes}</span>}
                    </span>
                    <Chip tone={ST[r.status][1]}>{ST[r.status][0]}</Chip>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Modal>
      )}
    </div>
  );
}
