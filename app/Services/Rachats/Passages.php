<?php

namespace App\Services\Rachats;

use App\Models\Setting;
use App\Services\Telegram;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Journal des passages réels de la veille (rachats:veille, hors simulation) : ligne d'état du résumé
 * du lundi, et alerte immédiate sur le bot Lucan Rachats quand la veille échoue ou n'a pas tourné.
 */
class Passages
{
    private const KEY = 'rachats.veille.passages';

    private const KEEP = 60;

    public function __construct(private RachatsBot $bot) {}

    /** Passage terminé ; $errors : erreurs journalisées pendant le passage (une source, une cible…). */
    public function succeeded(int $errors, float $cost): void
    {
        $this->record(['statut' => 'ok', 'erreurs' => $errors, 'cout_usd' => round($cost, 4)]);
    }

    public function failed(Throwable $e): void
    {
        $this->record(['statut' => 'echec', 'erreurs' => 1, 'message' => mb_substr($e->getMessage(), 0, 300)]);
        $this->bot->send('🛑 <b>La veille Rachat a échoué</b> : '.Telegram::e(str($e->getMessage())->limit(300)));
    }

    /** Contrôle du matin : aucune trace d'un passage aujourd'hui → alerte. */
    public function checkToday(): bool
    {
        $today = collect($this->all())->first(fn ($p) => Carbon::parse($p['date'])->isToday());
        if ($today !== null) {
            return true;
        }
        $this->bot->send("🛑 <b>La veille Rachat n'a pas tourné ce matin</b> (aucun passage enregistré aujourd'hui).");

        return false;
    }

    /** « veille passée X jours sur 7, Y erreurs » */
    public function weekState(): string
    {
        // Les 7 derniers jours glissants : le lundi à 08:00, du mardi matin au passage de ce lundi.
        $week = collect($this->all())->filter(fn ($p) => Carbon::parse($p['date'])->gt(now()->subDays(7)));
        $days = $week->where('statut', 'ok')->map(fn ($p) => substr($p['date'], 0, 10))->unique()->count();

        return "Veille passée {$days} jours sur 7, ".$week->sum('erreurs').' erreur(s).';
    }

    /** @return list<array{date: string, statut: string, erreurs: int}> */
    private function all(): array
    {
        return (array) Setting::get(self::KEY, []);
    }

    private function record(array $passage): void
    {
        Setting::put(self::KEY, array_slice([...$this->all(), ['date' => now()->toDateTimeString()] + $passage], -self::KEEP));
    }
}
