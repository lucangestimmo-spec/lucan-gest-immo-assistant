<?php

namespace App\Services\Brief;

use App\Models\Setting;
use App\Services\Brief\Sources\AssistantHealthSource;
use App\Services\Brief\Sources\FinanceSource;
use App\Services\Brief\Sources\MacSource;
use App\Services\Brief\Sources\TasksSource;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Brief du matin (docs/briefs/reponse.md) : remplace le point du jour, envoyé à 7 h 30 et
 * donné par /jour. Six sections numérotées, chacune absente si elle est vide ; chaque source
 * est isolée et une source en panne donne un avertissement. « La nuit » couvre la période
 * depuis le brief précédent (Setting brief.last_sent_at).
 */
class MorningBrief
{
    private const TITLES = [1 => 'Tâches', 2 => 'À payer', 3 => 'Obligations et garanties à 30 jours', 4 => 'En attente de ta part', 5 => 'La nuit', 6 => 'Trésorerie'];

    /** Ordre des sources dans chaque section. */
    private const ORDER = [
        1 => ['tasks'],
        2 => ['mac', 'finance'],
        3 => ['finance', 'mac'],
        4 => ['assistant', 'mac', 'finance'],
        5 => ['mac', 'assistant', 'finance'],
        6 => ['finance'],
    ];

    private const SOURCE_NAMES = ['tasks' => 'Tâches', 'assistant' => 'Assistant', 'finance' => 'Lucan Finance', 'mac' => 'Mac'];

    public function __construct(
        private TasksSource $tasks,
        private AssistantHealthSource $assistant,
        private FinanceSource $finance,
        private MacSource $mac,
    ) {}

    public function render(?Carbon $now = null): string
    {
        $now ??= now();
        $since = $this->since($now);

        $parts = [];
        $warnings = [];
        foreach ($this->sources($now, $since) as $key => $collect) {
            try {
                $parts[$key] = $collect();
                array_push($warnings, ...$parts[$key]->warnings);
            } catch (Throwable $e) {
                report($e);
                $warnings[] = '⚠️ '.self::SOURCE_NAMES[$key].' : erreur pendant la lecture, sections concernées incomplètes';
            }
        }

        $blocks = [];
        foreach (self::ORDER as $section => $keys) {
            $lines = [];
            foreach ($keys as $key) {
                array_push($lines, ...($parts[$key]->sections[$section] ?? []));
            }
            if ($lines !== []) {
                $blocks[] = "<b>{$section}. ".self::TITLES[$section]."</b>\n".implode("\n", $lines);
            }
        }

        if ($blocks === [] && $warnings === []) {
            return 'Rien à signaler ce matin.';
        }

        return implode("\n\n", array_filter([
            '<b>Brief du '.$now->translatedFormat('l j F').'</b>',
            ...$blocks,
            implode("\n", $warnings),
        ]));
    }

    /** Après l'envoi de 7 h 30 seulement : /jour ne déplace pas le début de « la nuit ». */
    public function markSent(?Carbon $now = null): void
    {
        Setting::put('brief.last_sent_at', ($now ?? now())->toIso8601String());
    }

    public function since(Carbon $now): Carbon
    {
        $last = Setting::get('brief.last_sent_at');
        if (is_string($last) && $last !== '') {
            return Carbon::parse($last)->setTimezone($now->getTimezone());
        }
        [$hour, $minute] = array_map('intval', explode(':', (string) config('assistant.brief.night_starts_at', '19:00')));

        return $now->copy()->subDay()->setTime($hour, $minute);
    }

    /** @return array<string, callable(): BriefPart> */
    private function sources(Carbon $now, Carbon $since): array
    {
        return [
            'tasks' => fn () => $this->tasks->collect($now),
            'assistant' => fn () => $this->assistant->collect($since),
            'finance' => fn () => $this->finance->collect($now),
            'mac' => fn () => $this->mac->collect($now, $since),
        ];
    }
}
