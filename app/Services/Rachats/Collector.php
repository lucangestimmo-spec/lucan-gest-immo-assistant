<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionSignal;
use App\Models\AcquisitionTarget;
use App\Models\Setting;
use App\Services\Rachats\Sources\AlertMails;
use App\Services\Rachats\Sources\AspajFeed;
use App\Services\Rachats\Sources\Bodacc;
use App\Services\Rachats\Sources\RechercheEntreprises;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Étape 2 de la veille Rachat : lit chaque source, applique les critères sans IA et enregistre
 * les cibles et leurs publications une seule fois (SIREN, ou annonce pour une annonce anonyme).
 * Chaque source est isolée : une source en panne est signalée dans le rapport, les autres passent.
 */
class Collector
{
    /** La surveillance passe avant le BODACC : une procédure sur une société surveillée y est vue en premier. */
    public const SOURCES = ['surveillance', 'bodacc', 'aspaj', 'mails'];

    public function __construct(
        private Bodacc $bodacc,
        private RechercheEntreprises $companies,
        private AspajFeed $aspaj,
        private AlertMails $mails,
        private Classifier $classifier,
        private Budget $budget,
        private Watchlist $watchlist,
        private Alerts $alerts,
    ) {}

    /**
     * @param  list<string>  $sources
     * @param  ?int  $days  relire ce nombre de jours au lieu de repartir du dernier passage
     * @param  list<string>  $departments  BODACC limité à ces départements (simulation) ; vide : toute la France
     * @return array<string, array<string, mixed>> rapport par source
     */
    public function run(array $sources = self::SOURCES, ?int $days = null, array $departments = []): array
    {
        $report = [];
        foreach (array_intersect(self::SOURCES, $sources) as $source) {
            $since = $this->since($source, $days);
            try {
                $report[$source] = match ($source) {
                    'bodacc' => $this->collectBodacc($since, $departments),
                    'surveillance' => $this->collectWatchlist($since),
                    'aspaj' => $this->collectAspaj(),
                    'mails' => $this->collectMails($since),
                };
                // Une fiche injoignable sera revue : le prochain passage repart de la même date.
                if (! isset($report[$source]['ecartees']['fiche injoignable']) && ! in_array('budget IA du mois atteint : extraction des annonces suspendue', $report[$source]['erreurs'] ?? [], true)) {
                    Setting::put("rachats.{$source}.depuis", now()->toDateString());
                }
            } catch (Throwable $e) {
                report($e);
                $report[$source] = ['erreur' => $e->getMessage()];
            }
        }

        return $report;
    }

    /** @return array<string, mixed> */
    public function collectBodacc(Carbon $since, array $departments = []): array
    {
        $report = ['vues' => 0, 'deja_vues' => 0, 'retenues' => [], 'ecartees' => []];

        foreach ($this->bodacc->collectiveProceedings($since, $departments) as $notice) {
            $report['vues']++;
            if ($this->signalExists('bodacc', $notice['id'])) {
                $report['deja_vues']++;

                continue;
            }

            // Fiche injoignable : comptée à part et revue au prochain passage (aucun signal enregistré).
            try {
                $company = $this->companies->company($notice['siren']);
            } catch (Throwable) {
                $report['ecartees']['fiche injoignable'] = ($report['ecartees']['fiche injoignable'] ?? 0) + 1;

                continue;
            }
            $reason = $this->rejection($company);
            if ($reason !== null) {
                $report['ecartees'][$reason] = ($report['ecartees'][$reason] ?? 0) + 1;

                continue;
            }

            $target = $this->targetForCompany($company, 'difficulte', 'bodacc', $notice['url']);
            $this->recordBodaccSignal($notice, $target, $this->isWatched($notice['siren']));
            $report['retenues'][] = $this->line($target, $notice['judgment']);
        }

        return $report;
    }

    /**
     * Toute publication BODACC sur une société surveillée, quelle que soit sa nature : lecture et alerte
     * seulement. Elle ne devient une cible analysée que sur une procédure ou une conciliation retenue.
     *
     * @return array<string, mixed>
     */
    public function collectWatchlist(Carbon $since): array
    {
        $report = ['publications' => []];

        $sirens = array_map('strval', array_keys($this->watchlist->all()));
        foreach ($this->bodacc->publicationsFor($sirens, $since) as $notice) {
            if ($this->signalExists('bodacc', $notice['id'])) {
                continue;
            }
            $target = AcquisitionTarget::where('siren', $notice['siren'])->first();
            // Procédure collective qui répond aussi aux critères : la société devient une cible.
            if (! $target && Bodacc::isRetained($notice)
                && ($company = $this->companies->company($notice['siren'])) && $this->rejection($company) === null) {
                $target = $this->targetForCompany($company, 'difficulte', 'bodacc', $notice['url']);
            }
            $this->recordBodaccSignal($notice, $target, true);
            $name = $this->watchlist->name($notice['siren']) ?? $notice['name'];
            // Alerte immédiate sur le bot Lucan Rachats, et au journal : homologation d'une conciliation.
            if ($notice['family'] === 'conciliation' && Bodacc::isRetained($notice)) {
                Log::warning("Veille Rachat : homologation de conciliation sur {$name} ({$notice['siren']}), société surveillée", ['url' => $notice['url']]);
            }
            // Alerte sans analyse : changement de dirigeant ou de président.
            if (Bodacc::isManagementChange($notice)) {
                Log::warning("Veille Rachat : changement de direction chez {$name} ({$notice['siren']}), société surveillée", ['direction' => $notice['management'], 'url' => $notice['url']]);
            }
            $this->alerts->watchedPublication($notice, $target);
            $report['publications'][] = "{$name} ({$notice['siren']}) : {$notice['family_label']}".($notice['judgment'] ? ", {$notice['judgment']}" : '');
        }

        return $report;
    }

    /** @return array<string, mixed> */
    public function collectAspaj(): array
    {
        $report = ['vues' => 0, 'nouvelles' => []];

        foreach ($this->aspaj->offers() as $offer) {
            $report['vues']++;
            if ($offer['url'] === '' || $this->signalExists('aspaj', $offer['url'])) {
                continue;
            }

            $target = AcquisitionTarget::firstOrCreate(['listing_key' => 'aspaj|'.$offer['url']], [
                'name' => mb_substr($offer['title'], 0, 255),
                'type' => 'difficulte',
                'source' => 'aj_mj',
                'department' => $offer['department'],
                'zone' => $this->classifier->zone($offer['department']),
                'url' => $offer['url'],
                'details' => ['titre' => $offer['title']],
            ]);
            AcquisitionSignal::create([
                'source' => 'aspaj',
                'external_id' => $offer['url'],
                'acquisition_target_id' => $target->id,
                'kind' => 'offre_reprise',
                'title' => $offer['title'],
                'url' => $offer['url'],
                'published_at' => $offer['published_at'] ? Carbon::parse($offer['published_at']) : null,
            ]);
            $report['nouvelles'][] = $offer['title'];
        }

        return $report;
    }

    /** @return array<string, mixed> */
    public function collectMails(Carbon $since): array
    {
        $report = ['mails' => 0, 'annonces' => [], 'erreurs' => []];
        $known = AcquisitionSignal::where('source', 'mail')->where('kind', 'alerte_mail')->pluck('external_id')->all();

        foreach (array_keys((array) config('mailboxes.boxes')) as $box) {
            try {
                $mails = $this->mails->newMails($box, $since, $known);
            } catch (Throwable $e) {
                $report['erreurs'][] = "{$box} : ".$e->getMessage();

                continue;
            }
            foreach ($mails as $mail) {
                // Extraction par l'IA : suspendue quand le budget du mois est atteint, le mail sera relu au passage suivant.
                if (! $this->budget->allows(0.01)) {
                    $report['erreurs'][] = 'budget IA du mois atteint : extraction des annonces suspendue';

                    break 2;
                }
                $known[] = $mail['message_id'];
                $report['mails']++;
                foreach ($this->registerMail($mail) as $line) {
                    $report['annonces'][] = $line;
                }
            }
        }

        return $report;
    }

    /**
     * Enregistre le mail (une seule fois) et chaque annonce qu'il contient.
     *
     * @return list<string> lignes du rapport, une par nouvelle annonce
     */
    public function registerMail(array $mail): array
    {
        if ($this->signalExists('mail', $mail['message_id'])) {
            return [];
        }

        $listings = $this->mails->listings($mail);
        AcquisitionSignal::create([
            'source' => 'mail',
            'external_id' => $mail['message_id'],
            'kind' => 'alerte_mail',
            'title' => mb_substr($mail['subject'], 0, 1000),
            'published_at' => $this->date($mail['received_at']),
            'details' => ['boite' => $mail['box'], 'expediteur' => $mail['from'], 'annonces' => count($listings)],
        ]);

        $domain = strtolower(substr(strrchr($mail['from'], '@') ?: '@inconnu', 1));
        $lines = [];
        foreach ($listings as $listing) {
            $key = $this->listingKey($domain, $listing);
            if ($key === null || $this->signalExists('mail', $key)) {
                continue;
            }

            $target = $this->targetForListing($listing, $domain, $key);
            AcquisitionSignal::create([
                'source' => 'mail',
                'external_id' => $key,
                'acquisition_target_id' => $target->id,
                'siren' => $target->siren,
                'kind' => 'annonce',
                'title' => mb_substr((string) ($listing['titre'] ?? $mail['subject']), 0, 1000),
                'url' => $listing['url'] ?? null,
                'published_at' => $this->date($mail['received_at']),
                'details' => $listing + ['expediteur' => $mail['from'], 'objet' => $mail['subject']],
            ]);
            $lines[] = $this->line($target, $domain);
        }

        return $lines;
    }

    /** Raison de l'écart d'une entreprise en procédure collective, ou null si elle est retenue. */
    public function rejection(?array $company): ?string
    {
        if ($company === null) {
            return 'introuvable';
        }
        $sector = $this->classifier->sector($company['naf']);

        return match (true) {
            $sector === null => 'secteur exclu',
            ! $this->classifier->keepsZone($sector, $this->classifier->zone($company['department'])) => 'hors zone',
            ! $this->classifier->isBigEnough($company['headcount_band'], $company['revenue'])
                && ! ($this->classifier->isSizeUnknown($company['headcount_band'], $company['revenue'])
                    && in_array($sector, (array) config('veille_entreprises.taille_min.inconnue_gardee'), true)) => 'trop petite',
            default => null,
        };
    }

    /**
     * Fouille à la demande (/fouiller <SIREN>) d'une société qui n'est pas à vendre : enregistrée sans être
     * analysée d'office (type « demande »).
     */
    public function targetOnDemand(string $siren): ?AcquisitionTarget
    {
        $company = $this->companies->company($siren);

        return $company ? $this->targetForCompany($company, 'demande', 'demande', null) : null;
    }

    private function targetForCompany(array $company, string $type, string $source, ?string $url): AcquisitionTarget
    {
        $sector = $this->classifier->sector($company['naf']);

        return AcquisitionTarget::firstOrCreate(['siren' => $company['siren']], [
            'name' => mb_substr($company['name'], 0, 255),
            'type' => $type,
            'source' => $source,
            'sector' => $sector,
            'naf' => $company['naf'],
            'department' => $company['department'],
            'zone' => $this->classifier->zone($company['department']),
            'url' => $url,
            'details' => ['entreprise' => $company],
        ]);
    }

    private function targetForListing(array $listing, string $domain, string $key): AcquisitionTarget
    {
        $siren = preg_match('/^\d{9}$/', (string) ($listing['siren'] ?? '')) ? $listing['siren'] : null;
        $department = isset($listing['departement']) ? (string) $listing['departement'] : null;
        $attributes = [
            'name' => mb_substr((string) ($listing['titre'] ?? 'Annonce '.$domain), 0, 255),
            'type' => ($listing['type'] ?? null) === 'difficulte' ? 'difficulte' : 'a_vendre',
            'source' => preg_match('/actify|aspaj|cnajmj/', $domain) ? 'aj_mj' : 'annonce',
            'department' => $department,
            'zone' => $this->classifier->zone($department),
            'url' => $listing['url'] ?? null,
            'details' => ['annonce' => $listing, 'site' => $domain],
        ];

        return $siren
            ? AcquisitionTarget::firstOrCreate(['siren' => $siren], $attributes)
            : AcquisitionTarget::firstOrCreate(['listing_key' => $key], $attributes);
    }

    /** Clé anti-doublon d'une annonce : site + référence, sinon site + lien, sinon site + titre. */
    private function listingKey(string $domain, array $listing): ?string
    {
        $value = $listing['reference'] ?? $listing['url'] ?? $listing['titre'] ?? null;
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return mb_substr($domain.'|'.mb_strtolower(trim((string) $value)), 0, 255);
    }

    private function recordBodaccSignal(array $notice, ?AcquisitionTarget $target, bool $watched): void
    {
        AcquisitionSignal::create([
            'source' => 'bodacc',
            'external_id' => $notice['id'],
            'acquisition_target_id' => $target?->id,
            'siren' => $notice['siren'],
            'kind' => match ($notice['family']) {
                'collective' => 'procedure',
                'conciliation' => 'conciliation',
                'vente' => 'vente',
                'dpc' => 'depot_comptes',
                default => 'modification',
            },
            'title' => trim($notice['family_label'].' : '.($notice['judgment'] ?? $notice['name'])),
            'url' => $notice['url'],
            'published_at' => $notice['published_at'] ?: null,
            'watched' => $watched,
            'details' => $notice,
        ]);
    }

    private function isWatched(?string $siren): bool
    {
        return $this->watchlist->has($siren);
    }

    private function signalExists(string $source, string $externalId): bool
    {
        return AcquisitionSignal::where('source', $source)->where('external_id', $externalId)->exists();
    }

    /** Depuis le dernier passage réussi de la source ; au premier passage, quelques jours seulement. */
    private function since(string $source, ?int $days): Carbon
    {
        if ($days !== null) {
            return now()->subDays($days)->startOfDay();
        }
        $last = Setting::get("rachats.{$source}.depuis");
        if ($last) {
            return Carbon::parse($last)->startOfDay();
        }
        $first = $source === 'mails'
            ? (int) config('veille_entreprises.sources.mails.premier_passage_jours')
            : (int) config('veille_entreprises.sources.bodacc.premier_passage_jours');

        return now()->subDays($first)->startOfDay();
    }

    private function date(string $value): ?Carbon
    {
        try {
            return $value !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function line(AcquisitionTarget $target, ?string $detail): string
    {
        $where = $target->department ? " ({$target->department})" : '';
        $sector = $target->sector ? ", {$target->sector}" : '';

        return "#{$target->id} {$target->name}{$where}{$sector}".($detail ? " — {$detail}" : '');
    }
}
