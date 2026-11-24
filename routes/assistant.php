<?php

/*
 * À ajouter à la fin de routes/web.php :   require __DIR__.'/assistant.php';
 * et exclure « telegram/* » de la protection CSRF dans bootstrap/app.php (voir INSTALL.md).
 */

use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook');
