<?php

namespace App\Http\Controllers;

use App\Models\MacSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Instantané du Mac pour le brief du matin (contrat version 1, docs/briefs/reponse.md §5).
 * Fermé par défaut : sans empreinte de jeton dans .env, 403. Liste blanche stricte des clés,
 * chaînes courtes, aucun texte libre ; le corps n'est jamais journalisé.
 */
class MacSnapshotController extends Controller
{
    private const MAX_BYTES = 65536;

    private const MAX_STRING = 120;

    public function __invoke(Request $request): JsonResponse
    {
        $hash = strtolower(trim((string) config('assistant.mac_snapshot.token_sha256')));
        $token = (string) $request->bearerToken();
        if ($hash === '' || $token === '' || ! hash_equals($hash, hash('sha256', $token))) {
            abort(403);
        }
        if (strlen($request->getContent()) > self::MAX_BYTES) {
            abort(413);
        }
        if ($request->header('X-Snapshot-Version') !== '1') {
            throw ValidationException::withMessages(['version' => 'En-tête X-Snapshot-Version: 1 attendu.']);
        }

        $payload = $request->json()->all();
        $this->rejectUnknownKeys($payload);
        Validator::make($payload, $this->rules())->validate();

        $snapshot = MacSnapshot::create([
            'version' => 1,
            'generated_at' => Carbon::parse($payload['genere_le'])->setTimezone(config('app.timezone')),
            'received_at' => now(),
            'payload' => $payload,
        ]);

        return response()->json(['recu_le' => $snapshot->received_at->toIso8601String()], 201);
    }

    /** Toute clé hors contrat, ou toute chaîne trop longue : 422, sans recopier la valeur. */
    private function rejectUnknownKeys(array $payload): void
    {
        $allowed = array_keys($this->rules());
        $errors = [];
        foreach (Arr::dot($payload) as $key => $value) {
            $pattern = preg_replace('/\.\d+(?=\.|$)/', '.*', (string) $key);
            if (! in_array($pattern, $allowed, true)) {
                $errors[$key] = 'Clé inconnue.';
            } elseif (is_string($value) && mb_strlen($value) > self::MAX_STRING) {
                $errors[$key] = 'Chaîne trop longue.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        $count = ['sometimes', 'integer', 'min:0', 'max:100000'];
        $date = ['nullable', 'date'];

        return [
            'version' => ['required', 'integer', 'in:1'],
            'genere_le' => ['required', 'date'],

            'a_payer' => ['present', 'array', 'max:300'],
            'a_payer.*' => ['array'],
            'a_payer.*.organisation' => ['required', 'in:perso,pro'],
            'a_payer.*.emetteur' => ['required', 'string'],
            'a_payer.*.montant' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'a_payer.*.echeance' => ['required', 'date_format:Y-m-d'],
            'a_payer.*.echeance_estimee' => ['required', 'boolean'],
            'a_payer.*.statut' => ['required', 'in:question,a_payer,prelevement,payee_declaree'],

            'garanties' => ['present', 'array', 'max:300'],
            'garanties.*' => ['array'],
            'garanties.*.produit' => ['required', 'string'],
            'garanties.*.emetteur' => ['nullable', 'string'],
            'garanties.*.fin' => ['required', 'date_format:Y-m-d'],

            'a_valider' => ['required', 'array'],
            'a_valider.factures_pro' => ['sometimes', 'array'],
            'a_valider.factures_pro.a_valider' => $count,
            'a_valider.factures_pro.a_choisir' => $count,
            'a_valider.factures_pro.vers_perso' => $count,
            'a_valider.factures_pro.envoi_en_cours' => $count,
            'a_valider.papiers' => ['sometimes', 'array'],
            'a_valider.papiers.a_confirmer' => $count,
            'a_valider.papiers.questions' => $count,
            'a_valider.papiers.erreur_lecture' => $count,
            'a_valider.envois_finance' => ['sometimes', 'array'],
            'a_valider.envois_finance.lucan' => ['sometimes', 'array'],
            'a_valider.envois_finance.lucan.a_confirmer' => $count,
            'a_valider.envois_finance.lucan.erreur' => $count,
            'a_valider.envois_finance.foyer' => ['sometimes', 'array'],
            'a_valider.envois_finance.foyer.a_confirmer' => $count,
            'a_valider.envois_finance.foyer.erreur' => $count,
            'a_valider.a_payer_question' => $count,
            'a_valider.sous_dossiers' => $count,

            'bugs' => ['present', 'array', 'max:50'],
            'bugs.*' => ['array'],
            'bugs.*.app' => ['required', Rule::in((array) config('assistant.mac_snapshot.apps'))],
            'bugs.*.nombre' => ['required', 'integer', 'min:0', 'max:100000'],
            'bugs.*.critiques' => ['required', 'integer', 'min:0', 'max:100000'],
            'bugs.*.depuis' => $date,

            'sante' => ['required', 'array'],
            'sante.dernier_tri_reussi' => $date,
            'sante.echecs' => ['present', 'array', 'max:50'],
            'sante.echecs.*' => ['array'],
            'sante.echecs.*.commande' => ['required', Rule::in((array) config('assistant.mac_snapshot.commands'))],
            'sante.echecs.*.echecs' => ['required', 'integer', 'min:0', 'max:100000'],
            'sante.echecs.*.depuis' => $date,
            'sante.finance_echecs_consecutifs' => ['sometimes', 'array'],
            'sante.finance_echecs_consecutifs.lucan' => $count,
            'sante.finance_echecs_consecutifs.foyer' => $count,

            'sauvegardes' => ['required', 'array'],
            'sauvegardes.index_papiers' => ['nullable', 'array'],
            'sauvegardes.index_papiers.statut' => ['required_with:sauvegardes.index_papiers', 'in:ok,echec,inconnu'],
            'sauvegardes.index_papiers.le' => $date,
        ];
    }
}
