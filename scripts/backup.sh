#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# Assistant Guillaume Lucan — sauvegarde quotidienne chiffrée de la base, conservée sur le VPS.
# Reprise de scripts/backup.sh de Lucan Finance : seuls les noms changent.
#
#   mysqldump → gzip → age (clé publique) → ~/backups/assistant → rétention 7 j
#
# Pas encore de copie hors du VPS : à ajouter sur le modèle de pull-backup.sh de Lucan Finance.
# Le dump n'existe jamais en clair sur le disque : il est chiffré à la volée.
# La clé privée age n'est PAS sur le serveur (Mac + gestionnaire de mots de passe).
# Les identifiants MySQL sont lus dans le .env et passés via un fichier
# d'options temporaire (chmod 600), jamais dans la ligne de commande.
#
# Lancement : scripts/backup.sh   (cron CloudPanel quotidien à 3 h)
# Journal   : ~/logs/backup.log   — toute exécution y laisse « OK » ou « ÉCHEC ».
# Variables (facultatives) :
#   AGE_RECIPIENT_FILE  clé publique age   (défaut ~/.config/lucan-backup/recipient.txt)
#   BACKUP_DIR          dossier de dépôt    (défaut ~/backups/assistant)
#   RETENTION_DAYS      rétention en jours  (défaut 7)
#   KEEP_MIN            jamais moins de N sauvegardes, même anciennes (défaut 3)
# ─────────────────────────────────────────────────────────────────────────────
set -Eeuo pipefail
umask 077

# Cron a un PATH minimal : age est installé sans root dans ~/bin.
export PATH="$HOME/bin:$HOME/.local/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

APP_DIR="$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)"
ENV_FILE="$APP_DIR/.env"
AGE_RECIPIENT_FILE="${AGE_RECIPIENT_FILE:-$HOME/.config/lucan-backup/recipient.txt}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/assistant}"
RETENTION_DAYS="${RETENTION_DAYS:-7}"
KEEP_MIN="${KEEP_MIN:-3}"
LOG_DIR="$HOME/logs"
LOG="$LOG_DIR/backup.log"
PREFIX="assistant"

mkdir -p "$LOG_DIR"
STEP="démarrage"
WORK=""
OUT=""

log() { printf '%s [%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$$" "$*" | tee -a "$LOG"; }
fail() { STEP="$1"; false; }

on_error() {
    local code=$?
    log "ÉCHEC (étape : $STEP, code $code) — aucune sauvegarde valide produite cette nuit"
    exit "$code"
}
cleanup() {
    [[ -n "$WORK" && -d "$WORK" ]] && rm -rf "$WORK"
    [[ -n "$OUT" && -f "$OUT" ]] && rm -f "$OUT"
    return 0
}
trap on_error ERR
trap cleanup EXIT

# Les sorties d'erreur des outils (mysqldump, age…) vont aussi au journal.
exec 2> >(tee -a "$LOG" >&2)

# ── Verrou : jamais deux sauvegardes en même temps ──────────────────────────
if command -v flock >/dev/null; then
    exec 9>"$LOG_DIR/.backup.lock"
    STEP="verrou (une sauvegarde tourne déjà ?)"
    flock -n 9
fi

# ── Contrôles ───────────────────────────────────────────────────────────────
STEP="contrôles"
for bin in mysqldump gzip age; do
    command -v "$bin" >/dev/null || { log "outil introuvable : $bin"; fail "contrôles ($bin manquant)"; }
done
[[ -r "$ENV_FILE" ]] || { log ".env illisible : $ENV_FILE"; fail "contrôles (.env)"; }
[[ -s "$AGE_RECIPIENT_FILE" ]] || { log "clé publique age absente : $AGE_RECIPIENT_FILE"; fail "contrôles (clé age)"; }
grep -qE '^age1[0-9a-z]{58}$' "$AGE_RECIPIENT_FILE" \
    || { log "clé publique age invalide (attendu : une ligne age1…)"; fail "contrôles (clé age)"; }

# Lecture d'une variable du .env sans l'exécuter (pas de « source »).
env_get() {
    local v
    v="$(grep -E "^$1=" "$ENV_FILE" | tail -n1 | cut -d= -f2- | tr -d '\r')" || true
    if [[ "$v" =~ ^\"(.*)\"$ || "$v" =~ ^\'(.*)\'$ ]]; then v="${BASH_REMATCH[1]}"; fi
    printf '%s' "$v"
}
DB_HOST="$(env_get DB_HOST)";         DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_get DB_PORT)";         DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="$(env_get DB_DATABASE)"
DB_USERNAME="$(env_get DB_USERNAME)"
DB_PASSWORD="$(env_get DB_PASSWORD)"
[[ -n "$DB_DATABASE" && -n "$DB_USERNAME" ]] || { log "DB_DATABASE / DB_USERNAME vides dans .env"; fail "contrôles (.env DB_*)"; }

mkdir -p "$BACKUP_DIR" && chmod 700 "$BACKUP_DIR"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/assistant-backup.XXXXXX")"
NAME="$PREFIX-$(date '+%Y%m%d-%H%M%S').sql.gz.age"
# Écrit sous un nom provisoire puis renommé : une copie (rsync, futur pull) ne voit
# jamais un fichier à moitié écrit (ne prendre que les *.sql.gz.age).
OUT="$BACKUP_DIR/.$NAME.part"

# Fichier d'options MySQL : \ et " échappés pour la valeur entre guillemets.
cnf_quote() { local s="${1//\\/\\\\}"; s="${s//\"/\\\"}"; printf '"%s"' "$s"; }
{
    echo "[client]"
    echo "host=$DB_HOST"
    echo "port=$DB_PORT"
    echo "user=$(cnf_quote "$DB_USERNAME")"
    echo "password=$(cnf_quote "$DB_PASSWORD")"
} > "$WORK/my.cnf"

log "début — base $DB_DATABASE → $BACKUP_DIR/$NAME"

# ── Dump chiffré à la volée ─────────────────────────────────────────────────
STEP="mysqldump | gzip | age"
mysqldump --defaults-extra-file="$WORK/my.cnf" \
    --single-transaction --quick --triggers \
    --no-tablespaces --default-character-set=utf8mb4 \
    "$DB_DATABASE" 2>"$WORK/mysqldump.err" \
  | gzip -9 \
  | age -R "$AGE_RECIPIENT_FILE" -o "$OUT" \
  || { cat "$WORK/mysqldump.err" >&2; false; }
rm -f "$WORK/my.cnf"

# Avertissements éventuels de mysqldump (dump réussi) : remontés au journal.
[[ -s "$WORK/mysqldump.err" ]] && cat "$WORK/mysqldump.err" >&2

SIZE="$(wc -c < "$OUT" | tr -d ' ')"
STEP="contrôle de taille"
(( SIZE > 1024 )) || { log "fichier chiffré anormalement petit ($SIZE octets)"; false; }
mv "$OUT" "$BACKUP_DIR/$NAME"
OUT=""
log "dump chiffré : $NAME ($SIZE octets)"

# ── Rétention : nos seuls fichiers, et toujours au moins KEEP_MIN conservés ──
STEP="rétention"
OLD=0
COUNT=0
while IFS= read -r f; do
    COUNT=$((COUNT + 1))
    (( COUNT > KEEP_MIN )) || continue
    if [[ -n "$(find "$f" -mmin +$((RETENTION_DAYS * 24 * 60)))" ]]; then
        rm -f "$f"
        OLD=$((OLD + 1))
    fi
done < <(ls -1t "$BACKUP_DIR"/"$PREFIX"-*.sql.gz.age)
log "rétention ${RETENTION_DAYS} j : $OLD supprimée(s), $((COUNT - OLD)) conservée(s)"

log "OK — $NAME"
