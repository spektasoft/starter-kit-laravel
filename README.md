# Starter Kit Laravel

> **WARNING**: This starter kit is still in development. Do not use it in production.

## Universal Starter Kit

This starter kit is meant to be used with [Starter Kit WebView Android](https://github.com/spektasoft/starter-kit-webview-android).

## Important Notice

ULIDs are used as the default ID type.

## Backups

Backups use the app's private local disk by default in every environment, including production. Production archives must be encrypted with `BACKUP_ARCHIVE_PASSWORD`. Local archives remain on the app host, so configure the optional S3 destination for off-site recovery.

To enable off-site copies, set `BACKUP_S3_ACCESS_KEY`, `BACKUP_S3_SECRET_KEY`, `BACKUP_S3_BUCKET`, and `BACKUP_S3_ROOT`; `BACKUP_S3_REGION` defaults to `us-east-1` and does not enable S3 by itself. Partial S3 settings fail preflight with the missing values. When enabled, each backup writes locally first and then to private S3. If the S3 write fails, the command fails, the local archive remains, scheduled retention does not run, and `deploy.sh` stops before maintenance mode.

Find local archives under `storage/app/private/{APP_NAME}/`. For S3 archives, use an authorized recovery identity to list and download objects under the configured bucket and prefix. See the [backup runbook](docs/operations/backups.md) for setup, scheduler, retrieval, and restore steps.

## Local Development

1. Download this repository and extract it anywhere in your local environment.

1. Install dependencies:

    ```
    composer install
    ```

    ```
    npm i
    ```

1. Create the `.env` file:

    ```
    cp .env.example .env
    ```

1. Assign a backup email address to send backup result notifications:

    ```
    BACKUP_MAIL_TO_ADDRESS={EMAIL_ADDRESS}
    ```

1. Generate the `APP_KEY`:

    ```
    php artisan key:generate
    ```

1. Generate the `API_KEY`:

    ```
    php artisan api-key:generate
    ```

1. Create the symbolic link for storage:

    ```
    php artisan storage:link
    ```

1. Run the migration:

    ```
    php artisan migrate
    ```

1. Run the seeder to create custom permissions:

    ```
    php artisan seed:permissions
    ```

1. Run the app:

    ```
    composer run dev
    ```

Production disables the Artisan HTTP endpoints. Run maintenance from an authorized shell or deployment job. During an approved deployment, run `php artisan migrate --force` and `php artisan optimize`. Run `php artisan seed:permissions` for approved permission updates. Regenerating `APP_KEY` on an existing deployment can make encrypted data unreadable and invalidate sessions.

## API login tokens

Password login and successful MFA login issue Sanctum bearer tokens with the `read` ability. A token can read user resources only where the authenticated user passes the applicable policy. It can also use the authenticated account endpoints for the current user, permission checks, verification notifications, and logout. User-management writes require an explicitly scoped token from the API token manager and the corresponding user permission.

Login tokens expire 24 hours after issuance by default. Set `API_LOGIN_TOKEN_LIFETIME` to a positive number of minutes to change the lifetime for newly issued login tokens. Values below one minute are treated as one minute. After expiry, clients must sign in again. An existing Sanctum-wide expiry may shorten this lifetime.

### Revoking legacy wildcard tokens

At rollout, deploy the new code to every API instance before revoking legacy tokens. Inspect the `abilities` array for each existing Sanctum personal access token and revoke every token that contains `*` by deleting its row from `personal_access_tokens`. Preserve tokens whose ability lists lack `*`. Coordinate reauthentication with affected clients and issue explicitly scoped replacements for integrations that need write access.

Verify the rollout with disposable data. Confirm that a revoked bearer token returns `401`, a fresh login token can perform a policy-authorized read, and a login token returns `403` for a user-management write even when the user has the corresponding permission.

### Credential revocation

`POST /api/v1/logout` revokes the bearer token used for the request. For first-party session authentication, it invalidates the current session, clears its remember-me cookie, and regenerates the CSRF token. Other devices and API tokens retain their access.

Password recovery and administrator password changes through the API or panel revoke all personal access tokens, remember-me credentials, and database sessions for the affected account. An authenticated self-service password change also revokes those credentials and rotates the current session ID so the user can stay signed in. Use `SESSION_DRIVER=database` for immediate invalidation of other sessions. If you use another driver, provide an account-scoped session invalidation mechanism before relying on this guarantee. Reuse `User::saveWithPasswordRevocation()` for downstream password changes.

The starter kit removes accounts by deleting the user. Existing tokens and sessions then fail authentication because the identity no longer exists. Role or permission removal takes effect on the next authorization check. The affected user keeps access to operations still allowed by their current permissions. If a downstream application adds account suspension, enforce it across session and bearer authentication and revoke stored credentials before the account can be reactivated.

The Laravel scheduler runs `sanctum:prune-expired --hours=24` daily. Sanctum denies expired credentials immediately and the scheduled task removes rows that have been expired for more than 24 hours. Enable the application scheduler and use `php artisan schedule:list` to confirm the pruning entry is registered. See the scheduler setup in [Backup operations](docs/operations/backups.md).

### Account input validation

Registration, profile editing, the user API, and the admin user form require valid email strings of at most 255 characters, unique among other accounts. User names are required on creation and limited to 255 characters. The API accepts partial updates. A supplied name or email must be nonempty, and an omitted or null password keeps the current password.

New passwords use Laravel's configured default password rule, which requires at least eight characters out of the box. Passwords must be strings without NUL bytes. Bcrypt limits new passwords to 72 bytes. Fortify's registration, recovery, and password-change forms also require confirmation. API and admin edits require a password only when creating an account.

`GET /api/v1/users` supports `sort=column:direction` and the legacy `tableSortColumn` and `tableSortDirection` parameters. Allowed columns are `id`, `name`, `email`, `email_verified_at`, `created_at`, and `updated_at`. Allowed directions are `asc` and `desc`. The default is `id:asc`.

`POST /api/v1/user/can` accepts `export`, `import`, `media`, `page`, `permission`, `role`, and `user` as resources, including their plural forms. Supply a ULID when checking a specific record. Invalid input returns `422`, a missing record returns `404`, and a denied permission returns `403`.

## Email verification

Email verification is enabled by default. Authenticated users must verify their email to access protected account APIs. API clients can request a verification email and sign out before verification. The web verification, profile email correction, and password recovery flows remain available.

For an intentionally public application that permits authenticated access before verification, set `FORTIFY_ENABLE_EMAIL_VERIFICATION=false` and rebuild the configuration cache if used. Authentication and permission checks still apply. Email changes clear prior verification in either mode. When verification is re-enabled, accounts without a verification timestamp must verify their current email to regain protected access.

## Super User access

Set `AUTH_SUPER_USER_IDS` to a comma-separated list of administrator ULIDs verified against the target database.

During cutover, use maintenance mode, remove the legacy `AUTH_SUPER_USERS` setting, and run `php artisan config:cache` if configuration is cached. Confirm administrator access before reopening the app.

Add a verified ID to grant or restore access. Remove it to revoke access. Refresh cached configuration and verify the change. Recheck the allowlist after a restore, reseed, or environment change.

## Admin panel access

By default, the admin panel requires a verified email, explicit admission, and a completed Fortify two-factor challenge in the current browser session. Admission comes from `AUTH_SUPER_USER_IDS` or an explicitly assigned, enabled Shield `panel_user` or `super_admin` role. Keep email verification and Fortify two-factor enrollment confirmation enabled for panel administrators when access restrictions are enabled.

Set `ADMIN_PANEL_RESTRICT_ACCESS=false` (`admin-panel.restrict_access`) to let any signed-in user open the admin panel without panel-level admission, verified email, or MFA. Resource policies and permissions still govern panel actions. Fortify still challenges users who enabled two-factor authentication when they sign in.

To enroll, open the profile, enable two-factor authentication, confirm the authenticator code, and save the recovery codes. Sign out, sign back in, and complete the challenge before opening `/admin`. At sign-in, a recovery code can replace an authenticator code. Fortify replaces the used recovery code. A remembered sign-in requires a fresh challenge for panel access.

## Universal App

To develop a universal app, follow the additional instructions below:

1. Make sure that your devices are connected to the same network.

1. Get your `IP Address`:

    On Windows:

    ```
    ipconfig /all
    ```

1. In your `.env` file, use the URL with `IP Address` instead of `localhost`. Replace `IP Address` with your own:

    ```
    APP_URL={SERVER_IP_ADRESS_URL}
    # Example: http://192.168.1.1:8000
    ```

    ```
    SANCTUM_STATEFUL_DOMAINS={CLIENT_HOST_AND_PORT}
    # Hosts only; separate multiple values with a comma.
    # Example: 192.168.1.2:8081
    ```

    ```
    CORS_ALLOWED_ORIGINS={CLIENT_ORIGIN}
    # Full origins with a scheme; separate multiple values with a comma.
    # Example: http://192.168.1.2:8081
    ```

    ```
    VITE_HOST={SERVER_IP_ADRESS}
    # Example: 192.168.1.1 (without http)
    ```

    ```
    SESSION_DOMAIN=null
    # Keep the cookie host-only unless the app topology needs sibling subdomains to share it.
    ```

1. Run the app:

    ```
    composer run dev:host
    ```

## Applying Changes to Another Repository

To apply changes from this repository to another Laravel project:

1. Generate a diff file:

    ```
    git diff <COMMIT_HASH_FROM> <COMMIT_HASH_TO> > diff.patch
    ```

1. Apply the diff in the destination repository:

    ```
    git apply --reject diff.patch
    ```

## Upstream

Apply any changes available from the Laravel [12.x branch](https://github.com/laravel/laravel/compare/aa0cf127fc365a56ee016867144ddffabc2290ae..13.x).

## License

The starter kit is open-sourced software licensed under the [MIT license](LICENSE).
