<?php

namespace App\Http\Controllers;

use App\Services\Rachats\GoogleSheet;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * Retour de Google après l'autorisation de la Sheet « Veille entreprises ». Le lien n'est valable qu'avec
 * l'état créé par rachats:google-autoriser ; le jeton n'est jamais affiché.
 */
class GoogleSheetsCallbackController extends Controller
{
    public function __invoke(Request $request, GoogleSheet $sheet): Response
    {
        if ($request->filled('error')) {
            return response('Autorisation refusée par Google : '.e((string) $request->query('error')), 400);
        }

        try {
            $email = $sheet->authorize((string) $request->query('code'), (string) $request->query('state'));
        } catch (RuntimeException $e) {
            return response(e($e->getMessage()), 403);
        }

        return response("Autorisation enregistrée pour {$email}. Vous pouvez fermer cette page.");
    }
}
