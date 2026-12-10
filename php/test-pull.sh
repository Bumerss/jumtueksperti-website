#!/usr/bin/env bash
# Test suite for php/pull.php (stage 4). Needs php + curl. Starts php -S on 127.0.0.1:8093 with a temp inbox; the requests are
# made through the real pieteikums.php (create, upload, finalize). Prints only FAIL lines and a final "N passed, M failed".
#   bash test-pull.sh [path/to/lookup.db]     (VZD checks run only when the db exists; default ~/vzd/vzd-data/lookup.db)
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
DB=${1:-$HOME/vzd/vzd-data/lookup.db}
T=$(mktemp -d)
INBOX=$T/inbox
CFG=$T/config.php
PORT=8093
BASE=http://127.0.0.1:$PORT
P=0
F=0
PIDS=""
trap 'kill $PIDS 2>/dev/null; rm -rf "$T"' EXIT
KEY=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
KH=$(printf %s "$KEY" | sha256sum | cut -d' ' -f1)

cat > "$CFG" <<EOF
<?php
return array_replace([
 'inbox' => '$INBOX', 'hmac_key' => 'testtesttesttesttesttest', 'mail_mode' => 'log',
 'mail_from' => 'info@example.test', 'info_email' => 'expert@example.test',
 'smtp' => ['host' => '127.0.0.1', 'port' => 1, 'secure' => '', 'user' => 'u', 'pass' => 'p'], 'smtp_timeout' => 2,
 'turnstile_secret' => '', 'origins' => ['$BASE'], 'rate_ip' => 1000, 'rate_email' => 1000, 'rate_ip_unverified' => 1000,
 'disk_reserve' => 1048576, 'sweep_interval' => 0, 'notify_retry_after' => 0,
 'key_sha256' => '$KH', 'lookup_db' => '$DB', 'pull_401_limit' => 3,
], json_decode((string)@file_get_contents('$T/over.json'), true) ?: []);
EOF
over() { printf '%s' "${1:-{\}}" > "$T/over.json"; }
over
export JEB_CONFIG=$CFG PHP_CLI_SERVER_WORKERS=8
php -d display_errors=0 -d log_errors=1 -d error_log="$T/php-error.log" -d max_file_uploads=20 -d post_max_size=30M -d upload_max_filesize=12M -S 127.0.0.1:$PORT -t "$HERE" >/dev/null 2>&1 & PIDS="$PIDS $!"
for i in $(seq 1 50); do curl -s -o /dev/null "$BASE/" && break; sleep 0.1; done

# ---------- helpers
eq() { if [ "$2" = "$3" ]; then P=$((P+1)); else F=$((F+1)); echo "FAIL: $1 (expected '$2', got '$3')"; fi; }
has() { if grep -qF -- "$2" <<<"$3"; then P=$((P+1)); else F=$((F+1)); echo "FAIL: $1 (missing '$2')"; fi; }
hasnt() { if grep -qF -- "$2" <<<"$3"; then F=$((F+1)); echo "FAIL: $1 (found '$2')"; else P=$((P+1)); fi; }
jv() { php -r '$j=json_decode($argv[1],true);foreach(explode(".",$argv[2]) as $k){$j=is_array($j)?($j[$k]??null):null;} echo is_bool($j)?($j?"true":"false"):(string)$j;' "$1" "$2"; }
jl() { php -r '$j=json_decode($argv[1],true);echo $j["lines"][$argv[2]][$argv[3]]??"";' "$1" "$2" "$3"; }   # lines."1.6".value
newkey() { head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n'; }
# edit request.json directly (test only): php code with $r in scope
edit() { php -r '$f=$argv[1]."/requests/".$argv[2]."/request.json";$r=json_decode(file_get_contents($f),true);eval($argv[3]);file_put_contents($f,json_encode($r));' "$INBOX" "$1" "$2"; }
reqcount() { ls -A "$INBOX/requests" 2>/dev/null | grep -cE '^[A-F0-9]{10}$'; }
reset() { cat "$INBOX"/log/* >> "$T/alllogs" 2>/dev/null; rm -rf "$INBOX"; over; }
# pull.php call: sets R_CODE, R_BODY
pull() { local out; out=$(curl -s -m 60 -w '\n%{http_code}' -H "X-Intake-Key: ${USEKEY:-$KEY}" "$@"); R_CODE=${out##*$'\n'}; R_BODY=${out%$'\n'*}; }
PU=$BASE/pull.php
W="-F when=flex -F waiver=1"   # stage 7A: new-format requests (object variant needs "when")
JS() { curl -s -m 60 -H 'Accept: application/json' -H "Origin: $BASE" "$@" "$BASE/pieteikums.php"; }
# make a received request through pieteikums.php: mkreq <service> <urgency> <type> [extra form args...]; prints ID; files 01.jpg + 02.pdf
mkreq() {
  local svc=$1 urg=$2 typ=$3; shift 3
  local r id tok
  r=$(JS -F action=create $W -F key="$(newkey)" --form-string name="Anna Berzina" -F email=anna.berzina@example.com -F phone=+37120000000 \
      --form-string service="$svc" --form-string urgency="$urg" --form-string buildingType="$typ" --form-string location="Riga, Testa iela 1" \
      --form-string description="Tek jumts" "$@")
  id=$(jv "$r" id); tok=$(jv "$r" token)
  JS -H "X-Upload-Token: $tok" -F action=upload -F id="$id" -F n=1 -F "file=@$JPG" >/dev/null
  JS -H "X-Upload-Token: $tok" -F action=upload -F id="$id" -F n=2 -F "file=@$PDF" >/dev/null
  JS -H "X-Upload-Token: $tok" -F action=finalize -F id="$id" >/dev/null
  echo "$id"
}
# old-format request (before 7A): same as mkreq, then written straight into request.json without when/waiver/tier
mkold() { local id; id=$(mkreq "$@"); edit "$id" 'unset($r["fields"]["when"],$r["fields"]["waiver"],$r["fields"]["priceTableVersion"],$r["tier"]);'; echo "$id"; }
manifest() { php -r '$j=json_decode($argv[1],true);echo json_encode(array_map(fn($f)=>["n"=>$f["n"],"sha256"=>$f["sha256"]],$j["files"]));' "$1"; }
del() { local id=$1; shift; pull -X POST -H 'Content-Type: application/json' "$@" "$PU?delete=$id"; }

JPG=$T/a.jpg; PDF=$T/c.pdf
printf '\xff\xd8\xff\xe0JFIF' > "$JPG"; head -c 20000 /dev/urandom >> "$JPG"
printf '%%PDF-1.4\n' > "$PDF"; head -c 5000 /dev/urandom >> "$PDF"
LV_SVC="Noplūdes un mitrums"; LV_URG="Steidzami — aktīva noplūde vai bojājums"; LV_TYPE="Privātmāja"

# ---------- 1. auth
reset
curl -s -o /dev/null -w '%{http_code}' "$PU?list" > "$T/c"; eq "no key -> 401" 401 "$(cat "$T/c")"
USEKEY=wrong pull "$PU?list"; eq "wrong key -> 401" 401 "$R_CODE"
pull "$PU?list"; eq "valid key -> 200" 200 "$R_CODE"
USEKEY=wrong pull "$PU?list"; eq "401 #3" 401 "$R_CODE"
USEKEY=wrong pull "$PU?list"; eq "401 rate limit -> 429" 429 "$R_CODE"
pull "$PU?list"; eq "valid key bypasses the limit" 200 "$R_CODE"
rm -rf "$INBOX/rate"
over '{"key_sha256":""}'; pull "$PU?list"; eq "config without key -> 500" 500 "$R_CODE"; over
over '{"allowed_ips":["10.9.9.9"]}'; pull "$PU?list"; eq "address not allowed -> 403" 403 "$R_CODE"; over
curl -s -D "$T/h" -o /dev/null -H "X-Intake-Key: $KEY" -H 'Accept-Encoding: gzip' "$PU?list"
H=$(tr -d '\r' < "$T/h" | tr 'A-Z' 'a-z')
has "no-store" "no-store" "$H"; has "no-cache" "no-cache" "$H"; has "nosniff" "x-content-type-options: nosniff" "$H"; hasnt "no gzip" "content-encoding" "$H"
pull -X PUT "$PU?list"; eq "bad method -> 405" 405 "$R_CODE"
pull "$PU?delete=AAAAAAAAAA"; eq "GET delete refused" 405 "$R_CODE"
pull "$PU?id=../config"; eq "bad id -> 400" 400 "$R_CODE"
pull "$PU?id=abcdef0123"; eq "lowercase id -> 400" 400 "$R_CODE"
pull "$PU?id=ABCDEF0123"; eq "unknown id -> 404" 404 "$R_CODE"
pull "$PU"; eq "no action -> 400" 400 "$R_CODE"

# ---------- 2. list: status filter, ISO, order, sweep, .del- cleanup
reset
A=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE")
KU=$(newkey); R=$(JS -F action=create $W -F key="$KU" --form-string name="Uploader" -F phone=+37120000001); U=$(jv "$R" id)   # stays uploading
sleep 1; B=$(mkreq "Konsultācija" "Plānoju, nav steidzami" "Cita")
pull "$PU?list"; eq "list 200" 200 "$R_CODE"
eq "list: received only, oldest first" "$A,$B" "$(php -r 'echo implode(",",array_column(json_decode($argv[1],true)["items"],"id"));' "$R_BODY")"
has "received is ISO" "T" "$(jv "$R_BODY" items.0.received)"
eq "received ISO format" 1 "$(jv "$R_BODY" items.0.received | grep -cE '^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9:]{8}Z$')"
hasnt "list has no uploading id" "$U" "$R_BODY"
edit "$U" '$r["updated"]=time()-7200;'
mkdir -p "$INBOX/requests/.del-ABCDEF0123/files"; touch "$INBOX/requests/.del-ABCDEF0123/files/x"
pull "$PU?list"
has "sweep on list: abandoned upload now listed" "$U" "$R_BODY"
eq "abandoned upload -> received" received "$(jv "$(cat "$INBOX/requests/$U/request.json")" status)"
has "expired upload stamped received_at" "$(date +%Y)" "$(date -u -d @$(jv "$(cat "$INBOX/requests/$U/request.json")" received_at) +%Y)"
eq "stale .del- folder removed" no "$([ -e "$INBOX/requests/.del-ABCDEF0123" ] && echo yes || echo no)"
pull "$PU?id=$U"; eq "incomplete flag" true "$(jv "$R_BODY" incomplete)"
# max 50
reset
for i in $(seq 1 3); do mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" >/dev/null; done
pull "$PU?list"; eq "3 items" 3 "$(php -r 'echo count(json_decode($argv[1],true)["items"]);' "$R_BODY")"

# ---------- 3. get: mapping, manifest, fields, size
reset
A=$(mkold "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064003 -F addressCad=01001210064 -F vzdConfirmed=0 -F clientYear=1999)
pull "$PU?id=$A"; eq "get 200" 200 "$R_CODE"; GA=$R_BODY
eq "id" "$A" "$(jv "$GA" id)"
eq "service LV -> tek" tek "$(jv "$GA" service)"; eq "urgency LV -> now" now "$(jv "$GA" urgency)"; eq "type LV" privatmaja "$(jv "$GA" buildingType)"
eq "message = description" "Tek jumts" "$(jv "$GA" message)"; eq "photos = file count" 2 "$(jv "$GA" photos)"
eq "location" "Riga, Testa iela 1" "$(jv "$GA" location)"; eq "contact name" "Anna Berzina" "$(jv "$GA" contact.name)"
eq "buildingCad" 01001210064003 "$(jv "$GA" buildingCad)"; eq "vzdConfirmed" 0 "$(jv "$GA" vzdConfirmed)"; eq "clientYear" 1999 "$(jv "$GA" clientYear)"
eq "no mappingFallback" "" "$(jv "$GA" mappingFallback)"
eq "raw fields kept" "$LV_SVC" "$(jv "$GA" fields.service)"
eq "files[0].n" 1 "$(jv "$GA" files.0.n)"; eq "files[0].name" 01.jpg "$(jv "$GA" files.0.name)"; eq "files[0].sha256" "$(sha256sum "$JPG" | cut -d' ' -f1)" "$(jv "$GA" files.0.sha256)"
eq "files[1].name" 02.pdf "$(jv "$GA" files.1.name)"; eq "files[0].size" "$(stat -c %s "$JPG")" "$(jv "$GA" files.0.size)"
eq "get <= 64 KB" 1 "$([ ${#R_BODY} -le 65536 ] && echo 1 || echo 0)"
eq "no role (1.9) / renovation (1.14)" "" "$(jl "$GA" 1.9 value)$(jl "$GA" 1.14 value)"
if [ -f "$DB" ]; then
  eq "vzd ok" ok "$(jv "$GA" vzd)"; eq "1.6 cadastre" 01001210064003 "$(jl "$GA" 1.6 value)"
  eq "1.12 client year wins" Klients "$(jl "$GA" 1.12 source)"; eq "1.12 value" 1999 "$(jl "$GA" 1.12 value)"
  eq "1.1 automatic" "Automātiski" "$(jl "$GA" 1.1 source)"
  C=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064003); pull "$PU?id=$C"
  eq "1.12 from VZD" 2005 "$(jl "$R_BODY" 1.12 value)"; eq "1.12 source auto" "Automātiski" "$(jl "$R_BODY" 1.12 source)"
  over '{"lookup_db":"/nav/tada.db"}'; pull "$PU?id=$C"; eq "db missing still served" 200 "$R_CODE"; eq "db missing -> nav pieejams" "nav pieejams" "$(jv "$R_BODY" vzd)"; over
  pull "$PU?building=01001210064003"; eq "building 200" 200 "$R_CODE"; eq "building vzd ok" ok "$(jv "$R_BODY" vzd)"
  eq "building 1.12" 2005 "$(jl "$R_BODY" 1.12 value)"; eq "building 1.1 auto" "Automātiski" "$(jl "$R_BODY" 1.1 source)"; hasnt "building no request fields" '"contact"' "$R_BODY"
  pull "$PU?building=01001210064999"; eq "unknown building" "nav atrasts" "$(jv "$R_BODY" vzd)"
fi
pull "$PU?building=0100121006"; eq "building bad code -> 400" 400 "$R_CODE"
USEKEY=wrong pull "$PU?building=01001210064003"; eq "building wrong key -> 401" 401 "$R_CODE"
# coordinates (stage 6): tiny fixture DBs. NEW has addresses.lat/lon; OLD is a pre-stage-6 DB (no such columns) that must still give lines.
php -r '$d=new SQLite3($argv[1]);$d->exec("CREATE TABLE addresses(id INTEGER PRIMARY KEY,obj_cad TEXT,obj_type TEXT,full TEXT,post TEXT,arcode INTEGER,lat REAL,lon REAL);
 INSERT INTO addresses VALUES(1,\"01001210064003\",\"B\",\"x\",NULL,1,56.95,24.1),(2,\"01001210064\",\"P\",\"x\",NULL,2,56.9,24.2),(3,\"01001210064\",\"P\",\"x\",NULL,3,57.1,24.3),(4,\"02002220075\",\"P\",\"y\",NULL,4,NULL,NULL)");' "$T/new.db"
php -r '$d=new SQLite3($argv[1]);$d->exec("CREATE TABLE addresses(id INTEGER PRIMARY KEY,obj_cad TEXT,obj_type TEXT,full TEXT,post TEXT);
 CREATE TABLE buildings(cad TEXT PRIMARY KEY,use_id TEXT,use_name TEXT,constr_area REAL,area REAL,floors TEXT,under TEXT,exploit_year TEXT,deprec TEXT,survey_date TEXT,roof_mat TEXT,roof_year TEXT);
 CREATE TABLE prop_bld(pro_cad TEXT,bld_cad TEXT,folio TEXT);CREATE TABLE prop_parcel(pro_cad TEXT,parcel_cad TEXT);CREATE TABLE parcels(cad TEXT PRIMARY KEY,area REAL);CREATE TABLE owners(obj_cad TEXT,person TEXT);
 INSERT INTO addresses VALUES(1,\"01001210064003\",\"B\",\"x\",NULL);INSERT INTO buildings VALUES(\"01001210064003\",\"1122\",\"Viendzivokļu māja\",50,80,\"2\",\"0\",\"2005\",NULL,\"2020-01-01\",NULL,NULL)");' "$T/old.db"
inbox_box() { php -r '$a=(float)$argv[1];$o=(float)$argv[2];echo ($a>=55.6&&$a<=58.1&&$o>=20.9&&$o<=28.3)?"in":"out";' "$1" "$2"; }
over "{\"lookup_db\":\"$T/new.db\"}"
CA=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064003 -F addressCad=01001210064003); pull "$PU?id=$CA"
eq "coords: 14-digit addressCad lat" 56.950000 "$(jv "$R_BODY" lat)"; eq "coords: lon string 6 dp" 24.100000 "$(jv "$R_BODY" lon)"
eq "coords: inside box" in "$(inbox_box "$(jv "$R_BODY" lat)" "$(jv "$R_BODY" lon)")"; has "coords are JSON strings" '"lat":"56.950000"' "$R_BODY"
CB=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F addressCad=01001210064); pull "$PU?id=$CB"
eq "coords: parcel addressCad, no buildingCad (Nezinu) -> first id" "56.900000 24.200000" "$(jv "$R_BODY" lat) $(jv "$R_BODY" lon)"; eq "coords: no cadastre lines, no vzd" "nav kadastra" "$(jv "$R_BODY" vzd)"
CC=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064); pull "$PU?id=$CC"
eq "coords: 11-digit buildingCad only -> parcel" "56.900000" "$(jv "$R_BODY" lat)"
CD=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064003); pull "$PU?id=$CD"
eq "coords: 14-digit buildingCad only" "56.950000" "$(jv "$R_BODY" lat)"
CE=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F addressCad=02002220075); pull "$PU?id=$CE"
eq "coords: row without coords -> none" "" "$(jv "$R_BODY" lat)$(jv "$R_BODY" lon)"
CF=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE"); pull "$PU?id=$CF"
eq "coords: typed address (no cads) -> none" "" "$(jv "$R_BODY" lat)$(jv "$R_BODY" lon)"
over "{\"lookup_db\":\"$T/old.db\"}"
CG=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" -F buildingCad=01001210064003 -F addressCad=01001210064003); pull "$PU?id=$CG"
eq "old DB: served" 200 "$R_CODE"; eq "old DB: vzd ok" ok "$(jv "$R_BODY" vzd)"; eq "old DB: line 1.1 present" "Automātiski" "$(jl "$R_BODY" 1.1 source)"
eq "old DB: line 1.6 present" 01001210064003 "$(jl "$R_BODY" 1.6 value)"; eq "old DB: line 1.12 present" 2005 "$(jl "$R_BODY" 1.12 value)"; eq "old DB: line 1.15 present" 2020-01-01 "$(jl "$R_BODY" 1.15 value)"
eq "old DB: no coords" "" "$(jv "$R_BODY" lat)$(jv "$R_BODY" lon)"
over
N=$(mkreq "Konsultācija" "Plānoju, nav steidzami" "Cita"); pull "$PU?id=$N"; eq "no cadastre -> nav kadastra" "nav kadastra" "$(jv "$R_BODY" vzd)"
EN=$(mkold "Pre-purchase inspection" "Within the next 2 weeks" "Apartment building" -F locale=en); pull "$PU?id=$EN"
eq "service EN -> pirkums" pirkums "$(jv "$R_BODY" service)"; eq "urgency EN -> deadline" deadline "$(jv "$R_BODY" urgency)"; eq "type EN" daudzdzivoklu "$(jv "$R_BODY" buildingType)"
eq "deadline = created + 14 d" "$(date -u -d "$(jv "$R_BODY" received) + 14 days" +%F)" "$(jv "$R_BODY" deadline)"
UK=$(mkold "Mystery service" "Whenever" "Castle"); pull "$PU?id=$UK"
eq "unknown service -> cits" cits "$(jv "$R_BODY" service)"; eq "unknown urgency -> planned" planned "$(jv "$R_BODY" urgency)"; eq "unknown type -> cits" cits "$(jv "$R_BODY" buildingType)"
eq "mappingFallback flag" true "$(jv "$R_BODY" mappingFallback)"
has "fallback logged" "mapping fallback id=$UK" "$(cat "$T/php-error.log" 2>/dev/null)"
hasnt "fallback log has no label text" "Mystery" "$(cat "$T/php-error.log" 2>/dev/null)"
# stage 7A: new "when" fields -> urgency / deadline / tier / price; old requests keep their mapping
TIERS_SEEN=""
N1=$(mkreq "$LV_SVC" "" "$LV_TYPE" -F when=asap); pull "$PU?id=$N1"
eq "when=asap -> now" now "$(jv "$R_BODY" urgency)"; eq "asap tier" steidzami "$(jv "$R_BODY" tier)"; eq "no deadline for asap" "" "$(jv "$R_BODY" deadline)"
eq "no fallback for new fields" "" "$(jv "$R_BODY" mappingFallback)"
DT=$(TZ=Europe/Riga date -d "+3 days" +%F)
N2=$(mkreq "$LV_SVC" "" "$LV_TYPE" -F when=date --form-string preferredDate="$DT"); pull "$PU?id=$N2"
eq "when=date -> deadline" deadline "$(jv "$R_BODY" urgency)"; eq "deadline = preferredDate" "$DT" "$(jv "$R_BODY" deadline)"; eq "date tier" ekspress "$(jv "$R_BODY" tier)"
eq "date: no fallback" "" "$(jv "$R_BODY" mappingFallback)"
N3=$(mkreq "$LV_SVC" "" "$LV_TYPE"); pull "$PU?id=$N3"
eq "when=flex -> planned" planned "$(jv "$R_BODY" urgency)"; eq "flex tier" elastigs "$(jv "$R_BODY" tier)"; eq "tier prices off: no price key" no "$(php -r 'echo array_key_exists("price",json_decode($argv[1],true))?"yes":"no";' "$R_BODY")"
N4=$(mkreq "$LV_SVC" "Tuvāko 2 nedēļu laikā" "$LV_TYPE" -F when=asap); pull "$PU?id=$N4"
eq "new when wins over old label" now "$(jv "$R_BODY" urgency)"; eq "no created+14 deadline with new when" "" "$(jv "$R_BODY" deadline)"
OLD=$(mkold "$LV_SVC" "Tuvāko 2 nedēļu laikā" "$LV_TYPE"); pull "$PU?id=$OLD"
eq "old label -> deadline" deadline "$(jv "$R_BODY" urgency)"; eq "old label deadline = created + 14 d" "$(date -u -d "$(jv "$R_BODY" received) + 14 days" +%F)" "$(jv "$R_BODY" deadline)"
eq "old request: no tier key" no "$(php -r 'echo array_key_exists("tier",json_decode($argv[1],true))?"yes":"no";' "$R_BODY")"
eq "old request: no price key" no "$(php -r 'echo array_key_exists("price",json_decode($argv[1],true))?"yes":"no";' "$R_BODY")"
OLD2=$(mkold "$LV_SVC" "Plānoju, nav steidzami" "$LV_TYPE"); pull "$PU?id=$OLD2"; eq "old 'Plānoju' -> planned" planned "$(jv "$R_BODY" urgency)"
OLD3=$(mkold "$LV_SVC" "$LV_URG" "$LV_TYPE"); pull "$PU?id=$OLD3"; eq "old 'Steidzami' -> now" now "$(jv "$R_BODY" urgency)"
# prices on: price {shown, version} for new requests only
over '{"show_prices":true,"price_table_version":4,"prices":{"steidzami":50,"ekspress":40.5,"standarta":30,"elastigs":20}}'
P1=$(mkreq "$LV_SVC" "" "$LV_TYPE" -F when=date --form-string preferredDate="$DT" -F priceTableVersion=4); pull "$PU?id=$P1"
eq "price.shown" 40.5 "$(jv "$R_BODY" price.shown)"; eq "price.version" 4 "$(jv "$R_BODY" price.version)"; eq "tier with price" ekspress "$(jv "$R_BODY" tier)"
pull "$PU?id=$OLD"; eq "old request: still no price with prices on" "" "$(jv "$R_BODY" price.shown)"
over
# role and renovation (stage 5): LV + EN labels -> codes, 1.9 only for a buyer, 1.14 from the renovation answer
RA=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string role="Pircējs" --form-string renovated="Jā" -F renovYear=2008); pull "$PU?id=$RA"
eq "role Pircējs" pircejs "$(jv "$R_BODY" role)"; eq "1.9 buyer = contact name" "Anna Berzina|Klients" "$(jl "$R_BODY" 1.9 value)|$(jl "$R_BODY" 1.9 source)"
eq "renovation year" 2008 "$(jv "$R_BODY" renovation)"; eq "1.14 year" "2008|Klients" "$(jl "$R_BODY" 1.14 value)|$(jl "$R_BODY" 1.14 source)"
RB=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string role="Owner" --form-string renovated="Yes" -F locale=en); pull "$PU?id=$RB"
eq "role Owner (EN)" ipasnieks "$(jv "$R_BODY" role)"; eq "owner: no 1.9 line" "" "$(jl "$R_BODY" 1.9 value)"
eq "Jā without year" "Ir veikta, gads nav zināms" "$(jv "$R_BODY" renovation)"; eq "1.14 Jā without year" "Ir veikta, gads nav zināms" "$(jl "$R_BODY" 1.14 value)"
RC=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string role="Pārvaldnieks" --form-string renovated="Nē" -F renovYear=1999); pull "$PU?id=$RC"
eq "role Pārvaldnieks" parvaldnieks "$(jv "$R_BODY" role)"; eq "Nē: year ignored" "Nav veikta" "$(jv "$R_BODY" renovation)"; eq "1.14 Nav veikta" "Nav veikta" "$(jl "$R_BODY" 1.14 value)"
RD=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string role="Buyer" --form-string renovated="Not sure" -F renovYear=2001); pull "$PU?id=$RD"
eq "role Buyer (EN)" pircejs "$(jv "$R_BODY" role)"; eq "Nezinu: omitted" "" "$(jv "$R_BODY" renovation)"; eq "Nezinu: no 1.14" "" "$(jl "$R_BODY" 1.14 value)"
RE=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string role="Hakeris" --form-string renovated="Ko?" -F renovYear=2001); pull "$PU?id=$RE"
eq "unknown role omitted" "" "$(jv "$R_BODY" role)"; eq "unknown renovated omitted" "" "$(jv "$R_BODY" renovation)"; eq "unknown role: no 1.9" "" "$(jl "$R_BODY" 1.9 value)"
has "unknown role logged" "mapping fallback id=$RE" "$(cat "$T/php-error.log" 2>/dev/null)"
hasnt "log has no role text" "Hakeris" "$(cat "$T/php-error.log" 2>/dev/null)"
# big description stays within the cap
BIGD=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE" --form-string description="$(head -c 9000 /dev/zero | tr '\0' 'x')"); pull "$PU?id=$BIGD"
eq "big description get 200" 200 "$R_CODE"; eq "big get <= 64 KB" 1 "$([ ${#R_BODY} -le 65536 ] && echo 1 || echo 0)"
# uploading request: not served
KU=$(newkey); R=$(JS -F action=create $W -F key="$KU" --form-string name="Uploader" -F phone=+37120000001); U=$(jv "$R" id)
pull "$PU?id=$U"; eq "uploading get -> 409" 409 "$R_CODE"
pull "$PU?id=$U&n=1"; eq "uploading file -> 409" 409 "$R_CODE"
del "$U" --data '[]'; eq "uploading delete -> 409" 409 "$R_CODE"

# ---------- 4. file stream
curl -s -D "$T/h" -o "$T/f1" -H "X-Intake-Key: $KEY" -H 'Accept-Encoding: gzip' "$PU?id=$A&n=1"
H=$(tr -d '\r' < "$T/h" | tr 'A-Z' 'a-z')
eq "file sha256" "$(sha256sum "$JPG" | cut -d' ' -f1)" "$(sha256sum "$T/f1" | cut -d' ' -f1)"
has "file content-length" "content-length: $(stat -c %s "$JPG")" "$H"; has "file no-store" "no-store" "$H"; hasnt "file no gzip" "content-encoding" "$H"
has "file octet-stream" "application/octet-stream" "$H"
eq "file 2 sha256" "$(sha256sum "$PDF" | cut -d' ' -f1)" "$(curl -s -H "X-Intake-Key: $KEY" "$PU?id=$A&n=2" | sha256sum | cut -d' ' -f1)"
for n in 0 21 99 abc -1 1.5 001; do pull "$PU?id=$A&n=$n"; eq "bad n '$n' -> 400" 400 "$R_CODE"; done
pull "$PU?id=$A&n=3"; eq "n not listed -> 404" 404 "$R_CODE"
edit "$A" '$r["files"][0]["name"]="../../request.json";'; pull "$PU?id=$A&n=1"; eq "bad name in manifest -> 404" 404 "$R_CODE"
edit "$A" '$r["files"][0]["name"]="01.jpg.php";'; pull "$PU?id=$A&n=1"; eq "name with extra ext -> 404" 404 "$R_CODE"
edit "$A" '$r["files"][0]["name"]="01.jpg";'; pull -o /dev/null "$PU?id=$A&n=1"; eq "restored name -> 200" 200 "$R_CODE"
pull "$PU?id=ABCDEF0123&n=1"; eq "file of unknown id -> 404" 404 "$R_CODE"

# ---------- 5. delete
M=$(manifest "$GA"); S=$(php -r 'echo json_encode([json_decode($argv[1],true)[0]]);' "$M")
del "$A" --data "$S"; eq "subset manifest -> 409" 409 "$R_CODE"
del "$A" --data '[]'; eq "empty manifest -> 409" 409 "$R_CODE"
del "$A" --data "$(php -r '$m=json_decode($argv[1],true);$m[0]["sha256"]=str_repeat("0",64);echo json_encode($m);' "$M")"; eq "wrong hash -> 409" 409 "$R_CODE"
del "$A" --data "$(php -r '$m=json_decode($argv[1],true);$m[]=["n"=>3,"sha256"=>str_repeat("a",64)];echo json_encode($m);' "$M")"; eq "extra item -> 409" 409 "$R_CODE"
del "$A" --data 'not json'; eq "bad body -> 400" 400 "$R_CODE"
del "$A"; eq "no body -> 400" 400 "$R_CODE"
eq "still there after refusals" yes "$([ -d "$INBOX/requests/$A" ] && echo yes || echo no)"
edit "$A" '$r["flags"]["notify_pending"]=true;'
del "$A" --data "$M"; eq "notify_pending young -> 409" 409 "$R_CODE"
eq "still there (notify_pending)" yes "$([ -d "$INBOX/requests/$A" ] && echo yes || echo no)"
edit "$A" '$r["created"]=time()-9*3600;'; del "$A" --data "$M"; eq "old created but received_at recent -> 409" 409 "$R_CODE"
edit "$A" '$r["received_at"]=time()-3*3600;'
del "$A" --data "$M"; eq "notify_pending > 2 h -> 200" 200 "$R_CODE"; eq "emailNotSent reported" true "$(jv "$R_BODY" emailNotSent)"
eq "folder gone" no "$([ -e "$INBOX/requests/$A" ] && echo yes || echo no)"; eq "no .del- leftover" 0 "$(ls -A "$INBOX/requests" | grep -c '^\.del-')"
del "$A" --data "$M"; eq "repeat delete -> 200" 200 "$R_CODE"
pull "$PU?id=$A"; eq "deleted get -> 404" 404 "$R_CODE"
B=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE"); pull "$PU?id=$B"; MB=$(manifest "$R_BODY")
del "$B" --data "{\"files\":$MB}"; eq "object body {files:[]} -> 200" 200 "$R_CODE"; eq "emailNotSent false" false "$(jv "$R_BODY" emailNotSent)"
eq "B folder gone" no "$([ -e "$INBOX/requests/$B" ] && echo yes || echo no)"
# request without files: empty manifest is the exact list
KE=$(newkey); R=$(JS -F action=create $W -F key="$KE" --form-string name="Anna Berzina" -F phone=+37120000000); E=$(jv "$R" id)
JS -H "X-Upload-Token: $(jv "$R" token)" -F action=finalize -F id="$E" >/dev/null
del "$E" --data '[]'; eq "no-file request, empty manifest -> 200" 200 "$R_CODE"
# crash between rename and rrmdir: leftover cleaned by the sweep
mkdir -p "$INBOX/requests/.del-0123456789"; echo x > "$INBOX/requests/.del-0123456789/request.json"; pull "$PU?list"
eq "list cleans crashed delete" no "$([ -e "$INBOX/requests/.del-0123456789" ] && echo yes || echo no)"
# concurrent deletes: exactly consistent, both 200
D=$(mkreq "$LV_SVC" "$LV_URG" "$LV_TYPE"); pull "$PU?id=$D"; MD=$(manifest "$R_BODY")
CP=""; for i in 1 2 3; do curl -s -o /dev/null -w '%{http_code}\n' -X POST -H "X-Intake-Key: $KEY" --data "$MD" "$PU?delete=$D" > "$T/cc$i" & CP="$CP $!"; done; wait $CP
eq "3 parallel deletes all 200" "200 200 200" "$(cat "$T"/cc? | tr '\n' ' ' | sed 's/ $//')"
eq "parallel: folder gone" no "$([ -e "$INBOX/requests/$D" ] && echo yes || echo no)"

# ---------- 6. stage 2 idempotency after pull
reset
K=$(newkey)
R=$(JS -F action=create $W -F key="$K" --form-string name="Anna Berzina" -F phone=+37120000000); I=$(jv "$R" id); TOK=$(jv "$R" token)
JS -H "X-Upload-Token: $TOK" -F action=upload -F id="$I" -F n=1 -F "file=@$JPG" >/dev/null
JS -H "X-Upload-Token: $TOK" -F action=finalize -F id="$I" >/dev/null
pull "$PU?id=$I"; del "$I" --data "$(manifest "$R_BODY")"; eq "pulled + deleted" 200 "$R_CODE"
eq "no requests left" 0 "$(reqcount)"
R=$(JS -F action=create $W -F key="$K" --form-string name="Anna Berzina" -F phone=+37120000000)
eq "retry after delete: already" true "$(jv "$R" already)"; eq "retry after delete: same id" "$I" "$(jv "$R" id)"; eq "retry after delete: received" received "$(jv "$R" status)"
eq "retry after delete: no token" "" "$(jv "$R" token)"; eq "retry after delete: no new request" 0 "$(reqcount)"
# old index (> 24 h) with a gone folder: a fresh key lifetime starts a new request
php -r '$f=$argv[1];$j=json_decode(file_get_contents($f),true);$j["created"]=time()-90000;file_put_contents($f,json_encode($j));' "$(ls "$INBOX"/idempotency/*.json | head -1)"
R=$(JS -F action=create $W -F key="$K" --form-string name="Anna Berzina" -F phone=+37120000000)
eq "index older than 24 h: new request" 1 "$(reqcount)"; eq "index older than 24 h: not already" "" "$(jv "$R" already)"

# ---------- 7. logs and PHP errors hold no customer data
cat "$INBOX"/log/* >> "$T/alllogs" 2>/dev/null
LOGS="$(cat "$T/alllogs" 2>/dev/null)$(cat "$T/php-error.log" 2>/dev/null)"
for needle in "Anna" "Berzina" "anna.berzina" "+37120000000" "Tek jumts" "Testa iela" "127.0.0.1" "$KEY"; do hasnt "logs have no '$needle'" "$needle" "$LOGS"; done
ERRS=$(grep -v -e "mapping fallback" -e "lookup.db Exception" -e "lookup.db SQLite3Exception" -e "coords " -e "config missing" "$T/php-error.log" 2>/dev/null)
[ -n "$ERRS" ] && { F=$((F+1)); echo "FAIL: PHP errors logged:"; echo "$ERRS" | head -5; }

echo "$P passed, $F failed"
[ "$F" = 0 ]
