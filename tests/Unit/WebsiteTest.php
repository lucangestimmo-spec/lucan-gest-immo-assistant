<?php

namespace Tests\Unit;

use App\Services\Rachats\Sources\Website;
use PHPUnit\Framework\TestCase;

/** Qualification d'un site : lien vers les mentions légales, SIREN ou raison sociale cités. */
class WebsiteTest extends TestCase
{
    private array $company = ['siren' => '342790771', 'name' => 'TERRE & MER PRODUCTION (MHPP)'];

    public function test_siren_is_found_grouped_or_inside_a_siret_but_never_across_another_number(): void
    {
        $this->assertSame('le SIREN', Website::citesCompany('RCS Montpellier 342 790 771', $this->company));
        $this->assertSame('le SIREN', Website::citesCompany('SIRET : 34279077100024', $this->company));
        $this->assertNull(Website::citesCompany('Tél. 0634279077 1', $this->company));
        $this->assertNull(Website::citesCompany('Capital 1342790771 €', $this->company));
    }

    public function test_company_name_or_its_acronym_is_found_without_accents_or_legal_form(): void
    {
        $this->assertSame('la raison sociale', Website::citesCompany('<p>Éditeur : SAS Terre &amp; Mer Production</p>', $this->company));
        $this->assertSame('la raison sociale', Website::citesCompany('Société MHPP, Frontignan', $this->company));
        $this->assertNull(Website::citesCompany('Marie Amélie, soupes artisanales', $this->company));
    }

    public function test_legal_notice_link_is_found_and_made_absolute(): void
    {
        $this->assertSame('https://www.exemple.fr/mentions-legales', Website::legalPageUrl('<a href="/mentions-legales">Mentions légales</a>', 'https://www.exemple.fr/'));
        $this->assertSame('https://www.exemple.fr/fr/legal.html', Website::legalPageUrl('<a href="legal.html">Infos</a>', 'https://www.exemple.fr/fr/accueil.html'));
        $this->assertSame('https://autre.fr/ml', Website::legalPageUrl('<a href="/contact">Contact</a><a href="https://autre.fr/ml">Mentions Légales</a>', 'https://www.exemple.fr/'));
        $this->assertNull(Website::legalPageUrl('<a href="/contact">Contact</a>', 'https://www.exemple.fr/'));
    }
}
