<?php
/**
 * ONE in Marriage — the registration list as data.
 * Shared by registrations.php (the team page) and the game builder file
 * (game-builder-file.php), so both see the same couples, phones and payments.
 * Needs payment-config.php (stripe_call) loaded first; uses survey-files.php
 * and weekends.php when they are there. Defines functions only.
 */
function rg_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function rg_clean($s) { return is_scalar($s) ? trim(preg_replace('/\s+/u', ' ', (string)$s) ?? '') : ''; }
function rg_email($s) { $s = strtolower(rg_clean($s)); return filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : ''; }
function rg_money($cents) { $c = (int)$cents; return '$' . number_format($c / 100, $c % 100 ? 2 : 0); }
/** ["(801) 555-0101", "+18015550101"], or the text as typed when it isn't a US number. */
function rg_phone($s) {
    $s = rg_clean($s); $d = preg_replace('/\D/', '', $s);
    if (strlen($d) === 11 && $d[0] === '1') { $d = substr($d, 1); }
    if (strlen($d) === 10) { return ['(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6), '+1' . $d]; }
    if ($d === '') { return ['', '']; }
    return [$s, ($s[0] === '+' ? '+' : '') . $d];
}
function rg_person($first, $last, $email, $phone = '') {
    return ['first' => rg_clean($first), 'last' => rg_clean($last), 'email' => rg_email($email), 'phone' => rg_phone($phone)];
}
function rg_full($p) { return trim($p['first'] . ' ' . $p['last']); }
function rg_weekend($date) { return function_exists('oim_weekend_from_registration') ? oim_weekend_from_registration($date) : ''; }

/** Every checkout session: ['list', 'error', 'refunds' => whether refunds could be read]. */
function rg_sessions($secret) {
    global $COUNT_FROM;
    // Stripe accounts on older API versions can't expand latest_charge; try the
    // fullest answer first and settle for less rather than show nothing.
    foreach ([['&expand[]=data.payment_intent.latest_charge', true], ['&expand[]=data.payment_intent', true], ['', false]] as [$expand, $refunds]) {
        $list = []; $after = ''; $error = ''; $first = true;
        for ($page = 0; $page < 30; $page++) {
            $path = 'checkout/sessions?limit=100' . $expand;
            if (!empty($COUNT_FROM)) { $path .= '&created[gte]=' . (int)$COUNT_FROM; }
            if ($after !== '') { $path .= '&starting_after=' . urlencode($after); }
            $res = stripe_call('GET', $path, [], $secret);
            if (($res['code'] ?? 0) !== 200 || !isset($res['body']['data'])) {
                if ($first && $expand !== '' && in_array($res['code'] ?? 0, [400, 403], true)) { continue 2; }
                $error = $first ? 'all' : 'some';
                break;
            }
            $first = false;
            foreach ($res['body']['data'] as $s) { $list[] = $s; $after = $s['id']; }
            if (empty($res['body']['has_more'])) { break; }
            if ($page === 29) { $error = 'some'; }
        }
        return ['list' => $list, 'error' => $error, 'refunds' => $refunds];
    }
}

/** paid | pending | failed | refunded | unfinished, with cents paid and cents given back. */
function rg_state($s) {
    $pi = is_array($s['payment_intent'] ?? null) ? $s['payment_intent'] : [];
    $ch = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : ($pi['charges']['data'][0] ?? []);
    $paid = (int)($s['amount_total'] ?? 0);
    $back = (int)($ch['amount_refunded'] ?? 0);
    $ps = $s['payment_status'] ?? '';
    if ($ps === 'paid' || $ps === 'no_payment_required') {
        return [($back > 0 && $back >= $paid) ? 'refunded' : 'paid', $paid, $back];
    }
    if (($s['status'] ?? '') === 'complete') {
        return [in_array($pi['status'] ?? '', ['requires_payment_method', 'canceled'], true) ? 'failed' : 'pending', $paid, 0];
    }
    return ['unfinished', $paid, 0];
}

/** Does this record already hold one of these people? By email, then by full name. */
function rg_same($rec, $people) {
    foreach ($rec['people'] as $a) {
        foreach ($people as $b) {
            if ($a['email'] !== '' && $a['email'] === $b['email']) { return true; }
            if (function_exists('sf_name_key') && $a['first'] !== '' && $a['last'] !== ''
                && sf_name_key($a['first']) === sf_name_key($b['first']) && sf_name_key($a['last']) === sf_name_key($b['last'])) { return true; }
        }
    }
    return false;
}

/**
 * The phone this person typed into a form the couple never finished. The couple
 * is already known to be the same; this only decides which partner is which:
 * full name, then a near first name (Jenn / Jennilyn), then an email that
 * belongs to just one of them. No guess is made when two people fit.
 */
function rg_borrow_phone($p, $formPeople) {
    $fits = [
        function ($o) use ($p) { return sf_name_key($o['first']) !== '' && sf_name_key($o['first']) === sf_name_key($p['first']) && sf_name_key($o['last']) === sf_name_key($p['last']); },
        function ($o) use ($p) { return sf_first_names_match($o['first'], $p['first']); },
        function ($o) use ($p) { return $p['email'] !== '' && $o['email'] === $p['email']; },
    ];
    foreach ($fits as $fit) {
        $hit = array_values(array_filter($formPeople, $fit));
        if (count($hit) === 1) { return $hit[0]['phone']; }
    }
    return ['', ''];
}

/** Everyone, as couples. */
function rg_build($sessions, $extraPath) {
    $rows = [];
    foreach ($sessions as $s) {
        $m = is_array($s['metadata'] ?? null) ? $s['metadata'] : [];
        $buyer = rg_person($m['first_name'] ?? '', $m['last_name'] ?? '', ($m['email'] ?? '') ?: ($s['customer_details']['email'] ?? ''), $m['phone'] ?? ($s['customer_details']['phone'] ?? ''));
        $mate  = rg_person($m['partner_first_name'] ?? '', $m['partner_last_name'] ?? '', $m['partner_email'] ?? '', $m['partner_phone'] ?? '');
        if (rg_full($buyer) === '' && $buyer['email'] === '') { continue; }
        [$state, $paid, $back] = rg_state($s);
        $rows[] = ['sessions' => [(string)($s['id'] ?? '')], 'state' => $state, 'weekend' => rg_weekend($m['date'] ?? ''), 'raw' => rg_clean($m['date'] ?? ''),
            'people' => (rg_full($mate) === '' && $mate['email'] === '') ? [$buyer] : [$buyer, $mate],
            'at' => (int)($s['created'] ?? 0), 'paid' => $paid, 'back' => $back,
            'feedback' => stripos((string)($m['feedback_agreed'] ?? ''), 'yes') === 0,
            'pref' => rg_clean($m['contact_preference'] ?? ''), 'payments' => 0, 'source' => ''];
    }
    // Best first, so a payment always wins over an abandoned try by the same couple.
    $rank = ['paid' => 0, 'pending' => 1, 'failed' => 2, 'refunded' => 3, 'unfinished' => 4];
    usort($rows, function ($a, $b) use ($rank) { return [$rank[$a['state']], -$a['at']] <=> [$rank[$b['state']], -$b['at']]; });

    $recs = [];
    foreach ($rows as $r) {
        $hit = null;
        foreach ($recs as $i => $c) { if ($c['weekend'] === $r['weekend'] && rg_same($c, $r['people'])) { $hit = $i; break; } }
        if ($hit === null) { $r['payments'] = $r['state'] === 'paid' ? 1 : 0; $recs[] = $r; continue; }
        $recs[$hit]['sessions'] = array_merge($recs[$hit]['sessions'], $r['sessions']);
        $recs[$hit]['also'] = array_merge($recs[$hit]['also'] ?? [], $r['people']);
        if ($r['state'] === 'paid' && $recs[$hit]['state'] === 'paid') {
            $recs[$hit]['paid'] += $r['paid']; $recs[$hit]['back'] += $r['back']; $recs[$hit]['payments']++;
            $recs[$hit]['feedback'] = $recs[$hit]['feedback'] || $r['feedback'];
            $recs[$hit]['at'] = min($recs[$hit]['at'], $r['at']);
        }
    }

    // Known some other way: surveys, then people added by hand.
    $known = []; $surveyOk = true;
    if (function_exists('sf_load') && function_exists('sf_match')) {
        $store = sf_load();
        if ($store === false) { $surveyOk = false; }
        if (is_array($store)) {
            $active = sf_active($store);
            foreach (sf_match($store) as $program => $grp) {
                $wk = function_exists('oim_weekend_find') ? oim_weekend_find($program) : '';
                foreach ($grp['couples'] as $cp) {
                    $A = sf_who($active[$cp['a']]['post']); $B = sf_who($active[$cp['b']]['post']);
                    $known[] = [$wk, [rg_person($A['first'], $A['last'], $A['email']), rg_person($B['first'], $B['last'], $B['email'])], 'Both finished the survey', $program];
                }
                foreach ($grp['singles'] as $e) {
                    $A = sf_who($active[$e]['post']);
                    $ppl = [rg_person($A['first'], $A['last'], $A['email'])];
                    if ($A['pfirst'] !== '') { $ppl[] = rg_person($A['pfirst'], $A['plast'], $A['pemail']); }
                    $known[] = [$wk, $ppl, 'One survey finished', $program];
                }
            }
        }
    }
    $extra = is_file($extraPath) ? json_decode((string)@file_get_contents($extraPath), true) : [];
    foreach ((is_array($extra['added'] ?? null) ? $extra['added'] : []) as $a) {
        $n = explode(' ', rg_clean($a['name'] ?? ''), 2);
        $wk = function_exists('oim_weekend_find') ? oim_weekend_find((string)($a['weekend'] ?? '')) : '';
        $known[] = [$wk, [rg_person($n[0], $n[1] ?? '', $a['email'] ?? '')], 'Added by hand', ''];
    }
    foreach ($known as [$wk, $ppl, $source, $raw]) {
        $done = false;
        foreach ($recs as $i => $c) {
            // Someone added without a weekend matches their registration in any weekend.
            if (($c['weekend'] !== $wk && $wk !== '') || !rg_same($c, $ppl)) { continue; }
            $recs[$i]['also'] = array_merge($recs[$i]['also'] ?? [], $ppl, $c['people']);
            if ($c['state'] === 'unfinished') {
                $recs[$i]['state'] = 'nopay'; $recs[$i]['source'] = $source . ' · started the form but did not pay';
                // Anyone can fill in the form, so trust the survey's details and borrow only the phone.
                if (count($ppl) > 1) {
                    foreach ($ppl as $j => $p) { $ppl[$j]['phone'] = rg_borrow_phone($p, $c['people']); }
                    $recs[$i]['people'] = $ppl;
                }
                $recs[$i]['formphone'] = (bool)array_filter($recs[$i]['people'], function ($p) { return $p['phone'][1] !== ''; });
            }
            $done = true; break;
        }
        if (!$done) {
            $recs[] = ['sessions' => [], 'state' => 'nopay', 'weekend' => $wk, 'raw' => $raw, 'people' => $ppl, 'at' => 0, 'paid' => 0, 'back' => 0,
                'feedback' => false, 'pref' => '', 'payments' => 0, 'source' => $source];
        }
    }

    // Removed on the survey page (Ryan's test rows): kept aside, never counted.
    $hidden = array_map('strtolower', array_filter((array)($extra['hidden'] ?? []), 'is_string'));
    foreach ($recs as $i => $c) {
        $em = array_filter(array_column($c['people'], 'email'));
        $recs[$i]['removed'] = $em && !array_diff($em, $hidden);
    }
    usort($recs, function ($a, $b) { return strcasecmp(rg_sortname($a), rg_sortname($b)); });
    return [$recs, $surveyOk];
}
/* ---------- edits made by the team ----------
   One entry per couple: who it is (anchors), and only the fields that differ
   from what the couple typed. The couple is found again by Stripe session or by
   either partner's original email, so an edit stays put when they pay later. */
function rg_key($s) { return function_exists('sf_name_key') ? sf_name_key($s) : preg_replace('/[^a-z]/', '', strtolower((string)$s)); }
function rg_anchors($c) {
    $a = [];
    foreach ($c['sessions'] as $id) { if ($id !== '') { $a[] = 'cs:' . $id; } }
    $wk = strtolower($c['weekend']);
    foreach (array_merge($c['people'], $c['also'] ?? []) as $p) {
        if ($p['email'] !== '') { $a[] = 'em:' . $wk . '|' . $p['email']; }
        elseif (rg_key(rg_full($p)) !== '') { $a[] = 'nm:' . $wk . '|' . rg_key(rg_full($p)); }
    }
    $a = array_values(array_unique($a)); sort($a);
    return $a;
}
function rg_ref($p) { return substr(sha1(rg_key(rg_full($p)) . '|' . $p['email']), 0, 12); }
/** What the website itself says: paid, pending, failed, refunded, or none. */
function rg_base($c) { return in_array($c['state'], ['unfinished', 'nopay'], true) ? 'none' : $c['state']; }

/** The saved edits, or false when the file is there but can't be read. */
function rg_edits_load($path) {
    if (!is_file($path)) { return []; }
    $d = json_decode((string)@file_get_contents($path), true);
    return is_array($d) && isset($d['couples']) && is_array($d['couples']) ? $d['couples'] : false;
}
function rg_edits_save($path, $list) {
    $json = json_encode(['couples' => array_values($list)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) { return false; }
    if (is_file($path)) { @copy($path, $path . '.previous'); @chmod($path . '.previous', 0600); }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $json) !== strlen($json)) { @unlink($tmp); return false; }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}
/** Which of the couple's people a saved change belongs to, or null. */
function rg_edit_person($e, $people) {
    foreach ([
        function ($p) use ($e) { return $e['nk'] !== '' && rg_key(rg_full($p)) === $e['nk']; },
        function ($p) use ($e) { return $e['em'] !== '' && $p['email'] === $e['em']; },
        function ($p) use ($e) { return function_exists('sf_first_names_match') && sf_first_names_match($p['first'], $e['fn'] ?? ''); },
    ] as $fit) {
        $hit = array_keys(array_filter($people, $fit));
        if (count($hit) === 1) { return $hit[0]; }
    }
    return null;
}
/** Lay the edits over the list. Originals stay in 'orig'. */
function rg_apply($recs, $edits) {
    foreach ($recs as $i => $c) {
        $anchors = rg_anchors($c);
        $c['key'] = 'k' . substr(sha1(implode("\n", $anchors)), 0, 14);
        $c['anchors'] = $anchors; $c['orig'] = $c['people']; $c['base'] = rg_base($c);
        $c['rev'] = ''; $c['pay'] = 'auto'; $c['amount'] = null; $c['note'] = ''; $c['edited'] = 0; $c['lost'] = [];
        $mine = array_values(array_filter($edits, function ($e) use ($anchors) { return (bool)array_intersect($e['anchors'] ?? [], $anchors); }));
        usort($mine, function ($x, $y) { return ($x['at'] ?? 0) <=> ($y['at'] ?? 0); });
        foreach ($mine as $e) {
            $c['rev'] .= ($c['rev'] === '' ? '' : ',') . ($e['rev'] ?? '');
            $used = false;
            foreach ($e['people'] ?? [] as $pe) {
                $j = rg_edit_person($pe, $c['orig']);
                if ($j === null) { $c['lost'][] = trim(($pe['fn'] ?? '') . ' ' . ($pe['ln'] ?? '')); continue; }
                foreach (['first', 'last', 'email'] as $f) { if (array_key_exists($f, $pe)) { $c['people'][$j][$f] = (string)$pe[$f]; $used = true; } }
                if (array_key_exists('phone', $pe)) { $c['people'][$j]['phone'] = rg_phone($pe['phone']); $used = true; }
            }
            $c['note'] = (string)($e['note'] ?? '');
            // A payment marked by hand lasts only while the website still says what it
            // said then. If they pay or are refunded later, Stripe takes over again.
            if (($e['pay'] ?? 'auto') !== 'auto' && ($e['base'] ?? '') === $c['base']) {
                $c['pay'] = $e['pay']; $c['amount'] = $e['amount'] ?? null; $used = true;
            } else { $c['pay'] = 'auto'; $c['amount'] = null; }
            if ($used || $c['note'] !== '') { $c['edited'] = (int)($e['at'] ?? 0); }
        }
        $recs[$i] = $c;
    }
    usort($recs, function ($a, $b) { return strcasecmp(rg_sortname($a), rg_sortname($b)); });
    return $recs;
}
/** Where the card goes, and whether it counts as paid. */
function rg_group($c) {
    if ($c['removed']) { return 'removed'; }
    if ($c['pay'] === 'paid') { return 'paid'; }
    if ($c['pay'] === 'unpaid') { return $c['base'] === 'none' ? 'nopay' : 'care'; }
    return in_array($c['state'], ['pending', 'failed', 'refunded'], true) ? 'care' : $c['state'];
}
function rg_paid_cents($c) { return $c['pay'] === 'paid' ? (int)$c['amount'] : $c['paid'] - $c['back']; }

/** Save one couple's edit. Returns [http code, message]. */
function rg_save($path, $recs, $in, $stripeError) {
    if ($stripeError !== '') { return [503, 'Stripe didn\'t answer, so nothing was saved. Try again in a minute.']; }
    $str = function ($v, $max) { return is_string($v) ? (function_exists('mb_substr') ? mb_substr(rg_clean($v), 0, $max, 'UTF-8') : substr(rg_clean($v), 0, $max)) : ''; };
    $lock = @fopen($path . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) { return [500, 'The server couldn\'t save that. Nothing was changed.']; }
    @chmod($path . '.lock', 0600);
    $edits = rg_edits_load($path);
    if ($edits === false) { return [500, 'The saved edits can\'t be read, so nothing was changed. Tell Ryan.']; }
    $c = null;
    foreach (rg_apply($recs, $edits) as $r) { if ($r['key'] === ($in['key'] ?? '')) { $c = $r; } }
    if (!$c) { return [409, 'This couple changed while you were editing. Refresh and try again.']; }
    if ((string)($in['rev'] ?? '') !== $c['rev']) { return [409, 'Someone else just edited this couple. Refresh to see their changes, then try again.']; }

    $people = [];
    if (empty($in['reset'])) {
        $sent = is_array($in['p'] ?? null) ? $in['p'] : [];
        foreach ($c['orig'] as $j => $o) {
            $f = is_array($sent[rg_ref($o)] ?? null) ? $sent[rg_ref($o)] : null;
            if ($f === null) { return [409, 'This couple changed while you were editing. Refresh and try again.']; }
            $who = rg_full($c['people'][$j]) ?: 'this person';
            $first = $str($f['first'] ?? '', 60); $last = $str($f['last'] ?? '', 60);
            if ($first === '' && $last === '') { return [422, 'Add a name for ' . $who . '.']; }
            $rawE = $str($f['email'] ?? '', 254); $email = rg_email($rawE);
            if ($rawE !== '' && $email === '') { return [422, 'That email for ' . $who . ' doesn\'t look right.']; }
            $rawP = $str($f['phone'] ?? '', 40); $phone = rg_phone($rawP);
            if ($rawP !== '' && $rawP !== $o['phone'][0]) {
                $n = strlen(preg_replace('/\D/', '', $phone[1]));
                if ($n < 7 || $n > 15 || preg_match('/[^\d\s().+x-]/i', $rawP)) { return [422, 'That phone number for ' . $who . ' doesn\'t look right.']; }
            }
            $ch = [];
            if ($first !== $o['first']) { $ch['first'] = $first; }
            if ($last !== $o['last']) { $ch['last'] = $last; }
            if ($email !== $o['email']) { $ch['email'] = $email; }
            if ($phone !== $o['phone']) { $ch['phone'] = $rawP; }
            if ($ch) { $people[] = ['nk' => rg_key(rg_full($o)), 'em' => $o['email'], 'fn' => $o['first'], 'ln' => $o['last']] + $ch; }
        }
    }
    $pay = empty($in['reset']) ? ($in['pay'] ?? 'auto') : 'auto';
    if (!in_array($pay, ['auto', 'paid', 'unpaid'], true) || ($pay === 'paid' && $c['base'] === 'paid')) { return [422, 'Choose how they paid.']; }
    $amount = null;
    if ($pay === 'paid') {
        $raw = str_replace(['$', ',', ' '], '', $str($in['amount'] ?? '', 20));
        if ($raw !== '') {
            if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $raw)) { return [422, 'Enter the amount as a number, like 1500.']; }
            $amount = (int)round((float)$raw * 100);
        }
    }
    $note = empty($in['reset']) ? $str($in['note'] ?? '', 200) : '';

    // One entry per couple: anything already saved for them is folded in, and the
    // last versions are kept as history.
    $keep = []; $history = []; $anchors = $c['anchors'];
    foreach ($edits as $e) {
        if (!array_intersect($e['anchors'] ?? [], $c['anchors'])) { $keep[] = $e; continue; }
        $anchors = array_merge($anchors, $e['anchors']);
        $old = $e; unset($old['history'], $old['anchors']);
        $history = array_merge($history, $e['history'] ?? [], [$old]);
    }
    if ($people || $pay !== 'auto' || $note !== '' || $history) {
        $keep[] = ['anchors' => array_values(array_unique($anchors)), 'rev' => bin2hex(random_bytes(5)), 'at' => time(), 'title' => rg_title(['people' => $c['orig']]),
            'people' => $people, 'pay' => $pay, 'base' => $c['base'], 'amount' => $amount, 'note' => $note, 'history' => array_slice($history, -20)];
    }
    if (!rg_edits_save($path, $keep)) { return [500, 'The server couldn\'t save that. Nothing was changed.']; }
    flock($lock, LOCK_UN); fclose($lock);
    return [200, empty($in['reset']) ? 'Saved' : 'Edits undone'];
}
function rg_sortname($c) { $p = $c['people'][0]; return ($p['last'] ?: $p['first']) . ' ' . $p['first']; }

/** "Sam & Jo Rivers", or "Sam Rivers & Jo Lake". */
function rg_title($c) {
    $a = $c['people'][0]; $b = $c['people'][1] ?? null;
    if (!$b) { return rg_full($a) !== '' ? rg_full($a) : $a['email']; }
    if ($a['last'] !== '' && strcasecmp($a['last'], $b['last']) === 0 && $a['first'] !== '' && $b['first'] !== '') { return $a['first'] . ' & ' . $b['first'] . ' ' . $a['last']; }
    return (rg_full($a) ?: $a['email']) . ' & ' . (rg_full($b) ?: $b['email']);
}
/** [label, css class, plain line under it]. */
function rg_status($c) {
    global $stripe;
    if (($c['pay'] ?? 'auto') === 'paid') { return [$c['amount'] ? 'Paid ' . rg_money($c['amount']) : 'Paid', 'paid', 'Paid another way, marked by hand']; }
    if (($c['pay'] ?? 'auto') === 'unpaid') {
        $says = ['paid' => 'the website shows ' . rg_money($c['paid'] - $c['back']) . ' paid', 'pending' => 'the website shows a payment processing', 'failed' => 'the website shows a failed payment', 'refunded' => 'the website shows a refund'];
        return ['Not paid', $c['base'] === 'none' ? 'open' : 'bad', 'Marked by hand' . (isset($says[$c['base']]) ? ', ' . $says[$c['base']] : '')];
    }
    // With the payment list missing or cut short, nobody can be called unpaid.
    if ($c['state'] === 'nopay' && $stripe['error'] !== '') { return ['Payment unknown', 'open', $c['source']]; }
    $net = $c['paid'] - $c['back'];
    switch ($c['state']) {
        case 'paid':
            $line = $c['feedback'] ? 'Feedback rate' : 'Standard';
            if ($c['payments'] > 1) { $line = $c['payments'] . ' payments — check for a double charge'; }
            if ($c['back'] > 0) { $line = rg_money($c['back']) . ' refunded'; }
            return ['Paid ' . rg_money($net), 'paid', $line];
        case 'pending':    return ['Payment processing', 'wait', rg_money($c['paid']) . ' — bank payment not confirmed yet'];
        case 'failed':     return ['Payment failed', 'bad', rg_money($c['paid']) . ' did not go through'];
        case 'refunded':   return ['Refunded', 'bad', rg_money($c['back']) . ' returned'];
        case 'unfinished': return ['Not paid', 'open', 'Left before paying'];
        default:           return ['No website payment', 'open', $c['source']];
    }
}
function rg_lower($s) { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function rg_initial($p) {
    $n = $p['first'] !== '' ? $p['first'] : $p['email'];
    if (!preg_match('/^./u', $n, $m)) { return '?'; }
    return function_exists('mb_strtoupper') ? mb_strtoupper($m[0], 'UTF-8') : strtoupper($m[0]);
}
