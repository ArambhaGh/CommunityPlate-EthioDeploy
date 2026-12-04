#!/usr/bin/env bash
# Tests the migration runner on (a) a legacy database with real-looking data and (b) an empty database.
# Creates and drops two scratch databases: cp_mig_legacy and cp_mig_fresh. Never touches your real database.
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MYSQL="${MYSQL:-mariadb -uroot}"; DUMP="${DUMP:-mariadb-dump -uroot}"
LEGACY_TABLES="admins donors recipients donations reservations feedback flags volunteers volunteer_shifts"
PASS=0; FAIL=0
ok(){ PASS=$((PASS+1)); echo "  PASS  $1"; }
bad(){ FAIL=$((FAIL+1)); echo "  FAIL  $1"; }
check(){ if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected '$3', got '$2')"; fi; }
q(){ $MYSQL "$1" -N -B -e "$2" 2>&1; }
run(){ DB_NAME="$1" php "$ROOT/migrations/migrate.php" "${@:2}"; }
OTHER_TABLES="admins donors reservations feedback flags volunteers volunteer_shifts"
DON_COLS="id,donor_id,description,pickup_instructions,pickup_start_time,pickup_end_time,status,quantity,is_vegetarian,is_vegan,is_Non_Veg,is_kosher,is_gluten_free,contains_nuts,contains_dairy,is_recurring,recurrence_pattern,average_rating,total_ratings,created_at"
# every row of every untouched table, plus the ORIGINAL columns of donations, as one comparable text
dumpdata(){ $DUMP --no-create-info --skip-comments --skip-extended-insert --order-by-primary "$1" $OTHER_TABLES; $MYSQL "$1" -N -B -e "select $DON_COLS from donations order by id"; $MYSQL "$1" -N -B -e "select id,display_name,email,password_hash,dietary_preferences,created_at from recipients order by id"; }

$MYSQL -e "drop database if exists cp_mig_legacy; drop database if exists cp_mig_fresh; drop database if exists cp_mig_bad; drop database if exists cp_mig_big; drop database if exists cp_mig_seq; create database cp_mig_legacy character set utf8mb4; create database cp_mig_fresh character set utf8mb4; create database cp_mig_bad character set utf8mb4; create database cp_mig_big character set utf8mb4; create database cp_mig_seq character set utf8mb4;"
trap '$MYSQL -e "drop database if exists cp_mig_legacy; drop database if exists cp_mig_fresh; drop database if exists cp_mig_bad; drop database if exists cp_mig_big; drop database if exists cp_mig_seq;"' EXIT

echo "== Legacy database with data"
$MYSQL cp_mig_legacy < "$ROOT/tests/fixtures/legacy_schema.sql"
$MYSQL cp_mig_legacy < "$ROOT/tests/fixtures/legacy_seed.sql"
dumpdata cp_mig_legacy > /tmp/mig_before.sql
COLS="select table_name, column_name, column_type, is_nullable, column_default from information_schema.columns where table_schema='cp_mig_legacy' and table_name in ('admins','donors','recipients','donations','reservations','feedback','flags','volunteers','volunteer_shifts') order by table_name, ordinal_position"
$MYSQL cp_mig_legacy -N -B -e "$COLS" > /tmp/mig_cols_before.txt
check "seed loaded (7 donations)" "$(q cp_mig_legacy 'select count(*) from donations')" "7"
check "unmigrated database gives a clear message, not SQL errors" "$(DB_NAME=cp_mig_legacy php -r 'require "'$ROOT'/config/database.php"; getDbConnection();' 2>/dev/null | grep -c "needs an update")" "1"

run cp_mig_legacy --dry-run > /tmp/mig_dry.txt 2>&1
check "dry run makes no schema_migrations table" "$(q cp_mig_legacy "show tables like 'schema_migrations'")" ""
check "dry run creates no audit_log" "$(q cp_mig_legacy "show tables like 'audit_log'")" ""

run cp_mig_legacy --yes > /tmp/mig_run.txt 2>&1; RC=$?
check "migration exits 0" "$RC" "0"
check "all three migrations recorded" "$(q cp_mig_legacy 'select group_concat(version order by version) from schema_migrations')" "000_baseline,001_infrastructure,002_donation_model,003_recipient_profile,004_matching,005_workflow"
dumpdata cp_mig_legacy > /tmp/mig_after.sql
if diff -q /tmp/mig_before.sql /tmp/mig_after.sql >/dev/null; then ok "every legacy row byte-identical after migration"; else bad "legacy data changed"; fi
$MYSQL cp_mig_legacy -N -B -e "$COLS" > /tmp/mig_cols_after.txt
if [ -z "$(comm -23 <(sort /tmp/mig_cols_before.txt) <(sort /tmp/mig_cols_after.txt))" ]; then ok "every original column definition still present and unchanged"; else bad "an original column definition changed"; fi
check "login_attempts created" "$(q cp_mig_legacy "show tables like 'login_attempts'")" "login_attempts"
check "audit_log created" "$(q cp_mig_legacy "show tables like 'audit_log'")" "audit_log"
check "diet_type derived from legacy checkboxes" "$(q cp_mig_legacy "select group_concat(coalesce(diet_type,'NULL') order by id) from donations")" "vegetarian,vegetarian,vegetarian,non_vegetarian,mixed,vegan,NULL"
check "quantity_value NOT guessed from old free text" "$(q cp_mig_legacy "select count(quantity_value) from donations")" "0"
check "food categories seeded" "$(q cp_mig_legacy 'select count(*) from food_categories')" "7"
check "hot-path index created" "$(q cp_mig_legacy "select count(*) from information_schema.statistics where table_schema='cp_mig_legacy' and index_name='idx_donations_status_end'")" "2"

# the SQL itself must also be safe to repeat (a half-failed run is re-run by hand)
check "002 can be re-applied by hand without error" "$($MYSQL cp_mig_legacy < "$ROOT/migrations/002_donation_model.sql" 2>&1 | grep -c ERROR)" "0"
check "re-applying 002 does not duplicate categories" "$(q cp_mig_legacy 'select count(*) from food_categories')" "7"
run cp_mig_legacy --yes > /tmp/mig_rerun.txt 2>&1
grep -q "up to date" /tmp/mig_rerun.txt && ok "re-run is a no-op" || bad "re-run did something"

echo "== Constraints on the new tables"
check "audit_log rejects unknown actor_role" "$(q cp_mig_legacy "insert into audit_log (actor_role, action, entity_type) values ('hacker','x','y')" | grep -c 'CONSTRAINT')" "1"
check "login_attempts rejects unknown role" "$(q cp_mig_legacy "insert into login_attempts (role, identifier, ip_address) values ('root','a','1.1.1.1')" | grep -c 'CONSTRAINT')" "1"
check "audit_log accepts a valid row" "$(q cp_mig_legacy "insert into audit_log (actor_role, action, entity_type, entity_id) values ('admin','donation.approve','donation',2); select count(*) from audit_log")" "1"
check "audit row survives deleting the donation it describes" "$(q cp_mig_legacy "delete from donations where id=2; select count(*) from audit_log where entity_id=2")" "1"

echo "== Constraints on the new donation columns"
ins(){ q cp_mig_legacy "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,$1) values (1,'t',now(),now()+interval 1 hour,$2)"; }
check "rejects negative quantity" "$(ins 'quantity_value,quantity_unit' "-1,'meals'" | grep -c CONSTRAINT)" "1"
check "rejects absurd quantity" "$(ins 'quantity_value,quantity_unit' "1000000,'meals'" | grep -c CONSTRAINT)" "1"
check "rejects unknown unit" "$(ins 'quantity_value,quantity_unit' "5,'bags'" | grep -c CONSTRAINT)" "1"
check "rejects quantity without unit" "$(ins 'quantity_value' "5" | grep -c CONSTRAINT)" "1"
check "rejects unit without quantity" "$(ins 'quantity_unit' "'kg'" | grep -c CONSTRAINT)" "1"
check "rejects unknown diet type" "$(ins 'diet_type' "'pescatarian'" | grep -c CONSTRAINT)" "1"
check "rejects unknown storage" "$(ins 'storage_condition' "'garage'" | grep -c CONSTRAINT)" "1"
check "rejects expiry not after preparation" "$(ins 'prepared_at,expires_at' "now(), now()-interval 1 hour" | grep -c CONSTRAINT)" "1"
check "rejects unknown food category (foreign key)" "$(ins 'food_category_id' "999" | grep -ci 'foreign key')" "1"
check "accepts a fully valid structured donation" "$(ins 'food_category_id,quantity_value,quantity_unit,diet_type,storage_condition,prepared_at,expires_at' "1,40,'meals','vegetarian','hot',now()-interval 1 hour,now()+interval 3 hour" | grep -c ERROR)" "0"
check "deleting a category keeps the donation (SET NULL)" "$(q cp_mig_legacy "insert into food_categories (id,name) values (99,'Temp'); update donations set food_category_id=99 where description='t'; delete from food_categories where id=99; select count(*) from donations where description='t' and food_category_id is null")" "1"

echo "== Recipient and location columns (003)"
check "legacy recipients kept, with safe defaults (capacity 0, radius 15, any diet, unverified, active)" "$(q cp_mig_legacy "select group_concat(concat_ws('|',capacity_meals,max_radius_km,diet_requirement,is_verified,is_active) order by id) from recipients")" "0|15.0|any|0|1,0|15.0|any|0|1"
rins(){ q cp_mig_legacy "insert into recipients (display_name,email,password_hash,$1) values ('x',concat('r',uuid(),'@x.com'),'h',$2)"; }
check "recipient rejects latitude 91" "$(rins 'latitude,longitude' '91,77' | grep -c CONSTRAINT)" "1"
check "recipient rejects longitude 181" "$(rins 'latitude,longitude' '12,181' | grep -c CONSTRAINT)" "1"
check "recipient rejects latitude without longitude" "$(rins 'latitude' '12.9' | grep -c CONSTRAINT)" "1"
check "recipient rejects capacity above 1,000,000" "$(rins 'capacity_meals' '1000001' | grep -c CONSTRAINT)" "1"
check "recipient rejects radius 0" "$(rins 'max_radius_km' '0' | grep -c CONSTRAINT)" "1"
check "recipient rejects radius above 200 km" "$(rins 'max_radius_km' '201' | grep -c CONSTRAINT)" "1"
check "recipient rejects unknown diet requirement" "$(rins 'diet_requirement' "'keto'" | grep -c CONSTRAINT)" "1"
check "recipient rejects unknown preferred category (FK)" "$(rins 'preferred_category_id' '999' | grep -ci 'foreign key')" "1"
check "recipient accepts a complete valid profile" "$(rins 'latitude,longitude,capacity_meals,max_radius_km,diet_requirement,preferred_category_id' "12.9431,77.5725,60,10.5,'vegetarian',1" | grep -c ERROR)" "0"
check "donors now reject latitude 95" "$(q cp_mig_legacy 'update donors set latitude=95 where id=1' | grep -c CONSTRAINT)" "1"
check "donors now reject longitude without latitude" "$(q cp_mig_legacy 'update donors set latitude=NULL where id=1' | grep -c CONSTRAINT)" "1"
check "donors still accept a valid location" "$(q cp_mig_legacy 'update donors set latitude=12.95,longitude=77.58 where id=1' | grep -c ERROR)" "0"
check "location indexes created" "$(q cp_mig_legacy "select count(distinct index_name) from information_schema.statistics where table_schema='cp_mig_legacy' and index_name in ('idx_recipients_location','idx_recipients_active','idx_donors_location')")" "3"
check "003 can be re-applied by hand without error" "$($MYSQL cp_mig_legacy < "$ROOT/migrations/003_recipient_profile.sql" 2>&1 | grep -c ERROR)" "0"

echo "== Pre-flight check: bad donor coordinates stop the migration before it changes anything"
$MYSQL cp_mig_bad < "$ROOT/tests/fixtures/legacy_schema.sql"; $MYSQL cp_mig_bad < "$ROOT/tests/fixtures/legacy_seed.sql"
q cp_mig_bad "update donors set latitude=95.5 where id=1; update donors set longitude=NULL where id=2" >/dev/null
dumpdata cp_mig_bad > /tmp/mig_bad_before.sql
run cp_mig_bad --dry-run 2>&1 | grep -q "PRE-FLIGHT WOULD STOP" && ok "dry run warns about the bad rows" || bad "dry run did not warn"
run cp_mig_bad --yes > /tmp/mig_bad.txt 2>&1; RC=$?
check "migration exits with code 3" "$RC" "3"
grep -q "Vidyarthi Bhavan" /tmp/mig_bad.txt && ok "the offending rows are listed" || bad "offending rows not listed"
check "003 was NOT recorded" "$(q cp_mig_bad "select count(*) from schema_migrations where version='003_recipient_profile'")" "0"
check "recipients table was not touched" "$(q cp_mig_bad "select count(*) from information_schema.columns where table_schema='cp_mig_bad' and table_name='recipients' and column_name='capacity_meals'")" "0"
check "donors table got no CHECK constraint" "$(q cp_mig_bad "select count(*) from information_schema.table_constraints where table_schema='cp_mig_bad' and constraint_name='chk_donors_lat'")" "0"
dumpdata cp_mig_bad > /tmp/mig_bad_after.sql
if diff -q /tmp/mig_bad_before.sql /tmp/mig_bad_after.sql >/dev/null; then ok "no data changed (bad rows left for a human to fix)"; else bad "data changed"; fi
q cp_mig_bad "update donors set latitude=12.9, longitude=77.5 where id in (1,2)" >/dev/null
run cp_mig_bad --yes > /tmp/mig_bad2.txt 2>&1; check "after fixing the rows the migration succeeds" "$?" "0"
check "003 now recorded" "$(q cp_mig_bad "select count(*) from schema_migrations where version='003_recipient_profile'")" "1"

echo "== Matching tables (004)"
check "matching_config seeded with 13 parameters" "$(q cp_mig_legacy 'select count(*) from matching_config')" "13"
check "default weights sum to 1" "$(q cp_mig_legacy "select round(sum(config_value),4) from matching_config where config_key like 'w\\_%'")" "1.0000"
check "matching_config rejects a negative value" "$(q cp_mig_legacy "update matching_config set config_value=-1 where config_key='w_distance'" | grep -c CONSTRAINT)" "1"
# 004 uses {{placeholders}}, so recovery from a half-failed run goes through the runner: forget the record and run again
q cp_mig_legacy "delete from schema_migrations where version='004_matching'" >/dev/null
run cp_mig_legacy --yes >/dev/null 2>&1; RC=$?
check "004 re-applied through the runner succeeds, with no duplicate seeds" "$RC/$(q cp_mig_legacy 'select count(*) from matching_config')" "0/13"
q cp_mig_legacy "insert into recipients (display_name,email,password_hash) values ('m1','m1@x.com','h'),('m2','m2@x.com','h')" >/dev/null
R1=$(q cp_mig_legacy "select id from recipients where email='m1@x.com'"); R2=$(q cp_mig_legacy "select id from recipients where email='m2@x.com'")
mins(){ q cp_mig_legacy "insert into matches (donation_id,recipient_id,status,score,distance_km) values ($1,$2,'$3',50,1)"; }
check "first accepted match for a donation is allowed" "$(mins 1 $R1 accepted | grep -c ERROR)" "0"
check "a second accepted match for the same donation is refused by the database" "$(mins 1 $R2 accepted | grep -c 'Duplicate entry')" "1"
check "a suggested match next to an accepted one is fine" "$(mins 1 $R2 suggested | grep -c ERROR)" "0"
check "the same recipient can accept a different donation" "$(mins 3 $R1 accepted | grep -c ERROR)" "0"
MB=$(q cp_mig_legacy 'select count(*) from matches')
q cp_mig_legacy "delete from schema_migrations where version='004_matching'" >/dev/null
run cp_mig_legacy --yes >/dev/null 2>&1
check "re-applying 004 keeps existing match rows" "$(q cp_mig_legacy 'select count(*) from matches')" "$MB"

echo "== Foreign keys adapt to the database's own ID types (BIGINT UNSIGNED variant)"
sed -e 's/int(11)/bigint(20) unsigned/g' "$ROOT/tests/fixtures/legacy_schema.sql" > /tmp/legacy_schema_big.sql
$MYSQL cp_mig_big < /tmp/legacy_schema_big.sql
check "variant really uses BIGINT UNSIGNED ids" "$(q cp_mig_big "select column_type from information_schema.columns where table_schema='cp_mig_big' and table_name='donations' and column_name='id'")" "bigint(20) unsigned"
run cp_mig_big --yes > /tmp/mig_big.txt 2>&1; check "all migrations apply on the variant" "$?" "0"
check "matches.donation_id copied BIGINT UNSIGNED from donations.id" "$(q cp_mig_big "select column_type from information_schema.columns where table_schema='cp_mig_big' and table_name='matches' and column_name='donation_id'")" "bigint(20) unsigned"
check "matches.recipient_id copied BIGINT UNSIGNED from recipients.id" "$(q cp_mig_big "select column_type from information_schema.columns where table_schema='cp_mig_big' and table_name='matches' and column_name='recipient_id'")" "bigint(20) unsigned"
check "both foreign keys exist on the variant" "$(q cp_mig_big "select count(*) from information_schema.referential_constraints where constraint_schema='cp_mig_big' and table_name='matches'")" "2"

echo "== Workflow tables and lifecycle backfill (005)"
check "backfill of the original seed rows: expired>expired, pending>created, denied>rejected, approved>pending" "$(q cp_mig_legacy "select group_concat(concat(status,'>',lifecycle_status) order by id) from donations where id in (1,3,4,5,6,7)")" "expired>expired,pending>created,denied>rejected,approved>pending,approved>pending,pending>created"
check "legacy status column untouched by 005 (seed rows keep their original values)" "$(q cp_mig_legacy "select group_concat(status order by id) from donations where id in (1,3,4,5,6,7)")" "expired,pending,denied,approved,approved,pending"
check "new donations default to created" "$(q cp_mig_legacy "insert into donations (donor_id,description,pickup_start_time,pickup_end_time) values (1,'x',now(),now()+interval 1 hour); select lifecycle_status from donations order by id desc limit 1")" "created"
check "lifecycle CHECK rejects an unknown state" "$(q cp_mig_legacy "update donations set lifecycle_status='shipped' where id=3" | grep -c CONSTRAINT)" "1"
check "matches now accept the withdrawn status" "$(q cp_mig_legacy "update matches set status='withdrawn' where id=(select min(id) from (select id from matches) t)" | grep -c ERROR)" "0"
check "matches still reject unknown statuses" "$(q cp_mig_legacy "update matches set status='bogus' where id=(select min(id) from (select id from matches) t)" | grep -c CONSTRAINT)" "1"
check "history, pickups and notifications tables exist" "$(q cp_mig_legacy "select count(*) from information_schema.tables where table_schema='cp_mig_legacy' and table_name in ('donation_status_history','pickups','notifications')")" "3"
check "notifications refuse an owner-less row" "$(q cp_mig_legacy "insert into notifications (type,message) values ('x','y')" | grep -c CONSTRAINT)" "1"
q cp_mig_legacy "update donations set lifecycle_status='accepted' where id=3" >/dev/null
q cp_mig_legacy "delete from schema_migrations where version='005_workflow'" >/dev/null
run cp_mig_legacy --yes >/dev/null 2>&1; RC=$?
check "re-applying 005 through the runner succeeds" "$RC" "0"
check "...and does not clobber live workflow state (accepted stays accepted)" "$(q cp_mig_legacy "select lifecycle_status from donations where id=3")" "accepted"

echo "== Staged rollout: apply up to 004, create a suggestion, then 005"
$MYSQL cp_mig_seq < "$ROOT/tests/fixtures/legacy_schema.sql"; $MYSQL cp_mig_seq < "$ROOT/tests/fixtures/legacy_seed.sql"
run cp_mig_seq --yes --to=004 >/dev/null 2>&1; check "--to=004 stops before 005" "$(q cp_mig_seq "select group_concat(version order by version) from schema_migrations" | grep -c 005)" "0"
check "donations has no lifecycle column yet" "$(q cp_mig_seq "select count(*) from information_schema.columns where table_schema='cp_mig_seq' and table_name='donations' and column_name='lifecycle_status'")" "0"
q cp_mig_seq "insert into recipients (display_name,email,password_hash) values ('s','s@x.com','h'); insert into matches (donation_id,recipient_id,status,score,distance_km) select 2, max(id), 'suggested', 80, 2 from recipients" >/dev/null
run cp_mig_seq --yes >/dev/null 2>&1
check "an approved donation that already had suggestions becomes matched" "$(q cp_mig_seq "select lifecycle_status from donations where id=2")" "matched"
check "approved donations without suggestions become pending" "$(q cp_mig_seq "select group_concat(lifecycle_status order by id) from donations where id in (5,6)")" "pending,pending"

echo "== Tampering detection"
printf '\n-- edited after apply\n' >> "$ROOT/migrations/001_infrastructure.sql"
run cp_mig_legacy --status 2>&1 | grep -q "edited after it was applied" && ok "edited applied migration is flagged" || bad "edit not detected"
python3 - "$ROOT/migrations/001_infrastructure.sql" <<'PY'
import sys; p=sys.argv[1]; s=open(p).read(); open(p,'w').write(s.replace('\n-- edited after apply\n',''))
PY

echo "== Fresh install on an empty database"
ADMIN_PASSWORD='Fresh#Pass1' run cp_mig_fresh --yes --create-admin > /tmp/mig_fresh.txt 2>&1; RC=$?
check "fresh migration exits 0" "$RC" "0"
check "fresh install has recipient profile columns" "$(q cp_mig_fresh "select count(*) from information_schema.columns where table_schema='cp_mig_fresh' and table_name='recipients' and column_name in ('latitude','longitude','capacity_meals','max_radius_km','diet_requirement','is_verified','is_active')")" "7"
check "fresh install has the 7 food categories" "$(q cp_mig_fresh 'select count(*) from food_categories')" "7"
check "all 9 original tables created" "$(q cp_mig_fresh "select count(*) from information_schema.tables where table_schema='cp_mig_fresh' and table_name in ('admins','donors','recipients','donations','reservations','feedback','flags','volunteers','volunteer_shifts')")" "9"
check "admin created" "$(q cp_mig_fresh 'select count(*) from admins')" "1"
check "status CHECK enforced on donations" "$(q cp_mig_fresh "insert into donors (business_name,contact_email,password_hash,address) values ('a','a@a.com','x','addr'); insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status) values (1,'d',now(),now(),'bogus')" | grep -c 'CONSTRAINT')" "1"
ADMIN_PASSWORD='Other#Pass2' run cp_mig_fresh --yes --create-admin 2>&1 | grep -q "already exists" && ok "second --create-admin does not add another admin" || bad "admin duplicated"

echo; echo "Result: $PASS passed, $FAIL failed"; [ $FAIL -eq 0 ]
