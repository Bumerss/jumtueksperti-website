<?php
/* E-mail (PHPMailer over SMTP), notify_pending retry and opportunistic cleanup. */
declare(strict_types=1);

function send_mail(string $to, string $subject, string $body, string $replyTo = ''): bool
{
    $v = __DIR__ . '/../vendor/PHPMailer/';
    require_once $v . 'Exception.php';
    require_once $v . 'PHPMailer.php';
    require_once $v . 'SMTP.php';
    try {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->CharSet = 'UTF-8';
        $m->Timeout = (int)cfg('smtp_timeout', 5);
        $m->setFrom((string)cfg('mail_from', ''), (string)cfg('mail_from_name', 'Jumtu ekspertīžu birojs'));
        $m->addAddress($to);
        if ($replyTo !== '') {
            $m->addReplyTo($replyTo);   // validated + encoded by PHPMailer, never From
        }
        $m->Subject = str_replace(["\r", "\n"], ' ', $subject);
        $m->Body = $body;
        $m->isHTML(false);
        if (cfg('mail_mode', 'smtp') === 'log') {   // test mode: build the full message, write it to a file
            $m->preSend();
            return file_put_contents(inbox() . '/mail.log', $m->getSentMIMEMessage() . "\n=====\n", FILE_APPEND | LOCK_EX) !== false;
        }
        $smtp = (array)cfg('smtp', []);
        $m->isSMTP();
        $m->Host = (string)($smtp['host'] ?? '');
        $m->Port = (int)($smtp['port'] ?? 465);
        $m->SMTPAuth = true;
        $m->Username = (string)($smtp['user'] ?? '');
        $m->Password = (string)($smtp['pass'] ?? '');
        $sec = (string)($smtp['secure'] ?? 'ssl');
        $m->SMTPSecure = $sec === 'ssl' ? 'ssl' : ($sec === 'tls' ? 'tls' : '');
        $m->SMTPAutoTLS = $sec !== '';
        $m->send();
        return true;
    } catch (Throwable $e) {
        logev('-', 'mail', 'send_failed', get_class($e));
        return false;
    }
}

function mail_text(array $r): string
{
    $f = $r['fields'] ?? [];
    $c = $r['contact'] ?? [];
    $lab = ['service' => 'Pakalpojums', 'serviceType' => 'Veids', 'buildingType' => 'Ēkas veids', 'urgency' => 'Steidzamība',
        'location' => 'Adrese', 'participants' => 'Dalībnieki', 'organization' => 'Organizācija', 'period' => 'Vēlamais laiks',
        'role' => 'Kas ir objektam', 'renovated' => 'Kapitālais remonts', 'renovYear' => 'Remonta gads'];
    $o = ['Pieteikums ' . $r['id'], ''];
    if (!empty($r['flags']['incomplete'])) {
        $o[] = '! NEPILNS: augšupielāde netika pabeigta, faili var būt nepilni.';
    }
    if (!empty($r['flags']['unverified'])) {
        $o[] = '! Turnstile nav pārbaudīts.';
    }
    foreach ($lab as $k => $t) {
        if (($f[$k] ?? '') !== '') {
            $o[] = "$t: " . $f[$k];
        }
    }
    foreach (['addressCad', 'buildingCad'] as $k) {
        if (($f[$k] ?? '') !== '') {
            $o[] = "$k: " . $f[$k];
        }
    }
    foreach (['vzd', 'vzdUse', 'vzdYear', 'vzdFloors', 'vzdConfirmed', 'clientFloors', 'clientArea', 'clientYear'] as $k) {
        if (($f[$k] ?? '') !== '') {
            $o[] = "$k (klienta puse, nepārbaudīts): " . $f[$k];
        }
    }
    $o[] = 'Vārds: ' . ($c['name'] ?? '');
    $o[] = 'Tālrunis: ' . ($c['phone'] ?? '');
    $o[] = 'E-pasts: ' . ($c['email'] ?? '');
    $o[] = 'Valoda: ' . ($r['locale'] ?? 'lv');
    $o[] = 'Faili: ' . count($r['files'] ?? []) . (($r['files_skipped'] ?? 0) ? ', klients izlaida: ' . $r['files_skipped'] : '')
        . (($r['files_rejected'] ?? 0) ? ', noraidīti: ' . $r['files_rejected'] : '');
    if (($f['description'] ?? '') !== '') {
        $o[] = '';
        $o[] = 'Apraksts:';
        $o[] = $f['description'];
    }
    return implode("\n", $o) . "\n";
}

/* Sends the info@ mail for one request (notify_pending set before, cleared only after success). */
function notify_request(string $id): void
{
    $dir = req_dir($id);
    $nl = lock_open($dir . '/notify.lock', 0);   // someone else is sending: skip
    if (!$nl) {
        return;
    }
    try {
        $r = req_load($dir);
        if (!$r || $r['status'] !== 'received' || empty($r['flags']['notify_pending'])) {
            return;
        }
        $fail = $dir . '/notify.fail';
        if (is_file($fail) && time() - (int)@filemtime($fail) < (int)cfg('notify_retry_after', 60)) {
            return;
        }
        $subject = 'Pieteikums ' . $id . (!empty($r['flags']['incomplete']) ? ' (nepilns)' : '') . (!empty($r['flags']['unverified']) ? ' [nepārbaudīts]' : '');
        $reply = (string)($r['contact']['email'] ?? '');
        if (!send_mail((string)cfg('info_email', ''), $subject, mail_text($r), $reply)) {
            @touch($fail);
            logev($id, 'notify', 'pending');
            return;
        }
        @unlink($fail);
        $confirm = false;
        with_req($id, function ($dir, $r) use (&$confirm) {
            $r['flags']['notify_pending'] = false;
            $r['notified'] = time();
            $confirm = !empty($r['finalized']) && ($r['contact']['email'] ?? '') !== '' && empty($r['confirm_sent']);
            if ($confirm) {
                $r['confirm_sent'] = true;   // marked before sending: a failed copy is not retried
            }
            return req_save($dir, $r) ? ['ok' => true] : fail('server');
        });
        logev($id, 'notify', 'sent');
        if ($confirm) {   // customer copy: no free text, not even the name
            $en = ($r['locale'] ?? 'lv') === 'en';
            $tel = (string)cfg('office_phone', '+371 29268323');
            $body = $en
                ? "Thank you, your request has been received.\nRequest no.: $id\nWe will contact you as soon as possible. In urgent cases call $tel.\n\nJumtu ekspertīžu birojs\n"
                : "Paldies, pieteikums saņemts.\nPieteikuma Nr.: $id\nSazināsimies ar jums pēc iespējas drīz. Steidzamos gadījumos zvaniet $tel.\n\nJumtu ekspertīžu birojs\n";
            send_mail((string)$r['contact']['email'], $en ? "Request $id received" : "Pieteikums $id saņemts", $body);
        }
    } finally {
        lock_close($nl);
    }
}

/* Throttled cleanup: abandoned uploads -> incomplete, retry pending mails, delete empty 24 h leftovers, old keys and rate files. */
function sweep(int $mails): void
{
    $in = inbox();
    $l = lock_open($in . '/.sweep.lock', 0);
    if (!$l) {
        return;
    }
    try {
        $stamp = $in . '/.sweep';
        if (is_file($stamp) && time() - (int)@filemtime($stamp) < (int)cfg('sweep_interval', 120)) {
            return;
        }
        touch($stamp);
        $now = time();
        $old = (int)cfg('cleanup_after', 86400);
        $end = microtime(true) + 8;
        $pending = [];
        foreach (array_slice(@scandir($in . '/requests') ?: [], 0, 2000) as $id) {
            if (preg_match('/^\.del-[A-F0-9]{10}$/', $id)) {   // pull.php delete renamed it, then crashed before rrmdir
                rrmdir($in . '/requests/' . $id);
                continue;
            }
            if (!preg_match(ID_RE, $id) || microtime(true) > $end) {
                continue;
            }
            $dir = $in . '/requests/' . $id;
            $r = req_load($dir);
            if ($r === null) {   // crashed create: delete only if request.json is really missing (never on a read error)
                if (!file_exists($dir . '/request.json') && $now - (int)@filemtime($dir) > $old && ($x = lock_open($dir . '/request.lock', 0))) {
                    if (!file_exists($dir . '/request.json')) {
                        rrmdir($dir);
                    }
                    lock_close($x);
                }
                continue;
            }
            if ($r['status'] === 'uploading') {
                $c = $r['contact'] ?? [];
                $empty = ($c['name'] ?? '') === '' && ($c['phone'] ?? '') === '' && ($c['email'] ?? '') === '';
                if ($empty && $now - (int)($r['updated'] ?? 0) > $old) {
                    $x = lock_open($dir . '/request.lock', 2.0);
                    if ($x) {
                        rrmdir($dir);   // lock file is gone: waiting lockers detect it and fail
                        lock_close($x);
                    }
                    continue;
                }
                $r = with_req($id, fn($d, $rr) => ['ok' => true, 'r' => $rr])['r'] ?? $r;   // runs the 1 h check
            }
            if ($r['status'] === 'received' && !empty($r['flags']['notify_pending'])) {
                $pending[] = $id;
            }
        }
        $failAt = fn($id) => (int)@filemtime("$in/requests/$id/notify.fail");   // 0 = never failed
        $pending = array_filter($pending, fn($id) => $now - $failAt($id) >= (int)cfg('notify_retry_after', 60));
        usort($pending, fn($a, $b) => $failAt($a) <=> $failAt($b));   // oldest attempt first, no starvation
        foreach (array_slice($pending, 0, $mails) as $id) {
            if (microtime(true) < $end) {
                notify_request($id);
            }
        }
        foreach (['idempotency' => $old, 'rate' => 7200] as $sub => $ttl) {
            foreach (@glob("$in/$sub/*.lock") ?: [] as $lf) {
                $jf = substr($lf, 0, -5) . '.json';
                if ($now - max((int)@filemtime($lf), (int)@filemtime($jf)) > $ttl && ($x = lock_open($lf, 0))) {
                    @unlink($jf);
                    @unlink($lf);
                    lock_close($x);
                }
            }
        }
    } finally {
        lock_close($l);
    }
}
