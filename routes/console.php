<?php

use App\Agents\MailAgent;
use App\Agents\StrategyAgent;
use App\Mailbox\MailFetcher;
use App\Mailbox\MimeParser;
use App\Mailbox\ReaderMailbox;
use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Models\MacSnapshot;
use App\Services\Brief\MorningBrief;
use App\Services\Rachats\Alerts;
use App\Services\Rachats\Budget;
use App\Services\Rachats\Collector;
use App\Services\Rachats\Digger;
use App\Services\Rachats\Enricher;
use App\Services\Rachats\GoogleSheet;
use App\Services\Rachats\Passages;
use App\Services\Rachats\RachatsBot;
use App\Services\Rachats\Scorer;
use App\Services\Rachats\SheetExport;
use App\Services\Rachats\Triage;
use App\Services\RelanceService;
use App\Services\Reports;
use App\Services\Telegram;
use App\Telegram\Rachats\RachatsCommandHandler;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/* ---------- Commandes ---------- */

Artisan::command('assistant:relances', function (RelanceService $relances) {
    $this->info($relances->run().' relance(s) envoyée(s).');
})->purpose('Envoie les rappels et relances de tâches dus');

Artisan::command('assistant:point-du-jour', function (MorningBrief $brief, Telegram $telegram) {
    // « La nuit » du brief suivant ne commence qu'après un envoi réussi.
    if ($telegram->send($brief->render()) !== null) {
        $brief->markSent();
    }
})->purpose('Envoie le brief du matin sur Telegram');

Artisan::command('assistant:revue-hebdo', function (Reports $reports, Telegram $telegram) {
    $telegram->send($reports->weeklyReview());
})->purpose('Envoie la revue de la semaine sur Telegram');

Artisan::command('assistant:synthese-mensuelle', function (StrategyAgent $agent, Telegram $telegram) {
    $telegram->send($agent->monthlySynthesis());
})->purpose('Envoie la synthèse mensuelle des opportunités');

Artisan::command('assistant:webhook {--secret=}', function (Telegram $telegram) {
    $secret = $this->option('secret') ?: config('assistant.telegram.webhook_secret');
    if (! $secret) {
        $secret = Str::random(48);
        $this->warn("Aucun secret configuré. Ajoute dans .env : TELEGRAM_WEBHOOK_SECRET={$secret}");
    }
    $url = route('telegram.webhook');
    $result = $telegram->setWebhook($url, $secret);
    $this->info($result ? "Webhook enregistré : {$url}" : 'Échec, vérifie TELEGRAM_BOT_TOKEN et l\'URL HTTPS.');
})->purpose('Déclare l\'URL du webhook auprès de Telegram');

Artisan::command('assistant:jeton-mac', function () {
    $token = bin2hex(random_bytes(48));
    $this->line('Jeton du Mac (à mettre dans ASSISTANT_SNAPSHOT_TOKEN, sur le Mac seulement) :');
    $this->line($token);
    $this->line('Empreinte, pour le .env de ce serveur :');
    $this->line('MAC_SNAPSHOT_TOKEN_SHA256='.hash('sha256', $token));
    $this->warn('Le jeton n\'est stocké nulle part ici : le copier maintenant.');
})->purpose('Génère le jeton du point d\'entrée Mac (brief du matin) et son empreinte');

Artisan::command('assistant:test', function (Telegram $telegram) {
    $telegram->send('Test : la liaison serveur → Telegram fonctionne.');
    $this->info('Message de test envoyé.');
})->purpose('Envoie un message de test sur Telegram');

Artisan::command('assistant:mails {--depuis= : relire les N derniers jours (test)}', function (MailFetcher $fetcher) {
    $days = $this->option('depuis');
    foreach ($fetcher->run($days !== null ? (int) $days : null) as $box => $result) {
        $this->line("{$box} : ".(is_int($result) ? "{$result} nouveau(x) mail(s)" : $result));
    }
})->purpose('Lit les boîtes mail et prépare les réponses à valider sur Telegram');

Artisan::command('assistant:mails-apprendre {box? : clé de la boîte (toutes par défaut)}', function (MailAgent $agent, Telegram $telegram) {
    $keys = $this->argument('box') ? [$this->argument('box')] : array_keys((array) config('mailboxes.boxes'));
    foreach ($keys as $key) {
        $this->info("— {$key}");
        $mailbox = ReaderMailbox::forBox($key);
        $mailbox->connect();
        try {
            $sent = $mailbox->specialFolder('\\Sent');
            if (! $sent) {
                $this->error('Dossier des messages envoyés introuvable (vérifie qu\'il est visible dans IMAP).');

                continue;
            }
            $mailbox->examine($sent);
            $uids = array_slice($mailbox->searchSince(now()->subDays(120)), -15);
            $texts = [];
            foreach ($uids as $uid) {
                $text = MimeParser::parse($mailbox->fetchRaw($uid))->text;
                // On garde le mail écrit, sans l'historique cité en dessous.
                $text = preg_split('/\n(Le .{5,120} a écrit\s*:|On .{5,120} wrote:|-{2,} ?Message d.origine|De ?: .+\n.*Envoyé ?:|>)/u', $text)[0];
                if (mb_strlen(trim($text)) > 40) {
                    $texts[] = trim($text);
                }
            }
        } finally {
            $mailbox->logout();
        }

        if (count($texts) < 3) {
            $this->warn('Pas assez de mails envoyés récents pour apprendre ('.count($texts).').');

            continue;
        }

        $result = $agent->learnStyle($key, $texts);
        $this->line("Signature :\n".($result['signature'] ?? '(aucune trouvée)'));
        $this->line("Style :\n- ".implode("\n- ", $result['style']));
        $telegram->send('<b>Boîte '.Telegram::e((string) config("mailboxes.boxes.{$key}.address"))."</b>\nSignature apprise :\n".Telegram::e($result['signature'] ?? '(aucune)')."\n\nStyle :\n- ".Telegram::e(implode("\n- ", $result['style'])));
    }
})->purpose('Apprend la signature et le style de chaque boîte à partir des mails envoyés');

Artisan::command('rachats:collecter {--source=* : surveillance, bodacc, aspaj, mails (toutes par défaut)} {--jours= : relire les N derniers jours} {--departement=* : BODACC limité à ces départements} {--simulation : rapport seul, rien n\'est enregistré}', function (Collector $collector) {
    $sources = $this->option('source') ?: Collector::SOURCES;
    $days = $this->option('jours') !== null ? (int) $this->option('jours') : null;

    // Simulation : tout est fait (y compris l'extraction des annonces par l'IA), puis annulé.
    $simulation = (bool) $this->option('simulation');
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $report = $collector->run($sources, $days, $this->option('departement'));
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }

    foreach ($report as $source => $result) {
        $this->info(strtoupper($source).($simulation ? ' (simulation)' : ''));
        foreach ($result as $key => $value) {
            if (is_array($value)) {
                $this->line("  {$key} : ".count($value));
                foreach ($value as $label => $item) {
                    $this->line('    - '.(is_string($label) ? "{$label} : " : '').$item);
                }
            } else {
                $this->line("  {$key} : {$value}");
            }
        }
    }
})->purpose('Veille Rachat : lit le BODACC, la liste de surveillance, les offres ASPAJ et les alertes mail');

Artisan::command('rachats:enrichir {--cible=* : numéros de cibles à refaire (toutes les nouvelles par défaut)} {--limite= : nombre maximum de cibles} {--simulation : rapport seul, rien n\'est enregistré}', function (Enricher $enricher, Budget $budget) {
    $simulation = (bool) $this->option('simulation');
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $report = $enricher->run(array_map('intval', $this->option('cible')), $this->option('limite') !== null ? (int) $this->option('limite') : null);
        $spent = $budget->spentThisMonth();
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }

    $this->info('ENRICHISSEMENT'.($simulation ? ' (simulation)' : ''));
    foreach ($report as $key => $lines) {
        $this->line("  {$key} : ".count($lines));
        foreach ($lines as $line) {
            $this->line("    - {$line}");
        }
    }
    $this->line('  dépense IA du mois : '.number_format($spent, 2, ',', ' ').' $ sur '.config('veille_entreprises.max_usd_par_mois').' $');
})->purpose('Veille Rachat : comptes publiés, dette nette et procédures passées des nouvelles cibles');

Artisan::command('rachats:fouiller {cible?* : numéro de cible ou SIREN, même d\'une société qui n\'est pas à vendre (toutes les cibles éligibles par défaut)} {--limite= : nombre maximum de fouilles automatiques} {--simulation : rapport seul, rien n\'est enregistré}', function (Digger $digger, Collector $collector, Enricher $enricher) {
    $simulation = (bool) $this->option('simulation');
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $wanted = $this->argument('cible');
        if ($wanted === []) {
            $report = $digger->digEligible($this->option('limite') !== null ? (int) $this->option('limite') : null);
        } else {
            $report = ['fouillees' => [], 'refus' => [], 'erreurs' => []];
            foreach ($wanted as $key) {
                $target = AcquisitionTarget::where(strlen($key) === 9 ? 'siren' : 'id', $key)->first();
                // Fouille à la demande d'une société inconnue : enregistrée (type « demande »), enrichie, puis fouillée.
                if (! $target && preg_match('/^\d{9}$/', $key) && ($target = $collector->targetOnDemand($key))) {
                    $enricher->enrich($target);
                }
                if (! $target) {
                    $report['erreurs'][] = "{$key} : cible introuvable";

                    continue;
                }
                $result = $digger->dig($target);
                $report[$result['statut']][] = $result['ligne'];
            }
        }
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }

    $this->info('FOUILLE'.($simulation ? ' (simulation)' : '').' : '.$digger->countThisMonth().' / '.config('veille_entreprises.fouille.max_par_mois').' ce mois-ci');
    foreach ($report as $key => $lines) {
        $this->line("  {$key} : ".count($lines));
        foreach ($lines as $line) {
            $this->line("    - {$line}");
        }
    }
})->purpose('Veille Rachat : fouille les cibles à gros CA dont l\'EBE est inconnu (fourchette d\'EBE)');

Artisan::command('rachats:trier {cible?* : numéros de cibles à (re)trier (celles qui attendent par défaut)} {--simulation : rapport seul, rien n\'est enregistré}', function (Triage $triage) {
    $simulation = (bool) $this->option('simulation');
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $report = $triage->run(array_map('intval', $this->argument('cible')));
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }

    $this->info('TRI'.($simulation ? ' (simulation)' : ''));
    foreach ($report as $key => $lines) {
        $this->line("  {$key} : ".count($lines));
        foreach ($lines as $line) {
            $this->line("    - {$line}");
        }
    }
})->purpose('Veille Rachat : filtre sans IA, tri (Haiku) puis site internet des cibles gardées');

Artisan::command('rachats:noter {cible?* : numéros de cibles à (re)noter (celles qui attendent par défaut)} {--simulation : rapport seul, rien n\'est enregistré}', function (Scorer $scorer) {
    $simulation = (bool) $this->option('simulation');
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $report = $scorer->run(array_map('intval', $this->argument('cible')));
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }

    $this->info('NOTATION'.($simulation ? ' (simulation)' : ''));
    foreach ($report as $key => $lines) {
        $this->line("  {$key} : ".count($lines));
        foreach ($lines as $line) {
            $this->line("    - {$line}");
        }
    }
})->purpose('Veille Rachat : fiche (Sonnet) et note sur 100 des cibles gardées par le tri');

Artisan::command('rachats:veille {--source=* : sources de la collecte (toutes par défaut)} {--jours= : relire les N derniers jours} {--departement=* : BODACC limité à ces départements} {--fouilles= : nombre maximum de fouilles de ce passage} {--simulation : tout est fait puis annulé ; rapport JSON dans storage/app/rachats}', function (Budget $budget, Passages $passages) {
    // Chaîne quotidienne : collecte, enrichissement (gratuit), tri et site, fouilles (30 par mois au plus), notation.
    $simulation = (bool) $this->option('simulation');
    $firstRun = (int) AgentRun::max('id');
    $startedAt = now();
    // Erreurs journalisées pendant le passage (une source en panne, une cible en échec) : ligne d'état du lundi.
    $errors = 0;
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$errors) {
        if (in_array($log->level, ['error', 'critical', 'alert', 'emergency'], true)) {
            $errors++;
        }
    });
    if ($simulation) {
        DB::beginTransaction();
    }
    try {
        $this->call('rachats:collecter', array_filter([
            '--source' => $this->option('source') ?: null,
            '--jours' => $this->option('jours'),
            '--departement' => $this->option('departement') ?: null,
        ]));
        $this->call('rachats:enrichir');
        $this->call('rachats:trier');
        $this->call('rachats:fouiller', array_filter(['--limite' => $this->option('fouilles')]));
        $this->call('rachats:noter');
        // Rien dans la Google Sheet en simulation.
        if (! $simulation) {
            $this->call('rachats:sheet');
        }

        // Relevé fait avant l'annulation : en simulation, le journal des appels IA disparaît aussi.
        $runs = AgentRun::where('id', '>', $firstRun)->get();
        $report = [
            'date' => $startedAt->toIso8601String(),
            'simulation' => $simulation,
            'cout_usd' => round($runs->sum(fn ($run) => $budget->costOf($run)), 4),
            'appels_ia' => $runs->countBy('agent')->all(),
            'cibles' => AcquisitionTarget::where('updated_at', '>=', $startedAt)->orderByDesc('score')->get()
                ->map(fn ($t) => [
                    'id' => $t->id, 'nom' => $t->name, 'siren' => $t->siren, 'statut' => $t->status, 'score' => $t->score,
                    'tri' => $t->details['tri'] ?? null, 'fouille' => isset($t->details['fouille']) ? array_diff_key($t->details['fouille'], ['faits' => 1]) : null,
                    'site' => $t->website, 'fiche' => $t->details['fiche'] ?? null,
                ])->all(),
        ];
    } catch (Throwable $e) {
        // Échec du passage réel : alerte immédiate sur le bot Lucan Rachats.
        if (! $simulation) {
            $passages->failed($e);
        }

        throw $e;
    } finally {
        if ($simulation) {
            DB::rollBack();
        }
    }
    if (! $simulation) {
        $passages->succeeded($errors, $report['cout_usd']);
    }

    $path = 'rachats/veille-'.$startedAt->format('Ymd-His').($simulation ? '-simulation' : '').'.json';
    Storage::put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $this->info('Coût IA de ce passage : '.number_format($report['cout_usd'], 4, ',', ' ').' $ ; rapport : '.Storage::path($path));
})->purpose('Veille Rachat : collecte, enrichissement, tri, fouille et notation en une passe');

/* ---------- Planification (cron : * * * * * php artisan schedule:run) ---------- */

$tz = config('assistant.timezone');

Schedule::command('assistant:relances')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('assistant:mails')->everyFiveMinutes()->withoutOverlapping(20);
Schedule::command('assistant:point-du-jour')->dailyAt('07:30')->timezone($tz);
Schedule::command('assistant:revue-hebdo')->weeklyOn(5, '17:00')->timezone($tz);
Schedule::command('model:prune', ['--model' => [MacSnapshot::class]])->dailyAt('04:00')->timezone($tz);
Schedule::command('assistant:synthese-mensuelle')->monthlyOn(1, '08:00')->timezone($tz);

// Traite la file d'attente sans superviseur (adapté à CloudPanel).
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')->everyMinute()->withoutOverlapping();

// Veille Rachat : seulement quand RACHATS_PLANIFICATION=true dans le .env.
if (config('veille_entreprises.planification')) {
    Schedule::command('rachats:veille')->dailyAt('06:30')->timezone($tz)->withoutOverlapping(120);
    Schedule::command('rachats:resume')->dailyAt('07:45')->timezone($tz);
    Schedule::command('rachats:resume --hebdo')->weeklyOn(1, '08:00')->timezone($tz);
    Schedule::command('rachats:controle')->dailyAt('08:30')->timezone($tz);
}

Artisan::command('rachats:google-autoriser', function (GoogleSheet $sheet) {
    // Étape 5 : lien à ouvrir une fois, connecté à guillaume.lucan.immo@gmail.com.
    if (! $sheet->configured()) {
        $this->error('GOOGLE_SHEETS_CLIENT_ID et GOOGLE_SHEETS_CLIENT_SECRET manquent dans le .env (puis php artisan config:cache).');

        return 1;
    }
    $this->line('Ouvrez ce lien (valable 30 minutes) avec le compte '.config('services.google_sheets.account').' :');
    $this->line($sheet->authorizationUrl());
})->purpose('Veille Rachat : lien d\'autorisation Google pour la Sheet « Veille entreprises »');

Artisan::command('rachats:sheet', function (SheetExport $export, GoogleSheet $sheet) {
    // Étape 5 : cibles notées et surveillance vers la Google Sheet (jamais en simulation).
    if (! $sheet->connected()) {
        $this->warn('Google Sheet non autorisée : php artisan rachats:google-autoriser. Rien n\'est écrit.');

        return 0;
    }
    $report = $export->run();
    $this->info("Sheet : {$report['ajoutees']} cible(s) ajoutée(s), {$report['mises_a_jour']} mise(s) à jour, {$report['surveillance']} société(s) surveillée(s).");
    $this->line($report['url']);
})->purpose('Veille Rachat : met à jour la Google Sheet « Veille entreprises »');

Artisan::command('rachats:webhook', function (RachatsBot $bot) {
    // Étape 6 : déclare le webhook du bot Lucan Rachats et son menu de commandes.
    if (! $bot->configured()) {
        $this->error('RACHATS_BOT_TOKEN manque dans le .env (puis php artisan config:cache).');

        return 1;
    }
    $url = route('rachats.webhook');
    $result = $bot->call('setWebhook', [
        'url' => $url, 'secret_token' => $bot->webhookSecret(),
        'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => true,
    ]);
    $bot->call('setMyCommands', ['commands' => collect(RachatsCommandHandler::COMMANDS)->map(fn ($description, $command) => ['command' => $command, 'description' => $description])->values()->all()]);
    $this->info($result ? "Webhook Lucan Rachats enregistré : {$url}" : 'Échec : vérifie RACHATS_BOT_TOKEN et l\'URL HTTPS.');
})->purpose('Veille Rachat : déclare le webhook du bot Lucan Rachats auprès de Telegram');

Artisan::command('rachats:resume {--hebdo : annonces de cession de la semaine, toujours envoyé avec l\'état de la veille (sinon procédures collectives depuis hier, seulement s\'il y en a)}', function (Alerts $alerts, Passages $passages) {
    $result = $this->option('hebdo')
        ? $alerts->summary('a_vendre', now()->subWeek(), $passages->weekState())
        : $alerts->summary('difficulte', now()->subDay());
    $this->info("Résumé envoyé : {$result}.");
})->purpose('Veille Rachat : résumé quotidien ou hebdomadaire sur le bot Lucan Rachats');

Artisan::command('rachats:controle', function (Passages $passages) {
    // Planifié à 08:30 : la veille de 06:30 doit avoir laissé une trace, sinon alerte sur le bot.
    $this->info($passages->checkToday() ? 'Veille passée aujourd\'hui.' : 'Aucun passage aujourd\'hui : alerte envoyée.');
})->purpose('Veille Rachat : alerte sur le bot Lucan Rachats si la veille du matin n\'a pas tourné');
