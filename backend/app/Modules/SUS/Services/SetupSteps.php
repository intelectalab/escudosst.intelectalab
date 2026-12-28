<?php

namespace App\Modules\SUS\Services;

use App\Core\Support\Providers;
use App\Modules\REC\SatFormsController;
use App\Modules\WEB\Services\LegalDocumentsService;
use Illuminate\Support\Facades\DB;

/**
 * Primeros pasos de la plataforma (Panel › Inicio): qué falta llenar para que EscudoSST quede lista.
 * Cada paso se detecta solo; el Dueño también puede marcarlo a mano («Ya lo hice», platform_setup_marks).
 * De los datos guardados solo se dice si están o no: nunca viaja su contenido.
 */
final class SetupSteps
{
    /** Pasos en orden: clave => [título para la auditoría, ¿es opcional? (los opcionales no cuentan en el avance)]. */
    public const STEPS = [
        'contact' => ['Correos de contacto y ventas, y teléfono', false],
        'support' => ['Correo de soporte', false],
        'legal_data' => ['Domicilio legal y responsable del Libro de Reclamaciones', false],
        'payment' => ['Cómo pagan las empresas', false],
        'prices' => ['Precios de los planes', false],
        'legal_texts' => ['Textos legales', false],
        'mail' => ['Servidor de correo', false],
        'team' => ['Otra persona en el equipo', false],
        'privacy' => ['Correo de privacidad', false],
        'mfa' => ['Verificación en dos pasos del equipo', false],
        'remote_backup' => ['Copia de seguridad fuera del servidor', false],
        'restore_test' => ['Prueba de restauración', false],
        'sat_form' => ['Formulario de accidentes del Ministerio', false],
        'whatsapp' => ['WhatsApp de ventas', true],
        'calendar' => ['Google o Microsoft', true],
        'ai' => ['Asistente IA', true],
        'testimonials' => ['Testimonios', true],
        'captcha' => ['Captcha', true],
        'antivirus' => ['Antivirus', true],
    ];

    public function __construct(private readonly AccountsService $accounts) {}

    /** @return list<array{key: string, optional: bool, done: bool, auto: bool, marked_by: ?string, marked_at: ?string, missing: list<string>}> */
    public function list(): array
    {
        $missing = $this->missing();
        $marks = collect($this->db()->select('select m.step, m.marked_at, u.full_name from platform_setup_marks m left join users u on u.id = m.marked_by'))->keyBy('step');
        $out = [];
        foreach (self::STEPS as $key => [, $optional]) {
            $auto = $missing[$key] === [];
            $mark = $auto ? null : $marks->get($key);
            $out[] = ['key' => $key, 'optional' => $optional, 'done' => $auto || $mark !== null, 'auto' => $auto,
                'marked_by' => $mark?->full_name, 'marked_at' => $mark?->marked_at, 'missing' => $missing[$key]];
        }

        return $out;
    }

    /** Marca o desmarca un paso a mano. Repetirlo no hace nada más ni deja otra línea en la auditoría. */
    public function mark(string $step, bool $done, string $actor): void
    {
        $changed = $done
            ? $this->db()->affectingStatement('insert into platform_setup_marks (step, marked_by) values (?, ?) on conflict (step) do nothing', [$step, $actor])
            : $this->db()->delete('delete from platform_setup_marks where step = ?', [$step]);
        if ($changed) {
            $this->accounts->audit($actor, $done ? 'setup_step_marked' : 'setup_step_unmarked', 'platform_setup_marks', null, ['step' => self::STEPS[$step][0]]);
        }
    }

    /** Lo que falta de cada paso, con palabras; una lista vacía quiere decir que el sistema lo ve hecho. */
    private function missing(): array
    {
        $site = (array) $this->db()->selectOne("select nullif(trim(contact_email), '') is not null as contact_email, nullif(trim(sales_email), '') is not null as sales_email,
                nullif(trim(contact_phone), '') is not null as phone, nullif(trim(support_email), '') is not null as support, nullif(trim(legal_address), '') is not null as address,
                nullif(trim(complaints_officer_name), '') is not null and nullif(trim(complaints_officer_email), '') is not null as officer,
                nullif(trim(payment_instructions), '') is not null as payment, nullif(trim(privacy_email), '') is not null as privacy,
                nullif(trim(whatsapp_number), '') is not null as whatsapp
                from site_settings where singleton and deleted_at is null");
        $need = fn (array $fields) => array_values(array_filter(array_map(fn ($label, $k) => empty($site[$k]) ? $label : null, $fields, array_keys($fields))));
        $names = fn (string $sql, array $b = []) => array_column($this->db()->select($sql, $b), 'name');
        $people = (int) $this->db()->selectOne("select count(*) as n from users where is_platform_staff and status = 'active' and deleted_at is null")->n;
        $noMfa = (int) $this->db()->selectOne("select count(*) as n from users where is_platform_staff and status = 'active' and deleted_at is null and not mfa_enabled")->n;
        $testimonials = (int) $this->db()->selectOne("select count(*) as n from site_testimonials where status = 'published' and publication_consent and not is_example and deleted_at is null")->n;
        $flag = fn (bool $ok, string $text) => $ok ? [] : [$text];

        return [
            'contact' => $need(['contact_email' => 'correo de contacto', 'sales_email' => 'correo de ventas', 'phone' => 'teléfono']),
            'support' => $need(['support' => 'correo de soporte']),
            'legal_data' => $need(['address' => 'domicilio legal', 'officer' => 'nombre y correo del responsable de reclamos']),
            'payment' => $need(['payment' => 'datos para pagar']),
            'prices' => $names('select name from plans where is_active and is_public and deleted_at is null and (price_reference is null or price_confirmed_at is null) order by sort_order, code'),
            'legal_texts' => $names("select d.title as name from legal_documents d where d.is_active and d.deleted_at is null and not exists (
                    select 1 from legal_document_versions v where v.legal_document_id = d.id and v.status = 'published' and v.deleted_at is null and position(? in v.content) = 0) order by d.title",
                [LegalDocumentsService::TEST_MARK]),
            'mail' => $flag($this->mailReady(), 'servidor de correo'),
            'team' => $flag($people > 1, 'una segunda persona activa'),
            'privacy' => $need(['privacy' => 'correo de privacidad']),
            'mfa' => $flag($noMfa === 0, $noMfa === 1 ? '1 persona sin activarla' : "{$noMfa} personas sin activarla"),
            'remote_backup' => $this->remoteBackup(),
            'restore_test' => array_values(array_map(fn ($t) => $t['label'],
                array_filter(app(BackupRestoreTestService::class)->status()['targets'], fn ($t) => $t['overdue'] || $t['last_status'] === 'failed'))),
            'sat_form' => $flag(! SatFormsController::review()['due'], 'revisar si salió una norma nueva'),
            'whatsapp' => $need(['whatsapp' => 'número de WhatsApp']),
            'calendar' => $flag(Providers::live('google') || Providers::live('microsoft'), 'conectar uno de los dos'),
            'ai' => $flag(Providers::live('ai'), 'encenderlo'),
            'testimonials' => $flag($testimonials > 0, 'publicar uno real'),
            'captcha' => $flag(Providers::live('captcha'), 'encenderlo'),
            'antivirus' => $flag(trim((string) config('escudo.antivirus.host')) !== '' || Providers::live('antivirus'), 'encenderlo'),
        ];
    }

    /** Correo listo: el proveedor del panel en vivo o un servidor SMTP propio en la configuración (Mailpit es solo de pruebas). */
    private function mailReady(): bool
    {
        $host = trim((string) config('mail.mailers.smtp.host'));

        return Providers::live('email') || (config('mail.default') === 'smtp' && $host !== '' && ! str_contains($host, 'mailpit') && ! in_array($host, ['localhost', '127.0.0.1'], true));
    }

    private function remoteBackup(): array
    {
        $r = app(BackupService::class)->status()['remote'];

        return match (true) {
            ! $r['configured'] => ['elegir dónde guardarla'],
            $r['last_status'] === 'failed' => ['la última subida falló'],
            $r['last_upload_at'] === null => ['subir la primera copia'],
            default => [],
        };
    }

    private function db()
    {
        return DB::connection('platform');
    }
}
