<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\TaskActions;
use App\Services\Telegram;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Décisions de Guillaume sur une cible (boutons du bot Lucan Rachats). Elles sont gardées dans la fiche
 * (exemples pour les prochaines notes), reportées dans la colonne « Statut » de la Google Sheet, et
 * « Étudier » crée une tâche dans le Chef, relancée sur le bot de l'assistant.
 */
class Decisions
{
    private const AWAITING = 'rachats:awaiting-reason';

    public function __construct(private TaskActions $tasks, private Watchlist $watchlist, private SheetExport $sheet) {}

    public function study(AcquisitionTarget $target): string
    {
        $this->decide($target, 'a_etudier', 'Étudier');
        $deadline = $target->details['fiche']['date_limite_offre'] ?? null;
        $task = $this->tasks->create(
            "Étudier la reprise de {$target->name} (cible #{$target->id})",
            now()->addDay()->toDateString(),
            notes: implode("\n", array_filter([
                'Veille Rachat, score '.($target->score ?? '?').'/100.',
                $deadline ? "Date limite d'offre : {$deadline}." : null,
                $target->url,
            ])),
        );

        return 'À étudier : '.Telegram::e($target->name).". Tâche #{$task->id} créée dans le Chef pour demain, relancée sur le bot de l'assistant.";
    }

    public function follow(AcquisitionTarget $target): string
    {
        $this->decide($target, 'suivi', 'Suivre');
        $watched = $target->siren && $this->watchlist->add($target->siren, $target->name);

        return 'Suivie : '.Telegram::e($target->name).($watched ? ', ajoutée à la liste de surveillance.' : '.');
    }

    public function dismiss(AcquisitionTarget $target): string
    {
        $this->decide($target, 'ecarte', 'Pas intéressé');
        Cache::put(self::AWAITING, $target->id, now()->addMinutes(30));

        return 'Écartée : '.Telegram::e($target->name).'. Pourquoi ? Une phrase suffit (facultatif, elle guidera les prochaines notes).';
    }

    /** Message texte reçu juste après « Pas intéressé » : la raison. */
    public function reason(string $text): ?string
    {
        $target = AcquisitionTarget::find(Cache::pull(self::AWAITING));
        if (! $target) {
            return null;
        }
        $details = (array) $target->details;
        $details['decision']['raison'] = mb_substr(trim($text), 0, 300);
        $target->update(['details' => $details]);

        return 'Raison notée pour '.Telegram::e($target->name).'.';
    }

    private function decide(AcquisitionTarget $target, string $status, string $choice): void
    {
        $details = (array) $target->details;
        $details['decision'] = ['choix' => $choice, 'date' => now()->toDateString()];
        $target->update(['status' => $status, 'details' => $details]);

        try {
            $this->sheet->setStatus($target);
        } catch (Throwable $e) {
            report($e); // La décision est enregistrée ; la Sheet sera juste en retard.
        }
    }
}
