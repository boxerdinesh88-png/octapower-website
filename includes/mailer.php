<?php
// Minimal SMTP sender (SSL, AUTH LOGIN) using the info@ mailbox at Hostinger, so mail passes SPF/DKIM.
// Settings come from secrets.php: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS. Not configured = mail is skipped.
require_once __DIR__ . '/config.php';

// $html (optional) is sent alongside the plain $body, so every mail client shows one of them.
function send_mail(string $to, string $subject, string $body, string $replyTo = '', string $html = ''): bool {
    if (!defined('SMTP_PASS') || SMTP_PASS === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $fp = @stream_socket_client('ssl://' . SMTP_HOST . ':' . SMTP_PORT, $errno, $errstr, 10);
    if (!$fp) { error_log("SMTP connect failed: $errstr"); return false; }
    stream_set_timeout($fp, 10);
    $read = function () use ($fp) {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) { $out .= $line; if (($line[3] ?? '') === ' ') break; }
        return $out;
    };
    $cmd = function (string $c, int $want) use ($fp, $read) {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        $r = $read();
        if ((int)substr($r, 0, 3) !== $want) throw new RuntimeException(trim($r));
    };
    // Header values are built only from validated addresses and fixed text; strip newlines anyway.
    $clean = fn($s) => str_replace(["\r", "\n"], '', $s);
    $headers = [
        'From: ' . SITE_NAME . ' <' . SMTP_USER . '>',
        'To: <' . $clean($to) . '>',
        'Subject: =?UTF-8?B?' . base64_encode($clean($subject)) . '?=',
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . explode('@', SMTP_USER)[1] . '>',
        'MIME-Version: 1.0',
    ];
    if ($html === '') {
        array_push($headers, 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64');
        $payload = chunk_split(base64_encode($body));
    } else {
        $b = 'op' . bin2hex(random_bytes(8));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
        $part = fn($type, $text) => "--$b\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
        $payload = $part('text/plain', $body) . $part('text/html', $html) . "--$b--";
    }
    if (filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: <' . $clean($replyTo) . '>';
    try {
        $cmd('', 220);
        $cmd('EHLO ' . parse_url(SITE_URL, PHP_URL_HOST), 250);
        $cmd('AUTH LOGIN', 334);
        $cmd(base64_encode(SMTP_USER), 334);
        $cmd(base64_encode(SMTP_PASS), 235);
        $cmd('MAIL FROM:<' . SMTP_USER . '>', 250);
        $cmd('RCPT TO:<' . $clean($to) . '>', 250);
        $cmd('DATA', 354);
        $cmd(implode("\r\n", $headers) . "\r\n\r\n" . $payload . "\r\n.", 250);
        $cmd('QUIT', 221);
        return true;
    } catch (Throwable $e) {
        error_log('SMTP error: ' . $e->getMessage());
        return false;
    } finally {
        fclose($fp);
    }
}

// After a form is saved: thank the sender, and tell the office. Failures never block the form.
function notify_submission(string $kind, array $f): void {
    $name = trim(str_replace(["\r", "\n"], ' ', $f['name'] ?? ''));
    if ($kind === 'enquiry') {
        send_mail($f['email'], 'We received your enquiry — ' . SITE_NAME,
            "Dear $name,\n\nThank you for contacting " . SITE_NAME . ". We have received your enquiry about \"" . ($f['service'] ?? '') . "\" and our team will get back to you within 48 hours.\n\nFor anything urgent, call us at " . PHONE . ".\n\nRegards,\nTeam " . SITE_NAME . "\n" . SITE_URL);
        $summary = "New enquiry\n\nName: $name\nEmail: {$f['email']}\nPhone: " . ($f['phone'] ?? '') . "\nCompany: " . ($f['company'] ?? '') . "\nService: " . ($f['service'] ?? '') . "\n\n" . ($f['message'] ?? '');
    } else {
        send_mail($f['email'], 'Application received — ' . SITE_NAME,
            "Dear $name,\n\nThank you for applying for \"" . ($f['position'] ?? '') . "\" at " . SITE_NAME . ". We have received your application and CV. If your profile matches, our HR team will contact you within 7 days.\n\nRegards,\nHR Team, " . SITE_NAME . "\n" . SITE_URL);
        $summary = "New job application\n\nName: $name\nEmail: {$f['email']}\nPhone: " . ($f['phone'] ?? '') . "\nPosition: " . ($f['position'] ?? '') . "\nExperience: " . ($f['experience'] ?? '') . "\nCity: " . ($f['city'] ?? '') . "\n\nCV: see " . SITE_URL . "/admin/?view=applications\n\n" . ($f['message'] ?? '');
    }
    send_mail(EMAIL, ($kind === 'enquiry' ? 'New enquiry: ' : 'New application: ') . $name, $summary, $f['email']);
}

// ---------- New employee login: the same details go by email and, from the admin, by WhatsApp ----------

/** $todo = emp_login_checklist(): [always-required documents, extra documents for this person, HR note]. */
function employee_login_text(string $name, string $user, string $pass, array $todo = array()): string {
    list($always, $extra, $note) = $todo + array(array(), array(), '');
    $t = "Hello $name,\n\nWelcome to " . SITE_NAME . "! Your employee login is ready.\n\n"
        . "Website: " . SITE_URL . "/employee/\nUsername: $user\nPassword: $pass\n\n"
        . "What you need to do:\n1. Sign in and fill your Personnel Information (master) form.\n2. Upload these documents:\n";
    foreach ($always as $d) $t .= "- $d\n";
    if ($extra) {
        $t .= "\nAlso required from you:\n";
        foreach ($extra as $d) $t .= "- $d\n";
    }
    if ($note !== '') $t .= "\nNote from HR: $note\n";
    return $t . "\nKeep this password private. If you lose it, ask HR for a new one.\n\nRegards,\nHR Team, " . SITE_NAME;
}

/** WhatsApp link with the login details typed in; opens the chat with $mobile, or lets the sender pick a contact. */
function employee_login_whatsapp(string $name, string $user, string $pass, string $mobile = '', array $todo = array()): string {
    $d = preg_replace('/\D/', '', $mobile);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    if (strlen($d) === 10) $d = '91' . $d; // Indian mobile without country code
    return 'https://wa.me/' . (strlen($d) >= 11 && strlen($d) <= 15 ? $d : '') . '?text=' . rawurlencode(employee_login_text($name, $user, $pass, $todo));
}

function send_employee_login(string $email, string $name, string $user, string $pass, array $todo = array()): bool {
    list($always, $extra, $note) = $todo + array(array(), array(), '');
    $x = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $url = SITE_URL . '/employee/';
    $list = fn($items) => '<ul style="margin:0;padding-left:22px">' . implode('', array_map(fn($i) => '<li style="margin:2px 0">' . $x($i) . '</li>', $items)) . '</ul>';
    $row =fn($label, $value) => '<tr><td style="padding:12px 16px;border-bottom:1px solid #eee;color:#5d646e;font-size:13px;width:110px">' . $label
        . '</td><td style="padding:12px 16px;border-bottom:1px solid #eee;font-size:16px;font-weight:700;color:#16181d;font-family:Consolas,Menlo,monospace">' . $value . '</td></tr>';
    $html = octa_mail_html('<h1 style="margin:0 0 12px;font-size:22px;color:#16181d">Welcome to ' . SITE_NAME . ', ' . $x($name) . '!</h1>'
        . '<p style="margin:0 0 20px">Your employee login is ready. Sign in to fill your <b>Personnel Information (master) form</b> and upload your documents.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #eee;border-radius:10px;border-collapse:separate;overflow:hidden">'
        . $row('Website', '<a href="' . $url . '" style="color:#ff5a00;text-decoration:none">' . $x($url) . '</a>') . $row('Username', $x($user)) . $row('Password', $x($pass))
        . '</table>'
        . '<h2 style="margin:26px 0 8px;font-size:16px;color:#16181d">What you need to do</h2>'
        . '<p style="margin:0 0 6px"><b>1.</b> Sign in and fill your <b>Personnel Information (master) form</b>.</p>'
        . '<p style="margin:0 0 6px"><b>2.</b> Upload these documents:</p>' . $list($always)
        . ($extra ? '<p style="margin:14px 0 6px;color:#e3300b;font-weight:700">Also required from you:</p>' . $list($extra) : '')
        . ($note !== '' ? '<p style="margin:14px 0 0;padding:12px 14px;background:#fff6ee;border-left:4px solid #ff5a00;border-radius:6px"><b>Note from HR:</b> ' . $x($note) . '</p>' : '')
        . '<p style="text-align:center;margin:26px 0"><a href="' . $url . '" style="display:inline-block;background:#ff5a00;color:#fff;text-decoration:none;font-weight:700;padding:13px 30px;border-radius:999px">Sign in now</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#5d646e">Keep this password private. If you lose it, ask HR for a new one. Your details and documents are encrypted and visible only to ' . SITE_NAME . ' HR.</p>');
    return send_mail($email, 'Your ' . SITE_NAME . ' employee login', employee_login_text($name, $user, $pass, $todo), EMAIL, $html);
}

/** The OctaPower email frame (logo bar, colour strip, HR footer) around $inner. */
function octa_mail_html(string $inner): string {
    return '<!DOCTYPE html><html><body style="margin:0;background:#f3f4f6;font-family:Segoe UI,Roboto,Arial,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:14px;overflow:hidden">'
        . '<tr><td style="background:#16181d;padding:22px 28px"><img src="' . SITE_URL . '/assets/img/apple-touch-icon.png" width="36" height="36" alt="" style="vertical-align:middle;border-radius:8px">'
        . ' <span style="vertical-align:middle;color:#fff;font-size:20px;font-weight:800;letter-spacing:.5px">OCTA<span style="color:#ff5a00">POWER</span></span></td></tr>'
        . '<tr><td style="height:4px;background:linear-gradient(90deg,#ffc400,#ff7a00,#e3300b);background-color:#ff5a00"></td></tr>'
        . '<tr><td style="padding:30px 28px 8px;color:#2e333b;font-size:15px;line-height:1.6">' . $inner
        . '</td></tr><tr><td style="padding:18px 28px 26px;border-top:1px solid #eee;font-size:12.5px;color:#5d646e">HR Team, ' . SITE_NAME . ' · '
        . '<a href="tel:' . preg_replace('/\s+/', '', PHONE) . '" style="color:#5d646e">' . PHONE . '</a> · <a href="mailto:' . EMAIL . '" style="color:#5d646e">' . EMAIL . '</a></td></tr>'
        . '</table></td></tr></table></body></html>';
}

function send_birthday_wish(string $email, string $name): bool {
    $first = explode(' ', trim($name))[0];
    $html = octa_mail_html('<p style="text-align:center;font-size:54px;line-height:1;margin:6px 0 14px">&#127874;</p>'
        . '<h1 style="margin:0 0 14px;font-size:26px;color:#16181d;text-align:center">Happy Birthday, <span style="color:#ff5a00">' . htmlspecialchars($first, ENT_QUOTES, 'UTF-8') . '</span>!</h1>'
        . '<p style="margin:0 0 14px;text-align:center">Wishing you a wonderful year ahead, full of good health, happiness and success.</p>'
        . '<p style="margin:0 0 22px;text-align:center">Thank you for everything you bring to the team. Enjoy your special day!</p>'
        . '<p style="margin:0 0 18px;text-align:center;font-weight:700;color:#16181d">Warm wishes,<br>Team ' . SITE_NAME . '</p>');
    $text = "Dear $first,\n\nHappy Birthday! Wishing you a wonderful year ahead, full of good health, happiness and success.\n"
        . "Thank you for everything you bring to the team. Enjoy your special day!\n\nWarm wishes,\nTeam " . SITE_NAME;
    return send_mail($email, "Happy Birthday, $first! 🎂", $text, EMAIL, $html);
}
