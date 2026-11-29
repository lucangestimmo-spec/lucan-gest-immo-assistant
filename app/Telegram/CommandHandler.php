<?php

namespace App\Telegram;

use App\Agents\StrategyAgent;
use App\Jobs\EvaluateIdea;
use App\Mailbox\MailActions;
use App\Models\Idea;
use App\Models\MailMessage;
use App\Services\Awaiting;
use App\Services\Reports;
use App\Services\Telegram;

/**
 * Commandes « / » : lues directement en base, sans appel au modèle (instantané et gratuit).
 */
class CommandHandler
{
    public function __construct(private Reports $reports, private Telegram $telegram, private StrategyAgent $strategy, private MailActions $mails) {}

    /** Renvoie la réponse envoyée, ou null si la commande est inconnue (le Chef s'en charge). */
    public function handle(string $text): ?string
    {
        [$command, $argument] = array_pad(explode(' ', trim($text), 2), 2, null);
        $command = strtolower(explode('@', $command)[0]);

        $reply = match ($command) {
            '/start', '/aide' => $this->help(),
            '/jour' => $this->reports->dailyBrief(),
            '/taches' => $this->reports->openTasks(),
            '/idees' => $this->reports->recentIdeas(),
            '/strategie' => $this->reports->strategy(),
            '/actifs' => $this->reports->assets(),
            '/semaine' => $this->reports->weeklyReview(),
            '/strategie_init' => $this->startStrategyInterview(),
            '/evaluer' => $this->reevaluate($argument),
            '/annuler' => $this->cancel(),
            '/mails' => $this->pendingMails(),
            '/mail' => $this->showMail($argument),
            default => null,
        };

        if ($reply !== null && $reply !== '') {
            $this->telegram->send($reply);
        }

        return $reply;
    }

    private function help(): string
    {
        return implode("\n", [
            '<b>Assistant Guillaume Lucan</b>',
            "Écris ou dicte librement : idées, choses à faire, points d'avancement. J'enregistre tout et je te relance.",
            '',
            '/jour — brief du matin',
            '/taches — tâches ouvertes',
            '/idees — dernières idées',
            '/strategie — stratégie en cours',
            '/strategie_init — entretien pour la stratégie v1',
            '/actifs — inventaire de ce que tu as créé',
            '/semaine — revue de la semaine',
            '/evaluer 12 — réévaluer l\'idée #12',
            '/mails — réponses aux mails en attente',
            '/mail 12 — revoir le mail #12 et sa réponse proposée',
            '/annuler — annuler une question en attente',
        ]);
    }

    private function startStrategyInterview(): string
    {
        Awaiting::set('strategy_init', minutes: 24 * 60);

        return $this->strategy->questionsMessage();
    }

    private function reevaluate(?string $argument): string
    {
        $idea = Idea::find((int) $argument);
        if (! $idea) {
            return 'Indique le numéro de l\'idée, par exemple /evaluer 12.';
        }
        EvaluateIdea::dispatch($idea);

        return "Réévaluation de l'idée #{$idea->id} lancée.";
    }

    private function pendingMails(): string
    {
        $mails = MailMessage::whereIn('status', ['propose', 'analyse'])->orderBy('received_at')->limit(20)->get();
        if ($mails->isEmpty()) {
            return 'Aucun mail en attente de ta décision.';
        }

        return "<b>Mails en attente ({$mails->count()})</b>\n".$mails->map(fn ($m) => "• /mail {$m->id} — ".Telegram::e(str($m->sender())->limit(40)).' : '.Telegram::e(str($m->subject)->limit(60)).($m->urgent ? ' (urgent)' : ''))->implode("\n");
    }

    private function showMail(?string $argument): string
    {
        $mail = MailMessage::find((int) $argument);
        if (! $mail) {
            return 'Indique le numéro du mail, par exemple /mail 12 (liste : /mails).';
        }
        $this->mails->present($mail);

        return '';
    }

    private function cancel(): string
    {
        Awaiting::clear();

        return 'Question en attente annulée.';
    }
}
