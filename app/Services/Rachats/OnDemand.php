<?php

namespace App\Services\Rachats;

use App\Jobs\DigCompany;
use App\Models\AcquisitionTarget;
use App\Services\Rachats\Sources\RechercheEntreprises;
use App\Services\Telegram;

/**
 * Demandes de Guillaume par nom ou SIREN (/fouiller, /surveiller, Chef) : la société est retrouvée,
 * ou un choix est proposé en boutons sur le bot Lucan Rachats. Les messages partent sur ce bot ;
 * le texte renvoyé sert de réponse au Chef.
 */
class OnDemand
{
    public function __construct(private RechercheEntreprises $companies, private RachatsBot $bot, private Watchlist $watchlist) {}

    public function dig(string $query): string
    {
        $query = trim($query);
        // Numéro de cible (« 12 » ou « #12 ») : fouillée telle quelle.
        if (preg_match('/^#?(\d{1,8})$/', $query, $m) && ($target = AcquisitionTarget::find((int) $m[1]))) {
            return $this->startDig($target->siren, $target);
        }

        return $this->resolve($query, 'rf', 'fouiller', fn (array $company) => $this->startDig($company['siren']));
    }

    public function watch(string $query): string
    {
        return $this->resolve(trim($query), 'rs', 'surveiller', fn (array $company) => $this->addToWatchlist($company['siren'], $company['name']));
    }

    /** Fouille d'une société choisie (SIREN) ou d'une cible connue : en file d'attente, résultat sur le bot. */
    public function startDig(?string $siren, ?AcquisitionTarget $target = null): string
    {
        $target ??= $siren !== null ? AcquisitionTarget::where('siren', $siren)->first() : null;
        DigCompany::dispatch($target?->id, $target ? null : $siren);
        $text = '🔎 Fouille de '.Telegram::e($target ? "#{$target->id} {$target->name}" : $siren).' lancée : résultat ici dans quelques minutes (au plus '
            .number_format((float) config('veille_entreprises.fouille.max_usd'), 2, ',', ' ').' $).';
        $this->bot->send($text);

        return strip_tags($text);
    }

    public function addToWatchlist(string $siren, ?string $name = null): string
    {
        $name ??= $this->companies->company($siren)['name'] ?? $siren;
        $text = $this->watchlist->add($siren, $name)
            ? '👁 '.Telegram::e($name)." ({$siren}) ajoutée à la liste de surveillance : alerte à chaque publication BODACC."
            : Telegram::e($this->watchlist->name($siren) ?? $name)." ({$siren}) est déjà surveillée.";
        $this->bot->send($text);

        return strip_tags($text);
    }

    /** Une seule société : action directe ; plusieurs : boutons de choix ; aucune : message. */
    private function resolve(string $query, string $prefix, string $verb, callable $action): string
    {
        if ($query === '') {
            $this->bot->send("Indique un nom ou un SIREN, par exemple /{$verb} Comolive.");

            return 'Nom ou SIREN manquant.';
        }
        $digits = preg_replace('/\s+/', '', $query);
        $found = preg_match('/^\d{9}$/', $digits)
            ? array_filter([$this->companies->company($digits)])
            : $this->companies->search($query);

        if (count($found) === 1) {
            return $action(array_values($found)[0]);
        }
        if ($found === []) {
            $this->bot->send('Aucune société active trouvée pour « '.Telegram::e($query).' ».');

            return "Aucune société trouvée pour « {$query} ».";
        }

        $buttons = array_map(fn (array $c) => [[
            'text' => str($c['name'])->limit(40).' ('.($c['department'] ?? '?').') '.$c['siren'],
            'callback_data' => "{$prefix}:{$c['siren']}",
        ]], array_values($found));
        $this->bot->send('Plusieurs sociétés pour « '.Telegram::e($query)." » : laquelle {$verb} ?", $buttons);

        return 'Plusieurs sociétés possibles : choix proposé sur le bot Lucan Rachats.';
    }
}
