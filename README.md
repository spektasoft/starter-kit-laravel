# Starter Kit Laravel

> **Warning:** This starter kit is still in development. Do not use it in production.

A standalone Laravel starter kit that can also serve as a backend for [Starter Kit WebView Android](https://github.com/spektasoft/starter-kit-webview-android). It uses ULIDs and includes API authentication, email verification, an admin panel, and backup support.

## Get started

You’ll need PHP, Composer, Node.js, and npm installed.

```sh
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan api-key:generate
php artisan storage:link
php artisan migrate
php artisan seed:permissions
composer run dev
```

## Optional: use as an Android app backend

Connect both devices to the same network. Point `APP_URL` and `VITE_HOST` at the Laravel development machine. Set Sanctum to the frontend host and port, and CORS to its full origin:

```env
APP_URL=http://192.168.1.10:8000
VITE_HOST=192.168.1.10
SANCTUM_STATEFUL_DOMAINS=192.168.1.20:8081
CORS_ALLOWED_ORIGINS=http://192.168.1.20:8081
```

Replace these sample addresses with your server and frontend addresses. Then run:

```sh
composer run dev:host
```

See [production transport and session security](docs/security/production-transport-and-session.md) for the CORS and session settings.

## Guides

- [Backups and restore](docs/operations/backups.md)
- [Release deployment and recovery](docs/security/release-deployment-and-recovery.md)
- [API authentication and account access](docs/security/api-authentication-and-access.md)
- [MFA login challenges](docs/security/mfa-login-challenges.md)
- [Security event logging](docs/security/security-event-logging.md)
- [Security adoption and evidence](docs/security/security-adoption-and-evidence.md)

## License

This project is open-source software licensed under the [MIT license](LICENSE).
