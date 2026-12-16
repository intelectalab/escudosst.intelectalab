<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\RequirePlatformOwner;
use App\Core\Support\ImageClean;
use App\Core\Support\RichText;
use App\Core\Support\UploadGuard;
use App\Core\Support\Xlsx;
use App\Http\Controllers\Controller;
use App\Modules\WEB\Services\ComplaintsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Libro de Reclamaciones (SCR-WEB-17, 18 y 25).
 *  Público:  GET  /public/complaints/info     datos del proveedor y plazo de respuesta
 *            POST /public/complaints          registra la hoja y devuelve la constancia
 *            POST /public/complaints/status   seguimiento con código + clave
 *  Panel:    GET  /internal/site/complaints               bandeja con semáforo
 *            GET  /internal/site/complaints/{id}          ficha con datos del consumidor e historial
 *            POST /internal/site/complaints/{id}/actions  iniciar, prorrogar, responder, cerrar o anotar
 */
class ComplaintsController extends Controller
{
    public function __construct(private readonly ComplaintsService $service) {}

    public function info(): JsonResponse
    {
        return response()->json(['data' => $this->service->publicInfo()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (filled($request->input('website'))) {   // campo trampa para bots
            return response()->json(['data' => ['complaint_code' => null]], 201);
        }
        $minor = $request->boolean('is_minor');
        $data = $request->validate([
            'consumer_full_name' => ['required', 'string', 'min:3', 'max:160'],
            'consumer_document_type' => ['required', 'in:DNI,CE,PASSPORT,RUC,OTHER'],
            'consumer_document_number' => ['required', 'string', 'max:20', $this->documentRule($request->input('consumer_document_type'))],
            'consumer_address' => ['required', 'string', 'min:5', 'max:250'],
            'consumer_email' => ['required', 'email:rfc', 'max:160'],
            'consumer_phone' => ['nullable', 'string', 'max:30'],
            'is_minor' => ['boolean'],
            'guardian_full_name' => [$minor ? 'required' : 'nullable', 'string', 'max:160'],
            'guardian_document_type' => [$minor ? 'required' : 'nullable', 'in:DNI,CE,PASSPORT,OTHER'],
            'guardian_document_number' => [$minor ? 'required' : 'nullable', 'string', 'max:20'],
            'guardian_email' => ['nullable', 'email:rfc', 'max:160'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'item_type' => ['required', 'in:product,service'],
            'item_description' => ['required', 'string', 'min:3', 'max:500'],
            'amount_claimed' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'complaint_type' => ['required', 'in:claim,complaint'],
            'detail' => ['required', 'string', 'min:10', 'max:4000'],
            'consumer_request' => ['required', 'string', 'min:3', 'max:2000'],
            'privacy_consent' => ['accepted'],
        ], [
            'required' => 'Completa este campo.',
            'accepted' => 'Debes aceptar para continuar.',
            'email' => 'Escribe un correo válido.',
            'min' => 'Es muy corto.',
            'detail.min' => 'Cuéntanos un poco más (al menos 10 caracteres).',
            'max' => 'Es muy largo.',
            'in' => 'Elige una opción de la lista.',
            'numeric' => 'Escribe un monto válido.',
            'consumer_document_number.regex' => 'Revisa el número de documento.',
        ]);
        unset($data['privacy_consent']);
        $data['is_minor'] = $minor;

        $r = $this->service->submit($data, hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')));

        return response()->json(['data' => $r], 201);
    }

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['code' => ['required', 'string', 'max:20'], 'key' => ['required', 'string', 'max:40']],
            ['required' => 'Completa este campo.']
        );

        return response()->json(['data' => $this->service->status($data['code'], $data['key'])]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->service->list(), 'rules' => $this->service->rules()]);
    }

    /** Reporte en CSV (se abre con Excel): una fila por hoja, sin datos personales. */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'], 'format' => ['nullable', 'in:csv,xlsx,pdf']]);
        $rows = $this->service->report($data['from'] ?? null, $data['to'] ?? null);
        // M-WEB §11: el reporte para Indecopi en Excel y en PDF (formato a confirmar con abogado).
        if (($data['format'] ?? 'csv') === 'pdf') {
            [$head, $body] = [$rows[0], array_slice($rows, 1)];
            $last = count($head) - 1;
            $d = fn (?string $x) => $x ? date('d/m/Y', strtotime($x)) : null;
            $html = view('reports.complaints_book', [
                'provider' => $this->service->publicInfo()['provider'],
                'period' => ($d($data['from'] ?? null) ?? 'desde el inicio').' al '.($d($data['to'] ?? null) ?? now('America/Lima')->format('d/m/Y')),
                'generated' => now('America/Lima')->format('d/m/Y H:i'),
                'head' => $head, 'rows' => $body, 'total' => count($body),
                'claims' => count(array_filter($body, fn ($r) => $r[2] === ComplaintsService::TYPES['claim'])),
                'complaints' => count(array_filter($body, fn ($r) => $r[2] === ComplaintsService::TYPES['complaint'])),
                'onTime' => count(array_filter($body, fn ($r) => $r[$last] === 'Sí')),
                'late' => count(array_filter($body, fn ($r) => $r[$last] === 'No')),
                'pending' => count(array_filter($body, fn ($r) => $r[$last] === 'Pendiente')),
            ])->render();
            $pdf = new \Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
            $pdf->loadHtml($html, 'UTF-8');
            $pdf->setPaper('A4', 'landscape');
            $pdf->render();

            return response($pdf->output(), 200, ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="libro-de-reclamaciones-'.now('America/Lima')->format('Y-m-d').'.pdf"']);
        }
        if (($data['format'] ?? 'csv') === 'xlsx') {
            return response(Xlsx::build('Libro de Reclamaciones', $rows, 1), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="libro-de-reclamaciones-'.now('America/Lima')->format('Y-m-d').'.xlsx"',
            ]);
        }
        $name = 'libro-de-reclamaciones-'.now('America/Lima')->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, 'ï»¿');   // BOM: Excel lee bien las tildes
            foreach ($rows as $r) {
                fputcsv($out, $r, ';');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * M-WEB criterio 15: la hoja de reclamación y los eventos de su historial no se eliminan (también lo impide la base).
     * El intento se rechaza y queda en auditoría con quién lo hizo.
     */
    public function destroy(Request $request, string $id, ?string $eventId = null): Response
    {
        RequirePlatformOwner::logDenied($request, (string) $request->user()?->platform_role, $eventId ? 'complaint_event_delete_denied' : 'complaint_delete_denied');

        throw new ApiProblem(409, 'conflict', 'No se puede eliminar',
            $eventId ? 'Los eventos del historial de una hoja de reclamación no se eliminan.' : 'Las hojas de reclamación no se eliminan: se conservan como exige el Libro de Reclamaciones.');
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->detail($id)]);
    }

    public function act(Request $request, string $id): Response
    {
        $data = $request->validate([
            'action' => ['required', 'in:start,extend,answer,close,note'],
            'text' => ['nullable', 'required_if:action,extend,answer,note', 'string', 'max:60000'],
            'until' => ['nullable', 'required_if:action,extend', 'date'],
            'channel' => ['nullable', 'in:email,address,other'],
            // SCR-WEB-25: la respuesta puede llevar un archivo (PDF o imagen, hasta 5 MB).
            'file' => ['nullable', 'file', 'max:5120'],
        ], [
            'text.required_if' => 'Escribe el texto.',
            'until.required_if' => 'Indica la nueva fecha límite.',
            'file.max' => 'El adjunto debe pesar menos de 5 MB.',
        ]);
        $file = null;
        if ($request->hasFile('file')) {
            if ($data['action'] !== 'answer') {
                throw ValidationException::withMessages(['file' => 'Solo la respuesta lleva un archivo adjunto.']);
            }
            $f = $request->file('file');
            $mime = UploadGuard::realMime($f);
            $ext = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime] ?? null;
            if (! $ext) {
                throw ValidationException::withMessages(['file' => 'El adjunto debe ser PDF, PNG o JPG.']);
            }
            ImageClean::uploaded($f, $mime);
            $file = ['content' => file_get_contents($f->getRealPath()), 'mime' => $mime, 'ext' => $ext, 'size' => $f->getSize(), 'name' => mb_substr($f->getClientOriginalName(), 0, 200)];
        }
        unset($data['file']);
        if ($data['action'] === 'answer') {
            // La respuesta se escribe con el editor (como los textos legales del CRM): se guarda limpia y el tope de
            // 6000 se mide en texto visible. Un texto simple se guarda como siempre.
            $data['text'] = RichText::forSave((string) $data['text'], 1, 6000, function (string $m) {
                throw ValidationException::withMessages(['text' => $m]);
            });
        } elseif (mb_strlen((string) ($data['text'] ?? '')) > 6000) {
            throw ValidationException::withMessages(['text' => 'Máximo 6000 caracteres.']);
        }
        $this->service->act($id, $data, $request->user()->id, $file);

        return response()->noContent();
    }

    /** Descarga del adjunto de la respuesta (panel). */
    public function answerFile(Request $request, string $id): StreamedResponse
    {
        return $this->service->answerFile($id, $request->user()->id);
    }

    private function documentRule(?string $type): string
    {
        return match ($type) {
            'DNI' => 'regex:/^\d{8}$/',
            'RUC' => 'regex:/^(10|15|17|20)\d{9}$/',
            default => 'regex:/^[A-Za-z0-9-]{4,20}$/',
        };
    }
}
