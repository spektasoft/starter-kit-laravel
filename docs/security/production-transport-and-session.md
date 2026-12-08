# Production transport and session security

## App and browser settings

Set `APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL` to the public HTTPS URL before caching configuration. Run `php artisan config:cache` to check that Laravel can load it; this does not test the public edge or browser behavior.

For same-origin browser apps, leave `CORS_ALLOWED_ORIGINS` empty. For cross-origin apps, list exact origins with a scheme, host, and optional port, such as `https://app.example.com`. Production accepts HTTPS only. Do not use wildcards, paths, or host-only values.

Keep `SANCTUM_STATEFUL_DOMAINS` separate: list hosts and optional ports, without a scheme. CORS controls browser access; Sanctum controls first-party session authentication.

## HTTPS and proxies

The public edge must redirect HTTP to HTTPS or reject it. Add HSTS only to HTTPS responses. Enable `includeSubDomains` or `preload` only after every affected host supports HTTPS. Choose one owner—the edge or Laravel—for the other security headers.

If TLS ends at a proxy, configure `trustProxies` in `bootstrap/app.php` for only the proxy addresses and forwarded headers the edge sets. The edge must remove client-supplied forwarded headers, and network rules must prevent direct access around it. Test the normal proxy path and a forged `X-Forwarded-Proto` request.

This repository has no edge configuration. Verify HTTPS, proxy behavior, and response headers in your deployment.

## Sessions

Use `Secure` and `HttpOnly` cookies with `SameSite=Lax` by default. `Strict` can break cross-site links. Use `SameSite=None` only when the browser flow needs it, with HTTPS and `Secure`; test login, CSRF, authenticated requests, and logout.

Leave `SESSION_DOMAIN` unset for a host-only cookie unless app subdomains need to share it. Keep the frontend's CSRF cookie and token exchange; an `HttpOnly` session cookie does not replace them. Restrict access to session storage, encrypt it and its backups at rest, and keep `APP_KEY` and backend credentials in the secret manager.

Enabling `SESSION_ENCRYPT=true` can make existing sessions unreadable during a deploy or rollback. Check compatibility and plan for users to sign in again before changing this setting.

## Local development and release checks

For local HTTP, set `SESSION_SECURE_COOKIE=false` and keep `SESSION_HTTP_ONLY=true`. For a LAN frontend at `http://192.168.1.2:8081`, use that host and port in `SANCTUM_STATEFUL_DOMAINS` and the full URL in `CORS_ALLOWED_ORIGINS`.

Before release, check the cached settings, approved and denied CORS origins, session cookie attributes, CSRF behavior, an API request, and an OPTIONS preflight. Verify the public HTTPS boundary and proxy headers on the target deployment; this starter kit has no live deployment to check.
