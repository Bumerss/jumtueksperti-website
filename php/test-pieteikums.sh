#!/usr/bin/env bash
# Test suite for php/pieteikums.php. Needs php + curl. Starts php -S on 127.0.0.1 (ports 8090-8092), uses a temp inbox,
# mail_mode=log and a local Turnstile mock. Prints only FAIL lines and a final "N passed, M failed".
#   bash test-pieteikums.sh            (run from anywhere; stops its servers and deletes the temp dir)
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d)
INBOX=$T/inbox
CFG=$T/config.php
PORT=8090
URL=http://127.0.0.1:$PORT/pieteikums.php
P=0
F=0
PIDS=""
trap 'kill $PIDS 2>/dev/null; rm -rf "$T"' EXIT

# ---------- config and servers
cat > "$CFG" <<EOF
<?php
return array_replace([
 'inbox' => '$INBOX', 'hmac_key' => 'testtesttesttesttesttest', 'mail_mode' => 'log',
 'mail_from' => 'info@example.test', 'info_email' => 'expert@example.test',
 'smtp' => ['host' => '127.0.0.1', 'port' => 1, 'secure' => '', 'user' => 'u', 'pass' => 'p'], 'smtp_timeout' => 2,
 'turnstile_secret' => '', 'turnstile_verify_url' => 'http://127.0.0.1:8091/', 'turnstile_hostnames' => ['example.test'], 'turnstile_action' => 'request',
 'origins' => ['http://127.0.0.1:8090', 'http://127.0.0.1:8092'], 'rate_ip' => 1000, 'rate_email' => 1000, 'rate_ip_unverified' => 1000,
 'disk_reserve' => 1048576, 'sweep_interval' => 0, 'notify_retry_after' => 0,
], json_decode((string)@file_get_contents('$T/over.json'), true) ?: []);
EOF
over() { printf '%s' "${1:-{\}}" > "$T/over.json"; }
over
mkdir -p "$T/mock"
cat > "$T/mock/index.php" <<'EOF'
<?php
$r = $_POST['response'] ?? '';
$b = ['success' => true, 'error-codes' => [], 'hostname' => 'example.test', 'action' => 'request'];
if (($_POST['secret'] ?? '') !== 'MOCKSECRET') { $r = 'badsecret'; }
switch ($r) {
    case 'pass': break;
    case 'badhost': $b['hostname'] = 'evil.test'; break;
    case 'badaction': $b['action'] = 'other'; break;
    case 'badsecret': $b = ['success' => false, 'error-codes' => ['invalid-input-secret']]; break;
    case 'spent': $b = ['success' => false, 'error-codes' => ['timeout-or-duplicate']]; break;
    default: $b = ['success' => false, 'error-codes' => ['invalid-input-response']];
}
header('Content-Type: application/json');
echo json_encode($b);
EOF
export JEB_CONFIG=$CFG PHP_CLI_SERVER_WORKERS=8
PHPOPT="-d display_errors=0 -d log_errors=1 -d error_log=$T/php-error.log -d max_file_uploads=20"
php $PHPOPT -d post_max_size=30M -d upload_max_filesize=12M -S 127.0.0.1:$PORT -t "$HERE" >/dev/null 2>&1 & PIDS="$PIDS $!"
php $PHPOPT -d post_max_size=1M -d upload_max_filesize=1M -S 127.0.0.1:8092 -t "$HERE" >/dev/null 2>&1 & PIDS="$PIDS $!"
php $PHPOPT -S 127.0.0.1:8091 -t "$T/mock" >/dev/null 2>&1 & PIDS="$PIDS $!"
for i in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && curl -s -o /dev/null http://127.0.0.1:8091/ && curl -s -o /dev/null http://127.0.0.1:8092/ && break; sleep 0.1; done

# ---------- helpers
eq() { if [ "$2" = "$3" ]; then P=$((P+1)); else F=$((F+1)); echo "FAIL: $1 (expected '$2', got '$3')"; fi; }
has() { if grep -qF -- "$2" <<<"$3"; then P=$((P+1)); else F=$((F+1)); echo "FAIL: $1 (missing '$2')"; fi; }
hasnt() { if grep -qF -- "$2" <<<"$3"; then F=$((F+1)); echo "FAIL: $1 (found '$2')"; else P=$((P+1)); fi; }
jv() { php -r '$j=json_decode($argv[1],true);foreach(explode(".",$argv[2]) as $k){$j=is_array($j)?($j[$k]??null):null;} echo is_bool($j)?($j?"true":"false"):(string)$j;' "$1" "$2"; }
rj() { jv "$(cat "$INBOX/requests/$1/request.json" 2>/dev/null)" "$2"; }
newkey() { head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n'; }
count_req() { ls -1 "$INBOX/requests" 2>/dev/null | wc -l | tr -d ' '; }
mails() { local n; n=$(grep -c '^=====$' "$INBOX/mail.log" 2>/dev/null); echo "${n:-0}"; }
call() {
  local out
  out=$(curl -s -m 60 -w '\n%{http_code}' -H 'Accept: application/json' -H "Origin: ${ORIGIN:-http://127.0.0.1:$PORT}" "$@" "${EP:-$URL}")
  R_CODE=${out##*$'\n'}; R_BODY=${out%$'\n'*}
}
create() { local k=$1; shift; call -F action=create -F key="$k" --form-string name="Test User" -F email=t@example.com -F phone=+37120000000 -F service=Test "$@"; }
upload() { local id=$1 tok=$2 n=$3 f=$4; shift 4; call -H "X-Upload-Token: $tok" -F action=upload -F id="$id" -F n="$n" -F "file=@$f" "$@"; }
finalize() { local id=$1 tok=$2; shift 2; call -H "X-Upload-Token: $tok" -F action=finalize -F id="$id" "$@"; }
nojs() { # args = extra curl args; sets R_CODE, R_LOC, R_BODY (no Accept: json, like a plain form post)
  R_CODE=$(curl -s -m 60 -D "$T/h.txt" -o "$T/nojs.out" -w '%{http_code}' -H "Origin: ${ORIGIN:-http://127.0.0.1:$PORT}" "$@" "$URL")
  R_LOC=$(grep -i '^location:' "$T/h.txt" | tr -d '\r' | cut -d' ' -f2); R_BODY=$(cat "$T/nojs.out")
}
reset() { cat "$INBOX"/log/* >> "$T/alllogs" 2>/dev/null; rm -rf "$INBOX"; over; }

# ---------- sample files
JPG=$T/a.jpg; PNG=$T/b.png; PDF=$T/c.pdf; HEIC=$T/d.heic; BIG=$T/big.jpg; HUGE=$T/huge.jpg
printf '\xff\xd8\xff\xe0JFIF' > "$JPG"; head -c 20000 /dev/urandom >> "$JPG"
printf '\x89PNG\r\n\x1a\n' > "$PNG"; head -c 5000 /dev/urandom >> "$PNG"
printf '%%PDF-1.4\n' > "$PDF"; head -c 5000 /dev/urandom >> "$PDF"
printf '\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic' > "$HEIC"; head -c 3000 /dev/urandom >> "$HEIC"
printf '\xff\xd8\xff\xe0JFIF' > "$BIG"; head -c 600000 /dev/urandom >> "$BIG"
printf '\xff\xd8\xff\xe0JFIF' > "$HUGE"; head -c 10600000 /dev/urandom >> "$HUGE"
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' > "$T/x.svg.png"
printf '<html><script>alert(1)</script></html>' > "$T/y.html.jpg"

# ---------- 1. happy path, repeat finalize, double submit, late upload
reset
K=$(newkey); create "$K"
eq "create code" 200 "$R_CODE"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token)
has "id format" "$ID" "$(grep -E '^[A-F0-9]{10}$' <<<"$ID")"
eq "token length" 64 "${#TOK}"
upload "$ID" "$TOK" 1 "$JPG"; eq "upload jpg" 200 "$R_CODE"
upload "$ID" "$TOK" 2 "$PDF"; eq "upload pdf" 200 "$R_CODE"
upload "$ID" "$TOK" 3 "$PNG"; eq "upload png" 200 "$R_CODE"
upload "$ID" "$TOK" 4 "$HEIC"; eq "upload heic" 200 "$R_CODE"
upload "$ID" "$TOK" 1 "$PNG"; eq "retry overwrites slot (other type)" 200 "$R_CODE"
eq "slot 1 is png only" "01.png" "$(ls "$INBOX/requests/$ID/files" | grep '^01')"
upload "$ID" "$TOK" 1 "$JPG"
eq "status before finalize" uploading "$(rj "$ID" status)"
finalize "$ID" "$TOK" -F skipped=0; eq "finalize" 200 "$R_CODE"; eq "finalize files" 4 "$(jv "$R_BODY" files)"
eq "status received" received "$(rj "$ID" status)"
eq "files listed" 4 "$(php -r 'echo count(json_decode(file_get_contents($argv[1]),true)["files"]);' "$INBOX/requests/$ID/request.json")"
eq "file hash stored" 64 "$(rj "$ID" files.0.sha256 | wc -c | tr -d ' ' | awk '{print $1-0}')"
eq "notify cleared" false "$(rj "$ID" flags.notify_pending)"
eq "two mails (expert + customer)" 2 "$(mails)"
has "subject has ID" "Subject: Pieteikums $ID" "$(cat "$INBOX/mail.log")"
M1=$(php -r '$m=explode("\n=====\n",file_get_contents($argv[1]));echo $m[0];' "$INBOX/mail.log")
M2=$(php -r '$m=explode("\n=====\n",file_get_contents($argv[1]));echo $m[1]??"";' "$INBOX/mail.log")
has "expert mail has name" "Test User" "$M1"
has "reply-to is customer" "Reply-To: " "$M1"
has "customer copy to customer" "To: t@example.com" "$M2"
hasnt "customer copy has no name" "Test User" "$M2"
finalize "$ID" "$TOK"; eq "repeat finalize 200" 200 "$R_CODE"; eq "repeat finalize already" true "$(jv "$R_BODY" already)"
eq "repeat finalize no new mail" 2 "$(mails)"
finalize "$ID" "$(newkey)$(newkey)"; eq "repeat finalize wrong token" 401 "$R_CODE"
upload "$ID" "$TOK" 5 "$JPG"; eq "late upload 409" 409 "$R_CODE"
create "$K"; eq "same key after received" 200 "$R_CODE"
eq "already flag" true "$(jv "$R_BODY" already)"; eq "same id" "$ID" "$(jv "$R_BODY" id)"; eq "no token after received" "" "$(jv "$R_BODY" token)"
eq "one request" 1 "$(count_req)"
eq "token hash only (no raw token)" 0 "$(grep -rc "$TOK" "$INBOX/requests/$ID/request.json" "$INBOX/idempotency" | awk -F: '{s+=$NF} END{print s}')"
has "idempotency files" "$(printf '%s' "$K" | sha256sum | cut -d' ' -f1).json" "$(ls "$INBOX/idempotency")"

# ---------- 2. create retry while uploading (new token, old 401), parallel creates, old token during rotation
reset
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); T1=$(jv "$R_BODY" token)
upload "$ID" "$T1" 1 "$JPG"; eq "upload with token 1" 200 "$R_CODE"
create "$K"; eq "retry while uploading" 200 "$R_CODE"
eq "retry same id" "$ID" "$(jv "$R_BODY" id)"; T2=$(jv "$R_BODY" token)
eq "retry gives new token" 64 "${#T2}"; [ "$T1" != "$T2" ] && P=$((P+1)) || { F=$((F+1)); echo "FAIL: token not rotated"; }
upload "$ID" "$T1" 2 "$PDF"; eq "old token 401" 401 "$R_CODE"
upload "$ID" "$T2" 2 "$PDF"; eq "new token ok" 200 "$R_CODE"
call -F action=upload -F id="$ID" -F n=3 -F "file=@$JPG"; eq "no token 401" 401 "$R_CODE"
finalize "$ID" "$T2"; eq "finalize new token" 200 "$R_CODE"
eq "files kept across rotation" 2 "$(jv "$R_BODY" files)"
reset
K=$(newkey); B=$(count_req)
PP=""
for i in 1 2 3 4; do curl -s -m 30 -H 'Accept: application/json' -H "Origin: http://127.0.0.1:$PORT" -F action=create -F key="$K" --form-string name="Par Test" -F email=p@example.com "$URL" > "$T/par$i.out" & PP="$PP $!"; done
wait $PP
eq "parallel creates -> one request" 1 "$(( $(count_req) - B ))"
eq "parallel creates same id" 1 "$(for i in 1 2 3 4; do php -r 'echo json_decode(file_get_contents($argv[1]),true)["id"]??"x";' "$T/par$i.out"; echo; done | sort -u | wc -l | tr -d ' ')"
reset
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); T1=$(jv "$R_BODY" token)
( curl -s -m 60 --limit-rate 100k -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -H "Origin: http://127.0.0.1:$PORT" -H "X-Upload-Token: $T1" -F action=upload -F id="$ID" -F n=1 -F "file=@$BIG" "$URL" > "$T/slow.code" ) &
SLOW=$!
sleep 1.5
create "$K"; T2=$(jv "$R_BODY" token)
wait $SLOW
eq "old-token upload running during rotation -> 401" 401 "$(cat "$T/slow.code")"
eq "no file stored by stale upload" 0 "$(ls "$INBOX/requests/$ID/files" | wc -l | tr -d ' ')"
upload "$ID" "$T2" 1 "$BIG"; eq "retry with new token" 200 "$R_CODE"

# ---------- 3. killed upload, abandoned -> incomplete after forced time, 24 h cleanup
reset
over '{"incomplete_after":2}'
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); T1=$(jv "$R_BODY" token)
upload "$ID" "$T1" 1 "$JPG"
curl -s -m 1 --limit-rate 50k -H 'Accept: application/json' -H "Origin: http://127.0.0.1:$PORT" -H "X-Upload-Token: $T1" -F action=upload -F id="$ID" -F n=2 -F "file=@$BIG" "$URL" >/dev/null 2>&1
eq "killed upload leaves no slot 2" 0 "$(ls "$INBOX/requests/$ID/files" | grep -c '^02')"
eq "still uploading" uploading "$(rj "$ID" status)"
mkdir -p "$INBOX/requests/ABCDEF0123"; touch -d '3 days ago' "$INBOX/requests/ABCDEF0123"
sleep 3
call -F action=finalize -F id=0000000000   # any request triggers the sweep
eq "abandoned -> received" received "$(rj "$ID" status)"
eq "incomplete flag" true "$(rj "$ID" flags.incomplete)"
eq "token cleared" "" "$(rj "$ID" token_hash)"
eq "kept its file" 1 "$(php -r 'echo count(json_decode(file_get_contents($argv[1]),true)["files"]);' "$INBOX/requests/$ID/request.json")"
eq "notified (incomplete)" false "$(rj "$ID" flags.notify_pending)"
has "incomplete mail" "Subject: Pieteikums $ID (nepilns)" "$(cat "$INBOX/mail.log")"
eq "contact-less leftover deleted" no "$([ -d "$INBOX/requests/ABCDEF0123" ] && echo yes || echo no)"
eq "received item never auto-deleted" yes "$([ -d "$INBOX/requests/$ID" ] && echo yes || echo no)"
upload "$ID" "$T1" 3 "$JPG"; eq "late upload after incomplete 409" 409 "$R_CODE"
finalize "$ID" "$T1"; eq "late finalize 409" 409 "$R_CODE"
create "$K"; eq "same key after incomplete: already received" true "$(jv "$R_BODY" already)"
# same-key create finds an expired upload without a sweep
over '{"incomplete_after":1,"sweep_interval":99999}'
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); sleep 2.2; create "$K"
eq "create retry after 1 h (forced) -> received" true "$(jv "$R_BODY" already)"
eq "flagged incomplete" true "$(rj "$ID" flags.incomplete)"

# ---------- 4. size and type limits
reset
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token)
upload "$ID" "$TOK" 1 "$HUGE"; eq "file over 10 MB" 413 "$R_CODE"; eq "file_too_large code" file_too_large "$(jv "$R_BODY" error)"
upload "$ID" "$TOK" 21 "$JPG"; eq "slot 21 refused" 422 "$R_CODE"; eq "too_many_files code" too_many_files "$(jv "$R_BODY" error)"
upload "$ID" "$TOK" 0 "$JPG"; eq "slot 0 refused" 422 "$R_CODE"
upload "$ID" "$TOK" 1 "$T/x.svg.png"; eq "svg renamed .png refused" 415 "$R_CODE"; eq "bad_type code" bad_type "$(jv "$R_BODY" error)"
upload "$ID" "$TOK" 1 "$T/y.html.jpg"; eq "html renamed .jpg refused" 415 "$R_CODE"
eq "nothing stored for bad types" 0 "$(ls "$INBOX/requests/$ID/files" | wc -l | tr -d ' ')"
over '{"max_total_bytes":30000}'
upload "$ID" "$TOK" 1 "$JPG"; eq "first file within byte total" 200 "$R_CODE"; upload "$ID" "$TOK" 2 "$JPG"; eq "byte total enforced" 413 "$R_CODE"
eq "total_too_large code" total_too_large "$(jv "$R_BODY" error)"
over '{"max_files":2}'
upload "$ID" "$TOK" 3 "$PDF"; eq "max_files override" 422 "$R_CODE"
over
EP=http://127.0.0.1:8092/pieteikums.php upload "$ID" "$TOK" 2 "$HUGE"   # 10 MB > post_max_size 1M on port 8092
eq "oversized post (post_max_size)" 413 "$R_CODE"; eq "too_large code" too_large "$(jv "$R_BODY" error)"
R_CODE=$(curl -s -m 30 -o "$T/o.html" -w '%{http_code}' -H "Origin: http://127.0.0.1:8092" -H "Referer: http://127.0.0.1:8092/en/contact/" -F locale=en -F "files[]=@$HUGE" -F name=Big http://127.0.0.1:8092/pieteikums.php)
eq "oversized no-JS post" 413 "$R_CODE"; has "oversized no-JS error page (EN)" 'lang="en"' "$(cat "$T/o.html")"

# ---------- 5. no-JS POST, EN, error page
reset
nojs -F name="NoJs Person" -F email=n@example.com -F locale=lv -F service=Test -F "files[]=@$JPG" -F "files[]=@$PDF" -F "files[]=@$T/y.html.jpg"
eq "no-JS 303" 303 "$R_CODE"; eq "no-JS location LV" /kontakti/paldies/ "$R_LOC"
ID=$(ls "$INBOX/requests" | head -1)
eq "no-JS received" received "$(rj "$ID" status)"; eq "no-JS good files kept" 2 "$(ls "$INBOX/requests/$ID/files" | wc -l | tr -d ' ')"
eq "no-JS bad file counted" 1 "$(rj "$ID" files_rejected)"
eq "no-JS mails sent" 2 "$(mails)"
nojs -F name="Anna" -F phone=+37120000001 -F locale=en "-F" "files[]=@$PNG"
eq "no-JS EN location" /en/contact/thank-you/ "$R_LOC"
nojs -F name="Anna" -F locale=en
eq "no-JS error 422" 422 "$R_CODE"; has "error page EN" 'lang="en"' "$R_BODY"; has "error page alert" 'role="alert"' "$R_BODY"; has "error page phone" "tel:" "$R_BODY"
nojs -F name="Anna" -F locale=lv
has "error page LV" 'lang="lv"' "$R_BODY"
reset; over '{"turnstile_secret":"MOCKSECRET"}'
nojs -F name="NoJs Person" -F phone=+37120000009 -F locale=lv
eq "no-JS with Turnstile on -> accepted" 303 "$R_CODE"; eq "no-JS flagged unverified" true "$(rj "$(ls "$INBOX/requests" | head -1)" flags.unverified)"

# ---------- 6. header injection, honeypot, client fields
reset
K=$(newkey); call -F action=create -F key="$K" --form-string $'name=Eve\r\nBcc: evil@example.com' --form-string $'email=a@example.com\r\nBcc: evil@example.com' -F phone=+37120000000
eq "CRLF in e-mail refused" 422 "$R_CODE"; eq "invalid_email code" invalid_email "$(jv "$R_BODY" error)"
call -F action=create -F key="$(newkey)" --form-string $'name=Eve\r\nBcc: evil@example.com' --form-string 'email=eve@example.com' -F phone=+37120000000 --form-string subject=HACKED --form-string pageUrl=http://x --form-string 'buildingCad=12;DROP' -F addressCad=0123456789 -F vzdYear=1939
eq "CRLF in name accepted but neutralised" 200 "$R_CODE"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token)
finalize "$ID" "$TOK"
ML=$(cat "$INBOX/mail.log")
if grep -qi $'^Bcc:' <<<"$ML"; then F=$((F+1)); echo "FAIL: injected Bcc header"; else P=$((P+1)); fi
hasnt "client subject ignored" HACKED "$ML"
eq "cad non-digits dropped" "" "$(rj "$ID" fields.buildingCad)"; eq "cad digits kept" 0123456789 "$(rj "$ID" fields.addressCad)"
eq "no client subject field" "" "$(rj "$ID" fields.subject)"
# role, renovation (stage 5): kept, capped, renovYear exactly four digits
call -F action=create -F key="$(newkey)" --form-string name=Eva --form-string email=eva@example.com -F phone=+37120000000 --form-string 'role=Pircējs' --form-string 'renovated=Jā' -F renovYear=2008
eq "role/renovation create" 200 "$R_CODE"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token); finalize "$ID" "$TOK"
eq "role kept" "Pircējs" "$(rj "$ID" fields.role)"; eq "renovated kept" "Jā" "$(rj "$ID" fields.renovated)"; eq "renovYear kept" 2008 "$(rj "$ID" fields.renovYear)"
ML=$(cat "$INBOX/mail.log")
has "mail lists role" "Kas ir objektam: Pircējs" "$ML"; has "mail lists renovation" "Kapitālais remonts: Jā" "$ML"; has "mail lists year" "Remonta gads: 2008" "$ML"
call -F action=create -F key="$(newkey)" --form-string name=Eva --form-string email=eva@example.com -F phone=+37120000000 --form-string "role=$(head -c 40 /dev/zero | tr '\0' 'r')" --form-string "renovated=$(head -c 30 /dev/zero | tr '\0' 'n')" -F renovYear=20x8
ID=$(jv "$R_BODY" id)
eq "role capped at 20" 20 "$(v=$(rj "$ID" fields.role); echo ${#v})"; eq "renovated capped at 10" 10 "$(v=$(rj "$ID" fields.renovated); echo ${#v})"
eq "renovYear non-digits dropped" "" "$(rj "$ID" fields.renovYear)"
for y in 123 12345 " 2008x" "-2008"; do call -F action=create -F key="$(newkey)" --form-string name=Eva --form-string email=eva@example.com -F phone=+37120000000 --form-string "renovYear=$y"; eq "renovYear '$y' dropped" "" "$(rj "$(jv "$R_BODY" id)" fields.renovYear)"; done
hasnt "subject has no name" Eve "$(grep -i '^Subject:' <<<"$ML")"
has "From is configured address" "<info@example.test>" "$(grep -i '^From:' <<<"$ML")"
hasnt "customer address not in From" eve@example.com "$(grep -i '^From:' <<<"$ML")"
B=$(count_req); call -F action=create -F key="$(newkey)" -F website=http://bot --form-string name="Bot Name" -F email=bot@example.com
eq "honeypot looks successful (JS)" 200 "$R_CODE"; eq "honeypot stores nothing (JS)" 0 "$(( $(count_req) - B ))"
upload "$(jv "$R_BODY" id)" "$(jv "$R_BODY" token)" 1 "$JPG"; eq "honeypot id not usable" 404 "$R_CODE"
nojs -F name="Bot Name" -F email=bot@example.com -F website=http://bot; eq "honeypot no-JS 303" 303 "$R_CODE"; eq "honeypot stores nothing (no-JS)" 0 "$(( $(count_req) - B ))"

# ---------- 7. rate limit, Origin, bad IDs, method
reset; over '{"rate_ip":3}'
K=$(newkey); create "$K"; create "$K"; create "$K"; eq "retries of a known key are not counted" 200 "$R_CODE"
create "$(newkey)"; create "$(newkey)"; eq "3rd distinct create within limit" 200 "$R_CODE"; create "$(newkey)" -F email=r9@example.com; eq "4th create rate limited" 429 "$R_CODE"
eq "rate_limited code" rate_limited "$(jv "$R_BODY" error)"
hasnt "no raw IP in rate files" 127.0.0.1 "$(ls "$INBOX/rate"; cat "$INBOX"/rate/*.json)"
reset; over '{"rate_email":2}'
create "$(newkey)"; create "$(newkey)"; create "$(newkey)"; eq "per-e-mail limit" 429 "$R_CODE"
create "$(newkey)" -F email=other@example.com; eq "other e-mail still fine" 200 "$R_CODE"
reset
ORIGIN=https://evil.example create "$(newkey)"; eq "Origin mismatch" 403 "$R_CODE"; eq "bad_origin code" bad_origin "$(jv "$R_BODY" error)"
eq "no request after bad origin" 0 "$(count_req)"
ORIGIN=https://evil.example nojs -F name=Anna -F phone=+37120000000; eq "Origin mismatch no-JS" 403 "$R_CODE"
for bad in '../../etc' '..%2f..%2fetc' 'abcdef0123' 'ABCDEF012' 'ABCDEF0123/../x' 'ABCDEF01234' ''; do
  call -H "X-Upload-Token: $(newkey)$(newkey)" -F action=finalize --form-string "id=$bad"; eq "bad id '$bad' (finalize)" 400 "$R_CODE"
  call -H "X-Upload-Token: $(newkey)$(newkey)" -F action=upload --form-string "id=$bad" -F n=1 -F "file=@$JPG"; eq "bad id '$bad' (upload)" 400 "$R_CODE"
done
call -F action=finalize -F id=ABCDEF0123; eq "unknown id 404" 404 "$R_CODE"
create '../x'; eq "bad key refused" 400 "$R_CODE"
create 'short'; eq "short key refused" 400 "$R_CODE"
code=$(curl -s -o /dev/null -w '%{http_code}' "$URL"); eq "GET refused" 405 "$code"
call -F action=nope -F id=ABCDEF0123; eq "unknown action" 400 "$R_CODE"
eq "nothing created by bad calls" 0 "$(count_req)"

# ---------- 8. Turnstile (mock siteverify), then Cloudflare test keys if reachable
reset; over '{"turnstile_secret":"MOCKSECRET"}'
create "$(newkey)" -F turnstile=pass; eq "turnstile pass" 200 "$R_CODE"; eq "verified" false "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
create "$(newkey)" -F turnstile=fail; eq "turnstile fail" 403 "$R_CODE"; eq "captcha code" captcha "$(jv "$R_BODY" error)"
create "$(newkey)" -F turnstile=badhost; eq "turnstile wrong hostname -> accepted" 200 "$R_CODE"; eq "wrong hostname unverified" true "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
create "$(newkey)" -F turnstile=badaction; eq "turnstile wrong action -> accepted" 200 "$R_CODE"
over '{"turnstile_secret":"WRONGSECRET"}'
create "$(newkey)" -F turnstile=pass; eq "wrong secret -> accepted" 200 "$R_CODE"; eq "wrong secret unverified" true "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
over '{"turnstile_secret":"MOCKSECRET"}'
create "$(newkey)" -F turnstile=spent; eq "turnstile token spent" 403 "$R_CODE"
B=$(count_req); K=$(newkey); create "$K" -F turnstile=pass; create "$K" -F turnstile=fail
eq "retry with same key skips verification" 200 "$R_CODE"; eq "retry made no second request" 1 "$(( $(count_req) - B ))"
create "$(newkey)"; eq "no token -> accepted" 200 "$R_CODE"; eq "no token flagged unverified" true "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
over '{"turnstile_secret":"MOCKSECRET","turnstile_verify_url":"http://127.0.0.1:1/"}'
create "$(newkey)" -F turnstile=pass; eq "siteverify down -> accepted" 200 "$R_CODE"; eq "down flagged unverified" true "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
reset; over '{"turnstile_secret":"MOCKSECRET","rate_ip_unverified":1,"rate_ip":50}'
create "$(newkey)"; create "$(newkey)"; eq "stricter limit when unverified" 429 "$R_CODE"
create "$(newkey)" -F turnstile=pass; eq "verified uses normal limit" 200 "$R_CODE"
CF=$(curl -s -m 8 -d 'secret=1x0000000000000000000000000000000AA&response=XXXX.DUMMY.TOKEN.XXXX' https://challenges.cloudflare.com/turnstile/v0/siteverify)
if grep -q '"success":true' <<<"$CF"; then
  HN=$(jv "$CF" hostname); AC=$(jv "$CF" action)
  reset; over "{\"turnstile_secret\":\"1x0000000000000000000000000000000AA\",\"turnstile_verify_url\":\"https://challenges.cloudflare.com/turnstile/v0/siteverify\",\"turnstile_hostnames\":[\"$HN\"],\"turnstile_action\":\"$AC\"}"
  create "$(newkey)" -F turnstile=XXXX.DUMMY.TOKEN.XXXX; eq "Cloudflare test key (pass)" 200 "$R_CODE"
  eq "Cloudflare test key verified" false "$(rj "$(jv "$R_BODY" id)" flags.unverified)"
  over "{\"turnstile_secret\":\"2x0000000000000000000000000000000AA\",\"turnstile_verify_url\":\"https://challenges.cloudflare.com/turnstile/v0/siteverify\",\"turnstile_hostnames\":[\"$HN\"]}"
  create "$(newkey)" -F turnstile=XXXX.DUMMY.TOKEN.XXXX; eq "Cloudflare test key (fail)" 403 "$R_CODE"
fi

# ---------- 9. disk guard, unwritable inbox, SMTP down + retry, EN mail
reset; over '{"disk_reserve":1000000000000000}'
K=$(newkey); create "$K"; eq "create works below disk reserve (text saved)" 200 "$R_CODE"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token)
upload "$ID" "$TOK" 1 "$JPG"; eq "photo refused below reserve" 507 "$R_CODE"; eq "no_space code" no_space "$(jv "$R_BODY" error)"
finalize "$ID" "$TOK"; eq "finalize still received" 200 "$R_CODE"; eq "received without files" 0 "$(jv "$R_BODY" files)"
nojs -F name="Disk Test" -F phone=+37120000002 -F "files[]=@$JPG"; eq "no-JS below reserve: 303" 303 "$R_CODE"
eq "no-JS photo rejected, request kept" 1 "$(rj "$(ls -t "$INBOX/requests" | head -1)" files_rejected)"
if [ "$(id -u)" != 0 ]; then
  over; chmod 500 "$INBOX/requests"
  create "$(newkey)"; eq "text cannot be saved -> error, no false received" 500 "$R_CODE"; eq "server code" server "$(jv "$R_BODY" error)"
  nojs -F name="Disk Test" -F phone=+37120000002; eq "no-JS save failure -> error page" 500 "$R_CODE"; has "error page" 'role="alert"' "$R_BODY"
  chmod 700 "$INBOX/requests"
fi
reset; over '{"mail_mode":"smtp","notify_retry_after":0}'
K=$(newkey); create "$K"; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token)
finalize "$ID" "$TOK"; eq "SMTP down: request still received" 200 "$R_CODE"
eq "SMTP down: notify_pending kept" true "$(rj "$ID" flags.notify_pending)"; eq "status received" received "$(rj "$ID" status)"
eq "no mail sent" 0 "$(mails)"
over '{"mail_mode":"log","notify_retry_after":0}'
call -F action=finalize -F id=0000000000   # later request: sweep retries pending mails
eq "retry cleared notify_pending" false "$(rj "$ID" flags.notify_pending)"
has "retried mail sent" "Subject: Pieteikums $ID" "$(cat "$INBOX/mail.log" 2>/dev/null)"
reset
K=$(newkey); create "$K" -F locale=en -F email=en@example.com; ID=$(jv "$R_BODY" id); TOK=$(jv "$R_BODY" token); finalize "$ID" "$TOK"
has "EN confirmation" "Thank you, your request has been received." "$(cat "$INBOX/mail.log")"

# ---------- 9b. sweep keeps a received request with unreadable request.json; JS call without Origin refused
reset; over '{"cleanup_after":1}'
create "$(newkey)"; ID=$(jv "$R_BODY" id); TK=$(jv "$R_BODY" token)
call -H "X-Upload-Token: $TK" -F action=finalize -F id="$ID"; eq "finalize for sweep test" 200 "$R_CODE"
echo '{broken' > "$INBOX/requests/$ID/request.json"; touch -d '2 days ago' "$INBOX/requests/$ID"; sleep 2
call -F action=finalize -F id=0000000000
eq "unreadable received request kept" 1 "$([ -d "$INBOX/requests/$ID" ] && echo 1 || echo 0)"
mkdir -p "$INBOX/requests/ABCDEF9999"; touch -d '2 days ago' "$INBOX/requests/ABCDEF9999"
call -F action=finalize -F id=0000000000
eq "crashed create folder removed" 0 "$([ -d "$INBOX/requests/ABCDEF9999" ] && echo 1 || echo 0)"
code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -F action=create -F key="$(newkey)" --form-string name=X -F phone=+37120000000 "$URL"); eq "JS call without Origin refused" 403 "$code"

# ---------- 10. logs hold no personal data
reset; LOGS=$(cat "$T/alllogs" 2>/dev/null)
for needle in "Test User" "t@example.com" "+37120000000" "127.0.0.1" "Anna"; do hasnt "log has no '$needle'" "$needle" "$LOGS"; done
ERRS=$(grep -v "POST Content-Length of .* exceeds the limit" "$T/php-error.log" 2>/dev/null)  # expected from the oversized-post test
[ -n "$ERRS" ] && { F=$((F+1)); echo "FAIL: PHP errors logged:"; echo "$ERRS" | head -5; }

echo "$P passed, $F failed"
[ "$F" = 0 ]
