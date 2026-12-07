<?php
/*
 * Request form endpoint (deploy: public_html/php/pieteikums.php).
 * JS flow (POST, field "action"): create -> upload (one file per call) -> finalize. JSON answers with error codes.
 * No-JS: one multipart POST without "action" -> 303 to the thank-you page, or a small HTML error page.
 */
declare(strict_types=1);

require __DIR__ . '/lib/util.php';
require __DIR__ . '/lib/notify.php';
require __DIR__ . '/lib/tier.php';

ini_set('display_errors', '0');
ignore_user_abort(true);
@set_time_limit(60);

const HTTP = ['bad_request' => 400, 'bad_origin' => 403, 'unauthorized' => 401, 'not_found' => 404, 'closed' => 409, 'busy' => 503,
    'rate_limited' => 429, 'captcha' => 403, 'too_large' => 413, 'file_too_large' => 413, 'total_too_large' => 413,
    'too_many_files' => 422, 'bad_type' => 415, 'no_space' => 507, 'server' => 500, 'method' => 405,
    'name_required' => 422, 'contact_required' => 422, 'invalid_email' => 422, 'invalid_phone' => 422,
    'when_required' => 422, 'date_invalid' => 422, 'waiver_required' => 422, 'price_changed' => 409];

const PAGE_TEXT = [
    'lv' => ['h' => 'Pieteikumu neizdevās nosūtīt', 'back' => 'Atpakaļ uz formu', 'call' => 'Lūdzu zvaniet vai rakstiet:',
        'name_required' => 'Lūdzu norādiet vārdu.', 'contact_required' => 'Lūdzu norādiet tālruni vai e-pastu.',
        'invalid_email' => 'Lūdzu pārbaudiet e-pasta adresi.', 'invalid_phone' => 'Lūdzu pārbaudiet tālruņa numuru.',
        'when_required' => 'Izvēlieties, kad vēlaties apsekošanu.',
        'date_invalid' => 'Lūdzu ievadiet datumu (GGGG-MM-DD vai DD.MM.GGGG) no šodienas līdz 90 dienām.',
        'waiver_required' => 'Lūdzu apstipriniet, ka apmeklējums var notikt atteikuma termiņā.',
        'price_changed' => 'Cena ir mainījusies, lūdzu pārlādējiet lapu.',
        'rate_limited' => 'Pārāk daudz mēģinājumu. Lūdzu mēģiniet vēlāk.', 'too_large' => 'Faili kopā ir pārāk lieli (līdz 20 MB).',
        'captcha' => 'Pārbaude neizdevās. Lūdzu mēģiniet vēlreiz.', 'bad_origin' => 'Pieprasījums noraidīts.',
        'default' => 'Radās kļūda. Pieteikums netika saglabāts.'],
    'en' => ['h' => 'The request could not be sent', 'back' => 'Back to the form', 'call' => 'Please call or write:',
        'name_required' => 'Please enter your name.', 'contact_required' => 'Please enter a phone number or e-mail.',
        'invalid_email' => 'Please check the e-mail address.', 'invalid_phone' => 'Please check the phone number.',
        'when_required' => 'Please choose when you would like the inspection.',
        'date_invalid' => 'Please enter a date (YYYY-MM-DD or DD.MM.YYYY) from today up to 90 days ahead.',
        'waiver_required' => 'Please confirm that the visit may take place within the withdrawal period.',
        'price_changed' => 'The price has changed, please reload the page.',
        'rate_limited' => 'Too many attempts. Please try again later.', 'too_large' => 'The files are too large (up to 20 MB in total).',
        'captcha' => 'Verification failed. Please try again.', 'bad_origin' => 'Request rejected.',
        'default' => 'Something went wrong. The request was not saved.'],
];

/* Sends the answer; $after (mail, cleanup) runs after the reply when finish_request exists, else before it. */
function emit(int $code, array $headers, string $body, ?callable $after = null): never
{
    $fin = function_exists('litespeed_finish_request') ? 'litespeed_finish_request'
        : (function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : null);
    if ($after && !$fin) {
        $after(false);
        $after = null;
    }
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $h) {
        header($h);
    }
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    if ($fin) {
        $fin();
    }
    if ($after) {
        $after(true);
    }
    exit;
}

function emit_json(array $res, ?callable $after = null): never
{
    $code = $res['ok'] ?? false ? 200 : (HTTP[$res['error'] ?? 'server'] ?? 500);
    emit($code, ['Content-Type: application/json; charset=utf-8'], json_encode($res), $after);
}

function emit_page(string $err, string $loc, ?callable $after = null): never
{
    $t = PAGE_TEXT[$loc];
    $msg = htmlspecialchars($t[$err] ?? $t['default'], ENT_QUOTES);
    $mail = (string)cfg('info_email', 'info@jumtueksperti.lv');
    $tel = (string)cfg('office_phone', '+371 29268323');
    $form = $loc === 'en' ? '/en/contact/#konsultacijas' : '/kontakti/#konsultacijas';
    $html = '<!doctype html><html lang="' . $loc . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . htmlspecialchars($t['h']) . '</title></head>'
        . '<body style="font:18px/1.5 system-ui,sans-serif;max-width:36em;margin:3em auto;padding:0 1em"><h1>' . htmlspecialchars($t['h']) . '</h1>'
        . '<p role="alert">' . $msg . '</p><p>' . htmlspecialchars($t['call']) . ' <a href="tel:' . htmlspecialchars(preg_replace('/\s+/', '', $tel)) . '">'
        . htmlspecialchars($tel) . '</a>, <a href="mailto:' . htmlspecialchars($mail) . '">' . htmlspecialchars($mail) . '</a></p>'
        . '<p><a href="' . $form . '">' . htmlspecialchars($t['back']) . '</a></p></body></html>';
    emit(HTTP[$err] ?? 500, ['Content-Type: text/html; charset=utf-8'], $html, $after);
}

function one_line(mixed $v, int $max): string
{
    $v = is_string($v) ? preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v) : '';
    return mb_substr(trim((string)$v), 0, $max);
}

function riga_today(): DateTimeImmutable
{
    return new DateTimeImmutable('today', new DateTimeZone('Europe/Riga'));
}

function clean_fields(array $p, DateTimeImmutable $today): array
{
    $short = ['service' => 100, 'serviceType' => 160, 'buildingType' => 60, 'urgency' => 80, 'location' => 200, 'participants' => 30,
        'organization' => 150, 'period' => 100, 'vzd' => 300, 'vzdUse' => 20, 'vzdYear' => 10, 'vzdFloors' => 10, 'vzdConfirmed' => 2,
        'clientFloors' => 5, 'clientArea' => 8, 'clientYear' => 5, 'role' => 20, 'renovated' => 10];
    $f = [];
    foreach ($short as $k => $n) {
        $f[$k] = one_line($p[$k] ?? '', $n);
    }
    foreach (['addressCad', 'buildingCad'] as $k) {   // digits only; vzd* values stay client-side claims
        $v = trim((string)($p[$k] ?? ''));
        $f[$k] = preg_match('/^\d{1,20}$/', $v) ? $v : '';
    }
    $y = trim((string)($p['renovYear'] ?? ''));   // renovation year: exactly four digits, else dropped
    $f['renovYear'] = preg_match('/^\d{4}$/', $y) ? $y : '';
    $w = trim(str1($p['when'] ?? ''));   // stage 7A: when = asap|date|flex, preferredDate only with date, waiver "1"
    $f['when'] = in_array($w, ['asap', 'date', 'flex'], true) ? $w : '';
    $pd = $w === 'date' ? parse_date(str1($p['preferredDate'] ?? '')) : null;
    $f['preferredDate'] = $pd !== null && ($n = lead_days($pd, $today)) >= 0 && $n <= 90 ? $pd : '';
    $f['waiver'] = trim(str1($p['waiver'] ?? '')) === '1' ? '1' : '';
    $v = trim(str1($p['priceTableVersion'] ?? ''));
    $f['priceTableVersion'] = preg_match('/^\d{1,6}$/', $v) ? $v : '';
    $d = is_string($p['description'] ?? null) ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $p['description']) : '';
    $f['description'] = mb_substr(trim(str_replace("\r\n", "\n", (string)$d)), 0, 4000);
    if (is_training($f)) {   // no-JS posts the hidden object block too: the training variant has no "Kad?"
        $f['when'] = $f['preferredDate'] = $f['waiver'] = '';
    }
    return array_filter($f, fn($v) => $v !== '');
}

/* Turnstile siteverify: 'ok' | 'fail' | 'down' (down = unreachable, accept and flag unverified). */
function turnstile(string $token): string
{
    $url = (string)cfg('turnstile_verify_url', 'https://challenges.cloudflare.com/turnstile/v0/siteverify');
    $post = http_build_query(['secret' => (string)cfg('turnstile_secret', ''), 'response' => $token]);
    $raw = false;
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
        $raw = curl_exec($c);
    } elseif (ini_get('allow_url_fopen')) {
        $raw = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 5, 'ignore_errors' => true,
            'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $post]]));
    }
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || in_array('internal-error', (array)($j['error-codes'] ?? []), true)) {
        return 'down';
    }
    $codes = (array)($j['error-codes'] ?? []);
    if (array_intersect($codes, ['missing-input-secret', 'invalid-input-secret'])) {
        logev('-', 'turnstile', 'config_secret');   // our setup error: never block leads, accept as unverified
        return 'down';
    }
    if (empty($j['success'])) {
        return 'fail';
    }
    $hosts = array_map('strtolower', (array)cfg('turnstile_hostnames', []));
    if (!in_array(strtolower((string)($j['hostname'] ?? '')), $hosts, true) || ($j['action'] ?? '') !== cfg('turnstile_action', 'request')) {
        logev('-', 'turnstile', 'config_host_action');   // hostname/action setup mismatch: accept as unverified
        return 'down';
    }
    return 'ok';
}

/* Create or resume a request. Lock order: key index -> request. Returns the answer array. */
function do_create(array $p, bool $nojs, string $loc): array
{
    $name = one_line($p['name'] ?? '', 120);
    $phone = one_line($p['phone'] ?? '', 40);
    $email = one_line($p['email'] ?? '', 254);
    if (mb_strlen($name) < 2) {
        return fail('name_required');
    }
    if ($phone === '' && $email === '') {
        return fail('contact_required');
    }
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', (string)($p['email'] ?? '')))) {
        return fail('invalid_email');
    }
    if ($phone !== '' && (!preg_match('/^[0-9+()\-. \/]{6,40}$/', $phone) || strlen(preg_replace('/\D/', '', $phone)) < 6)) {
        return fail('invalid_phone');
    }
    $today = riga_today();
    $pc = pricing_norm(pricing_raw());
    if ($e = when_error(['service' => one_line($p['service'] ?? '', 100)] + $p, $today, $pc)) {
        return fail($e);
    }
    $key = $nojs ? bin2hex(random_bytes(16)) : (string)($p['key'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{22,64}$/', $key)) {
        return fail('bad_request');
    }
    $in = inbox();
    ensure_dir("$in/idempotency");
    ensure_dir("$in/requests");
    $kh = hash('sha256', $key);
    $idxFile = "$in/idempotency/$kh.json";
    $kl = lock_open("$in/idempotency/$kh.lock");
    if (!$kl) {
        return fail('busy');
    }
    try {
        $idx = jread($idxFile);
        if ($idx && preg_match(ID_RE, (string)($idx['id'] ?? ''))) {
            $res = with_req($idx['id'], function ($dir, $r) use ($idx, $idxFile) {
                if ($r['status'] === 'received') {
                    return ['ok' => true, 'id' => $r['id'], 'status' => 'received', 'already' => true];
                }
                $tok = bin2hex(random_bytes(32));   // new token, the old one now answers 401
                $r['token_hash'] = hash('sha256', $tok);
                if (!req_save($dir, $r)) {
                    return fail('server');
                }
                $idx['token_hash'] = $r['token_hash'];
                jwrite($idxFile, $idx);
                logev($r['id'], 'create', 'resumed');
                return ['ok' => true, 'id' => $r['id'], 'status' => 'uploading', 'token' => $tok];
            });
            if (($res['error'] ?? '') !== 'not_found') {
                return $res;
            }
            // Folder gone while the key is still young: pull.php delivered and deleted it. Not a new request.
            if (!is_dir(req_dir($idx['id'])) && time() - (int)($idx['created'] ?? 0) < (int)cfg('cleanup_after', 86400)) {
                return ['ok' => true, 'id' => $idx['id'], 'status' => 'received', 'already' => true];
            }   // otherwise (unreadable or old): create a new one
        }
        $secret = (string)cfg('turnstile_secret', '');
        $tt = trim((string)($p['turnstile'] ?? ''));
        $unverified = false;
        if ($secret !== '') {
            if ($nojs || $tt === '') {
                $unverified = true;
            } else {
                $v = turnstile(mb_substr($tt, 0, 2048));
                if ($v === 'fail') {
                    logev('-', 'create', 'captcha');
                    return fail('captcha');
                }
                $unverified = $v === 'down';
            }
        }
        $ipLimit = (int)cfg($unverified ? 'rate_ip_unverified' : 'rate_ip', $unverified ? 3 : 10);
        if (!rate_hit('ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), $ipLimit)
            || ($email !== '' && !rate_hit('em:' . strtolower($email), (int)cfg('rate_email', 5)))) {
            logev('-', 'create', 'rate_limited');
            return fail('rate_limited');
        }
        $dir = null;
        for ($i = 0; $i < 5 && !$dir; $i++) {
            $id = strtoupper(bin2hex(random_bytes(5)));
            $dir = @mkdir("$in/requests/$id", 0700) ? "$in/requests/$id" : null;
        }
        if (!$dir || !@mkdir("$dir/files", 0700)) {
            $dir && rrmdir($dir);
            return fail('server');
        }
        $tok = bin2hex(random_bytes(32));
        $cf = clean_fields($p, $today);
        $tr = tier($cf, $today, $pc);
        $r = ['v' => 1, 'id' => $id, 'status' => 'uploading', 'flags' => ['incomplete' => false, 'notify_pending' => false, 'unverified' => $unverified],
            'finalized' => false, 'locale' => $loc, 'created' => time(), 'token_hash' => hash('sha256', $tok),
            'contact' => ['name' => $name, 'phone' => $phone, 'email' => $email], 'fields' => $cf, 'files' => [],
            'files_skipped' => 0, 'files_rejected' => 0, 'confirm_sent' => false];
        if ($tr !== null) {
            $r['tier'] = $tr;
        }
        $rl = lock_open("$dir/request.lock");
        $ok = $rl && req_save($dir, $r) && jwrite($idxFile, ['key' => $kh, 'id' => $id, 'token_hash' => $r['token_hash'], 'created' => time()]);
        lock_close($rl);
        if (!$ok) {
            rrmdir($dir);
            @unlink($idxFile);
            logev($id, 'create', 'write_failed');
            return fail('server');
        }
        logev($id, 'create', 'ok', $unverified ? 'unverified' : '');
        return ['ok' => true, 'id' => $id, 'status' => 'uploading', 'token' => $tok];
    } finally {
        lock_close($kl);
    }
}

function token_hash(): ?string
{
    $t = (string)($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '');
    return preg_match('/^[a-f0-9]{64}$/', $t) ? hash('sha256', $t) : null;
}

function token_ok(array $r, ?string $h): bool
{
    return $h !== null && is_string($r['token_hash'] ?? null) && hash_equals($r['token_hash'], $h);
}

function after_work(?string $id): callable
{
    return function (bool $async) use ($id) {
        try {
            if ($id) {
                notify_request($id);
            }
            sweep($async ? 3 : 1);
        } catch (Throwable $e) {
            logev($id ?? '-', 'after', 'error', get_class($e));
        }
    };
}

function main(): void
{
    $loc = ($_POST['locale'] ?? '') === 'en' || str_contains((string)($_SERVER['HTTP_REFERER'] ?? ''), '/en/') ? 'en' : 'lv';
    $action = (string)($_POST['action'] ?? '');
    $nojs = $action === '' && !str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');   // JS sends Accept: application/json
    $out = fn(array $res, ?callable $after = null) => $nojs && !($res['ok'] ?? false) ? emit_page($res['error'], $loc, $after) : emit_json($res, $after);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        emit_json(fail('method'));
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($action !== '' && $origin === null) {   // browsers always send Origin on fetch POST
        logev('-', 'origin', 'no_origin');
        $out(fail('bad_origin'));
    }
    if ($origin !== null && !in_array(rtrim((string)$origin, '/'), (array)cfg('origins', []), true)) {
        logev('-', 'origin', 'bad_origin');
        $out(fail('bad_origin'));
    }
    $pm = ini_bytes((string)ini_get('post_max_size'));
    $cl = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($cl > 0 && (($pm > 0 && $cl > $pm) || (!$_POST && !$_FILES))) {
        logev('-', 'post', 'too_large', "cl=$cl");
        $out(fail('too_large'));
    }
    inbox();   // config check: throws -> 500 below

    if ($nojs || $action === 'create') {
        if (($_POST['website'] ?? '') !== '') {   // honeypot: look successful, store nothing
            logev('-', 'create', 'honeypot');
            $nojs ? emit(303, ['Location: ' . thanks($loc)], '') : emit_json(['ok' => true, 'id' => strtoupper(bin2hex(random_bytes(5))), 'status' => 'uploading', 'token' => bin2hex(random_bytes(32))]);
        }
        $res = do_create($_POST, $nojs, $loc);
        if (!$nojs || !$res['ok']) {
            $out($res, after_work(null));
        }
        // no-JS: whole form in one POST: store files, then finalize
        $id = $res['id'];
        $files = $_FILES['files'] ?? ['name' => [], 'tmp_name' => [], 'error' => [], 'size' => []];
        $names = is_array($files['name']) ? array_keys($files['name']) : [];
        $rejected = 0;
        $slot = 0;
        foreach ($names as $i) {
            $err = (int)$files['error'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $slot++;
            $tmp = (string)$files['tmp_name'][$i];
            if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $rejected++;
                continue;
            }
            $r2 = with_req($id, fn($d, $r) => ($e = upload_core($d, $slot, $tmp, (int)$files['size'][$i])) ? fail($e) : (req_save($d, $r) ? ['ok' => true] : fail('server')));
            if (!$r2['ok']) {
                $rejected++;
                logev($id, 'upload', $r2['error'], 'nojs');
            }
        }
        $fin = with_req($id, fn($d, $r) => finalize_core($d, $r, 0, $rejected));
        if (!$fin['ok']) {   // request with contact is saved: the sweep turns it into received + incomplete and notifies
            logev($id, 'finalize', $fin['error'], 'nojs');
            emit(303, ['Location: ' . thanks($loc)], '');
        }
        logev($id, 'finalize', 'ok', 'nojs files=' . $fin['files']);
        emit(303, ['Location: ' . thanks($loc)], '', after_work($id));
    }

    $id = (string)($_POST['id'] ?? '');
    if (!preg_match(ID_RE, $id)) {
        $out(fail('bad_request'));
    }
    $th = token_hash();

    if ($action === 'upload') {
        $n = (string)($_POST['n'] ?? '');
        $f = $_FILES['file'] ?? null;
        if (!preg_match('/^\d{1,2}$/', $n) || !$f || is_array($f['error'])) {
            $out(fail('bad_request'));
        }
        $err = (int)$f['error'];
        if ($err !== UPLOAD_ERR_OK) {
            $out(fail(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'file_too_large' : ($err === UPLOAD_ERR_NO_FILE || $err === UPLOAD_ERR_PARTIAL ? 'bad_request' : 'server')));
        }
        if (!is_uploaded_file((string)$f['tmp_name'])) {
            $out(fail('bad_request'));
        }
        $res = with_req($id, function ($dir, $r) use ($th, $n, $f) {
            if ($r['status'] !== 'uploading') {
                return fail('closed');   // late upload
            }
            if (!token_ok($r, $th)) {
                return fail('unauthorized');
            }
            if ($e = upload_core($dir, (int)$n, (string)$f['tmp_name'], (int)$f['size'])) {
                return fail($e);
            }
            return req_save($dir, $r) ? ['ok' => true, 'n' => (int)$n] : fail('server');
        });
        logev($id, 'upload', $res['ok'] ? 'ok' : $res['error'], 'n=' . $n . ' size=' . (int)$f['size']);
        $out($res);
    }

    if ($action === 'finalize') {
        $skipped = (int)($_POST['skipped'] ?? 0);
        $res = with_req($id, function ($dir, $r) use ($th, $skipped) {
            if ($r['status'] === 'received') {   // repeat finalize: 200 for the same token, never re-notifies
                return !empty($r['finalized']) && token_ok($r, $th) ? ['ok' => true, 'id' => $r['id'], 'status' => 'received', 'files' => count($r['files']), 'already' => true]
                    : fail(!empty($r['finalized']) ? 'unauthorized' : 'closed');
            }
            return token_ok($r, $th) ? finalize_core($dir, $r, $skipped, 0) : fail('unauthorized');
        });
        logev($id, 'finalize', $res['ok'] ? 'ok' : $res['error']);
        $out($res, $res['ok'] && empty($res['already']) ? after_work($id) : after_work(null));
    }
    $out(fail('bad_request'));
}

function thanks(string $loc): string
{
    $t = (array)cfg('thanks', []);
    return (string)($t[$loc] ?? ($loc === 'en' ? '/en/contact/thank-you/' : '/kontakti/paldies/'));
}

try {
    main();
} catch (Throwable $e) {
    logev('-', 'fatal', get_class($e), 'line=' . $e->getLine());
    $nojs = (string)($_POST['action'] ?? '') === '' && !str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $nojs ? emit_page('server', ($_POST['locale'] ?? '') === 'en' ? 'en' : 'lv') : emit_json(fail('server'));
}
