<?php

namespace App\Services\Brief\Sources;

use App\Services\Brief\BriefPart;
use App\Services\Brief\Format;
use App\Services\LucanFinance;
use App\Services\Telegram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lucan Finance, un appel par organisation. Les sociétés masquées (BRIEF_SOCIETES_MASQUEES)
 * n'apparaissent pas en trésorerie, ni dans son total. Section 2 : échéances de prêt ; 3 : obligations
 * bancaires ; 4 : compteurs « à traiter » ; 5 : sauvegarde (jeton pro) ; 6 : trésorerie.
 * Une organisation injoignable donne un avertissement, jamais « rien à signaler ».
 */
class FinanceSource
{
    private const LABELS = ['pro' => 'pro', 'foyer' => 'Foyer'];

    public function __construct(private LucanFinance $finance) {}

    public function collect(Carbon $now): BriefPart
    {
        $part = new BriefPart;
        $organizations = $this->finance->organizations();
        if ($organizations === []) {
            return $part->warn('⚠️ Lucan Finance : aucun jeton configuré (sections 2, 3, 4, 5 et 6 incomplètes)');
        }

        $obligations = [];
        $totals = [];
        foreach ($organizations as $org) {
            try {
                $data = $this->finance->brief($org);
            } catch (Throwable) {
                $sections = $org === 'pro' ? [2, 3, 4, 5, 6] : [2, 3, 4, 6];
                $part->warn('⚠️ Lucan Finance ('.self::LABELS[$org].') injoignable : sections '.Format::sections($sections).' incomplètes');

                continue;
            }
            $suffix = $org === 'foyer' ? ' (Foyer)' : '';

            foreach ($data['echeances'] as $e) {
                $part->add(2, $this->installment($e, $now));
            }
            foreach ($data['obligations'] as $o) {
                $obligations[] = $o;
            }
            $part->addMany(4, $this->counters((array) $data['a_traiter'], $suffix));
            if ($org === 'pro') {
                $part->add(5, $this->backup($data['sauvegarde'] ?? null, $now));
            }
            $companies = array_values(array_filter($data['tresorerie'], fn ($c) => ! $this->isHidden((string) $c['societe'])));
            if ($companies !== []) {
                [$lines, $totals[$org]] = $this->treasury($companies, $org, $now);
                $part->addMany(6, $lines);
            }
        }

        // Obligations des deux organisations : les dépassées d'abord, puis par date.
        usort($obligations, fn ($a, $b) => [! $a['en_retard'], $a['echeance']] <=> [! $b['en_retard'], $b['echeance']]);
        foreach ($obligations as $o) {
            $part->add(3, $this->obligation($o));
        }

        if ($totals !== []) {
            // « Total pro : 52 300 € · Foyer : 7 900 € »
            $part->add(6, 'Total '.implode(' · ', array_map(fn ($org) => self::LABELS[$org].' : '.Format::roundEuros($totals[$org]), array_keys($totals))));
        }

        return $part;
    }

    private function installment(array $e, Carbon $now): string
    {
        $line = 'Prêt '.Telegram::e($e['pret']).' : '.Format::euros($e['total']).' le '.Format::day($e['date'])
            .($e['societe'] ? ' ('.Telegram::e($e['societe']).')' : '');

        return match ($e['statut']) {
            'manquante' => '⚠️ '.$line.' : prélèvement non trouvé',
            'ecart' => '⚠️ '.$line.' : prélevé pour un autre montant',
            default => '• '.$line.($e['date'] < $now->toDateString() ? ' : pas encore vu sur un relevé' : ''),
        };
    }

    private function obligation(array $o): string
    {
        $who = Telegram::e(implode(', ', array_filter([$o['pret'] ?? null, $o['societe'] ?? null])));
        $label = Telegram::e($o['libelle']).($who !== '' ? " ({$who})" : '');

        return $o['en_retard']
            ? "⚠️ {$label} : en retard depuis le ".Format::day($o['echeance'])
            : "• {$label} : avant le ".Format::day($o['echeance']);
    }

    /** @return list<string> */
    private function counters(array $counters, string $suffix): array
    {
        $labels = [
            'factures_a_verifier' => 'factures à vérifier',
            'a_categoriser' => 'opérations à catégoriser',
            'apports_a_attribuer' => 'apports à attribuer',
            'avances_a_revoir' => 'avances à revoir',
        ];
        $lines = [];
        foreach ($labels as $key => $label) {
            $n = (int) ($counters[$key] ?? 0);
            if ($n > 0) {
                $lines[] = "• Finance{$suffix} : {$n} {$label}";
            }
        }

        return $lines;
    }

    private function backup(?array $backup, Carbon $now): string
    {
        $status = $backup['statut'] ?? 'inconnu';
        $at = isset($backup['le']) ? Format::moment($backup['le'], $now) : null;

        return match (true) {
            $status === 'ok' && ! ($backup['perimee'] ?? false) => "• Sauvegarde Lucan Finance : OK {$this->when($at)}",
            $status === 'ok' => "⚠️ Sauvegarde Lucan Finance : dernière réussie {$this->when($at)} (cron manqué ?)",
            $status === 'echec' => "⚠️ Sauvegarde Lucan Finance : ÉCHEC {$this->when($at)}",
            default => '⚠️ Sauvegarde Lucan Finance : journal illisible',
        };
    }

    private function when(?string $at): string
    {
        return $at === null ? '' : (str_starts_with($at, 'le ') ? $at : "à {$at}");
    }

    /**
     * Pro : une ligne par société, disponible et placé entre parenthèses. Foyer : une ligne par
     * compte (nom du compte, jamais l'IBAN). Total = somme du disponible.
     *
     * @return array{0: list<string>, 1: float}
     */
    private function treasury(array $companies, string $org, Carbon $now): array
    {
        $lines = [];
        $total = 0.0;
        foreach ($companies as $c) {
            $total += (float) $c['disponible'];
            if ($org === 'foyer') {
                foreach ($c['comptes'] ?? [] as $a) {
                    $lines[] = '• Foyer — '.Telegram::e($a['libelle']).' : '.Format::roundEuros($a['solde']).' ('.$this->statement($a['dernier_releve'] ?? null, $now).')';
                }

                continue;
            }
            $details = array_filter([
                (float) $c['place'] != 0.0 ? 'placé '.Format::roundEuros($c['place']) : null,
                $this->statement($c['dernier_releve'] ?? null, $now),
            ]);
            $lines[] = '• '.Telegram::e($c['societe']).' : '.Format::roundEuros($c['disponible']).' ('.implode(', ', $details).')'
                .(! empty($c['sous_seuil']) ? ' ⚠️ sous le seuil de '.Format::roundEuros($c['seuil']) : '');
        }

        return [$lines, $total];
    }

    /** « relevé du 26/11 » ; ⚠️ s'il date de plus de statement_stale_days jours, ou s'il n'y en a aucun. */
    private function statement(?string $date, Carbon $now): string
    {
        if (! $date) {
            return '⚠️ aucun relevé';
        }
        $stale = Carbon::parse($date)->lt($now->copy()->startOfDay()->subDays((int) config('assistant.brief.statement_stale_days', 30)));

        return ($stale ? '⚠️ ' : '').'relevé du '.Format::day($date);
    }

    /** Sociétés masquées de la trésorerie (BRIEF_SOCIETES_MASQUEES), sans tenir compte de la casse ni des accents. */
    private function isHidden(string $company): bool
    {
        $key = fn (string $name) => Str::of($name)->ascii()->lower()->squish()->value();

        return in_array($key($company), array_map($key, (array) config('assistant.brief.hidden_companies')), true);
    }
}
