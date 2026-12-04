# CommunityPlate deployment checklist

- [ ] Create a separate GitHub repository from this folder; do not modify the original local project.
- [ ] Connect the new repository's `main` branch to an EthioDeploy PHP 8.4 web service.
- [ ] Attach MySQL to the web service and confirm `DATABASE_URL` is injected.
- [ ] Set health check path to `/healthz.php`.
- [ ] Leave build command empty; committed assets are in `public/`.
- [ ] Decide whether the database is fresh or existing before running any migration.
- [ ] For a fresh database, run the migration runner from the service shell/one-off command environment after reviewing `--dry-run`.
- [ ] For an existing database, reconcile real schema state first; never blindly replay baseline migrations.
- [ ] Confirm `/healthz.php` returns HTTP 200.
- [ ] Confirm the website loads and browser network requests to `/api/v1/index.php?route=...` return expected API responses.
- [ ] Test donor registration/login, recipient registration/login, admin login, donation listing, matching and workflow actions using test accounts.
- [ ] Configure custom domain/HTTPS only after the application smoke tests pass.

A green host health check alone does not prove that the database migrations or application workflows are ready.
