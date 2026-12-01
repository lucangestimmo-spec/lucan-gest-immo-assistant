<?php

namespace App\Services\Rachats\Sources;

use App\Services\Claude;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Site internet d'une cible : trouvé par le grand modèle avec la recherche web, puis une seule
 * page d'accueil lue, sans IA, pour relever les indices de modernisation.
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
     * Indices de modernisation relevés sur la page d'accueil.
     *
     * @return array{reachable: bool, https: bool, online_sales: bool, pro_area: bool, social: list<string>, marketplaces: list<string>, copyright_year: ?int, last_modified: ?string, generator: ?string}
     */
    public function signals(string $url): array
    {
        try {
            $response = Http::timeout(15)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; LucanVeille/1.0)'])->get($url);
        } catch (Throwable) {
            $response = null;
        }
        if (! $response?->successful()) {
            return self::analyze('', $url, null) + ['reachable' => false];
        }

        return self::analyze(mb_substr($response->body(), 0, 2_000_000), (string) ($response->effectiveUri() ?? $url), $response->header('Last-Modified') ?: null);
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
