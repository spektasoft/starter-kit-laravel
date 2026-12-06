# API authentication and account access

## Login tokens

Password and successful MFA login issue Sanctum tokens with the `read` ability. Policies control which user records a token can read. Tokens can also use current-account, permission, verification-notification, and logout endpoints. User-management writes need a scoped token from the API token manager and the user's permission.

Tokens expire after 24 hours by default. Set `API_LOGIN_TOKEN_LIFETIME` to a positive number of minutes for new tokens. Values below one minute count as one minute. Sanctum's global expiry can shorten this time.

### Replace wildcard tokens

Deploy the new code to every API instance first. Then delete rows from `personal_access_tokens` whose `abilities` array contains `*`. Keep other tokens. Coordinate client sign-in and issue scoped replacements for integrations that need write access.

With disposable data, confirm a revoked token returns `401`, a fresh login can make an allowed read, and a login token gets `403` for a user-management write.

## Sign-out and password changes

`POST /api/v1/logout` revokes the request's bearer token. With session authentication, it also ends the current session, clears its remember-me cookie, and refreshes the CSRF token. Other devices stay signed in.

Password recovery and administrator password changes revoke the account's tokens, remember-me credentials, and database sessions. Self-service password changes do the same, then rotate the current session ID so the user stays signed in. Use `SESSION_DRIVER=database` to invalidate other sessions immediately. Other drivers need account-scoped session invalidation. Downstream password changes should use `User::saveWithPasswordRevocation()`.

Deleting a user invalidates their tokens and sessions. Permission changes apply at the next authorization check. If you add account suspension, enforce it for both sessions and tokens, and revoke credentials before reactivation.

The scheduler runs `sanctum:prune-expired --hours=24` daily. Sanctum rejects expired tokens immediately; the task removes them after 24 hours. Enable the scheduler and confirm the task with `php artisan schedule:list`.

## Input and account endpoints

Emails must be valid, unique, and no longer than 255 characters. Names are required on account creation and limited to 255 characters. API updates may omit fields; supplied names and emails cannot be empty, and omitted or null passwords leave the password unchanged.

Passwords use Laravel's default rule (eight characters minimum by default), must be strings without NUL bytes, and are limited to 72 bytes by bcrypt. Fortify forms require password confirmation. API and admin edits require a password only when creating an account.

`GET /api/v1/users` accepts `sort=column:direction` and legacy `tableSortColumn` and `tableSortDirection` parameters. Columns: `id`, `name`, `email`, `email_verified_at`, `created_at`, `updated_at`. Directions: `asc` or `desc`. Default: `id:asc`.

`POST /api/v1/user/can` accepts `export`, `import`, `media`, `page`, `permission`, `role`, and `user`, including plural forms. Add a ULID to check a record. Responses: `422` for invalid input, `404` for a missing record, and `403` for denied access.

## Email and panel access

Email verification is on by default for protected account APIs. API clients can request a verification email and sign out; web verification, email correction, and password recovery remain available. To allow access before verification, set `FORTIFY_ENABLE_EMAIL_VERIFICATION=false` and rebuild cached configuration. Changing an email clears its verified status. Turning verification back on requires accounts without a verified timestamp to verify again.

The admin panel requires a verified email, admission through `AUTH_SUPER_USER_IDS` or an enabled Shield `panel_user`/`super_admin` role, and a completed Fortify two-factor challenge. Set `ADMIN_PANEL_RESTRICT_ACCESS=false` to remove those panel-level checks; policies and permissions still apply, and Fortify MFA still runs at sign-in.

To enroll, enable two-factor authentication in the profile, confirm a code, and save the recovery codes. Sign out and back in, complete the challenge, then open `/admin`. Recovery codes replace authenticator codes and are replaced after use. Remembered sign-ins still need a fresh panel challenge.

## Super User allowlist

Set `AUTH_SUPER_USER_IDS` to verified administrator ULIDs, separated by commas. To change the allowlist, use maintenance mode, remove the legacy `AUTH_SUPER_USERS` setting, rebuild cached configuration, and confirm access before reopening the app. Recheck the list after a restore, reseed, or environment change.
