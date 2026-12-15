<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 5 · SCR-WEB-25: la respuesta al reclamo puede llevar un archivo adjunto (answer_file_id). La
 * guarda de la hoja (trg_consumer_complaints_guard, del esquema base) no deja cambiar columnas nuevas: se reemplaza por una
 * copia que además permite fijar el adjunto una sola vez (al responder) y nunca cambiarlo después.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table consumer_complaints add column if not exists answer_file_id uuid');
        DB::statement(<<<'SQL'
            create or replace function trg_consumer_complaints_guard_v2() returns trigger language plpgsql as $$
            DECLARE
              free text[] := ARRAY['status', 'extended_until', 'extension_reason', 'assigned_to', 'response_text', 'response_channel',
                                   'answered_at', 'answered_by', 'closed_at', 'closed_by', 'acknowledgment_sent_at', 'related_account_id',
                                   'updated_at', 'updated_by', 'answer_file_id'];
            BEGIN
              IF (to_jsonb(NEW) - free) IS DISTINCT FROM (to_jsonb(OLD) - free) THEN
                RAISE EXCEPTION 'La hoja % no se modifica: solo cambian estado, prórroga, asignación y respuesta', OLD.complaint_code
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF OLD.status = 'closed' THEN
                RAISE EXCEPTION 'La hoja % está cerrada', OLD.complaint_code USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NEW.status <> OLD.status AND NOT (
                   (OLD.status = 'received' AND NEW.status IN ('in_progress', 'extended', 'answered')) OR
                   (OLD.status = 'in_progress' AND NEW.status IN ('extended', 'answered')) OR
                   (OLD.status = 'extended' AND NEW.status = 'answered') OR
                   (OLD.status = 'answered' AND NEW.status = 'closed')) THEN
                RAISE EXCEPTION 'Transición no permitida en la hoja %: % → %', OLD.complaint_code, OLD.status, NEW.status
                  USING ERRCODE = 'check_violation';
              END IF;
              IF OLD.answered_at IS NOT NULL AND (NEW.response_text IS DISTINCT FROM OLD.response_text OR NEW.answered_at IS DISTINCT FROM OLD.answered_at) THEN
                RAISE EXCEPTION 'La respuesta de la hoja % ya fue emitida', OLD.complaint_code USING ERRCODE = 'insufficient_privilege';
              END IF;
              -- El adjunto de la respuesta se fija una sola vez (junto con la respuesta) y no cambia después.
              IF OLD.answer_file_id IS NOT NULL AND NEW.answer_file_id IS DISTINCT FROM OLD.answer_file_id THEN
                RAISE EXCEPTION 'El adjunto de la respuesta de la hoja % ya fue emitido', OLD.complaint_code USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF OLD.answer_file_id IS NULL AND NEW.answer_file_id IS NOT NULL AND NEW.status NOT IN ('answered') THEN
                RAISE EXCEPTION 'El adjunto se registra al responder la hoja %', OLD.complaint_code USING ERRCODE = 'check_violation';
              END IF;
              IF OLD.extended_until IS NOT NULL AND NEW.extended_until IS DISTINCT FROM OLD.extended_until THEN
                RAISE EXCEPTION 'La hoja % ya fue prorrogada una vez', OLD.complaint_code USING ERRCODE = 'check_violation';
              END IF;
              RETURN NEW;
            END $$
        SQL);
        DB::statement('drop trigger if exists trg_consumer_complaints_guard on consumer_complaints');
        DB::statement('create trigger trg_consumer_complaints_guard before update on consumer_complaints for each row execute function trg_consumer_complaints_guard_v2()');
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists trg_consumer_complaints_guard on consumer_complaints');
        DB::statement('create trigger trg_consumer_complaints_guard before update on consumer_complaints for each row execute function trg_consumer_complaints_guard()');
        DB::statement('drop function if exists trg_consumer_complaints_guard_v2()');
        DB::statement('alter table consumer_complaints drop column if exists answer_file_id');
    }
};
