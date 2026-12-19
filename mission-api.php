<?php
/**
 * Mission Control — shared game state for each couple, plus operator actions.
 *
 * Players:  game.html?k=<44 hex>  — the key names the couple and which partner
 *           is holding the phone. Both phones read and write the same game.
 * Operator: operator.html — uses the team password from team-password.php.
 *
 * Data lives ABOVE public_html in mission-data/ so it can never be downloaded:
 *   mission-data/couples/<id>.json   shared state + the two player keys
 *   mission-data/games/<id>.json     a couple's personalized game file (if any)
 *   mission-data/removed/            couples the operator removed (kept, not deleted)
 * Private journals never reach the server; they stay on each person's phone.
 */
/* auto-build.php loads this file as a library (OIM_LIB): the functions only, no
   request handling, and fail() throws instead of answering the browser. */
if (!defined('OIM_LIB')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}
class OimFail extends Exception {}
/** A grade right after another one: the game asks "catching up?" and sends it again with again=true. */
class OimAgain extends RuntimeException {}
function out($a, $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function fail($msg, $code = 400, $extra = []) { if (defined('OIM_LIB') || !empty($GLOBALS['oim_throw'])) throw new OimFail($msg, $code); out(array_merge(['ok' => false, 'error' => $msg], $extra), $code); }

if (!defined('OIM_LIB')) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Use POST.', 405);
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 6000000) fail('That request is too large.', 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) fail('Bad request.');
    $action = (string)($in['action'] ?? '');
}

const SLOTS = ['partner_a', 'partner_b'];
const GRADES = ['A', 'B', 'C', 'D', 'F', 'U'];
const BUILTIN_TITLE = 'Mission Impossible: Operation ONE';

/* ---------- storage ---------- */
/** Where the data lives: the folder above public_html. A test copy of the site in a
    subfolder (like /dev2) names its own folder in data-folder.php, so its test
    couples stay outside public_html and never mix with the live ones. */
function data_root() {
    static $root = null;
    if ($root === null) {
        $root = dirname(__DIR__);
        if (is_file(__DIR__ . '/data-folder.php')) { $r = include __DIR__ . '/data-folder.php'; if (is_string($r) && $r !== '') $root = rtrim($r, '/'); }
    }
    return $root;
}
function md_dir($sub = '') {
    $d = data_root() . '/mission-data' . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}
function couple_path($id) { return md_dir('couples') . '/' . $id . '.json'; }
function game_path($id) { return md_dir('games') . '/' . $id . '.json'; }
function valid_id($id) { return is_string($id) && preg_match('/^[a-f0-9]{12}$/', $id); }

function read_couple($id) {
    if (!valid_id($id)) return null;
    $p = couple_path($id);
    if (!is_file($p)) return null;
    $c = json_decode((string)file_get_contents($p), true);
    return is_array($c) ? $c : null;
}
/** Locked read-modify-write. $fn receives the couple by reference and may throw. */
function with_couple($id, $fn) {
    $p = couple_path($id);
    $fh = @fopen($p, 'c+');
    if (!$fh) fail('The game could not be opened. Please try again.', 500);
    flock($fh, LOCK_EX);
    $c = json_decode((string)stream_get_contents($fh), true);
    if (!is_array($c)) { flock($fh, LOCK_UN); fclose($fh); fail('This game no longer exists.', 404); }
    try { $fn($c); }
    catch (RuntimeException $e) { flock($fh, LOCK_UN); fclose($fh); fail($e->getMessage(), 409, ['state' => public_state($c)] + ($e instanceof OimAgain ? ['again' => true] : [])); }
    $c['rev'] = (int)($c['rev'] ?? 0) + 1;
    $c['updated'] = gmdate('c');
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    return $c;
}
function create_file($path, $data) {
    $tmp = $path . '.tmp' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) === false) fail('Could not save. Please try again.', 500);
    rename($tmp, $path);
}
function need($test, $msg) { if (!$test) throw new RuntimeException($msg); }

/* ---------- dates ---------- */
function zone($tz) { try { return new DateTimeZone($tz ?: 'America/Denver'); } catch (Exception $e) { return new DateTimeZone('America/Denver'); } }
function today_in($tz) { return (new DateTime('now', zone($tz)))->format('Y-m-d'); }
function valid_date($s) { if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false; $d = DateTime::createFromFormat('!Y-m-d', $s); return $d && $d->format('Y-m-d') === $s; }
function days_between($a, $b) { return (int)round((strtotime($a . ' 12:00:00 UTC') - strtotime($b . ' 12:00:00 UTC')) / 86400); }
function started($c) {
    if (empty($c['startDate'])) return false;
    foreach (SLOTS as $s) { $m = $c['commits'][$s] ?? null; if (!$m || ($m['startDate'] ?? '') !== $c['startDate']) return false; }
    return true;
}
/** Progression: the current mission is the first day without a settled grade. Grading a day unlocks the next. */
function current_day($c) { for ($d = 1; $d <= 90; $d++) if (empty($c['grades'][$d])) return $d; return 91; }
function day_info($c) {
    $t = today_in($c['settings']['tz'] ?? 'America/Denver');
    $cur = current_day($c);
    $open = started($c) && $t >= $c['startDate'];
    return ['committed' => started($c), 'started' => $open, 'day' => min(90, $cur), 'cur' => $cur, 'finished' => $cur > 90, 'today' => $t];
}

/* ---------- state shape ---------- */
function blank_state() {
    return ['startDate' => null, 'startBy' => null, 'commits' => ['partner_a' => null, 'partner_b' => null],
        'grades' => [], 'accepted' => [], 'offDuty' => [], 'claims' => [], 'redeemed' => [], 'souvenirs' => [],
        'agreement' => [], 'pauses' => [], 'nicks' => [], 'team' => '', 'villain' => '', 'rev' => 0];
}
function obj($a) { return (is_array($a) && count($a)) ? $a : new stdClass(); }
function public_state($c) {
    return ['id' => $c['id'], 'title' => $c['title'], 'names' => $c['names'], 'settings' => $c['settings'],
        'gameRef' => $c['gameRef'], 'gameHash' => $c['gameHash'] ?? null,
        'startDate' => $c['startDate'], 'startBy' => $c['startBy'], 'commits' => $c['commits'],
        'grades' => obj($c['grades']), 'accepted' => obj($c['accepted']), 'offDuty' => array_values($c['offDuty']),
        'claims' => obj($c['claims']), 'redeemed' => obj($c['redeemed']), 'souvenirs' => obj($c['souvenirs']),
        'agreement' => obj($c['agreement']), 'pauses' => $c['pauses'], 'nicks' => obj($c['nicks'] ?? []), 'team' => $c['team'], 'villain' => $c['villain'],
        'rev' => $c['rev'], 'restarted' => $c['restarted'] ?? null, 'today' => day_info($c)['today']];
}
function clip($s, $n) { $s = trim((string)$s); return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n); }

/* ---------- player ops ---------- */
function apply_op(&$c, $slot, $op) {
    $t = (string)($op['type'] ?? '');
    $now = gmdate('c');
    $d = day_info($c);
    switch ($t) {
        case 'setStart':
        case 'commit':
            need(!started($c), 'Your game has already started. Day 1 stays fixed.');
            if ($t === 'commit') need(!empty($op['agreed']), 'Tick each of your commitments first.');
            $date = (string)($op['date'] ?? '');
            need(valid_date($date), 'Choose a real date.');
            if (empty($c['commits']['partner_a']) && empty($c['commits']['partner_b']) && !empty($op['tz']) && in_array($op['tz'], timezone_identifiers_list(), true)) $c['settings']['tz'] = $op['tz'];
            $today = today_in($c['settings']['tz']);
            need($date >= $today, 'Choose today or a future date.');
            need(days_between($date, $today) <= 365, 'Choose a date within the next year.');
            if ($c['startDate'] !== $date) {
                $c['startDate'] = $date; $c['startBy'] = $slot;
                foreach (SLOTS as $s) if (!empty($c['commits'][$s]) && $c['commits'][$s]['startDate'] !== $date) $c['commits'][$s] = null;
            }
            if ($t === 'commit') $c['commits'][$slot] = ['at' => $now, 'startDate' => $date];
            break;
        case 'uncommit':
            need(!started($c), 'Your game has already started.');
            $c['commits'][$slot] = null;
            break;
        case 'accept':
            need($d['started'], 'Your game hasn\'t started yet.');
            $day = (int)($op['day'] ?? 0);
            need(!$d['finished'] && $day === $d['day'], 'That mission isn\'t unlocked yet.');
            if (empty($c['accepted'][$day])) $c['accepted'][$day] = ['at' => $now, 'by' => $slot, 'small' => !empty($op['small'])];
            $c['offDuty'] = array_values(array_filter($c['offDuty'], function ($x) use ($day) { return (int)$x !== $day; }));
            break;
        case 'version':
            $day = (int)($op['day'] ?? 0);
            need(!empty($c['accepted'][$day]), 'Accept the mission first.');
            $c['accepted'][$day]['small'] = !empty($op['small']);
            break;
        case 'offDuty':
            need($d['started'], 'Your game hasn\'t started yet.');
            $day = (int)($op['day'] ?? 0);
            need(!$d['finished'] && $day === $d['day'], 'Off Duty is only for the current mission.');
            $c['offDuty'] = array_values(array_filter($c['offDuty'], function ($x) use ($day) { return (int)$x !== $day; }));
            if (!empty($op['on'])) $c['offDuty'][] = $day;
            break;
        case 'grade':
            need($d['started'], 'Your game hasn\'t started yet.');
            need(!empty($op['agreed']), 'Choose the grade together.');
            $g = (string)($op['grade'] ?? '');
            need(in_array($g, GRADES, true), 'Choose a whole-day grade.');
            $day = (int)($op['day'] ?? 0);
            if (!empty($c['grades'][$day])) {
                $who = $c['names'][$c['grades'][$day]['by']] ?? 'Your partner';
                throw new RuntimeException($who . ' already settled Mission ' . $day . ' as ' . $c['grades'][$day]['grade'] . '.');
            }
            need(!$d['finished'] && $day === $d['day'], 'Only the current mission can be graded.');
            // Both phones on "Grade the day": one settles, and the other phone's tap must not lock the next
            // mission too. A grade within 10 minutes of the last one needs the game's "catching up?" yes.
            $last = 0;
            foreach ($c['grades'] as $pg) $last = max($last, strtotime((string)($pg['at'] ?? '')) ?: 0);
            if (empty($op['again']) && $last && time() - $last < 600) {
                $pd = max(array_map('intval', array_keys($c['grades'])));
                throw new OimAgain('Mission ' . $pd . ' was settled just a moment ago, so Mission ' . $day . ' wasn\'t locked. Catching up on a missed day? Reload the page and settle it again.');
            }
            $c['grades'][$day] = ['grade' => $g, 'at' => $now, 'by' => $slot] + (!empty($op['again']) ? ['again' => true] : []);
            break;
        case 'claim':
            $day = (int)($op['day'] ?? 0);
            $cid = (string)($op['cardId'] ?? '');
            need(preg_match('/^[A-Za-z0-9_-]{1,40}$/', $cid), 'Choose a reward.');
            need(!empty($c['grades'][$day]) && in_array($c['grades'][$day]['grade'], ['A', 'B'], true), 'Only A and B days earn a daily reward.');
            need(empty($c['claims'][$day]), 'That day\'s reward was already chosen.');
            $c['claims'][$day] = ['cardId' => $cid, 'at' => $now, 'by' => $slot];
            break;
        case 'redeem':
            $key = (string)($op['key'] ?? '');
            need(preg_match('/^(daily:\d{1,2}|once:[A-Za-z0-9_-]{1,40})$/', $key), 'Choose an earned reward.');
            if (strpos($key, 'daily:') === 0) need(!empty($c['claims'][(int)substr($key, 6)]), 'Choose an earned reward.');
            if (empty($c['redeemed'][$key])) $c['redeemed'][$key] = $now;
            break;
        case 'souvenir':
            $id = (string)($op['id'] ?? '');
            need(preg_match('/^[A-Za-z0-9_-]{1,12}$/', $id), 'Choose a mission.');
            $text = clip($op['text'] ?? '', 500);
            if ($text === '') unset($c['souvenirs'][$id]); else $c['souvenirs'][$id] = ['text' => $text, 'at' => $now];
            break;
        case 'agreement':
            $f = is_array($op['fields'] ?? null) ? $op['fields'] : [];
            foreach (['I', 'II', 'III', 'IV', 'V', 'sigA', 'sigB'] as $k) if (array_key_exists($k, $f)) $c['agreement'][$k] = clip($f[$k], strpos($k, 'sig') === 0 ? 80 : 3000);
            if (!empty($c['agreement']['sigA']) && !empty($c['agreement']['sigB'])) { if (empty($c['agreement']['signedOn'])) $c['agreement']['signedOn'] = $d['today']; }
            else unset($c['agreement']['signedOn']);
            break;
        case 'team':    $c['team'] = clip($op['value'] ?? '', 60); break;
        case 'villain': $c['villain'] = clip($op['value'] ?? '', 60); break;
        case 'nick':
            // The couple's own name for an activity. The game keeps showing the original title under it.
            $id = (string)($op['id'] ?? '');
            need(preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id), 'Choose an activity.');
            if (!isset($c['nicks']) || !is_array($c['nicks'])) $c['nicks'] = [];
            $v = clip($op['value'] ?? '', 40);
            if ($v === '') unset($c['nicks'][$id]);
            else { need(isset($c['nicks'][$id]) || count($c['nicks']) < 300, 'That\'s a lot of nicknames. Clear one first.'); $c['nicks'][$id] = $v; }
            break;
        default:
            throw new RuntimeException('Unknown action.');
    }
}

function player_auth($k) {
    if (!is_string($k) || !preg_match('/^[a-f0-9]{44}$/', $k)) fail('This link isn\'t valid. Ask Jacques for your personal link.', 403);
    $id = substr($k, 0, 12); $secret = substr($k, 12);
    $c = read_couple($id);
    if (!$c) fail('This game link has expired or was removed. Ask Jacques for a new one.', 404);
    foreach (SLOTS as $s) if (hash_equals((string)$c['keys'][$s], $secret)) return [$c, $s];
    usleep(300000);
    fail('This link was replaced with a new one. Ask Jacques for your current link.', 403);
}

/* ---------- operator ---------- */
function operator_auth($pw) {
    $PASSWORD = '';
    // A test copy in a subfolder (like /dev2) uses the main site's team password.
    foreach ([__DIR__, dirname(__DIR__)] as $dir) if (is_file($dir . '/team-password.php')) { require $dir . '/team-password.php'; $PASSWORD = isset($TEAM_PASSWORD) ? (string)$TEAM_PASSWORD : ''; break; }
    if ($PASSWORD === '' || $PASSWORD === 'CHANGE_THIS_PASSWORD') fail('Operator login is not set up: upload team-password.php.', 503);
    if (!is_string($pw) || $pw === '' || !hash_equals($PASSWORD, $pw)) { usleep(600000); fail('That password isn\'t right.', 403); }
}
function link_for($c, $slot) { return $c['id'] . $c['keys'][$slot]; }

/* ---------- weekends ----------
   Each game belongs to one weekend (program), so the December and February
   couples stay apart on the admin page. The list comes from weekends.php
   (which reads the survey's course picker). Games made before weekends were
   tracked belong to the first weekend. Only admin actions load it, so a
   missing weekends.php can never stop a couple playing. */
function load_weekends() {
    foreach ([__DIR__, dirname(__DIR__)] as $dir) if (is_file($dir . '/weekends.php')) { require_once $dir . '/weekends.php'; return; }
    fail('The admin page needs weekends.php on the server. Upload it next to mission-api.php.', 503);
}
function program_of($c) { $p = trim((string)($c['program'] ?? '')); return $p !== '' ? $p : OIM_FIRST_WEEKEND; }
function clean_program($s) {
    $w = oim_weekend_find((string)$s);
    if ($w === '') fail('Choose which weekend this couple is in.');
    return $w;
}
function summary($c) {
    $d = day_info($c);
    $graded = count($c['grades']);
    return ['id' => $c['id'], 'title' => $c['title'], 'names' => $c['names'], 'created' => $c['created'], 'gameRef' => $c['gameRef'], 'program' => program_of($c),
        'settings' => $c['settings'], 'startDate' => $c['startDate'],
        'committed' => ['partner_a' => !empty($c['commits']['partner_a']) && $c['commits']['partner_a']['startDate'] === $c['startDate'],
                        'partner_b' => !empty($c['commits']['partner_b']) && $c['commits']['partner_b']['startDate'] === $c['startDate']],
        'started' => $d['committed'], 'open' => $d['started'], 'day' => $d['day'], 'finished' => $d['finished'], 'graded' => $graded,
        'keys' => ['partner_a' => link_for($c, 'partner_a'), 'partner_b' => link_for($c, 'partner_b')], 'updated' => $c['updated'] ?? $c['created'],
        'emails' => obj($c['emails'] ?? []), 'invites' => obj($c['invites'] ?? []),
        // Ready to send: a game made from a dropped file waits here until the team sends it.
        'hold' => !empty($c['hold']) ? $c['hold'] : null, 'sentAt' => $c['sentAt'] ?? null,
        'notes' => array_values($c['notes'] ?? []), 'plans' => array_values($c['plans'] ?? []), 'restarted' => $c['restarted'] ?? null, 'autobuilt' => $c['autobuilt'] ?? null,
        'gradeLog' => grade_log($c)];
}
/** Each settled mission, in order: day, grade, when, who (name), and whether it was a confirmed catch-up. */
function grade_log($c) {
    $out = [];
    foreach ($c['grades'] ?? [] as $day => $g) $out[] = ['day' => (int)$day, 'grade' => (string)($g['grade'] ?? ''), 'at' => (string)($g['at'] ?? ''),
        'by' => (string)($c['names'][$g['by'] ?? ''] ?? ''), 'again' => !empty($g['again'])];
    usort($out, function ($a, $b) { return $a['day'] - $b['day']; });
    return $out;
}
/** The game's reward budget plans, for choosing one in admin: [{id, cap}] (cap in dollars). */
function plan_list($g) {
    $out = [];
    if ($g && !empty($g['budget_plans']) && is_array($g['budget_plans'])) foreach ($g['budget_plans'] as $p) {
        $id = clip($p['id'] ?? '', 40); if ($id === '') continue;
        $out[] = ['id' => $id, 'cap' => (int)round(((int)($p['total_cap_minor'] ?? 0)) / 100)];
    }
    return $out;
}
/** Another live game for the same two emails on the same weekend? Returns its names, else ''. */
function same_couple_game($emails, $program, $skipId = '') {
    $em = array_values(array_filter([clean_email($emails['partner_a'] ?? ''), clean_email($emails['partner_b'] ?? '')]));
    if (count($em) !== 2) return '';
    foreach (glob(md_dir('couples') . '/*.json') ?: [] as $f) {
        $g = json_decode((string)file_get_contents($f), true);
        if (!is_array($g) || ($g['id'] ?? '') === $skipId || oim_weekend_key(program_of($g)) !== oim_weekend_key($program)) continue;
        $ge = array_values(array_filter((array)($g['emails'] ?? [])));
        if (in_array($em[0], $ge, true) && in_array($em[1], $ge, true)) return $g['names']['partner_a'] . ' & ' . $g['names']['partner_b'];
    }
    return '';
}
/**
 * The weekend a couple chose, from their finished survey (both emails match).
 * A game always goes into that weekend, whatever the page sent. A couple with
 * finished surveys for more than one weekend (they came back) gets the one the
 * page asked for if it is one of theirs, else the one still without a game,
 * else the newest. '' when no finished survey has both emails.
 */
function survey_weekend($emails, $wanted) {
    $em = [clean_email($emails['partner_a'] ?? ''), clean_email($emails['partner_b'] ?? '')];
    if ($em[0] === '' || $em[1] === '' || $em[0] === $em[1]) return '';
    $hits = [];
    foreach (survey_couples() as $s) if (in_array($s['a']['email'], $em, true) && in_array($s['b']['email'], $em, true)) $hits[] = $s;
    if (!$hits) return '';
    $pick = function ($s) { return oim_weekend_find($s['program']) ?: $s['program']; };
    foreach ($hits as $s) if ($wanted !== '' && oim_weekend_key($s['program']) === oim_weekend_key($wanted)) return $pick($s);
    foreach ($hits as $s) if (!$s['hasGame']) return $pick($s);
    return $pick($hits[0]); // newest first
}
/** When each couple's game builder file was last downloaded or copied (so the team sees which are new). */
function taken_path() { return md_dir() . '/builder-files-taken.json'; }
function taken_list() { $t = json_decode((string)@file_get_contents(taken_path()), true); return is_array($t) ? $t : []; }
function mark_taken($file) {
    $fh = @fopen(taken_path(), 'c+'); if (!$fh) return;
    flock($fh, LOCK_EX);
    $t = json_decode((string)stream_get_contents($fh), true); if (!is_array($t)) $t = [];
    $t[$file] = gmdate('c');
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($t, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
}

/* ---------- invitations by email ----------
   Uses the site's existing Resend sender, send_email() in payment-config.php on
   the server. If that isn't available, the admin page says so and the links
   can still be copied by hand. */
function clean_email($s) { $s = strtolower(trim((string)$s)); return ($s !== '' && filter_var($s, FILTER_VALIDATE_EMAIL) && strlen($s) <= 254) ? $s : ''; }
function mc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function mail_ready() {
    if (!function_exists('send_email') && is_file(__DIR__ . '/payment-config.php')) {
        ob_start(); require_once __DIR__ . '/payment-config.php'; ob_end_clean();
        // Loaded inside a function, the config's settings ($RESEND_API_KEY,
        // $FROM_EMAIL, $SITE_NAME...) land as local variables here. send_email()
        // reads them as globals, so hand them over — without this it silently
        // skips Resend and falls back to mail() with a blank sender.
        foreach (get_defined_vars() as $k => $v) $GLOBALS[$k] = $v;
    }
    return function_exists('send_email');
}
function game_url($c, $slot) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'oneinmarriage.com') . $dir . '/game.html?k=' . link_for($c, $slot);
}
function invite_html($c, $slot, $url) {
    $me = mc_h($c['names'][$slot]); $other = mc_h($c['names'][$slot === 'partner_a' ? 'partner_b' : 'partner_a']);
    $p = 'style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#2b2c26"';
    return '<p ' . $p . '>Hi ' . $me . ',</p>'
        . '<p ' . $p . '>Your 90-day game, <b>Mission Control</b>, is ready. The button below is <b>your personal login</b> &mdash; it opens the game as you, on your phone.</p>'
        . '<p style="margin:24px 0"><a href="' . mc_h($url) . '" style="display:inline-block;background:#122029;color:#f3ecdc;padding:14px 28px;border-radius:999px;text-decoration:none;font-weight:700;font-size:16px">Open my game</a></p>'
        . '<p ' . $p . '><b>Your first step:</b> open it, choose Day 1 together, and tick your commitments on your own phone. ' . $other . ' gets their own link.</p>'
        . '<p ' . $p . '>Please don\'t forward this email &mdash; the link is just for you. Bookmark it once it opens.</p>'
        . '<p style="margin:0 0 16px;font-size:13px;color:#7a7d74">If the button doesn\'t work, copy this into your browser:<br>' . mc_h($url) . '</p>'
        . '<p ' . $p . '>&mdash; Jacques, ONE in Marriage</p>';
}
/** Sends one partner their link; records the result on the couple. */
function send_invite(&$c, $slot) {
    $to = $c['emails'][$slot] ?? '';
    if ($to === '') return ['ok' => false, 'error' => 'No email address for ' . $c['names'][$slot] . '.'];
    if (!mail_ready()) return ['ok' => false, 'error' => 'Email isn\'t set up on this server. Copy the link instead.'];
    $html = invite_html($c, $slot, game_url($c, $slot));
    if (function_exists('branded_email')) $html = branded_email('<tr><td style="padding:26px 28px 10px;">' . $html . '</td></tr>');
    $ok = false;
    try { $ok = (@send_email($to, "Your Mission Control game is ready \u{2014} ONE in Marriage", $html, 'jacques@sharingvitality.com') !== false); } catch (Throwable $e) { $ok = false; }
    $c['invites'][$slot] = ['to' => $to, 'at' => gmdate('c'), 'ok' => $ok];
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'The email to ' . $to . ' could not be sent. Copy the link instead.'];
}
/**
 * $onlyHeld: send only if the game is still waiting in Ready to send. Checked
 * inside the lock, so two people pressing "Send all" at once never email a
 * couple twice. Once everyone with an email has been emailed, the game leaves
 * Ready to send.
 */
function send_invites($id, $slots, $onlyHeld = false) {
    $results = [];
    $c = with_couple($id, function (&$c) use ($slots, &$results, $onlyHeld) {
        if ($onlyHeld && empty($c['hold'])) return;
        foreach ($slots as $s) if (in_array($s, SLOTS, true)) $results[$s] = send_invite($c, $s);
        if (!empty($c['hold'])) {
            $all = true; $any = false;
            foreach (SLOTS as $s) if (($c['emails'][$s] ?? '') !== '') { $any = true; if (empty($c['invites'][$s]['ok'])) $all = false; }
            if ($any && $all) { unset($c['hold']); $c['sentAt'] = gmdate('c'); }
        }
    });
    return [$c, $results];
}

/* ---------- finished surveys (read-only, from survey-files.php) ---------- */
function survey_couples() {
    if (!is_file(__DIR__ . '/survey-files.php')) return [];
    require_once __DIR__ . '/survey-files.php';
    $store = sf_load();
    if (!is_array($store)) return [];
    $match = sf_match($store); $active = sf_active($store); $files = sf_file_names($store, $match);
    $games = [];
    // A survey couple "has a game" only if a game for the same two emails exists
    // for the SAME weekend — a couple who comes back in February needs a new one.
    foreach (glob(md_dir('couples') . '/*.json') ?: [] as $f) { $g = json_decode((string)file_get_contents($f), true); if (!empty($g['emails'])) $games[] = ['emails' => array_values(array_filter((array)$g['emails'])), 'program' => oim_weekend_key(program_of($g))]; }
    $out = []; $taken = taken_list();
    foreach ($match as $program => $grp) {
        foreach ($grp['couples'] as $cp) {
            $A = sf_who($active[$cp['a']]['post']); $B = sf_who($active[$cp['b']]['post']);
            $has = false;
            foreach ($games as $gm) if ($gm['program'] === oim_weekend_key($program) && in_array($A['email'], $gm['emails'], true) && in_array($B['email'], $gm['emails'], true)) $has = true;
            $out[] = ['program' => $program, 'a' => ['first' => $A['first'], 'last' => $A['last'], 'email' => $A['email'], 'at' => $active[$cp['a']]['at']],
                'b' => ['first' => $B['first'], 'last' => $B['last'], 'email' => $B['email'], 'at' => $active[$cp['b']]['at']],
                'file' => $files['couple'][$cp['a']] ?? '', 'hasGame' => $has, 'taken' => $taken[$files['couple'][$cp['a']] ?? ''] ?? null];
        }
    }
    usort($out, function ($x, $y) { return strcmp(max($y['a']['at'], $y['b']['at']), max($x['a']['at'], $x['b']['at'])); });
    return $out;
}
/* ---------- everything for one couple, in one file (game card download) ---------- */
/** The survey store, with the couple files rebuilt first if they are older than the code or answers. */
function fresh_survey_store() {
    require_once __DIR__ . '/survey-files.php';
    $built = sf_dir() . '/.built';
    if (!is_file($built) || @filemtime(__DIR__ . '/survey-files.php') > @filemtime($built) || @filemtime(sf_store_path()) > @filemtime($built)) {
        $lock = sf_lock(); $store = sf_load(); if (is_array($store)) sf_rebuild($store); sf_unlock($lock);
    }
    $store = sf_load();
    return is_array($store) ? $store : null;
}
/** This game's finished-survey couple file: same weekend and the same two emails, else the same two first names. '' if none. */
function survey_file_for($c, $store) {
    if (!$store) return '';
    $match = sf_match($store); $active = sf_active($store); $files = sf_file_names($store, $match);
    $em = array_values(array_filter(array_map('strtolower', array_map('trim', array_values((array)($c['emails'] ?? []))))));
    $first = function ($s) { return sf_name_key(preg_split('/\s+/', trim((string)$s))[0] ?? ''); };
    $fn = [$first($c['names']['partner_a']), $first($c['names']['partner_b'])];
    $byName = '';
    foreach ($match as $program => $grp) {
        if (oim_weekend_key($program) !== oim_weekend_key(program_of($c))) continue;
        foreach ($grp['couples'] as $cp) {
            $A = sf_who($active[$cp['a']]['post']); $B = sf_who($active[$cp['b']]['post']);
            $f = $files['couple'][$cp['a']] ?? '';
            if (count($em) === 2 && in_array($A['email'], $em, true) && in_array($B['email'], $em, true)) return $f;
            $sa = sf_name_key($A['first']); $sb = sf_name_key($B['first']);
            if ($byName === '' && $sa !== '' && $sb !== '' && (($fn[0] === $sa && $fn[1] === $sb) || ($fn[0] === $sb && $fn[1] === $sa))) $byName = $f;
        }
    }
    return $byName;
}
/** What the all-info file says about the game itself. */
function game_facts($c) {
    $s = summary($c);
    $nice = function ($d) { $t = strtotime((string)$d); return $t ? date('M j, Y', $t) : (string)$d; };
    if ($s['started']) $status = !$s['open'] ? 'Starts ' . $nice($s['startDate']) : ($s['finished'] ? 'Complete — all 90 graded' : 'On mission ' . $s['day'] . ' of 90 · ' . $s['graded'] . ' graded');
    else $status = 'Not started — ' . ((int)$s['committed']['partner_a'] + (int)$s['committed']['partner_b']) . ' of 2 committed' . (!empty($s['startDate']) ? ' · Day 1 proposed: ' . $nice($s['startDate']) : '');
    $grades = array_fill_keys(GRADES, 0);
    foreach ($c['grades'] as $g) if (isset($grades[$g['grade'] ?? ''])) $grades[$g['grade']]++;
    $inv = [];
    foreach (SLOTS as $slot) {
        $i = $c['invites'][$slot] ?? null;
        $inv[$slot] = !$i ? 'not emailed yet' : (($i['ok'] ? 'emailed ' : 'email FAILED ') . $nice($i['at']) . (!empty($i['to']) ? ' to ' . $i['to'] : ''));
    }
    $set = $c['settings'] ?? [];
    return ['names' => $c['names'], 'program' => program_of($c), 'title' => (string)$c['title'], 'status' => $status, 'grades' => $grades,
        'emails' => ['partner_a' => (string)($c['emails']['partner_a'] ?? ''), 'partner_b' => (string)($c['emails']['partner_b'] ?? '')],
        'links' => ['partner_a' => game_url($c, 'partner_a'), 'partner_b' => game_url($c, 'partner_b')], 'invites' => $inv,
        'created' => $nice($c['created']), 'target' => !empty($set['target']) ? $set['target'] . ' ' . (($set['basis'] ?? '') === 'A' ? 'A' : 'A or B') . ' days' : ''];
}
function clean_game($g) {
    if (!is_array($g)) fail('That isn\'t a game file.');
    $v = (string)($g['schema_version'] ?? '');
    if (!in_array($v, ['1.0.0', '2.0.0', '2.1.0', '2.2.0'], true)) fail('This game file is version ' . ($v === '' ? '(none)' : clip($v, 20)) . '. The site reads versions 1.0.0, 2.0.0, 2.1.0 and 2.2.0. Send the file to Ryan so the game can be updated for it.');
    if (!isset($g['missions']) || !is_array($g['missions']) || count($g['missions']) !== 90) fail('A game file needs exactly 90 daily missions.');
    foreach ($g['missions'] as $i => $m) if (!is_array($m) || (int)($m['day'] ?? 0) !== $i + 1 || empty($m['title'])) fail('Mission ' . ($i + 1) . ' is missing or out of order.');
    if (!isset($g['support_cards']) || !is_array($g['support_cards'])) fail('The game file has no support cards.');
    if (!isset($g['partners']) || !is_array($g['partners']) || count($g['partners']) !== 2) fail('The game file needs two partners.');
    unset($g['delivery']);
    foreach ($g['partners'] as &$p) { unset($p['email'], $p['contact']); } unset($p);
    return $g;
}
function settings_from($in, $g) {
    $basis = $in['basis'] ?? null; $target = $in['target'] ?? null;
    if ($basis === null || $target === null || $target === '') { $basis = null; $target = null; }
    else { if (!in_array($basis, ['A', 'A+B'], true)) fail('Choose A or A+B days.'); $target = (int)$target; if ($target < 1 || $target > 90) fail('Choose a target from 1 to 90.'); }
    $budget = (string)($in['budget'] ?? 'free');
    $plans = ['free'];
    if ($g && !empty($g['budget_plans'])) foreach ($g['budget_plans'] as $p) $plans[] = (string)($p['id'] ?? '');
    if (!in_array($budget, $plans, true)) $budget = 'free';
    return ['basis' => $basis, 'target' => $target, 'budget' => $budget];
}

/** Makes a couple's game (the admin page, or auto-build.php). Returns [couple, emails sent, weekend from survey or '']. */
function create_game($in) {
    $na = clip($in['names']['partner_a'] ?? '', 30); $nb = clip($in['names']['partner_b'] ?? '', 30);
    if ($na === '' || $nb === '') fail('Add both first names.');
    // The weekend comes from the couple's own survey when there is one, never from a choice on the page.
    $fromSurvey = survey_weekend($in['emails'] ?? [], (string)($in['program'] ?? ''));
    $program = $fromSurvey !== '' ? $fromSurvey : clean_program($in['program'] ?? '');
    $g = isset($in['game']) && $in['game'] !== null ? clean_game($in['game']) : null;
    $id = bin2hex(random_bytes(6));
    $c = array_merge(blank_state(), [
        'id' => $id, 'created' => gmdate('c'), 'updated' => gmdate('c'),
        'title' => $g ? clip($g['title'] ?? 'Mission Control', 120) : BUILTIN_TITLE,
        'gameRef' => $g ? 'file' : 'builtin', 'gameHash' => null,
        'names' => ['partner_a' => $na, 'partner_b' => $nb],
        'program' => $program,
        'settings' => array_merge(settings_from($in, $g), ['tz' => 'America/Denver']),
        'keys' => ['partner_a' => bin2hex(random_bytes(16)), 'partner_b' => bin2hex(random_bytes(16))],
        'team' => $g ? clip($g['team']['name'] ?? '', 60) : '',
        'emails' => ['partner_a' => clean_email($in['emails']['partner_a'] ?? ''), 'partner_b' => clean_email($in['emails']['partner_b'] ?? '')],
        'invites' => [],
        'plans' => plan_list($g),
    ]);
    foreach (SLOTS as $s) if (trim((string)($in['emails'][$s] ?? '')) !== '' && $c['emails'][$s] === '') fail('Check the email address for ' . $c['names'][$s] . '.');
    // A dropped game file waits in Ready to send until the team sends it.
    // Made that way, it is never a second game for the same couple and weekend.
    if (!empty($in['hold'])) {
        $dup = same_couple_game($c['emails'], $program);
        if ($dup !== '') fail($dup . ' already have a game for ' . $program . '. Nothing was added.', 409);
        $c['hold'] = ['at' => gmdate('c'), 'by' => clip($in['who'] ?? '', 40), 'wait' => false];
        $in['send'] = false;
    }
    if ($g) { $json = json_encode($g, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $c['gameHash'] = substr(hash('sha256', $json), 0, 16); if (@file_put_contents(game_path($id), $json) === false) fail('Could not save the game file.', 500); }
    create_file(couple_path($id), $c);
    $results = [];
    if (!empty($in['send'])) { list($c, $results) = send_invites($id, array_values(array_filter(SLOTS, function ($s) use ($c) { return $c['emails'][$s] !== ''; }))); }
    return [$c, $results, $fromSurvey];
}

/* ---------- routes ---------- */
if (!defined('OIM_LIB')) {
if ($action === 'load' || $action === 'act') {
    list($c, $slot) = player_auth($in['k'] ?? '');
    if ($action === 'act') {
        $op = is_array($in['op'] ?? null) ? $in['op'] : [];
        $c = with_couple($c['id'], function (&$c) use ($slot, $op) { apply_op($c, $slot, $op); });
    }
    $res = ['ok' => true, 'slot' => $slot, 'state' => public_state($c)];
    if ($action === 'load' && $c['gameRef'] !== 'builtin' && ($in['have'] ?? '') !== ($c['gameHash'] ?? '')) {
        $g = json_decode((string)@file_get_contents(game_path($c['id'])), true);
        if (!is_array($g)) fail('This couple\'s game file is missing. Ask Jacques to check it.', 500);
        $res['game'] = $g;
    }
    out($res);
}

if (strpos($action, 'admin_') === 0) {
    operator_auth($in['pw'] ?? '');
    load_weekends();
    switch ($action) {
        case 'admin_login': out(['ok' => true]);
        case 'admin_list':
            $list = [];
            foreach (glob(md_dir('couples') . '/*.json') ?: [] as $f) { $c = json_decode((string)file_get_contents($f), true); if (is_array($c) && isset($c['id'])) $list[] = summary($c); }
            usort($list, function ($a, $b) { return strcmp($b['created'], $a['created']); });
            out(['ok' => true, 'couples' => $list, 'programs' => oim_weekends()]);
        case 'admin_create':
            list($c, $results, $fromSurvey) = create_game($in);
            out(['ok' => true, 'couple' => summary($c), 'sent' => $results, 'mail' => mail_ready(), 'weekendFrom' => $fromSurvey !== '' ? 'survey' : 'chosen']);
        case 'admin_update':
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $program = array_key_exists('program', $in) ? clean_program($in['program']) : null;
            if ($program !== null) {
                $cur = read_couple($id); $sw = survey_weekend($cur['emails'] ?? [], $program);
                if ($sw !== '' && oim_weekend_key($sw) !== oim_weekend_key($program)) fail('Their survey says ' . $sw . ', so the game stays in that weekend.');
            }
            $c = with_couple($id, function (&$c) use ($in, $program) {
                if ($program !== null) $c['program'] = $program;
                if (isset($in['names'])) foreach (SLOTS as $s) { $v = clip($in['names'][$s] ?? '', 30); need($v !== '', 'Names can\'t be empty.'); $c['names'][$s] = $v; }
                if (isset($in['emails'])) foreach (SLOTS as $s) { $raw = trim((string)($in['emails'][$s] ?? '')); $v = clean_email($raw); need($raw === '' || $v !== '', 'Check the email address for ' . $c['names'][$s] . '.'); $c['emails'][$s] = $v; }
                if (array_key_exists('target', $in)) {
                    need(!started($c), 'The target is fixed once both partners have committed.');
                    // Keep the budget unless one is chosen: it must be one of this game's plans.
                    $keep = $c['settings']['budget'] ?? 'free';
                    $plans = ['budget_plans' => array_map(function ($p) { return ['id' => $p['id']]; }, $c['plans'] ?? [])];
                    $new = settings_from(array_merge($in, ['budget' => $in['budget'] ?? $keep]), $plans);
                    if (empty($c['plans']) && !isset($in['budget'])) $new['budget'] = $keep; // older games: plans weren't stored
                    $c['settings'] = array_merge($c['settings'], $new);
                }
            });
            out(['ok' => true, 'couple' => summary($c)]);
        case 'admin_relink':
            $id = (string)($in['id'] ?? ''); $slot = (string)($in['slot'] ?? '');
            if (!read_couple($id) || !in_array($slot, SLOTS, true)) fail('That couple was not found.', 404);
            $c = with_couple($id, function (&$c) use ($slot) { $c['keys'][$slot] = bin2hex(random_bytes(16)); unset($c['invites'][$slot]); });
            $results = [];
            if (!empty($in['send']) && !empty($c['emails'][$slot])) list($c, $results) = send_invites($id, [$slot]);
            out(['ok' => true, 'couple' => summary($c), 'sent' => $results]);
        case 'admin_invite':
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $slots = array_values(array_intersect((array)($in['slots'] ?? []), SLOTS));
            if (!$slots) fail('Choose who to invite.');
            list($c, $results) = send_invites($id, $slots, !empty($in['onlyHeld']));
            out(['ok' => true, 'couple' => summary($c), 'sent' => $results, 'skipped' => !empty($in['onlyHeld']) && !$results]);
        case 'admin_hold':
            // Ready to send: hold back for now (wait), let go without emailing
            // (done: the links went out another way), or put back.
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $do = (string)($in['do'] ?? '');
            if (!in_array($do, ['wait', 'go', 'done', 'back'], true)) fail('Unknown choice.');
            $c = with_couple($id, function (&$c) use ($do, $in) {
                if ($do === 'back') { $c['hold'] = ['at' => gmdate('c'), 'by' => clip($in['who'] ?? '', 40), 'wait' => false]; return; }
                need(!empty($c['hold']), 'This game was already sent.');
                if ($do === 'done') { unset($c['hold']); $c['sentAt'] = gmdate('c'); return; }
                $c['hold']['wait'] = $do === 'wait';
                $c['hold']['waitBy'] = clip($in['who'] ?? '', 40);
            });
            out(['ok' => true, 'couple' => summary($c)]);
        case 'admin_note':
            // A short team note on a game, so the team can talk it over before sending.
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $text = clip($in['text'] ?? '', 1000);
            if ($text === '') fail('Write a note first.');
            $c = with_couple($id, function (&$c) use ($text, $in) {
                $n = $c['notes'] ?? [];
                $n[] = ['who' => clip($in['who'] ?? '', 40), 'text' => $text, 'at' => gmdate('c')];
                $c['notes'] = array_slice($n, -60);
            });
            out(['ok' => true, 'couple' => summary($c)]);
        case 'admin_surveys':
            out(['ok' => true, 'couples' => survey_couples(), 'mail' => mail_ready()]);
        case 'admin_autobuild':
            // Auto-build with ChatGPT: status, on/off, build one couple now, retry, stop, or run a check now.
            if (!is_file(__DIR__ . '/auto-build.php')) out(['ok' => true, 'installed' => false]);
            require_once __DIR__ . '/auto-build.php';
            try {
                $do = (string)($in['do'] ?? 'status');
                if ($do === 'tick') { @set_time_limit(120); ab_tick('admin'); out(ab_status() + ['installed' => true]); }
                out(ab_admin($do, (string)($in['file'] ?? '')) + ['installed' => true]);
            } catch (OimFail $e) { fail($e->getMessage()); }
        case 'admin_notes_file':
            // The facilitator notes ChatGPT wrote with an auto-built game (team only).
            $c = read_couple((string)($in['id'] ?? ''));
            if (!$c) fail('That couple was not found.', 404);
            $p = md_dir('autobuild/notes') . '/' . $c['id'] . '.md';
            if (!is_file($p)) fail('There are no facilitator notes for this game.', 404);
            $nm = preg_replace('/[^A-Za-z0-9]+/', '_', $c['names']['partner_a'] . '_' . $c['names']['partner_b']) . '_facilitator_notes.md';
            out(['ok' => true, 'name' => $nm, 'text' => (string)file_get_contents($p)]);
        case 'admin_survey_file':
            $file = (string)($in['file'] ?? '');
            if (!preg_match('/^[a-z0-9-]{1,160}\.md$/', $file)) fail('That file name isn\'t valid.');
            // The couple files are only rebuilt when a survey comes in, so after
            // survey-files.php changes they would keep the old layout. Rebuild
            // first when the code or the answers are newer than the files.
            if (is_file(__DIR__ . '/survey-files.php')) {
                require_once __DIR__ . '/survey-files.php';
                $built = sf_dir() . '/.built';
                if (!is_file($built) || @filemtime(__DIR__ . '/survey-files.php') > @filemtime($built) || @filemtime(sf_store_path()) > @filemtime($built)) {
                    $lock = sf_lock(); $store = sf_load(); if (is_array($store)) sf_rebuild($store); sf_unlock($lock);
                }
            }
            $path = dirname(__DIR__) . '/survey-data/couples/' . $file;
            if (!is_file($path)) fail('That couple file isn\'t there yet. Open the survey responses page once so it rebuilds, then try again.', 404);
            mark_taken($file);
            // The game builder file: the couple file plus instructions for the game
            // creator, the weekend, phones and payment — one file for Brett.
            if (is_file(__DIR__ . '/game-builder-file.php')) {
                require_once __DIR__ . '/game-builder-file.php';
                $store = sf_load();
                $gb = is_array($store) ? gb_for_file($store, $file, dirname($path)) : null;
                if ($gb) out(['ok' => true, 'name' => $gb['name'], 'text' => $gb['text']]);
            }
            out(['ok' => true, 'name' => $file, 'text' => (string)file_get_contents($path)]);
        case 'admin_couple_file':
            $c = read_couple((string)($in['id'] ?? ''));
            if (!$c) fail('That couple was not found.', 404);
            if (!is_file(__DIR__ . '/survey-files.php') || !is_file(__DIR__ . '/game-builder-file.php')) fail('This needs survey-files.php and game-builder-file.php on the server.', 503);
            $store = fresh_survey_store();
            require_once __DIR__ . '/game-builder-file.php';
            $r = gb_everything($store, survey_file_for($c, $store), dirname(__DIR__) . '/survey-data/couples', game_facts($c));
            out(['ok' => true, 'name' => $r['name'], 'text' => $r['text']]);
        case 'admin_remove':
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $stamp = gmdate('Ymd-His');
            rename(couple_path($id), md_dir('removed') . "/$id-$stamp.json");
            if (is_file(game_path($id))) rename(game_path($id), md_dir('removed') . "/$id-$stamp-game.json");
            out(['ok' => true]);
        case 'admin_ungrade':
            // Undo the latest settled mission (e.g. both phones tapped Settle and the next mission locked by mistake).
            // Its daily reward goes with it. The couple can grade it again.
            $id = (string)($in['id'] ?? '');
            if (!read_couple($id)) fail('That couple was not found.', 404);
            $day = (int)($in['day'] ?? 0);
            $c = with_couple($id, function (&$c) use ($day, $in) {
                need(!empty($c['grades'][$day]), 'Mission ' . $day . ' isn\'t settled.');
                $max = max(array_map('intval', array_keys($c['grades'])));
                need($day === $max, 'Unlock Mission ' . $max . ' first. Only the latest settled mission can be unlocked.');
                $g = $c['grades'][$day]; $cl = $c['claims'][$day] ?? null;
                unset($c['grades'][$day], $c['claims'][$day], $c['redeemed']['daily:' . $day]);
                $who = clip($in['who'] ?? '', 40);
                $u = $c['unlocked'] ?? []; $u[] = ['day' => $day, 'grade' => $g, 'claim' => $cl, 'who' => $who, 'at' => gmdate('c')]; $c['unlocked'] = array_slice($u, -60);
                $n = $c['notes'] ?? []; $n[] = ['who' => $who, 'text' => 'Unlocked Mission ' . $day . ' (it was settled ' . ($g['grade'] ?? '') . ($cl ? ', and its reward was cleared' : '') . '). They can grade it again.', 'at' => gmdate('c')]; $c['notes'] = array_slice($n, -60);
            });
            out(['ok' => true, 'couple' => summary($c)]);
        case 'admin_restart':
            // Back to Mission 1 with the same links: progress is cleared, names, emails, game and settings stay.
            $id = (string)($in['id'] ?? '');
            $old = read_couple($id);
            if (!$old) fail('That couple was not found.', 404);
            create_file(md_dir('restarted') . "/$id-" . gmdate('Ymd-His') . '.json', $old);
            $g = $old['gameRef'] === 'builtin' ? null : json_decode((string)@file_get_contents(game_path($id)), true);
            $g = is_array($g) ? $g : null;
            $c = with_couple($id, function (&$c) use ($g) {
                foreach (blank_state() as $k => $v) if ($k !== 'rev') $c[$k] = $v;
                $c['team'] = $g ? clip($g['team']['name'] ?? '', 60) : '';
                if (empty($c['plans'])) $c['plans'] = plan_list($g);
                $c['restarted'] = gmdate('c');
            });
            out(['ok' => true, 'couple' => summary($c)]);
        case 'admin_game':
            $c = read_couple((string)($in['id'] ?? ''));
            if (!$c) fail('That couple was not found.', 404);
            $g = $c['gameRef'] === 'builtin' ? null : json_decode((string)@file_get_contents(game_path($c['id'])), true);
            out(['ok' => true, 'game' => $g, 'names' => $c['names'], 'settings' => $c['settings']]);
    }
}
fail('Unknown action.');
}
