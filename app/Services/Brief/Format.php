<?php

namespace App\Services\Brief;

use Illuminate\Support\Carbon;

/** Montants et dates du brief, à la française. */
final class Format
{
    /** « 1 245,30 € » */
    public static function euros(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 2, ',', ' ').' €';
    }

    /** « 18 420 € » : soldes, sans les centimes. */
    public static function roundEuros(float|int|string|null $amount): string
    {
        return number_format(round((float) $amount), 0, ',', ' ').' €';
    }

    /** « 05/12 » */
    public static function day(?string $date): string
    {
        return $date ? Carbon::parse($date)->format('d/m') : '?';
    }

    /** « 03:00 », ou « le 28/11 à 03:00 » quand ce n'est pas aujourd'hui. */
    public static function moment(string $iso, Carbon $now): string
    {
        $at = Carbon::parse($iso)->setTimezone(config('assistant.timezone'));

        return $at->isSameDay($now) ? $at->format('H:i') : 'le '.$at->format('d/m').' à '.$at->format('H:i');
    }

    /** « 2, 3 et 6 » */
    public static function sections(array $numbers): string
    {
        $numbers = array_values(array_unique($numbers));
        sort($numbers);
        $last = array_pop($numbers);

        return $numbers ? implode(', ', $numbers).' et '.$last : (string) $last;
    }
}
