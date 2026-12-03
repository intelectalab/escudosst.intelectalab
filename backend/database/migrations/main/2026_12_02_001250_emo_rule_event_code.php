<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-EMO §10: la regla sembrada se llamaba «emo.fitness_expiring» y el aviso que se envía es «emo.expiring», así que la
 * configuración de esa regla por empresa (canales, anticipación, destinatarios) no se aplicaba. Se unifica en «emo.expiring».
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->rename('emo.fitness_expiring', 'emo.expiring');
    }

    public function down(): void
    {
        $this->rename('emo.expiring', 'emo.fitness_expiring');
    }

    private function rename(string $from, string $to): void
    {
        $p = DB::connection('platform');
        if (! $p->selectOne('select 1 as ok from notification_rules where company_id is null and event_code = ?', [$to])) {
            $p->update('update notification_rules set event_code = ? where company_id is null and event_code = ?', [$to, $from]);
        }
        $app = DB::connection('pgsql');
        foreach ($p->select('select id from companies') as $c) {
            $app->transaction(function () use ($app, $c, $from, $to) {
                $app->select("select set_config('app.company_id', ?, true)", [$c->id]);
                if (! $app->selectOne('select 1 as ok from notification_rules where company_id = ? and event_code = ?', [$c->id, $to])) {
                    $app->update('update notification_rules set event_code = ? where company_id = ? and event_code = ?', [$to, $c->id, $from]);
                }
            });
        }
    }
};
