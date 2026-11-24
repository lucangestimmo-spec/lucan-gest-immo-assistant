# Agent Réponses — installation

Ajoute à l'assistant la lecture de lucan.horizon, guillaume.lucan.immo et guichbret, et les réponses
validées depuis Telegram (Envoyer / Corriger / Je réponds moi-même / Ignorer).
Rien ne change sur le Mac : lucan-agent-mails continue de trier.

## Ce que contient le paquet

| Fichier | Rôle |
| --- | --- |
| `config/mailboxes.php` | Les 3 boîtes, leur politique (guichbret : notaires et urgences seulement) |
| `app/Mailbox/ReaderMailbox.php` (+ Transport, TlsTransport, ResponseParser) | IMAP en lecture seule stricte, repris de lucan-agent-mails |
| `app/Mailbox/MimeParser.php` | Lecture du texte des mails, sans dépendance |
| `app/Mailbox/MailFetcher.php` | Lecture toutes les 5 min, anti-doublon par Message-ID, détection des réponses faites depuis Gmail |
| `app/Mailbox/MailSender.php` | Seul point d'envoi (SMTP), uniquement sur le bouton « Envoyer » |
| `app/Mailbox/MailActions.php` | Message Telegram et boutons |
| `app/Agents/MailAgent.php` | Tri (petit modèle), rédaction (grand modèle), apprentissage signature et style |
| `tests/Unit/MailSafetyTest.php` | Garde-fous : aucune écriture IMAP, un seul point d'envoi |
| Fichiers remplacés | `CallbackHandler`, `CommandHandler`, `ProcessInboxMessage`, `Reports`, `Telegram`, `routes/console.php` |

## Étapes

1. Pour chacune des 3 boîtes, créer un mot de passe d'application « Assistant VPS »
   (myaccount.google.com/apppasswords, connecté sur la bonne boîte). Vérifier dans Gmail >
   Paramètres > Libellés que « Tous les messages » et « Messages envoyés » sont cochés « Afficher dans IMAP ».
2. Envoyer le zip sur le serveur, le décompresser dans le projet.
3. Ajouter au `.env` :
   ```
   MAILBOX_LUCAN_HORIZON_PASSWORD=
   MAILBOX_GUILLAUME_LUCAN_IMMO_PASSWORD=
   MAILBOX_GUICHBRET_PASSWORD=
   ```
4. `php artisan config:clear && php artisan migrate --force && php artisan test --filter=MailSafetyTest`
5. `php artisan assistant:mails-apprendre` : signature et style de chaque boîte, envoyés sur Telegram pour vérification.
6. `php artisan assistant:mails` : premier passage. Il fixe le point de départ (aucun ancien mail n'est traité).
7. Test : depuis une autre adresse (ex. gbretillard@gmail.com), écrire à lucan.horizon@gmail.com
   « Bonjour, pouvez-vous me rappeler demain pour le hangar ? ». Dans les 25 minutes, la proposition
   arrive sur Telegram.

## Commandes Telegram

- `/mails` : mails en attente de ta décision
- `/mail 12` : revoir le mail #12 et sa dernière proposition

## Bon à savoir

- Un mail sans libellé `Agent/` attend 20 min avant d'être lu, pour laisser l'agent du Mac le trier.
- Réponse envoyée à l'expéditeur seul (ou à son adresse de réponse), jamais en « répondre à tous ».
- Pour changer une signature : relancer `assistant:mails-apprendre <boîte>`, ou me demander.
