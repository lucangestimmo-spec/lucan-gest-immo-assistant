<?php

use Illuminate\Support\Facades\Route;

// Pages publiques demandées par Google pour publier l'application OAuth (accès sans connexion).
Route::view('/', 'public.accueil')->name('accueil');
Route::view('/confidentialite', 'public.confidentialite')->name('confidentialite');
require __DIR__.'/assistant.php';
