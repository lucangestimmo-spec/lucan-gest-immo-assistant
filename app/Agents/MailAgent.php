<?php

namespace App\Agents;

use App\Mailbox\MailSender;
use App\Models\Dossier;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\Setting;
use App\Services\Claude;
use App\Services\TaskActions;

/**
 * Agent Réponses :
 *  1. tri rapide (petit modèle) : catégorie, urgence, réponse nécessaire, tâches ;
 *  2. rédaction (grand modèle) seulement pour les mails à présenter à Guillaume.
 */
class MailAgent
{
    public function __construct(private Claude $claude, private TaskActions $tasks) {}

    /** @return bool true si le mail doit être présenté sur Telegram */
    public function analyze(MailMessage $mail): bool
    {
        $triage = $this->claude->json(
            'mails-tri',
            config('assistant.anthropic.model_fast'),
            $this->triageSystem(),
            $this->mailContext($mail, 6000),
            3000,
        );

        $category = (string) ($triage['categorie'] ?? 'autre');
        $urgent = (bool) ($triage['urgent'] ?? false);
        $needsReply = (bool) ($triage['besoin_reponse'] ?? false);
        $channel = in_array($triage['canal_reponse'] ?? '', ['email', 'texte_a_copier', 'aucun'], true) ? $triage['canal_reponse'] : 'email';
        if ($this->isNoReply($mail)) {
            $channel = $needsReply ? 'texte_a_copier' : 'aucun';
        }

        // Un mail vu dans une boîte pro (ex. copie Biens/Opérations déposée par l'agent du Mac)
        // ou classé Biens/Opérations/À traiter est traité comme pro, même s'il vient de la boîte perso.
        $boxes = array_unique(array_merge([$mail->box], $mail->seen_in ?? []));
        $pro = (bool) array_filter($boxes, fn ($b) => config("mailboxes.boxes.{$b}.policy", 'all') === 'all')
            || (bool) array_intersect($mail->labels ?? [], ['Agent/Biens', 'Agent/Opérations', 'Agent/À traiter']);
        $policy = $pro ? 'all' : 'urgent_only';
        $present = $policy === 'urgent_only'
            ? ($urgent || $category === 'notaire')
            : ($needsReply || $urgent);

        $dossierId = null;
        if (! empty($triage['dossier'])) {
            $dossierId = Dossier::where('name', 'like', '%'.$triage['dossier'].'%')->value('id');
        }

        $mail->update([
            'category' => $category,
            'urgent' => $urgent,
            'needs_reply' => $needsReply,
            'reply_channel' => $channel,
            'summary' => (string) ($triage['resume'] ?? ''),
            'dossier_id' => $dossierId,
            'status' => $present ? 'analyse' : 'silencieux',
        ]);

        if (! $present) {
            return false;
        }

        // Les tâches cachées dans le mail rejoignent l'échelle de relance.
        $taskIds = [];
        foreach (array_slice((array) ($triage['taches'] ?? []), 0, 3) as $task) {
            if (empty($task['titre'])) {
                continue;
            }
            $created = $this->tasks->create(
                (string) $task['titre'],
                $task['date'] ?? null,
                $task['heure'] ?? null,
                $dossierId,
                "Issue du mail de {$mail->sender()} : {$mail->subject}",
            );
            $taskIds[] = $created->id;
        }
        $mail->update(['task_ids' => $taskIds]);

        if ($needsReply && $channel !== 'aucun') {
            $this->draft($mail);
        }

        return true;
    }

    public function draft(MailMessage $mail, ?MailDraft $previous = null, ?string $instruction = null): MailDraft
    {
        if ($mail->direction === 'sortant') {
            return $this->compose($mail, $previous, $instruction);
        }

        $prompt = $this->mailContext($mail, (int) config('mailboxes.max_body_chars'));
        if ($previous) {
            $prompt .= "\n\nRÉPONSE PROPOSÉE PRÉCÉDEMMENT\n{$previous->body}\n\nCORRECTION DEMANDÉE PAR GUILLAUME\n{$instruction}\n\nRéécris la réponse complète en appliquant exactement cette correction.";
        }

        $response = $this->claude->message(
            'mails-redaction',
            config('assistant.anthropic.model_smart'),
            $this->draftSystem($mail),
            [['role' => 'user', 'content' => $prompt]],
            [],
            1500,
        );
        $body = trim($this->claude->text($response['content'] ?? []));

        if ($previous) {
            MailDraft::where('mail_message_id', $mail->id)->where('status', 'proposed')->update(['status' => 'superseded']);
        }

        $draft = MailDraft::create([
            'mail_message_id' => $mail->id,
            'version' => (int) MailDraft::where('mail_message_id', $mail->id)->max('version') + 1,
            'to_email' => $mail->reply_to ?: (string) $mail->from_email,
            'subject' => preg_match('/^(re|tr|fwd?)\s*:/i', (string) $mail->subject) ? (string) $mail->subject : 'Re: '.$mail->subject,
            'body' => $body,
            'instruction' => $instruction,
            'status' => 'proposed',
        ]);
        $mail->update(['status' => 'propose']);

        return $draft;
    }

    /** Nouveau mail demandé par Guillaume (direction « sortant »). */
    private function compose(MailMessage $mail, ?MailDraft $previous, ?string $instruction): MailDraft
    {
        $history = MailMessage::where('direction', 'entrant')->where('from_email', $mail->from_email)
            ->latest('received_at')->limit(3)->get()
            ->map(fn ($m) => '- '.$m->received_at?->format('d/m/Y').' « '.$m->subject.' » : '.mb_substr((string) $m->body_text, 0, 600))
            ->implode("\n");

        $files = $mail->attachments();
        $prompt = 'DESTINATAIRE : '.($mail->from_name ? "{$mail->from_name} <{$mail->from_email}>" : $mail->from_email)."\n"
            .'BOÎTE D\'ENVOI : '.$mail->boxAddress().' ('.config("mailboxes.boxes.{$mail->box}.role").")\n"
            .'DATE : '.now()->translatedFormat('l d F Y')."\n"
            .'OBJET SOUHAITÉ : '.($mail->subject ?: '(à proposer)')."\n"
            .'PIÈCES JOINTES : '.($files->isEmpty()
                ? 'AUCUNE. N\'écris ni « ci-joint », ni « en pièce jointe », ni « je vous joins ».'
                : $files->map(fn ($f) => $f->file_name)->implode(', ').' (déjà jointes au mail : tu peux les annoncer).')."\n\n"
            ."CONSIGNE DE GUILLAUME\n{$mail->body_text}"
            .($history ? "\n\nDERNIERS MAILS REÇUS DE CE CONTACT\n{$history}" : '');
        if ($previous) {
            $prompt .= "\n\nVERSION PRÉCÉDENTE\nObjet : {$previous->subject}\n{$previous->body}\n\nCORRECTION DEMANDÉE PAR GUILLAUME\n{$instruction}\n\nRéécris le mail complet en appliquant exactement cette correction.";
        }

        $style = (array) (Setting::get("mail.style.{$mail->box}") ?? []);
        $result = $this->claude->json(
            'mails-nouveau',
            config('assistant.anthropic.model_smart'),
            'Tu rédiges un nouveau mail au nom de Guillaume Bretillard (SARL Lucan Horizon, marchand de biens), à partir de sa consigne.'
            .($style ? "\nSon style d'écriture habituel :\n- ".implode("\n- ", $style) : '')
            ."\n\nRègles :\n"
            ."- Vouvoiement, sauf si la consigne ou l'historique montrent que Guillaume tutoie ce contact.\n"
            ."- Orthographe, accords et ponctuation irréprochables (pas d'espace avant un point, « s'il vous plaît » plutôt que « svp »), même si les exemples de style contiennent des fautes.\n"
            ."- Court et direct : formule d'appel avec le nom si on le connaît, la demande claire, une formule de politesse, SANS signature (ajoutée automatiquement).\n"
            ."- N'invente aucun fait, prix, date ou engagement absent de la consigne ; écris [à compléter : …] si une information manque.\n"
            .'Format : {"objet": "objet court et précis", "corps": "texte du mail"}',
            $prompt,
            1500,
        );

        $subject = trim((string) ($mail->subject ?: ($result['objet'] ?? '')));
        if ($previous && ! $mail->subject) {
            $subject = trim((string) ($result['objet'] ?? $previous->subject));
        }

        if ($previous) {
            MailDraft::where('mail_message_id', $mail->id)->where('status', 'proposed')->update(['status' => 'superseded']);
        }

        $draft = MailDraft::create([
            'mail_message_id' => $mail->id,
            'version' => (int) MailDraft::where('mail_message_id', $mail->id)->max('version') + 1,
            'to_email' => (string) $mail->from_email,
            'subject' => $subject !== '' ? $subject : 'Message de Guillaume Bretillard',
            'body' => trim((string) ($result['corps'] ?? '')),
            'instruction' => $instruction,
            'status' => 'proposed',
        ]);
        $mail->update(['status' => 'propose']);

        return $draft;
    }

    /** Apprend la signature et le style d'une boîte à partir de mails envoyés. */
    public function learnStyle(string $box, array $sentTexts): array
    {
        $samples = implode("\n\n=====\n\n", array_map(fn ($t) => mb_substr($t, 0, 2500), $sentTexts));

        $result = $this->claude->json(
            'mails-style',
            config('assistant.anthropic.model_smart'),
            "Tu analyses des mails envoyés par Guillaume Bretillard depuis une même boîte. Extrais :\n"
            ."- signature : le bloc de signature qu'il utilise le plus souvent, recopié exactement (lignes séparées par \\n), sans la formule de politesse qui précède et sans les mentions légales automatiques (forme juridique, SIRET, capital) ; null s'il n'en met pas ;\n"
            ."- style : 5 à 8 consignes courtes décrivant sa façon d'écrire (formules d'ouverture et de clôture, longueur, ton, tournures récurrentes). Ne décris ni les fautes, ni les abréviations, ni la ponctuation approximative : on veut reproduire son ton, pas ses fautes.\n"
            .'Format : {"signature": "…" ou null, "style": ["…", "…"]}',
            "MAILS ENVOYÉS\n\n{$samples}",
            1500,
        );

        $signature = is_string($result['signature'] ?? null) ? trim($result['signature']) : null;
        $style = array_values(array_filter(array_map('strval', (array) ($result['style'] ?? []))));

        if ($signature) {
            Setting::put("mail.signature.{$box}", $signature);
        }
        Setting::put("mail.style.{$box}", $style);

        return ['signature' => $signature, 'style' => $style];
    }

    private function triageSystem(): string
    {
        $dossiers = Dossier::where('status', '!=', 'clos')->pluck('name')->implode(', ') ?: '(aucun)';
        $today = now()->translatedFormat('l d F Y');

        return <<<PROMPT
Tu tries les mails reçus par Guillaume Bretillard, gérant de SARL Lucan Horizon (marchand de biens dans le Vaucluse, le Gard et les Bouches-du-Rhône, éditeur de SaaS). Nous sommes le {$today}.

Réponds pour le mail fourni :
- categorie : notaire, banque, comptable, administration, agent_immo, vendeur, acheteur, artisan, partenaire, investisseur, client_saas, leboncoin, facture, perso, autre ;
- urgent : true seulement si un délai court (sous 72 h), un risque financier ou juridique, ou une demande expresse d'urgence ;
- besoin_reponse : true dès qu'une personne réelle (pas un envoi automatique, une newsletter ou une notification) pose une question ou demande quelque chose : un document, un rappel, un rendez-vous, une décision, un prix. Même si l'action principale est un appel, un mot de réponse écrit est attendu. false seulement pour un mail purement informatif ou automatique ;
- canal_reponse : email ; texte_a_copier si la réponse doit passer par une messagerie (leboncoin, plateforme) ; aucun ;
- resume : 2 phrases maximum, factuel, avec les montants et dates cités ;
- dossier : le dossier concerné parmi [{$dossiers}], ou null ;
- taches : actions concrètes que Guillaume doit faire (au plus 3), avec date (YYYY-MM-DD) et heure (HH:MM) seulement si le mail en donne. Pas de tâche « répondre au mail » : la réponse est gérée à part.

Format : {"categorie": "…", "urgent": false, "besoin_reponse": false, "canal_reponse": "email", "resume": "…", "dossier": null, "taches": [{"titre": "…", "date": null, "heure": null}]}
PROMPT;
    }

    private function draftSystem(MailMessage $mail): string
    {
        $role = config("mailboxes.boxes.{$mail->box}.role");
        $style = (array) (Setting::get("mail.style.{$mail->box}") ?? []);
        $styleText = $style ? "\nSon style d'écriture habituel :\n- ".implode("\n- ", $style) : '';
        $channel = $mail->reply_channel === 'texte_a_copier'
            ? "\nCette réponse sera copiée dans une messagerie (leboncoin ou plateforme) : texte court, sans objet, sans formule de lettre."
            : '';

        return <<<PROMPT
Tu rédiges, au nom de Guillaume Bretillard, la réponse au mail fourni. Boîte d'envoi : {$role}.{$styleText}{$channel}

Règles :
- Vouvoiement, sauf si l'expéditeur tutoie déjà Guillaume dans ce fil.
- Orthographe, accords et ponctuation irréprochables (pas d'espace avant un point, majuscules et accents corrects, « s'il vous plaît » plutôt que « svp »), même si les exemples de style contiennent des fautes.
- Français, ton professionnel, courtois et direct ; court (5 à 10 lignes en général).
- N'invente jamais un fait, un prix, une date, une disponibilité ou un engagement. Quand une information manque, écris [à compléter : …] à l'endroit voulu.
- Réponds à toutes les questions posées, et propose une suite concrète quand c'est utile.
- Termine par une formule de politesse, mais SANS signature : elle est ajoutée automatiquement.
- Renvoie uniquement le texte de la réponse, sans objet, sans commentaire.
PROMPT;
    }

    private function mailContext(MailMessage $mail, int $maxChars): string
    {
        $to = implode(', ', array_map(fn ($a) => $a['email'], $mail->to ?? []));

        return 'BOÎTE : '.config("mailboxes.boxes.{$mail->box}.address")."\n"
            ."DE : {$mail->sender()}\n"
            ."À : {$to}\n"
            .'DATE : '.$mail->received_at?->translatedFormat('l d F Y H:i')."\n"
            ."OBJET : {$mail->subject}\n\n"
            .mb_substr((string) $mail->body_text, 0, $maxChars);
    }

    public function isNoReply(MailMessage $mail): bool
    {
        return (bool) preg_match('/(no-?reply|ne-pas-repondre|notification|mailer-daemon|@leboncoin\.fr$)/i', $mail->reply_to ?: (string) $mail->from_email);
    }

    public static function preview(MailDraft $draft): string
    {
        return $draft->mail->reply_channel === 'texte_a_copier'
            ? $draft->body
            : MailSender::fullBody($draft->body, $draft->mail->box);
    }
}
