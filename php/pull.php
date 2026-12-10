<?php
/*
 * Request inbox for the SiteNote server (stage 4; deploy: public_html/php/pull.php). SiteNote pulls, nothing is pushed.
 *
 *   GET  pull.php?list                 -> {"items":[{"id","received"}]}  received (incl. incomplete) only, oldest first, max 500
 *   GET  pull.php?id=<ID>              -> request in the SiteNote format + raw "fields" + file manifest + lines 1.1-1.15
 *   GET  pull.php?id=<ID>&n=<1..max>   -> the file, streamed
 *   GET  pull.php?building=<14 digits> -> {"vzd","lines"} lines 1.1-1.15 for a building the expert picked on the phone (no request)
 *   POST pull.php?delete=<ID>          -> body: JSON manifest [{"n","sha256"}] = the full file list; 200 also when already gone
 *
 * Every call needs X-Intake-Key (only its SHA-256 is in the config: key_sha256). 401s are rate limited (a valid key never is).
 * Locks and the store layout come from lib/util.php (stage 2). Logs and error_log carry no customer data.
 * Failsafe: lookup.db missing, busy or broken -> the request is still served with "vzd":"nav pieejams".
 */
declare(strict_types=1);

require __DIR__ . '/lib/util.php';
require __DIR__ . '/lib/notify.php';

ini_set('display_errors', '0');
ini_set('zlib.output_compression', '0');   // never gzip: Content-Length must be exact and files are binary
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}
ignore_user_abort(true);
@set_time_limit(20);

const MAX_JSON = 65536;

function out(int $code, array $data): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    nocache();
    $s = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo $s === false ? '{"error":"server"}' : $s;
    exit;
}

function nocache(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
}

/* error code of a util.php fail() answer -> HTTP status */
function status_of(array $res): int
{
    return match ($res['error'] ?? 'server') {
        'not_found' => 404, 'busy' => 503, 'not_received' => 409, 'manifest' => 409, 'notify_pending' => 409, 'bad_request' => 400, default => 500,
    };
}

/* Labels the form stores (LV and EN) -> SiteNote codes. null = unknown label. */
const SERVICE_MAP = [
    'Tehniskā apsekošana' => 'apsekosana', 'Technical inspection' => 'apsekosana',
    'Apsekošana pirms iegādes' => 'pirkums', 'Pre-purchase inspection' => 'pirkums',
    'Noplūdes un mitrums' => 'tek', 'Leaks and moisture' => 'tek',
    'Uzraudzība un kvalitātes kontrole' => 'uzraudziba', 'Supervision and quality control' => 'uzraudziba',
    'Projekti un mezglu izstrāde' => 'cits', 'Design review and detail development' => 'cits',
    'Darbu apjomi un tāmes' => 'cits', 'Quantities and cost estimates' => 'cits',
    'Jumta drošības sistēmas' => 'cits', 'Roof safety systems' => 'cits',
    'Konsultācija' => 'cits', 'Consultation' => 'cits',
    'Apmācības un semināri' => 'cits', 'Training and seminars' => 'cits',
    'Cits jautājums' => 'cits', 'Other question' => 'cits',
];
const URGENCY_MAP = [
    'Steidzami — aktīva noplūde vai bojājums' => 'now', 'Urgent — active leak or damage' => 'now',
    'Tuvāko 2 nedēļu laikā' => 'deadline', 'Within the next 2 weeks' => 'deadline',
    'Plānoju, nav steidzami' => 'planned', 'Planning ahead, not urgent' => 'planned',
];
const TYPE_MAP = [
    'Privātmāja' => 'privatmaja', 'Private house' => 'privatmaja',
    'Daudzdzīvokļu nams' => 'daudzdzivoklu', 'Apartment building' => 'daudzdzivoklu',
    'Komercēka vai birojs' => 'komerc', 'Commercial building or office' => 'komerc',
    'Ražošanas vai noliktavas ēka' => 'cits', 'Industrial or warehouse building' => 'cits',
    'Vēsturiska vai sakrāla ēka' => 'cits', 'Historic or sacred building' => 'cits',
    'Cita' => 'cits', 'Other' => 'cits',
];

const ROLE_MAP = [
    'Īpašnieks' => 'ipasnieks', 'Owner' => 'ipasnieks',
    'Pircējs' => 'pircejs', 'Buyer' => 'pircejs',
    'Pārvaldnieks' => 'parvaldnieks', 'Manager' => 'parvaldnieks',
    'Cits' => 'cits', 'Other' => 'cits',
];
const RENOV_MAP = ['Nē' => 'no', 'No' => 'no', 'Jā' => 'yes', 'Yes' => 'yes', 'Nezinu' => 'unknown', 'Not sure' => 'unknown'];

/* request.json -> SiteNote format. Pure function; fields stay raw in "fields". */
function translate(array $r): array
{
    $f = is_array($r['fields'] ?? null) ? $r['fields'] : [];
    $created = (int)($r['created'] ?? 0);
    $fallback = [];
    $svc = SERVICE_MAP[(string)($f['service'] ?? '')] ?? null;
    if ($svc === null) {
        $svc = 'cits';
        $fallback[] = 'service';
    }
    $when = (string)($f['when'] ?? '');
    $prefDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['preferredDate'] ?? '')) ? (string)$f['preferredDate'] : '';
    $newWhen = $when === 'asap' || $when === 'flex' || ($when === 'date' && $prefDate !== '');   // stage 7A fields win over the old label
    $urg = $newWhen ? ['asap' => 'now', 'date' => 'deadline', 'flex' => 'planned'][$when] : (URGENCY_MAP[(string)($f['urgency'] ?? '')] ?? null);
    if ($urg === null) {
        $urg = 'planned';
        $fallback[] = 'urgency';
    }
    $type = TYPE_MAP[(string)($f['buildingType'] ?? '')] ?? null;
    if ($type === null && ($f['buildingType'] ?? '') !== '') {
        $type = 'cits';
        $fallback[] = 'buildingType';
    }
    $role = ROLE_MAP[(string)($f['role'] ?? '')] ?? null;
    if ($role === null && ($f['role'] ?? '') !== '') {
        $fallback[] = 'role';   // unknown label: omitted
    }
    $renov = null;
    $rk = RENOV_MAP[(string)($f['renovated'] ?? '')] ?? null;
    if ($rk === null && ($f['renovated'] ?? '') !== '') {
        $fallback[] = 'renovated';
    }
    if ($rk === 'no') {
        $renov = 'Nav veikta';
    } elseif ($rk === 'yes') {   // the year only counts after "Jā"
        $renov = preg_match('/^\d{4}$/', (string)($f['renovYear'] ?? '')) ? (string)$f['renovYear'] : 'Ir veikta, gads nav zināms';
    }
    if ($fallback) {
        error_log('pull.php: mapping fallback id=' . $r['id'] . ' fields=' . implode(',', $fallback));   // label text itself is not logged
    }
    $files = [];
    foreach ((array)($r['files'] ?? []) as $x) {
        $files[] = ['n' => (int)$x['n'], 'name' => (string)$x['name'], 'size' => (int)$x['size'], 'sha256' => (string)$x['sha256']];
    }
    $o = [
        'id' => $r['id'],
        'received' => gmdate('Y-m-d\TH:i:s\Z', $created),
        'service' => $svc,
        'urgency' => $urg,
        'contact' => ['name' => (string)($r['contact']['name'] ?? ''), 'phone' => (string)($r['contact']['phone'] ?? ''), 'email' => (string)($r['contact']['email'] ?? '')],
        'location' => (string)($f['location'] ?? ''),
        'message' => (string)($f['description'] ?? ''),
        'photos' => count($files),
        'files' => $files,
        'incomplete' => !empty($r['flags']['incomplete']),
        'notifyPending' => !empty($r['flags']['notify_pending']),
        'locale' => (string)($r['locale'] ?? ''),
    ];
    if ($urg === 'deadline') {
        $o['deadline'] = $newWhen ? $prefDate : gmdate('Y-m-d', $created + 14 * 86400);
    }
    $t = is_array($r['tier'] ?? null) ? $r['tier'] : [];
    if (is_string($t['tier'] ?? null) && $t['tier'] !== '') {
        $o['tier'] = $t['tier'];
    }
    if (isset($t['priceTableVersion']) && is_numeric($t['priceShown'] ?? null)) {   // only while prices are on
        $o['price'] = ['shown' => $t['priceShown'] + 0, 'version' => (int)$t['priceTableVersion']];
    }
    if ($type !== null) {
        $o['buildingType'] = $type;
    }
    if ($role !== null) {
        $o['role'] = $role;
    }
    if ($renov !== null) {
        $o['renovation'] = $renov;
    }
    foreach (['addressCad', 'buildingCad', 'clientArea', 'clientFloors', 'clientYear'] as $k) {
        if (($f[$k] ?? '') !== '') {
            $o[$k] = (string)$f[$k];
        }
    }
    if (isset($f['vzdConfirmed']) && in_array((string)$f['vzdConfirmed'], ['0', '1'], true)) {
        $o['vzdConfirmed'] = (int)$f['vzdConfirmed'];
    }
    if ($fallback) {
        $o['mappingFallback'] = true;
    }
    $o['fields'] = $f;
    return $o;
}

/* Lines 1.1-1.15 from VZD by building cadastre number; lat/lon from the address list. The client's own corrections win and are marked "Klients". */
function enrich(array $r, string $dbPath): array
{
    $cad = (string)($r['buildingCad'] ?? '');
    $b = null;
    $folios = $owners = $parcels = [];
    $vzd = 'nav kadastra';
    if (preg_match('/^\d{14}$/', $cad)) {
        try {
            $db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(3000);
            $db->enableExceptions(true);
            $q = $db->prepare('SELECT * FROM buildings WHERE cad = :c');
            $q->bindValue(':c', $cad);
            $b = $q->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
            $q = $db->prepare('SELECT DISTINCT pro_cad, folio FROM prop_bld WHERE bld_cad = :c');
            $q->bindValue(':c', $cad);
            $props = [];
            for ($res = $q->execute(); $row = $res->fetchArray(SQLITE3_ASSOC);) {
                $props[] = $row['pro_cad'];
                if ($row['folio'] !== null && $row['folio'] !== '') {
                    $folios[$row['folio']] = true;
                }
            }
            $props = array_slice(array_unique($props), 0, 500);
            if ($props) {
                $marks = implode(',', array_fill(0, count($props), '?'));
                $q = $db->prepare("SELECT DISTINCT person FROM owners WHERE obj_cad IN ($marks)");
                foreach ($props as $i => $p) {
                    $q->bindValue($i + 1, $p);
                }
                for ($res = $q->execute(); $row = $res->fetchArray(SQLITE3_NUM);) {
                    $owners[$row[0]] = true;
                }
                $q = $db->prepare("SELECT DISTINCT p.cad, p.area FROM prop_parcel pp JOIN parcels p ON p.cad = pp.parcel_cad WHERE pp.pro_cad IN ($marks)");
                foreach ($props as $i => $p) {
                    $q->bindValue($i + 1, $p);
                }
                for ($res = $q->execute(); $row = $res->fetchArray(SQLITE3_ASSOC);) {
                    $parcels[$row['cad']] = $row['area'];
                }
            }
            $db->close();
            $vzd = $b ? 'ok' : 'nav atrasts';
        } catch (Throwable $e) {
            error_log('pull.php: lookup.db ' . get_class($e));
            $b = null;
            $folios = $owners = $parcels = [];
            $vzd = 'nav pieejams';
        }
    }
    // Coordinates (stage 6): own connection + own try/catch, outside the 14-digit gate; a DB without the columns loses only these.
    $coordCad = (string)($r['addressCad'] ?? '');
    if ($coordCad === '') {
        $coordCad = preg_match('/^\d{14}$/', $cad) ? $cad : substr($cad, 0, 11);   // buildingCad, else its parcel
    }
    if (preg_match('/^\d{11}(\d{3})?$/', $coordCad)) {
        try {
            $db2 = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
            $db2->busyTimeout(3000);
            $db2->enableExceptions(true);
            $q = $db2->prepare('SELECT lat, lon FROM addresses WHERE obj_cad = :c AND lat IS NOT NULL ORDER BY id LIMIT 1');
            $q->bindValue(':c', $coordCad);
            if ($row = $q->execute()->fetchArray(SQLITE3_ASSOC)) {
                $r['lat'] = sprintf('%.6f', $row['lat']);
                $r['lon'] = sprintf('%.6f', $row['lon']);
            }
            $db2->close();
        } catch (Throwable $e) {
            error_log('pull.php: coords ' . get_class($e));
        }
    }
    $num = fn($v) => $v === null || $v === '' ? null : rtrim(rtrim(number_format((float)$v, 1, ',', ' '), '0'), ',');
    $auto = fn($v) => $v === null || $v === '' ? null : ['value' => mb_substr((string)$v, 0, 200), 'source' => 'Automātiski'];
    $client = fn($v) => $v === null || $v === '' ? null : ['value' => mb_substr((string)$v, 0, 200), 'source' => 'Klients'];
    $floors = null;
    if ($b && $b['floors'] !== null && $b['floors'] !== '') {
        $floors = $b['floors'] . ((int)($b['under'] ?? 0) > 0 ? ' + ' . $b['under'] . ' pazemes' : '');
    }
    $parcelArea = $parcels ? implode('; ', array_map(fn($a) => $num($a) . ' m²', array_values($parcels))) : null;
    $lines = [
        '1.1' => $b ? $auto(trim(($b['use_id'] ?? '') . ' ' . ($b['use_name'] ?? ''))) : null,
        '1.2' => $b ? $auto($b['constr_area'] !== null ? $num($b['constr_area']) . ' m²' : null) : null,
        '1.3' => null,
        '1.4' => isset($r['clientArea']) ? $client($r['clientArea'] . ' m²') : ($b ? $auto($b['area'] !== null ? $num($b['area']) . ' m²' : null) : null),
        '1.5' => isset($r['clientFloors']) ? $client($r['clientFloors']) : $auto($floors),
        '1.6' => $b ? $auto($cad) : null,
        '1.7' => $auto($parcelArea),
        '1.8' => $auto($owners ? implode(', ', array_keys($owners)) : null),
        '1.9' => ($r['role'] ?? '') === 'pircejs' ? $client($r['contact']['name'] ?? '') : null,   // owners and managers: the report prints "-"
        '1.10' => null,
        '1.11' => null,
        '1.12' => isset($r['clientYear']) ? $client($r['clientYear']) : ($b ? $auto($b['exploit_year']) : null),
        '1.13' => null,
        '1.14' => isset($r['renovation']) ? $client($r['renovation']) : null,
        '1.15' => $b ? $auto($b['survey_date']) : null,
    ];
    $r['lines'] = array_filter($lines, fn($v) => $v !== null);
    $r['vzd'] = $vzd;
    $r['vzdUseName'] = $b['use_name'] ?? null;
    $r['folio'] = $folios ? mb_substr(implode(', ', array_keys($folios)), 0, 100) : null;
    $r['roof'] = $b && ($b['roof_mat'] ?? '') !== '' ? trim($b['roof_mat'] . ' ' . ($b['roof_year'] ?? '')) : null;
    return $r;
}

function action_list(): never
{
    try {
        sweep(1);   // retries notify_pending, turns abandoned uploads into received + incomplete, clears .del-* leftovers
    } catch (Throwable $e) {
        error_log('pull.php: sweep ' . get_class($e));
    }
    $items = [];
    foreach (array_slice(@scandir(inbox() . '/requests') ?: [], 0, 2000) as $id) {
        if (!preg_match(ID_RE, $id)) {
            continue;
        }
        $res = with_req($id, fn($d, $r) => $r['status'] === 'received' ? ['ok' => true, 't' => (int)($r['created'] ?? 0)] : fail('not_received'));
        if ($res['ok'] ?? false) {
            $items[] = ['id' => $id, 't' => $res['t']];
        }
    }
    usort($items, fn($a, $b) => [$a['t'], $a['id']] <=> [$b['t'], $b['id']]);
    out(200, ['items' => array_map(fn($i) => ['id' => $i['id'], 'received' => gmdate('Y-m-d\TH:i:s\Z', $i['t'])], array_slice($items, 0, 500))]);
}

function action_get(string $id): never
{
    $res = with_req($id, fn($d, $r) => $r['status'] === 'received' ? ['ok' => true, 'r' => $r] : fail('not_received'));
    if (!($res['ok'] ?? false)) {
        out(status_of($res), ['error' => $res['error'] ?? 'server']);
    }
    $o = enrich(translate($res['r']), (string)cfg('lookup_db', ''));   // outside the lock
    $s = json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($s === false || strlen($s) > MAX_JSON - 1024) {
        unset($o['fields']);   // raw copy is optional; the rest is capped field by field
        $s = json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    if ($s === false || strlen($s) > MAX_JSON) {
        error_log('pull.php: response too large');
        out(500, ['error' => 'too_large']);
    }
    out(200, $o);
}

function action_file(string $id, string $nRaw): never
{
    $max = (int)cfg('max_files', 20);
    if (!preg_match('/^\d{1,2}$/', $nRaw) || (int)$nRaw < 1 || (int)$nRaw > $max) {
        out(400, ['error' => 'bad_request']);
    }
    $n = (int)$nRaw;
    $res = with_req($id, function ($dir, $r) use ($n) {
        if ($r['status'] !== 'received') {
            return fail('not_received');
        }
        foreach ((array)($r['files'] ?? []) as $x) {
            if ((int)$x['n'] === $n && preg_match('/^\d{2}\.(jpg|png|pdf|heic)$/', (string)$x['name'])) {
                $fh = @fopen($dir . '/files/' . $x['name'], 'rb');
                return $fh ? ['ok' => true, 'fh' => $fh] : fail('not_found');
            }
        }
        return fail('not_found');
    });
    if (!($res['ok'] ?? false)) {
        out(status_of($res), ['error' => $res['error'] ?? 'server']);
    }
    $fh = $res['fh'];   // lock released; an open handle survives a concurrent delete
    $st = fstat($fh);
    @set_time_limit(120);
    ignore_user_abort(false);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code(200);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . (int)$st['size']);
    header('Content-Disposition: attachment; filename="file"');
    nocache();
    $left = (int)$st['size'];
    while ($left > 0 && !feof($fh) && !connection_aborted()) {
        $chunk = fread($fh, min(65536, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        flush();
    }
    fclose($fh);
    exit;
}

function action_delete(string $id): never
{
    $raw = (string)file_get_contents('php://input', false, null, 0, MAX_JSON + 1);
    $m = strlen($raw) <= MAX_JSON ? json_decode($raw, true) : null;
    if (is_array($m) && isset($m['files']) && is_array($m['files'])) {
        $m = $m['files'];
    }
    $want = [];
    $okBody = is_array($m);
    foreach ($okBody ? $m : [] as $x) {
        if (!is_array($x) || !is_int($x['n'] ?? null) || !is_string($x['sha256'] ?? null) || isset($want[$x['n']])) {
            $okBody = false;
            break;
        }
        $want[$x['n']] = strtolower($x['sha256']);
    }
    if (!$okBody) {
        out(400, ['error' => 'bad_request']);
    }
    $del = inbox() . '/requests/.del-' . $id;
    $res = with_req($id, function ($dir, $r) use ($want, $del) {
        if ($r['status'] !== 'received') {
            return fail('not_received');
        }
        $have = [];
        foreach ((array)($r['files'] ?? []) as $x) {
            $have[(int)$x['n']] = strtolower((string)$x['sha256']);
        }
        ksort($have);
        ksort($want);
        if ($have !== $want) {   // exact: no subset, no extras
            return fail('manifest');
        }
        $pending = !empty($r['flags']['notify_pending']);
        if ($pending && time() - (int)($r['received_at'] ?? $r['created'] ?? 0) <= (int)cfg('notify_grace', 7200)) {
            return fail('notify_pending');
        }
        if (is_dir($del)) {
            rrmdir($del);   // stale leftover of an earlier run
        }
        if (!@rename($dir, $del)) {   // atomic: the request is either complete here or gone
            error_log('pull.php: rename failed');
            return fail('server');
        }
        return ['ok' => true, 'emailNotSent' => $pending];
    });
    if (($res['error'] ?? '') === 'not_found' && !is_dir(req_dir($id))) {
        out(200, ['ok' => true, 'gone' => true]);   // already deleted: safe to repeat
    }
    if (!($res['ok'] ?? false)) {
        out(status_of($res), ['error' => $res['error'] ?? 'server']);
    }
    rrmdir($del);
    if (is_dir(req_dir($id))) {
        out(500, ['error' => 'server']);
    }
    logev($id, 'pull', 'deleted', $res['emailNotSent'] ? 'mail_pending' : '');
    out(200, ['ok' => true, 'emailNotSent' => $res['emailNotSent']]);
}

/* Lines for a project the expert made on the phone: same enrich() as a request, without client answers. */
function action_building(string $cad): never
{
    if (!preg_match('/^\d{14}$/', $cad)) {
        out(400, ['error' => 'bad_request']);
    }
    $o = enrich(['buildingCad' => $cad], (string)cfg('lookup_db', ''));
    out(200, ['vzd' => $o['vzd'], 'lines' => (object)$o['lines']]);
}

function authorize(): void
{
    $hash = (string)cfg('key_sha256', '');
    if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
        error_log('pull.php: config missing');
        out(500, ['error' => 'config']);
    }
    $allowed = (array)cfg('allowed_ips', []);
    if ($allowed && !in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed, true)) {
        out(403, ['error' => 'address']);
    }
    $key = (string)($_SERVER['HTTP_X_INTAKE_KEY'] ?? '');
    if ($key !== '' && hash_equals($hash, hash('sha256', $key))) {
        return;   // a valid key is never rate limited
    }
    if (!rate_hit('pull401:' . ($_SERVER['REMOTE_ADDR'] ?? ''), (int)cfg('pull_401_limit', 20), 900)) {
        out(429, ['error' => 'rate_limited']);
    }
    out(401, ['error' => 'key']);
}

function main(): void
{
    nocache();
    inbox();   // config check: throws -> 500 below
    authorize();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'POST') {
        out(405, ['error' => 'method']);
    }
    if ($method === 'GET' && isset($_GET['list'])) {
        action_list();
    }
    if ($method === 'GET' && isset($_GET['building'])) {
        action_building((string)$_GET['building']);
    }
    $id = (string)($_GET['id'] ?? $_GET['delete'] ?? '');
    if (!preg_match(ID_RE, $id)) {
        out(400, ['error' => 'bad_request']);
    }
    if ($method === 'POST' && isset($_GET['delete'])) {
        action_delete($id);
    }
    if ($method === 'GET' && isset($_GET['id'])) {
        isset($_GET['n']) ? action_file($id, (string)$_GET['n']) : action_get($id);
    }
    out(405, ['error' => 'method']);
}

try {
    main();
} catch (Throwable $e) {
    error_log('pull.php: ' . get_class($e) . ' line ' . $e->getLine());
    out(500, ['error' => 'server']);
}
