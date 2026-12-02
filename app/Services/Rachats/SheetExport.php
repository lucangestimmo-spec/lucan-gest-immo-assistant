<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Models\Setting;
use App\Services\Rachats\Sources\Bodacc;

/**
 * Étape 5 de la veille Rachat : Google Sheet « Veille entreprises ».
 * - onglet « Veille entreprises » : une ligne par cible notée (à vendre ou à reprendre), triée par score ;
 *   les colonnes de l'agent sont mises à jour, « Statut » et « Mes notes » restent à Guillaume ;
 * - onglet « Surveillance » : les sociétés suivies et leur dernière publication BODACC.
 * Les lignes ne sont jamais supprimées ; chaque ligne est retrouvée par sa clé (n° de cible ou SIREN).
 */
class SheetExport
{
    public const TARGETS = 'Veille entreprises';

    public const WATCHLIST = 'Surveillance';

    /** Colonnes de l'agent, puis celles de Guillaume (jamais réécrites). */
    public const TARGET_COLUMNS = [
        'N° cible', 'Détectée le', 'Score', 'Type', 'Nom', 'SIREN', 'Secteur', 'Sous-secteur', 'Département', 'CA (€)',
        'EBE (€)', 'Source EBE / fourchette', 'Effectif', 'Âge dirigeant', 'Murs', 'Prix (€)', 'Prix max finançable (€)',
        'Finançable', 'Apport nécessaire (€)', 'Dette nette (€)', 'Alertes', 'Potentiel IA', 'Pistes IA', 'Date limite d\'offre',
        'Source', 'Lien', 'Résumé', 'Note de fouille', 'Mis à jour',
    ];

    public const OWNER_COLUMNS = ['Statut', 'Mes notes'];

    public const STATUSES = ['Nouveau', 'À étudier', 'Suivi', 'Écarté', 'Offre déposée'];

    /** Statut en base → libellé de la colonne « Statut ». */
    public const STATUS_LABELS = ['nouveau' => 'Nouveau', 'a_etudier' => 'À étudier', 'suivi' => 'Suivi', 'ecarte' => 'Écarté', 'offre_deposee' => 'Offre déposée'];

    public const WATCH_COLUMNS = ['SIREN', 'Société', 'Note', 'Dernière publication', 'Nature', 'Détail', 'Lien', 'Publications sur 12 mois', 'Mis à jour'];

    public function __construct(private GoogleSheet $sheet, private Bodacc $bodacc, private Watchlist $watchlist) {}

    /** @return array{url: string, ajoutees: int, mises_a_jour: int, surveillance: int} */
    public function run(): array
    {
        $id = $this->sheet->spreadsheetId([
            self::TARGETS => array_merge(self::TARGET_COLUMNS, self::OWNER_COLUMNS),
            self::WATCHLIST => self::WATCH_COLUMNS,
        ]);
        $tabs = $this->sheet->tabIds($id);

        [$added, $updated] = $this->syncTargets($id, $tabs[self::TARGETS]);
        $watched = $this->syncWatchlist($id);

        return ['url' => $this->sheet->url($id), 'ajoutees' => $added, 'mises_a_jour' => $updated, 'surveillance' => $watched];
    }

    /** @return array{0: int, 1: int} lignes ajoutées, lignes mises à jour */
    private function syncTargets(string $id, int $tabId): array
    {
        $targets = AcquisitionTarget::forSale()->whereNotNull('score')->whereNotNull('details->fiche')->orderBy('id')->get();
        $rows = $this->rowsByKey($id, self::TARGETS);
        $lastColumn = $this->column(count(self::TARGET_COLUMNS));
        $added = $updated = 0;
        $next = max([1, ...array_values($rows)]) + 1;
        $writes = [];

        foreach ($targets as $target) {
            $key = (string) $target->id;
            if (isset($rows[$key])) {
                $writes["'".self::TARGETS."'!A{$rows[$key]}:{$lastColumn}{$rows[$key]}"] = [self::targetRow($target)];
                $updated++;
            } else {
                // Nouvelle ligne : statut de la base (« Nouveau » d'ordinaire), puis il appartient à Guillaume.
                $writes["'".self::TARGETS."'!A{$next}"] = [[...self::targetRow($target), self::STATUS_LABELS[$target->status] ?? self::STATUSES[0]]];
                $rows[$key] = $next++;
                $added++;
            }
        }
        $this->sheet->batchValues($id, $writes);

        if ($rows !== []) {
            $statusColumn = count(self::TARGET_COLUMNS);
            $this->sheet->batchUpdate($id, [
                // Tri par score décroissant : les lignes entières bougent, notes et statuts compris.
                ['sortRange' => ['range' => ['sheetId' => $tabId, 'startRowIndex' => 1, 'endRowIndex' => max($rows)],
                    'sortSpecs' => [['dimensionIndex' => 2, 'sortOrder' => 'DESCENDING']]]],
                ['setDataValidation' => ['range' => ['sheetId' => $tabId, 'startRowIndex' => 1, 'endRowIndex' => max($rows), 'startColumnIndex' => $statusColumn, 'endColumnIndex' => $statusColumn + 1],
                    'rule' => ['condition' => ['type' => 'ONE_OF_LIST', 'values' => array_map(fn ($s) => ['userEnteredValue' => $s], self::STATUSES)], 'showCustomUi' => true, 'strict' => false]]],
            ]);
        }

        return [$added, $updated];
    }

    /** Une ligne par société surveillée, réécrite à chaque passage (BODACC gratuit, 12 derniers mois). */
    private function syncWatchlist(string $id): int
    {
        $watchlist = $this->watchlist->all();
        $notes = (array) config('veille_entreprises.surveillance_notes');
        $publications = collect($this->bodacc->publicationsFor(array_map('strval', array_keys($watchlist)), now()->subYear()))->groupBy('siren');
        $rows = $this->rowsByKey($id, self::WATCHLIST);
        $next = max([1, ...array_values($rows)]) + 1;
        $lastColumn = $this->column(count(self::WATCH_COLUMNS));
        $writes = [];

        foreach ($watchlist as $siren => $name) {
            $siren = (string) $siren;
            $last = collect($publications->get($siren, []))->sortByDesc('published_at')->first();
            $row = [
                $siren, $name, $notes[$siren] ?? '', $last['published_at'] ?? '', $last['family_label'] ?? '',
                $last ? (string) ($last['judgment'] ?? $last['change'] ?? $last['management'] ?? '') : '', $last['url'] ?? '',
                count($publications->get($siren, [])), now()->toDateString(),
            ];
            $line = $rows[$siren] ?? $next++;
            $writes["'".self::WATCHLIST."'!A{$line}:{$lastColumn}{$line}"] = [$row];
        }
        $this->sheet->batchValues($id, $writes);

        return count($watchlist);
    }

    /**
     * Décision prise sur le bot (Étudier, Suivre, Pas intéressé) : reportée dans la colonne « Statut »
     * de la ligne de la cible, si elle existe. Les notes de Guillaume ne sont pas touchées.
     */
    public function setStatus(AcquisitionTarget $target): bool
    {
        if (! $this->sheet->connected() || ! ($id = Setting::get('rachats.google.sheet_id'))) {
            return false;
        }
        $line = $this->rowsByKey($id, self::TARGETS)[(string) $target->id] ?? null;
        if ($line === null) {
            return false;
        }
        $column = $this->column(count(self::TARGET_COLUMNS) + 1);
        $this->sheet->batchValues($id, ["'".self::TARGETS."'!{$column}{$line}" => [[self::STATUS_LABELS[$target->status] ?? $target->status]]]);

        return true;
    }

    /** @return list<mixed> colonnes de l'agent, dans l'ordre de TARGET_COLUMNS */
    public static function targetRow(AcquisitionTarget $target): array
    {
        $sheet = (array) ($target->details['fiche'] ?? []);
        $financing = (array) ($sheet['financement'] ?? []);
        $dig = (array) ($target->details['fouille'] ?? []);
        $range = $sheet['ebe_fourchette'] ?? null;
        $price = $sheet['prix_annonce'] ?? $financing['prix_retenu'] ?? null;

        return [
            $target->id,
            $target->created_at?->toDateString(),
            $target->score,
            $target->type === 'difficulte' ? 'En difficulté' : 'À vendre',
            $target->name,
            $target->siren ?? '',
            $target->sector ?? '',
            $sheet['sous_secteur'] ?? '',
            $target->department ?? '',
            $target->revenue ?? '',
            $range ? '' : ($target->ebe ?? ''),
            $range ? "fouille : {$range['bas']} à {$range['haut']} €" : trim(($target->ebe_source ?? 'inconnu').' '.($target->accounts_year ?? '')),
            $sheet['effectif'] ?? '',
            $sheet['age_dirigeant'] ?? '',
            $sheet['murs'] ?? '',
            $price ?? '',
            $financing['prix_max_estime'] ?? '',
            $financing['finançable'] ?? 'EBE inconnu',
            $financing['apport_necessaire'] ?? '',
            $sheet['dette_nette']['montant'] ?? '',
            implode(' ; ', array_filter([
                ($sheet['prix_estime'] ?? null) ? 'prix estimé' : null,
                $financing['surendettement_mention'] ?? null,
                $financing['prix_titres_mention'] ?? null,
                $sheet['dette_nette_mention'] ?? null,
                $sheet['depot_comptes'] ?? null,
            ])),
            $sheet['potentiel_ia'] ?? '',
            implode(' ; ', (array) ($sheet['pistes_ia'] ?? [])),
            $sheet['date_limite_offre'] ?? '',
            $target->source,
            $target->url ?? $target->website ?? '',
            $sheet['resume'] ?? '',
            $dig ? trim(($dig['verdict'] ?? '').' '.($dig['resume'] ?? '').' '.($dig['date'] ?? '')) : '',
            now()->toDateString(),
        ];
    }

    /** @return array<string, int> clé de la colonne A → numéro de ligne */
    private function rowsByKey(string $id, string $tab): array
    {
        $rows = [];
        foreach ($this->sheet->read($id, "'{$tab}'!A2:A") as $index => $cells) {
            if (($cells[0] ?? '') !== '') {
                $rows[(string) $cells[0]] = $index + 2;
            }
        }

        return $rows;
    }

    private function column(int $count): string
    {
        $name = '';
        for ($n = $count; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26).$name;
        }

        return $name;
    }
}
