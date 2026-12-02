<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Rachats\Sources\Bodacc;
use App\Services\Telegram;
use Illuminate\Support\Carbon;

/**
 * Messages du bot « Lucan Rachats » (étape 6) : alertes immédiates, résumés, fiches.
 * Tout texte venant d'une source ou du modèle passe par Telegram::e().
 */
class Alerts
{
    public function __construct(private RachatsBot $bot, private Watchlist $watchlist) {}

    /** Toute publication BODACC sur une société surveillée ; changement de direction et conciliation signalés. */
    public function watchedPublication(array $notice, ?AcquisitionTarget $target): void
    {
        $siren = (string) $notice['siren'];
        $name = $this->watchlist->name($siren) ?? $notice['name'];
        $title = match (true) {
            Bodacc::isManagementChange($notice) => '👤 Changement de direction',
            $notice['family'] === 'conciliation' && Bodacc::isRetained($notice) => '⚠️ Conciliation homologuée',
            Bodacc::isRetained($notice) => '🚨 Procédure collective',
            default => '📌 Publication BODACC',
        };
        $detail = $notice['judgment'] ?? $notice['change'] ?? $notice['management'] ?? null;
        $note = $this->watchlist->note($siren);

        $this->bot->send(implode("\n", array_filter([
            "<b>{$title}</b> · ".Telegram::e($name)." ({$siren}), société surveillée",
            Telegram::e($notice['family_label']).($detail ? ' : '.Telegram::e(str($detail)->limit(300)) : '').($notice['published_at'] ? ' ('.self::date($notice['published_at']).')' : ''),
            $note ? '<i>'.Telegram::e($note).'</i>' : null,
            $target && in_array($target->type, AcquisitionTarget::FOR_SALE, true) ? "Cible #{$target->id} : analysée au prochain passage de la veille." : null,
            $notice['url'] ? Telegram::e($notice['url']) : null,
        ])), $target ? RachatsBot::targetButtons($target) : null);
    }

    /** Entreprise en difficulté bien notée, avec une date limite d'offre : une seule alerte par cible. */
    public function scored(AcquisitionTarget $target): void
    {
        $deadline = $target->details['fiche']['date_limite_offre'] ?? null;
        if ($target->type !== 'difficulte' || ! $deadline || isset($target->details['alertes']['offre'])
            || (int) $target->score < (int) config('veille_entreprises.alertes.score_min_difficulte')) {
            return;
        }
        $this->remember($target, 'offre');
        $this->bot->send('<b>🔥 Offre de reprise avant le '.self::date($deadline)."</b>\n".$this->summaryCard($target), RachatsBot::targetButtons($target));
    }

    /** Fouille automatique qui révèle un EBE au seuil sur une cible de la zone prioritaire. */
    public function dug(AcquisitionTarget $target): void
    {
        $low = $target->details['fouille']['fourchette']['bas'] ?? null;
        if ($low === null || $low < (int) config('veille_entreprises.alertes.fouille_ebe_min')
            || $target->zone !== config('veille_entreprises.alertes.fouille_zone') || isset($target->details['alertes']['fouille'])) {
            return;
        }
        $this->remember($target, 'fouille');
        $this->bot->send("<b>💎 Fouille : EBE estimé d'au moins ".self::money($low)."</b>\n".$this->summaryCard($target), RachatsBot::targetButtons($target));
    }

    public function digCost(AcquisitionTarget $target, float $cost): void
    {
        $this->bot->send('💸 La fouille de #'.$target->id.' '.Telegram::e($target->name).' a coûté '.number_format($cost, 2, ',', ' ').' $ (alerte au-delà de '
            .number_format((float) config('veille_entreprises.fouille.alerte_cout_usd'), 2, ',', ' ').' $).');
    }

    /** Résultat d'une fouille demandée (/fouiller, bouton, Chef). */
    public function digResult(AcquisitionTarget $target, array $result): void
    {
        $text = '<b>🔎 Fouille</b> : '.Telegram::e($result['ligne']);
        if ($result['statut'] === 'fouillees' && ($summary = $target->details['fouille']['resume'] ?? null)) {
            $text .= "\n".Telegram::e($summary);
        }
        $this->bot->send($text, RachatsBot::targetButtons($target));
    }

    /**
     * Résumé : les meilleures cibles notées depuis $since, une ligne chacune. Sans ligne d'état
     * (résumé quotidien), rien ne part s'il n'y a aucune nouvelle cible.
     *
     * @param  string  $type  difficulte (quotidien) ou a_vendre (hebdomadaire)
     * @param  ?string  $state  ligne d'état ajoutée au résumé, qui part alors toujours
     */
    public function summary(string $type, Carbon $since, ?string $state = null): string
    {
        $targets = AcquisitionTarget::where('type', $type)->whereNotNull('score')->where('status', '!=', 'ecarte')
            ->where('scored_at', '>=', $since)->orderByDesc('score')->get();
        $top = $targets->take((int) config('veille_entreprises.alertes.top_resume'));
        $title = $type === 'difficulte' ? 'Procédures collectives depuis le '.$since->format('d/m') : 'Annonces de cession de la semaine';
        if ($top->isEmpty() && $state === null) {
            return 'aucune nouvelle cible, rien envoyé';
        }

        $body = $top->isEmpty()
            ? "<b>{$title}</b>\nAucune nouvelle cible retenue."
            : "<b>{$title}</b> (top {$top->count()} sur {$targets->count()})\n".$top->map(fn ($t) => '• '.$this->line($t))->implode("\n")
                .($targets->count() > $top->count() ? "\n+ ".($targets->count() - $top->count()).' autre(s) : /rachats' : '');
        $this->bot->send($body.($state !== null ? "\n\n<i>".Telegram::e($state).'</i>' : ''), $top->isEmpty() ? null : RachatsBot::cardButtons($top));

        return "{$top->count()} cible(s)";
    }

    /** Une ligne : nom, secteur, EBE, finançable, potentiel IA, score. */
    public function line(AcquisitionTarget $target): string
    {
        $fiche = (array) ($target->details['fiche'] ?? []);

        return '<b>'.($target->score ?? '–').'</b> · #'.$target->id.' '.Telegram::e($target->name)
            .' — '.Telegram::e(config("veille_entreprises.secteurs.{$target->sector}.libelle") ?? 'secteur inconnu')
            .' — '.$this->ebe($target)
            .' — finançable '.Telegram::e($fiche['financement']['finançable'] ?? '?')
            .' — IA '.($fiche['potentiel_ia'] ?? '?').'/10';
    }

    /** Fiche complète : les colonnes de la Google Sheet, sans les cases vides. */
    public function card(AcquisitionTarget $target): string
    {
        $lines = ['<b>'.Telegram::e($target->name).'</b> · cible #'.$target->id.' · '.Telegram::e(SheetExport::STATUS_LABELS[$target->status] ?? $target->status)];
        foreach (array_combine(SheetExport::TARGET_COLUMNS, SheetExport::targetRow($target)) as $label => $value) {
            if ($value === '' || $value === null || in_array($label, ['N° cible', 'Nom', 'Mis à jour'], true)) {
                continue;
            }
            $lines[] = Telegram::e($label).' : '.Telegram::e(is_int($value) && $value >= 10_000 ? number_format($value, 0, ',', ' ') : (string) $value);
        }

        return implode("\n", $lines);
    }

    private function summaryCard(AcquisitionTarget $target): string
    {
        $fiche = (array) ($target->details['fiche'] ?? []);

        return implode("\n", array_filter([
            $this->line($target),
            isset($fiche['resume']) ? Telegram::e(str($fiche['resume'])->limit(400)) : null,
            $target->url ? Telegram::e($target->url) : null,
        ]));
    }

    private function ebe(AcquisitionTarget $target): string
    {
        $range = $target->details['fiche']['ebe_fourchette'] ?? $target->details['fouille']['fourchette'] ?? null;

        return match (true) {
            $target->ebe !== null => 'EBE '.self::money($target->ebe).($target->accounts_year ? " ({$target->accounts_year})" : ''),
            $range !== null => 'EBE '.self::money($range['bas']).' à '.self::money($range['haut']).' (fouille)',
            default => 'EBE inconnu',
        };
    }

    private function remember(AcquisitionTarget $target, string $alert): void
    {
        $details = (array) $target->details;
        $details['alertes'][$alert] = now()->toDateString();
        $target->update(['details' => $details]);
    }

    public static function money(int|float $amount): string
    {
        return abs($amount) >= 1_000_000
            ? number_format($amount / 1_000_000, 1, ',', ' ').' M€'
            : number_format($amount / 1000, 0, ',', ' ').' k€';
    }

    /** Date lue par le modèle ou la source : affichée telle quelle si elle n'est pas lisible. */
    private static function date(string $date): string
    {
        try {
            return Carbon::parse($date)->format('d/m/Y');
        } catch (\Throwable) {
            return Telegram::e($date);
        }
    }
}
