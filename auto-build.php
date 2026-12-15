<?php
/**
 * Auto-build: every couple who finishes the survey gets their game made by
 * ChatGPT (the OpenAI API) with Brett's skill, and it lands in Ready to send on
 * the admin page. Nobody is emailed until the team presses Send all.
 *
 * How it runs
 *   - cPanel runs this file every 5 minutes (Cron Jobs):
 *       /usr/local/bin/php /home/<cpanel user>/public_html/auto-build.php
 *     or the same by web: https://.../auto-build.php?token=<$AUTOBUILD_TOKEN>
 *   - The admin page also nudges it while someone has it open.
 *   - Each run does a little: check the builds in progress, collect finished
 *     games, start new ones. A build takes several runs (often 30–90 minutes).
 *
 * One build
 *   1. Brett's two skills (mission-data/autobuild/skills/*.zip) are uploaded to OpenAI once.
 *   2. A private sandbox ("container") is made with both skills in it.
 *   3. ChatGPT gets the couple's game builder file (minus the team-only phones and
 *      payment section) and builds the game in the background, running every
 *      check. Long builds continue in more rounds in the same sandbox.
 *   4. The finished .json is downloaded, checked again here exactly like a
 *      dropped file, matched to the couple by both emails, and made into a game
 *      on hold (A or B days, 60, free rewards). The facilitator notes are kept
 *      for the team.
 *   Anything that fails is retried once, then shown on the admin page with the
 *   reason, and the builder file can still go the old way (by hand).
 *
 * Settings: openai-config.php (git-ignored; see openai-config.example.php).
 * State: mission-data/autobuild/ (above public_html).
 */

if (!function_exists('create_game')) {
    if (!defined('OIM_LIB')) define('OIM_LIB', true);
    require_once __DIR__ . '/mission-api.php';
}

/* ---------- settings ---------- */
function ab_config() {
    static $c = null;
    if ($c !== null) return $c;
    $OPENAI_API_KEY = ''; $OPENAI_MODEL = ''; $AUTOBUILD_MONTHLY_CAP = null; $AUTOBUILD_TOKEN = ''; $OPENAI_BASE = ''; $OPENAI_EFFORT = '';
    $BUILDER_TOKEN = ''; $AUTOBUILD_ENGINE = '';
    foreach (['builder-config.php', 'openai-config.php'] as $f) foreach ([__DIR__, dirname(__DIR__)] as $d) if (is_file($d . '/' . $f)) { include $d . '/' . $f; break; }
    $key = trim((string)$OPENAI_API_KEY); $bt = trim((string)$BUILDER_TOKEN);
    $engine = trim((string)$AUTOBUILD_ENGINE);
    if (!in_array($engine, ['pc', 'api'], true)) $engine = $bt !== '' ? 'pc' : ($key !== '' ? 'api' : '');
    $c = [
        // 'pc': Brett's computer builds the games with Codex on his ChatGPT plan (builder-config.php).
        // 'api': the server builds them with the OpenAI API, billed per game (openai-config.php).
        'engine' => $engine, 'builderToken' => $bt,
        'key' => trim((string)$OPENAI_API_KEY),
        'model' => trim((string)$OPENAI_MODEL) ?: 'gpt-6.2-astra',
        'effort' => trim((string)$OPENAI_EFFORT) ?: 'high',
        'cap' => $AUTOBUILD_MONTHLY_CAP === null ? 200.0 : (float)$AUTOBUILD_MONTHLY_CAP,   // dollars a month, then it stops starting builds
        'token' => trim((string)$AUTOBUILD_TOKEN),
        'base' => rtrim(trim((string)$OPENAI_BASE) ?: 'https://api.openai.com', '/'),
    ];
    return $c;
}
const AB_AT_ONCE = 2;        // builds running at the same time
const AB_PER_DAY = 8;        // new builds started per day
const AB_PER_DAY_PC = 40;    // on Brett's computer (no cost; his ChatGPT plan's limit pauses it anyway)
const AB_PC_MAX_SLOTS = 10;  // most builds Brett's computer may run side by side (it asks for its own number, default 5)
const AB_ROUNDS = 8;         // background rounds per try (a long build continues where it stopped)
const AB_TRIES = 2;          // tries per couple before it waits for the team
const AB_MAX_HOURS = 5;      // a try that runs longer than this is stopped
/** Dollars per million tokens: [input, cached input, output]. Unknown models cost as the dearest. */
function ab_price($model) {
    $p = ['gpt-6.2-astra' => [8, 0.4, 40], 'gpt-6.2-sol' => [2, 0.1, 10], 'gpt-6.1-terra' => [1, 0.05, 5], 'gpt-6-luna' => [1, 0.05, 5]];
    return $p[$model] ?? [8, 0.4, 40];
}

/** Brett's skill zips: mission-data/autobuild/skills (above public_html, never downloadable). */
function ab_zips() { $z = glob(ab_dir('skills') . '/*.zip') ?: []; sort($z); return $z; }

/* ---------- state (one locked file) ---------- */
function ab_dir($sub = '') { return md_dir('autobuild' . ($sub !== '' ? '/' . $sub : '')); }
function ab_blank() { return ['enabled' => false, 'since' => null, 'skills' => ['hash' => '', 'ids' => []], 'jobs' => [], 'spend' => [], 'starts' => [], 'lastTick' => null, 'lastCron' => null, 'log' => []]; }
function ab_read() { $s = json_decode((string)@file_get_contents(ab_dir() . '/state.json'), true); return is_array($s) ? array_merge(ab_blank(), $s) : ab_blank(); }
/** Locked read-modify-write of the state. */
function ab_with($fn) {
    $fh = @fopen(ab_dir() . '/state.json', 'c+');
    if (!$fh) throw new OimFail('Auto-build could not open its state file.');
    flock($fh, LOCK_EX);
    $s = json_decode((string)stream_get_contents($fh), true);
    $s = is_array($s) ? array_merge(ab_blank(), $s) : ab_blank();
    try { $r = $fn($s); }
    finally {
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    }
    return $r;
}
function ab_log(&$s, $msg) { $s['log'][] = gmdate('c') . ' ' . $msg; $s['log'] = array_slice($s['log'], -60); }
function ab_job_update($file, $fn) { return ab_with(function (&$s) use ($file, $fn) { if (!isset($s['jobs'][$file])) return null; $fn($s['jobs'][$file], $s); $s['jobs'][$file]['updated'] = gmdate('c'); return $s['jobs'][$file]; }); }
function ab_month() { return gmdate('Y-m'); }
function ab_spent($s) { return (float)($s['spend'][ab_month()] ?? 0); }

/* ---------- OpenAI ---------- */
/** One API call. $body: array (JSON), or ['@file' => path] (multipart upload). Returns [status, data or raw text]. */
function ab_http($method, $path, $body = null, $raw = false) {
    $cfg = ab_config();
    if ($cfg['key'] === '') throw new OimFail('No OpenAI API key yet (openai-config.php).');
    if (!function_exists('curl_init')) throw new OimFail('This server has no curl, which auto-build needs.');
    $ch = curl_init($cfg['base'] . $path);
    $h = ['Authorization: Bearer ' . $cfg['key']];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 50]);
    if (is_array($body) && isset($body['@file'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, ['files' => new CURLFile($body['@file'], 'application/zip', basename($body['@file']))]);
    } elseif ($body !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if (PHP_VERSION_ID < 80000) curl_close($ch);
    if ($res === false) throw new OimFail('Couldn\'t reach OpenAI: ' . $err);
    if ($raw && $code < 300) return [$code, $res];
    $d = json_decode($res, true);
    if ($code >= 300) {
        $m = is_array($d) ? ($d['error']['message'] ?? '') : '';
        throw new OimFail('OpenAI said ' . $code . ($m !== '' ? ': ' . clip($m, 300) : '') . ' (' . $method . ' ' . preg_replace('/\?.*/', '', $path) . ')', $code);
    }
    return [$code, is_array($d) ? $d : []];
}
/** Brett's two skills, uploaded once (and again whenever a zip changes). Returns the skill ids. */
function ab_skills() {
    $zips = ab_zips();
    if (count($zips) < 2) throw new OimFail('Put both skill zips (Relationship_Game_Creator_v2.zip and Mission_Control_Autopilot.zip) in mission-data/autobuild/skills on the server.');
    $hash = sha1(implode('|', array_map('sha1_file', $zips)));
    $s = ab_read();
    if (($s['skills']['hash'] ?? '') === $hash && count($s['skills']['ids'] ?? []) === count($zips)) return $s['skills']['ids'];
    $ids = [];
    foreach ($zips as $z) { list(, $d) = ab_http('POST', '/v1/skills', ['@file' => $z]); if (empty($d['id'])) throw new OimFail('OpenAI didn\'t return an id for ' . basename($z) . '.'); $ids[] = $d['id']; }
    ab_with(function (&$s) use ($hash, $ids) { $s['skills'] = ['hash' => $hash, 'ids' => $ids]; ab_log($s, 'Skills uploaded to OpenAI: ' . implode(', ', $ids)); });
    return $ids;
}

/* ---------- what ChatGPT is asked to do ---------- */
/** The builder file without its team-only sections (phones, payment, game links). */
function ab_builder_text($file) {
    $r = api_builder_file($file);
    $parts = preg_split('/\n---\n/', $r['text']);
    $keep = array_filter($parts, function ($p) { return !preg_match('/^\s*##\s*[24]\.\s/m', $p); });
    return ['name' => $r['name'], 'text' => implode("\n---\n", $keep)];
}
/** The game builder file text, as the admin page's "Download game builder file" gives it. */
function api_builder_file($file) {
    if (!preg_match('/^[a-z0-9-]{1,160}\.md$/', $file)) throw new OimFail('That file name isn\'t valid.');
    $store = fresh_survey_store();
    $path = dirname(__DIR__) . '/survey-data/couples/' . $file;
    if (!is_file($path)) throw new OimFail('The couple file ' . $file . ' isn\'t there.');
    require_once __DIR__ . '/game-builder-file.php';
    $gb = is_array($store) ? gb_for_file($store, $file, dirname($path)) : null;
    if (!$gb) throw new OimFail('The game builder file for ' . $file . ' could not be made.');
    return $gb;
}
function ab_prompt($b) {
    return <<<TXT
You are running unattended on a server for ONE in Marriage. Nobody will see questions or answer them, so never ask: make the best responsible choice and record it in the facilitator notes.

Two skills are mounted in this sandbox: relationship-game-creator-v2 (the game rules, references and checks) and mission-control-autopilot (the website's settings). Find them first, e.g. `find / -name SKILL.md 2>/dev/null | grep -v proc`. Read both SKILL.md files and all eight references of relationship-game-creator-v2 before writing anything, and follow them. Where they differ, mission-control-autopilot's site settings win.

Build the complete game for the couple in the game builder file below, as both skills require, with these unattended rules:
- Work in /mnt/data/work. First save the builder file text below, unchanged, to /mnt/data/work/builder.md.
- Save your work to files as you go (write the content in several Python modules and build the JSON from them). The job may stop and be resumed in a new turn in this same sandbox; your files stay.
- No PDFs.
- Run check_game.py, validate_game_app.py, test_game_app.py and export_app_views.py from relationship-game-creator-v2/scripts, and mission-control-autopilot/scripts/check_site_import.py GAME.json --builder /mnt/data/work/builder.md. Fix every failure. If a Python package is missing and can't be installed, say which check couldn't run in STATUS.txt and run all the others.
- When everything passes, save exactly these three files in /mnt/data/out/: the game JSON with the exact file name the builder file asks for; facilitator-notes.md (team only, as the autopilot skill describes); STATUS.txt whose first line is DONE, followed by each check's result.
- If you truly cannot make a passing game, save /mnt/data/out/STATUS.txt whose first line is FAILED, followed by the reason.
- Never contact anyone. Emails go only in partners[].email.

=== GAME BUILDER FILE: {$b['name']} ===

{$b['text']}
TXT;
}
const AB_CONTINUE = "Keep going: continue the build exactly where you stopped, using the files already in /mnt/data/work. Nobody can answer questions. When every check passes, save the game JSON, facilitator-notes.md and STATUS.txt (first line DONE) in /mnt/data/out/. If it truly can't pass, save STATUS.txt with first line FAILED and the reason.";

function ab_request($job, $prompt, $prev = null) {
    $cfg = ab_config();
    $body = ['model' => $cfg['model'], 'background' => true, 'reasoning' => ['effort' => $cfg['effort']],
        'tools' => [['type' => 'shell', 'environment' => ['type' => 'container_reference', 'container_id' => $job['container']]]],
        'input' => $prompt, 'metadata' => ['site' => 'oneinmarriage', 'couple' => substr($job['file'], 0, 60)]];
    if ($prev) $body['previous_response_id'] = $prev;
    list(, $d) = ab_http('POST', '/v1/responses', $body);
    if (empty($d['id'])) throw new OimFail('OpenAI didn\'t start the build.');
    return $d['id'];
}
function ab_cost($r, $model) {
    $u = $r['usage'] ?? []; $p = ab_price($model);
    $in = (int)($u['input_tokens'] ?? 0); $cached = (int)($u['input_tokens_details']['cached_tokens'] ?? 0); $outT = (int)($u['output_tokens'] ?? 0);
    return (($in - $cached) * $p[0] + $cached * $p[1] + $outT * $p[2]) / 1e6 + 0.12; // + one 4 GB sandbox session
}
/** The sandbox's files: [path => file id]. */
function ab_files($container) {
    $out = []; $after = null;
    for ($i = 0; $i < 10; $i++) {
        list(, $d) = ab_http('GET', '/v1/containers/' . rawurlencode($container) . '/files?limit=100' . ($after ? '&after=' . rawurlencode($after) : ''));
        foreach ($d['data'] ?? [] as $f) { $out[(string)($f['path'] ?? $f['filename'] ?? $f['id'])] = $f['id']; $after = $f['id']; }
        if (empty($d['has_more'])) break;
    }
    return $out;
}
function ab_file($container, $id) { list(, $raw) = ab_http('GET', '/v1/containers/' . rawurlencode($container) . '/files/' . rawurlencode($id) . '/content', null, true); return $raw; }

/* ---------- checking a finished game (the same rules as a dropped file, and more) ---------- */
function ab_check_game($raw, $job) {
    $g = json_decode($raw, true);
    if (!is_array($g)) throw new OimFail('The game file isn\'t valid JSON.');
    clean_game($g); // versions, 90 missions in order, support cards, two partners
    $em = array_map(function ($p) { return clean_email($p['email'] ?? ''); }, $g['partners']);
    $want = $job['emails'];
    if (count(array_filter($em)) !== 2 || count(array_intersect($em, $want)) !== 2) throw new OimFail('The game\'s two emails (' . implode(', ', $em) . ') aren\'t this couple\'s survey emails.');
    // Privacy: no email or phone anywhere the couple will see.
    $view = $g; unset($view['delivery']); foreach ($view['partners'] as &$p) { unset($p['email'], $p['contact']); } unset($p);
    $txt = json_encode($view, JSON_UNESCAPED_UNICODE);
    if (preg_match('/[A-Za-z0-9._%+\'-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $txt, $m)) throw new OimFail('An email address (' . $m[0] . ') appears in the game outside the invitation fields.');
    if (preg_match('/\(\d{3}\)\s?\d{3}-\d{4}|\b\d{3}-\d{3}-\d{4}\b/', $txt)) throw new OimFail('A phone number appears in the game.');
    return $g;
}

/* ---------- one run ---------- */
/** Who's waiting for a game: finished surveys (both emails) with no game for their weekend. */
function ab_waiting() {
    $out = [];
    foreach (survey_couples() as $s) if (!$s['hasGame'] && $s['file'] !== '' && $s['a']['email'] !== '' && $s['b']['email'] !== '' && $s['a']['email'] !== $s['b']['email']) $out[$s['file']] = $s;
    return $out;
}
function ab_new_job($s, $by) {
    return ['file' => $s['file'], 'names' => $s['a']['first'] . ' & ' . $s['b']['first'], 'program' => $s['program'],
        'emails' => [$s['a']['email'], $s['b']['email']], 'first' => ['a' => $s['a']['first'], 'b' => $s['b']['first']],
        'status' => 'queued', 'by' => $by, 'try' => 0, 'round' => 0, 'response' => null, 'container' => null,
        'created' => gmdate('c'), 'started' => null, 'updated' => gmdate('c'), 'error' => '', 'cost' => 0, 'coupleId' => null, 'steps' => []];
}
/** Starts (or restarts) one try: a fresh sandbox with both skills, then the first round. */
function ab_start_try($file) {
    $cfg = ab_config();
    $ids = ab_skills();
    $job = ab_read()['jobs'][$file];
    $b = ab_builder_text($file);
    list(, $c) = ab_http('POST', '/v1/containers', ['name' => 'oim-' . substr(preg_replace('/[^a-z0-9-]/', '', $file), 0, 40) . '-' . gmdate('ymdHi'), 'memory_limit' => '4g',
        'skills' => array_map(function ($id) { return ['type' => 'skill_reference', 'skill_id' => $id]; }, $ids)]);
    if (empty($c['id'])) throw new OimFail('OpenAI didn\'t make a sandbox.');
    $job['container'] = $c['id'];
    $rid = ab_request($job, ab_prompt($b));
    ab_job_update($file, function (&$j, &$s) use ($c, $rid, $cfg) {
        $j['container'] = $c['id']; $j['response'] = $rid; $j['status'] = 'building'; $j['try']++; $j['round'] = 1;
        $j['started'] = gmdate('c'); $j['error'] = ''; $j['model'] = $cfg['model'];
        $s['starts'][] = gmdate('c'); $s['starts'] = array_slice($s['starts'], -50);
        ab_log($s, 'Started ' . $j['names'] . ' (try ' . $j['try'] . ')');
    });
}
function ab_fail_try($file, $why) {
    $c = ab_read()['jobs'][$file]['container'] ?? null;
    if ($c && ab_config()['engine'] === 'api') { try { ab_http('DELETE', '/v1/containers/' . rawurlencode($c)); } catch (Throwable $e) {} } // a new try starts in a fresh sandbox
    ab_job_update($file, function (&$j, &$s) use ($why) {
        $j['error'] = clip($why, 600);
        $j['status'] = $j['try'] < AB_TRIES && $j['by'] !== 'stopped' ? 'retry' : 'failed';
        ab_log($s, 'Try ' . $j['try'] . ' for ' . $j['names'] . ' failed: ' . $j['error']);
    });
}
/** Looks at one build in progress and moves it on. */
function ab_check_job($file) {
    $job = ab_read()['jobs'][$file] ?? null;
    if (!$job || $job['status'] !== 'building' || !$job['response']) return;
    if ($job['started'] && time() - strtotime($job['started']) > AB_MAX_HOURS * 3600) {
        try { ab_http('POST', '/v1/responses/' . rawurlencode($job['response']) . '/cancel'); } catch (Exception $e) {}
        return ab_fail_try($file, 'It ran for more than ' . AB_MAX_HOURS . ' hours.');
    }
    list(, $r) = ab_http('GET', '/v1/responses/' . rawurlencode($job['response']));
    $st = (string)($r['status'] ?? '');
    if ($st === 'queued' || $st === 'in_progress') return;
    $cost = ab_cost($r, $job['model'] ?? ab_config()['model']);
    ab_with(function (&$s) use ($file, $cost) { $s['spend'][ab_month()] = round(ab_spent($s) + $cost, 2); $s['jobs'][$file]['cost'] = round(($s['jobs'][$file]['cost'] ?? 0) + $cost, 2); });
    $job = ab_read()['jobs'][$file];
    if ($st === 'failed' || $st === 'cancelled' || $st === 'canceled') return ab_fail_try($file, 'OpenAI stopped the build: ' . clip($r['error']['message'] ?? $st, 300));
    // Finished this round (completed, or paused at its length limit): look in the sandbox.
    try { $files = ab_files($job['container']); }
    catch (OimFail $e) { return ab_fail_try($file, 'The sandbox was gone before the game could be collected (' . $e->getMessage() . ').'); }
    $status = ''; $gameId = null; $gameName = ''; $notesId = null;
    foreach ($files as $path => $id) {
        $base = basename($path);
        if (strpos($path, '/out/') === false && strpos($path, 'out/') !== 0) continue;
        if ($base === 'STATUS.txt') $status = trim(ab_file($job['container'], $id));
        elseif (preg_match('/\.json$/i', $base)) { $gameId = $id; $gameName = $base; }
        elseif (stripos($base, 'facilitator') !== false) $notesId = $id;
    }
    $first = strtoupper(trim(strtok($status . "\n", "\n")));
    if ($first === 'FAILED') return ab_fail_try($file, 'ChatGPT couldn\'t make a passing game: ' . clip(substr($status, 6), 400));
    if ($first !== 'DONE' || !$gameId) {
        if ($job['round'] >= AB_ROUNDS) return ab_fail_try($file, 'Not finished after ' . AB_ROUNDS . ' rounds.');
        $rid = ab_request($job, AB_CONTINUE, $job['response']);
        ab_job_update($file, function (&$j) use ($rid) { $j['response'] = $rid; $j['round']++; });
        return;
    }
    // Done: collect, check, and make the game (on hold).
    try {
        $raw = ab_file($job['container'], $gameId);
        $notes = $notesId ? ab_file($job['container'], $notesId) : '';
    } catch (OimFail $e) { return ab_fail_try($file, 'The finished game couldn\'t be downloaded: ' . $e->getMessage()); }
    if (!ab_make_game($job, $raw, $notes, $status, $gameName, 'ChatGPT auto-build', 'about $' . number_format($job['cost'], 2))) return;
    try { ab_http('DELETE', '/v1/containers/' . rawurlencode($job['container'])); } catch (Exception $e) {}
}
/** A finished game: checked like a dropped file, made into a game on hold in Ready to send. False (and the try failed) if it doesn't pass. */
function ab_make_game($job, $raw, $notes, $status, $gameName, $who, $how) {
    $file = $job['file'];
    try {
        @file_put_contents(ab_dir('out') . '/' . gmdate('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9_.-]/', '', $gameName ?: 'game.json'), $raw);
        $g = ab_check_game($raw, $job);
        $em = array_map(function ($p) { return clean_email($p['email'] ?? ''); }, $g['partners']);
        $aFirst = $em[0] === $job['emails'][0];
        list($c) = create_game(['hold' => true, 'who' => $who, 'program' => $job['program'],
            'names' => ['partner_a' => $aFirst ? $job['first']['a'] : $job['first']['b'], 'partner_b' => $aFirst ? $job['first']['b'] : $job['first']['a']],
            'emails' => ['partner_a' => $em[0], 'partner_b' => $em[1]], 'game' => $g, 'send' => false, 'basis' => 'A+B', 'target' => 60, 'budget' => 'free']);
        if ($notes !== '') @file_put_contents(ab_dir('notes') . '/' . $c['id'] . '.md', $notes);
        with_couple($c['id'], function (&$cc) use ($job, $notes, $status, $who, $how) {
            $cc['autobuilt'] = ['at' => gmdate('c'), 'file' => $job['file'], 'notes' => $notes !== '', 'by' => $who];
            $cc['notes'][] = ['who' => $who, 'at' => gmdate('c'), 'text' => 'Built automatically from their survey (' . ($job['try'] > 1 ? 'try ' . $job['try'] . ', ' : '') . $how . '). '
                . ($notes !== '' ? 'Read the facilitator notes before sending. ' : '') . 'Checks: ' . clip(trim(substr($status, 4)), 500)];
        });
    } catch (OimFail $e) {
        ab_fail_try($file, 'The finished game didn\'t pass the site\'s checks: ' . $e->getMessage());
        return false;
    }
    $sent = null;
    if (!empty(ab_read()['autoSend'])) { // the team chose: email each couple as soon as their game is built
        try {
            list($cc, $res) = send_invites($c['id'], SLOTS, true);
            $sent = empty($cc['hold']);
            $bad = array_filter($res, function ($r) { return empty($r['ok']); });
            with_couple($c['id'], function (&$x) use ($sent, $bad) {
                $x['notes'][] = ['who' => 'Auto-send', 'at' => gmdate('c'), 'text' => $sent ? 'Emailed both partners their game links automatically.'
                    : 'Tried to email them automatically, but ' . implode(' ', array_map(function ($r) { return $r['error'] ?? 'an email failed.'; }, $bad)) . ' It waits in Ready to send. Press Send there.'];
            });
        } catch (Throwable $e) { $sent = false; }
    }
    ab_job_update($file, function (&$j, &$s) use ($c, $sent) {
        $j['status'] = 'done'; $j['coupleId'] = $c['id']; $j['error'] = ''; $j['sent'] = (bool)$sent;
        ab_log($s, 'Done: ' . $j['names'] . ($sent ? ': game built and emailed to both.' : ($sent === false ? ' is in Ready to send (the automatic email didn’t go, press Send there).' : ' is in Ready to send.')));
    });
    return true;
}
/** Couples who finished the survey after auto-build was turned on get a build queued. */
function ab_queue_new() {
    $st = ab_read();
    if (!$st['enabled'] || !$st['since']) return;
    $w = ab_waiting();
    $fin = function ($s) { return max(strtotime($s['a']['at']) ?: 0, strtotime($s['b']['at']) ?: 0); };
    uasort($w, function ($x, $y) use ($fin) { return $fin($x) - $fin($y); }); // first to finish, first in line
    foreach ($w as $file => $s) {
        $finished = $fin($s);
        if (!isset($st['jobs'][$file]) && $finished >= strtotime($st['since']))
            ab_with(function (&$x) use ($file, $s) { if (!isset($x['jobs'][$file])) { $x['jobs'][$file] = ab_new_job($s, 'auto'); ab_log($x, 'Queued ' . $x['jobs'][$file]['names'] . ' (survey finished)'); } });
    }
}
/**
 * One run: check builds in progress, start new ones. Safe to call often; only
 * one run at a time does anything. $why: 'cron', 'web' or 'admin'.
 */
function ab_tick($why = 'cron') {
    $lock = @fopen(ab_dir() . '/tick.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => true, 'busy' => true];
    $done = [];
    $GLOBALS['oim_throw'] = true; // a problem with one couple must never stop the run
    try {
        load_weekends();
        ab_with(function (&$s) use ($why) { $s['lastTick'] = gmdate('c'); if ($why !== 'admin') $s['lastCron'] = gmdate('c'); });
        $cfg = ab_config();
        if ($cfg['engine'] === 'pc') { ab_queue_new(); ab_pc_tidy(); return ['ok' => true, 'engine' => 'pc']; }
        if ($cfg['key'] === '') return ['ok' => true, 'off' => 'no key'];
        $st = ab_read();
        foreach ($st['jobs'] as $file => $j) if ($j['status'] === 'building') {
            try { ab_check_job($file); $done[] = $file; } catch (Throwable $e) { ab_with(function (&$s) use ($file, $e) { ab_log($s, 'Check of ' . $file . ' hit a snag (will try again): ' . $e->getMessage()); }); }
        }
        // New work: couples waiting (auto when on), team "Build now" requests, retries.
        ab_queue_new();
        $waiting = ab_waiting();
        $st = ab_read();
        $running = count(array_filter($st['jobs'], function ($j) { return $j['status'] === 'building'; }));
        $today = count(array_filter($st['starts'], function ($t) { return substr($t, 0, 10) === gmdate('Y-m-d'); }));
        foreach ($st['jobs'] as $file => $j) {
            if (!in_array($j['status'], ['queued', 'retry'], true)) continue;
            if (!isset($waiting[$file])) { ab_job_update($file, function (&$x, &$s) { $x['status'] = 'skipped'; $x['error'] = 'They already have a game (or their survey changed), so no build was needed.'; }); continue; }
            if ($running >= AB_AT_ONCE || $today >= AB_PER_DAY) break;
            if (ab_spent(ab_read()) >= $cfg['cap']) { ab_with(function (&$s) use ($cfg) { ab_log($s, 'Monthly limit of $' . $cfg['cap'] . ' reached; no new builds until next month.'); }); break; }
            try { ab_start_try($file); $running++; $today++; }
            catch (Throwable $e) { ab_fail_try($file, 'Couldn\'t start: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'checked' => $done];
    } finally { $GLOBALS['oim_throw'] = false; flock($lock, LOCK_UN); fclose($lock); }
}


/* ---------- Brett's computer (engine 'pc') ----------
   The builder program on Brett's computer (oim_builder.py) checks in every few
   minutes with $BUILDER_TOKEN. It takes one waiting couple at a time, builds
   their game with Codex on his ChatGPT plan, and sends the finished .json back
   here, where it is checked and put in Ready to send like any other. */
const AB_PC_QUIET_MIN = 20;   // a build with no check-in for this long goes back in line (laptop asleep or off)
/** Builds whose computer went quiet go back in line (no try is used up: the computer just slept). */
function ab_pc_tidy() {
    ab_with(function (&$s) {
        foreach ($s['jobs'] as $f => &$j) {
            if ($j['status'] !== 'building' || ($j['engine'] ?? '') !== 'pc') continue;
            $beat = strtotime($j['beat'] ?? $j['started'] ?? '') ?: 0;
            if (time() - $beat > AB_PC_QUIET_MIN * 60) { $j['status'] = 'queued'; $j['try'] = max(0, $j['try'] - 1); $j['error'] = 'Brett’s computer went quiet (asleep or off), so this went back in line. It carries on where it stopped.'; $j['updated'] = gmdate('c'); ab_log($s, 'Back in line: ' . $j['names']); }
        }
        unset($j);
    });
}
/** What Brett's computer needs for one build: the builder file (without the team-only section) and the file name to make. */
function ab_pc_payload($f, $j, $b = null) {
    $b = $b ?: ab_builder_text($f);
    preg_match('/\*\*`([^`]+\.json)`\*\*/', $b['text'], $m);
    return ['file' => $f, 'names' => $j['names'], 'try' => $j['try'], 'builderName' => $b['name'], 'builderText' => $b['text'], 'gameName' => $m[1] ?? ''];
}
/** One request from Brett's computer. */
function ab_worker($in) {
    $cfg = ab_config();
    if ($cfg['engine'] !== 'pc' || $cfg['builderToken'] === '' || !hash_equals($cfg['builderToken'], (string)($in['token'] ?? ''))) throw new OimFail('Not allowed.', 403);
    load_weekends();
    $do = (string)($in['do'] ?? ''); $file = (string)($in['file'] ?? '');
    $machine = clip($in['machine'] ?? '', 60); $ver = clip($in['version'] ?? '', 20);
    ab_with(function (&$s) use ($machine, $ver, $do) { $s['worker'] = ['at' => gmdate('c'), 'machine' => $machine, 'version' => $ver, 'did' => $do]; $s['lastTick'] = gmdate('c'); });
    if ($do === 'hello') { // setup check: the connection and token work (also the check-in while waiting out a plan limit)
        if (isset($in['until'])) { $u = clip($in['until'], 80); ab_with(function (&$s) use ($u) { if ($u === '') unset($s['paused']); else $s['paused'] = ['at' => $s['paused']['at'] ?? gmdate('c'), 'until' => $u]; }); }
        $st = ab_read();
        return ['ok' => true, 'enabled' => (bool)$st['enabled'], 'waiting' => count(ab_waiting()), 'queued' => count(array_filter($st['jobs'], function ($j) { return in_array($j['status'], ['queued', 'retry'], true); }))];
    }
    if ($do === 'next') { // the computer only asks for work when it isn't waiting out a plan limit
        ab_with(function (&$s) { unset($s['paused']); });
        ab_queue_new(); ab_pc_tidy();
        $waiting = ab_waiting(); $st = ab_read();
        // Several side by side: the computer says which builds it is running and how many it may run.
        // A build of this computer that it isn't running (it restarted) is handed back first, to carry on.
        $running = array_map('strval', array_slice((array)($in['running'] ?? []), 0, AB_PC_MAX_SLOTS));
        $slots = max(1, min(AB_PC_MAX_SLOTS, (int)($in['slots'] ?? 1)));
        $mine = 0;
        foreach ($st['jobs'] as $f => $j) if ($j['status'] === 'building' && ($j['engine'] ?? '') === 'pc') {
            if (($j['machine'] ?? '') !== $machine) return ['ok' => true, 'job' => null, 'busy' => $j['names']]; // another computer is building
            if (in_array((string)$f, $running, true)) { $mine++; continue; }
            ab_job_update($f, function (&$x) { $x['beat'] = gmdate('c'); });
            return ['ok' => true, 'job' => ab_pc_payload($f, $j)];
        }
        if ($mine >= $slots) return ['ok' => true, 'job' => null, 'full' => $mine];
        $today = count(array_filter($st['starts'], function ($t) { return substr($t, 0, 10) === gmdate('Y-m-d'); }));
        foreach ($st['jobs'] as $f => $j) {
            if (!in_array($j['status'], ['queued', 'retry'], true)) continue;
            if (!isset($waiting[$f])) { ab_job_update($f, function (&$x) { $x['status'] = 'skipped'; $x['error'] = 'They already have a game (or their survey changed), so no build was needed.'; }); continue; }
            if ($today >= AB_PER_DAY_PC) return ['ok' => true, 'job' => null, 'wait' => 'daily limit'];
            $b = ab_builder_text($f);
            $j = ab_job_update($f, function (&$x, &$s) use ($machine) {
                unset($s['paused']);
                $x['status'] = 'building'; $x['engine'] = 'pc'; $x['try']++; $x['round'] = 1; $x['started'] = $x['started'] ?: gmdate('c'); $x['beat'] = gmdate('c'); $x['error'] = ''; $x['machine'] = $machine;
                $s['starts'][] = gmdate('c'); $s['starts'] = array_slice($s['starts'], -50);
                ab_log($s, 'Brett’s computer started ' . $x['names'] . ' (try ' . $x['try'] . ')');
            });
            return ['ok' => true, 'job' => ab_pc_payload($f, $j, $b)];
        }
        return ['ok' => true, 'job' => null];
    }
    $j = ab_read()['jobs'][$file] ?? null;
    if (!$j) throw new OimFail('No build for that couple.', 404);
    if ($do === 'beat') {
        if ($j['status'] !== 'building') return ['ok' => true, 'stop' => true]; // the team stopped it, or it was finished elsewhere
        ab_job_update($file, function (&$x) use ($in) { $x['beat'] = gmdate('c'); $x['round'] = max(1, min(20, (int)($in['round'] ?? $x['round']))); $x['step'] = clip($in['step'] ?? '', 120); });
        return ['ok' => true, 'stop' => false];
    }
    if ($j['status'] !== 'building') return ['ok' => true, 'stop' => true];
    if ($do === 'fail') { ab_fail_try($file, 'Brett’s computer: ' . clip($in['reason'] ?? 'the build didn’t finish', 500)); return ['ok' => true]; }
    if ($do === 'pause') { // his ChatGPT plan hit its usage limit: not a failed game, so the try is given back and the build waits in line
        $until = clip($in['until'] ?? '', 80);
        ab_job_update($file, function (&$x, &$s) use ($until) {
            $x['status'] = 'queued'; $x['try'] = max(0, $x['try'] - 1); $x['error'] = '';
            if ($s['starts']) array_pop($s['starts']);
            $s['paused'] = ['at' => gmdate('c'), 'until' => $until];
            ab_log($s, 'Brett’s ChatGPT plan hit its usage limit during ' . $x['names'] . '. It carries on by itself' . ($until !== '' ? ' after ' . $until : ' later') . '.');
        });
        return ['ok' => true];
    }
    if ($do === 'done') {
        $ok = ab_make_game($j, (string)($in['game'] ?? ''), (string)($in['notes'] ?? ''), (string)($in['status'] ?? ''), (string)($in['gameName'] ?? ''), 'Brett’s computer (ChatGPT)', ((int)($in['round'] ?? 1)) . ' round' . ((int)($in['round'] ?? 1) === 1 ? '' : 's') . ' on his ChatGPT plan');
        $j = ab_read()['jobs'][$file];
        return ['ok' => true, 'made' => $ok, 'sent' => !empty($j['sent']), 'error' => $ok ? '' : $j['error']];
    }
    throw new OimFail('Unknown request.');
}

/* ---------- for the admin page ---------- */
function ab_status() {
    $s = ab_read(); $cfg = ab_config();
    $jobs = array_values(array_map(function ($j) {
        return array_intersect_key($j, array_flip(['file', 'names', 'program', 'status', 'by', 'try', 'round', 'created', 'started', 'updated', 'error', 'cost', 'coupleId', 'sent']));
    }, $s['jobs']));
    usort($jobs, function ($a, $b) { return strcmp($b['created'], $a['created']); });
    return ['ok' => true, 'configured' => $cfg['engine'] !== '', 'engine' => $cfg['engine'], 'worker' => $s['worker'] ?? null, 'paused' => $s['paused'] ?? null, 'autoSend' => !empty($s['autoSend']), 'enabled' => (bool)$s['enabled'], 'since' => $s['since'], 'model' => $cfg['model'],
        'cap' => $cfg['cap'], 'spent' => ab_spent($s), 'lastTick' => $s['lastTick'], 'lastCron' => $s['lastCron'], 'jobs' => array_slice($jobs, 0, 60), 'log' => array_slice($s['log'], -12),
        'zips' => count(ab_zips())];
}
/** Team actions: on, off, build (one couple now), retry, stop. */
function ab_admin($do, $file = '') {
    load_weekends();
    $GLOBALS['oim_throw'] = true;
    try { return ab_admin_do($do, $file); } finally { $GLOBALS['oim_throw'] = false; }
}
function ab_admin_do($do, $file) {
    if ($do === 'on') ab_with(function (&$s) { if (!$s['enabled']) { $s['enabled'] = true; $s['since'] = gmdate('c'); ab_log($s, 'Auto-build turned on.'); } });
    elseif ($do === 'off') ab_with(function (&$s) { $s['enabled'] = false; ab_log($s, 'Auto-build turned off (builds already running finish).'); });
    elseif ($do === 'sendon') ab_with(function (&$s) { $s['autoSend'] = true; ab_log($s, 'Auto-send turned on: each couple is emailed their game as soon as it is built.'); });
    elseif ($do === 'sendoff') ab_with(function (&$s) { $s['autoSend'] = false; ab_log($s, 'Auto-send turned off: built games wait in Ready to send.'); });
    elseif ($do === 'build' || $do === 'retry') {
        $w = ab_waiting();
        if (!isset($w[$file])) throw new OimFail('That couple isn\'t waiting for a game (they may have one already).');
        ab_with(function (&$s) use ($file, $w, $do) {
            $j = $s['jobs'][$file] ?? null;
            if ($j && in_array($j['status'], ['building', 'queued'], true)) return;
            $s['jobs'][$file] = ab_new_job($w[$file], 'team');
            ab_log($s, ($do === 'retry' ? 'Retry' : 'Build') . ' requested for ' . $s['jobs'][$file]['names']);
        });
    } elseif ($do === 'stop') {
        $j = ab_read()['jobs'][$file] ?? null;
        if (!$j) throw new OimFail('No build for that couple.');
        if (($j['engine'] ?? 'api') === 'api') {
            if ($j['status'] === 'building' && $j['response']) { try { ab_http('POST', '/v1/responses/' . rawurlencode($j['response']) . '/cancel'); } catch (Throwable $e) {} }
            if (!empty($j['container'])) { try { ab_http('DELETE', '/v1/containers/' . rawurlencode($j['container'])); } catch (Throwable $e) {} }
        } // on Brett's computer, the builder stops at its next check-in
        ab_job_update($file, function (&$x, &$s) { $x['status'] = 'stopped'; $x['by'] = 'stopped'; $x['error'] = 'Stopped by the team.'; ab_log($s, 'Stopped ' . $x['names']); });
    } elseif ($do !== 'status') throw new OimFail('Unknown choice.');
    return ab_status();
}

/* ---------- run directly: cron (php auto-build.php) or ?token= ---------- */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI === 'cli') {
        try { $r = ab_tick('cron'); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
        echo json_encode($r), "\n";
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $cfg = ab_config();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { // Brett's computer
        $raw = file_get_contents('php://input');
        $in = strlen((string)$raw) <= 8000000 ? json_decode((string)$raw, true) : null;
        $GLOBALS['oim_throw'] = true;
        try { $r = ab_worker(is_array($in) ? $in : []); }
        catch (OimFail $e) { http_response_code($e->getCode() === 403 ? 403 : 400); $r = ['ok' => false, 'error' => $e->getMessage()]; }
        catch (Throwable $e) { http_response_code(500); $r = ['ok' => false, 'error' => 'Server problem: ' . $e->getMessage()]; }
        echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($cfg['token'] === '' || !hash_equals($cfg['token'], (string)($_GET['token'] ?? ''))) { http_response_code(403); echo '{"ok":false}'; exit; }
    @set_time_limit(120);
    try { $r = ab_tick('web'); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
    echo json_encode($r);
}
