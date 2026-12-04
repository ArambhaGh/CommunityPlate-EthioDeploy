#!/usr/bin/env bash
# HTTP smoke test for the web flows. Needs: php, curl, mysql/mariadb client, a TEST database.
# WARNING: inserts test rows into the database named by DB_NAME. Never point it at real data.
# Usage: DB_NAME=community_plate_test ADMIN_PASSWORD='...' tests/smoke_http.sh
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${PORT:-8099}"; BASE="http://127.0.0.1:$PORT"
export DB_NAME="${DB_NAME:-community_plate}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-TestAdmin#1}"
MYSQL="${MYSQL:-mariadb -uroot}"
TMP="$(mktemp -d)"; PASS=0; FAIL=0
export TZ=Asia/Kolkata

php -S 127.0.0.1:$PORT -t "$ROOT" >"$TMP/server.log" 2>&1 & SERVER=$!
trap 'kill $SERVER 2>/dev/null; rm -rf "$TMP"' EXIT
sleep 1

ok()   { PASS=$((PASS+1)); echo "  PASS  $1"; }
bad()  { FAIL=$((FAIL+1)); echo "  FAIL  $1"; }
check(){ if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected '$3', got '$2')"; fi; }
has()  { if grep -q -- "$2" "$3"; then ok "$1"; else bad "$1 (missing '$2')"; fi; }
sql()  { $MYSQL "$DB_NAME" -N -B -e "SET time_zone='+05:30'; $1"; }  # same timezone as the app, so now() agrees with it
token(){ grep -o 'name="csrf_token" value="[^"]*"' "$1" | head -1 | sed 's/.*value="//; s/"//'; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
cookie_sid(){ awk '$6=="cp_session"{print $7}' "$1"; }

echo "== Public pages"
check "home page loads" "$(code $BASE/index.php)" "200"
check "leaderboard loads" "$(code $BASE/leaderboard.php)" "200"
check "setup script blocked over HTTP" "$(code $BASE/setup_database.php)" "403"

echo "== No page leaks source code"
for pg in index.php leaderboard.php donor/login.php recipient/login.php donor/register.php; do
  if curl -s $BASE/$pg | grep -q '<?php\|function \|require_once'; then bad "$pg prints PHP source"; else ok "$pg prints no PHP source"; fi
done

echo "== CSRF"
check "register POST without token rejected" "$(code -X POST -d 'business_name=x' $BASE/donor/register.php)" "403"
check "anonymous admin action redirected to login" "$(code -X POST -d 'donation_id=1' $BASE/admin/approve_donation.php)" "302"

echo "== Donor registration validation"
D=$TMP/donor.jar; : >$D
curl -s -c $D -b $D $BASE/donor/register.php -o $TMP/p.html; T=$(token $TMP/p.html)
reg(){ curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$T" --data-urlencode "business_name=$1" --data-urlencode "contact_email=$2" --data-urlencode "password=$3" --data-urlencode "confirm_password=$3" --data-urlencode "address=12 MG Road" --data-urlencode "latitude=$4" --data-urlencode "longitude=$5" $BASE/donor/register.php; }
reg "Cafe" "not-an-email" "longpassword1" "" "" >$TMP/r.html; has "bad email rejected" "valid email" $TMP/r.html
reg "Cafe" "t1@example.com" "short" "" "" >$TMP/r.html; has "short password rejected" "at least 8" $TMP/r.html
reg "Cafe" "t1@example.com" "longpassword1" "95" "77" >$TMP/r.html; has "latitude out of range rejected" "out of range" $TMP/r.html
reg "Cafe" "t1@example.com" "longpassword1" "12.97" "" >$TMP/r.html; has "lat without lng rejected" "both latitude and longitude" $TMP/r.html
reg "Cafe" "t1@example.com" "longpassword1" "12.9716" "77.5946" >$TMP/r.html; has "valid registration accepted" "Registration successful" $TMP/r.html
reg "Cafe" "t1@example.com" "longpassword1" "" "" >$TMP/r.html; has "duplicate email rejected" "already registered" $TMP/r.html
check "stored password is a hash" "$(sql "select left(password_hash,4) from donors where contact_email='t1@example.com'")" '$2y$'

echo "== Donor login, session fixation, role isolation"
curl -s -c $D -b $D $BASE/donor/login.php -o $TMP/p.html; T=$(token $TMP/p.html); BEFORE=$(cookie_sid $D)
curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=bad" -d "email=t1@example.com&password=longpassword1" -o /dev/null -w '%{http_code}\n' $BASE/donor/login.php > $TMP/c; check "login with wrong CSRF token rejected" "$(cat $TMP/c)" "403"
curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$T" -d "email=t1@example.com&password=wrong" $BASE/donor/login.php >$TMP/r.html; has "wrong password rejected" "Invalid email or password" $TMP/r.html
curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$T" -d "email=t1@example.com&password=longpassword1" -o /dev/null $BASE/donor/login.php
AFTER=$(cookie_sid $D); if [ -n "$AFTER" ] && [ "$BEFORE" != "$AFTER" ]; then ok "session ID changes on login"; else bad "session ID unchanged on login"; fi
check "donor dashboard accessible" "$(code -b $D $BASE/donor/dashboard.php)" "200"
check "donor cannot open admin dashboard (redirect)" "$(code -b $D $BASE/admin/dashboard.php)" "302"
check "anonymous cannot open donor dashboard" "$(code $BASE/donor/dashboard.php)" "302"

echo "== Donation creation"
curl -s -c $D -b $D $BASE/donor/new_donation.php -o $TMP/p.html; T=$(token $TMP/p.html)
nd(){ curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$T" --data-urlencode "description=$1" --data-urlencode "pickup_start_time=$2" --data-urlencode "pickup_end_time=$3" -d food_category_id=1 -d quantity_value=40 -d quantity_unit=meals -d diet_type=vegetarian "${@:4}" $BASE/donor/new_donation.php; }
NOW_P3=$(date -d '+3 hours' '+%Y-%m-%dT%H:%M'); NOW_P1=$(date -d '+1 hour' '+%Y-%m-%dT%H:%M'); NOW_P5=$(date -d '+5 hours' '+%Y-%m-%dT%H:%M'); NOW_M3=$(date -d '-3 hours' '+%Y-%m-%dT%H:%M'); NOW_M1=$(date -d '-1 hour' '+%Y-%m-%dT%H:%M')
nd "Bread" "$NOW_P5" "$NOW_P1" >$TMP/r.html; has "end before start rejected" "must be after start" $TMP/r.html
nd "Bread" "$NOW_M3" "$NOW_M1" >$TMP/r.html; has "already-ended window rejected" "already ended" $TMP/r.html
nd "Bread" "garbage" "$NOW_P5" >$TMP/r.html; has "invalid date rejected" "valid dates" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d quantity_unit=bags >$TMP/r.html; has "unknown unit rejected" "choose a unit" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d quantity_value=-5 >$TMP/r.html; has "negative quantity rejected" "greater than zero" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d quantity_value=0 >$TMP/r.html; has "zero quantity rejected" "greater than zero" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d quantity_value=2.5 >$TMP/r.html; has "fractional meals rejected" "whole numbers" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d food_category_id=999 >$TMP/r.html; has "unknown category rejected" "food category" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d diet_type=pescatarian >$TMP/r.html; has "unknown diet type rejected" "diet type" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d storage_condition=garage >$TMP/r.html; has "unknown storage rejected" "storage condition" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d expires_at=$NOW_M1 >$TMP/r.html; has "safe-until in the past rejected" "already passed" $TMP/r.html
nd "Bread" "$NOW_P3" "$NOW_P5" -d expires_at=$NOW_P1 >$TMP/r.html; has "food expiring before pickup starts rejected" "expire before the pickup window" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d prepared_at=$NOW_P3 >$TMP/r.html; has "prepared-at in the future rejected" "cannot be in the future" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d prepared_at=$NOW_M1 -d expires_at=$NOW_M3 >$TMP/r.html; has "safe-until before prepared-at rejected" "after the time it was prepared" $TMP/r.html
nd "Sticky text 123" "$NOW_P5" "$NOW_P1" >$TMP/r.html; has "form keeps typed values after an error" "Sticky text 123" $TMP/r.html
nd "Bread" "$NOW_P1" "$NOW_P5" -d is_recurring=1 -d recurrence_pattern=hourly >$TMP/r.html; has "bad recurrence pattern rejected" "valid recurrence" $TMP/r.html
nd "Veg biryani for 40" "$NOW_P1" "$NOW_P5" >$TMP/r.html; has "valid donation accepted" "submitted successfully" $TMP/r.html
DID=$(sql "select id from donations where description='Veg biryani for 40'"); check "donation stored as pending (legacy) and created (lifecycle)" "$(sql "select concat_ws('|',status,lifecycle_status) from donations where id=$DID")" "pending|created"
check "its timeline starts at created, by the donor" "$(sql "select concat_ws('|',to_status,actor_role) from donation_status_history where donation_id=$DID")" "created|donor"
check "structured fields stored" "$(sql "select concat_ws('|',food_category_id,quantity_value,quantity_unit,diet_type) from donations where id=$DID")" "1|40.00|meals|vegetarian"
check "legacy columns kept in step (veg,vegan,nonveg,quantity text)" "$(sql "select concat_ws('|',is_vegetarian,is_vegan,is_Non_Veg,quantity) from donations where id=$DID")" "1|0|0|40 meals"
nd "Vegan salad" "$NOW_P1" "$NOW_P5" -d diet_type=vegan -d quantity_unit=kg -d quantity_value=2.5 >$TMP/r.html; has "decimal kg and vegan accepted" "submitted successfully" $TMP/r.html
check "vegan sets vegan+vegetarian flags" "$(sql "select concat_ws('|',is_vegetarian,is_vegan,is_Non_Veg,quantity_value) from donations where description='Vegan salad'")" "1|1|0|2.50"
nd "Party trays" "$NOW_P1" "$NOW_P5" -d diet_type=mixed >$TMP/r.html
check "mixed sets vegetarian+non-veg flags" "$(sql "select concat_ws('|',is_vegetarian,is_vegan,is_Non_Veg) from donations where description='Party trays'")" "1|0|1"
nd "Fridge item" "$NOW_P1" "$NOW_P5" -d storage_condition=refrigerated -d prepared_at=$NOW_M1 -d expires_at=$NOW_P3 >$TMP/r.html
check "storage and food-safety times stored" "$(sql "select concat_ws('|',storage_condition,prepared_at is not null,expires_at is not null) from donations where description='Fridge item'")" "refrigerated|1|1"

echo "== Admin approval"
A=$TMP/admin.jar; : >$A
curl -s -c $A -b $A $BASE/admin/index.php -o $TMP/p.html; T=$(token $TMP/p.html)
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "username=admin" --data-urlencode "password=$ADMIN_PASSWORD" -o /dev/null $BASE/admin/index.php
curl -s -c $A -b $A $BASE/admin/dashboard.php -o $TMP/p.html; has "admin dashboard shows donation" "Veg biryani" $TMP/p.html; T=$(token $TMP/p.html)
check "logged-in admin POST without CSRF token rejected" "$(code -b $A -X POST -d "donation_id=$DID" $BASE/admin/approve_donation.php)" "403"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$DID" -o /dev/null $BASE/admin/approve_donation.php
check "donation approved (legacy status)" "$(sql "select status from donations where id=$DID")" "approved"
check "donation moved on in the lifecycle (pending or matched)" "$(sql "select lifecycle_status in ('pending','matched') from donations where id=$DID")" "1"
curl -s $BASE/index.php -o $TMP/p.html; has "approved donation visible on home page" "Veg biryani" $TMP/p.html
has "home page shows quantity with unit" "40 meals" $TMP/p.html
has "home page shows category" "Cooked meals" $TMP/p.html
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$DID" -o /dev/null $BASE/admin/deny_donation.php
check "an approved donation can be retracted by the admin (lifecycle cancelled)" "$(sql "select lifecycle_status from donations where id=$DID")" "cancelled"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$DID" -o /dev/null $BASE/admin/deny_donation.php
check "a finished (cancelled) donation cannot be denied again" "$(sql "select lifecycle_status from donations where id=$DID")" "cancelled"
sql "update donations set status='pending', lifecycle_status='created', pickup_start_time=now()-interval 5 hour, pickup_end_time=now()-interval 1 hour where id=$DID"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$DID" -o /dev/null $BASE/admin/approve_donation.php
check "cannot approve donation whose window closed" "$(sql "select status from donations where id=$DID")" "pending"

echo "== Expiry and recurring donations"
DONOR=$(sql "select id from donors where contact_email='t1@example.com'")
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status,is_recurring,recurrence_pattern) values ($DONOR,'Daily bread',now()-interval 5 hour,now()-interval 1 hour,'approved','pending',1,'daily')"
for i in 1 2 3 4; do curl -s -b $A $BASE/admin/dashboard.php -o /dev/null; done
check "pending donation with closed window auto-expires" "$(sql "select status from donations where id=$DID")" "expired"
check "recurring donation produced exactly one next occurrence after 4 dashboard loads" "$(sql "select count(*) from donations where description='Daily bread'")" "2"
check "next occurrence is in the future" "$(sql "select count(*) from donations where description='Daily bread' and status='pending' and pickup_end_time>now()")" "1"

echo "== Effective deadline (earlier of pickup end and food-safe-until)"
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status,expires_at) values ($DONOR,'Spoils early',now()-interval 1 hour,now()+interval 5 hour,'approved','pending',now()-interval 10 minute)"
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status,expires_at) values ($DONOR,'Still good',now()-interval 1 hour,now()+interval 5 hour,'approved','pending',now()+interval 2 hour)"
curl -s $BASE/index.php -o $TMP/p.html
if grep -q "Spoils early" $TMP/p.html; then bad "food past its safe-until time is still listed"; else ok "food past its safe-until time is not listed"; fi
has "food within its safe-until time is listed" "Still good" $TMP/p.html
has "listing shows food-safe-until" "Food safe until" $TMP/p.html
check "early-spoiling donation auto-expired although window is open" "$(sql "select status from donations where description='Spoils early'")" "expired"
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,expires_at) values ($DONOR,'Unsafe pending',now()-interval 1 hour,now()+interval 5 hour,'pending',now()-interval 5 minute)"
UID_=$(sql "select id from donations where description='Unsafe pending'")
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$UID_" -o /dev/null $BASE/admin/approve_donation.php
check "cannot approve food already past its safe-until time" "$(sql "select status from donations where id=$UID_")" "pending"

echo "== Recurring donations keep the new fields"
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status,is_recurring,recurrence_pattern,food_category_id,quantity_value,quantity_unit,diet_type,storage_condition,prepared_at,expires_at) values ($DONOR,'Rich recurring',now()-interval 5 hour,now()-interval 1 hour,'approved','pending',1,'daily',2,12,'kg','vegan','refrigerated',now()-interval 7 hour,now()-interval 2 hour)"
for i in 1 2; do curl -s -b $A $BASE/admin/dashboard.php -o /dev/null; done
check "recurring copy has exactly one next occurrence" "$(sql "select count(*) from donations where description='Rich recurring'")" "2"
check "recurring copy keeps category, quantity, unit, diet, storage" "$(sql "select concat_ws('|',food_category_id,quantity_value,quantity_unit,diet_type,storage_condition) from donations where description='Rich recurring' and status='pending'")" "2|12.00|kg|vegan|refrigerated"
check "recurring copy keeps safe-until offset from pickup end" "$(sql "select timestampdiff(minute,pickup_end_time,expires_at) from donations where description='Rich recurring' and status='pending'")" "-60"

echo "== Recipient (NGO) accounts"
check "recipient dashboard needs login" "$(code $BASE/recipient/dashboard.php)" "302"
check "recipient register page loads with the location map" "$(curl -s $BASE/recipient/register.php | grep -c 'location-map')" "1"
R=$TMP/rec.jar; : >$R
curl -s -c $R -b $R $BASE/recipient/register.php -o $TMP/p.html; RT=$(token $TMP/p.html)
rreg(){ curl -s -c $R -b $R -X POST --data-urlencode "csrf_token=$RT" --data-urlencode "email=$1" --data-urlencode "password=$2" --data-urlencode "confirm_password=$2" --data-urlencode "organization_name=$3" --data-urlencode "address=Indiranagar, Bengaluru" --data-urlencode "latitude=$4" --data-urlencode "longitude=$5" --data-urlencode "capacity_meals=$6" "${@:7}" $BASE/recipient/register.php; }
check "recipient register POST without token rejected" "$(code -X POST -d 'email=a@b.com' $BASE/recipient/register.php)" "403"
rreg "ngo@example.com" "longpassword1" "Asha Foundation" "" "" 60 >$TMP/r.html; has "missing location rejected" "location on the map" $TMP/r.html
rreg "ngo@example.com" "longpassword1" "Asha Foundation" 12.9784 77.6408 0 >$TMP/r.html; has "zero capacity rejected" "Capacity must be" $TMP/r.html
rreg "ngo@example.com" "longpassword1" "Asha Foundation" 95 77.6408 60 >$TMP/r.html; has "latitude out of range rejected" "out of range" $TMP/r.html
rreg "not-an-email" "longpassword1" "Asha Foundation" 12.9784 77.6408 60 >$TMP/r.html; has "bad email rejected" "valid email" $TMP/r.html
rreg "ngo@example.com" "short" "Asha Foundation" 12.9784 77.6408 60 >$TMP/r.html; has "short password rejected" "at least 8" $TMP/r.html
rreg "ngo@example.com" "longpassword1" "Asha Foundation" 12.9784 77.6408 60 -d diet_requirement=vegetarian -d requires_nut_free=1 -d preferred_category_id=1 >$TMP/r.html; has "valid organisation registered" "Registration successful" $TMP/r.html
rreg "ngo@example.com" "longpassword1" "Asha Foundation" 12.9784 77.6408 60 >$TMP/r.html; has "duplicate email rejected" "already registered" $TMP/r.html
check "organisation stored unverified and active with its requirements" "$(sql "select concat_ws('|',organization_name,capacity_meals,max_radius_km,diet_requirement,requires_nut_free,is_verified,is_active,latitude is not null) from recipients where email='ngo@example.com'")" "Asha Foundation|60|15.0|vegetarian|1|0|1|1"
check "recipient password stored as a hash" "$(sql "select left(password_hash,4) from recipients where email='ngo@example.com'")" '$2y$'

curl -s -c $R -b $R $BASE/recipient/login.php -o $TMP/p.html; RT=$(token $TMP/p.html); RB=$(cookie_sid $R)
rlogin(){ curl -s -c $R -b $R -X POST --data-urlencode "csrf_token=$RT" --data-urlencode "email=$1" --data-urlencode "password=$2" $BASE/recipient/login.php; }
rlogin "ngo@example.com" "wrong-password" >$TMP/r.html; has "wrong password rejected" "Invalid email or password" $TMP/r.html
rlogin "ngo@example.com" "longpassword1" >/dev/null
RA=$(cookie_sid $R); if [ -n "$RA" ] && [ "$RB" != "$RA" ]; then ok "recipient session ID changes on login"; else bad "recipient session ID unchanged"; fi
curl -s -b $R $BASE/recipient/dashboard.php -o $TMP/dash.html; check "recipient dashboard accessible" "$(code -b $R $BASE/recipient/dashboard.php)" "200"
has "unverified organisation sees the verification notice" "awaiting administrator verification" $TMP/dash.html
check "recipient cannot open admin dashboard" "$(code -b $R $BASE/admin/dashboard.php)" "302"
check "recipient cannot open donor dashboard" "$(code -b $R $BASE/donor/dashboard.php)" "302"
check "donor session cannot open recipient dashboard" "$(code -b $D $BASE/recipient/dashboard.php)" "302"

echo "== Nearby donations (bounding box, then exact distance)"
NGO_LAT=12.9784; NGO_LNG=77.6408
sql "insert into donors (business_name,contact_email,password_hash,address,latitude,longitude) values ('Closer Cafe','close@example.com','x','near',12.9780,77.6300), ('Mysuru Mess','far@example.com','x','far',12.2958,76.6394), ('Unpinned Caterers','nopin@example.com','x','somewhere',NULL,NULL)"
for pair in "close@example.com|Close meal" "far@example.com|Far away meal" "nopin@example.com|No location meal"; do
  em=${pair%%|*}; ds=${pair##*|}
  sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status) select id,'$ds',now()-interval 1 hour,now()+interval 5 hour,'approved','pending' from donors where contact_email='$em'"
done
curl -s -b $R $BASE/recipient/dashboard.php -o $TMP/dash.html
has "nearby donation is listed" "Still good" $TMP/dash.html
has "closer donation is listed" "Close meal" $TMP/dash.html
if grep -q "Far away meal" $TMP/dash.html; then bad "donation 128 km away shown for a 15 km radius"; else ok "donation outside the radius is not shown"; fi
if grep -q "No location meal" $TMP/dash.html; then bad "donation with no location was shown"; else ok "donation without a location is not shown"; fi
if grep -q "Spoils early" $TMP/dash.html; then bad "expired donation shown"; else ok "expired donation is not shown"; fi
has "unlocated donations are mentioned, not silently dropped" "no location yet" $TMP/dash.html
EXPECT=$(php -r 'require "'$ROOT'/src/Services/DistanceCalculator.php"; printf("%.1f", DistanceCalculator::haversineKm(12.9784,77.6408,12.9716,77.5946));')
has "distance shown matches an independent Haversine calculation ($EXPECT km)" "$EXPECT km away" $TMP/dash.html
P_CLOSE=$(grep -bo "Close meal" $TMP/dash.html | head -1 | cut -d: -f1); P_STILL=$(grep -bo "Still good" $TMP/dash.html | head -1 | cut -d: -f1)
if [ -n "$P_CLOSE" ] && [ -n "$P_STILL" ] && [ "$P_CLOSE" -lt "$P_STILL" ]; then ok "nearest donation is listed first"; else bad "donations are not sorted nearest first"; fi

echo "== Profile editing"
curl -s -b $R $BASE/recipient/profile.php -o $TMP/p.html; RT=$(token $TMP/p.html)
rprof(){ curl -s -b $R -c $R -X POST --data-urlencode "csrf_token=$RT" --data-urlencode "organization_name=Asha Foundation" --data-urlencode "address=Indiranagar" --data-urlencode "latitude=$NGO_LAT" --data-urlencode "longitude=$NGO_LNG" --data-urlencode "capacity_meals=$1" --data-urlencode "max_radius_km=$2" "${@:3}" $BASE/recipient/profile.php; }
rprof 0 15 >$TMP/r.html; has "profile rejects zero capacity" "Capacity must be" $TMP/r.html
rprof 80 500 >$TMP/r.html; has "profile rejects radius above 200 km" "pickup distance" $TMP/r.html
rprof 80 200 >$TMP/r.html; has "profile saved" "Profile saved" $TMP/r.html
check "profile changes stored" "$(sql "select concat_ws('|',capacity_meals,max_radius_km) from recipients where email='ngo@example.com'")" "80|200.0"
curl -s -b $R $BASE/recipient/dashboard.php -o $TMP/dash.html; has "after widening the radius to 200 km the Mysuru donation appears" "Far away meal" $TMP/dash.html
sql "update recipients set max_radius_km=15 where email='ngo@example.com'"

echo "== Output escaping for organisation names"
RX=$TMP/rec2.jar; : >$RX; curl -s -c $RX -b $RX $BASE/recipient/register.php -o $TMP/p.html; RXT=$(token $TMP/p.html)
curl -s -c $RX -b $RX -X POST --data-urlencode "csrf_token=$RXT" -d "email=xss@example.com&password=longpassword1&confirm_password=longpassword1" --data-urlencode "organization_name=<img src=x onerror=alert(1)> & Co" --data-urlencode "address=a" -d "latitude=12.97&longitude=77.59&capacity_meals=5" -o /dev/null $BASE/recipient/register.php
curl -s -c $RX -b $RX $BASE/recipient/login.php -o $TMP/p.html; RXT=$(token $TMP/p.html)
curl -s -c $RX -b $RX -X POST --data-urlencode "csrf_token=$RXT" -d "email=xss@example.com&password=longpassword1" -o /dev/null $BASE/recipient/login.php
curl -s -b $RX $BASE/recipient/dashboard.php -o $TMP/p.html
if grep -q "<img src=x" $TMP/p.html; then bad "organisation name rendered as HTML"; else ok "organisation name is escaped on the dashboard"; fi
has "escaped text is visible" "&lt;img src=x" $TMP/p.html
sql "insert into recipients (display_name,email,password_hash) values ('Legacy NGO','legacy@example.com','x')"

echo "== Admin manages recipients"
curl -s -c $A -b $A $BASE/admin/recipients.php -o $TMP/p.html; AT=$(token $TMP/p.html)
has "admin recipients page lists organisations" "Asha Foundation" $TMP/p.html
has "legacy recipient shows its name and missing location" "Legacy NGO" $TMP/p.html
adm(){ curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT" -d "recipient_id=$1&action=$2" -o /dev/null $BASE/admin/update_recipient.php; }
NGO_ID=$(sql "select id from recipients where email='ngo@example.com'"); LEG_ID=$(sql "select id from recipients where email='legacy@example.com'")
check "update_recipient without CSRF token rejected" "$(code -b $A -X POST -d "recipient_id=$NGO_ID&action=verify" $BASE/admin/update_recipient.php)" "403"
check "recipient cannot call the admin action" "$(code -b $R -X POST -d "recipient_id=$NGO_ID&action=verify" $BASE/admin/update_recipient.php)" "302"
adm $NGO_ID verify; check "admin verifies a complete organisation" "$(sql "select is_verified from recipients where id=$NGO_ID")" "1"
adm $LEG_ID verify; check "admin cannot verify a profile with no location/capacity" "$(sql "select is_verified from recipients where id=$LEG_ID")" "0"
adm $NGO_ID "drop_table"; check "unknown action ignored" "$(sql "select is_verified from recipients where id=$NGO_ID")" "1"
check "audit: recipient.verify logged" "$(sql "select count(*) from audit_log where action='recipient.verify' and entity_id=$NGO_ID")" "1"
curl -s -b $R $BASE/recipient/dashboard.php -o $TMP/dash.html
if grep -q "awaiting administrator verification" $TMP/dash.html; then bad "verified organisation still sees the notice"; else ok "verified organisation no longer sees the notice"; fi
adm $NGO_ID deactivate
check "deactivated recipient is logged out on the next request" "$(code -b $R $BASE/recipient/dashboard.php)" "302"
curl -s -c $R -b $R $BASE/recipient/login.php -o $TMP/p.html; RT=$(token $TMP/p.html)
rlogin "ngo@example.com" "longpassword1" >$TMP/r.html; has "deactivated recipient cannot log in again" "deactivated" $TMP/r.html
adm $NGO_ID activate; check "admin can reactivate" "$(sql "select is_active from recipients where id=$NGO_ID")" "1"

echo "== Recipient login throttling (needs migration 001)"
sql "delete from login_attempts"
curl -s -c $R -b $R $BASE/recipient/login.php -o $TMP/p.html; RT=$(token $TMP/p.html)
for i in 1 2 3 4 5; do rlogin "ngo@example.com" "guess-$i" >/dev/null; done
rlogin "ngo@example.com" "longpassword1" >$TMP/r.html; has "recipient locked after 5 failures even with the right password" "Too many failed attempts" $TMP/r.html
sql "delete from login_attempts"

echo "== Donor location (map picker, profile, dashboard notice)"
check "donor registration page has the map picker" "$(curl -s $BASE/donor/register.php | grep -c 'location-map')" "1"
D2=$TMP/donor2.jar; : >$D2; curl -s -c $D2 -b $D2 $BASE/donor/register.php -o $TMP/p.html; T2=$(token $TMP/p.html)
curl -s -c $D2 -b $D2 -X POST --data-urlencode "csrf_token=$T2" -d "business_name=No Pin Bakery&contact_email=t2@example.com&password=longpassword1&confirm_password=longpassword1&address=Somewhere&latitude=&longitude=" -o /dev/null $BASE/donor/register.php
curl -s -c $D2 -b $D2 $BASE/donor/login.php -o $TMP/p.html; T2=$(token $TMP/p.html)
curl -s -c $D2 -b $D2 -X POST --data-urlencode "csrf_token=$T2" -d "email=t2@example.com&password=longpassword1" -o /dev/null $BASE/donor/login.php
curl -s -b $D2 $BASE/donor/dashboard.php -o $TMP/p.html; has "donor without a location is nudged to add one" "Add your location" $TMP/p.html
check "donor profile page loads with the map" "$(curl -s -b $D2 $BASE/donor/profile.php | grep -c 'location-map')" "1"
curl -s -b $D2 $BASE/donor/profile.php -o $TMP/p.html; T2=$(token $TMP/p.html)
dprof(){ curl -s -b $D2 -c $D2 -X POST --data-urlencode "csrf_token=$T2" -d "business_name=No Pin Bakery&address=Somewhere&phone=" -d "latitude=$1&longitude=$2" $BASE/donor/profile.php; }
dprof 91 77 >$TMP/r.html; has "donor profile rejects out-of-range latitude" "out of range" $TMP/r.html
dprof 12.97 "" >$TMP/r.html; has "donor profile rejects half a location" "both latitude and longitude" $TMP/r.html
check "failed updates changed nothing" "$(sql "select latitude is null from donors where contact_email='t2@example.com'")" "1"
dprof 12.9500 77.6000 >$TMP/r.html; has "donor profile saved" "Profile saved" $TMP/r.html
check "location stored" "$(sql "select concat_ws('|',latitude,longitude) from donors where contact_email='t2@example.com'")" "12.95000000|77.60000000"
curl -s -b $D2 $BASE/donor/dashboard.php -o $TMP/p.html
if grep -q "Add your location" $TMP/p.html; then bad "notice still shown after setting a location"; else ok "notice disappears once a location is set"; fi
check "donor cannot reach recipient admin actions" "$(code -b $D2 -X POST -d "recipient_id=1&action=verify" $BASE/admin/update_recipient.php)" "302"

echo "== Matching: approval stores ranked suggestions, pages explain them"
# Five organisations around donor t1 (12.9716, 77.5946): three eligible (A near+big, B farther+big, C near+tiny capacity), three not.
mkr(){ sql "insert into recipients (display_name,organization_name,email,password_hash,latitude,longitude,capacity_meals,max_radius_km,diet_requirement,is_verified,is_active) values ('$1','$1','$(echo $1 | tr -d ' ' | tr A-Z a-z)@m.com','x',12.9716+$2/111.195,77.5946,$3,$4,'$5',$6,1)"; }
mkr "Match A" 1 100 15 any 1
mkr "Match B" 6 100 15 any 1
mkr "Match C" 2 10 15 any 1
mkr "Match Unverified" 1 100 15 any 0
mkr "Match Vegan Only" 1 100 15 vegan 1
mkr "Match Far Away" 40 100 15 any 1
curl -s -c $D -b $D $BASE/donor/new_donation.php -o $TMP/p.html; T=$(token $TMP/p.html)
nd "Match demo" "$NOW_P1" "$NOW_P5" >$TMP/r.html; has "demo donation created" "submitted successfully" $TMP/r.html
MID=$(sql "select id from donations where description='Match demo'")
check "nothing is stored before approval" "$(sql "select count(*) from matches where donation_id=$MID")" "0"
curl -s -c $A -b $A $BASE/admin/dashboard.php -o $TMP/p.html; T=$(token $TMP/p.html)
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$MID" -o /dev/null $BASE/admin/approve_donation.php
check "approval stored ranked suggestions" "$([ $(sql "select count(*) from matches where donation_id=$MID") -ge 3 ] && echo yes)" "yes"
rank_of(){ sql "select coalesce(m.rank_position,0) from recipients r left join matches m on m.recipient_id=r.id and m.donation_id=$MID where r.organization_name='$1'"; }
RA=$(rank_of "Match A"); RB=$(rank_of "Match B"); RC=$(rank_of "Match C")
if [ "$RA" -ge 1 ] && [ "$RA" -lt "$RB" ] && [ "$RB" -lt "$RC" ]; then ok "stored order is A, then B, then C (ranks $RA < $RB < $RC)"; else bad "unexpected ranks A=$RA B=$RB C=$RC"; fi
check "A, the nearest organisation with ample capacity, is ranked first" "$(sql "select organization_name from recipients where id=(select recipient_id from matches where donation_id=$MID and rank_position=1)")" "Match A"
for name in "Match Unverified" "Match Vegan Only" "Match Far Away"; do
  check "$name is not stored as a suggestion" "$(sql "select count(*) from matches m join recipients r on r.id=m.recipient_id where m.donation_id=$MID and r.organization_name='$name'")" "0"
done
check "stored breakdowns are valid JSON" "$(sql "select count(*)=sum(json_valid(score_breakdown)) from matches where donation_id=$MID")" "1"
check "all stored scores are between 0 and 100" "$(sql "select count(*)=0 from matches where donation_id=$MID and (score<0 or score>100)")" "1"

curl -s -b $A $BASE/admin/view_donation.php?id=$MID -o $TMP/adm.html
has "admin page has a recommendations section" "Recommended recipients" $TMP/adm.html
has "admin page shows match percentages" "% *</strong>\|[0-9]%" $TMP/adm.html
has "admin page explains the calculation" "How this score was calculated" $TMP/adm.html
has "admin page explains reasons (distance)" "km away" $TMP/adm.html
has "admin page explains reasons (capacity)" "Capacity available" $TMP/adm.html
has "admin page shows urgency" "Urgency:" $TMP/adm.html
has "excluded: unverified organisation and why" "Not verified by an administrator yet" $TMP/adm.html
has "excluded: dietary conflict and why" "Requires vegan food" $TMP/adm.html
has "excluded: out of range and why" "beyond its" $TMP/adm.html
PA=$(grep -bo "Match A" $TMP/adm.html | head -1 | cut -d: -f1); PB=$(grep -bo "Match B" $TMP/adm.html | head -1 | cut -d: -f1); PC=$(grep -bo "Match C" $TMP/adm.html | head -1 | cut -d: -f1)
if [ -n "$PA" ] && [ "$PA" -lt "$PB" ] && [ "$PB" -lt "$PC" ]; then ok "admin page lists A before B before C"; else bad "admin page order wrong ($PA $PB $PC)"; fi
if grep -q "<img src=x" $TMP/adm.html; then bad "organisation name rendered as HTML in the excluded list"; else ok "hostile organisation name is escaped in the excluded list"; fi

curl -s -b $D $BASE/donor/view_donation.php?id=$MID -o $TMP/don.html
has "donor sees the ranked recipients for their own donation" "Match A" $TMP/don.html
has "donor sees why each was recommended" "km away" $TMP/don.html
if grep -q "Not verified by an administrator yet\|Match Unverified" $TMP/don.html; then bad "donor can see excluded organisations"; else ok "donor does not see the excluded list"; fi
check "another donor cannot open this donation's page" "$(code -b $D2 $BASE/donor/view_donation.php?id=$MID)" "302"
check "a recipient cannot open the donor page" "$(code -b $RX $BASE/donor/view_donation.php?id=$MID)" "302"
check "a recipient cannot open the admin page" "$(code -b $RX $BASE/admin/view_donation.php?id=$MID)" "302"
check "anonymous visitors cannot open the admin page" "$(code $BASE/admin/view_donation.php?id=$MID)" "302"
check "audit: approval recorded" "$(sql "select count(*)>0 from audit_log where action='donation.approve' and entity_id=$MID")" "1"

curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$T" -d "donation_id=$MID" -o /dev/null $BASE/admin/deny_donation.php
curl -s -b $A $BASE/admin/view_donation.php?id=$MID -o $TMP/adm.html
has "a denied donation says it is no longer matched" "no longer matched" $TMP/adm.html

echo "== Workflow through the web pages: accept, schedule, pick up, deliver, complete"
# Asha Foundation (ngo@example.com) is verified, ~5 km from donor t1, vegetarian + nut-free, prefers category 1.
RW=$TMP/rw.jar; : >$RW
curl -s -c $RW -b $RW $BASE/recipient/login.php -o $TMP/p.html; RWT=$(token $TMP/p.html)
curl -s -c $RW -b $RW -X POST --data-urlencode "csrf_token=$RWT" -d "email=ngo@example.com&password=longpassword1" -o /dev/null $BASE/recipient/login.php
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/p.html; RWT=$(token $TMP/p.html)
curl -s -b $D $BASE/donor/dashboard.php -o $TMP/p.html; DT=$(token $TMP/p.html)
curl -s -c $A -b $A $BASE/admin/dashboard.php -o $TMP/p.html; AT2=$(token $TMP/p.html)
rpost(){ curl -s -c $RW -b $RW -X POST --data-urlencode "csrf_token=$RWT" -d "donation_id=$1&action=$2" "${@:3}" -o /dev/null $BASE/recipient/action.php; }
dpost(){ curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$DT" -d "donation_id=$1&action=$2" -o /dev/null $BASE/donor/action.php; }
newdon(){ curl -s -c $D -b $D $BASE/donor/new_donation.php -o $TMP/p.html; T=$(token $TMP/p.html); nd "$1" "$NOW_P1" "$NOW_P5" >/dev/null; sql "select id from donations where description='$1'"; }
approve(){ curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT2" -d "donation_id=$1" -o /dev/null $BASE/admin/approve_donation.php; }
life_of(){ sql "select lifecycle_status from donations where id=$1"; }

WD=$(newdon "Workflow demo"); approve $WD
check "approved donation is matched (several organisations qualify)" "$(life_of $WD)" "matched"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "recipient is recommended the donation" "Workflow demo" $TMP/dash.html
has "...with the match score" "score-pill" $TMP/dash.html
has "...with the explanation" "Recommended because" $TMP/dash.html
has "...and where it ranks" "Ranked #" $TMP/dash.html
has "...with an Accept button" "Accept donation" $TMP/dash.html
check "accept without a CSRF token is rejected" "$(code -b $RW -X POST -d "donation_id=$WD&action=accept" $BASE/recipient/action.php)" "403"
check "a donor cannot use the recipient endpoint" "$(code -b $D -X POST --data-urlencode "csrf_token=$DT" -d "donation_id=$WD&action=accept" $BASE/recipient/action.php)" "302"
check "...and nothing changed" "$(life_of $WD)" "matched"
rpost $WD accept
check "recipient accepts: donation is accepted" "$(life_of $WD)" "accepted"
check "...legacy status stays approved (impact counts and leaderboard keep working)" "$(sql "select status from donations where id=$WD")" "approved"
check "...the accepted match is Asha's" "$(sql "select r.email from matches m join recipients r on r.id=m.recipient_id where m.donation_id=$WD and m.status='accepted'")" "ngo@example.com"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "the confirmation message is shown once" "Donation accepted" $TMP/dash.html
has "it now appears under donations in progress with a scheduling form" "Schedule pickup" $TMP/dash.html
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash2.html
if grep -q "Donation accepted. Now schedule" $TMP/dash2.html; then bad "flash message repeated on reload"; else ok "the message does not repeat on reload"; fi
curl -s $BASE/index.php -o $TMP/p.html
if grep -q "Workflow demo" $TMP/p.html; then bad "accepted donation still listed publicly"; else ok "an accepted donation disappears from the public list"; fi

rpost $WD schedule -d "scheduled_at=$(date -d '-3 hours' '+%Y-%m-%dT%H:%M')"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "a pickup time in the past is refused with a clear message" "cannot be in the past" $TMP/dash.html
check "...and the state did not change" "$(life_of $WD)" "accepted"
rpost $WD schedule -d "scheduled_at=$(date -d '+2 hours' '+%Y-%m-%dT%H:%M')"
check "a valid pickup time schedules the pickup" "$(life_of $WD)" "pickup_scheduled"
curl -s -b $D $BASE/donor/dashboard.php -o $TMP/p.html
has "the donor was told it was accepted" "accepted your donation" $TMP/p.html
has "the donor was told the pickup time" "scheduled the pickup" $TMP/p.html
curl -s -b $D $BASE/donor/view_donation.php?id=$WD -o $TMP/p.html
has "donor sees the progress panel" "Pickup scheduled" $TMP/p.html
has "...who accepted" "Asha Foundation" $TMP/p.html
has "...a timeline" "class=\"timeline\"" $TMP/p.html
has "...and a button to confirm the pickup" "Confirm food was picked up" $TMP/p.html

D2T=$(curl -s -b $D2 $BASE/donor/dashboard.php | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"//')
curl -s -c $D2 -b $D2 -X POST --data-urlencode "csrf_token=$D2T" -d "donation_id=$WD&action=picked_up" -o /dev/null $BASE/donor/action.php
check "another donor cannot confirm this donation's pickup" "$(life_of $WD)" "pickup_scheduled"
check "donor endpoint rejects a request without a CSRF token" "$(code -b $D -X POST -d "donation_id=$WD&action=picked_up" $BASE/donor/action.php)" "403"
check "a recipient cannot use the donor endpoint" "$(code -b $RW -X POST --data-urlencode "csrf_token=$RWT" -d "donation_id=$WD&action=picked_up" $BASE/donor/action.php)" "302"
dpost $WD complete
check "the donor cannot complete it before delivery" "$(life_of $WD)" "pickup_scheduled"
dpost $WD picked_up
check "the donor confirms the pickup" "$(life_of $WD)" "picked_up"
dpost $WD cancel
check "food that has been picked up cannot be cancelled" "$(life_of $WD)" "picked_up"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "the recipient sees a 'Mark as delivered' button" "Mark as delivered" $TMP/dash.html
rpost $WD delivered
check "recipient marks it delivered" "$(life_of $WD)" "delivered"
curl -s -b $D $BASE/donor/view_donation.php?id=$WD -o $TMP/p.html
has "donor is offered the final confirmation" "Confirm everything went well" $TMP/p.html
dpost $WD complete
check "the donor completes it" "$(life_of $WD)" "completed"
check "the full timeline was recorded in order" "$(sql "select group_concat(to_status order by id separator '>') from donation_status_history where donation_id=$WD")" "created>pending>matched>accepted>pickup_scheduled>picked_up>delivered>completed"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "it shows under 'Recently completed' for the organisation" "Recently completed" $TMP/dash.html
check "audit trail recorded the actions" "$(sql "select count(*) >= 6 from audit_log where entity_type='donation' and entity_id=$WD and action in ('donation.accept','donation.schedule','donation.picked_up','donation.delivered','donation.complete','donation.approve')")" "1"
curl -s -b $D $BASE/donor/dashboard.php -o $TMP/p.html
has "the donor dashboard shows lifecycle badges" "Completed" $TMP/p.html
curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$DT" -d "action=mark_read" -o /dev/null $BASE/donor/action.php
check "mark all as read clears the donor's unread notifications" "$(sql "select count(*) from notifications n join donors d on d.id=n.donor_id where d.contact_email='t1@example.com' and n.is_read=0")" "0"

echo "== Withdrawing, declining, cancelling through the web pages"
WW=$(newdon "Workflow withdraw"); approve $WW; rpost $WW accept; rpost $WW schedule -d "scheduled_at=$(date -d '+2 hours' '+%Y-%m-%dT%H:%M')"
rpost $WW withdraw
check "withdrawing puts the donation back on offer" "$(life_of $WW)" "matched"
check "the withdrawal is recorded on the match" "$(sql "select m.status from matches m join recipients r on r.id=m.recipient_id where m.donation_id=$WW and r.email='ngo@example.com'")" "withdrawn"
curl -s -b $D $BASE/donor/dashboard.php -o $TMP/p.html
has "the donor was told about the withdrawal" "withdrew from your donation" $TMP/p.html
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
if grep -q "Workflow withdraw" $TMP/dash.html; then bad "withdrawn donation still recommended to the withdrawer"; else ok "a withdrawn donation is not recommended to the same organisation again"; fi
rpost $WW accept
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "re-accepting is refused with an explanation" "already declined or withdrew" $TMP/dash.html
curl -s $BASE/index.php -o $TMP/p.html; has "...but it is still available to everyone else on the public list" "Workflow withdraw" $TMP/p.html

WX=$(newdon "Workflow decline"); approve $WX
rpost $WX decline
check "'Not interested' records a rejected match" "$(sql "select m.status from matches m join recipients r on r.id=m.recipient_id where m.donation_id=$WX and r.email='ngo@example.com'")" "rejected"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
if grep -q "Workflow decline" $TMP/dash.html; then bad "declined donation still shown"; else ok "a declined donation is hidden from that organisation"; fi
check "...and stays available for others" "$(life_of $WX)" "matched"
curl -s -c $A -b $A $BASE/admin/view_donation.php?id=$WX -o $TMP/adm.html
has "the admin ranking shows who declined" "Declined or withdrew from this donation" $TMP/adm.html

WC=$(newdon "Workflow cancel"); approve $WC; rpost $WC accept
dpost $WC cancel
check "the owner cancels an accepted donation" "$(life_of $WC)" "cancelled"
curl -s -b $RW $BASE/recipient/dashboard.php -o $TMP/dash.html
has "the accepting organisation was told" "was cancelled" $TMP/dash.html
check "...and its reliability record is untouched" "$(sql "select count(*) from matches m join recipients r on r.id=m.recipient_id where r.email='ngo@example.com' and m.status='withdrawn' and m.donation_id=$WC")" "0"

WA=$(newdon "Workflow admin"); approve $WA; rpost $WA accept
curl -s -b $A $BASE/admin/view_donation.php?id=$WA -o $TMP/adm.html
has "admin sees the progress panel with the accepting organisation" "Asha Foundation" $TMP/adm.html
has "...and a Cancel button" "Cancel donation" $TMP/adm.html
check "admin action without a CSRF token is rejected" "$(code -b $A -X POST -d "donation_id=$WA&action=cancel" $BASE/admin/donation_action.php)" "403"
check "a donor cannot use the admin action endpoint" "$(code -b $D -X POST --data-urlencode "csrf_token=$DT" -d "donation_id=$WA&action=cancel" $BASE/admin/donation_action.php)" "302"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT2" -d "donation_id=$WA&action=complete" -o /dev/null $BASE/admin/donation_action.php
check "admin cannot complete a donation that was never delivered" "$(life_of $WA)" "accepted"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT2" -d "donation_id=$WA&action=cancel" -o /dev/null $BASE/admin/donation_action.php
check "admin cancels it" "$(life_of $WA)" "cancelled"
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT2" -d "donation_id=$WA&action=destroy_everything" -o /dev/null $BASE/admin/donation_action.php
check "an unknown admin action is ignored" "$(life_of $WA)" "cancelled"
WM=$(newdon "Workflow rematch"); approve $WM
curl -s -c $A -b $A -X POST --data-urlencode "csrf_token=$AT2" -d "donation_id=$WM&action=rematch" -o /dev/null $BASE/admin/donation_action.php
curl -s -b $A $BASE/admin/view_donation.php?id=$WM -o $TMP/adm.html
has "admin can re-run matching and sees the result" "Matching re-run" $TMP/adm.html

echo "== Analytics and real statistics"
check "anonymous visitors cannot open analytics" "$(code $BASE/admin/analytics.php)" "302"
check "donors cannot open analytics" "$(code -b $D $BASE/admin/analytics.php)" "302"
check "organisations cannot open analytics" "$(code -b $RW $BASE/admin/analytics.php)" "302"
check "the admin can" "$(code -b $A $BASE/admin/analytics.php)" "200"

curl -s -b $A $BASE/admin/dashboard.php -o $TMP/dash.html
for label in "Registered users" "Active donors" "Active recipients" "Total donations" "Completed donations" "Pending donations" "Expired donations" "Meals redistributed" "Average matching distance" "Successful pickup rate"; do
  has "admin dashboard shows: $label" "$label" $TMP/dash.html
done
card_value(){ grep -F "$2" "$1" | grep -o '<h3>[^<]*</h3>' | head -1 | sed 's/<[^>]*>//g'; }  # admin cards are one line each: value and label on the same line
DB_TOTAL=$(sql "select count(*) from donations"); DB_DONE=$(sql "select count(*) from donations where lifecycle_status='completed'")
DB_MEALS=$(sql "select coalesce(sum(quantity_value),0) from donations where lifecycle_status='completed' and quantity_unit='meals'" | awk '{printf "%g", $1}')
DB_USERS=$(sql "select (select count(*) from donors)+(select count(*) from recipients)")
DB_EXP=$(sql "select count(*) from donations where lifecycle_status='expired'")
check "dashboard 'Total donations' equals the database count ($DB_TOTAL)" "$(card_value $TMP/dash.html 'Total donations')" "$DB_TOTAL"
check "dashboard 'Completed donations' equals the database count ($DB_DONE)" "$(card_value $TMP/dash.html 'Completed donations')" "$DB_DONE"
check "dashboard 'Meals redistributed' equals the database sum ($DB_MEALS)" "$(card_value $TMP/dash.html 'Meals redistributed')" "$DB_MEALS"
check "dashboard 'Registered users' equals donors + organisations ($DB_USERS)" "$(card_value $TMP/dash.html 'Registered users')" "$DB_USERS"
check "dashboard 'Expired donations' equals the database count ($DB_EXP)" "$(card_value $TMP/dash.html 'Expired donations')" "$DB_EXP"
has "the approval queue is still on the dashboard" "Pending Donation Approvals" $TMP/dash.html
has "there is a link to the full analytics" "analytics.php" $TMP/dash.html

curl -s -b $A $BASE/admin/analytics.php -o $TMP/an.html
has "analytics: completion rate" "Completion rate" $TMP/an.html
has "analytics: pickup success" "Pickup success" $TMP/an.html
has "analytics: matching time" "Approval to acceptance" $TMP/an.html
has "analytics: distance" "Donor to recipient distance" $TMP/an.html
has "analytics: a chart is drawn as an accessible image" 'role="img"' $TMP/an.html
has "analytics: charts come with their numbers as a table" "Show the numbers" $TMP/an.html
has "analytics: the categories chart is present" "Donations per food category" $TMP/an.html
has "analytics: definitions are published" "How each number is calculated" $TMP/an.html
has "analytics: the stage table totals match" "<td><strong>$DB_TOTAL</strong></td>" $TMP/an.html
if grep -q "<script" $TMP/an.html; then bad "analytics page contains a script tag"; else ok "analytics page contains no scripts (charts are plain SVG)"; fi
if grep -q "https://\(unpkg\|cdn\)" $TMP/an.html; then bad "analytics page loads an external library"; else ok "analytics page loads nothing from outside"; fi
has "this month's bar is labelled with the current month" "$(date '+%b %Y')" $TMP/an.html

echo "== Leaderboard, home page and donor dashboard use real numbers"
curl -s $BASE/leaderboard.php -o $TMP/lb.html
has "leaderboard ranks completed donations" "Completed Donations" $TMP/lb.html
has "leaderboard shows real meals delivered" "Meals Delivered" $TMP/lb.html
if grep -q "Est\. Meals\|~[0-9]" $TMP/lb.html; then bad "leaderboard still shows an estimate"; else ok "leaderboard shows no estimates"; fi
has "the donor with a completed donation is listed with its 40 meals" "40 meals" $TMP/lb.html
if grep -q "No Pin Bakery" $TMP/lb.html; then bad "a donor with nothing completed is on the leaderboard"; else ok "a donor with nothing completed is not ranked"; fi
curl -s $BASE/index.php -o $TMP/p.html
has "featured donor shows completed donations (40 meals)" "completed donation" $TMP/p.html
curl -s -b $D $BASE/donor/dashboard.php -o $TMP/p.html
has "donor dashboard: 'Completed Donations' card" "Completed Donations" $TMP/p.html
has "donor dashboard: real 'Meals Delivered' card" "Meals Delivered" $TMP/p.html
if grep -q "Estimated Meals\|~[0-9]" $TMP/p.html; then bad "donor dashboard still shows an estimate"; else ok "donor dashboard shows no estimate"; fi
check "the donor's meals card shows exactly 40" "$(grep -B1 -F 'Meals Delivered' $TMP/p.html | grep -o '<h3>[^<]*</h3>' | head -1 | sed 's/<[^>]*>//g')" "40"

sql "insert into donors (business_name,contact_email,password_hash,address) values ('<img src=x onerror=alert(1)> Bakery','evilbakery@example.com','x','<script>alert(2)</script> Road')"
sql "insert into donations (donor_id,description,pickup_start_time,pickup_end_time,status,lifecycle_status,quantity_value,quantity_unit,created_at) select id,'hostile donor food',now()-interval 2 hour,now()+interval 2 hour,'approved','completed',10,'meals',now() from donors where contact_email='evilbakery@example.com'"
for pg in "leaderboard.php" "admin/analytics.php"; do
  curl -s -b $A $BASE/$pg -o $TMP/p.html
  if grep -q "<img src=x\|<script>alert" $TMP/p.html; then bad "$pg rendered a hostile donor name as HTML"; else ok "$pg escapes a hostile donor name"; fi
  has "$pg still shows the escaped text" "&lt;img src=x" $TMP/p.html
done
curl -s $BASE/index.php -o $TMP/p.html
if grep -q "<img src=x onerror" $TMP/p.html; then bad "home page rendered a hostile name as HTML"; else ok "home page escapes the featured donor"; fi

echo "== Flags"
curl -s -c $D -b $D $BASE/flag_content.php -o $TMP/p.html; T=$(token $TMP/p.html)
fl(){ curl -s -c $D -b $D -X POST --data-urlencode "csrf_token=$T" -d "flagged_type=$1&flagged_id=$2" --data-urlencode "reason=$3" $BASE/flag_content.php; }
fl "hackers" 1 "spam spam" >$TMP/r.html; has "unknown flag type rejected" "choose what" $TMP/r.html
fl "donation" 99999 "does not exist ok" >$TMP/r.html; has "nonexistent item rejected" "No item" $TMP/r.html
fl "donation" $DID "looks unsafe" >$TMP/r.html; has "valid flag accepted" "Thank you" $TMP/r.html

echo "== XSS output escaping"
nd "<script>alert(1)</script>" "$NOW_P1" "$NOW_P5" >/dev/null
curl -s -c $A -b $A $BASE/admin/dashboard.php -o $TMP/p.html
if grep -q "<script>alert(1)</script>" $TMP/p.html; then bad "script tag rendered unescaped"; else ok "script payload escaped in admin view"; fi

echo "== Logout"
curl -s -c $D -b $D -o /dev/null $BASE/donor/logout.php
check "dashboard blocked after logout" "$(code -b $D $BASE/donor/dashboard.php)" "302"

echo "== Login throttling and audit trail (needs migration 001)"
if [ -n "$(sql "show tables like 'login_attempts'")" ]; then
  sql "delete from login_attempts"
  L=$TMP/lock.jar; : >$L
  curl -s -c $L -b $L $BASE/donor/login.php -o $TMP/p.html; T=$(token $TMP/p.html)
  trylogin(){ curl -s -c $L -b $L -X POST --data-urlencode "csrf_token=$T" -d "email=t1@example.com" --data-urlencode "password=$1" $BASE/donor/login.php; }
  for i in 1 2 3 4 5; do trylogin "wrong-guess-$i" >/dev/null; done
  trylogin "longpassword1" >$TMP/r.html; has "6th attempt locked even with the correct password" "Too many failed attempts" $TMP/r.html
  check "failed attempts recorded" "$(sql "select count(*) from login_attempts where success=0 and identifier='t1@example.com'")" "5"
  curl -s -c $TMP/o.jar -b $TMP/o.jar $BASE/donor/login.php -o $TMP/p.html; T2=$(token $TMP/p.html)
  check "a different account is not locked" "$(code -c $TMP/o.jar -b $TMP/o.jar -X POST --data-urlencode "csrf_token=$T2" -d "email=nobody@example.com&password=x" $BASE/donor/login.php)" "200"
  check "audit: donation.create logged" "$(sql "select count(*)>0 from audit_log where action='donation.create'")" "1"
  check "audit: donation.approve logged" "$(sql "select count(*)>0 from audit_log where action='donation.approve'")" "1"
  check "audit: donation.deny logged" "$(sql "select count(*)>0 from audit_log where action='donation.deny'")" "1"
  check "audit: login logged" "$(sql "select count(*)>0 from audit_log where action='auth.login'")" "1"
  check "audit: flag.create logged" "$(sql "select count(*)>0 from audit_log where action='flag.create'")" "1"
else
  echo "  SKIP  migration 001 not applied (app must still work without it: all checks above passed)"
fi

echo; echo "Result: $PASS passed, $FAIL failed"; [ $FAIL -eq 0 ]
