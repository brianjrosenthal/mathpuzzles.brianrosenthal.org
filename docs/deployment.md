# Deploying Math Puzzles (scarsdalemath.com)

One directory and one MySQL database on DreamHost's panel-managed hosting
serve the main site and every child's site, with Cloudflare in front for the
subdomains. PHP tells the sites apart by hostname and path
(`www/lib/SiteResolver.php`, using `request_host()` in `www/config.php`).

| Address | What it shows | Who serves it |
|---|---|---|
| `scarsdalemath.com` | The directory of sites at `/`, each site at `/{slug}/`, plus login, `/manage/` and `/admin/` | DreamHost (DNS-only record, Let's Encrypt from the panel) |
| `{slug}.scarsdalemath.com` | That child's site at `/` (login and `/manage/` work there too). Automatic for every site. | Cloudflare Worker → DreamHost (`deploy/cloudflare-worker/`) |
| a child's custom domain | That child's site at `/`. Optional, one panel entry per domain. | DreamHost |

Why a Worker: DreamHost's panel-managed hosting cannot host a wildcard domain,
so Cloudflare answers for `*.scarsdalemath.com` and a Worker forwards each
request to the main host, with the visitor's hostname in `X-Forwarded-Host`
and a shared secret. PHP trusts that header only when the secret matches.

Do the steps in this order. The site works at `scarsdalemath.com/eve/` after
step 3; subdomains are switched on in step 5.

## 1. DreamHost: the website and the database

1. **Website.** Panel → Websites → Manage Websites → Add Website →
   `scarsdalemath.com`. Choose **Fully hosted** (a *Mirror* cannot get HTTPS),
   on the same user as kidsthatteach.org, PHP 8.1 or newer, web directory
   `scarsdalemath.com` (the default). Leave *Add WWW* off. The panel will say
   the DNS is hosted elsewhere; that is expected.
2. **IP address.** Panel → Websites → Manage Websites → `scarsdalemath.com` →
   DNS: note the `A` record's IP address. Step 2 needs it.
3. **Database.** Panel → MySQL Databases → create `mathpuzzles_brianrosenthal`
   (any name works) with a user. Note the hostname, user and password.

## 2. Cloudflare: DNS

The domain is registered with Cloudflare, so its DNS is already there
(dashboard → `scarsdalemath.com` → DNS → Records).

1. Add `A`  name `@`  → the DreamHost IP — **DNS only** (grey cloud). It must
   be grey: DreamHost's Let's Encrypt has to reach the server directly to
   issue and renew the certificate for the main host.
2. Add `A`  name `*`  → the same IP — **Proxied** (orange cloud). This makes
   every subdomain resolve and gives it HTTPS (Cloudflare's Universal SSL
   covers `*.scarsdalemath.com`).
3. **SSL/TLS → Overview** → encryption mode **Full (strict)**.
4. Back in the DreamHost panel, once the `A` record has taken effect (a few
   minutes): the website's *Security* / HTTPS section → add the free **Let's
   Encrypt** certificate and turn on the HTTPS redirect.

## 3. Files, config and first sign-in

The server is laid out like the other sites:

| Path | What it is |
|---|---|
| `~/deploy/scarsdalemath.com/` | The git clone. Never served. |
| `~/deploy/scarsdalemath.com.secrets/config.local.php` | The real config (`chmod 600`). Edit it here; it is installed into the web root on every deploy. |
| `~/scarsdalemath.com/` | The web root DreamHost serves, rebuilt from `www/` on every deploy. Never edit it by hand. |
| `~/scarsdalemath.com.old/` | The web root as it was before the last deploy. |
| `~/deploy/scarsdalemath.com.deploy.log` | Webhook and deploy output. |
| `~/deploy/scarsdalemath.com.jobs/` | "Write me a puzzle" job files and logs; `logs/puzzlegen` in the web root is a link to it. |

`deploy/scarsdalemath.com.sh` does the whole deploy: it makes the clone mirror
GitHub exactly (anything edited or added in the clone by hand is discarded,
so make changes on your own computer and push them),
builds a fresh web root from `www/` plus the secrets config, and swaps it into
place. It stops before touching the live site if the config is missing or
broken. Only `logs/` (the app's logs and the puzzle writer's job files),
`.well-known` and DreamHost's `.dh-diag` carry over from the old web root. It
does not apply database migrations; it lists the pending ones at the end.

1. **Checkout and config.** In a shell on the server:

   ```bash
   mkdir -p ~/deploy/scarsdalemath.com.secrets && chmod 700 ~/deploy/scarsdalemath.com.secrets
   git clone https://github.com/brianjrosenthal/scarsdalemath.com.git ~/deploy/scarsdalemath.com
   cd ~/deploy/scarsdalemath.com
   cp www/config.local.php.example ~/deploy/scarsdalemath.com.secrets/config.local.php
   chmod 600 ~/deploy/scarsdalemath.com.secrets/config.local.php
   nano ~/deploy/scarsdalemath.com.secrets/config.local.php
   ```

   Set these in it:
   - `DB_*` — the database from step 1.
   - `MAIN_HOST = 'scarsdalemath.com'`.
   - `SUBDOMAIN_PROXY_KEY` — a long random string
     (`php -r 'echo bin2hex(random_bytes(32));'`). Keep it for step 4.
   - `SITE_SUBDOMAINS` — leave `false` for now.
   - `SMTP_*` — needed for the activation and password-reset emails.
   - `REMEMBER_TOKEN_KEY` — another long random string.
   - `WEBHOOK_SECRET` — a third long random string, for deploying on push
     (step 9). Empty leaves that off.
   - `SUPER_PASSWORD` — a password that signs in as anyone picked on the login
     form, admins included. Set it only while you want that; `''` turns it off.
   - `ANTHROPIC_API_KEY` — see step 6; leave empty until then.
2. **Schema and Eve's puzzles**, from the checkout:

   ```bash
   mysql -h MYSQL_HOST -u USER -p DATABASE < www/schema.sql
   mysql -h MYSQL_HOST -u USER -p DATABASE < deploy/seed-eve.sql
   ```

3. **Deploy.**

   ```bash
   bash ~/deploy/scarsdalemath.com/deploy/scarsdalemath.com.sh
   ```

   If the panel's web directory is not `~/scarsdalemath.com`, name it:
   `WEB_ROOT=~/other-dir bash ~/deploy/scarsdalemath.com/deploy/scarsdalemath.com.sh`.
4. **Sign in** at `https://scarsdalemath.com/login.php`: pick the seeded admin
   (Brian) from the list of names, password `mathpuzzles`, and
   change the password straight away (profile menu → Change Password). Check
   Admin → Settings: *Site URL* must be `https://scarsdalemath.com`, because
   the links in emails use it.
5. **Eve's account.** Admin → Users → Eve: enter her email, save, then click
   *Re-send Account Activation*. She sets her password from the email.

`https://scarsdalemath.com/` now lists the sites and
`https://scarsdalemath.com/eve/` is Eve's. A child's site asks visitors to
sign in first (pick a name, type the password), and signing in always lands
on your own site; only the list of sites is
open to everyone.

## 4. Cloudflare: the subdomain Worker

1. **Workers & Pages → Create → Start with Hello World**, name it
   `scarsdalemath-subdomains`, deploy, then **Edit code**: replace everything
   with `deploy/cloudflare-worker/worker.js` and deploy again.
2. **Worker → Settings → Variables and Secrets**:
   - variable (type *Text*) `ORIGIN_HOST` = `scarsdalemath.com`
   - secret `PROXY_KEY` = the `SUBDOMAIN_PROXY_KEY` from step 3
3. **Worker → Settings → Domains & Routes → Add → Route**: route
   `*.scarsdalemath.com/*`, zone `scarsdalemath.com`.

Check: `curl -I https://eve.scarsdalemath.com/` returns `200`, and the page is
Eve's site. `https://www.scarsdalemath.com/` redirects to the bare domain.
A request that reaches DreamHost directly cannot pretend to be a subdomain:
without the matching key PHP ignores `X-Forwarded-Host`.

If the subdomain shows the directory of sites instead of Eve's site, the two
keys differ. If it shows a Cloudflare error 526, the Let's Encrypt
certificate of step 2.4 is not in place yet.

## 5. Switch the links over to the subdomains

Set `SITE_SUBDOMAINS` to `true` in the secrets directory's `config.local.php`
and deploy again (every config change is made there and deployed, never
edited in the web root). From then on the
directory, "View site", canonical addresses and RSS feeds use
`https://{slug}.scarsdalemath.com/`. The `/{slug}/` addresses keep working.

A sign-in on `scarsdalemath.com` is shared with every subdomain (the session
cookie's Domain is the main host), so a child who logs in on the main site
sees the owner bar on their own subdomain.

## 6. The puzzle writer ("Write me a puzzle")

The button starts `lib/puzzlegen/generate_puzzle.py` in the background. It
calls the Claude API to write a puzzle, then calls it again to solve the
puzzle from scratch and check the answer. The puzzle is then **published** on
the child's site, with no hint and no solution, and the child is taken to its
page. They can edit it or unpublish it afterwards like any other puzzle.

Because nobody reads the puzzle before it is live, a puzzle that fails the
check is rewritten and checked again, and if it fails a second time nothing
is published and the child is asked to try again. Claude is given no tools,
so it can only return text.

Nothing has to be installed: the script uses only Python's standard library
(`python3 --version` on the server must be 3.8 or newer).

1. **API key.** console.anthropic.com → API keys → Create key. The account
   needs credit (Billing). Setting a monthly spend limit there is a sensible
   backstop.
2. **Config**, in `~/deploy/scarsdalemath.com.secrets/config.local.php`, then
   deploy:

   ```php
   define('ANTHROPIC_API_KEY', 'sk-ant-...');
   define('PUZZLEGEN_MODEL', '');         // '' = claude-opus-5-5
   define('PYTHON_BIN', 'python3');
   define('PUZZLEGEN_DAILY_LIMIT', 30);   // per site, per 24 hours
   ```

3. **Try it**: My Puzzles → *Write me a puzzle*: pick a level and a topic (or
   leave *Surprise me*). The published puzzle should open within a minute or two.

**Cost.** One puzzle is two calls (up to five when it has to be redone), each a few thousand tokens. On the default model a hard puzzle is somewhere
around 10 to 30 cents and an easy one a few cents (easy and medium ones are
written with less deliberation); `PUZZLEGEN_MODEL = 'claude-sonnet-5-5'` is
about half that. Each job's log line records the tokens used, and the
Console's usage page shows the spend. The daily limit caps a site at 30
requests a day.

**When something goes wrong.** Admin → Puzzle requests lists the most recent
requests on every site: who asked, for what, how long it took and how it
ended, with the log of any that failed or is still being written, and a
Cancel button for one that is stuck. The same logs are files on the server,
outside the web directory so that a deploy cannot disturb a puzzle being
written:

```bash
ls -lt ~/deploy/scarsdalemath.com.jobs/
tail -50 ~/deploy/scarsdalemath.com.jobs/job-N.log
```

A log is deleted when its puzzle is published and kept when it fails. What
the page tells the child:

- *"could not be started"* — PHP could not run Python in the background.
  Check `PYTHON_BIN`, and that `python3 lib/puzzlegen/generate_puzzle.py --help`
  works in a shell in the web directory.
- *"API key was not accepted"* — the key is wrong or revoked.
- *"could not be reached"* — the log has the API's reply (out of credit, a
  model name that does not exist, the service being busy).
- *"stopped before it finished"* — the script's process died twice. A request
  whose process dies is started again once by itself; this is the second time.
- *"took too long"* — no result after ten minutes.

Leaving `ANTHROPIC_API_KEY` empty hides the button.

## 7. Adding a child

Admin → Users → Add User. Their site is created with a URL name taken from
their first name and is live at `{name}.scarsdalemath.com` (and `/{name}/`)
immediately; they receive an activation email. Nothing to do on the server or
at Cloudflare.

## 8. Pointing another domain at a child's site

1. **DNS and hosting.** In the DreamHost panel add the domain as a *Fully
   hosted* website whose **Web directory is the same directory** as the main
   site (do not symlink; change the panel's directory setting), with Let's
   Encrypt on. Point the domain's `A` record at the DreamHost IP wherever its
   DNS lives (DNS only / grey cloud if that is Cloudflare).
2. **The app.** Admin → Sites → that site's Settings → Routing → *Custom
   domain*: enter the bare hostname (`puzzles.example.org`) and save.

The site is then served at `https://puzzles.example.org/` as well, and its
pages declare the custom domain as their canonical address. `www.` in front
of the custom domain is treated as the same site. Sign-in cookies are not
shared with a custom domain, so a child who works there signs in there (the
*Log in* link in their site's footer).

## 9. Later releases: push to deploy

A push to `main` on GitHub calls `https://scarsdalemath.com/gitwebhook.php`,
which checks GitHub's signature and runs the deploy script. One-time setup:

1. `WEBHOOK_SECRET` in the secrets config is set (step 3) and has been
   deployed once by hand.
2. GitHub → the repository → Settings → Webhooks → Add webhook:
   - Payload URL: `https://scarsdalemath.com/gitwebhook.php` (the main host,
     not a child's subdomain)
   - Content type: `application/json`
   - Secret: the `WEBHOOK_SECRET` value
   - Events: just the push event

   GitHub sends a ping at once; the webhook answers `Ignored ping event` (200).

From then on, push to `main`. The output of each deploy is appended to
`~/deploy/scarsdalemath.com.deploy.log`, and GitHub's webhook page shows the
same text under *Recent Deliveries*. The script can still be run by hand:

```bash
bash ~/deploy/scarsdalemath.com/deploy/scarsdalemath.com.sh
```

Migrations are never applied by a deploy. **When a push includes a new file
in `www/db_migrations/`, the site can show errors until it is applied**,
because the new code expects the new columns. Apply it straight away, in a
shell on the server:

```bash
bash ~/scarsdalemath.com/db_migrations/migrate.sh
```

(Admin → Migrations does the same from the browser, when the site is up
enough to sign in.) To roll back, swap the previous root into place:

```bash
mv ~/scarsdalemath.com ~/scarsdalemath.com.bad && mv ~/scarsdalemath.com.old ~/scarsdalemath.com
```

If the webhook misbehaves:

- **403 Invalid signature.** The GitHub secret and `WEBHOOK_SECRET` differ, or
  the content type is not `application/json`.
- **500 Server misconfigured.** `WEBHOOK_SECRET` is empty in the deployed
  config. Set it in the secrets directory and deploy by hand.
- **500 Deploy failed.** The response and the log name the line that failed;
  the live site is unchanged unless the last step (the swap) was reached.

## 10. Smoke test

- `https://scarsdalemath.com/` lists the sites; each link opens the child's
  subdomain.
- Signed out, `https://eve.scarsdalemath.com/` sends you to the login form with
  Eve's name picked. Signed in, it, `/puzzles/`, `/about/` and `/rss.xml` load.
- `/gitwebhook.php` opened in a browser says `Missing payload or signature`.
- `/config.local.php`, `/schema.sql`, `/DEPLOYED`, `/lib/SiteUI.php` and
  `/logs/puzzlegen/` are refused (403).
- Sign in on the main site, open Eve's subdomain: the dark owner bar appears
  with *+ New puzzle*.
- Save a draft: another signed-in user gets a 404 for it until it is published.
- *Write me a puzzle* publishes a puzzle with an answer box, no hint and no solution.

## A self-managed server instead

With root access Apache can serve `*.scarsdalemath.com` itself (a wildcard
Let's Encrypt certificate through certbot's Cloudflare DNS challenge), so the
Worker and `SUBDOMAIN_PROXY_KEY` are not needed. `deploy/apache-vhost.conf.example`
and `deploy/php-fpm-pool.conf.example` are the starting point.

## The old address

`mathpuzzles.brianrosenthal.org` still points at the retired static site on
GitHub Pages. Remove the custom domain under the repository's Settings →
Pages (and the DNS record) when you no longer want it shown. Old puzzle
links are not redirected.
