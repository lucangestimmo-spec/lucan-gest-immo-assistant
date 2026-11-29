<?php

/*
 * Point d'entrée du Mac (lucan-agent-mails, brief:pousser) : instantané du brief du matin,
 * docs/briefs/reponse.md §4.1 et §5. Jeton Bearer dont seule l'empreinte est dans .env.
 */

use App\Http\Controllers\MacSnapshotController;
use Illuminate\Support\Facades\Route;

Route::post('/mac/instantane', MacSnapshotController::class)
    ->middleware('throttle:10,1')
    ->name('mac.snapshot');
