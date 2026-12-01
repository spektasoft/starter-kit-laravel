# Production transport and session security

## Application settings

Set `APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL` to the public HTTPS URL before building or caching Laravel configuration.

If `APP_ENV` is unset, the production CORS policy still applies; configure only HTTPS origins before building cached configuration.

Run `php artisan config:cache` as a deployment check after setting the release environment; a successful cache build confirms the configuration files load with those values, but it does not verify the live edge or browser behavior.

Same-origin browser deployments can leave `CORS_ALLOWED_ORIGINS` empty.

Before enabling this configuration for a cross-origin browser client, set `CORS_ALLOWED_ORIGINS` to its exact origin or origins, then rebuild cached configuration before directing traffic to the release.

Use comma-separated literal origins with `http` or `https`, a host, and an optional port, such as `https://app.example.com` or `http://192.168.1.2:8081` for local development.

Do not include wildcards, `null`, credentials, paths, queries, fragments, or host-only values in `CORS_ALLOWED_ORIGINS`; production configuration rejects HTTP origins, while local development may use explicit HTTP origins.

Keep `SANCTUM_STATEFUL_DOMAINS` separate and list only hosts or host-and-port values, without a scheme, such as `app.example.com` or `192.168.1.2:8081`.

An origin in one setting does not grant the behavior controlled by the other setting: CORS permits browser access, while Sanctum decides which requests may use first-party session authentication.

## Public transport and response headers

The public edge must redirect HTTP to HTTPS or reject HTTP requests before they reach the application.

Add HSTS only to HTTPS responses at the verified public TLS boundary; start without `includeSubDomains` or `preload` until every affected host is confirmed to support HTTPS.

The deployment owner must assign one clear owner, either the edge or the application, for the other response security headers, including content type protection, framing policy, referrer policy, permissions policy, and Content Security Policy where applicable.

This repository has no tracked edge or load balancer configuration, so operators must verify the live redirect or rejection and the response headers in the target deployment.

## TLS termination and proxy trust

When TLS terminates before Laravel, configure Laravel to trust only the specific proxy IP addresses or tightly scoped ranges that connect to the application; do not trust every source address.

Use Laravel's `trustProxies` middleware configuration in `bootstrap/app.php` for those addresses and for only the forwarded headers the edge sets, such as `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port`, and `X-Forwarded-Proto`.

The edge must remove client-supplied forwarded headers and set its own values on every request; network rules must prevent clients from reaching the application directly around that edge.

Do not accept a client-provided forwarded scheme as proof of HTTPS, and verify both the normal proxy path and a request carrying a forged `X-Forwarded-Proto` value.

The actual proxy addresses and edge header behavior are deployment-specific and must be recorded and exercised before release.

## Session cookie and storage

Production session cookies must be `Secure` and `HttpOnly`; `SameSite=Lax` is the baseline.

`Strict` can omit the cookie on some cross-site navigation into the application, so test login links, redirects, and inbound navigation before choosing it.

Use `SameSite=None` only when the actual cross-site browser flow requires it, with HTTPS and `Secure`, and after an explicit browser test of login, CSRF protection, authenticated requests, and logout.

Leave `SESSION_DOMAIN` unset for a host-only cookie when the topology permits it; set a shared parent domain only when multiple application subdomains must receive the same session cookie, and document those hosts.

Keep the existing CSRF cookie and token exchange in the frontend flow; the session cookie's `HttpOnly` setting does not make the CSRF token readable from that cookie.

Restrict session backend access to the application identity and required operators, encrypt session storage at rest through the database, cache, or disk layer, and protect backups to the same standard.

Protect `APP_KEY` and backend credentials with the deployment secret manager, limit access, and define rotation, backup, and recovery procedures.

`SESSION_ENCRYPT=true` changes stored session payloads and may make existing sessions unreadable across a rollout or rollback; before enabling it, verify compatibility with existing sessions and choose a controlled expiration or session flush that requires users to reauthenticate.

Do not enable or roll back session encryption without documenting the reauthentication impact and testing the release path.

## Local HTTP development

Local development may use HTTP with `SESSION_SECURE_COOKIE=false`; keep `SESSION_HTTP_ONLY=true` and use the normal `SameSite=Lax` setting.

For a LAN frontend at `http://192.168.1.2:8081`, use `SANCTUM_STATEFUL_DOMAINS=192.168.1.2:8081` and `CORS_ALLOWED_ORIGINS=http://192.168.1.2:8081`.

An explicit HTTP LAN origin only allows that browser origin through CORS; cross-site cookie rules may still require HTTPS and `SameSite=None` for a split-site topology.

## Release checks

After configuration is cached, verify effective production values for HTTPS `APP_URL`, debug off, a secure HTTP-only session cookie, and the selected SameSite value.

Check CORS and Sanctum syntax independently, and verify that an approved origin gets its exact origin and credential headers while a denied origin gets no CORS grant.

In each deployment, exercise a session-issuing response, an API request, and an OPTIONS preflight; verify cookie attributes and CSRF behavior.

The starter kit has no target deployment. Teams that deploy it must verify the public HTTPS boundary, proxy trust and forwarded headers, HTTPS response headers, browser CORS and CSRF behavior, and session-storage protections in their own environment; record results for their deployment.
