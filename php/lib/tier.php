<?php
/* Stage 7A: "Kad?" choice -> price tier + withdrawal-waiver record. Pure functions (pricing_raw reads config only). */
declare(strict_types=1);

const WAIVER_VERSION = 1;   // bump with every wording change; the wording lives in 3 places: kontakti-request.html, tools/i18n/en.json, WAIVER_TEXT in lib/notify.php
const TRAINING = ['Apmācības un semināri', 'Training and seminars'];   // training variant has no "Kad?" (missing/unknown service = object)
const TIERS = ['steidzami', 'ekspress', 'standarta', 'elastigs'];

/* Exactly two formats are accepted: Y-m-d (canonical, <input type=date>) and d.m.Y. Returns Y-m-d or null. checkdate: no roll-over. */
function parse_date(string $s): ?string
{
    $s = trim($s);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $s, $m)) {
        [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } else {
        return null;
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

/* Whole days from today to $date (both Y-m-d, built in UTC: no DST error). */
function lead_days(string $date, DateTimeImmutable $today): int
{
    $utc = new DateTimeZone('UTC');
    $a = new DateTimeImmutable($date . ' 00:00:00', $utc);
    $b = new DateTimeImmutable($today->format('Y-m-d') . ' 00:00:00', $utc);
    return intdiv($a->getTimestamp() - $b->getTimestamp(), 86400);
}

/* Raw POST/field values may be arrays: anything but a string is empty. */
function str1(mixed $v): string
{
    return is_string($v) ? $v : '';
}

function is_training(array $f): bool
{
    return in_array(str1($f['service'] ?? ''), TRAINING, true);
}

function waiver_needed(array $f, DateTimeImmutable $today): bool
{
    $w = str1($f['when'] ?? '');
    if ($w === 'asap' || $w === 'flex') {
        return true;
    }
    $d = $w === 'date' ? parse_date(str1($f['preferredDate'] ?? '')) : null;
    return $d !== null && lead_days($d, $today) <= 14;
}

/* Raw pricing keys from config.php (missing keys -> defaults in pricing_norm). */
function pricing_raw(): array
{
    return ['show_prices' => cfg('show_prices', false), 'price_table_version' => cfg('price_table_version', 1),
        'prices' => cfg('prices', []), 'tier_days' => cfg('tier_days', [])];
}

/* Merges per key, validates; never throws. Bad values -> defaults / hidden + error_log (key names only). */
function pricing_norm(array $raw): array
{
    $td = is_array($raw['tier_days'] ?? null) ? $raw['tier_days'] : [];
    $a = $td['steidzami_max'] ?? 1;
    $b = $td['ekspress_max'] ?? 5;
    if (!is_int($a) || !is_int($b) || $a < 0 || $a >= $b) {
        error_log('tier: invalid tier_days, using defaults 1/5');
        [$a, $b] = [1, 5];
    }
    $pr = is_array($raw['prices'] ?? null) ? $raw['prices'] : [];
    $prices = [];
    $bad = [];
    foreach (TIERS as $t) {
        $v = $pr[$t] ?? null;
        $prices[$t] = is_int($v) || is_float($v) ? $v : null;
        if ($prices[$t] === null) {
            $bad[] = "prices.$t";
        }
    }
    $show = ($raw['show_prices'] ?? false) === true;
    if ($show && $bad) {
        error_log('show_prices=true but ' . implode(', ', $bad) . ' are null; falling back to show_prices=false');
        $show = false;
    }
    $ver = $raw['price_table_version'] ?? 1;
    if (is_string($ver) && ctype_digit($ver)) {
        $ver = (int)$ver;
    }
    if (!is_int($ver) || $ver < 1) {
        error_log('tier: invalid price_table_version, using 1');
        $ver = 1;
    }
    return ['show' => $show, 'version' => $ver, 'prices' => $prices,
        'steidzami_max' => $a, 'ekspress_max' => $b];
}

/* Validation of the raw POST for the object variant: error code or null. */
function when_error(array $p, DateTimeImmutable $today, array $cfg): ?string
{
    if (in_array(trim(str1($p['service'] ?? '')), TRAINING, true)) {
        return null;
    }
    $w = str1($p['when'] ?? '');
    if (!in_array($w, ['asap', 'date', 'flex'], true)) {
        return 'when_required';
    }
    $f = ['when' => $w];
    if ($w === 'date') {
        $d = parse_date(str1($p['preferredDate'] ?? ''));
        if ($d === null || ($n = lead_days($d, $today)) < 0 || $n > 90) {
            return 'date_invalid';
        }
        $f['preferredDate'] = $d;
    }
    if (waiver_needed($f, $today) && str1($p['waiver'] ?? '') !== '1') {
        return 'waiver_required';
    }
    $pv = str1($p['priceTableVersion'] ?? '');
    if ($cfg['show'] && $pv !== (string)$cfg['version']) {
        error_log('price_changed: form v=' . (ctype_digit($pv) ? substr($pv, 0, 6) : 'none') . ' config v=' . $cfg['version']);
        return 'price_changed';
    }
    return null;
}

/* $f = cleaned fields, $cfg = pricing_norm(). Null for training or without "when". */
function tier(array $f, DateTimeImmutable $today, array $cfg): ?array
{
    if (is_training($f)) {
        return null;
    }
    $w = str1($f['when'] ?? '');
    if ($w === 'asap') {
        $t = 'steidzami';
    } elseif ($w === 'flex') {
        $t = 'elastigs';
    } elseif ($w === 'date') {   // preferredDate is read only here; a stray one with asap/flex is ignored
        $d = parse_date(str1($f['preferredDate'] ?? ''));
        if ($d === null) {
            return null;
        }
        $n = lead_days($d, $today);
        $t = $n <= ($cfg['steidzami_max'] ?? 1) ? 'steidzami' : ($n <= ($cfg['ekspress_max'] ?? 5) ? 'ekspress' : 'standarta');
    } else {
        return null;
    }
    $show = !empty($cfg['show']);
    $o = ['tier' => $t, 'priceShown' => $show ? $cfg['prices'][$t] : null, 'priceTableVersion' => $show ? $cfg['version'] : null];
    if (waiver_needed($f, $today) && ($f['waiver'] ?? '') === '1') {
        $o['waiver'] = ['v' => WAIVER_VERSION, 'needed' => true];
    }
    return $o;
}
