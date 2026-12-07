<?php
/*
 * Copy to a folder OUTSIDE public_html, e.g. /home/<user>/jeb-private/config.php (chmod 600).
 * pieteikums.php loads ../../jeb-private/config.php relative to php/lib, or the path in env JEB_CONFIG (tests).
 * Never commit the real file.
 */
return [
    // Inbox: one folder per request (+ idempotency, rate, log). Outside public_html, writable by PHP.
    'inbox' => '/home/USER/jeb-private/inbox',

    // E-mail. mail_mode: 'smtp' (live) or 'log' (tests: full message written to <inbox>/mail.log, nothing sent).
    'mail_mode' => 'smtp',
    'smtp' => ['host' => 'mail.jumtueksperti.lv', 'port' => 465, 'secure' => 'ssl' /* ssl | tls | '' */, 'user' => 'info@jumtueksperti.lv', 'pass' => 'CHANGE-ME'],
    'smtp_timeout' => 5,
    'mail_from' => 'info@jumtueksperti.lv',
    'mail_from_name' => 'Jumtu ekspertīžu birojs',
    'info_email' => 'info@jumtueksperti.lv',        // expert notification goes here
    'office_phone' => '+371 29268323',               // shown in the customer confirmation and error page

    // Cloudflare Turnstile. Values below are Cloudflare's documented TEST keys (always pass).
    // Site key goes into tools/build-lv.mjs (TURNSTILE_SITE_KEY), secret only here. Empty secret = Turnstile off.
    // Test site keys: 1x00000000000000000000AA pass, 2x00000000000000000000AB fail, 3x00000000000000000000FF challenge.
    // Test secrets: 1x0000000000000000000000000000000AA pass, 2x0000000000000000000000000000000AA fail.
    'turnstile_secret' => '1x0000000000000000000000000000000AA',
    'turnstile_hostnames' => ['www.jumtueksperti.lv', 'jumtueksperti.lv'],   // hostname must match (test keys report example.com)
    'turnstile_action' => 'request',
    'turnstile_verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',

    // Long random secret for HMAC of IP / e-mail (rate-limit file names). php -r 'echo bin2hex(random_bytes(32));'
    'hmac_key' => 'CHANGE-ME-64-HEX-CHARS',

    // Caps (bytes / counts). Keep post_max_size >= max_total_bytes + 5 MB for the no-JS single POST.
    'max_files' => 20,
    'max_file_bytes' => 10 * 1024 * 1024,
    'max_total_bytes' => 25 * 1024 * 1024,
    'disk_reserve' => 500 * 1024 * 1024,   // below this free space: photos refused, text still saved (use ~10 % of quota if smaller)

    // Rate limits per hour: per IP (REMOTE_ADDR only), per e-mail address, per IP when Turnstile was not verified.
    'rate_ip' => 10,
    'rate_email' => 5,
    'rate_ip_unverified' => 3,

    // Allowed Origin values for requests (a missing Origin header is accepted).
    'origins' => ['https://www.jumtueksperti.lv', 'https://jumtueksperti.lv'],

    // Where the no-JS POST redirects (303).
    'thanks' => ['lv' => '/kontakti/paldies/', 'en' => '/en/contact/thank-you/'],

    // pull.php (stage 4). key_sha256 = SHA-256 hex of the intake key (the key itself stays only with SiteNote):
    //   printf %s "$KEY" | sha256sum.  lookup_db = read-only VZD SQLite (missing -> requests still served, "nav pieejams").
    'key_sha256' => 'CHANGE-ME-64-HEX-CHARS',
    'lookup_db' => '/home/USER/jeb-private/vzd/lookup.db',
    'allowed_ips' => [],            // empty = any address (key still required); optionally the puller's fixed address
    'pull_401_limit' => 20,         // wrong/missing key attempts per IP per 15 min, then 429 (a valid key is never limited)
    'notify_grace' => 7200,         // delete of a request whose e-mail is still pending is refused (409) until it is this old

    // Stage 7A: price tiers. Prices hidden until show_prices = true AND every price is a number AND PRICING in tools/build-lv.mjs
    // is changed too (same deploy + rebuild: the static form must show the euros). Missing keys use these defaults.
    'show_prices' => false,
    'price_table_version' => 1,
    'prices' => ['steidzami' => null, 'ekspress' => null, 'standarta' => null, 'elastigs' => null],   // final EUR incl. PVN
    'tier_days' => ['steidzami_max' => 1, 'ekspress_max' => 5],   // lead days: 0-1 / 2-5 / >=6; keep in sync with PRICING.tierDays in tools/build-lv.mjs (form hint)

    // Stage 7B: free visit times, signed on bum-server (server/slots/). Missing keys use these defaults.
    'slots_dir' => '/home/USER/jeb-private/slots',   // outside public_html; bum-server uploads slots-<id>.json here
    'slots_key' => 'CHANGE-ME-64-HEX-CHARS',         // = ~/slots/slots.key; ASCII hex used as-is; not hmac_key
    'slots_max_age' => 7200,                         // seconds; = MAX_CACHE_AGE in slots.py
    'experts' => ['e1'],                             // only these ids are read

    // Timing (seconds). Defaults shown; tests shorten them.
    'incomplete_after' => 3600,     // quiet 'uploading' request -> received + incomplete
    'cleanup_after' => 86400,       // contact-less leftovers, idempotency keys
    'sweep_interval' => 120,        // cleanup + pending-mail retry runs at most this often (on requests)
    'notify_retry_after' => 60,     // pause between retries of a failed notification
];
