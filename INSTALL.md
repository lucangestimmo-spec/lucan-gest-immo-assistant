# Assistant Guillaume Lucan — installation de la phase 1

Phase 1 = le socle : bot Telegram, Chef, idées évaluées contre la stratégie et les actifs, tâches avec échelle de relance, point du jour, revue du vendredi, synthèse mensuelle.

Ces fichiers se déposent dans un projet **Laravel 12 neuf**. Ils n'ont aucune dépendance en dehors de Laravel (Telegram et Claude sont appelés en HTTP direct).

## 1. Créer le projet

```bash
composer create-project laravel/laravel assistant-guillaume-lucan
cd assistant-guillaume-lucan
```

Copie ensuite le contenu de l'archive à la racine du projet. `routes/console.php` remplace celui d'origine (qui ne contient qu'une commande d'exemple).

## 2. Brancher la route du webhook

À la fin de `routes/web.php` :

```php
require __DIR__.'/assistant.php';
```

Dans `bootstrap/app.php`, exclure le webhook de la protection CSRF :

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: ['telegram/*']);
})
```

## 3. Fichier .env

```dotenv
APP_NAME="Assistant Guillaume Lucan"
APP_URL=https://assistant.lucan-gest-immo.fr
APP_TIMEZONE=Europe/Paris
APP_LOCALE=fr

DB_CONNECTION=mysql
# … identifiants MySQL créés dans CloudPanel

QUEUE_CONNECTION=database
CACHE_STORE=database

TELEGRAM_BOT_TOKEN=          # donné par BotFather
TELEGRAM_OWNER_ID=           # ton identifiant numérique (étape 6)
TELEGRAM_WEBHOOK_SECRET=     # chaîne aléatoire, ex. sortie de : php -r "echo bin2hex(random_bytes(24));"

ANTHROPIC_API_KEY=
ANTHROPIC_MODEL_FAST=claude-haiku-5-5
ANTHROPIC_MODEL_SMART=claude-sonnet-5-5
```

Si `config/app.php` lit le fuseau en dur (`'timezone' => 'UTC'`), remplace-le par `env('APP_TIMEZONE', 'Europe/Paris')`.

## 4. Base de données

```bash
php artisan migrate
php artisan db:seed --class=AssetSeeder
```

Le seeder pré-remplit l'inventaire des actifs (CRM, base DVF, cadastre et PLU, immo-scraper, Mac de veille, lucan-finance, Tortue Mania, Pernes, Petit Palais). Corrige-le à ta guise.

## 5. Mise en ligne sur CloudPanel

1. Créer le site PHP `assistant.lucan-gest-immo.fr` (PHP 8.4), racine `public/`, puis le certificat Let's Encrypt.
2. Ajouter l'enregistrement DNS `assistant` vers 167.114.114.197.
3. Cron (CloudPanel > Cron Jobs), toutes les minutes :
   `cd /home/<utilisateur>/htdocs/assistant.lucan-gest-immo.fr && php artisan schedule:run >> /dev/null 2>&1`

   La planification traite aussi la file d'attente chaque minute (`queue:work --stop-when-empty`) : pas besoin de superviseur.

## 6. Relier Telegram

1. Ton identifiant numérique : écris à `@userinfobot` sur Telegram, il te répond avec ton « Id ». Mets-le dans `TELEGRAM_OWNER_ID`.
2. `php artisan config:clear`
3. `php artisan assistant:webhook` : déclare l'URL `https://…/telegram/webhook` avec le secret.
4. `php artisan assistant:test` : tu dois recevoir un message.
5. Dans BotFather, `/setcommands` puis colle :

```
jour - Point du jour
taches - Tâches ouvertes
idees - Dernières idées
strategie - Stratégie en cours
strategie_init - Entretien pour la stratégie v1
actifs - Inventaire de ce que tu as créé
semaine - Revue de la semaine
annuler - Annuler une question en attente
aide - Aide
```

## 7. Premiers pas

1. `/strategie_init` : réponds aux 10 questions dans un seul message dicté, puis valide la v1.
2. Dicte une idée : « Idée : proposer le module DVF du CRM en API payante aux agents immobiliers ». Tu reçois la confirmation, puis l'évaluation.
3. Dicte une tâche : « Rappelle-moi d'appeler le notaire jeudi à 10h ». Rappel à 10 h, puis « As-tu fait ? » à 17 h avec les boutons.

## 8. Tableau Filament (optionnel, recommandé)

```bash
composer require filament/filament
php artisan filament:install --panels
php artisan make:filament-user
php artisan make:filament-resource Task --generate
php artisan make:filament-resource Idea --generate
php artisan make:filament-resource Asset --generate
php artisan make:filament-resource Dossier --generate
php artisan make:filament-resource StrategyVersion --generate
```

## Comment c'est organisé

| Dossier | Rôle |
| --- | --- |
| `app/Http/Controllers/TelegramWebhookController.php` | Reçoit Telegram, vérifie le secret et ton identifiant, enregistre le message brut, puis commande directe ou file d'attente |
| `app/Agents/Chef.php` | Comprend le message et appelle les outils |
| `app/Agents/Tools/` | Un outil par action : idée, tâche, dossier, actif, recherche |
| `app/Agents/IdeaAgent.php` | Évalue chaque idée contre la stratégie, les actifs, les dossiers et les idées passées ; propose des mises à jour de stratégie |
| `app/Agents/StrategyAgent.php` | Entretien initial, stratégie v1, synthèse mensuelle |
| `app/Services/RelanceService.php` | Échelle de relance (veille, jour J, J+1, J+3, J+7 → bloquée), heures calmes |
| `app/Services/TaskActions.php` | Règles de rigueur : report = nouvelle date, abandon = raison, alerte au 3e report |
| `app/Telegram/` | Commandes « / » et boutons |
| `routes/console.php` | Commandes artisan et planification |

Ajouter un agent ou un outil = ajouter une classe, puis la déclarer dans `Chef::tools()`.

## À tester en priorité

- Un message d'un autre compte Telegram est ignoré.
- `php artisan assistant:relances` avec une tâche d'hier : un seul message « En retard », pas une rafale.
- Bouton « Autre date » puis une phrase qui n'est pas une date : le message est traité normalement par le Chef.
