<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * Flux RSS des offres de reprise des administrateurs judiciaires (ASPAJ) : titre et lien seulement.
 * Le département est lu à la fin du titre, par exemple « … – MARSEILLE (13) ».
 */
class AspajFeed
{
    /** @return list<array{url: string, title: string, published_at: ?string, department: ?string}> */
    public function offers(): array
    {
        $response = Http::timeout(20)->get(config('veille_entreprises.sources.aspaj.flux'));
        $response->throw();

        return self::parse($response->body());
    }

    /** @return list<array{url: string, title: string, published_at: ?string, department: ?string}> */
    public static function parse(string $xml): array
    {
        $feed = new SimpleXMLElement($xml, LIBXML_NONET | LIBXML_NOCDATA);
        $offers = [];
        foreach ($feed->channel->item as $item) {
            $title = trim(html_entity_decode((string) $item->title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            preg_match('/\((\d{2}|2[AB]|97\d)\)\s*$/u', $title, $m);
            $offers[] = [
                'url' => trim((string) $item->link),
                'title' => $title,
                'published_at' => (string) $item->pubDate ?: null,
                'department' => $m[1] ?? null,
            ];
        }

        return $offers;
    }
}
