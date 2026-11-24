<?php

namespace Database\Seeders;

use App\Models\Asset;
use Illuminate\Database\Seeder;

/**
 * Inventaire de départ des actifs. À compléter ou corriger dans Filament, ou en le dictant au bot.
 */
class AssetSeeder extends Seeder
{
    public function run(): void
    {
        $assets = [
            ['SARL Lucan Horizon', 'structure', 'Société à l\'IS, activité de marchand de biens sur le 84, le 13 et le 30.', null],
            ['CRM lucan-gest-immo', 'outil', 'SaaS multi-tenant Laravel/Filament pour marchands de biens : contacts, biens, zones de prospection, facturation, abonnements Stripe.', 'lucan-gest-immo'],
            ['Base DVF locale', 'donnees', '6,6 millions de mutations immobilières 2020–2024 importées dans le CRM : prix de référence au m².', 'lucan-gest-immo'],
            ['Cadastre IGN + PLU', 'donnees', 'Polygones cadastraux IGN et zonage PLU via le Géoportail de l\'urbanisme, intégrés au CRM.', 'lucan-gest-immo'],
            ['immo-scraper', 'outil', 'Agent Laravel de prospection : scraping d\'annonces, notation par Claude, croisement DVF et cadastre.', 'immo-scraper'],
            ['Mac dédié de veille', 'outil', 'Machine dédiée aux agents de veille cadastre.com (passages 7 h 45 et 16 h).', 'division parcellaire'],
            ['lucan-finance', 'outil', 'Gestion de trésorerie multi-sociétés (Laravel/Filament).', 'lucan-finance'],
            ['Tortue Mania', 'app', 'App iOS publiée sur l\'App Store pour les propriétaires de tortues.', 'tortue-mania'],
            ['Construction Pernes-les-Fontaines', 'bien', 'Construction neuve, conservation 5 ans, location saisonnière.', 'construction-pernes'],
            ['Hangar Petit Palais', 'bien', 'Hangar à rénover à L\'Isle-sur-la-Sorgue, même stratégie de conservation 5 ans.', 'hangar-petit-palais'],
        ];

        foreach ($assets as [$name, $type, $description, $origin]) {
            Asset::firstOrCreate(['name' => $name], [
                'type' => $type,
                'description' => $description,
                'origin_project' => $origin,
            ]);
        }
    }
}
