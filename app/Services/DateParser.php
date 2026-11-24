<?php

namespace App\Services;

/**
 * Transforme « lundi 10h », « 3 décembre », « dans 2 semaines » en date précise.
 */
class DateParser
{
    public function __construct(private Claude $claude) {}

    /** @return array{date: ?string, time: ?string} */
    public function parse(string $text): array
    {
        $now = now();

        $result = $this->claude->json(
            'date-parser',
            config('assistant.anthropic.model_fast'),
            "Tu convertis une expression de date en français en date précise.\n"
            .'Format : {"date": "YYYY-MM-DD" ou null, "time": "HH:MM" ou null}.'."\n"
            ."Un jour de la semaine seul désigne le prochain à venir (jamais aujourd'hui). "
            .'Sans heure mentionnée, time = null. Sans date compréhensible, date = null.',
            "Maintenant : {$now->translatedFormat('l d F Y H:i')} ({$now->toDateString()}).\nTexte : « {$text} »",
            200,
        );

        $date = is_string($result['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $result['date']) ? $result['date'] : null;
        $time = is_string($result['time'] ?? null) && preg_match('/^\d{1,2}:\d{2}$/', $result['time']) ? $result['time'] : null;

        return ['date' => $date, 'time' => $time];
    }
}
