<?php

namespace App\Modules\COM;

use Illuminate\Support\Facades\DB;

/** Lo que los integrantes avisan o proponen para una reunión programada (committee_meeting_inputs). */
final class MeetingInputs
{
    /** @return array{topics: list<array{id: string, text: string, by: ?string, mine: bool}>, absent: list<string>, mine: bool} */
    public static function of(string $meeting, string $user): array
    {
        $rows = DB::select('select i.id, i.kind, i.body, i.user_id, u.full_name from committee_meeting_inputs i join users u on u.id = i.user_id where i.meeting_id = ? and i.deleted_at is null order by i.created_at', [$meeting]);
        $topics = array_filter($rows, fn ($r) => $r->kind === 'topic');
        $absent = array_filter($rows, fn ($r) => $r->kind === 'absence');

        return [
            'topics' => array_values(array_map(fn ($r) => ['id' => $r->id, 'text' => $r->body, 'by' => $r->full_name, 'mine' => $r->user_id === $user], $topics)),
            'absent' => array_values(array_map(fn ($r) => $r->full_name, $absent)),
            'mine' => (bool) array_filter($absent, fn ($r) => $r->user_id === $user),
        ];
    }

    /** Solo un integrante activo del comité, por su ficha de trabajador vinculada. */
    public static function canReply(string $committee, string $user): bool
    {
        return (bool) DB::selectOne(
            "select 1 as ok from committee_members cm join workers w on w.id = cm.worker_id where cm.committee_id = ? and cm.deleted_at is null and cm.status = 'active'
                and (w.user_id = ? or exists (select 1 from memberships ms where ms.worker_id = w.id and ms.user_id = ? and ms.company_id = w.company_id and ms.status = 'active' and ms.deleted_at is null)) limit 1", [$committee, $user, $user]);
    }
}
