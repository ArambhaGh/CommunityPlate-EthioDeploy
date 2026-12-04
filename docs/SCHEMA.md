# Database design and migration plan

Schema changes arrive as small numbered migrations, each added together with the code that uses it
(so the application works after every step and no column sits unused).
Applied migrations are recorded in `schema_migrations` with a checksum; never edit an applied file.
A migration can use `{{table.column}}` placeholders; the runner replaces them with that column's real type so foreign keys always match.
A migration may ship a `<name>.preflight.php` file: queries that must return no rows, otherwise the runner stops before changing anything.

| Migration | Adds | Used by | Status |
|---|---|---|---|
| 000_baseline | original 9 tables (only on an empty database) | whole app | done |
| 001_infrastructure | `login_attempts`, `audit_log`, indexes on `donations(status, pickup_end_time)` and `flags` | login throttle, audit trail, home page | done |
| 002_donation_model | `food_categories`; donation columns `food_category_id`, `quantity_value` + `quantity_unit`, `diet_type`, `prepared_at`, `expires_at`, `storage_condition`; CHECKs and a foreign key | donation form, listings, expiry | done |
| 003_recipient_profile | recipient columns (organisation name, address, location, capacity, radius, diet requirement, nut/dairy-free, preferred category, verified, active); coordinate CHECKs on recipients **and donors**; location indexes. Has a pre-flight check | recipient area, admin verification, distance | done |
| 004_matching | `matching_config` (13 tunable parameters); `matches` with scores, rank, JSON breakdown, and a database rule that a donation can be accepted by at most one recipient. Foreign key types are detected from your database | matching engine, stored suggestions | done |
| 005_workflow | `lifecycle_status` on donations (backfilled from the old status), `donation_status_history`, `pickups` (one per accepted match), `notifications` (exactly one donor or recipient owner, both with real foreign keys); matches gain the `withdrawn` status | workflow, pickups, recommendations | done |

Design decisions worth defending:
- **Roles stay in their own tables** (`admins`, `donors`, `recipients`); one role per session is enforced in code.
  A unified `users` table was considered and dropped: it would duplicate credentials with no new feature.
- **`audit_log` has no foreign keys on purpose**: a record of a deletion must outlive the deleted row.
- **Migrations never drop or rewrite data.** The runner compares row counts before and after and fails loudly if they differ.
- **Legacy columns are kept** (for example the free-text `quantity` and the dietary booleans) until the new columns are in use; data is never guessed into new columns.

## Target design (end of project)
```mermaid
erDiagram
    DONORS ||--o{ DONATIONS : creates
    FOOD_CATEGORIES ||--o{ DONATIONS : classifies
    DONATIONS ||--o{ MATCHES : "ranked into"
    RECIPIENTS ||--o{ MATCHES : "receives"
    MATCHES ||--o| PICKUPS : "leads to"
    VOLUNTEERS ||--o{ PICKUPS : "may perform"
    DONATIONS ||--o{ DONATION_STATUS_HISTORY : "has"
    DONATIONS ||--o{ FEEDBACK : "receives"
    RECIPIENTS ||--o{ FEEDBACK : "gives"
    DONORS ||--o{ NOTIFICATIONS : "gets"
    RECIPIENTS ||--o{ NOTIFICATIONS : "gets"
```
`audit_log`, `login_attempts`, `flags` and `matching_config` stand alone (no foreign keys by design or by polymorphism).
