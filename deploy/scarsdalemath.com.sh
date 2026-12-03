#!/usr/bin/env bash
#
# Deploy scarsdalemath.com from the git clone to the live web root.
#
#   1. make the clone in $REPO_DIR mirror GitHub exactly; anything changed or
#      added in it by hand is discarded
#   2. build a fresh web root from the clone's www/ plus config.local.php from $SECRETS_DIR
#   3. move the current web root to $OLD_ROOT (replacing whatever was there)
#      and swap the fresh one into place
#
# Layout on the server:
#   ~/deploy/scarsdalemath.com/                            the git clone; never served
#   ~/deploy/scarsdalemath.com.secrets/config.local.php    the real config (chmod 600)
#   ~/scarsdalemath.com/                                   the web root, rebuilt on every deploy
#   ~/scarsdalemath.com.old/                               the web root before the last deploy
#   ~/deploy/scarsdalemath.com.deploy.log                  webhook and deploy output
#   ~/deploy/scarsdalemath.com.jobs/                       "Write me a puzzle" job files and logs
#
# Edit config.local.php in the secrets directory, never in the web root: every
# deploy installs it afresh.
#
# Database migrations are NOT applied here: apply them yourself afterwards
# from Admin -> Migrations (or db_migrations/migrate.sh) so you see what runs
# and whether it fails. The script ends by listing what is pending.
#
# Runs as the site user (no root): on DreamHost PHP runs as this same user, so
# nothing needs chown. The only things in the web root that survive a deploy
# are logs/ (the app's logs), .well-known and DreamHost's .dh-diag link. The
# puzzle writer's job files are not in the web root at all: logs/puzzlegen is
# a link to $JOBS_DIR, so a puzzle being written while a deploy happens keeps
# its files and its log.
#
# A push to GitHub runs this script through the webhook (www/gitwebhook.php),
# which appends the output to ~/deploy/scarsdalemath.com.deploy.log.
#
# Updating the clone can change this very file, so step 1 does only that and
# then starts the script again from the copy just pulled. Everything after
# step 1 therefore always runs as written in the revision being deployed.
#
# Run by hand:  bash ~/deploy/scarsdalemath.com/deploy/scarsdalemath.com.sh
# See docs/deployment.md for the one-time setup.

set -euo pipefail
# never fail silently: report the line that aborted the run
trap 'echo "ERROR: deploy aborted at line $LINENO (exit status $?). The live site is unchanged unless the swap (last step) was reached." >&2' ERR

export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}"

# ---- layout (every value can be overridden by exporting it before running) ----
# The site user's home. HOME may not be set everywhere, so fall back to the password database.
SITE_HOME="${SITE_HOME:-${HOME:-$(getent passwd "$(id -u)" | cut -d: -f6)}}"
REPO_DIR="${REPO_DIR:-$SITE_HOME/deploy/scarsdalemath.com}"
SECRETS_DIR="${SECRETS_DIR:-$SITE_HOME/deploy/scarsdalemath.com.secrets}"
BRANCH="${BRANCH:-main}"

JOBS_DIR="${JOBS_DIR:-$SITE_HOME/deploy/scarsdalemath.com.jobs}"

WEB_ROOT="${WEB_ROOT:-$SITE_HOME/scarsdalemath.com}"
OLD_ROOT="$WEB_ROOT.old"
NEW_ROOT="$WEB_ROOT.new"            # staging dir, swapped into place at the end

# -----------------------------------------------------------------------------

log()  { printf '==> %s\n' "$*"; }
die()  { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -ne 0 ] || die "run as the site user, not root"
[ -n "$SITE_HOME" ] && [ -d "$SITE_HOME" ] || die "cannot work out the site user's home directory (export SITE_HOME)"

# ---- preflight: fail before touching anything --------------------------------
[ -d "$REPO_DIR/.git" ]                 || die "no git clone at $REPO_DIR"
[ -d "$REPO_DIR/www" ]                  || die "$REPO_DIR has no www/ directory"
[ -f "$SECRETS_DIR/config.local.php" ]  || die "missing $SECRETS_DIR/config.local.php (copy www/config.local.php.example there and fill it in)"
command -v git >/dev/null 2>&1          || die "git not found in PATH"
command -v php >/dev/null 2>&1          || die "php not found in PATH"
php -l "$SECRETS_DIR/config.local.php" >/dev/null || die "$SECRETS_DIR/config.local.php has a syntax error"
php -r 'require $argv[1]; exit(defined("DB_NAME") && DB_NAME !== "" ? 0 : 1);' "$SECRETS_DIR/config.local.php" \
    || die "$SECRETS_DIR/config.local.php does not define DB_NAME"
php -r 'require $argv[1]; exit(defined("WEBHOOK_SECRET") && WEBHOOK_SECRET !== "" ? 0 : 1);' "$SECRETS_DIR/config.local.php" \
    || echo "WARNING: WEBHOOK_SECRET is empty in $SECRETS_DIR/config.local.php, so pushes will not deploy" >&2

# ---- 1. update the clone, then carry on as the script in the revision just pulled ----
if [ -z "${DEPLOY_PULLED:-}" ]; then
    log "updating $REPO_DIR ($BRANCH)"
    # Make the clone mirror GitHub exactly. Whatever was changed in it by hand
    # is discarded: edits and chmods of tracked files, local commits, and
    # stray files that are not in the repository. (Files .gitignore names are
    # left alone; the secrets directory is outside the clone and never touched.)
    CHANGED="$(git -C "$REPO_DIR" status --porcelain)"
    if [ -n "$CHANGED" ]; then
        echo "WARNING: discarding local changes in the clone (make real changes on your own computer and push them):" >&2
        printf '%s\n' "$CHANGED" >&2
    fi
    git -C "$REPO_DIR" fetch --quiet --prune origin
    git -C "$REPO_DIR" checkout --quiet --force "$BRANCH"
    git -C "$REPO_DIR" reset --quiet --hard "origin/$BRANCH"
    git -C "$REPO_DIR" clean --quiet -fd
    SELF="$REPO_DIR/deploy/scarsdalemath.com.sh"
    [ -f "$SELF" ] || die "the clone has no deploy/scarsdalemath.com.sh"
    bash -n "$SELF" || die "deploy/scarsdalemath.com.sh in the new revision has a syntax error"
    # DEPLOY_PULLED stops the restarted script from pulling (and restarting) again
    DEPLOY_PULLED=1 exec /bin/bash "$SELF"
fi
REV="$(git -C "$REPO_DIR" rev-parse --short HEAD)"

php -l "$REPO_DIR/www/config.php" >/dev/null || die "www/config.php in $REV has a syntax error"
php -l "$REPO_DIR/www/gitwebhook.php" >/dev/null || die "www/gitwebhook.php in $REV has a syntax error"

# ---- 2. build the new web root in a staging dir ------------------------------
log "building $NEW_ROOT"
rm -rf "$NEW_ROOT"
cp -a "$REPO_DIR/www" "$NEW_ROOT"
rm -f "$NEW_ROOT/config.local.php"          # a stray local one in the clone must never go live
find "$NEW_ROOT" -type d -exec chmod 0755 {} +
find "$NEW_ROOT" -type f -exec chmod 0644 {} +
chmod 0755 "$NEW_ROOT/db_migrations/migrate.sh"

# config.local.php: secrets, readable by this user only (and denied to the web by .htaccess)
install -m 0600 "$SECRETS_DIR/config.local.php" "$NEW_ROOT/config.local.php"

# logs/: the app's logs and the puzzle writer's job files (logs/puzzlegen/),
# denied to the web by .htaccess. Keep what the live root has; the clone's
# logs/.htaccess goes back on top.
if [ -d "$WEB_ROOT/logs" ]; then
    rm -rf "$NEW_ROOT/logs"
    cp -a "$WEB_ROOT/logs" "$NEW_ROOT/logs"
    cp -a "$REPO_DIR/www/logs/.htaccess" "$NEW_ROOT/logs/.htaccess"
fi
mkdir -p "$NEW_ROOT/logs"
chmod 0755 "$NEW_ROOT/logs"

# logs/puzzlegen -> $JOBS_DIR, outside the web root. The first time, whatever
# job files the live root still holds in a real directory are brought across.
mkdir -p "$JOBS_DIR"
chmod 0700 "$JOBS_DIR"
if [ -d "$WEB_ROOT/logs/puzzlegen" ] && [ ! -L "$WEB_ROOT/logs/puzzlegen" ]; then
    cp -a "$WEB_ROOT/logs/puzzlegen/." "$JOBS_DIR/"
fi
rm -rf "$NEW_ROOT/logs/puzzlegen"
ln -s "$JOBS_DIR" "$NEW_ROOT/logs/puzzlegen"

# carry over a Let's Encrypt challenge dir if the current root has one
if [ -d "$WEB_ROOT/.well-known" ]; then
    cp -a "$WEB_ROOT/.well-known" "$NEW_ROOT/"
fi

# carry over .dh-diag, the diagnostics symlink DreamHost puts in every web root
if [ -L "$WEB_ROOT/.dh-diag" ]; then
    cp -P "$WEB_ROOT/.dh-diag" "$NEW_ROOT/.dh-diag"
fi

# record what was deployed
printf 'deployed %s from %s@%s on %s\n' "$REV" "$REPO_DIR" "$BRANCH" "$(date '+%Y-%m-%dT%H:%M:%S%z')" > "$NEW_ROOT/DEPLOYED"

# ---- 3. swap: current root -> OLD_ROOT, staging -> live ----------------------
log "replacing $OLD_ROOT with the current $WEB_ROOT"
rm -rf "$OLD_ROOT"
if [ -e "$WEB_ROOT" ]; then
    mv "$WEB_ROOT" "$OLD_ROOT"
fi
mv "$NEW_ROOT" "$WEB_ROOT"

log "deployed $REV to $WEB_ROOT (previous root is in $OLD_ROOT)"

# ---- pending migrations: listed, never applied here ---------------------------
PENDING="$(CONF="$WEB_ROOT/config.local.php" php -r '
    require getenv("CONF");
    $dir = $argv[1];
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $applied = $pdo->query("SELECT filename FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { echo "(could not check: " . $e->getMessage() . ")"; exit; }
    $files = array_filter(scandir($dir), fn($f) => preg_match("/^[0-9].*\\.sql$/", $f));
    echo implode(" ", array_diff($files, $applied));
' "$WEB_ROOT/db_migrations" 2>&1 || true)"
if [ -n "$PENDING" ]; then
    echo "PENDING MIGRATIONS (not applied by this script): $PENDING"
    echo "Apply them from Admin -> Migrations, or:  CONF=$WEB_ROOT/config.local.php bash $WEB_ROOT/db_migrations/migrate.sh"
else
    log "no pending migrations"
fi
