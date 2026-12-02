<?php

namespace App\Services\Rachats;

use App\Models\Setting;

/**
 * Liste de surveillance : les sociétés de la config, plus celles ajoutées par /surveiller ou [Suivre] (en base).
 */
class Watchlist
{
    private const KEY = 'rachats.surveillance';

    /** @return array<string, string> SIREN → nom */
    public function all(): array
    {
        $watched = [];
        foreach ([(array) config('veille_entreprises.surveillance'), (array) Setting::get(self::KEY, [])] as $list) {
            foreach ($list as $siren => $name) {
                $watched[(string) $siren] ??= (string) $name;
            }
        }

        return $watched;
    }

    public function has(?string $siren): bool
    {
        return $siren !== null && array_key_exists($siren, $this->all());
    }

    public function name(string $siren): ?string
    {
        return $this->all()[$siren] ?? null;
    }

    public function note(string $siren): ?string
    {
        return config("veille_entreprises.surveillance_notes.{$siren}");
    }

    /** @return bool false si la société était déjà surveillée */
    public function add(string $siren, string $name): bool
    {
        if ($this->has($siren)) {
            return false;
        }
        $added = (array) Setting::get(self::KEY, []);
        $added[$siren] = $name;
        Setting::put(self::KEY, $added);

        return true;
    }
}
