<?php
/**
 * ONE in Marriage — Stripe success handler.
 * Stripe redirects here after checkout. We verify payment, THEN send the emails.
 */
require __DIR__ . '/payment-config.php';
if (is_file(__DIR__ . '/weekends.php')) { require_once __DIR__ . '/weekends.php'; }

$sid = isset($_GET['session_id']) ? $_GET['session_id'] : '';
if ($sid === '') { header('Location: index.html'); exit; }

// Verify the payment really happened by asking Stripe about the session.
$res = stripe_call('GET', 'checkout/sessions/' . urlencode($sid), array(), $STRIPE_SECRET_KEY);
$session = isset($res['body']) ? $res['body'] : null;

if (!$session || !isset($session['payment_status']) || $session['payment_status'] !== 'paid') {
    // Not paid (or bad session) — send them back to the site. No emails.
    header('Location: index.html');
    exit;
}

// Only send the emails once per paid session (guards against page refresh).
$flagDir = __DIR__ . '/.paid';
if (!is_dir($flagDir)) { @mkdir($flagDir, 0700); }
$flag = $flagDir . '/' . preg_replace('/[^a-zA-Z0-9_]/', '', $sid) . '.done';

if (!file_exists($flag)) {
    $fields = (isset($session['metadata']) && is_array($session['metadata'])) ? $session['metadata'] : array();
    registration_emails($fields, $session);
    notify_also($fields, $session);
    @file_put_contents($flag, date('c'));
}

header('Location: ' . $THANK_YOU);
exit;

/**
 * Copies every new paid registration to the people listed in team-notify.php
 * (for example Brett), on top of the team inbox in payment-config.php.
 * team-notify.php is git-ignored because the repository is public; upload it
 * by hand. If it is missing or empty, nothing extra is sent. A failure here
 * never stops the registrant reaching the thank-you page.
 */
function notify_also($fields, $session) {
    try {
        $ALSO_NOTIFY = array();
        if (is_file(__DIR__ . '/team-notify.php')) { include __DIR__ . '/team-notify.php'; }
        $list = array();
        foreach ((array)$ALSO_NOTIFY as $e) { $e = trim((string)$e); if (filter_var($e, FILTER_VALIDATE_EMAIL)) { $list[] = $e; } }
        if (!$list) { return; }
        $x = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $name = trim((isset($fields['first_name']) ? $fields['first_name'] : '') . ' ' . (isset($fields['last_name']) ? $fields['last_name'] : ''));
        $rows = '';
        foreach ($fields as $k => $v) {
            if ($v === '' || $v === null) { continue; }
            $label = ucfirst(str_replace('_', ' ', (string)$k));
            $rows .= '<tr><td style="padding:8px 14px 8px 0;color:#7a7d74;font-size:12px;font-weight:bold;text-transform:uppercase;vertical-align:top;white-space:nowrap">' . $x($label) . '</td>'
                   . '<td style="padding:8px 0;color:#2b2c26;font-size:15px">' . nl2br($x($v)) . '</td></tr>';
        }
        $inner = '<h2 style="font-family:Georgia,serif;color:#2b2c26;margin:0 0 8px">New paid registration</h2>'
               . '<p style="color:#5f635b;margin:0 0 18px">' . ($name !== '' ? $x($name) . ' just registered and paid.' : 'Someone just registered and paid.') . '</p>'
               . '<table style="border-collapse:collapse;width:100%">' . $rows . '</table>'
               . '<p style="color:#7a7d74;font-size:13px;margin-top:20px">You get this because you are on the ONE in Marriage registration notification list.</p>';
        $html = function_exists('branded_email') ? branded_email('<tr><td style="padding:26px 28px 16px;">' . $inner . '</td></tr>') : $inner;
        $wkd = reg_weekend($fields)[1];
        $subject = ($name !== '' ? 'New paid registration — ' . $name : 'New paid registration — ONE in Marriage') . ($wkd !== '' ? ' · ' . $wkd : '');
        foreach ($list as $to) {
            if (function_exists('send_email')) { @send_email($to, $subject, $html, 'jacques@sharingvitality.com'); }
            else { @mail($to, $subject, $html, "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n"); }
        }
    } catch (Throwable $e) { /* never block the thank-you page */ }
}

/**
 * The weekend a registration is for: [full name, "February 4–6, 2027", "Sandy, Utah"].
 * Uses weekends.php when it is on the server; otherwise the wording the couple
 * picked on the form. All three are '' when the registration names no weekend.
 */
function reg_weekend($fields) {
    $raw = trim((string)($fields['date'] ?? ''));
    if ($raw === '') { return ['', '', '']; }
    $w = function_exists('oim_weekend_from_registration') ? oim_weekend_from_registration($raw) : '';
    if ($w === '') { return [$raw, $raw, '']; }
    [$d, $place] = oim_weekend_parts($w);
    return [$w, $d, $place];
}

/**
 * The two emails after a paid registration: one to the team, one to the
 * person who registered. Same look as the originals in payment-config.php
 * (send_quote_emails), plus the weekend they chose, so a December couple and
 * a February couple can't be confused.
 *
 * Sent through the site's Resend sender, send_email(). If that isn't on the
 * server, the original send_quote_emails() runs instead, so a registration is
 * never left without its emails. Each email is tried on its own: a problem
 * with one never stops the other, and never stops the thank-you page.
 */
function registration_emails($fields, $session) {
    global $RECIPIENT;
    if (!function_exists('send_email') || !function_exists('branded_email')) {
        if (function_exists('send_quote_emails')) { send_quote_emails($fields, $session); }
        return;
    }
    $x = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $fields = is_array($fields) ? $fields : array();

    $first_name = trim((string)($fields['first_name'] ?? ''));
    $full_name  = trim($first_name . ' ' . trim((string)($fields['last_name'] ?? '')));
    $submitter  = '';
    if (filter_var($fields['email'] ?? '', FILTER_VALIDATE_EMAIL)) { $submitter = (string)$fields['email']; }
    elseif (filter_var($session['customer_details']['email'] ?? '', FILTER_VALIDATE_EMAIL)) { $submitter = (string)$session['customer_details']['email']; }
    $amount  = isset($session['amount_total']) ? '$' . number_format($session['amount_total'] / 100, 2) : '';
    $sent_on = date('F j, Y \a\t g:i a');
    [$wk, $wk_date, $wk_place] = reg_weekend($fields);
    // The team inbox can be a comma list; a reply-to must be one address.
    $team_first = trim(explode(',', (string)$RECIPIENT)[0]);

    // ---- to the team ----
    try {
        $cell_l = 'padding:11px 16px;border-bottom:1px solid #e7e0d1;color:#7a7d74;font-size:12px;font-weight:bold;text-transform:uppercase;letter-spacing:.4px;vertical-align:top;white-space:nowrap;';
        $cell_r = 'padding:11px 16px;border-bottom:1px solid #e7e0d1;color:#2b2c26;font-size:14px;line-height:1.5;';
        $rows = '';
        if ($wk !== '') {
            $rows .= '<tr><td style="' . $cell_l . 'background:#f6efe0;color:#8a6a3c;">Weekend</td><td style="' . $cell_r . 'background:#f6efe0;font-weight:bold;">'
                   . $x($wk_date) . ($wk_place !== '' ? ' &middot; ' . $x($wk_place) : '') . '</td></tr>';
        }
        if ($amount !== '') {
            $rows .= '<tr><td style="' . $cell_l . 'background:#e9efe1;color:#5f7350;">Paid</td><td style="' . $cell_r . 'background:#e9efe1;color:#3d5230;font-weight:bold;">'
                   . $x($amount) . ' &mdash; payment complete</td></tr>';
        }
        $i = 0;
        foreach ($fields as $key => $val) {
            $val = trim((string)$val);
            if ($val === '') { continue; }
            $bg = ($i % 2 === 0) ? '#ffffff' : '#faf7f0';
            $label = ucfirst(str_replace('_', ' ', (string)$key));
            $rows .= '<tr><td style="' . $cell_l . 'background:' . $bg . ';">' . $x($label) . '</td><td style="' . $cell_r . 'background:' . $bg . ';">' . nl2br($x($val)) . '</td></tr>';
            $i++;
        }
        $reply_note = ($submitter !== '')
            ? '<tr><td style="padding:4px 28px 26px;"><div style="background:#e9efe1;border-radius:10px;padding:14px 16px;color:#5f7350;font-size:14px;line-height:1.5;">Just hit <strong>Reply</strong> to respond to ' . $x($first_name !== '' ? $first_name : 'them') . ' directly &mdash; it goes straight to <strong>' . $x($submitter) . '</strong>.</div></td></tr>'
            : '';
        $team_inner =
              '<tr><td style="padding:26px 28px 4px;">'
            . '<div style="color:#a9824f;font-size:12px;font-weight:bold;letter-spacing:1.6px;text-transform:uppercase;">New Paid Registration</div>'
            . '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:25px;color:#2b2c26;margin-top:7px;">' . $x($full_name !== '' ? $full_name : 'New registration') . '</div>'
            . '<div style="color:#7a7d74;font-size:13px;margin-top:5px;">Registered &amp; paid through the website' . ($wk_date !== '' ? ' &middot; <strong style="color:#2b2c26;">' . $x($wk_date) . '</strong>' : '') . '</div>'
            . '</td></tr>'
            . '<tr><td style="padding:18px 28px 10px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e7e0d1;border-radius:10px;overflow:hidden;">' . $rows . '</table></td></tr>'
            . $reply_note
            . '<tr><td style="background:#f6efe0;padding:16px 28px;color:#8a8d84;font-size:12px;text-align:center;line-height:1.5;">Sent automatically from the ONE in Marriage website<br>' . $x($sent_on) . '</td></tr>';
        $subject = ($full_name !== '' ? 'New paid registration — ' . $full_name : 'New paid registration — ONE in Marriage') . ($wk_date !== '' ? ' · ' . $wk_date : '');
        @send_email($RECIPIENT, $subject, branded_email($team_inner), $submitter !== '' ? $submitter : $team_first);
    } catch (Throwable $e) { /* the couple's email still goes */ }

    // ---- to the person who registered ----
    if ($submitter === '') { return; }
    try {
        $hi = ($first_name !== '') ? $x($first_name) : 'there';
        $p  = 'padding:10px 28px 4px;color:#5f635b;font-size:15px;line-height:1.65;';
        $weekend_box = ($wk !== '')
            ? '<tr><td style="padding:16px 28px 4px;"><div style="border:1px solid #e7e0d1;border-left:4px solid #7d9068;border-radius:10px;background:#faf7f0;padding:14px 18px;">'
              . '<div style="color:#a9824f;font-size:11px;font-weight:bold;letter-spacing:1.4px;text-transform:uppercase;">Your weekend</div>'
              . '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:21px;color:#2b2c26;margin-top:4px;">' . $x($wk_date) . '</div>'
              . ($wk_place !== '' ? '<div style="color:#5f635b;font-size:15px;margin-top:2px;">' . $x($wk_place) . '</div>' : '')
              . '</div></td></tr>'
            : '';
        $conf_inner =
              '<tr><td style="padding:28px 28px 6px;">'
            . '<div style="color:#a9824f;font-size:12px;font-weight:bold;letter-spacing:1.6px;text-transform:uppercase;">You&rsquo;re Registered</div>'
            . '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:26px;color:#2b2c26;margin-top:8px;">Thank you, ' . $hi . '.</div>'
            . '</td></tr>'
            . '<tr><td style="' . $p . '">Your payment' . ($amount !== '' ? ' of <strong>' . $x($amount) . '</strong>' : '') . ' is complete and your place is reserved' . ($wk_date !== '' ? ' for the Weekend Marriage Experience' : '') . '.</td></tr>'
            . $weekend_box
            . '<tr><td style="' . $p . 'padding-top:14px;">Someone from our team will personally reach out soon with the schedule, the venue address, and everything you need to prepare.</td></tr>'
            . '<tr><td style="' . $p . 'padding-top:14px;">We&rsquo;re so glad you&rsquo;re here. Building a marriage filled with <em style="color:#5f7350;">safety, connection, light, and life</em> starts with a single step &mdash; and you just took it.</td></tr>'
            . '<tr><td style="padding:22px 28px 6px;"><div style="border-top:1px solid #e7e0d1;"></div></td></tr>'
            . '<tr><td style="padding:6px 28px 26px;color:#8a8d84;font-size:13px;line-height:1.6;">Have a question in the meantime? Just reply to this email &mdash; we&rsquo;d love to hear from you.</td></tr>'
            . '<tr><td style="background:#f6efe0;padding:16px 28px;color:#8a8d84;font-size:12px;text-align:center;line-height:1.5;">ONE in Marriage &middot; A Pattern-Aware Marriage Experience</td></tr>';
        $subject = 'You\'re registered' . ($wk_date !== '' ? ' for ' . $wk_date : '') . ' — ONE in Marriage';
        @send_email($submitter, $subject, branded_email($conf_inner), $team_first !== '' ? $team_first : null);
    } catch (Throwable $e) { /* never block the thank-you page */ }
}
