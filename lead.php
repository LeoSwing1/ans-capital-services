<?php
/**
 * ANS Capital Services — lead receiver.
 *
 * The website's main channel is WhatsApp. This file is the safety net: it
 * records every enquiry server-side BEFORE WhatsApp opens, so a lead is never
 * lost when WhatsApp is blocked, the visitor closes the tab, or they never
 * press send in WhatsApp.
 *
 * Works with no configuration at all — it writes the CSV backup and returns a
 * reference number. Email and WhatsApp alerts switch on once the values are
 * filled in ../ans-config.php (one folder ABOVE public_html, so it is never
 * downloadable and never committed to the repository).
 *
 * No credential is stored in this file. Do not add one.
 */

declare(strict_types=1);

/* the team reads these timestamps; keep them IST whatever the server is set to */
if (function_exists('date_default_timezone_set')) {
    date_default_timezone_set('Asia/Kolkata');
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

/* ------------------------------------------------------------------ config */

$cfg = [
    /* who gets the lead email. Empty = no email is attempted. */
    'to'          => [],

    /* the From address. MUST be a mailbox on this domain, created in hPanel.
       A gmail.com address here makes the mail bounce or land in spam. */
    'from'        => '',
    'from_name'   => 'ANS Capital Services Website',

    /* where the CSV backup is written. Relative paths resolve ABOVE the web
       root. Set to '' to switch the CSV off. */
    'csv'         => '../ans-leads.csv',

    /* WhatsApp Cloud API team alert. Both blank = WhatsApp stays manual,
       which is the default and is fine. */
    'wa_token'    => '',
    'wa_phone_id' => '',
    'wa_to'       => '919319667592',

    /* max enquiries accepted from one IP per hour */
    'rate_limit'  => 8,
];

$local = __DIR__ . '/../ans-config.php';
if (is_file($local)) {
    /** @var array $override */
    $override = require $local;
    if (is_array($override)) {
        $cfg = array_merge($cfg, $override);
    }
}

/* ------------------------------------------------------------------ helpers */

function fail(int $code, string $msg)
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function clean(string $v, int $max = 300): string
{
    $v = str_replace(["\r", "\0"], '', $v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = trim($v);
    if (function_exists('mb_substr')) {
        return mb_substr($v, 0, $max, 'UTF-8');
    }
    return substr($v, 0, $max);
}

/** Header injection guard — one line, no CR/LF, for Reply-To and Subject. */
function header_safe(string $v, int $max = 120): string
{
    return clean(preg_replace('/[\r\n]+/', ' ', $v) ?? '', $max);
}

function client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', (string) $_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return '0.0.0.0';
}

/* ------------------------------------------------------------------ request */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail(405, 'method');
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 24576) {
    fail(413, 'size');
}

$in = json_decode((string) $raw, true);
if (!is_array($in)) {
    $in = $_POST;
}
if (!is_array($in) || !$in) {
    fail(400, 'empty');
}

/* honeypot — a real visitor never fills this, bots fill every field they see */
if (!empty($in['company_website'])) {
    echo json_encode(['ok' => true, 'ref' => '']);
    exit;
}

/* a human needs more than two seconds to read and fill the form */
$elapsed = isset($in['elapsed']) ? (int) $in['elapsed'] : 9999;
if ($elapsed < 2000) {
    echo json_encode(['ok' => true, 'ref' => '']);
    exit;
}

/* ------------------------------------------------------------- rate limiting */

$limit = (int) $cfg['rate_limit'];
if ($limit > 0) {
    $bucket = sys_get_temp_dir() . '/ans_rl_' . sha1(client_ip() . date('YmdH')) . '.txt';
    $hits   = is_file($bucket) ? (int) file_get_contents($bucket) : 0;
    if ($hits >= $limit) {
        fail(429, 'rate');
    }
    @file_put_contents($bucket, (string) ($hits + 1), LOCK_EX);
}

/* ------------------------------------------------------------- the enquiry */

$name = header_safe((string) ($in['name'] ?? ''), 120);
$rawPhone = preg_replace('/\D+/', '', (string) ($in['phone'] ?? '')) ?? '';
if (strlen($rawPhone) > 10 && strncmp($rawPhone, '91', 2) === 0) {
    $rawPhone = substr($rawPhone, -10);
}

if ($name === '' || strlen($rawPhone) !== 10 || !in_array($rawPhone[0], ['6', '7', '8', '9'], true)) {
    fail(422, 'fields');
}

$email = clean((string) ($in['email'] ?? ''), 160);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $email = '';
}

/* every remaining field the form sent, in the order it sent them */
$skip   = ['name', 'phone', 'email', 'company_website', 'elapsed', 'consent', 'page', 'campaign'];
$detail = [];
foreach ($in as $k => $v) {
    if (in_array($k, $skip, true) || !is_scalar($v)) {
        continue;
    }
    $label = clean(str_replace('_', ' ', (string) $k), 60);
    $val   = clean((string) $v, 400);
    if ($label !== '' && $val !== '') {
        $detail[$label] = $val;
    }
}

$ref = 'ANS-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
$at  = date('d M Y, g:i A');

/* ------------------------------------------------------------- CSV backup */

$csvOK = false;
if (!empty($cfg['csv'])) {
    $path  = $cfg['csv'];
    $path  = (strncmp($path, '/', 1) === 0 ? $path : __DIR__ . '/' . $path);
    $fresh = !is_file($path);
    $fh    = @fopen($path, 'a');
    if ($fh) {
        if (flock($fh, LOCK_EX)) {
            if ($fresh) {
                fwrite($fh, "\xEF\xBB\xBF");                 // Excel reads UTF-8
                fputcsv($fh, ['Reference', 'Received', 'Name', 'Phone', 'Email', 'Details', 'Page', 'Source']);
            }
            fputcsv($fh, [
                $ref, $at, $name, '+91' . $rawPhone, $email,
                implode(' | ', array_map(
                    static fn($k, $v) => "$k: $v",
                    array_keys($detail),
                    $detail
                )),
                clean((string) ($in['page'] ?? ''), 200),
                clean((string) ($in['campaign'] ?? ''), 200),
            ]);
            flock($fh, LOCK_UN);
            $csvOK = true;
        }
        fclose($fh);
    }
}

/* ------------------------------------------------------------- team email */

$mailed = false;
$to     = array_values(array_filter((array) $cfg['to']));

if ($to && !empty($cfg['from'])) {
    $rows = '';
    $add  = static function (string $k, string $v) use (&$rows): void {
        $rows .= '<tr><td style="padding:7px 14px 7px 0;color:#8a8178;font-size:13px;'
              . 'vertical-align:top;white-space:nowrap">' . htmlspecialchars($k, ENT_QUOTES, 'UTF-8')
              . '</td><td style="padding:7px 0;color:#1d1a16;font-size:15px;font-weight:600">'
              . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '</td></tr>';
    };

    $add('Name', $name);
    $add('Phone', '+91 ' . $rawPhone);
    if ($email !== '') {
        $add('Email', $email);
    }
    foreach ($detail as $k => $v) {
        $add(ucfirst($k), $v);
    }
    $add('Received', $at);
    $add('Reference', $ref);

    $waText = rawurlencode("Hello $name, this is ANS Capital Services. We received your enquiry on our website (ref $ref). How can we help?");

    $html = '<!doctype html><html><body style="margin:0;background:#f6f3ef;'
        . 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif">'
        . '<div style="max-width:560px;margin:0 auto;padding:26px 18px">'
        . '<div style="background:#fff;border:1px solid #e6dfd6;border-radius:14px;overflow:hidden">'
        . '<div style="background:#17120D;padding:18px 22px">'
        . '<div style="color:#F0B544;font-size:12px;letter-spacing:.14em;text-transform:uppercase">New website enquiry</div>'
        . '<div style="color:#fff;font-size:19px;font-weight:700;margin-top:4px">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</div>'
        . '</div>'
        . '<table role="presentation" style="width:100%;border-collapse:collapse;padding:0 22px">'
        . '<tbody style="display:table;width:100%;padding:16px 22px">' . $rows . '</tbody></table>'
        . '<div style="padding:4px 22px 22px">'
        . '<a href="tel:+91' . $rawPhone . '" style="display:inline-block;background:#17120D;color:#fff;'
        . 'text-decoration:none;padding:11px 18px;border-radius:9px;font-weight:600;font-size:14px;margin:4px 6px 0 0">Call</a>'
        . '<a href="https://wa.me/91' . $rawPhone . '?text=' . $waText . '" style="display:inline-block;background:#1f8a4c;'
        . 'color:#fff;text-decoration:none;padding:11px 18px;border-radius:9px;font-weight:600;font-size:14px;margin:4px 6px 0 0">WhatsApp</a>';
    if ($email !== '') {
        $html .= '<a href="mailto:' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8')
              . '" style="display:inline-block;background:#fff;color:#17120D;border:1px solid #d9d0c5;'
              . 'text-decoration:none;padding:11px 18px;border-radius:9px;font-weight:600;font-size:14px;margin:4px 0 0">Email</a>';
    }
    $html .= '</div></div>'
        . '<div style="color:#9a9188;font-size:12px;text-align:center;margin-top:14px;line-height:1.6">'
        . 'Sent by the ANS Capital Services website. Reply to this mail to write to the enquirer directly.'
        . '</div></div></body></html>';

    $boundary = 'ans' . bin2hex(random_bytes(8));
    $plain    = "New website enquiry\n\nName: $name\nPhone: +91 $rawPhone\n"
              . ($email !== '' ? "Email: $email\n" : '');
    foreach ($detail as $k => $v) {
        $plain .= ucfirst($k) . ": $v\n";
    }
    $plain .= "Received: $at\nReference: $ref\n";

    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: 8bit\r\n\r\n$plain\r\n"
          . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: 8bit\r\n\r\n$html\r\n--$boundary--";

    $fromAddr = header_safe((string) $cfg['from']);
    $headers  = [
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$boundary\"",
        'From: ' . sprintf('=?UTF-8?B?%s?= <%s>', base64_encode(header_safe((string) $cfg['from_name'], 60)), $fromAddr),
        'Reply-To: ' . ($email !== '' ? $email : $fromAddr),
        'X-Mailer: ANS-Website',
        'X-Entity-Ref-ID: ' . $ref,
    ];

    $subject = sprintf(
        '=?UTF-8?B?%s?=',
        base64_encode(header_safe('New enquiry: ' . $name . ' (+91 ' . $rawPhone . ') — ' . $ref))
    );

    $mailed = @mail(
        implode(', ', array_map('header_safe', $to)),
        $subject,
        $body,
        implode("\r\n", $headers),
        '-f' . $fromAddr
    );
}

/* -------------------------------------------- optional WhatsApp team alert */

if (!empty($cfg['wa_token']) && !empty($cfg['wa_phone_id']) && function_exists('curl_init')) {
    $lines = "*New website enquiry*\n$name\n+91 $rawPhone";
    foreach ($detail as $k => $v) {
        $lines .= "\n" . ucfirst($k) . ": $v";
    }
    $lines .= "\nRef: $ref";

    $ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode((string) $cfg['wa_phone_id']) . '/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $cfg['wa_token'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode([
            'messaging_product' => 'whatsapp',
            'to'                => (string) $cfg['wa_to'],
            'type'              => 'text',
            'text'              => ['body' => $lines],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

/* ------------------------------------------------------------------ answer */

echo json_encode([
    'ok'     => true,
    'ref'    => $ref,
    'stored' => $csvOK,
    'mailed' => (bool) $mailed,
], JSON_UNESCAPED_UNICODE);
