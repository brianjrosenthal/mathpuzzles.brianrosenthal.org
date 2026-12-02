See README.md and the files in docs/.

This project is **scarsdalemath.com**: the site's main host and the GitHub repository (`brianjrosenthal/scarsdalemath.com`). A local checkout may still sit in a folder named `mathpuzzles.brianrosenthal.org`, the site's former address; the folder name means nothing.

- The app is a port of kidsthatteach.org (`../mastery.brianrosenthal.org`); follow `docs/php-guidelines.md` (SQL only in `www/lib/*Management.php`, every write takes a `UserContext` and is activity-logged, `page.php` + `page_eval.php` pairs, CSRF on every POST).
- Run locally: `php -S localhost:8080 -t www deploy/dev-router.php` (the router mimics `www/.htaccess`). Seeded admin: `brian.rosenthal@gmail.com` / `mathpuzzles`.
- A child's site is at `/{slug}/` on the main host (scarsdalemath.com), and at `/` on `{slug}.scarsdalemath.com` (via the Cloudflare Worker in `deploy/cloudflare-worker/`, because DreamHost cannot host a wildcard) and on its custom domain (`sites.domain`); `SiteResolver` decides. Build links with `SiteResolver::basePathFor()`, never by hand.
- "Write me a puzzle" = `PuzzleGenerationManagement` (job rows, limits; the finished puzzle is published straight away, with a hint and no solution) + `www/lib/puzzlegen/generate_puzzle.py` (calls the Claude API over plain HTTPS, standard library only so it runs on DreamHost; falls back to `claude -p` when only `CLAUDE_BIN` is set; never touches the DB). Job files live in `www/logs/puzzlegen/`. A site slug must not collide with a real path in `www/` (`Slugger::RESERVED`).
- Deploying: on the server, `bash ~/deploy/scarsdalemath.com/deploy/scarsdalemath.com.sh` (clone in `~/deploy/scarsdalemath.com`, config in `~/deploy/scarsdalemath.com.secrets/config.local.php`, web root `~/scarsdalemath.com`), the same layout as the user's other sites; see `docs/deployment.md`.
- Tests: `php unit-tests/tools/phpunit.phar -c unit-tests/phpunit.xml` (recreates `<DB_NAME>_test` on every run).
- When the database changes, update `www/schema.sql` to the complete current state AND add `www/db_migrations/NNN_description.sql`, listing it in schema.sql's `schema_migrations` insert.
