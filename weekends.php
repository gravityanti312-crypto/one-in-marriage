<?php
/**
 * ONE in Marriage — the weekends (programs), in one place for the back end.
 *
 * The list is read from the "Which course are you in?" picker in
 * questionnaire.html, so adding a weekend there is all the survey, the game
 * admin and the registration emails need. (Registration itself also needs the
 * weekend in index.html and $PROGRAMS in create-checkout.php.)
 *
 * Names look like "February 4–6, 2027 — Sandy, Utah".
 */

// Every game and registration from before the second weekend existed belongs here.
if (!defined('OIM_FIRST_WEEKEND')) define('OIM_FIRST_WEEKEND', "December 3\u{2013}5, 2026 \u{2014} Alpine, Utah");

/** Tidy a weekend name: decode entities, collapse spaces. Keeps the real dashes. */
function oim_weekend_tidy($s) {
    $s = html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** A form of the name for comparing: lower case, every kind of dash the same. */
function oim_weekend_key($s) {
    $s = strtolower(oim_weekend_tidy($s));
    return str_replace(["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2212}"], '-', $s);
}

/** Every weekend, in the order the survey lists them. */
function oim_weekends() {
    static $list = null;
    if ($list !== null) return $list;
    $list = [];
    $html = false;
    foreach ([__DIR__, dirname(__DIR__)] as $dir) if (is_file($dir . '/questionnaire.html')) { $html = @file_get_contents($dir . '/questionnaire.html'); break; }
    if (is_string($html) && preg_match('#<select[^>]*\bid="course"[^>]*>(.*?)</select>#s', $html, $m)) {
        preg_match_all('#<option(?:\s+value="([^"]*)")?[^>]*>(.*?)</option>#s', $m[1], $opts, PREG_SET_ORDER);
        foreach ($opts as $o) {
            if (isset($o[1]) && $o[1] === '' && strpos($o[0], 'value=""') !== false) continue;   // "Choose your course"
            $name = oim_weekend_tidy(strip_tags($o[2]));
            if ($name !== '') $list[] = $name;
        }
    }
    if (!$list) $list = [OIM_FIRST_WEEKEND];
    return $list;
}

/** The listed weekend with this name (any dash style or case), or ''. */
function oim_weekend_find($s) {
    $k = oim_weekend_key($s);
    if ($k === '') return '';
    foreach (oim_weekends() as $w) if (oim_weekend_key($w) === $k) return $w;
    return '';
}

/**
 * The weekend a paid registration is for, from the "date" the couple picked on
 * the registration form, e.g. "February 4th-6th, 2027 - Sandy Utah".
 * Matched on month (and year when it has one). The old November weekend moved
 * to December, so November means December. '' when nothing matches.
 */
function oim_weekend_from_registration($date) {
    $d = strtolower(oim_weekend_tidy($date));
    if ($d === '') return '';
    if (!preg_match('/^([a-z]+)/', $d, $mm)) return '';
    $month = $mm[1];
    if ($month === 'november') return OIM_FIRST_WEEKEND;
    $year = preg_match('/\b(20\d\d)\b/', $d, $yy) ? $yy[1] : '';
    foreach (oim_weekends() as $w) {
        $wk = strtolower($w);
        if (strpos($wk, $month . ' ') !== 0) continue;
        if ($year !== '' && strpos($wk, $year) === false) continue;
        return $w;
    }
    return '';
}

/** "February 4–6, 2027" and "Sandy, Utah" from a weekend name. */
function oim_weekend_parts($w) {
    $p = preg_split('/\s+\x{2014}\s+|\s+-\s+(?=[A-Z])/u', oim_weekend_tidy($w), 2);
    return [trim($p[0] ?? ''), trim($p[1] ?? '')];
}

/** The last day of a weekend as a timestamp ("February 4–6, 2027" → Feb 6 2027), or 0. */
function oim_weekend_end($w) {
    $d = str_replace(["\u{2013}", "\u{2014}"], '-', strtolower(oim_weekend_tidy($w)));
    if (preg_match('/^([a-z]+)\s+(\d{1,2})(?:\s*-\s*(?:([a-z]+)\s+)?(\d{1,2}))?,?\s+(\d{4})/', $d, $m)) {
        $t = strtotime((!empty($m[3]) ? $m[3] : $m[1]) . ' ' . (!empty($m[4]) ? $m[4] : $m[2]) . ' ' . $m[5]);
        return $t ?: 0;
    }
    return 0;
}
