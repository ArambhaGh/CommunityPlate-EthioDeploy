# Community Plate — authentication and registration fixes

This patch updates the existing project without changing its database schema.

## What changed
- Fixed bearer-token lookup for Apache by checking `HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION`, and `getallheaders()`.
- Added Apache forwarding for the `Authorization` header in `api/v1/.htaccess`.
- Implemented the `/auth/register` API endpoint used by the React website for donor and organisation sign-up.
- Added show/hide controls to login, registration and confirmation password fields.
- Updated the local demo seeder so re-running it resets the demo passwords, re-verifies the local demo organisation, reactivates it, and clears demo-account login throttles.
- Kept sample listing insertion idempotent (no duplicate sample listings).

## Apply the patch
1. Make a backup of your existing `food_surplus_review` folder.
2. Extract this ZIP into the folder that contains your existing `food_surplus_review` folder. Allow files to merge/replace. The `web/node_modules` folder is not included; your existing dependencies remain untouched.
3. Open Terminal and run:

```bash
cd /Applications/XAMPP/xamppfiles/htdocs/food_surplus_review
/Applications/XAMPP/xamppfiles/bin/php tools/seed_demo_accounts.php
```

4. Keep Apache and MySQL running in XAMPP.
5. Restart the Vite development server (`Ctrl+C`, then `npm run dev` from the `web` folder) and reload `http://localhost:5173`.

## Local demo credentials

**Food donor**
- Email: `demo.donor@communityplate.local`
- Password: `DonorDemo@2026!`

**Organisation / NGO**
- Email: `demo.ngo@communityplate.local`
- Password: `NgoDemo@2026!`

**Admin**
- Username: `demo_admin`
- Password: `AdminDemo@2026!`

These credentials are for local demonstration only. Do not use them on a public deployment.

## Verification performed
- PHP syntax: all 77 PHP files passed.
- Static checks: 4 passed.
- API static checks: 12 passed.
- Unit tests: 311 passed.
- TypeScript project check (`tsc -b`): passed.

The Vite production bundle was not built in this Linux validation environment because the uploaded `node_modules` contains macOS-specific optional Rollup binaries. Your existing Mac installation should use its native dependencies; if Vite reports a missing native package, run `npm install` inside `web`.
