#!/usr/bin/env bash
#
# Reset the site's database, for testing how the site greets a new person.
#
#   bash deploy/reset-database.sh --look
#       Everyone gets to choose their picture again, and loses their trophies
#       and the answers they have given. Accounts, passwords, sites and
#       puzzles are kept. Use this to try the first sign-in again.
#
#   bash deploy/reset-database.sh --all [--with-eve]
#       EVERYTHING is deleted: every account, site, puzzle, answer and log.
#       The database is rebuilt from www/schema.sql, so the only account left
#       is the admin that file creates (password "mathpuzzles"; change it).
#       --with-eve also loads deploy/seed-eve.sql (Eve and her four puzzles).
#
# Either way a full backup is written first to
# ~/deploy/scarsdalemath.com.backups/, and you are asked to type the
# database's name before anything changes. To undo a reset:
#   mysql -h HOST -u USER -p DATABASE < ~/deploy/scarsdalemath.com.backups/THE-FILE.sql
#
# The database is the one named in the live site's config.local.php
# (~/scarsdalemath.com/config.local.php). To point at another config:
#   CONF=/path/to/config.local.php bash deploy/reset-database.sh --look

set -euo pipefail

REPO_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SITE_HOME="${SITE_HOME:-$HOME}"
CONF="${CONF:-$SITE_HOME/scarsdalemath.com/config.local.php}"
BACKUP_DIR="${BACKUP_DIR:-$SITE_HOME/deploy/scarsdalemath.com.backups}"

MODE=""
WITH_EVE=0
for arg in "$@"; do
  case "$arg" in
    --look) MODE="look" ;;
    --all) MODE="all" ;;
    --with-eve) WITH_EVE=1 ;;
    *) echo "Unknown option: $arg" >&2; MODE=""; break ;;
  esac
done
if [ -z "$MODE" ]; then
  sed -n '3,17p' "$0" | sed 's/^# \{0,1\}//'
  exit 1
fi

[ -f "$CONF" ] || { echo "Cannot find $CONF (set CONF=/path/to/config.local.php)" >&2; exit 1; }
for tool in php mysql mysqldump; do
  command -v "$tool" >/dev/null 2>&1 || { echo "$tool not found in PATH" >&2; exit 1; }
done

read_conf() { php -r 'require $argv[1]; echo defined($argv[2]) ? constant($argv[2]) : "";' "$CONF" "$1"; }
DB_HOST="$(read_conf DB_HOST)"; DB_HOST="${DB_HOST:-localhost}"
DB_NAME="$(read_conf DB_NAME)"
DB_USER="$(read_conf DB_USER)"
export MYSQL_PWD="$(read_conf DB_PASS)"      # not on the command line, where ps would show it
[ -n "$DB_NAME" ] || { echo "Could not read DB_NAME from $CONF" >&2; exit 1; }

sql() { mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" "$@"; }
sql -e 'SELECT 1' >/dev/null || { echo "Could not connect to $DB_NAME on $DB_HOST" >&2; exit 1; }

echo "Database: $DB_NAME on $DB_HOST   (from $CONF)"
if [ "$MODE" = "look" ]; then
  echo "This clears everyone's picture, trophies and answers. Accounts, sites and puzzles stay."
else
  echo "This DELETES EVERYTHING in it: accounts, sites, puzzles, answers, logs."
fi
printf 'Type the database name to go ahead: '
read -r typed
[ "$typed" = "$DB_NAME" ] || { echo "Not the same. Nothing was changed."; exit 1; }

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
BACKUP="$BACKUP_DIR/$DB_NAME-$(date +%Y%m%d-%H%M%S)-$$-before-reset-$MODE.sql"
DUMP_OPTS=(--single-transaction --no-tablespaces)
# MySQL's own mysqldump adds replication bookkeeping that stops the file being
# loaded back into the same server; leave it out where the option exists
# (MariaDB's mysqldump has no such option and no such problem).
DUMP_HELP="$(mysqldump --help 2>/dev/null || true)"
if [[ "$DUMP_HELP" == *--set-gtid-purged* ]]; then
  DUMP_OPTS+=(--set-gtid-purged=OFF)
fi
mysqldump -h "$DB_HOST" -u "$DB_USER" "${DUMP_OPTS[@]}" "$DB_NAME" > "$BACKUP"
chmod 600 "$BACKUP"
[ -s "$BACKUP" ] || { echo "The backup came out empty. Nothing was changed." >&2; exit 1; }
echo "Backup written to $BACKUP"

if [ "$MODE" = "look" ]; then
  sql -e "DELETE FROM user_trophies; DELETE FROM puzzle_answers; UPDATE users SET avatar = '';"
  echo "Done. The next sign-in by anyone goes to 'Pick your look'."
  exit 0
fi

[ -f "$REPO_DIR/www/schema.sql" ] || { echo "Cannot find $REPO_DIR/www/schema.sql" >&2; exit 1; }
TABLES="$(sql -N -e 'SHOW TABLES')"
{
  echo 'SET FOREIGN_KEY_CHECKS=0;'
  for t in $TABLES; do echo "DROP TABLE IF EXISTS \`$t\`;"; done
  echo 'SET FOREIGN_KEY_CHECKS=1;'
} | sql
sql < "$REPO_DIR/www/schema.sql"
if [ "$WITH_EVE" = "1" ]; then
  sql < "$REPO_DIR/deploy/seed-eve.sql"
  echo "Loaded Eve and her puzzles."
fi
echo "Done. $DB_NAME is as www/schema.sql makes it: one admin account, password 'mathpuzzles'."
echo "Everyone who was signed in is now signed out. Add the children again under Admin -> Users."
