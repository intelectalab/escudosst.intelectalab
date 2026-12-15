<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M-COM estados de elections: la elección puede guardarse en borrador antes de publicar la convocatoria (draft → convened). */
return new class extends Migration
{
    public function up(): void
    {
        $c = DB::selectOne("select conname from pg_constraint where conrelid = 'elections'::regclass and contype = 'c' and pg_get_constraintdef(oid) like '%nominations_open%'");
        if ($c) {
            DB::statement('alter table elections drop constraint "'.$c->conname.'"');
        }
        DB::statement("alter table elections add constraint elections_status_check check (status in ('draft', 'convened', 'nominations_open', 'nominations_closed', 'voting_open', 'voting_closed', 'results_published', 'certified', 'annulled', 'cancelled'))");
    }

    public function down(): void {}
};
