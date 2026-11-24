<?php

namespace Tests\Feature;

use App\Mailbox\ContactFinder;
use App\Mailbox\GoogleContacts;
use App\Models\MailMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\MailFixtures;
use Tests\TestCase;

class ContactFinderTest extends TestCase
{
    use MailFixtures;
    use RefreshDatabase;

    private function finder(array $imap = []): ContactFinder
    {
        return new class(app(GoogleContacts::class), $imap) extends ContactFinder
        {
            public array $terms = [];

            public function __construct(GoogleContacts $google, private array $imap)
            {
                parent::__construct($google);
            }

            protected function imapAddresses(string $term): iterable
            {
                $this->terms[] = $term;

                return $this->imap;
            }
        };
    }

    private function emails(array $found): array
    {
        return array_column($found, 'email');
    }

    public function test_bug_24_11_eva_trouvee_malgre_virgule_et_precisions(): void
    {
        $this->seedEva();

        $found = $this->finder()->find("Eva, agence d'Orange");

        $this->assertSame(['eva.mezatni@eraimmo.fr'], $this->emails($found));
        $this->assertSame('Eva MEZATNI', $found[0]['name']);
    }

    public function test_majuscules_et_accents_ignores(): void
    {
        MailMessage::create(['message_id' => 'a@a', 'direction' => 'entrant', 'box' => 'guichbret', 'from_email' => 'e.lefevre@notaires.fr', 'from_name' => 'ÉLÉONORE LEFÈVRE', 'received_at' => now(), 'status' => 'vu']);

        $this->assertSame(['e.lefevre@notaires.fr'], $this->emails($this->finder()->find('eleonore lefevre')));
        $this->assertSame(['e.lefevre@notaires.fr'], $this->emails($this->finder()->find('Éléonore')));
        $this->assertSame(['e.lefevre@notaires.fr'], $this->emails($this->finder()->find('LEFEVRE')));
    }

    public function test_destinataires_to_et_cc_des_mails_connus(): void
    {
        MailMessage::create([
            'message_id' => 'b@b', 'direction' => 'entrant', 'box' => 'guillaume_lucan_immo', 'from_email' => 'eva.mezatni@eraimmo.fr', 'from_name' => 'Eva',
            'to' => [['name' => 'SCP Valentin Doremus', 'email' => 'valentin.doremus@notaires.fr']],
            'cc' => [['name' => 'Quentin Courbi', 'email' => 'q.courbi@geometre.fr']],
            'received_at' => now(), 'status' => 'vu',
        ]);

        $this->assertSame(['valentin.doremus@notaires.fr'], $this->emails($this->finder()->find('Doremus')));
        $this->assertSame(['q.courbi@geometre.fr'], $this->emails($this->finder()->find('Courbi')));
    }

    public function test_historique_gmail_from_to_cc(): void
    {
        $finder = $this->finder([
            ['email' => 'lucan.horizon@gmail.com', 'name' => 'Guillaume', 'box' => 'lucan_horizon', 'date' => Carbon::now()],
            ['email' => 'jerome.toiture@free.fr', 'name' => 'Jérôme Martin', 'box' => 'lucan_horizon', 'date' => Carbon::now()],
        ]);

        $found = $finder->find('Jérôme');

        $this->assertSame(['jerome.toiture@free.fr'], $this->emails($found), 'Les adresses de Guillaume sont exclues.');
        $this->assertSame(['jerome'], $finder->terms);
    }

    public function test_mot_entier_pas_morceau_de_mot(): void
    {
        MailMessage::create(['message_id' => 'c@c', 'direction' => 'entrant', 'box' => 'guichbret', 'from_email' => 'contact@geneva-immo.ch', 'from_name' => 'Geneva Immo', 'received_at' => now(), 'status' => 'vu']);

        $this->assertSame([], $this->finder()->find('Eva'));
    }

    public function test_plusieurs_resultats_sont_tous_renvoyes(): void
    {
        $this->seedEva();
        MailMessage::create(['message_id' => 'd@d', 'direction' => 'entrant', 'box' => 'guichbret', 'from_email' => 'eva.durand@orange.fr', 'from_name' => 'Eva Durand', 'received_at' => now(), 'status' => 'vu']);

        $found = $this->finder()->find('Eva', "agence d'Orange");

        $this->assertCount(2, $found);
        $this->assertEqualsCanonicalizing(['eva.mezatni@eraimmo.fr', 'eva.durand@orange.fr'], $this->emails($found));
    }

    public function test_robots_exclus(): void
    {
        MailMessage::create(['message_id' => 'e@e', 'direction' => 'entrant', 'box' => 'lucan_horizon', 'from_email' => 'noreply@eva-notifications.fr', 'from_name' => 'Eva Notifications', 'received_at' => now(), 'status' => 'vu']);

        $this->assertSame([], $this->finder()->find('Eva'));
    }

    public function test_adresse_donnee_reprise_telle_quelle_sans_mes_propres_adresses(): void
    {
        $found = $this->finder()->find('eva.mezatni@eraimmo.fr Écrit de l’adresse Guillaume.lucan.immo@gmail.com');

        $this->assertSame(['eva.mezatni@eraimmo.fr'], $this->emails($found));
    }

    public function test_aucun_resultat(): void
    {
        $this->seedEva();

        $this->assertSame([], $this->finder()->find('Bertrand'));
        $this->assertSame([], $this->finder()->find("l'agence"));
    }

    public function test_google_contacts_inactif_par_defaut(): void
    {
        $this->assertFalse(app(GoogleContacts::class)->enabled());
        $this->assertSame([], app(GoogleContacts::class)->find('Eva'));
        Http::assertNothingSent();
    }

    public function test_google_contacts_une_fois_branche(): void
    {
        config([
            'services.google_contacts.enabled' => true,
            'services.google_contacts.client_id' => 'id',
            'services.google_contacts.client_secret' => 'secret',
            'services.google_contacts.refresh_tokens' => ['guillaume_lucan_immo' => 'refresh'],
        ]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'people.googleapis.com/v1/people:searchContacts*' => Http::response(['results' => [['person' => [
                'names' => [['displayName' => 'Eva Mezatni']],
                'emailAddresses' => [['value' => 'Eva@ERA-Orange.fr']],
            ]]]]),
            'people.googleapis.com/v1/otherContacts:search*' => Http::response(['results' => []]),
        ]);

        $found = $this->finder()->find('Eva');

        $this->assertSame(['eva@era-orange.fr'], $this->emails($found));
        $this->assertSame('guillaume_lucan_immo', $found[0]['box']);
    }
}
