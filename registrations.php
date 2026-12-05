<?php
/**
 * ONE in Marriage — the registration list.
 * Every couple for each weekend: names, emails, phones, and whether they paid.
 * Nothing on this page emails anyone. The team can correct a couple's details;
 * those edits live in registration-edits.json ABOVE public_html and are laid
 * over the live list. Stripe, the survey and the games are never changed.
 *
 *   Payments        live from Stripe (both prices, refunds, bank payments in progress)
 *   No website pay  couples who finished the survey, or were added by hand on
 *                   send-survey.php, with no payment through the website
 *   Didn't finish   people who filled in the form but left before paying
 *
 * Visit: https://oneinmarriage.com/registrations.php  (team password)
 */
require __DIR__ . '/payment-config.php';
foreach (['weekends.php', 'survey-files.php'] as $f) { if (is_file(__DIR__ . '/' . $f)) { require_once __DIR__ . '/' . $f; } }

$NONCE = base64_encode(random_bytes(16));
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
// Personal details: nothing but this page's own script may run here.
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$NONCE'; style-src 'unsafe-inline'; font-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

// Same rule as the other team pages: no password file, no page.
$PASSWORD = '';
if (is_file(__DIR__ . '/team-password.php')) {
    require __DIR__ . '/team-password.php';
    $PASSWORD = isset($TEAM_PASSWORD) ? (string)$TEAM_PASSWORD : '';
}
if ($PASSWORD === '' || $PASSWORD === 'CHANGE_THIS_PASSWORD') {
    http_response_code(503);
    exit('This page is not set up yet: upload team-password.php with the team password in it.');
}
// Logged in once per visit (team-session.php). After logging in the page
// reloads itself, so a refresh never asks to send the form again.
require __DIR__ . '/team-session.php';
[$ok, $wrongPw, $freshPw] = team_auth($PASSWORD);
if ($ok && team_is_post() && ($_POST['do'] ?? '') !== 'save') { team_done(); }

require_once __DIR__ . '/registration-data.php';

function rg_card($c) {
    [$label, $cls, $line] = rg_status($c);
    $two = count($c['people']) > 1;
    $find = rg_lower(implode(' ', array_map(function ($p) { return rg_full($p) . ' ' . $p['email'] . ' ' . $p['phone'][0] . ' ' . preg_replace('/\D/', '', $p['phone'][1]); }, $c['people'])));
    $o = '<article class="couple s-' . $cls . '" id="' . rg_h($c['key']) . '" data-find="' . rg_h($find) . '">'
       . '<header><svg class="rings" viewBox="0 0 92 56" aria-hidden="true"><circle cx="30" cy="28" r="25"/>' . ($two ? '<circle cx="62" cy="28" r="25"/>' : '')
       . '<text x="' . ($two ? 22 : 30) . '" y="34">' . rg_h(rg_initial($c['people'][0])) . '</text>' . ($two ? '<text x="70" y="34">' . rg_h(rg_initial($c['people'][1])) . '</text>' : '') . '</svg>'
       . '<div class="names"><h3>' . rg_h(rg_title($c)) . '</h3><p>' . rg_h($line) . ($c['at'] ? ' · ' . rg_h(($c['state'] === 'unfinished' || $c['state'] === 'nopay' ? 'tried ' : 'registered ') . date('M j', $c['at'])) : '') . '</p></div>'
       . '<span class="status">' . rg_h($label) . '</span></header><div class="pair' . ($two ? '' : ' one') . '">';
    foreach ($c['people'] as $p) {
        $o .= '<div class="person"><b>' . rg_h(rg_full($p) ?: 'Name not given') . '</b>';
        $o .= $p['email'] !== '' ? '<a class="line" href="mailto:' . rg_h($p['email']) . '">' . rg_h($p['email']) . '</a>' : '<span class="line none">No email</span>';
        $o .= $p['phone'][1] !== '' ? '<span class="line tel"><a href="tel:' . rg_h($p['phone'][1]) . '">' . rg_h($p['phone'][0]) . '</a><a class="txt" href="sms:' . rg_h($p['phone'][1]) . '">Text</a></span>' : '<span class="line none">No phone on file</span>';
        $o .= '</div>';
    }
    if ($c['weekend'] === '' && $c['raw'] !== '') { $o .= '<p class="pref">Weekend as written: ' . rg_h($c['raw']) . '</p>'; }
    if ($c['note'] !== '') { $o .= '<p class="pref">Note: <b>' . rg_h($c['note']) . '</b></p>'; }
    if (!empty($c['formphone'])) { $o .= '<p class="pref">Phone numbers are from the form they started.</p>'; }
    if ($c['pref'] !== '' && $c['state'] !== 'unfinished') { $o .= '<p class="pref">Best way to reach them: <b>' . rg_h($c['pref']) . '</b></p>'; }
    if ($c['lost']) { $o .= '<p class="pref">An earlier edit for ' . rg_h(implode(' and ', array_filter($c['lost'])) ?: 'one person') . ' no longer matches anyone here.</p>'; }
    global $canEdit;
    return $o . '</div><div class="foot"><span>' . ($c['edited'] ? 'Edited by hand ' . rg_h(date('M j', $c['edited'])) : '') . '</span>'
        . ($canEdit ? '<button type="button" class="edit" data-edit="' . rg_h($c['key']) . '" aria-label="Edit ' . rg_h(rg_title($c)) . '">Edit</button>' : '') . '</div></article>';
}

date_default_timezone_set('America/Denver');
$recs = []; $stripe = ['error' => '', 'refunds' => true]; $surveyOk = true; $weeks = []; $data = []; $forms = [];
$EDITS = dirname(__DIR__) . '/registration-edits.json';
$saving = ($_POST['do'] ?? '') === 'save';
if ($saving && (!$ok || !team_may_act($freshPw))) { http_response_code(403); header('Content-Type: application/json'); exit(json_encode(['ok' => false, 'message' => 'Your login didn\'t go through. Refresh and log in again.'])); }
if ($ok) {
    $stripe = rg_sessions($STRIPE_SECRET_KEY);
    [$recs, $surveyOk] = rg_build($stripe['list'], dirname(__DIR__) . '/survey-people.json');
    if ($saving) {
        [$code, $message] = rg_save($EDITS, $recs, $_POST, $stripe['error']);
        http_response_code($code); header('Content-Type: application/json');
        exit(json_encode(['ok' => $code === 200, 'message' => $message]));
    }
    $edits = rg_edits_load($EDITS);
    $editsOk = $edits !== false;
    $canEdit = $editsOk && $stripe['error'] === '';
    $recs = rg_apply($recs, $editsOk ? $edits : []);
    $names = function_exists('oim_weekends') ? oim_weekends() : [];
    foreach ($recs as $c) { if ($c['weekend'] === '') { $names[] = ''; break; } }
    foreach ($names as $w) {
        [$d, $place] = $w === '' ? ['No weekend', 'Not matched to a weekend'] : oim_weekend_parts($w);
        $weeks[] = ['name' => $w, 'date' => $d, 'place' => $place, 'end' => $w === '' ? 0 : oim_weekend_end($w),
            'recs' => array_values(array_filter($recs, function ($c) use ($w) { return $c['weekend'] === $w; }))];
    }
}
$current = 0;
foreach ($weeks as $i => $w) { if ($w['end'] >= strtotime('today')) { $current = $i; break; } }
$max = isset($MAX_COUPLES) ? (int)$MAX_COUPLES : 25;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Registrations — ONE in Marriage</title>
<link rel="icon" href="assets/images/favicon.svg" type="image/svg+xml">
<style>
@font-face{font-family:'Lora';font-weight:500 600;font-display:swap;src:url(assets/fonts/lora-latin.woff2) format('woff2')}
@font-face{font-family:'Lora';font-style:italic;font-weight:500;font-display:swap;src:url(assets/fonts/lora-italic-latin.woff2) format('woff2')}
@font-face{font-family:'Outfit';font-weight:400 800;font-display:swap;src:url(assets/fonts/outfit-latin.woff2) format('woff2')}
:root{--cream:#faf6ee;--paper:#fffdf8;--ink:#2b2c26;--body:#5f635b;--muted:#6f7269;--line:#e7e0d1;--sage:#7d9068;--sage-deep:#4f6341;--sage-soft:#e9efe1;--gold:#c6a765;--gold-2:#e2c98f;--night:#122029;--red:#a3472f}
*{box-sizing:border-box}
[hidden]{display:none!important}
html{-webkit-text-size-adjust:100%;scroll-behavior:smooth}
body{margin:0;background:var(--cream);color:var(--ink);font:400 16px/1.5 'Outfit',system-ui,sans-serif}
button,input{font:inherit;color:inherit}
a{color:inherit}
h1,h2,h3{font-family:'Lora',Georgia,serif;font-weight:600;margin:0;line-height:1.15;text-wrap:balance}
:focus-visible{outline:2px solid var(--gold);outline-offset:3px}
.in{width:min(1080px,100%);margin:0 auto;padding-inline:20px}
.hero{background:var(--night);color:#f3ecdc;padding:22px 0 0}
.bar{display:flex;align-items:center;gap:12px;font-weight:600}
.bar i{width:32px;height:32px;border:2px solid var(--gold);border-radius:50%;display:grid;place-items:center;font:600 16px 'Lora',serif;color:var(--gold-2)}
.bar form{margin-left:auto}
.ghost{min-height:40px;padding:0 16px;border:1px solid rgba(255,255,255,.28);border-radius:999px;background:none;color:inherit;font-weight:600;cursor:pointer}
.ghost:hover{border-color:var(--gold-2)}
.weeks{display:flex;gap:28px;margin-top:34px;border-bottom:1px solid rgba(255,255,255,.14);overflow-x:auto}
.weeks button{flex:none;padding:0 0 13px;border:0;border-bottom:3px solid transparent;background:none;text-align:left;color:#aab4b3;cursor:pointer}
.weeks button b{display:block;font-size:17px;font-weight:600}
.weeks button span{font-size:14px}
.weeks button[aria-selected=true]{color:#fff;border-color:var(--gold)}
.lead{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,6fr);gap:48px;align-items:center;padding:44px 0 50px}
.count{font:600 clamp(5.5rem,15vw,9.5rem)/.82 'Lora',serif;letter-spacing:-.04em;color:var(--gold-2);font-variant-numeric:lining-nums}
.lead h1{font-size:clamp(1.6rem,4vw,2.3rem);margin-top:20px}
.lead p{margin:10px 0 0;color:#c3cac8;max-width:38ch}
.lead p b{color:#fff;font-weight:600}
.field{display:grid;grid-template-columns:repeat(5,1fr);gap:20px 14px;list-style:none;margin:0;padding:0}
.field svg{display:block;width:100%;max-width:74px;margin:auto;overflow:visible}
.field circle{fill:none;stroke:rgba(255,255,255,.2);stroke-width:2}
.field .on circle{stroke:var(--gold);fill:rgba(198,167,101,.16);stroke-width:2.6}
.field .on text{fill:#fff;font:600 17px 'Lora',serif;text-anchor:middle}
.field a{display:block;border-radius:30px;transition:transform .18s ease}
.field a:hover{transform:translateY(-3px)}
.tools{display:flex;flex-wrap:wrap;gap:10px;padding:24px 0 4px}
.tools input{flex:1 1 240px;min-width:0;min-height:48px;padding:0 18px;border:1.5px solid var(--line);border-radius:999px;background:var(--paper)}
.tools button{min-height:48px;padding:0 18px;border:1.5px solid var(--line);border-radius:999px;background:var(--paper);font-weight:600;cursor:pointer}
.tools button:hover{border-color:var(--sage);background:var(--sage-soft)}
.group{padding-top:34px}
.group>h2{font-size:1.45rem}
.group>p{margin:5px 0 0;color:var(--body);max-width:64ch}
.list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-top:18px}
.couple{background:var(--paper);border:1px solid var(--line);border-radius:22px;overflow:hidden;scroll-margin-top:16px;display:flex;flex-direction:column}
.couple:target{border-color:var(--gold);box-shadow:0 0 0 3px rgba(198,167,101,.28)}
.couple header{display:grid;grid-template-columns:78px minmax(0,1fr);gap:4px 14px;align-items:center;padding:20px 20px 18px}
.rings{width:78px;grid-row:1/3}
.rings circle{fill:rgba(125,144,104,.1);stroke:var(--sage);stroke-width:2}
.rings text{font:600 18px 'Lora',serif;fill:var(--sage-deep);text-anchor:middle}
.s-open .rings circle{stroke:#b9b4a5;fill:none;stroke-dasharray:4 4}.s-open .rings text{fill:var(--muted)}
.s-bad .rings circle{stroke:var(--red);fill:none}.s-bad .rings text{fill:var(--red)}
.s-wait .rings circle{stroke:var(--gold);fill:rgba(198,167,101,.12)}
.names h3{font-size:1.28rem;overflow-wrap:anywhere}
.names p{margin:3px 0 0;font-size:14px;color:var(--muted)}
.status{justify-self:start;grid-column:2;margin-top:5px;padding:4px 12px;border-radius:999px;font-size:14px;font-weight:700;background:#efeade;color:#5c594c}
.s-paid .status{background:var(--sage-deep);color:#fff}
.s-wait .status{background:#f3e7c9;color:#6b4f14}
.s-bad .status{background:#f6e2dc;color:#8b3721}
.pair{display:grid;grid-template-columns:1fr 1fr;grid-template-rows:1fr;border-top:1px solid var(--line);flex:1}
.pair.one{grid-template-columns:1fr}
.person{padding:16px 20px 18px;min-width:0}
.person+.person{border-left:1px solid var(--line)}
.person b{font-weight:600}
.line{display:block;margin-top:5px;font-size:15px;color:var(--sage-deep);overflow-wrap:anywhere;text-decoration:none;padding:3px 0}
a.line:hover,.tel a:hover{text-decoration:underline}
.tel{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;font-variant-numeric:tabular-nums}
.tel a{text-decoration:none;white-space:nowrap}
.txt{padding:2px 11px;border:1px solid var(--line);border-radius:999px;font-size:13px;font-weight:600}
.none{color:var(--muted);font-size:14px}
.pref{grid-column:1/-1;margin:0;padding:11px 20px;border-top:1px solid var(--line);font-size:14px;color:var(--body)}
.foot{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 12px 8px 20px;border-top:1px solid var(--line);font-size:14px;color:var(--muted)}
.edit{min-height:40px;padding:0 18px;border:1.5px solid var(--line);border-radius:999px;background:none;color:var(--sage-deep);font-weight:600;cursor:pointer}
.edit:hover{border-color:var(--sage);background:var(--sage-soft)}
dialog{width:min(640px,calc(100% - 24px));max-height:calc(100dvh - 24px);padding:0;border:0;border-radius:24px;background:var(--paper);color:var(--ink);overflow:hidden}
dialog::backdrop{background:rgba(18,32,41,.62)}
dialog form{display:flex;flex-direction:column;max-height:calc(100dvh - 24px)}
dialog header{display:flex;align-items:center;gap:12px;padding:18px 14px 16px 24px;background:var(--night);color:#fff}
dialog header h2{font-size:1.3rem;flex:1;overflow-wrap:anywhere}
.x{width:44px;height:44px;border:0;border-radius:50%;background:none;font-size:26px;line-height:1;cursor:pointer}
.x:hover{background:rgba(255,255,255,.12)}
dialog .body{padding:20px 24px 8px;overflow-y:auto}
#people{display:grid;grid-template-columns:1fr 1fr;gap:0 26px}
dialog fieldset{border:0;margin:0 0 14px;padding:0;min-width:0}
dialog legend{padding:0 0 8px;font:600 1.1rem 'Lora',serif}
dialog label{display:block;margin-bottom:12px;font-size:14px;font-weight:600}
dialog label span{font-weight:400;color:var(--muted)}
dialog label input:not([type=radio]){display:block;width:100%;min-height:46px;margin-top:5px;padding:0 14px;border:1.5px solid var(--line);border-radius:12px;background:#fff;font-size:16px;font-weight:400}
dialog label input:focus{outline:2px solid var(--sage);outline-offset:1px}
.was{display:block;margin-top:4px;font-weight:400;font-size:13px;color:var(--muted);overflow-wrap:anywhere}
.pay{border-top:1px solid var(--line)!important;padding-top:16px!important}
.pay legend{float:left;width:100%}.pay legend+*{clear:both}
#pays label{display:flex;align-items:center;gap:12px;min-height:50px;margin-bottom:8px;padding:8px 14px;border:1.5px solid var(--line);border-radius:14px;background:#fff;font-size:16px;cursor:pointer}
#pays label:has(:checked){border-color:var(--sage);background:var(--sage-soft)}
#pays input{width:20px;height:20px;margin:0;accent-color:var(--sage-deep);flex:none}
#pays small{display:block;font-weight:400;color:var(--body);font-size:14px}
#handBox{padding-top:4px}
.ferr{margin:0;padding:10px 24px;background:#f6e2dc;color:#7c301d;font-weight:600}
dialog footer{display:flex;gap:10px;align-items:center;justify-content:flex-end;padding:14px 24px 18px;border-top:1px solid var(--line);flex-wrap:wrap}
dialog footer button{min-height:48px;padding:0 24px;border-radius:999px;font-weight:700;cursor:pointer;border:1.5px solid var(--line);background:none}
dialog footer .save{background:var(--sage-deep);border-color:var(--sage-deep);color:#fff}
dialog footer .save[disabled]{opacity:.6;cursor:default}
dialog footer .undo{margin-right:auto;padding:0 4px;border:0;color:var(--red);font-weight:600;text-decoration:underline}
details.group summary{cursor:pointer;font:600 1.25rem 'Lora',serif;padding:4px 0}
details.group>p{margin-top:8px}
.note{margin-top:20px;padding:14px 18px;border-radius:14px;background:#f6e2dc;color:#7c301d}
.empty{margin-top:18px;padding:36px 24px;border:1.5px dashed #d5ccb8;border-radius:22px;text-align:center;color:var(--body)}
footer{padding:54px 0 60px;color:var(--muted);font-size:14px}
.toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);padding:12px 22px;border-radius:999px;background:var(--night);color:#fff;font-weight:600;width:max-content;max-width:calc(100% - 32px)}
.login{min-height:100vh;display:grid;place-items:center;background:var(--night);color:#f3ecdc;padding:24px}
.login form{width:min(380px,100%);text-align:center}
.login svg{width:128px;overflow:visible}
.login circle{fill:rgba(198,167,101,.12);stroke:var(--gold);stroke-width:2}
.login h1{font-size:2.1rem;margin:22px 0 8px}
.login p{margin:0 0 24px;color:#c3cac8}
.login label{display:block;text-align:left;font-weight:600;margin-bottom:7px}
.pwrow{position:relative}
.login input{width:100%;min-height:54px;padding:0 84px 0 20px;border:1px solid rgba(255,255,255,.25);border-radius:999px;background:rgba(255,255,255,.07);color:#fff}
.pwrow button{position:absolute;right:6px;top:6px;height:42px;padding:0 16px;border:0;border-radius:999px;background:none;color:var(--gold-2);font-weight:600;cursor:pointer}
.go{width:100%;min-height:54px;margin-top:12px;border:0;border-radius:999px;background:var(--gold);color:var(--night);font-weight:700;cursor:pointer}
.login .err{color:#f3b6a4;margin:14px 0 0}
@media(max-width:860px){.lead{grid-template-columns:1fr;gap:38px;padding:36px 0 42px}.list{grid-template-columns:minmax(0,1fr)}.field{gap:18px 12px}.field svg{max-width:62px}}
@media(max-width:520px){.in{padding-inline:16px}.pair{grid-template-columns:minmax(0,1fr);grid-template-rows:none}.person+.person{border-left:0;border-top:1px solid var(--line)}.tools button{flex:1 1 calc(50% - 5px);padding:0 10px}.couple header{grid-template-columns:66px minmax(0,1fr);padding:18px 16px 16px}.rings{width:66px}.person,.pref{padding-inline:16px}.line{padding:5px 0}}
@media(max-width:520px){#people{grid-template-columns:minmax(0,1fr)}dialog .body{padding-inline:18px}dialog header{padding-left:18px}dialog footer{padding-inline:18px}dialog footer .save{flex:1}.foot{padding-left:16px}}
@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}.field a{transition:none}}
@media print{.hero{background:none;color:#000;padding:0}.weeks,.field,.tools,.bar form,.txt,footer,.toast,.foot,dialog{display:none!important}.lead{display:block;padding:8px 0}.count{color:#000;font-size:3rem}.lead p,.lead p b{color:#333}.couple{break-inside:avoid;border-color:#bbb}.s-paid .status{background:none;color:#000;border:1px solid #000}.group{padding-top:18px}}
</style>
</head>
<body>
<?php if (!$ok): ?>
<main class="login">
  <form method="POST">
    <svg viewBox="0 0 92 56" aria-hidden="true"><circle cx="30" cy="28" r="25"/><circle cx="62" cy="28" r="25"/></svg>
    <h1>Registrations</h1>
    <p>Every couple, in one place.</p>
    <label for="pw">Team password</label>
    <div class="pwrow"><input type="password" name="pw" id="pw" autocomplete="current-password" required autofocus><button type="button" id="show">Show</button></div>
    <button class="go">Open the list</button>
    <?php if ($wrongPw): ?><p class="err" role="alert">That password isn&rsquo;t right. Try again.</p><?php endif; ?>
  </form>
</main>
<script nonce="<?php echo $NONCE; ?>">
document.getElementById('show').onclick=function(){var p=document.getElementById('pw'),t=p.type==='text';p.type=t?'password':'text';this.textContent=t?'Show':'Hide';p.focus();};
</script>
<?php else: ?>
<div class="hero"><div class="in">
  <div class="bar"><i>1</i><span>ONE in Marriage</span><form method="<?php echo team_sessions_work() ? 'GET' : 'POST'; ?>"><?php if (!team_sessions_work()) { echo team_tokenfield(); } ?><button class="ghost">Refresh</button></form><?php echo team_signout_link(); ?><span id="auth" hidden><?php echo team_tokenfield(); ?></span></div>
  <div class="weeks" role="tablist" aria-label="Weekend">
  <?php foreach ($weeks as $i => $w): ?>
    <button role="tab" id="tab<?php echo $i; ?>" aria-controls="wk<?php echo $i; ?>" aria-selected="<?php echo $i === $current ? 'true' : 'false'; ?>" data-week="<?php echo $i; ?>"><b><?php echo rg_h($w['date']); ?></b><span><?php echo rg_h($w['place']); ?></span></button>
  <?php endforeach; ?>
  </div>
<?php
$bodies = [];
foreach ($weeks as $i => $w):
    $g = ['paid' => [], 'care' => [], 'nopay' => [], 'unfinished' => [], 'removed' => []];
    foreach ($w['recs'] as $c) {
        $g[rg_group($c)][] = $c;
        if ($canEdit) {
            $ppl = [];
            foreach ($c['orig'] as $j => $op) { $p = $c['people'][$j]; $ppl[] = ['ref' => rg_ref($op), 'first' => $p['first'], 'last' => $p['last'], 'email' => $p['email'], 'phone' => $p['phone'][0], 'was' => ['first' => $op['first'], 'last' => $op['last'], 'email' => $op['email'], 'phone' => $op['phone'][0]]]; }
            $auto = rg_status(['pay' => 'auto'] + $c);
            $forms[$c['key']] = ['title' => rg_title($c), 'rev' => $c['rev'], 'people' => $ppl, 'pay' => $c['pay'], 'base' => $c['base'], 'auto' => $auto[0], 'amount' => $c['amount'] ? rtrim(rtrim(number_format($c['amount'] / 100, 2, '.', ''), '0'), '.') : '', 'note' => $c['note'], 'edited' => (bool)$c['edited'] || (bool)$c['lost']];
        }
        if (!$c['removed']) {
            [$label, , $line] = rg_status($c);
            foreach ($c['people'] as $p) { $data[$i][] = ['couple' => rg_title($c), 'name' => rg_full($p), 'email' => $p['email'], 'phone' => $p['phone'][0], 'status' => $label, 'detail' => $line, 'paid' => rg_group($c) === 'paid', 'note' => $c['note'], 'contact' => $c['pref'], 'registered' => ($c['at'] && $c['state'] !== 'nopay') ? date('Y-m-d', $c['at']) : '']; }
        }
    }
    $bodies[$i] = $g;
    $paidN = count($g['paid']); $people = 0; $sum = 0; $handN = 0; $handSum = 0;
    foreach ($g['paid'] as $c) {
        $people += count($c['people']);
        if ($c['pay'] === 'paid') { $handN++; $handSum += rg_paid_cents($c); } else { $sum += rg_paid_cents($c); }
    }
    $off = count($g['nopay']);
?>
  <section class="lead" data-panel="<?php echo $i; ?>"<?php echo $i === $current ? '' : ' hidden'; ?>>
    <div>
      <div class="count"><?php echo $stripe['error'] === 'all' ? '–' : $paidN; ?></div>
      <h1><?php echo $stripe['error'] === 'all' ? 'Payments could not be loaded' : (($paidN === 1 ? 'couple paid' : 'couples paid') . ($handN ? '' : ' on the website')); ?></h1>
      <?php if ($stripe['error'] !== 'all'): ?><p><b><?php echo $people . ($people === 1 ? ' person' : ' people'); ?></b>, <b><?php echo rg_money($sum); ?></b> paid<?php if ($handN): ?> on the website by <?php echo $paidN - $handN; ?>. <b><?php echo $handN; ?></b> marked paid another way<?php if ($handSum): ?>, <b><?php echo rg_money($handSum); ?></b><?php endif; ?><?php endif; ?>.<?php if ($w['name'] !== ''): ?> <?php echo $max; ?> places this weekend.<?php endif; ?><?php if ($off): ?> Another <b><?php echo $off; ?></b> listed below <?php echo $off === 1 ? 'hasn&rsquo;t' : 'haven&rsquo;t'; ?> paid on the website.<?php endif; ?></p><?php endif; ?>
    </div>
    <?php if ($w['name'] !== ''): ?>
    <ul class="field" aria-label="<?php echo $paidN; ?> of <?php echo $max; ?> places taken">
      <?php for ($k = 0; $k < max($max, $paidN); $k++): $c = $g['paid'][$k] ?? null; ?>
      <li><?php if ($c): ?><a href="#<?php echo rg_h($c['key']); ?>" aria-label="<?php echo rg_h(rg_title($c)); ?>" title="<?php echo rg_h(rg_title($c)); ?>"><?php endif; ?><svg class="<?php echo $c ? 'on' : ''; ?>" viewBox="0 0 92 56" aria-hidden="true"><circle cx="30" cy="28" r="25"/><circle cx="62" cy="28" r="25"/><?php if ($c): ?><text x="22" y="34"><?php echo rg_h(rg_initial($c['people'][0])); ?></text><?php if (isset($c['people'][1])): ?><text x="70" y="34"><?php echo rg_h(rg_initial($c['people'][1])); ?></text><?php endif; ?><?php endif; ?></svg><?php if ($c): ?></a><?php endif; ?></li>
      <?php endfor; ?>
    </ul>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div></div>

<main class="in">
  <?php if ($stripe['error'] === 'all'): ?><p class="note" role="alert">Stripe didn&rsquo;t answer, so payments aren&rsquo;t shown. Nobody below should be treated as unpaid. Press Refresh to try again.</p><?php endif; ?>
  <?php if ($stripe['error'] === 'some'): ?><p class="note" role="alert">Only part of the payment list loaded. Press Refresh before relying on the totals.</p><?php endif; ?>
  <?php if ($stripe['error'] === '' && !$stripe['refunds']): ?><p class="note">Refunds couldn&rsquo;t be read from Stripe, so a refunded couple may still show as paid.</p><?php endif; ?>
  <?php if (!$surveyOk): ?><p class="note">The survey records couldn&rsquo;t be read, so couples with no website payment may be missing.</p><?php endif; ?>
  <?php if (!$editsOk): ?><p class="note" role="alert">Saved edits couldn&rsquo;t be read, so this shows the original details and editing is off. Tell Ryan.</p><?php endif; ?>
  <div class="tools">
    <input type="search" id="q" placeholder="Find a name, email or phone" aria-label="Find a name, email or phone">
    <button type="button" data-copy="email">Copy paid emails</button>
    <button type="button" data-copy="phone">Copy paid phones</button>
    <button type="button" id="csv">Spreadsheet</button>
    <button type="button" id="print">Print</button>
  </div>
<?php foreach ($weeks as $i => $w): $g = $bodies[$i]; ?>
  <div id="wk<?php echo $i; ?>" role="tabpanel" aria-labelledby="tab<?php echo $i; ?>" data-panel="<?php echo $i; ?>"<?php echo $i === $current ? '' : ' hidden'; ?>>
    <section class="group"><h2>Registered and paid</h2>
      <?php if ($g['paid']): ?><div class="list"><?php foreach ($g['paid'] as $c) { echo rg_card($c); } ?></div>
      <?php elseif ($stripe['error'] !== 'all'): ?><div class="empty">No couples have paid for this weekend yet. They appear here as soon as they pay on the website.</div><?php endif; ?>
    </section>
    <?php if ($g['care']): ?><section class="group"><h2>Check these payments</h2><p>Still processing, failed, or refunded. Not counted above.</p><div class="list"><?php foreach ($g['care'] as $c) { echo rg_card($c); } ?></div></section><?php endif; ?>
    <?php if ($g['nopay']): ?><section class="group"><h2><?php echo $stripe['error'] !== '' ? 'Payment unknown' : 'No website payment'; ?></h2><p><?php echo $stripe['error'] !== '' ? 'The payment list didn&rsquo;t fully load, so these couples may have paid.' : 'They took the survey or were added by hand, but no payment came through the website. They may have paid another way.'; ?></p><div class="list"><?php foreach ($g['nopay'] as $c) { echo rg_card($c); } ?></div></section><?php endif; ?>
    <?php if ($g['unfinished']): ?><details class="group"><summary>Started but didn&rsquo;t pay (<?php echo count($g['unfinished']); ?>)</summary><p>They filled in the form and left at the payment page.</p><div class="list"><?php foreach ($g['unfinished'] as $c) { echo rg_card($c); } ?></div></details><?php endif; ?>
    <?php if ($g['removed']): ?><details class="group"><summary>Removed on the survey page (<?php echo count($g['removed']); ?>)</summary><p>Not counted above. Put them back on the survey page to count them here.</p><div class="list"><?php foreach ($g['removed'] as $c) { echo rg_card($c); } ?></div></details><?php endif; ?>
    <p class="empty nomatch" hidden>No one matches that search in this weekend.</p>
  </div>
<?php endforeach; ?>
  <footer>Nothing here sends email. Edits change this list only, not Stripe, the survey or the games. Updated <?php echo date('M j, Y, g:i a'); ?> (Utah time).</footer>
</main>
<dialog id="dlg" aria-labelledby="dlgT"><form id="ef" novalidate>
  <header><h2 id="dlgT"></h2><button type="button" class="x" data-close aria-label="Close">&times;</button></header>
  <div class="body">
    <div id="people"></div>
    <fieldset class="pay"><legend>Payment</legend><div id="pays"></div>
      <div id="handBox" hidden><label>Amount paid <span>optional</span><input name="amount" inputmode="decimal" placeholder="1500" autocomplete="off" maxlength="20"></label></div>
    </fieldset>
    <label class="noteL">Note <span>optional, only the team sees it</span><input name="note" maxlength="200" placeholder="Paid by check" autocomplete="off"></label>
  </div>
  <p class="ferr" id="ferr" role="alert" hidden></p>
  <footer><button type="button" class="undo" id="undo" hidden>Undo all edits</button><button type="button" class="sec" data-close>Cancel</button><button class="save" id="save">Save</button></footer>
</form></dialog>
<div class="toast" id="toast" role="status" hidden></div>
<script type="application/json" id="data" nonce="<?php echo $NONCE; ?>"><?php echo json_encode(['rows' => (object)$data, 'forms' => (object)$forms, 'weeks' => array_column($weeks, 'date')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?></script>
<script nonce="<?php echo $NONCE; ?>">
(function(){
  var D=JSON.parse(document.getElementById('data').textContent),week=<?php echo (int)$current; ?>,q=document.getElementById('q'),timer;
  function all(s,r){return Array.prototype.slice.call((r||document).querySelectorAll(s));}
  function toast(m){var t=document.getElementById('toast');t.textContent=m;t.hidden=false;clearTimeout(timer);timer=setTimeout(function(){t.hidden=true;},3200);}
  function search(){
    var v=q.value.trim().toLowerCase(),digits=v.replace(/[\s().+-]/g,''),panel=document.getElementById('wk'+week),hits=0;
    if(/^1\d{10}$/.test(digits))digits=digits.slice(1);
    all('.couple',panel).forEach(function(c){var f=c.dataset.find,hit=!v||f.indexOf(v)>-1||(/^\d{3,}$/.test(digits)&&f.indexOf(digits)>-1);c.hidden=!hit;if(hit)hits++;});
    all('.group',panel).forEach(function(g){var cs=all('.couple',g),some=cs.some(function(c){return !c.hidden;});g.hidden=!!v&&!some;if(g.tagName==='DETAILS'){if(v&&some&&!g.open){g.open=true;g.dataset.auto='1';}else if(!v&&g.dataset.auto){g.open=false;delete g.dataset.auto;}}});
    panel.querySelector('.nomatch').hidden=!(v&&!hits);
  }
  function show(w){week=w;all('[data-panel]').forEach(function(p){p.hidden=+p.dataset.panel!==w;});all('[data-week]').forEach(function(b){var on=+b.dataset.week===w;b.setAttribute('aria-selected',on);b.tabIndex=on?0:-1;});search();}
  var tabs=all('[data-week]');
  tabs.forEach(function(b,i){b.onclick=function(){show(+b.dataset.week);};b.onkeydown=function(e){var d=e.key==='ArrowRight'?1:e.key==='ArrowLeft'?-1:0;if(!d)return;e.preventDefault();var t=tabs[(i+d+tabs.length)%tabs.length];show(+t.dataset.week);t.focus();};});
  all('.field a').forEach(function(a){a.addEventListener('click',function(){if(q.value){q.value='';search();}});});
  q.oninput=search;
  function rows(){return D.rows[week]||[];}
  function copy(text,msg){
    function old(){var t=document.createElement('textarea');t.value=text;t.style.position='fixed';t.style.opacity=0;document.body.appendChild(t);t.select();var ok=false;try{ok=document.execCommand('copy');}catch(e){}t.remove();toast(ok?msg:'Copying was blocked by this browser.');}
    if(navigator.clipboard&&window.isSecureContext)navigator.clipboard.writeText(text).then(function(){toast(msg);},old);else old();
  }
  all('[data-copy]').forEach(function(b){b.onclick=function(){var k=b.dataset.copy,seen={},out=[];rows().forEach(function(r){if(r.paid&&r[k]&&!seen[r[k]]){seen[r[k]]=1;out.push(r[k]);}});if(!out.length)return toast('No paid '+(k==='email'?'emails':'phone numbers')+' for this weekend yet.');copy(out.join(', '),out.length+' '+(k==='email'?'email':'phone number')+(out.length===1?'':'s')+' copied');};});
  document.getElementById('csv').onclick=function(){
    var r=rows();if(!r.length)return toast('Nobody to put in a spreadsheet for this weekend yet.');
    function cell(v){v=String(v==null?'':v);if(/^[=+\-@\t\r]/.test(v))v="'"+v;return '"'+v.replace(/"/g,'""')+'"';}
    var out=[['Couple','Name','Email','Phone','Payment','Detail','Note','Best contact','Registered']].concat(r.map(function(x){return [x.couple,x.name,x.email,x.phone,x.status,x.detail,x.note,x.contact,x.registered];})).map(function(l){return l.map(cell).join(',');}).join('\r\n');
    var a=document.createElement('a');a.href=URL.createObjectURL(new Blob(['﻿'+out],{type:'text/csv;charset=utf-8'}));a.download='registrations-'+D.weeks[week].toLowerCase().replace(/[^a-z0-9]+/g,'-')+'.csv';document.body.appendChild(a);a.click();a.remove();toast('Spreadsheet downloaded');
  };
  document.getElementById('print').onclick=function(){window.print();};
  // ----- editing -----
  var dlg=document.getElementById('dlg'),ef=document.getElementById('ef'),cur=null,key='',start='',busy=false;
  function el(t,a,kids){var e=document.createElement(t);for(var k in a||{})if(k==='text')e.textContent=a[k];else e.setAttribute(k,a[k]);(kids||[]).forEach(function(c){e.appendChild(c);});return e;}
  function input(label,name,p,f,attrs){
    var i=el('input',Object.assign({name:'p['+p.ref+']['+f+']',value:p[f]},attrs)),l=el('label',{},[document.createTextNode(label),i]);
    if(p[f]!==p.was[f])l.appendChild(el('span',{'class':'was',text:'Originally: '+(p.was[f]||'blank')}));return l;
  }
  function snap(){return new URLSearchParams(new FormData(ef)).toString();}
  function err(m){var f=document.getElementById('ferr');f.textContent=m||'';f.hidden=!m;}
  function hand(){document.getElementById('handBox').hidden=ef.elements.pay.value!=='paid';}
  function open(k){
    cur=D.forms[k];key=k;if(!cur)return;
    document.getElementById('dlgT').textContent='Edit '+cur.title;err('');
    var box=document.getElementById('people');box.textContent='';
    cur.people.forEach(function(p,i){box.appendChild(el('fieldset',{},[el('legend',{text:cur.people.length>1?'Partner '+(i+1):'Details'}),
      input('First name','first',p,'first',{maxlength:60,autocomplete:'off'}),input('Last name','last',p,'last',{maxlength:60,autocomplete:'off'}),
      input('Email','email',p,'email',{type:'email',maxlength:254,autocomplete:'off'}),input('Phone','phone',p,'phone',{type:'tel',maxlength:40,autocomplete:'off'})]));});
    var ps=document.getElementById('pays');ps.textContent='';
    [['auto','Go by the website','Right now: '+cur.auto],['paid','Paid another way','Check, cash, Venmo or anything off the website'],['unpaid','Not paid',cur.base==='paid'?'The website shows a payment, so double check first':'You know they haven\u2019t paid']].forEach(function(o){
      if(o[0]==='paid'&&cur.base==='paid')return;
      var r=el('input',{type:'radio',name:'pay',value:o[0]});r.checked=cur.pay===o[0];r.onchange=hand;
      ps.appendChild(el('label',{},[r,el('div',{},[document.createTextNode(o[1]),el('small',{text:o[2]})])]));});
    ef.elements.amount.value=cur.amount;ef.elements.note.value=cur.note;document.getElementById('undo').hidden=!cur.edited;hand();start=snap();dlg.showModal();dlg.querySelector('.body').scrollTop=0;
  }
  function send(reset){
    if(busy)return;busy=true;var b=document.getElementById('save');b.disabled=true;b.textContent='Saving\u2026';err('');
    var d=new URLSearchParams(new FormData(ef));var au=document.querySelector('#auth input');d.set(au.name,au.value);d.set('do','save');d.set('key',key);d.set('rev',cur.rev);if(reset)d.set('reset','1');
    function fail(m){busy=false;b.disabled=false;b.textContent='Save';err(m);}
    fetch(location.pathname,{method:'POST',body:d,cache:'no-store'}).then(function(r){return r.json();}).then(function(r){
      if(!r.ok)return fail(r.message);
      try{sessionStorage.setItem('rg-back',JSON.stringify({week:week,key:key,msg:r.message}));}catch(e){}
      document.querySelector('.bar form').submit();
    }).catch(function(){fail('That didn\u2019t go through. Check your internet, then try again.');});
  }
  function close(){if(busy)return;if(snap()!==start&&!confirm('Close without saving your changes?'))return;dlg.close();}
  all('[data-edit]').forEach(function(b){b.onclick=function(){open(b.dataset.edit);};});
  all('[data-close]').forEach(function(b){b.onclick=close;});
  dlg.addEventListener('cancel',function(e){e.preventDefault();close();});
  ef.onsubmit=function(e){e.preventDefault();if(snap()===start){dlg.close();return;}send(false);};
  document.getElementById('undo').onclick=function(){if(confirm('Put '+cur.title+' back to their original details?'))send(true);};
  show(week);
  try{var back=JSON.parse(sessionStorage.getItem('rg-back')||'null');sessionStorage.removeItem('rg-back');
    if(back){if(document.getElementById('wk'+back.week))show(back.week);toast(back.msg);var card=document.getElementById(back.key);if(card){var dt=card.closest('details');if(dt)dt.open=true;try{history.scrollRestoration='manual';}catch(e){}var go=function(){card.scrollIntoView({block:'center',behavior:'instant'});};go();addEventListener('load',function(){setTimeout(go,60);});}}
  }catch(e){}
})();
</script>
<?php endif; ?>
</body>
</html>
