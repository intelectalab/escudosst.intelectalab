<?php

namespace App\Modules\WEB\Services;

use App\Core\Contracts\FileStorage;
use App\Core\Contracts\MailChannel;
use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\RichText;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Libro de Reclamaciones virtual de EscudoSST (Ley 29571, D.S. 011-2011-PCM; SCR-WEB-17, 18 y 25).
 *
 * - Los datos personales del consumidor se cifran aquí antes de guardarse (columnas «[CIFRADO EN APLICACIÓN]»).
 * - El correlativo LR-AAAA-NNNNNN, la fecha límite en días hábiles y la conservación los calcula la base
 *   (public_submit_complaint) con los parámetros legales vigentes; las acciones del panel van por web_complaint_action.
 * - El consumidor consulta su hoja con el código + una clave de seguimiento que solo él recibe (en pantalla y por correo).
 */
class ComplaintsService
{
    /** Columnas que se guardan cifradas. */
    private const ENCRYPTED = [
        'consumer_full_name', 'consumer_document_number', 'consumer_address', 'consumer_email', 'consumer_phone',
        'guardian_full_name', 'guardian_document_number', 'guardian_email', 'guardian_phone',
    ];

    public const TYPES = ['claim' => 'Reclamo', 'complaint' => 'Queja'];

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    /** Datos que muestra la hoja pública: proveedor (copiados de Marca y ajustes) y plazo de respuesta vigente. */
    public function publicInfo(): array
    {
        $s = json_decode(DB::selectOne('select public_site_settings() as s')->s, true);

        return [
            'provider' => [
                'legal_name' => $s['legal_name'] ?? null,
                'trade_name' => $s['trade_name'] ?? null,
                'ruc' => isset($s['ruc']) ? trim($s['ruc']) : null,
                'legal_address' => $s['legal_address'] ?? null,
            ],
            'response_days' => (int) ($this->param('web.complaint_response_days') ?? 0) ?: null,
            'ready' => ! empty($s['legal_address']),
        ];
    }

    public function submit(array $data, string $ipHash): array
    {
        $payload = $data;
        foreach (self::ENCRYPTED as $k) {
            if (isset($payload[$k]) && $payload[$k] !== '') {
                $payload[$k] = FieldCipher::encrypt((string) $payload[$k]);
            }
        }
        $trackingKey = Str::upper(Str::random(20));
        $r = json_decode($this->db()->selectOne(
            "select public_submit_complaint(?::jsonb, ?, decode(?, 'hex')) as r",
            [json_encode($payload, JSON_UNESCAPED_UNICODE), $trackingKey, $ipHash]
        )->r, true);

        $this->sendAcknowledgment($r['complaint_code'], $trackingKey, $data, $r);

        return [
            'complaint_code' => $r['complaint_code'],
            'filed_at' => $r['filed_at'],
            'response_due_on' => $r['response_due_on'],
            'tracking_key' => $trackingKey,
        ];
    }

    public function status(string $code, string $key): array
    {
        $r = json_decode($this->db()->selectOne('select public_complaint_status(?, ?) as r', [Str::upper(trim($code)), Str::upper(trim($key))])->r, true);
        if (($r['result'] ?? '') !== 'ok') {
            throw ValidationException::withMessages(['code' => 'No encontramos una hoja con ese código y clave. Revisa la constancia que te enviamos.']);
        }
        unset($r['result']);
        // SCR-WEB-18: con el código y la clave ya comprobados, la respuesta (si la hoja fue respondida).
        $answer = in_array($r['status'] ?? '', ['answered', 'closed'], true)
            ? $this->db()->selectOne('select response_text, response_channel from consumer_complaints where complaint_code = ?', [$r['complaint_code']])
            : null;
        $r['response_text'] = $answer?->response_text !== null ? RichText::forDisplay($answer->response_text) : null;
        $r['response_channel'] = $answer?->response_channel;

        return $r;
    }

    // ---------------------------------------------------------------- Panel

    /** Plazos vigentes (parámetros legales) para explicarlos en el panel. */
    public function rules(): array
    {
        return [
            'response_days' => (int) ($this->param('web.complaint_response_days') ?? 0) ?: null,
            'extension_days' => (int) ($this->param('web.complaint_extension_days') ?? 0) ?: null,
            'warning_days' => (int) ($this->param('web.complaint_warning_days') ?? 0) ?: null,
            'retention_years' => (int) ($this->param('web.complaint_retention_years') ?? 0) ?: null,
        ];
    }

    public function list(): array
    {
        $warning = (int) ($this->param('web.complaint_warning_days') ?? 3);
        $rows = $this->db()->select(
            "select id, complaint_code, complaint_type, filed_at, status, consumer_full_name, item_type,
                    response_due_on, extended_until, answered_at, closed_at,
                    (coalesce(extended_until, response_due_on) - (now() at time zone 'America/Lima')::date) as days_left
               from consumer_complaints order by filed_at desc limit 500"
        );

        return array_map(function ($r) use ($warning) {
            $done = in_array($r->status, ['answered', 'closed'], true);
            $left = (int) $r->days_left;

            return [
                'id' => $r->id,
                'complaint_code' => $r->complaint_code,
                'complaint_type' => $r->complaint_type,
                'filed_at' => $r->filed_at,
                'status' => $r->status,
                'consumer_name' => $this->decrypt($r->consumer_full_name),
                'item_type' => $r->item_type,
                'due_on' => $r->extended_until ?? $r->response_due_on,
                'days_left' => $done ? null : $left,
                // Semáforo (SCR-WEB-25): verde en plazo, ámbar por vencer, rojo vencido, gris atendido.
                'light' => $done ? 'gray' : ($left < 0 ? 'red' : ($left <= $warning ? 'amber' : 'green')),
            ];
        }, $rows);
    }

    /**
     * Reporte para Indecopi (parámetro web.complaint_report_format): código, fecha, tipo, estado, respuesta y si fue
     * a tiempo. Sin datos personales del consumidor. Fechas en hora de Lima.
     *
     * @return array<int, array<int, string>>
     */
    public function report(?string $from, ?string $to): array
    {
        $rows = $this->db()->select(
            "select complaint_code, to_char(filed_at at time zone 'America/Lima', 'DD/MM/YYYY HH24:MI') as filed,
                    complaint_type, item_type, status, response_due_on, extended_until,
                    to_char(answered_at at time zone 'America/Lima', 'DD/MM/YYYY HH24:MI') as answered,
                    (answered_at at time zone 'America/Lima')::date <= coalesce(extended_until, response_due_on) as on_time
               from consumer_complaints
              where (?::date is null or (filed_at at time zone 'America/Lima')::date >= ?::date)
                and (?::date is null or (filed_at at time zone 'America/Lima')::date <= ?::date)
              order by filed_at",
            [$from, $from, $to, $to]
        );
        $status = ['received' => 'Recibida', 'in_progress' => 'En revisión', 'extended' => 'Prorrogada', 'answered' => 'Respondida', 'closed' => 'Cerrada'];
        $d = fn (?string $x) => $x ? date('d/m/Y', strtotime($x)) : '';
        $out = [['Código', 'Fecha de registro', 'Tipo', 'Bien contratado', 'Estado', 'Fecha límite', 'Prorrogada hasta', 'Fecha de respuesta', '¿Respondida a tiempo?']];
        foreach ($rows as $r) {
            $out[] = [
                $r->complaint_code, $r->filed, self::TYPES[$r->complaint_type], $r->item_type === 'product' ? 'Producto' : 'Servicio',
                $status[$r->status], $d($r->response_due_on), $d($r->extended_until), $r->answered ?? '',
                $r->answered === null ? 'Pendiente' : ($r->on_time ? 'Sí' : 'No'),
            ];
        }

        return $out;
    }

    public function detail(string $id): array
    {
        $c = $this->db()->selectOne('select * from consumer_complaints where id = ?', [$id]);
        if (! $c) {
            throw ApiProblem::notFound('La hoja no existe.');
        }
        $row = (array) $c;
        foreach (self::ENCRYPTED as $k) {
            $row[$k] = $this->decrypt($row[$k]);
        }
        unset($row['tracking_key_hash'], $row['consumer_ip_hash'], $row['idempotency_key']);
        $row['provider_snapshot'] = json_decode($row['provider_snapshot'], true);
        $extDays = (int) ($this->param('web.complaint_extension_days') ?? 0);
        $row['max_extension_on'] = $extDays > 0
            ? $this->db()->selectOne('select add_business_days(?::date, ?) as d', [$c->response_due_on, $extDays])->d
            : null;
        $row['events'] = $this->db()->select(
            'select e.event_type, e.from_status, e.to_status, e.reason, e.details, e.actor_type, e.occurred_at, u.full_name as actor_name
               from complaint_events e left join users u on u.id = e.actor_user_id
              where e.consumer_complaint_id = ? order by e.occurred_at',
            [$id]
        );

        return $row;
    }

    /** Acción del panel: start | extend | answer | close | note. Responder envía la respuesta al correo del consumidor. */
    /** @param array{content: string, mime: string, ext: string, size: int, name: string}|null $file adjunto de la respuesta */
    public function act(string $id, array $data, string $actor, ?array $file = null): void
    {
        $c = $this->db()->selectOne('select id, status, complaint_code, consumer_full_name, consumer_email, complaint_type, response_due_on from consumer_complaints where id = ?', [$id]);
        if (! $c) {
            throw ApiProblem::notFound('La hoja no existe.');
        }
        $action = $data['action'];
        $allowed = [
            'start' => ['received'],
            'extend' => ['received', 'in_progress'],
            'answer' => ['received', 'in_progress', 'extended'],
            'close' => ['answered'],
            'note' => ['received', 'in_progress', 'extended', 'answered', 'closed'],
        ][$action];
        if (! in_array($c->status, $allowed, true)) {
            throw new ApiProblem(409, 'conflict', 'No se puede realizar la acción', 'Esa acción no corresponde al estado actual de la hoja.');
        }
        // RN-WEB-23: la prórroga solo antes del vencimiento (el último día del plazo todavía se puede).
        if ($action === 'extend' && now('America/Lima')->toDateString() > substr((string) $c->response_due_on, 0, 10)) {
            throw ValidationException::withMessages(['until' => 'El plazo de respuesta ya venció: la prórroga solo se puede registrar antes del vencimiento.']);
        }

        // SCR-WEB-25: el adjunto se guarda como archivo privado del sitio y queda fijo en la hoja al responder.
        $assetId = null;
        if ($file && $action === 'answer') {
            $assetId = (string) Str::uuid7();
            $disk = config('escudo.site_assets_disk', 'local');
            $path = "private/complaint-answer-{$assetId}.{$file['ext']}";
            app(FileStorage::class)->put($disk, $path, $file['content']);
            $this->db()->insert('insert into site_assets (id, kind, disk, path, mime_type, size_bytes, original_name, created_by) values (?, ?, ?, ?, ?, ?, ?, ?)',
                [$assetId, 'report', $disk, $path, $file['mime'], $file['size'], $file['name'], $actor]);
        }

        $this->db()->transaction(function () use ($id, $data, $actor, $action, $assetId) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actor]);
            try {
                $this->db()->select('select web_complaint_action(?, ?, ?, ?::date, ?) as r', [
                    $id, $action, $data['text'] ?? null, $data['until'] ?? null, $action === 'answer' ? ($data['channel'] ?? 'email') : null,
                ]);
                if ($assetId) {
                    $this->db()->update('update consumer_complaints set answer_file_id = ? where id = ?', [$assetId, $id]);
                }
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'antes del vencimiento')) {
                    throw ValidationException::withMessages(['until' => 'El plazo de respuesta ya venció: la prórroga solo se puede registrar antes del vencimiento.']);
                }
                if (str_contains($e->getMessage(), 'prórroga excede')) {
                    throw ValidationException::withMessages(['until' => 'La nueva fecha supera la prórroga máxima permitida.']);
                }
                throw $e;
            }
        });

        if ($action === 'answer' && ($data['channel'] ?? 'email') === 'email') {
            $this->sendResponse($c, $data['text'], $file ? [$file['content'], 'respuesta-'.$c->complaint_code.'.'.$file['ext'], $file['mime']] : null);
        }
        // La prórroga se le comunica al consumidor antes de que venza el plazo (D.S. 011-2011-PCM).
        if ($action === 'extend') {
            $this->sendExtension($c, $data['text'], $data['until']);
        }
    }

    /**
     * §10 de M-WEB, por correo (en la app ya se ven en la campana):
     *  - «Reclamo por vencer»: al responsable del Libro y a los dueños de la plataforma, `complaint_warning_days` hábiles
     *    antes del plazo (o de la prórroga).
     *  - «Reclamo vencido sin respuesta»: a los dueños de la plataforma, al pasar el plazo (o la prórroga).
     * Cada aviso queda en el historial de la hoja y no se repite para el mismo plazo. Devuelve cuántos avisos envió.
     */
    public function sendDeadlineReminders(?int $warningDays = null): int
    {
        // $warningDays solo para pruebas; la tarea programada usa el parámetro legal.
        $warning = $warningDays ?? (int) ($this->param('web.complaint_warning_days') ?? 0);
        $rows = $this->db()->select(
            "select id, complaint_code, complaint_type, coalesce(extended_until, response_due_on) as due_on,
                    coalesce(extended_until, response_due_on) < (now() at time zone 'America/Lima')::date as overdue,
                    (? > 0 and add_business_days((now() at time zone 'America/Lima')::date, ?) >= coalesce(extended_until, response_due_on)) as due_soon
               from consumer_complaints
              where status in ('received', 'in_progress', 'extended')",
            [$warning, max($warning, 0)]
        );
        if (! $rows) {
            return 0;
        }
        $owners = array_column($this->db()->select("select email from users where is_platform_staff and platform_role = 'owner' and status = 'active' and deleted_at is null"), 'email');
        $officer = $this->db()->selectOne('select complaints_officer_email from site_settings where singleton and deleted_at is null')?->complaints_officer_email;
        $site = rtrim(config('escudo.frontend_url'), '/');
        $sent = 0;
        foreach ($rows as $r) {
            $event = $r->overdue ? 'overdue_notified' : ($r->due_soon ? 'due_soon_notified' : null);
            if ($event === null) {
                continue;
            }
            $dueOn = substr((string) $r->due_on, 0, 10);
            $done = $this->db()->selectOne("select 1 from complaint_events where consumer_complaint_id = ? and event_type = ? and details ->> 'due_on' = ?", [$r->id, $event, $dueOn]);
            if ($done) {
                continue;
            }
            $to = array_values(array_unique(array_filter($event === 'overdue_notified' ? $owners : [...($officer ? [$officer] : []), ...$owners])));
            if (! $to) {
                continue;
            }
            $type = self::TYPES[$r->complaint_type];
            $due = date('d/m/Y', strtotime($dueOn));
            try {
                foreach ($to as $email) {
                    app(MailChannel::class)->send($email, new SiteRequestMail(
                        'equipo',
                        $event === 'overdue_notified' ? "{$type} {$r->complaint_code} vencido sin respuesta" : "{$type} {$r->complaint_code} por vencer",
                        $event === 'overdue_notified'
                            ? "El plazo para responder la hoja {$r->complaint_code} del Libro de Reclamaciones venció el {$due} y todavía no tiene respuesta."
                            : "El plazo para responder la hoja {$r->complaint_code} del Libro de Reclamaciones vence el {$due}.",
                        [['Código', $r->complaint_code], ['Tipo', $type], ['Plazo', $due]], null,
                        'Atender en el panel', "{$site}/plataforma/sitio/reclamos"
                    ));
                }
                $this->db()->insert(
                    "insert into complaint_events (consumer_complaint_id, event_type, details, actor_type) values (?, ?, ?::jsonb, 'system')",
                    [$r->id, $event, json_encode(['due_on' => $dueOn, 'recipients' => count($to)])]
                );
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el aviso de plazo del Libro de Reclamaciones', ['code' => $r->complaint_code, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    // ---------------------------------------------------------------- Correos

    private function sendAcknowledgment(string $code, string $key, array $d, array $r): void
    {
        $site = rtrim(config('escudo.frontend_url'), '/');
        $type = self::TYPES[$d['complaint_type']];
        $due = date('d/m/Y', strtotime($r['response_due_on']));
        $rows = [
            ['Código', $code],
            ['Clave de seguimiento', $key],
            ['Tipo', $type],
            ['Registrada', now('America/Lima')->format('d/m/Y H:i')],
            ['Respuesta a más tardar', $due],
        ];
        $first = explode(' ', trim($d['consumer_full_name']))[0];
        try {
            app(MailChannel::class)->send($d['consumer_email'], new SiteRequestMail(
                $first, "Constancia de tu {$type} {$code}",
                'Registramos tu hoja en el Libro de Reclamaciones de EscudoSST. Guarda este correo: es tu constancia. Te responderemos a este correo.',
                $rows, "Detalle: {$d['detail']}\nPedido: {$d['consumer_request']}",
                'Ver el estado de mi hoja', "{$site}/libro-de-reclamaciones/seguimiento?codigo={$code}"
            ));
            $officer = $this->db()->selectOne('select complaints_officer_email from site_settings where singleton and deleted_at is null')?->complaints_officer_email;
            // Tope por hora contra robots (la hoja igual queda registrada y con su plazo en el panel).
            if ($officer && FormShield::teamAlert('complaint', null)) {
                app(MailChannel::class)->send($officer, new SiteRequestMail(
                    'equipo', "Nueva hoja del Libro de Reclamaciones: {$code}",
                    "Llegó un {$type} desde el sitio web. El plazo para responder vence el {$due}.",
                    [['Código', $code], ['Tipo', $type], ['Vence', $due]], null,
                    'Atender en el panel', "{$site}/plataforma/sitio/reclamos"
                ));
            }
            $id = $this->db()->selectOne('select id from consumer_complaints where complaint_code = ?', [$code])->id;
            $this->db()->select("select web_complaint_action(?, 'acknowledge')", [$id]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar la constancia del Libro de Reclamaciones', ['code' => $code, 'error' => $e->getMessage()]);
        }
    }

    private function sendExtension(object $c, string $reason, string $until): void
    {
        try {
            app(MailChannel::class)->send($this->decrypt($c->consumer_email), new SiteRequestMail(
                explode(' ', trim((string) $this->decrypt($c->consumer_full_name)))[0],
                'Necesitamos más tiempo para responder tu '.mb_strtolower(self::TYPES[$c->complaint_type])." {$c->complaint_code}",
                'Estamos revisando tu caso con cuidado y necesitamos unos días más para darte una respuesta completa.',
                [['Nueva fecha de respuesta', date('d/m/Y', strtotime($until))]],
                "Motivo: {$reason}"
            ));
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar la prórroga del Libro de Reclamaciones', ['code' => $c->complaint_code, 'error' => $e->getMessage()]);
            $this->mailFailed($c, 'extension', 'No se pudo enviar al consumidor el correo de la prórroga. Comunícasela por otro medio antes de que venza el plazo.');
        }
    }

    private function sendResponse(object $c, string $text, ?array $attachment = null): void
    {
        try {
            app(MailChannel::class)->send($this->decrypt($c->consumer_email), new SiteRequestMail(
                explode(' ', trim((string) $this->decrypt($c->consumer_full_name)))[0],
                'Respuesta a tu '.mb_strtolower(self::TYPES[$c->complaint_type])." {$c->complaint_code}",
                $text, [], 'Este correo es la respuesta formal a tu hoja del Libro de Reclamaciones de EscudoSST.'.($attachment ? ' Va con un archivo adjunto.' : ''),
                // §10: «Correo con enlace de seguimiento». La clave de seguimiento está en la constancia.
                'Ver el estado de mi hoja', rtrim(config('escudo.frontend_url'), '/')."/libro-de-reclamaciones/seguimiento?codigo={$c->complaint_code}",
                null, $attachment
            ));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar la respuesta del Libro de Reclamaciones', ['code' => $c->complaint_code, 'error' => $e->getMessage()]);
            $this->mailFailed($c, 'answer', 'No se pudo enviar al consumidor el correo con la respuesta. Hazle llegar la respuesta por otro medio.');
        }
    }

    /**
     * La hoja ya quedó respondida o prorrogada, pero el correo al consumidor falló: queda una nota del sistema en el
     * historial de la hoja para que el equipo lo vea en el panel (no solo en el log del servidor).
     */
    private function mailFailed(object $c, string $what, string $text): void
    {
        try {
            $this->db()->insert(
                "insert into complaint_events (consumer_complaint_id, event_type, reason, details, actor_type) values (?, 'note', ?, ?::jsonb, 'system')",
                [$c->id, $text, json_encode(['mail_failed' => $what])]
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function answerFile(string $id, string $actor): StreamedResponse
    {
        $a = $this->db()->selectOne('select a.disk, a.path, a.mime_type, a.original_name, c.complaint_code from consumer_complaints c join site_assets a on a.id = c.answer_file_id where c.id = ?', [$id]);
        if (! $a || ! app(FileStorage::class)->exists($a->disk, $a->path)) {
            throw ApiProblem::notFound('La respuesta de esta hoja no tiene adjunto.');
        }

        return app(FileStorage::class)->download($a->disk, $a->path, $a->original_name ?: "respuesta-{$a->complaint_code}", [
            'Content-Type' => $a->mime_type, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---------------------------------------------------------------- Apoyo

    private function decrypt(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return $v;
        }
        try {
            return FieldCipher::decrypt($v);
        } catch (\Throwable) {
            return $v;   // dato antiguo sin cifrar
        }
    }

    private function param(string $key): ?string
    {
        $v = DB::selectOne(
            'select value from legal_parameters where company_id is null and key = ? and deleted_at is null
                and valid_from <= current_date and (valid_to is null or valid_to >= current_date) order by valid_from desc limit 1',
            [$key]
        );

        return $v && is_numeric($v->value) ? $v->value : null;
    }
}
