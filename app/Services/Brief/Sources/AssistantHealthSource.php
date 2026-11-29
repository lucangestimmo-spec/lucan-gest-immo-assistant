<?php

namespace App\Services\Brief\Sources;

use App\Models\AgentRun;
use App\Models\Idea;
use App\Models\MailMessage;
use App\Models\StrategyVersion;
use App\Services\Brief\BriefPart;
use App\Services\Telegram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Base de l'Assistant. Section 4 : mails à décider, stratégie proposée. Section 5, depuis le
 * brief précédent : erreurs des agents (agent_runs), tâches de file en échec, idées.
 */
class AssistantHealthSource
{
    public function collect(Carbon $since): BriefPart
    {
        $part = new BriefPart;

        $mails = MailMessage::whereIn('status', ['propose', 'analyse'])->count();
        if ($mails > 0) {
            $part->add(4, "• Mails à décider : {$mails} (/mails)");
        }
        if (StrategyVersion::where('status', 'proposed')->exists()) {
            $part->add(4, '• Stratégie proposée à valider (/strategie)');
        }

        $errors = AgentRun::whereNotNull('error')->where('error', '!=', '')->where('created_at', '>', $since)
            ->selectRaw('agent, count(*) as total')->groupBy('agent')->orderBy('agent')->pluck('total', 'agent');
        if ($errors->isNotEmpty()) {
            $part->add(5, '• Erreurs des agents : '.$errors->map(fn ($n, $agent) => Telegram::e($agent)." {$n}")->implode(', '));
        }
        $failedJobs = DB::table('failed_jobs')->where('failed_at', '>', $since)->count();
        if ($failedJobs > 0) {
            $part->add(5, "• Tâches de fond en échec : {$failedJobs}");
        }
        $ideas = Idea::where('created_at', '>', $since)->count();
        if ($ideas > 0) {
            $part->add(5, "• Idées notées : {$ideas} (/idees)");
        }

        return $part;
    }
}
