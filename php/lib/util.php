<?php
/* Helpers for pieteikums.php: config, locks, atomic JSON, rate limit, file checks, request store. */
declare(strict_types=1);

const ID_RE = '/^[A-F0-9]{10}$/';

if (!function_exists('mb_substr')) {   // mbstring missing: byte-based fallback (json_encode substitutes broken UTF-8)
    function mb_substr(string $s, int $a, ?int $l = null): string { return substr($s, $a, $l); }
    function mb_strlen(string $s): int { return strlen($s); }
}

function cfg(string $k, mixed $d = null): mixed
{
    static $c = null;
    if ($c === null) {
        $p = getenv('JEB_CONFIG') ?: dirname(__DIR__, 3) . '/jeb-private/config.php';
        $c = is_file($p) ? require $p : [];
        if (!is_array($c)) {
            $c = [];
        }
    }
    return $c[$k] ?? $d;
}

function inbox(): string
{
    $d = rtrim((string)cfg('inbox', ''), '/\\');
    if ($d === '' || strlen((string)cfg('hmac_key', '')) < 16) {
        throw new RuntimeException('config');
    }
    return $d;
}

function hm(string $s): string
{
    return hash_hmac('sha256', $s, (string)cfg('hmac_key', ''));
}

function ensure_dir(string $d): void
{
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
        throw new RuntimeException('mkdir');
    }
}

function req_dir(string $id): string
{
    if (!preg_match(ID_RE, $id)) {
        throw new RuntimeException('bad id');
    }
    return inbox() . '/requests/' . $id;
}

function ini_bytes(string $v): int
{
    $n = (int)$v;
    return match (strtoupper(substr(trim($v), -1))) {
        'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n,
    };
}

/* Log: request ID, step, code, hashed IP only; never contact data. */
function logev(string $id, string $step, string $code, string $extra = ''): void
{
    try {
        $d = inbox() . '/log';
        ensure_dir($d);
        $f = $d . '/pieteikums.log';
        if (@filesize($f) > 5 << 20) {
            @rename($f, $f . '.1');
        }
        $ip = substr(hm('ip:' . ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 10);
        @file_put_contents($f, gmdate('c') . " $id $step $code $ip $extra\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable) {
    }
}

/* Exclusive flock on a lock file. Polls so it never hangs; checks the file was not replaced or deleted meanwhile. */
function lock_open(string $path, float $wait = 10.0)
{
    $end = microtime(true) + $wait;
    do {
        $fh = @fopen($path, 'c');
        if (!$fh) {
            return false;
        }
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            $a = fstat($fh);
            $b = @stat($path);
            if ($b && $a['ino'] === $b['ino']) {
                return $fh;
            }
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        usleep(20000);
    } while (microtime(true) < $end);
    return false;
}

function lock_close($fh): void
{
    if ($fh) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function jread(string $f): ?array
{
    $s = @file_get_contents($f);
    $j = $s === false ? null : json_decode($s, true);
    return is_array($j) ? $j : null;
}

/* temp file + fsync + rename */
function jwrite(string $f, array $d): bool
{
    $s = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $t = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $h = $s === false ? false : @fopen($t, 'wb');
    if (!$h) {
        return false;
    }
    $ok = fwrite($h, $s) === strlen($s) && fflush($h) && (!function_exists('fsync') || fsync($h));
    fclose($h);
    if (!$ok || !@rename($t, $f)) {
        @unlink($t);
        return false;
    }
    return true;
}

function rrmdir(string $d): void
{
    foreach (@scandir($d) ?: [] as $e) {
        if ($e !== '.' && $e !== '..') {
            is_dir("$d/$e") && !is_link("$d/$e") ? rrmdir("$d/$e") : @unlink("$d/$e");
        }
    }
    @rmdir($d);
}

/* Fixed-window counter keyed by HMAC (no raw IP or e-mail on disk). false = limit reached. */
function rate_hit(string $key, int $limit, int $win = 3600): bool
{
    $dir = inbox() . '/rate';
    ensure_dir($dir);
    $b = $dir . '/' . hm($key);
    $f = $b . '.json';
    $l = lock_open($b . '.lock', 3.0);
    if (!$l) {
        return true;   // fail open: availability over strictness
    }
    $d = jread($f) ?? ['w' => 0, 'c' => 0];
    if (time() - (int)$d['w'] >= $win) {
        $d = ['w' => time(), 'c' => 0];
    }
    $ok = $d['c'] < $limit;
    if ($ok) {
        $d['c']++;
        jwrite($f, $d);
    }
    lock_close($l);
    return $ok;
}

function disk_ok(): bool
{
    $f = @disk_free_space(inbox());
    return $f === false || $f >= (float)cfg('disk_reserve', 500 << 20);
}

/* Type by magic bytes only: jpg png pdf heic, else null. The file is never decoded. */
function sniff(string $path): ?string
{
    $h = @fopen($path, 'rb');
    $b = $h ? (string)fread($h, 16) : '';
    if ($h) {
        fclose($h);
    }
    return match (true) {
        strncmp($b, "\xFF\xD8\xFF", 3) === 0 => 'jpg',
        strncmp($b, "\x89PNG\r\n\x1A\n", 8) === 0 => 'png',
        strncmp($b, '%PDF-', 5) === 0 => 'pdf',
        strlen($b) >= 12 && substr($b, 4, 4) === 'ftyp' && in_array(substr($b, 8, 4), ['heic', 'heix', 'mif1'], true) => 'heic',
        default => null,
    };
}

/* Files folder: slot => [name, size, mtime] for names like 03.jpg only. */
function scan_files(string $dir): array
{
    $out = [];
    foreach (@scandir($dir . '/files') ?: [] as $e) {
        if (preg_match('/^(\d{2})\.(jpg|png|pdf|heic)$/', $e, $m)) {
            $p = $dir . '/files/' . $e;
            $s = (int)$m[1];
            $mt = (int)@filemtime($p);
            if (!isset($out[$s]) || $mt >= $out[$s]['mtime']) {
                if (isset($out[$s])) {
                    @unlink($dir . '/files/' . $out[$s]['name']);
                }
                $out[$s] = ['name' => $e, 'size' => (int)@filesize($p), 'mtime' => $mt];
            } else {
                @unlink($p);
            }
        }
    }
    ksort($out);
    return $out;
}

/* File list for finalize / expiry: only listed files count; everything else in files/ is deleted. */
function list_files(string $dir): array
{
    $max = (int)cfg('max_files', 20);
    $list = [];
    foreach (scan_files($dir) as $s => $f) {
        if ($s < 1 || $s > $max) {
            continue;
        }
        $list[] = ['n' => $s, 'name' => $f['name'], 'size' => $f['size'], 'sha256' => (string)hash_file('sha256', $dir . '/files/' . $f['name'])];
    }
    $keep = array_column($list, 'name');
    foreach (@scandir($dir . '/files') ?: [] as $e) {
        if ($e !== '.' && $e !== '..' && !in_array($e, $keep, true)) {
            @unlink($dir . '/files/' . $e);
        }
    }
    return $list;
}

function req_load(string $dir): ?array
{
    return jread($dir . '/request.json');
}

function req_save(string $dir, array $r): bool
{
    $r['updated'] = time();
    return jwrite($dir . '/request.json', $r);
}

function fail(string $code): array
{
    return ['ok' => false, 'error' => $code];
}

/* Run $fn($dir, $r) under the request lock (after the 1 h abandoned-upload check). Upload/finalize use only this lock. */
function with_req(string $id, callable $fn): array
{
    $dir = req_dir($id);
    if (!is_dir($dir)) {
        return fail('not_found');
    }
    $l = lock_open($dir . '/request.lock');
    if (!$l) {
        return fail(is_dir($dir) ? 'busy' : 'not_found');
    }
    try {
        $r = req_load($dir);
        if (!$r) {
            return fail('not_found');
        }
        expire_if_due($dir, $r);
        return $fn($dir, $r);
    } finally {
        lock_close($l);
    }
}

/* uploading and quiet for incomplete_after seconds -> received + incomplete, token cleared, notify pending. */
function expire_if_due(string $dir, array &$r): void
{
    if ($r['status'] !== 'uploading' || time() - (int)($r['updated'] ?? 0) <= (int)cfg('incomplete_after', 3600)) {
        return;
    }
    $r['status'] = 'received';
    $r['finalized'] = false;
    $r['received_at'] = time();
    $r['token_hash'] = null;
    $r['flags']['incomplete'] = true;
    $r['flags']['notify_pending'] = true;
    $r['files'] = list_files($dir);
    req_save($dir, $r);
    logev($r['id'], 'expire', 'incomplete', 'files=' . count($r['files']));
}

/* Stores one verified upload into slot $n. Caller holds the request lock. Returns an error code or null. */
function upload_core(string $dir, int $n, string $tmp, int $size): ?string
{
    $max = (int)cfg('max_files', 20);
    if ($n < 1 || $n > $max) {
        return 'too_many_files';
    }
    if ($size > (int)cfg('max_file_bytes', 10 << 20)) {
        return 'file_too_large';
    }
    $ext = sniff($tmp);
    if ($ext === null) {
        return 'bad_type';
    }
    if (!disk_ok()) {
        return 'no_space';
    }
    $count = 0;
    $total = 0;
    foreach (scan_files($dir) as $s => $f) {
        if ($s !== $n) {
            $count++;
            $total += $f['size'];
        }
    }
    if ($count + 1 > $max) {
        return 'too_many_files';
    }
    if ($total + $size > (int)cfg('max_total_bytes', 25 << 20)) {
        return 'total_too_large';
    }
    $dest = sprintf('%s/files/%02d.%s', $dir, $n, $ext);
    $part = $dest . '.' . bin2hex(random_bytes(4)) . '.part';
    if (!@move_uploaded_file($tmp, $part)) {
        @unlink($part);
        return 'no_space';
    }
    if (!@rename($part, $dest)) {
        @unlink($part);
        return 'server';
    }
    foreach (['jpg', 'png', 'pdf', 'heic'] as $e) {   // a retry may change the type: one file per slot
        if ($e !== $ext) {
            @unlink(sprintf('%s/files/%02d.%s', $dir, $n, $e));
        }
    }
    return null;
}

/* received + finalized + file list. Token hash is kept so a repeated finalize can return 200. Caller holds the lock. */
function finalize_core(string $dir, array $r, int $skipped, int $rejected): array
{
    $r['files'] = list_files($dir);
    $r['status'] = 'received';
    $r['finalized'] = true;
    $r['received_at'] = time();
    $r['files_skipped'] = max(0, min(99, $skipped));
    $r['files_rejected'] = $rejected;
    $r['flags']['notify_pending'] = true;   // set before any SMTP attempt
    if (!req_save($dir, $r)) {
        return fail('server');
    }
    return ['ok' => true, 'id' => $r['id'], 'status' => 'received', 'files' => count($r['files'])];
}
