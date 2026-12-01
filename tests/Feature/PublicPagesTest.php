<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Pages publiques exigées par Google pour publier l'application OAuth : accueil et règles de
 * confidentialité, lisibles sans connexion.
 */
class PublicPagesTest extends TestCase
{
    public function test_home_page_presents_the_internal_tool_and_links_the_privacy_policy(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Lucan Assistant')
            ->assertSee('Outil interne de la SARL Lucan Horizon.')
            ->assertSee(route('confidentialite'));
    }

    public function test_privacy_policy_lists_the_google_data_used_and_the_contact(): void
    {
        $this->get('/confidentialite')->assertOk()
            ->assertSee('drive.file')
            ->assertSee('adresse e-mail du compte Google')
            ->assertSee('ni partagées avec des tiers')
            ->assertSee('mailto:guillaume.lucan.immo@gmail.com', false);
    }
}
