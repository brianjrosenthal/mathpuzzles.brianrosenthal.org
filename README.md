# Math Puzzles

A PHP/MySQL site where kids write and publish their own math puzzles. Each
child has an account and their own blog-like puzzle site; the front page of
the main site links to all of them.

| Address | What it shows |
|---|---|
| `scarsdalemath.com/` | A link to every child's site |
| `eve.scarsdalemath.com/` | Eve's site: newest puzzle, earlier ones, all puzzles by topic, About, RSS |
| `scarsdalemath.com/eve/` | The same site (and the only form on localhost) |
| a custom domain (optional, per site) | The same site at `/` |
| `/login.php`, `/manage/`, `/admin/` | Sign in, write puzzles, manage accounts |

No framework and no build step. The app is modelled on kidsthatteach.org
(`../mastery.brianrosenthal.org`) and follows `docs/php-guidelines.md`.

## How it works

- **Signing in.** The login form is a list of first names and a password box:
  pick who you are, type your password. A child's site can only be seen by
  someone who is signed in (any account); a signed-out visitor is sent to the
  login form with the site owner's name already picked. After signing in,
  everyone lands on their own site's homepage first (an account with no site
  lands on My Puzzles). The directory on the main site stays open. While
  `SUPER_PASSWORD` is set in `config.local.php`, that one password signs in as
  whoever is picked.
- **Accounts.** Only an admin creates accounts (Admin → Users). The child gets
  an activation email, sets a password, and already has a site at `/{name}/`.
- **Puzzles.** Every puzzle is written by Claude ("Write me a puzzle",
  below); there is no form for writing one by hand. A puzzle has a title, the
  question, an answer to check against, up to three topics, a level (Easy,
  Medium or Hard) and sometimes a "go further" follow-up. There are no hints.
  Its owner can take it down or delete it; only an admin can change what it
  says, to repair one. Admin → Clean up puzzles deletes any that were written
  or edited by hand before these rules.
- **Answering puzzles.** A puzzle with an answer gets a "Your answer" box.
  What the reader types is checked on the server (`lib/AnswerChecker.php`): the
  numbers are compared as exact fractions, so `8`, `8 penguins` and `eight`
  all match 8, and `6/8`, `0.75` and `3/4` are the same answer. A right answer
  sets off fireworks. Readers may add how they worked it out; those
  explanations, and the puzzle's solution if it has one, are shown only to
  people who have solved it. Puzzles written by Claude come with an answer.
- **Trophies.** Won for posting 1, 2, 5 and 10 puzzles and for solving 1, 5,
  10 and 25 (`lib/TrophyManagement.php`), celebrated when won, and shown on a
  shelf on each child's homepage.
- **Grades.** Everyone has a school grade, kindergarten to 8th (set by an
  admin under Admin → Users; 4th by default), shown under their site's name,
  in the directory and on the leaderboard. "Write me a puzzle" writes for the
  site owner's grade. Fourth and fifth graders choose from the topic list;
  first graders get one of sixteen first-grade areas picked for them (balance
  scales, counting, patterns and so on, with pictures made of emoji); for
  every other grade Claude chooses what suits that grade. The instructions
  are `www/lib/puzzlegen/prompt.md` plus one `grade-*.md` per band.
- **Leaderboard.** One board for all the sites, at `/leaderboard/` on the
  main site and inside every child's site. Points: 30, 50 or 70 for solving an
  easy, medium or hard puzzle on any site, your own included, and 5 to a
  puzzle's author each time someone else solves it.
  Worked out from the recorded answers (`lib/LeaderboardManagement.php`);
  nothing is stored.
- **Teams.** An admin makes teams and puts people in them (Admin → Teams); a
  person is in one team at a time. The team leaderboard, linked from the
  leaderboard, ranks teams by their members' points added together
  (`lib/TeamManagement.php`).
- **My look.** Everyone picks one of twenty pictures (ten monsters and ten
  unicorns in many colours, the unicorns with white, golden, caramel,
  chestnut, brown and black coats; drawn in `lib/Avatars.php`) and a colour scheme for their site; a
  first sign-in goes there before anything else. The login form shows the
  pictures to pick from.
- **On your own site.** The signed-in owner sees a dark bar on their own
  site with Unpublish and Delete for the puzzle they are on (an admin also
  gets Edit).
- **Write me a puzzle.** A form on My Puzzles: how hard (Easy, Medium or
  Hard; Medium to start with), about what (a list of topics, or "Surprise
  me"). Easy is a standard one-step
  problem, Medium takes two or more steps, Hard is a real puzzle; the topics
  and what each level means are in `www/lib/puzzlegen/prompt.md`. PHP starts
  `www/lib/puzzlegen/generate_puzzle.py` in the background, which calls the
  Claude API once to write the puzzle and again to solve it from scratch and
  check it. It is then published on the child's site, with an answer
  box and no hint, and the child lands on its page. Off unless `ANTHROPIC_API_KEY`
  is set in `config.local.php` (or, on a laptop, `CLAUDE_BIN`, which uses the
  logged-in `claude` command instead).
- **Subdomains.** Every site is also `{name}.scarsdalemath.com`, through a
  Cloudflare Worker (`deploy/cloudflare-worker/`). `SITE_SUBDOMAINS` in
  `config.local.php` decides whether the app's links use them.
- **Custom domains.** An admin sets a site's domain under its Site settings →
  Routing, after pointing that domain at the app's directory at the web host.
  See `docs/deployment.md`.

## Run it locally

Needs PHP 8.1+ (`pdo_mysql`, `mbstring`) and MySQL.

```bash
mysql -e 'CREATE DATABASE mathpuzzles_brianrosenthal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mysql mathpuzzles_brianrosenthal < www/schema.sql
mysql mathpuzzles_brianrosenthal < deploy/seed-eve.sql     # Eve's site and her four puzzles
cp www/config.local.php.example www/config.local.php       # then fill in the DB credentials
php -S localhost:8080 -t www deploy/dev-router.php
```

Sign in at <http://localhost:8080/login.php> as `brian.rosenthal@gmail.com`
with the password `mathpuzzles`, and change it (profile menu → Change
Password). Eve's account has no email yet: open Admin → Users → Eve, enter
her email, save, then click *Re-send Account Activation*.

For the puzzle writer locally, set `ANTHROPIC_API_KEY`, or leave it empty and
set `CLAUDE_BIN` to the output of `which claude`.

To see a site as its custom domain would serve it, set the domain in Site
settings and send that hostname: `curl -H 'Host: puzzles.example.org' localhost:8080/`.

## Tests

```bash
php unit-tests/tools/phpunit.phar -c unit-tests/phpunit.xml
```

The tests drop and recreate `<DB_NAME>_test` from `www/schema.sql` on every
run; the real database is never touched.

## Where things are

- `www/` — the web root. `index.php` and `public_site.php` are the public
  router; `lib/SiteResolver.php` decides whose site a request is for,
  `lib/SitePages.php` and `lib/SiteUI.php` render it, `site.css` styles it.
  `manage/` is the authoring area, `admin/` the admin area, and
  `lib/*Management.php` hold all the SQL.
- `www/schema.sql` — the complete current schema. When the database changes,
  update it **and** add a migration in `www/db_migrations/`.
- `content/eve/` — the puzzles of the original static site, as Markdown.
  `deploy/build-seed.php` turns them into `deploy/seed-eve.sql`.
- `www/lib/puzzlegen/` — the puzzle writer: `generate_puzzle.py` and the
  instructions it gives Claude (`prompt.md`). `lib/PuzzleGenerationManagement.php`
  runs it as a background job.
- `www/gitwebhook.php` — called by GitHub on every push; runs the deploy script.
- `deploy/` — `scarsdalemath.com.sh`, the deploy script run on the server,
  and `cloudflare-worker/`, the Worker that serves the subdomains. (The Apache
  vhost and PHP-FPM pool examples are an unused alternative for a
  self-managed server.)
- `docs/deployment.md` — DreamHost, Cloudflare, the puzzle writer and custom domains.
