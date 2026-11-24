<?php

namespace Tests\Feature;

use App\Agents\Tools\ComposeMail;
use App\Jobs\ProcessInboxMessage;
use App\Mailbox\Attachments;
use App\Mailbox\MailActions;
use App\Mailbox\MailSender;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Services\Awaiting;
use App\Telegram\CallbackHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Concerns\MailFixtures;
use Tests\TestCase;

/**
 * Nouveau mail demandé sur Telegram : destinataire, pièces jointes, garde-fou, aperçu.
 * Le premier test rejoue le bug du 24/11 (mail #99 parti à Eva sans le PDF).
 */
class ComposeMailTest extends TestCase
{
    use MailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    private function compose(\App\Models\InboxMessage $request, array $input): string
    {
        return app(ComposeMail::class)->forMessage($request)->handle($input + ['consigne' => 'Transmettre le document.']);
    }

    private function click(string $data): void
    {
        app(CallbackHandler::class)->handle(['id' => 'cb', 'data' => $data, 'message' => ['chat' => ['id' => 42], 'message_id' => 1]]);
    }

    private function outgoing(): MailMessage
    {
        return MailMessage::where('direction', 'sortant')->latest('id')->firstOrFail();
    }

    /* ---------- Le bug du 24/11 ---------- */

    public function test_bug_24_11_le_document_envoye_avant_la_demande_est_joint_et_eva_est_trouvee(): void
    {
        $this->seedEva();
        $pdf = $this->receivedFile('BDV Mondragon.pdf', 121437);           // message #133
        $request = $this->inbox('Peux tu envoyer ce document à eva de l’agence d’orange'); // #134

        // Exactement ce que le Chef avait passé à l'outil ce jour-là.
        $result = $this->compose($request, ['destinataire' => "Eva, agence d'Orange"]);

        $mail = $this->outgoing();
        $this->assertSame('eva.mezatni@eraimmo.fr', $mail->from_email, 'Eva doit être trouvée malgré la virgule et « agence d\'Orange ».');
        $this->assertSame([$pdf->id], $mail->attachment_ids);
        $this->assertSame($mail->id, $pdf->fresh()->mail_message_id);

        $preview = $this->lastTelegram();
        $this->assertStringContainsString('aperçu avant envoi', $preview['text']);
        $this->assertStringContainsString('À : Eva MEZATNI &lt;eva.mezatni@eraimmo.fr&gt;', $preview['text']);
        $this->assertStringContainsString('📎 Pièces jointes (1)', $preview['text']);
        $this->assertStringContainsString('BDV Mondragon.pdf (119 Ko)', $preview['text']);
        $this->assertContains('m:'.$mail->drafts()->first()->id.':send', $this->buttonData($preview));

        // Le Chef reçoit la liste exacte des pièces jointes (protection : il ne peut plus en inventer).
        $this->assertStringContainsString('Pièces jointes : BDV Mondragon.pdf (119 Ko)', $result);

        // Le mail construit pour SMTP contient réellement le PDF.
        $email = MailSender::buildEmail($mail->drafts()->first()->load('mail'));
        $this->assertCount(1, $email->getAttachments());
        $this->assertSame('BDV Mondragon.pdf', $email->getAttachments()[0]->getFilename());
    }

    public function test_bug_24_11_deux_fichiers_et_adresse_donnee_ensuite_demande_lequel_joindre(): void
    {
        $first = $this->receivedFile('BDV Mondragon.pdf');                   // #133
        $request = $this->inbox('Peux tu envoyer ce document à eva de l’agence d’orange'); // #134
        $this->compose($request, ['destinataire' => "Eva, agence d'Orange"]); // Eva inconnue ici

        $this->assertStringContainsString('Quelle est son adresse mail', $this->lastTelegram()['text']);
        $this->assertSame('mail_address', Awaiting::get()['kind']);

        $second = $this->receivedFile('BDV Mondragon.pdf');                  // #135
        // #136, passé par le job comme en production.
        $reply = $this->inbox('eva.mezatni@eraimmo.fr Écrit de l’adresse Guillaume.lucan.immo@gmail.com');
        app()->call([new ProcessInboxMessage($reply), 'handle']);

        $mail = $this->outgoing();
        $this->assertSame('eva.mezatni@eraimmo.fr', $mail->from_email);
        $this->assertSame('guillaume_lucan_immo', $mail->box);
        $this->assertSame('preparation', $mail->status, 'Rien n\'est rédigé tant que le fichier n\'est pas choisi.');

        $question = $this->lastTelegram();
        $this->assertStringContainsString('Lequel joindre', $question['text']);
        $this->assertSame(["pj:{$mail->id}:{$first->id}", "pj:{$mail->id}:{$second->id}", "pj:{$mail->id}:all"], $this->buttonData($question));

        $this->click("pj:{$mail->id}:{$second->id}");

        $mail->refresh();
        $this->assertSame('propose', $mail->status);
        $this->assertSame([$second->id], $mail->attachment_ids);
        $this->assertNull($first->fresh()->mail_message_id, 'Le fichier non choisi reste libre.');
        $this->telegramWith('📎 Pièces jointes (1)');
    }

    /* ---------- 1. Pièces jointes Telegram ---------- */

    public function test_le_fichier_du_message_auquel_je_reponds_est_prioritaire(): void
    {
        $this->seedEva();
        $old = $this->receivedFile('plan.pdf');
        $this->receivedFile('autre.pdf'); // plus récent, mais ce n'est pas celui désigné
        $request = $this->inbox('envoie ça à Eva', 'text', ['reply_to_message' => ['message_id' => $old->telegram_message_id]]);

        $this->compose($request, ['destinataire' => 'Eva']);

        $this->assertSame([$old->id], $this->outgoing()->attachment_ids);
    }

    public function test_repondre_au_message_fichier_recu_du_bot_designe_aussi_le_fichier(): void
    {
        $this->seedEva();
        $file = $this->receivedFile('plan.pdf');
        $file->update(['notice_message_id' => 777]);
        $this->receivedFile('autre.pdf');
        $request = $this->inbox('envoie ça à Eva', 'text', ['reply_to_message' => ['message_id' => 777]]);

        $this->compose($request, ['destinataire' => 'Eva']);

        $this->assertSame([$file->id], $this->outgoing()->attachment_ids);
    }

    public function test_fichier_avec_legende_envoie_ca_a_x(): void
    {
        $this->seedEva();
        $this->receivedFile('ancien.pdf');
        $request = $this->inbox('Envoie ça à Eva', 'document', ['document' => ['file_name' => 'devis.pdf']]);
        $own = $this->receivedFile('devis.pdf', 2048, $request);

        $this->compose($request, ['destinataire' => 'Eva']);

        $this->assertSame([$own->id], $this->outgoing()->attachment_ids);
    }

    public function test_un_fichier_deja_joint_a_un_mail_n_est_plus_candidat(): void
    {
        $this->seedEva();
        $this->receivedFile('plan.pdf')->update(['mail_message_id' => $this->seedEva()->id]);

        $this->compose($this->inbox('Écris à Eva pour lui demander si 19 heures ça lui va'), ['destinataire' => 'Eva']);

        $this->assertSame([], $this->outgoing()->attachment_ids);
        $this->assertStringContainsString('📎 Aucune pièce jointe', $this->lastTelegram()['text']);
    }

    public function test_un_fichier_trop_ancien_n_est_pas_rattache(): void
    {
        $this->seedEva();
        $file = $this->receivedFile('plan.pdf');
        $file->forceFill(['created_at' => now()->subHours(3)])->save();

        $this->compose($this->inbox('Écris à Eva pour confirmer la visite'), ['destinataire' => 'Eva']);

        $this->assertSame([], $this->outgoing()->attachment_ids);
    }

    /* ---------- 2. Recherche du contact ---------- */

    public function test_plusieurs_contacts_un_bouton_par_contact_puis_choix(): void
    {
        $this->seedEva();
        MailMessage::create([
            'message_id' => 'x@a', 'direction' => 'entrant', 'box' => 'guichbret', 'from_email' => 'eva.durand@orange.fr',
            'from_name' => 'Éva Durand', 'received_at' => now()->subDays(2), 'status' => 'vu',
        ]);

        $this->compose($this->inbox('Écris à Eva pour confirmer la visite'), ['destinataire' => 'Eva']);

        $mail = $this->outgoing();
        $question = $this->lastTelegram();
        $this->assertStringContainsString('Plusieurs contacts', $question['text']);
        $this->assertSame(["ct:{$mail->id}:0", "ct:{$mail->id}:1", "ct:{$mail->id}:x"], $this->buttonData($question));
        $labels = array_column($question['buttons'], 'text');
        $this->assertContains('Eva MEZATNI <eva.mezatni@eraimmo.fr>', $labels);
        $this->assertContains('Éva Durand <eva.durand@orange.fr>', $labels);
        $this->assertNull($mail->from_email, 'Aucun contact n\'est choisi à la place de Guillaume.');
        $this->assertSame(0, $this->claudeCalls);

        $index = array_search('Éva Durand <eva.durand@orange.fr>', $labels, true);
        $this->click("ct:{$mail->id}:{$index}");

        $this->assertSame('eva.durand@orange.fr', $mail->fresh()->from_email);
        $this->telegramWith('À : Éva Durand &lt;eva.durand@orange.fr&gt;');
    }

    public function test_aucun_contact_demande_l_adresse_et_ne_devine_rien(): void
    {
        $result = $this->compose($this->inbox('Écris à Bertrand pour le chantier'), ['destinataire' => 'Bertrand']);

        $mail = $this->outgoing();
        $this->assertNull($mail->from_email);
        $this->assertSame(0, $mail->drafts()->count());
        $this->assertSame(0, $this->claudeCalls);
        $this->assertStringContainsString('Quelle est son adresse mail', $this->lastTelegram()['text']);
        $this->assertStringContainsString('N\'invente aucune adresse', $result);
    }

    public function test_reponse_sans_adresse_part_au_chef_sans_rien_deviner(): void
    {
        $this->compose($this->inbox('Écris à Bertrand pour le chantier'), ['destinataire' => 'Bertrand']);
        $mail = $this->outgoing();

        $this->assertNull(app(\App\Mailbox\ComposeFlow::class)->provideAddress($mail->id, 'je ne sais plus, laisse tomber'));
        $this->assertNull($mail->fresh()->from_email);
    }

    public function test_bouton_autre_adresse(): void
    {
        $this->seedEva();
        MailMessage::create(['message_id' => 'y@a', 'direction' => 'entrant', 'box' => 'guichbret', 'from_email' => 'eva@autre.fr', 'from_name' => 'Eva Autre', 'received_at' => now(), 'status' => 'vu']);
        $this->compose($this->inbox('Écris à Eva'), ['destinataire' => 'Eva']);
        $mail = $this->outgoing();

        $this->click("ct:{$mail->id}:x");

        $this->assertSame(['kind' => 'mail_address', 'mail' => $mail->id], Awaiting::get());
        $this->assertStringContainsString('Quelle est son adresse mail', $this->lastTelegram()['text']);
    }

    /* ---------- 3. Aperçu obligatoire ---------- */

    public function test_apercu_complet_de_a_objet_corps_pieces_jointes(): void
    {
        $this->seedEva();
        $this->receivedFile('BDV Mondragon.pdf', 121437);
        $this->receivedFile('photo_12.jpg', 2 * 1048576 + 300000)->update(['mail_message_id' => null]);
        $request = $this->inbox('envoie ces documents à Eva');
        $this->compose($request, ['destinataire' => 'Eva']);
        $mail = $this->outgoing();
        $this->click("pj:{$mail->id}:all");

        $text = $this->telegramWith('aperçu avant envoi')['text'];
        $this->assertStringContainsString('De : Guillaume Bretillard &lt;lucan.horizon@gmail.com&gt;', $text);
        $this->assertStringContainsString('À : Eva MEZATNI &lt;eva.mezatni@eraimmo.fr&gt;', $text);
        $this->assertStringContainsString('Objet : Bon de visite Mondragon', $text);
        $this->assertStringContainsString('Voici le bon de visite signé.', $text);
        $this->assertStringContainsString('📎 Pièces jointes (2)', $text);
        $this->assertStringContainsString('• BDV Mondragon.pdf (119 Ko)', $text);
        $this->assertStringContainsString('• photo_12.jpg (2,3 Mo)', $text);
    }

    public function test_rien_ne_part_sans_le_bouton_envoyer(): void
    {
        $this->seedEva();
        $this->compose($this->inbox('Écris à Eva pour confirmer la visite de jeudi'), ['destinataire' => 'Eva']);

        $draft = $this->outgoing()->drafts()->first();
        $this->assertSame('proposed', $draft->status);
        $this->assertNull($draft->sent_at);
        $this->assertContains("m:{$draft->id}:send", $this->buttonData($this->lastTelegram()));
        $this->assertSame('✅ Envoyer', $this->lastTelegram()['buttons'][0]['text']);
    }

    public function test_apercu_d_une_reponse_a_un_mail_recu(): void
    {
        $mail = $this->seedEva();
        MailDraft::create(['mail_message_id' => $mail->id, 'version' => 1, 'to_email' => 'eva.mezatni@eraimmo.fr', 'subject' => 'Re: Bon de visite', 'body' => 'Merci, je vous le renvoie demain.', 'status' => 'proposed']);

        app(MailActions::class)->present($mail);

        $text = $this->telegramWith('aperçu avant envoi')['text'];
        $this->assertStringContainsString('De : Guillaume Bretillard &lt;lucan.horizon@gmail.com&gt;', $text);
        $this->assertStringContainsString('À : Eva MEZATNI &lt;eva.mezatni@eraimmo.fr&gt;', $text);
        $this->assertStringContainsString('Objet : Re: Bon de visite', $text);
        $this->assertStringContainsString('📎 Aucune pièce jointe', $text);
    }

    /* ---------- 4. Garde-fou « Pièce jointe manquante » ---------- */

    public function test_demande_qui_parle_d_un_fichier_sans_fichier_est_bloquee_puis_debloquee(): void
    {
        $this->seedEva();
        $result = $this->compose($this->inbox('Peux tu envoyer ce document à Eva'), ['destinataire' => 'Eva']);

        $mail = $this->outgoing();
        $this->assertSame('attente_pj', $mail->status);
        $this->assertSame(0, $mail->drafts()->count(), 'Aucun brouillon envoyable n\'est créé.');
        $this->assertStringContainsString('⚠️ Pièce jointe manquante', $this->lastTelegram()['text']);
        $this->assertStringContainsString('⚠️ Pièce jointe manquante', $result);

        // Le fichier arrive : le bot propose de le joindre à ce mail.
        $file = $this->receivedFile('BDV Mondragon.pdf');
        $buttons = app(\App\Mailbox\ComposeFlow::class)->buttonsForWaitingMails($file);
        $this->assertSame("pj:{$mail->id}:{$file->id}", $buttons[0][0]['callback_data']);

        $this->click("pj:{$mail->id}:{$file->id}");

        $mail->refresh();
        $this->assertSame('propose', $mail->status);
        $this->assertSame([$file->id], $mail->attachment_ids);
        $this->assertContains('m:'.$mail->drafts()->first()->id.':send', $this->buttonData($this->telegramWith('aperçu avant envoi')));
    }

    /** @return array<string, array{0: string}> */
    public static function mentions(): array
    {
        return [
            'ça' => ['envoie ça à Eva'],
            'ce document' => ['Peux tu envoyer ce document à eva de l’agence d’orange'],
            'ce fichier' => ['transmets ce fichier à Eva'],
            'la pj' => ['envoie la pj à Eva'],
            'ci-joint' => ['écris à Eva avec le bon ci-joint'],
            'pièce jointe' => ['mets le plan en pièce jointe pour Eva'],
            'transmets-lui cela' => ['transmets-lui cela, à Eva'],
            'envoie-le' => ['envoie-le à Eva'],
            'cette photo' => ['Envoie cette photo à Eva'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mentions')]
    public function test_mention_de_piece_jointe_detectee(string $request): void
    {
        $this->assertTrue(Attachments::requestMentions($request), $request);
    }

    /** @return array<string, array{0: string}> */
    public static function noMentions(): array
    {
        return [
            'ça lui va' => ['Écris un mail à Emeline pour lui demander si 19 heures ça lui va demain'],
            'envoie le mail' => ['Envoie le mail à Paul pour le rendez-vous'],
            'ça a marché' => ['Dis à Paul que ça a marché'],
            'rejoint' => ['Préviens Paul que Marc nous a rejoint'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('noMentions')]
    public function test_pas_de_fausse_mention(string $request): void
    {
        $this->assertFalse(Attachments::requestMentions($request), $request);
    }

    public function test_corps_qui_dit_ci_joint_sans_fichier_bloque_l_apercu_et_l_envoi(): void
    {
        $this->seedEva();
        $this->draftReply = ['objet' => 'Bon de visite', 'corps' => "Bonjour Eva,\n\nVeuillez trouver ci-joint le bon de visite.\n\nCordialement,"];

        $this->compose($this->inbox('Écris à Eva pour le bon de visite'), ['destinataire' => 'Eva']);

        $mail = $this->outgoing();
        $draft = $mail->drafts()->first();
        $preview = $this->lastTelegram();
        $this->assertStringContainsString('⚠️ Pièce jointe manquante', $preview['text']);
        $this->assertNotContains("m:{$draft->id}:send", $this->buttonData($preview), 'Pas de bouton ✅ sur un mail bloqué.');

        // Un ancien bouton ✅ ou un appel direct : le bouton refuse…
        $this->click("m:{$draft->id}:send");
        $this->assertStringContainsString('⚠️ Pièce jointe manquante', $this->telegramMessages()->reverse()->values()[1]['text']);
        // … et le point d'envoi aussi, avant toute connexion SMTP.
        try {
            app(MailSender::class)->send($draft->fresh());
            $this->fail('MailSender aurait dû refuser.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('⚠️ Pièce jointe manquante', $e->getMessage());
        }
        $this->assertSame('proposed', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->sent_at);
    }

    public function test_point_d_envoi_bloque_si_la_demande_parlait_d_un_fichier(): void
    {
        $mail = MailMessage::create([
            'message_id' => 'sortant-1@assistant.lucan', 'direction' => 'sortant', 'box' => 'guillaume_lucan_immo',
            'from_email' => 'eva.mezatni@eraimmo.fr', 'status' => 'propose', 'attachment_ids' => [],
            'compose' => ['mentions_attachment' => true],
        ]);
        $draft = MailDraft::create(['mail_message_id' => $mail->id, 'version' => 1, 'to_email' => 'eva.mezatni@eraimmo.fr', 'subject' => 'Document', 'body' => 'Bonjour Eva, voici.', 'status' => 'proposed']);

        $this->expectExceptionMessage('⚠️ Pièce jointe manquante');
        app(MailSender::class)->send($draft);
    }

    public function test_point_d_envoi_bloque_si_le_fichier_a_disparu_du_serveur(): void
    {
        $file = $this->receivedFile('plan.pdf');
        $mail = MailMessage::create([
            'message_id' => 'sortant-2@assistant.lucan', 'direction' => 'sortant', 'box' => 'guillaume_lucan_immo',
            'from_email' => 'eva.mezatni@eraimmo.fr', 'status' => 'propose', 'attachment_ids' => [$file->id],
        ]);
        $draft = MailDraft::create(['mail_message_id' => $mail->id, 'version' => 1, 'to_email' => 'eva.mezatni@eraimmo.fr', 'subject' => 'Plan', 'body' => 'Voici le plan.', 'status' => 'proposed']);
        \Illuminate\Support\Facades\Storage::disk('local')->delete($file->path);

        $this->expectExceptionMessage('⚠️ Pièce jointe manquante');
        app(MailSender::class)->send($draft);
    }
}
