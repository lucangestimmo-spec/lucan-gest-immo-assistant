<?php

namespace App\Services\Brief\Sources;

use App\Models\MacSnapshot;
use App\Services\Brief\BriefPart;
use App\Services\Brief\Format;
use App\Services\Telegram;
use Illuminate\Support\Carbon;

/**
 * Dernier instantané poussé par le Mac (le brief ne joint jamais le Mac). Section 2 : factures à
 * payer ; 3 : garanties ; 4 : compteurs des bots ; 5 : bugs, erreurs, index Papiers.
 * Les bugs sont comptés « depuis le dernier envoi accepté » : on additionne donc tous les
 * instantanés reçus depuis le brief précédent.
 */
class MacSource
{
    public function collect(Carbon $now, Carbon $since): BriefPart
    {
        $part = new BriefPart;
        $snapshot = MacSnapshot::latestReceived();
        if ($snapshot === null) {
            return $part->warn('⚠️ Mac : aucune nouvelle (sections 2, 3, 4 et 5 incomplètes)');
        }
        if ($snapshot->received_at->lt($now->copy()->subMinutes((int) config('assistant.mac_snapshot.stale_after_minutes', 90)))) {
            $part->warn('⚠️ Mac : dernières nouvelles '.$this->at($snapshot->received_at, $now).' (sections 2, 3, 4 et 5 peut-être incomplètes)');
        }
        $data = $snapshot->payload;

        $this->payments($part, $data['a_payer'] ?? [], $now);
        $this->warranties($part, $data['garanties'] ?? [], $now);
        $this->counters($part, $data['a_valider'] ?? []);
        $this->bugs($part, $since);
        $this->health($part, $data['sante'] ?? [], $snapshot->generated_at);
        $index = $data['sauvegardes']['index_papiers'] ?? null;
        if ($index !== null && $index['statut'] !== 'ok') {
            $part->add(5, '⚠️ Index Papiers : échec'.(isset($index['le']) ? ' '.$this->at(Carbon::parse($index['le']), $now) : ''));
        }

        return $part;
    }

    /** Statuts actifs du registre, échéance à J+7 au plus ou dépassée ; « payée déclarée » n'est plus à payer. */
    private function payments(BriefPart $part, array $rows, Carbon $now): void
    {
        $limit = $now->copy()->addDays((int) config('assistant.brief.payments_days', 7))->toDateString();
        $rows = array_filter($rows, fn ($r) => in_array($r['statut'], ['a_payer', 'prelevement', 'question'], true) && $r['echeance'] <= $limit);
        usort($rows, fn ($a, $b) => $a['echeance'] <=> $b['echeance']);

        foreach ($rows as $r) {
            $late = $r['echeance'] < $now->toDateString();
            $line = Telegram::e($r['emetteur']).' : '.(($r['montant'] ?? null) === null ? 'montant ?' : Format::euros($r['montant']))
                .($r['echeance_estimee'] ? ' vers le ' : ' le ').Format::day($r['echeance'])
                .match ($r['statut']) {
                    'prelevement' => ' (prélèvement)',
                    'question' => ' (payée ?)',
                    default => '',
                }
            .($r['organisation'] === 'pro' ? ' — pro' : '');
            $part->add(2, ($late ? '⚠️ ' : '• ').$line.($late ? ' : échéance passée' : ''));
        }
    }

    private function warranties(BriefPart $part, array $rows, Carbon $now): void
    {
        $limit = $now->copy()->addDays((int) config('assistant.brief.warranties_days', 30))->toDateString();
        $rows = array_filter($rows, fn ($r) => $r['fin'] >= $now->toDateString() && $r['fin'] <= $limit);
        usort($rows, fn ($a, $b) => $a['fin'] <=> $b['fin']);

        foreach ($rows as $r) {
            $part->add(3, '• Garantie '.Telegram::e($r['produit']).(! empty($r['emetteur']) ? ' ('.Telegram::e($r['emetteur']).')' : '').' : fin le '.Format::day($r['fin']));
        }
    }

    private function counters(BriefPart $part, array $c): void
    {
        $lines = [
            'Factures pro à valider' => $c['factures_pro']['a_valider'] ?? 0,
            'Factures pro : fournisseur à choisir' => $c['factures_pro']['a_choisir'] ?? 0,
            'Factures pro à passer en perso' => $c['factures_pro']['vers_perso'] ?? 0,
            'Factures pro : envoi interrompu, à vérifier à la main' => $c['factures_pro']['envoi_en_cours'] ?? 0,
            'Envois Finance (Lucan) à confirmer' => $c['envois_finance']['lucan']['a_confirmer'] ?? 0,
            'Envois Finance (Lucan) en erreur' => $c['envois_finance']['lucan']['erreur'] ?? 0,
            'Envois Finance (Foyer) à confirmer' => $c['envois_finance']['foyer']['a_confirmer'] ?? 0,
            'Envois Finance (Foyer) en erreur' => $c['envois_finance']['foyer']['erreur'] ?? 0,
            'Papiers à confirmer' => $c['papiers']['a_confirmer'] ?? 0,
            'Papiers : questions en attente' => ($c['papiers']['questions'] ?? 0) + ($c['sous_dossiers'] ?? 0),
            'Papiers : lectures en erreur' => $c['papiers']['erreur_lecture'] ?? 0,
            'Factures perso « payée ? »' => $c['a_payer_question'] ?? 0,
        ];
        foreach ($lines as $label => $n) {
            if ((int) $n > 0) {
                $part->add(4, "• {$label} : {$n}");
            }
        }
    }

    private function bugs(BriefPart $part, Carbon $since): void
    {
        $totals = [];
        foreach (MacSnapshot::where('received_at', '>', $since)->get() as $snapshot) {
            foreach ($snapshot->payload['bugs'] ?? [] as $b) {
                $totals[$b['app']]['nombre'] = ($totals[$b['app']]['nombre'] ?? 0) + (int) $b['nombre'];
                $totals[$b['app']]['critiques'] = ($totals[$b['app']]['critiques'] ?? 0) + (int) $b['critiques'];
            }
        }
        $totals = array_filter($totals, fn ($t) => $t['nombre'] > 0);
        if ($totals === []) {
            return;
        }
        ksort($totals);
        $part->add(5, '• Bugs : '.implode(', ', array_map(
            fn ($app, $t) => Telegram::e($app)." {$t['nombre']}".($t['critiques'] > 0 ? ", dont {$t['critiques']} critique".($t['critiques'] > 1 ? 's' : '') : ''),
            array_keys($totals), $totals,
        )));
    }

    private function health(BriefPart $part, array $health, Carbon $generatedAt): void
    {
        foreach ($health['echecs'] ?? [] as $e) {
            if ((int) $e['echecs'] > 0) {
                $part->add(5, '• Mac : '.Telegram::e($e['commande'])." en échec ({$e['echecs']} fois)");
            }
        }
        $lastSort = $health['dernier_tri_reussi'] ?? null;
        $limit = $generatedAt->copy()->subMinutes((int) config('assistant.brief.sort_stale_minutes', 60));
        if ($lastSort === null || Carbon::parse($lastSort)->lt($limit)) {
            $part->add(5, '⚠️ Tri des mails : '.($lastSort ? 'aucune réussite depuis '.$this->at(Carbon::parse($lastSort), $generatedAt) : 'jamais réussi'));
        }
        foreach ($health['finance_echecs_consecutifs'] ?? [] as $org => $n) {
            if ((int) $n > 0) {
                $part->add(5, '• File Finance ('.($org === 'foyer' ? 'Foyer' : 'Lucan').") : {$n} échec(s) d'affilée");
            }
        }
    }

    /** « à 03:30 », ou « le 28/11 à 03:30 ». */
    private function at(Carbon $at, Carbon $now): string
    {
        $moment = Format::moment($at->toIso8601String(), $now);

        return str_starts_with($moment, 'le ') ? $moment : "à {$moment}";
    }
}
