# Deploying Math Puzzles (scarsdalemath.com)

One directory and one MySQL database on DreamHost serve the main site and
every child's site, with Cloudflare in front for the subdomains. PHP tells the
sites apart by hostname and path (`www/lib/SiteResolver.php`, using
`request_host()` in `www/config.php`).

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

1. **Files.** On the server, check the repository out somewhere outside the
   web directory and deploy from it:

   ```bash
   git clone https://github.com/brianjrosenthal/scarsdalemath.com.git ~/scarsdalemath-src
   cd ~/scarsdalemath-src
   cp deploy/deploy.sh.example deploy/deploy.sh    # WEB_DIR defaults to ~/scarsdalemath.com
   bash deploy/deploy.sh
   ```

   It copies `www/` into the web directory and never overwrites
   `config.local.php`, the logs or job files. Do not clone straight into the
   web directory: only `www/` belongs there. (The same script deploys from
   your own computer if you set `REMOTE` in it.)
2. **Schema and Eve's puzzles**, from your laptop or the server:

   ```bash
   mysql -h MYSQL_HOST -u USER -p DATABASE < www/schema.sql
   mysql -h MYSQL_HOST -u USER -p DATABASE < deploy/seed-eve.sql
   ```

3. **Config.** On the server, copy `config.local.php.example` to
   `config.local.php` in the web directory and fill in:
   - `DB_*` — the database from step 1.
   - `MAIN_HOST = 'scarsdalemath.com'`.
   - `SUBDOMAIN_PROXY_KEY` — a long random string
     (`php -r 'echo bin2hex(random_bytes(32));'`). Keep it for step 4.
   - `SITE_SUBDOMAINS` — leave `false` for now.
   - `SMTP_*` — needed for the activation and password-reset emails.
   - `REMEMBER_TOKEN_KEY` — another long random string.
   - `SUPER_PASSWORD` — leave `''`.
   - `CLAUDE_BIN` and the other puzzle-writer settings — see step 6; leave
     `CLAUDE_BIN` empty until then.
4. **Sign in** at `https://scarsdalemath.com/login.php` with the seeded admin
   account (the one `www/schema.sql` creates; password `mathpuzzles`) and
   change the password straight away (profile menu → Change Password). Check
   Admin → Settings: *Site URL* must be `https://scarsdalemath.com`, because
   the links in emails use it.
5. **Eve's account.** Admin → Users → Eve: enter her email, save, then click
   *Re-send Account Activation*. She sets her password from the email.

`https://scarsdalemath.com/` now lists the sites and
`https://scarsdalemath.com/eve/` is Eve's.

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

Set `SITE_SUBDOMAINS` to `true` in `config.local.php`. From then on the
directory, "View site", canonical addresses and RSS feeds use
`https://{slug}.scarsdalemath.com/`. The `/{slug}/` addresses keep working.

A sign-in on `scarsdalemath.com` is shared with every subdomain (the session
cookie's Domain is the main host), so a child who logs in on the main site
sees the owner bar on their own subdomain.

## 6. The puzzle writer ("Write me a puzzle")

The button starts `lib/puzzlegen/generate_puzzle.py` in the background. It
calls the Claude CLI (`claude -p`, with all tools switched off) to draft a
puzzle, has a second call solve it from scratch to check the answer, and the
result is saved as a **draft** on the child's site. Nothing is published
without the child pressing Publish.

On the server, in a shell as the site's user:

1. **Install the CLI**: `curl -fsSL https://claude.ai/install.sh | bash`, then
   `which claude` (usually `~/.local/bin/claude`). `python3 --version` must be
   3.8 or newer.
2. **Give it a login** it can use unattended, one of:
   - an API key from console.anthropic.com (billed per use), or
   - `claude setup-token` on your own computer, which prints a long-lived
     token for your Claude subscription.
3. **Config**, in `config.local.php`:

   ```php
   define('CLAUDE_BIN', '/home/USER/.local/bin/claude');
   define('PYTHON_BIN', 'python3');
   define('PUZZLEGEN_MODEL', '');            // '' = the CLI's default
   define('PUZZLEGEN_ENV', ['ANTHROPIC_API_KEY' => 'sk-ant-...']);
   // or:               ['CLAUDE_CODE_OAUTH_TOKEN' => '...']
   define('PUZZLEGEN_DAILY_LIMIT', 10);      // per site, per 24 hours
   ```

4. **Try it**: My Puzzles → *Write me a puzzle*. A draft should open in the
   editor within a minute or two.

When it fails, the page says so in a sentence and the details are in
`logs/puzzlegen/job-N.log` in the web directory (and in Admin → Activity Log
as `puzzle_generation.fail`). The same command can be run by hand:

```bash
echo 'Reply with: pong' | ANTHROPIC_API_KEY=... ~/.local/bin/claude -p --tools ""
```

Leaving `CLAUDE_BIN` empty hides the button.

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

On a self-managed Apache server the equivalent of step 1 is a `ServerAlias`:
see `deploy/apache-vhost.conf.example`.

## 9. Later releases

`git pull && bash deploy/deploy.sh` in the checkout on the server, then apply any new migrations from Admin →
Migrations or with `bash db_migrations/migrate.sh` in the web directory.

## 10. Smoke test

- `https://scarsdalemath.com/` lists the sites; each link opens the child's
  subdomain.
- `https://eve.scarsdalemath.com/`, `/puzzles/`, `/about/` and `/rss.xml` load.
- `/config.local.php`, `/schema.sql`, `/lib/SiteUI.php` and
  `/logs/puzzlegen/` are refused (403).
- Sign in on the main site, open Eve's subdomain: the dark owner bar appears
  with *+ New puzzle*.
- Save a draft: it is a 404 for a signed-out visitor until published.
- *Write me a puzzle* produces a draft.

## The old address

`mathpuzzles.brianrosenthal.org` still points at the retired static site on
GitHub Pages. Remove the custom domain under that repository's Settings →
Pages (and the DNS record) when you no longer want it shown. Old puzzle
links are not redirected.
