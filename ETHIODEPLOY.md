# CommunityPlate on EthioDeploy

This package targets EthioDeploy's PHP 8.4 + MySQL service and keeps the existing PHP/MySQL application architecture.

## EthioDeploy service settings

- Runtime: PHP 8.4
- Database: attach the MySQL addon to this web service; it must inject `DATABASE_URL` into the web service.
- Health check path: `/healthz.php`
- Document root: repository root (`/app` in the EthioDeploy PHP image)
- Build command: leave empty. The production React build is committed under `public/`, so Node.js is not needed at deploy time.
- Required PHP extension: `pdo_mysql`.

The root URL serves `public/index.html`. Static assets are served from `/public/assets/`. The React app calls the PHP front controller using `/api/v1/index.php?route=/...`; this avoids relying on Apache `.htaccess` rewrites or Nginx rewrites for nested API paths.

## Database setup — read before deploying

The application requires migrations `000` through `006`. The app does not automatically run schema-changing migrations during web requests.

### Fresh database

1. Attach a new, empty MySQL database and confirm `DATABASE_URL` is injected.
2. Run `php migrations/migrate.php --dry-run` from the service shell/one-off command environment and inspect the output.
3. Back up the database (if it contains anything), then run `php migrations/migrate.php --create-admin` interactively. The first admin password is printed once; save it securely.
4. Confirm migration status with `php migrations/migrate.php --status`.

### Existing database

Do not run `php migrations/migrate.php --yes` blindly. The runner uses its own `schema_migrations` table; if that history is absent, it can treat baseline migrations as pending even when the hosting dashboard labels them Applied. MySQL DDL is not transactional, so a failed migration may have applied earlier statements. Reconcile the actual tables, columns, indexes, constraints and migration checksums before applying only missing migrations.

The app's schema readiness check verifies the required tables and columns in one `information_schema` query. It does not create tables. `/healthz.php` is a process-liveness endpoint for the host and deliberately does not certify database readiness; the API checks database readiness on actual requests.

## Environment and secrets

- Let the EthioDeploy MySQL addon provide `DATABASE_URL`; do not paste credentials into source files.
- Never commit `.env`, `config/local.php`, database URLs, passwords, API tokens or production secrets.
- `web/.env.example` documents the optional frontend API override. Same-origin routing is the default.
- For the separately built Expo mobile app, set `EXPO_PUBLIC_API_BASE` to `https://YOUR-DOMAIN/api/v1/index.php?route=` before building the mobile client.

## Frontend rebuild (optional)

The committed `public/` folder is the production frontend used by the PHP service. To rebuild it after changing React source, use Node.js 22 and run:

```sh
cd web
npm ci
npm run build
cd ..
rm -rf public
mkdir -p public
cp -R web/dist/. public/
```

Commit both the changed frontend source and the regenerated `public/` directory.
