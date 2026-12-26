<?php

namespace App\Core\Support;

use Illuminate\Support\Facades\DB;

/** Días hábiles de Perú: de lunes a viernes, sin los feriados nacionales no laborables del catálogo (holidays). */
final class BusinessDays
{
    public static function is(\DateTimeInterface $d): bool
    {
        if ((int) $d->format('N') >= 6) {
            return false;
        }

        return ! DB::selectOne("select 1 as ok from holidays where holiday_on = ? and is_non_working and scope = 'national' and deleted_at is null", [$d->format('Y-m-d')]);
    }

    /** Último día hábil anterior a esa fecha (Y-m-d). */
    public static function before(string $day): string
    {
        $d = new \DateTimeImmutable($day);
        do {
            $d = $d->modify('-1 day');
        } while (! self::is($d));

        return $d->format('Y-m-d');
    }
}
