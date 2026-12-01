<?php

namespace App\Services\Rachats\Sources;

use App\Services\Claude;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Site internet d'une cible : trouvé par le grand modèle avec la recherche web, puis lu sans IA :
 * page d'accueil (indices de modernisation) et page de mentions légales (site officiel ou marque probable).
 */
class Website
{
    public function __construct(private Claude $claude) {}

    /** Adresse du site officiel, ou null si l'entreprise n'en a pas (ou s'il n'est pas trouvé). */
    public function find(array $company): ?string
    {
        $result = $this->claude->json(
            'rachats-site',
            config('assistant.anthropic.model_smart'),
            'Tu retrouves le site internet officiel d\'une entreprise française. Un annuaire, un registre (societe.com, pappers, infogreffe…), une page de réseau social ou une place de marché n\'est pas un site officiel. Si l\'entreprise n\'a pas de site, ou si tu n\'es pas sûr que le site trouvé est le sien (même nom ET même ville ou même activité), réponds null. Format : {"site": "https://…" ou null}',
            "Entreprise : {$company['name']}\nSIREN : {$company['siren']}\nActivité (NAF) : {$company['naf']}\nAdresse : ".($company['address'] ?? $company['city'] ?? ''),
            2000,
            [['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => (int) config('veille_entreprises.enrichissement.recherches_web_max')]],
        );

        return self::acceptable($result['site'] ?? null);
    }

    /** URL http(s) hors annuaires, registres et réseaux sociaux, ramenée à la page d'accueil. */
    public static function acceptable(mixed $url): ?string
    {
        if (! is_string($url) || ! preg_match('#^https?://#i', $url)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach ((array) config('veille_entreprises.enrichissement.domaines_exclus') as $excluded) {
            if ($host === $excluded || str_ends_with($host, '.'.$excluded)) {
                return null;
            }
        }

        return $host !== '' ? strtolower((string) parse_url($url, PHP_URL_SCHEME)).'://'.$host.'/' : null;
    }

    /**
     * Page d'accueil analysée, puis site qualifié : « officiel » si ses mentions légales (ou, à défaut,
     * la page d'accueil) citent le SIREN ou la raison sociale ; sinon « marque probable », avec la raison.
     *
     * @return array<string, mixed> indices de modernisation + statut, raison, mentions_url
     */
    public function inspect(string $url, array $company): array
    {
        $home = $this->get($url);
        $signals = self::analyze($home['body'], $home['url'] ?? $url, $home['last_modified']);
        if ($home['body'] === '') {
            return $signals + ['statut' => 'marque probable', 'raison' => 'site injoignable : mentions légales non vérifiées', 'mentions_url' => null];
        }

        $legalUrl = self::legalPageUrl($home['body'], $home['url'] ?? $url);
        $legal = $legalUrl ? $this->get($legalUrl)['body'] : '';
        $where = $legal !== '' ? 'les mentions légales' : 'la page d\'accueil (pas de page de mentions légales trouvée)';
        $found = self::citesCompany($legal !== '' ? $legal : $home['body'], $company);

        return $signals + [
            'statut' => $found ? 'officiel' : 'marque probable',
            'raison' => $found ? "{$found} cité dans {$where}" : "ni SIREN ni raison sociale dans {$where}",
            'mentions_url' => $legal !== '' ? $legalUrl : null,
        ];
    }

    /** Lien de la page de mentions légales (ou d'informations légales) trouvé sur la page d'accueil, rendu absolu. */
    public static function legalPageUrl(string $html, string $baseUrl): ?string
    {
        if (! preg_match_all('/<a\b[^>]*href=["\']([^"\'#]+)["\'][^>]*>(.*?)<\/a>/isu', $html, $links, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($links as [, $href, $text]) {
            if (preg_match('/mentions?[-_ ]?l[ée]gales?|legal|informations?[-_ ]l[ée]gales?|impressum|imprint/iu', $href.' '.strip_tags($text))) {
                return self::absolute(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $baseUrl);
            }
        }

        return null;
    }

    /** « le SIREN » ou « la raison sociale » si la page les cite, sinon null. */
    public static function citesCompany(string $html, array $company): ?string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // SIREN écrit d'un bloc ou groupé (« 342 790 771 », « 342.790.771 »), seul ou en tête d'un SIRET,
        // jamais à cheval sur un autre nombre.
        if (! empty($company['siren'])) {
            $pattern = '/(?<!\d)'.implode('[\s.\x{00A0}]?', str_split((string) $company['siren'])).'(?:[\s.\x{00A0}]?\d{5})?(?!\d)/u';
            if (preg_match($pattern, $text)) {
                return 'le SIREN';
            }
        }

        $haystack = ' '.self::normalize($text).' ';
        $names = [preg_replace('/\s*\(.*\)\s*/u', ' ', (string) $company['name'])];
        if (preg_match_all('/\(([^)]+)\)/u', (string) $company['name'], $inner)) {
            $names = array_merge($names, $inner[1]);
        }
        foreach ($names as $name) {
            $needle = self::normalize($name);
            if (mb_strlen($needle) >= 4 && str_contains($haystack, " {$needle} ")) {
                return 'la raison sociale';
            }
        }

        return null;
    }

    /** Minuscules sans accents ni ponctuation, sans forme juridique. */
    private static function normalize(string $text): string
    {
        $text = strtolower(Str::ascii($text));
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);
        $text = preg_replace('/\b(sas|sasu|sarl|eurl|sa|sca|snc|societe|ste|ets)\b/', ' ', (string) $text);

        return trim((string) preg_replace('/\s+/', ' ', (string) $text));
    }

    private static function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $parts = parse_url($base);
        $root = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');

        $directory = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');

        return str_starts_with($href, '/') ? $root.$href : $root.$directory.preg_replace('#^\./#', '', $href);
    }

    /** @return array{body: string, url: ?string, last_modified: ?string} */
    private function get(string $url): array
    {
        try {
            $response = Http::timeout(15)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; LucanVeille/1.0)'])->get($url);
        } catch (Throwable) {
            return ['body' => '', 'url' => null, 'last_modified' => null];
        }

        return $response->successful()
            ? ['body' => mb_substr($response->body(), 0, 2_000_000), 'url' => (string) ($response->effectiveUri() ?? $url), 'last_modified' => $response->header('Last-Modified') ?: null]
            : ['body' => '', 'url' => null, 'last_modified' => null];
    }

    /** @return array{reachable: bool, https: bool, online_sales: bool, pro_area: bool, social: list<string>, marketplaces: list<string>, copyright_year: ?int, last_modified: ?string, generator: ?string} */
    public static function analyze(string $html, string $finalUrl, ?string $lastModified): array
    {
        $social = [];
        foreach (['facebook', 'instagram', 'linkedin', 'tiktok', 'youtube', 'pinterest', 'x.com', 'twitter'] as $network) {
            if (preg_match('#https?://(www\.)?'.preg_quote($network, '#').'(\.com)?/[^"\'\s>]+#i', $html)) {
                $social[] = $network === 'x.com' ? 'x' : $network;
            }
        }
        $marketplaces = [];
        foreach (['amazon', 'cdiscount', 'etsy', 'manomano', 'fnac', 'rakuten', 'laredoute', 'veepee'] as $marketplace) {
            if (preg_match('#https?://(www\.)?'.$marketplace.'\.[a-z.]+/#i', $html)) {
                $marketplaces[] = $marketplace;
            }
        }
        preg_match_all('/(?:©|&copy;|copyright)\s*(?:\d{4}\s*[-–]\s*)?(20\d{2}|19\d{2})/iu', $html, $years);
        preg_match('/<meta[^>]+name=["\']generator["\'][^>]+content=["\']([^"\']+)/i', $html, $generator);

        return [
            'reachable' => $html !== '',
            'https' => str_starts_with(strtolower($finalUrl), 'https://'),
            'online_sales' => preg_match('/ajouter au panier|add to cart|mon panier|votre panier|\/panier|\/cart\b|woocommerce|shopify|prestashop|magento|wix-ecommerce|boutique en ligne/i', $html) === 1,
            'pro_area' => preg_match('/espace (pro|professionnel|revendeur)|accès (pro|professionnel)|commande en ligne pro/iu', $html) === 1,
            'social' => $social,
            'marketplaces' => $marketplaces,
            'copyright_year' => $years[1] ? max(array_map('intval', $years[1])) : null,
            'last_modified' => $lastModified,
            'generator' => isset($generator[1]) ? mb_substr($generator[1], 0, 100) : null,
        ];
    }
}
