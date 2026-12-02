#!/usr/bin/env bash
#
# Reset parts of the site's database, for testing how the site greets a new
# person. Accounts and passwords are kept unless you ask for --all. The
# options can be combined:
#
#   --puzzles   Delete every puzzle, and with them the answers people gave,
#               the trophies they won and the "Write me a puzzle" requests.
#               Accounts, sites and pictures are kept.
#   --look      Everyone chooses their picture again (the next sign-in goes to
#               "Pick your look"). Also clears trophies and answers.
#   --sites     Delete every site (its title, colours, About page, address and
#               custom domain). A site is made again when its owner saves
#               their look. Puzzles are kept unless you add --puzzles.
#
#   bash deploy/reset-database.sh --puzzles
#       Just the puzzles: everyone keeps their account, site and picture.
#   bash deploy/reset-database.sh --puzzles --look --sites
#       Back to "accounts only": every sign-in is a first sign-in.
#
#   --all [--with-eve]
#       EVERYTHING is deleted, accounts included, and the database is rebuilt
#       from www/schema.sql: the only account left is the admin that file
#       creates (password "mathpuzzles"; change it). --with-eve also loads
#       deploy/seed-eve.sql (Eve and her four puzzles).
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

DO_PUZZLES=0; DO_LOOK=0; DO_SITES=0; DO_ALL=0; WITH_EVE=0; BAD=0
for arg in "$@"; do
  case "$arg" in
    --puzzles) DO_PUZZLES=1 ;;
    --look) DO_LOOK=1 ;;
    --sites) DO_SITES=1 ;;
    --all) DO_ALL=1 ;;
    --with-eve) WITH_EVE=1 ;;
    *) echo "Unknown option: $arg" >&2; BAD=1 ;;
  esac
done
if [ "$BAD" = "1" ] || [ $((DO_PUZZLES + DO_LOOK + DO_SITES + DO_ALL)) -eq 0 ]; then
  sed -n '3,26p' "$0" | sed 's/^# \{0,1\}//'
  exit 1
fi
if [ "$WITH_EVE" = "1" ] && [ "$DO_ALL" = "0" ]; then
  echo "--with-eve only goes with --all" >&2; exit 1
fi
MODE="all"
if [ "$DO_ALL" = "0" ]; then
  MODE=""
  [ "$DO_PUZZLES" = "1" ] && MODE="$MODE-puzzles"
  [ "$DO_LOOK" = "1" ] && MODE="$MODE-look"
  [ "$DO_SITES" = "1" ] && MODE="$MODE-sites"
  MODE="${MODE#-}"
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
if [ "$DO_ALL" = "1" ]; then
  echo "This DELETES EVERYTHING in it: accounts, sites, puzzles, answers, logs."
else
  echo "Accounts and passwords are kept. This will:"
  [ "$DO_PUZZLES" = "1" ] && echo "  - delete every puzzle, answer, trophy and puzzle request"
  [ "$DO_LOOK" = "1" ] && echo "  - clear everyone's picture, trophies and answers"
  [ "$DO_SITES" = "1" ] && echo "  - delete every site (title, colours, About page, address, custom domain)"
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

if [ "$DO_ALL" = "0" ]; then
  if [ "$DO_PUZZLES" = "1" ]; then
    # puzzle_answers and puzzle_generations.puzzle_id follow the puzzles by
    # foreign key; the request records and trophies are cleared explicitly.
    sql -e "DELETE FROM puzzle_generations; DELETE FROM puzzle_answers; DELETE FROM user_trophies; DELETE FROM puzzles;"
    echo "Deleted the puzzles."
  fi
  if [ "$DO_LOOK" = "1" ]; then
    sql -e "DELETE FROM user_trophies; DELETE FROM puzzle_answers; UPDATE users SET avatar = '';"
    echo "Cleared the pictures. The next sign-in by anyone goes to 'Pick your look'."
  fi
  if [ "$DO_SITES" = "1" ]; then
    sql -e "DELETE FROM sites;"
    echo "Deleted the sites. Each is made again when its owner saves their look."
  fi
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
