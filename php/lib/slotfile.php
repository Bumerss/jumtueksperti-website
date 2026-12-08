<?php
/* Stage 7B: reads the signed free-times file that bum-server uploads (server/slots/slots.py). Used by step C.
 * ok = at least one free start of any kind: 'slots' (visits) can be empty while a consultation list is not.
 * Offered starts may overlap each other: step C must check overlap with holds, not equal start times. */
declare(strict_types=1);

const SLOTS_MAX_BYTES = 256 * 1024;
const SLOTS_CONSULT = ['phone', 'video', 'onsite', 'full'];

/* Config keys with their per-key defaults (needs cfg() from util.php). */
function slots_cfg(): array
{
    return ['dir' => (string)cfg('slots_dir', ''), 'key' => (string)cfg('slots_key', ''),
        'max_age' => (int)cfg('slots_max_age', 7200), 'experts' => (array)cfg('experts', ['e1'])];
}

/* Failure result; logs at most once per hour per expert + reason (when util.php is loaded). Never the body. */
function slots_fail(string $id, string $reason, string $detail = ''): array
{
    try {
        $log = !function_exists('rate_hit') || rate_hit("slots|$id|$reason", 1);
    } catch (Throwable) {
        $log = true;
    }
    if ($log) {
        error_log("slots $id: $reason$detail");
    }
    return ['ok' => false, 'reason' => $reason];
}

/* "2027-01-11T05:00:00Z" -> timestamp, or null (no roll-over of impossible dates). */
function slots_time(mixed $s): ?int
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $s)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $s, new DateTimeZone('UTC'));
    $e = DateTimeImmutable::getLastErrors();
    return $d === false || ($e && ($e['warning_count'] || $e['error_count'])) ? null : $d->getTimestamp();
}

/* Valid, not too soon, sorted, one per start. A bad entry is dropped, not the file. */
function slots_entries(mixed $list, int $earliest): array
{
    $out = [];
    foreach (is_array($list) ? $list : [] as $s) {
        $start = is_array($s) ? slots_time($s['start'] ?? null) : null;
        $min = is_array($s) ? ($s['minutes'] ?? null) : null;
        if ($start !== null && is_int($min) && $min >= 15 && $min <= 480 && $start >= $earliest) {
            $out[$start] = ['start' => $s['start'], 'minutes' => $min];
        }
    }
    ksort($out);
    return array_values($out);
}

function slots_load(string $dir, string $id, string $key, int $now, int $maxAge): array
{
    if (!preg_match('/^[a-z0-9-]{1,32}$/D', $id)) {
        return slots_fail('?', 'bad_id');
    }
    $path = rtrim($dir, '/\\') . "/slots-$id.json";
    $raw = is_file($path) ? @file_get_contents($path, false, null, 0, SLOTS_MAX_BYTES + 1) : false;
    if ($raw === false) {
        return slots_fail($id, 'missing');
    }
    if (strlen($raw) > SLOTS_MAX_BYTES) {
        return slots_fail($id, 'too_big');
    }
    [$sig, $body] = explode("\n", $raw, 2) + [1 => null];
    if ($body === null || !preg_match('/^[0-9a-f]{64}$/D', $sig)) {
        return slots_fail($id, 'bad_format');
    }
    $key = trim($key);
    if (strlen($key) < 32) {
        return slots_fail($id, 'bad_sig', ' (slots_key missing or too short)');
    }
    if (!hash_equals(hash_hmac('sha256', $body, $key), $sig)) {
        return slots_fail($id, 'bad_sig');
    }
    $j = json_decode($body, true);
    if (!is_array($j)) {
        return slots_fail($id, 'bad_json');
    }
    if (($j['version'] ?? null) !== 1) {
        return slots_fail($id, 'version');
    }
    if (($j['expertId'] ?? null) !== $id) {
        return slots_fail($id, 'wrong_expert');
    }
    $gen = slots_time($j['generatedAt'] ?? null);
    if ($gen === null) {
        return slots_fail($id, 'bad_json');
    }
    if ($now - $gen > $maxAge) {
        return slots_fail($id, 'stale', ' ' . ($now - $gen) . ' s');
    }
    if ($gen > $now + 300) {
        return slots_fail($id, 'future');
    }
    $notice = $j['noticeMinutes'] ?? null;
    if (!is_int($notice) || $notice < 0 || $notice > 10080 || !is_array($j['slots'] ?? null)) {
        return slots_fail($id, 'bad_json');
    }
    $slots = slots_entries($j['slots'], $now + $notice * 60);
    $consult = [];
    foreach (SLOTS_CONSULT as $type) {
        $own = is_array($j['consultNotice'] ?? null) ? ($j['consultNotice'][$type] ?? null) : null;   // else the visit notice
        $own = is_int($own) && $own >= 0 && $own <= 10080 ? $own : $notice;
        $consult[$type] = slots_entries(is_array($j['consult'] ?? null) ? ($j['consult'][$type] ?? null) : null, $now + $own * 60);
    }
    if (!$slots && !array_filter($consult)) {
        return slots_fail($id, 'empty');
    }
    return ['ok' => true, 'slots' => $slots, 'consult' => $consult, 'generatedAt' => $gen, 'noticeMinutes' => $notice];
}
