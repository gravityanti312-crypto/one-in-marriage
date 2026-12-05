<?php
/**
 * ONE in Marriage — the game builder file.
 *
 * Brett (Dec 2026): one file per couple, straight into the game creator.
 * It is the couple file (both partners' full answers + Section 7) with, on top:
 *   1. instructions the game-creator skill reads first (who is partner A / B,
 *      their invitation emails, what to deliver, where to upload it)
 *   2. the weekend with its dates and place
 *   3. for the team only: phones and registration / payment from the
 *      registration list (registrations.php), when it can be read
 * Downloaded from admin.html (Finished surveys) and from responses.php.
 * Nothing here is saved; the file is put together on each download.
 * Needs survey-files.php loaded first. Defines functions only.
 */

/** The couple behind a couple-file name: ['A' => entry, 'B' => entry, 'program' => ...] or null. */
function gb_find_couple($store, $file) {
    $match = sf_match($store); $files = sf_file_names($store, $match); $active = sf_active($store);
    foreach ($match as $program => $grp) {
        foreach ($grp['couples'] as $cp) {
            if (($files['couple'][$cp['a']] ?? '') === $file) {
                return ['A' => $active[$cp['a']], 'B' => $active[$cp['b']], 'program' => $program];
            }
        }
    }
    return null;
}

/** The download name: "bailey-schiess-and-blake-schiess-1a2b3c-game-builder.md". */
function gb_file_name($file) { return preg_replace('/\.md$/', '', basename($file)) . '-game-builder.md'; }

/**
 * Load payment-config.php so Stripe can be read. Loaded inside a function its
 * settings land as locals, so they are handed to $GLOBALS (same as mission-api).
 */
function gb_load_config() {
    if (!function_exists('stripe_call')) {
        foreach ([__DIR__, dirname(__DIR__)] as $dir) {
            if (is_file($dir . '/payment-config.php')) {
                ob_start(); require_once $dir . '/payment-config.php'; ob_end_clean();
                foreach (get_defined_vars() as $k => $v) { $GLOBALS[$k] = $v; }
                break;
            }
        }
    }
    return function_exists('stripe_call') && !empty($GLOBALS['STRIPE_SECRET_KEY']);
}

/**
 * This couple on the registration list: phones per partner and how they paid.
 * Returns ['ok' => true, 'phone' => ['A' => '', 'B' => ''], 'status' => ..., ...]
 * or ['ok' => false, 'why' => '...']. Never throws: the file is still useful without it.
 */
function gb_registration($A, $B, $program) {
    try {
        if (!gb_load_config()) { return ['ok' => false, 'why' => 'the registration list isn\'t available on this copy of the site']; }
        if (!is_file(__DIR__ . '/registration-data.php')) { return ['ok' => false, 'why' => 'registration-data.php isn\'t on the server']; }
        require_once __DIR__ . '/registration-data.php';
        $stripe = rg_sessions($GLOBALS['STRIPE_SECRET_KEY']);
        if ($stripe['error'] === 'all') { return ['ok' => false, 'why' => 'Stripe didn\'t answer just now — download again in a minute for phones and payment']; }
        $GLOBALS['stripe'] = $stripe;   // rg_status() reads it
        [$recs] = rg_build($stripe['list'], dirname(__DIR__) . '/survey-people.json');
        $edits = rg_edits_load(dirname(__DIR__) . '/registration-edits.json');
        $recs = rg_apply($recs, is_array($edits) ? $edits : []);

        $wa = sf_who($A['post']); $wb = sf_who($B['post']);
        $pa = rg_person($wa['first'], $wa['last'], $wa['email']); $pb = rg_person($wb['first'], $wb['last'], $wb['email']);
        $wk = function_exists('oim_weekend_find') ? oim_weekend_find($program) : '';
        $hit = null;
        foreach ($recs as $c) {
            if ($c['removed'] || !rg_same($c, [$pa, $pb])) { continue; }
            if ($wk !== '' && $c['weekend'] !== '' && $c['weekend'] !== $wk) { continue; }
            if ($hit === null || ($hit['state'] !== 'paid' && $c['state'] === 'paid')) { $hit = $c; }
        }
        if ($hit === null) { return ['ok' => false, 'why' => 'not found on the registration list (no website registration under these names or emails)']; }
        [$label, , $line] = rg_status($hit);
        $phone = function ($p) use ($hit) {
            foreach ($hit['people'] as $q) { if ($p['email'] !== '' && $q['email'] === $p['email'] && $q['phone'][0] !== '') { return $q['phone'][0]; } }
            return rg_borrow_phone($p, $hit['people'])[0];
        };
        return ['ok' => true, 'phone' => ['A' => $phone($pa), 'B' => $phone($pb)], 'status' => $label, 'line' => $line,
            'at' => $hit['at'] ? date('j F Y', $hit['at']) : '', 'pref' => $hit['pref'], 'note' => $hit['note'] ?? '',
            'partial' => $stripe['error'] === 'some'];
    } catch (Throwable $e) {
        return ['ok' => false, 'why' => 'the registration list couldn\'t be read just now'];
    }
}

/** Contact and registration, for the team only. */
function gb_team_markdown($n, $na, $nb, $ea, $eb, $weekend, $reg) {
    $md  = "## $n. For the team only — contact and registration\n\n";
    $md .= "_Not for the game creator: leave all of this out of the game._\n\n";
    $md .= "- **Weekend:** $weekend\n";
    $phA = $reg['ok'] ? ($reg['phone']['A'] ?: 'not on file') : '—';
    $phB = $reg['ok'] ? ($reg['phone']['B'] ?: 'not on file') : '—';
    $md .= "- **$na (A):** " . ($ea ?: 'no email') . " · phone $phA\n";
    $md .= "- **$nb (B):** " . ($eb ?: 'no email') . " · phone $phB\n";
    if ($reg['ok']) {
        $md .= "- **Registration:** " . $reg['status'] . ($reg['line'] !== '' ? ' — ' . $reg['line'] : '') . "\n";
        if ($reg['at'] !== '') { $md .= "- **Registered:** " . $reg['at'] . "\n"; }
        if ($reg['pref'] !== '') { $md .= "- **Best way to reach them:** " . $reg['pref'] . "\n"; }
        if ($reg['note'] !== '') { $md .= "- **Team note:** " . $reg['note'] . "\n"; }
        if ($reg['partial']) { $md .= "- _Stripe only answered in part, so payment may be incomplete. Check registrations.php._\n"; }
    } else {
        $md .= "- **Registration:** " . $reg['why'] . ". See registrations.php.\n";
    }
    return $md;
}

/** "Bailey_Blake_Schiess_Game.json" */
function gb_json_name($wa, $wb) {
    $part = function ($s) { return preg_replace('/[^A-Za-z0-9]+/', '', ucwords(strtolower((string)$s))); };
    $last = strcasecmp($wa['last'], $wb['last']) === 0 ? [$part($wa['last'])] : [$part($wa['last']), $part($wb['last'])];
    $bits = array_filter(array_merge([$part($wa['first']), $part($wb['first'])], $last));
    return ($bits ? implode('_', $bits) : 'Couple') . '_Game.json';
}

/** The whole file. $coupleMd is the couple file as survey-files.php wrote it. */
function gb_markdown($coupleMd, $A, $B, $program, $reg = null, $withGame = false) {
    $wa = sf_who($A['post']); $wb = sf_who($B['post']);
    $na = sf_name_of($wa) ?: 'Partner A'; $nb = sf_name_of($wb) ?: 'Partner B';
    $fa = $wa['first'] !== '' ? $wa['first'] : $na; $fb = $wb['first'] !== '' ? $wb['first'] : $nb;
    $ea = filter_var($wa['email'], FILTER_VALIDATE_EMAIL) ? $wa['email'] : '';
    $eb = filter_var($wb['email'], FILTER_VALIDATE_EMAIL) ? $wb['email'] : '';
    $ready = $ea !== '' && $eb !== '' && $ea !== $eb;
    [$dates, $place] = function_exists('oim_weekend_parts') ? oim_weekend_parts($program) : [$program, ''];
    $weekend = trim($dates . ($place !== '' ? ', ' . $place : ''));
    $reg = $reg ?? ['ok' => false, 'why' => 'not looked up'];
    $q = function ($s) { return '"' . str_replace('"', '\"', $s) . '"'; };

    if ($withGame) {
        $md  = "# All info — $na & $nb\n\n";
        $md .= "**All of this couple's information in one file:** survey answers for both, Section 7, emails, phones, payment, weekend, and their game with both personal links. ";
        $md .= "It can go straight into the game creator, which keeps sections 2 and 4 out of the game.\n\n";
    } else {
        $md  = "# Game builder file — $na & $nb\n\n";
        $md .= "**One file, everything for this couple's 90-day game.** Give this whole file to the game creator. No other file is needed.\n\n";
    }

    $md .= "## 1. For the game creator — read this first\n\n";
    $md .= "Use the **Relationship Game Creator v2** skill (Mission Impossible) to make this couple's complete 90-day game from this file. ";
    $md .= "Everything it needs is below: both partners' full survey answers (sections 1–9), the Section 7 mutual matches, the weekend they attended, and both invitation emails. ";
    $md .= "Don't ask for more files; where something is missing, follow the skill's rules for labelled proposals.\n\n";
    $md .= "| Slot | Person | display_name | Invitation email |\n|---|---|---|---|\n";
    $md .= "| partner_a | $na | " . $q($fa) . " | " . ($ea !== '' ? $ea : '**missing** → null') . " |\n";
    $md .= "| partner_b | $nb | " . $q($fb) . " | " . ($eb !== '' ? $eb : '**missing** → null') . " |\n\n";
    $md .= "- Keep this order: **$na is partner_a, $nb is partner_b** (the same A and B as the answers below).\n";
    $md .= "- Copy the two emails exactly into `partners[].email` of the app JSON. They go nowhere else — not in the PDFs, cards, guide or any player text.\n";
    $md .= "- `delivery.status`: **" . ($ready ? 'ready' : 'pending_contacts') . "**" . ($ready ? '' : ' (an email is missing or the two are the same — the team will fix it on the admin page)') . ".\n";
    $md .= "- Training weekend: **$weekend**. The game starts after this weekend; leave Day 1's date blank.\n";
    $md .= "- Section 7: only the mutual matches may appear in the game. Anything under \"Not a match\" stays out.\n";
    $md .= $withGame
        ? "- Sections 2 and 4 below (phones, payment, game links) are for the team only. Never put them in the game, the JSON, the PDFs or the cards.\n"
        : "- Section 2 below (phones, payment) is for the team only. Never put it in the game, the JSON, the PDFs or the cards.\n";
    $md .= "- Deliver the complete app-ready JSON as **`" . gb_json_name($wa, $wb) . "`** (schema_version 2.2.0) along with the usual PDFs.\n\n";
    $md .= "**Then:** open **oneinmarriage.com/admin.html**, log in, and drop that .json file on the page. ";
    $md .= "It finds this couple by their emails and waits in **Ready to send** (nobody is emailed yet). When the team is happy, one press of **Send all** emails each partner their own link.\n\n";

    $md .= "---\n\n" . gb_team_markdown(2, $na, $nb, $ea, $eb, $weekend, $reg);
    $md .= "\n---\n\n## 3. The couple file — full answers and Section 7\n\n";
    // The couple file's headings move down two levels so they sit under section 3.
    $md .= preg_replace('/^(#{1,4}) /m', '##$1 ', $coupleMd);
    return $md;
}

/**
 * The game builder file for a couple-file name, rebuilt from the latest answers.
 * Returns ['name' => ..., 'text' => ...] or null when the couple isn't found.
 */
function gb_for_file($store, $file, $coupleDir) {
    $c = gb_find_couple($store, $file);
    if (!$c) { return null; }
    $path = $coupleDir . '/' . basename($file);
    $coupleMd = is_file($path) ? (string)file_get_contents($path) : '';
    if ($coupleMd === '') { return null; }
    $reg = gb_registration($c['A'], $c['B'], $c['program']);
    return ['name' => gb_file_name($file), 'text' => gb_markdown($coupleMd, $c['A'], $c['B'], $c['program'], $reg)];
}

/* ======================================================================
   Everything for one couple that has a game — one download from their
   game card on admin.html: the game builder file (survey answers, contact,
   payment) plus their game, its progress and both personal links.
   ====================================================================== */

/**
 * The couple's game, for the team. $g comes from mission-api.php:
 * names, emails, program, title, status, grades (letter => count), links,
 * invites, created, target.
 */
function gb_game_markdown($n, $g) {
    $md  = "## $n. Their game and personal links — team only\n\n";
    $md .= "_These links are each partner's login. Keep them out of the game creator and don't share this file outside the team._\n\n";
    $md .= "- **Game:** " . $g['title'] . "\n";
    $md .= "- **Weekend:** " . $g['program'] . "\n";
    $md .= "- **Created:** " . $g['created'] . "\n";
    $md .= "- **Progress:** " . $g['status'] . "\n";
    if ($g['target'] !== '') { $md .= "- **Target:** " . $g['target'] . "\n"; }
    $tally = [];
    foreach ($g['grades'] as $letter => $count) { if ($count) { $tally[] = "$letter: $count"; } }
    $md .= "- **Grades so far:** " . ($tally ? implode(' · ', $tally) : 'none yet') . "\n\n";
    foreach (['partner_a', 'partner_b'] as $slot) {
        $md .= "**" . $g['names'][$slot] . "**\n\n";
        $md .= "- Email: " . ($g['emails'][$slot] !== '' ? $g['emails'][$slot] : 'none on file') . "\n";
        $md .= "- Invitation: " . $g['invites'][$slot] . "\n";
        $md .= "- Personal game link: " . $g['links'][$slot] . "\n\n";
    }
    return $md;
}

/** A survey-like entry from a game name and email, for looking up the registration. */
function gb_entry_from_game($name, $email) {
    $p = preg_split('/\s+/', trim((string)$name), 2);
    return ['post' => ['first_name' => $p[0] ?? '', 'last_name' => $p[1] ?? '', 'email' => (string)$email]];
}

/**
 * The whole file. $file is the couple's survey file name, or '' when no
 * finished survey from both partners matches the game.
 * Returns ['name' => ..., 'text' => ...].
 */
function gb_everything($store, $file, $coupleDir, $g) {
    $na = $g['names']['partner_a']; $nb = $g['names']['partner_b'];
    $name = sf_slug($na . ' and ' . $nb) . '-all-info.md';

    $c = ($store && $file !== '') ? gb_find_couple($store, $file) : null;
    $path = $coupleDir . '/' . basename((string)$file);
    if ($c && is_file($path)) {
        $reg = gb_registration($c['A'], $c['B'], $c['program']);
        // Same file Brett gives the game creator, with the game added as section 4.
        $md = gb_markdown((string)file_get_contents($path), $c['A'], $c['B'], $c['program'], $reg, true);
        return ['name' => $name, 'text' => rtrim($md) . "\n\n---\n\n" . gb_game_markdown(4, $g)];
    }

    $A = gb_entry_from_game($na, $g['emails']['partner_a']); $B = gb_entry_from_game($nb, $g['emails']['partner_b']);
    $reg = gb_registration($A, $B, $g['program']);
    [$dates, $place] = function_exists('oim_weekend_parts') ? oim_weekend_parts($g['program']) : [$g['program'], ''];
    $md  = "# All info — $na & $nb\n\n**All of this couple's information in one file:** emails, phones, payment, weekend, and their game with both personal links. Their survey answers aren't in yet (see section 1).\n\n";
    $md .= "## 1. Survey answers — not in yet\n\n";
    $md .= "No finished survey from both partners matches this game (same weekend, same two emails or first names). ";
    $md .= "Either one of them hasn't finished the survey, or they used different emails there. Check the survey responses page.\n\n---\n\n";
    $md .= gb_team_markdown(2, $na, $nb, $g['emails']['partner_a'], $g['emails']['partner_b'], trim($dates . ($place !== '' ? ', ' . $place : '')), $reg);
    $md .= "\n---\n\n" . gb_game_markdown(3, $g);
    return ['name' => $name, 'text' => $md];
}
