#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# Assistant Guillaume Lucan — déploiement sur le VPS (CloudPanel, site assistant.lucan-gest-immo.fr)
#
# À lancer en tant qu'utilisateur du site (lucan-gest-immo-assistant), depuis n'importe où :
#   ~/htdocs/assistant.lucan-gest-immo.fr/deploy.sh          (demande confirmation si migrations)
#   ~/htdocs/assistant.lucan-gest-immo.fr/deploy.sh --yes    (sans question)
#   ~/htdocs/assistant.lucan-gest-immo.fr/deploy.sh --force  (rejoue tout même sans nouveau commit,
#                                                             ex. après un échec en cours de route)
# Jamais en root : les fichiers créés appartiendraient à root et PHP-FPM
# (qui tourne sous l'utilisateur du site) ne pourrait plus les réécrire.
#
# Étapes : contrôles → aperçu → maintenance → git pull → composer --no-dev → migrate --force
#          → optimize → queue:restart → remise en ligne.
# Pendant la maintenance, le webhook Telegram reçoit 503 : Telegram renvoie les
# messages ensuite, rien ne se perd. Les tâches planifiées sautent leur passage.
# Le .env n'existe que sur le serveur : ce script ne le crée ni ne le modifie.
# Variables : PHP (défaut php8.4), COMPOSER (défaut composer), BRANCH (défaut main).
# ─────────────────────────────────────────────────────────────────────────────
set -euo pipefail

PHP="${PHP:-php8.4}"
COMPOSER="${COMPOSER:-composer}"
BRANCH="${BRANCH:-main}"

MAINTENANCE=0
step() { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }
# Tout arrêt dit pourquoi, et si le site est resté en maintenance.
fail() {
    printf '\n\033[1;31m✖ %s\033[0m\n' "$*" >&2
    [[ $MAINTENANCE -eq 0 ]] || printf '\033[1;31m  Le site est resté en maintenance : corriger, puis ./deploy.sh --force.\033[0m\n' >&2
    exit 1
}
# Commande en échec non prévue (set -e) : on affiche laquelle au lieu de sortir en silence.
trap 'fail "échec ligne $LINENO (code $?) : $BASH_COMMAND"' ERR

ASSUME_YES=0
FORCE=0
for arg in "$@"; do
    case "$arg" in
        --yes)   ASSUME_YES=1 ;;
        --force) FORCE=1 ;;
        *)       fail "option inconnue : $arg (attendu : --yes, --force)" ;;
    esac
done

cd "$(dirname "$(readlink -f "$0")")"

# ── Contrôles préalables ────────────────────────────────────────────────────
step "Contrôles"
OWNER="$(stat -c %U .)"
[[ $EUID -ne 0 ]] || fail "ne pas lancer en root : sudo -iu $OWNER, puis relancer"
[[ "$(id -un)" == "$OWNER" ]] || fail "à lancer en tant que $OWNER (propriétaire du site), pas $(id -un)"
# Tout ce que git, composer et artisan réécrivent doit appartenir à l'utilisateur
# du site, sinon l'échec arrive en pleine maintenance (ex. tempnam() de filament:upgrade).
# .git : propriétaire seulement, ses objets sont en lecture seule (444) par conception.
# « || true » : head ferme le tube au 20e résultat, ce qui ferait échouer find (pipefail).
BAD_FILES="$( {
    find . -path ./node_modules -prune -o ! -user "$OWNER" -printf '   propriétaire %u : %p\n'
    find . \( -path ./node_modules -o -path ./.git \) -prune -o ! -writable -printf '   non modifiable : %p\n'
} 2>&1 | head -n 20 || true )"
if [[ -n "$BAD_FILES" ]]; then
    printf '%s\n' "$BAD_FILES"
    fail "fichiers hors de portée de $OWNER (20 premiers ci-dessus) : en root, chown -R $OWNER:$OWNER $PWD"
fi
command -v "$PHP" >/dev/null || fail "$PHP introuvable (PHP=php8.x ./deploy.sh pour en choisir un autre)"
command -v "$COMPOSER" >/dev/null || fail "$COMPOSER introuvable"
[[ -f .env ]] || fail ".env absent : le recréer à partir de .env.example et de la sauvegarde"
grep -qE '^APP_ENV=production$' .env || fail "APP_ENV doit valoir production dans .env"
grep -qE '^APP_DEBUG=false$' .env    || fail "APP_DEBUG doit valoir false dans .env"
grep -qE '^APP_KEY=base64:.{40,}$' .env || fail "APP_KEY absente ou invalide : reprendre celle de la sauvegarde, ne pas en générer"
[[ "$(git rev-parse --abbrev-ref HEAD)" == "$BRANCH" ]] || fail "le serveur n'est pas sur la branche $BRANCH"
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    git status --short --untracked-files=no
    fail "fichiers suivis modifiés sur le serveur : rien ne doit être édité ici"
fi

# ── Ce qui va arriver (avant toute coupure) ─────────────────────────────────
step "Récupération de origin/$BRANCH"
git fetch --prune origin
INCOMING="$(git log --oneline "HEAD..origin/$BRANCH")"
if [[ -z "$INCOMING" ]]; then
    echo "   Déjà à jour ($(git log -1 --format='%h %s'))."
    [[ $FORCE -eq 1 ]] || { echo "   Rien à déployer (--force pour tout rejouer)."; exit 0; }
else
    echo "$INCOMING" | sed 's/^/   /'
fi
git merge-base --is-ancestor HEAD "origin/$BRANCH" \
    || fail "le serveur a des commits absents de GitHub : pas d'avance rapide possible"

# ── Maintenance ─────────────────────────────────────────────────────────────
# En cas d'échec, le site reste en maintenance volontairement : corriger puis
# relancer avec --force, ou « php8.4 artisan up » si l'on sait ce que l'on fait.
step "Mise en maintenance"
"$PHP" artisan down --retry=60 || true
MAINTENANCE=1

step "Mise à jour du code"
git pull --ff-only origin "$BRANCH"
git log -1 --format='   %h %s (%an, %ad)' --date=short

# post-autoload-dump lance filament:upgrade, qui republie les assets Filament
# (ignorés par Git). Les assets Livewire, eux, sont suivis dans public/vendor/ :
# après une mise à jour de Livewire, les republier sur le Mac et les committer.
step "Dépendances PHP (sans dev)"
"$COMPOSER" install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

# ── Migrations : affichées, puis confirmées ─────────────────────────────────
step "Migrations"
PENDING="$("$PHP" artisan migrate:status --pending 2>/dev/null | grep -E 'Pending' || true)"
if [[ -z "$PENDING" ]]; then
    echo "   Aucune migration en attente."
else
    echo "$PENDING"
    if [[ $ASSUME_YES -eq 0 ]]; then
        read -r -p "   Sauvegarde de la base faite ? Appliquer ces migrations [o/N] " answer
        [[ "$answer" =~ ^[oOyY]$ ]] || fail "migrations non appliquées"
    fi
    "$PHP" artisan migrate --force
fi

step "Caches de production"
"$PHP" artisan optimize:clear
"$PHP" artisan optimize
"$PHP" artisan filament:optimize

step "Redémarrage du worker de file"
# Le worker est relancé chaque minute par le planificateur (--stop-when-empty --max-time=55) :
# queue:restart fait simplement terminer proprement celui qui tourne, avec l'ancien code.
"$PHP" artisan queue:restart

step "Remise en ligne"
"$PHP" artisan up
MAINTENANCE=0

printf '\n\033[1;32m✔ Déploiement terminé.\033[0m Vérifier avec /jour sur Telegram.\n'
