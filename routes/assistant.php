<?php

/*
 * À ajouter à la fin de routes/web.php :   require __DIR__.'/assistant.php';
 * et exclure « telegram/* » de la protection CSRF dans bootstrap/app.php (voir INSTALL.md).
 */

use App\Http\Controllers\GoogleSheetsCallbackController;
use App\Http\Controllers\RachatsWebhookController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook');

// Bot « Lucan Rachats » (veille Rachat, étape 6) : son propre webhook et son propre secret.
Route::post('/telegram/rachats', RachatsWebhookController::class)->name('rachats.webhook');

// Retour de l'autorisation Google (veille Rachat, étape 5).
Route::get('/google/sheets/callback', GoogleSheetsCallbackController::class)->name('google.sheets.callback');
