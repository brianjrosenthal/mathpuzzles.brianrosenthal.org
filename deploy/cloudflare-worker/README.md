# Subdomain Worker

`worker.js` makes `{slug}.scarsdalemath.com` work without any per-site setup
on DreamHost, which cannot host a wildcard domain. Cloudflare answers for
`*.scarsdalemath.com` and the Worker forwards each request to the main host,
passing the visitor's hostname in `X-Forwarded-Host` and a shared secret in
`X-Site-Proxy-Key`. `request_host()` in `www/config.php` trusts the forwarded
hostname only when the secret matches `SUBDOMAIN_PROXY_KEY`.

Setup is steps 2 and 4 of `docs/deployment.md`. In short:

- DNS: `A @` → DreamHost IP, **DNS only**; `A *` → same IP, **Proxied**.
- SSL/TLS mode **Full (strict)**.
- Worker variable `ORIGIN_HOST` = `scarsdalemath.com`, secret `PROXY_KEY` =
  `SUBDOMAIN_PROXY_KEY`.
- Route `*.scarsdalemath.com/*`.
- `SUBDOMAIN_PROXY_KEY` in `config.local.php` set to the same secret.
