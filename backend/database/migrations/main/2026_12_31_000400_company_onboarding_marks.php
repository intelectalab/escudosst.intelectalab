<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Primeros pasos de la empresa: los que alguien marcó a mano con «Ya lo hice» ({"users": {"by": uuid, "at": fecha}}). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table companies add column if not exists onboarding_marks jsonb not null default '{}'::jsonb");
    }

    public function down(): void
    {
        DB::statement('alter table companies drop column if exists onboarding_marks');
    }
};
