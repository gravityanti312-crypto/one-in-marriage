<?php
/**
 * ONE in Marriage — the team login for responses.php, send-survey.php and
 * registrations.php, kept for the visit so a refresh never repeats a button.
 *
 * Before (to 5 Dec 2026) every page carried the password in each form, so a
 * refresh made Safari ask "send the form again?", and Send repeated the last
 * button: on send-survey.php, every ticked couple got the survey email again.
 *
 * Now: the password is checked once and remembered in a session cookie
 * (HttpOnly, SameSite=Strict, Secure on https) until the browser closes, the
 * page sits unused for 4 hours, or someone presses Sign out. Every button
 * posts a token from that session, is carried out once, and the page then
 * reloads itself as a plain page (303 redirect), so refreshing is harmless.
 * Changing the team password signs everyone out.
 * If the server can't keep sessions, the pages fall back to the old way (the
 * password rides along in each form, no reload) rather than lock anyone out.
 * Defines functions only.
 */

const TEAM_IDLE_SECONDS = 4 * 3600;

function team_sessions_work() { return session_status() === PHP_SESSION_ACTIVE; }
function team_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('oim_team');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    @session_start();
}

/**
 * Who is here. Returns [$ok, $wrong, $fresh]:
 *   $ok     logged in (the password just now, or a live session)
 *   $wrong  a wrong password was typed
 *   $fresh  the right password came with this very request (a login, or an
 *           old page still carrying it), which also lets its button through
 */
function team_auth($PASSWORD) {
    team_session_start();
    $sig = hash('sha256', 'oim-team|' . $PASSWORD);
    if (isset($_GET['signout'])) {
        $_SESSION = [];
        @session_regenerate_id(true);
        return [false, false, false];
    }
    $pw = (isset($_POST['pw']) && is_string($_POST['pw'])) ? $_POST['pw'] : '';
    if ($pw !== '') {
        if (hash_equals($PASSWORD, $pw)) {
            if (!team_sessions_work()) { $GLOBALS['TEAM_PW_FALLBACK'] = $pw; return [true, false, true]; }
            if (($_SESSION['team'] ?? '') !== $sig) { @session_regenerate_id(true); $_SESSION['tk'] = bin2hex(random_bytes(16)); }
            $_SESSION['team'] = $sig; $_SESSION['seen'] = time();
            if (empty($_SESSION['tk'])) { $_SESSION['tk'] = bin2hex(random_bytes(16)); }
            return [true, false, true];
        }
        usleep(600000);
        return [false, true, false];
    }
    if (($_SESSION['team'] ?? '') === $sig && time() - (int)($_SESSION['seen'] ?? 0) < TEAM_IDLE_SECONDS) {
        $_SESSION['seen'] = time();
        if (empty($_SESSION['tk'])) { $_SESSION['tk'] = bin2hex(random_bytes(16)); }
        return [true, false, false];
    }
    return [false, false, false];
}

function team_token() { return (string)($_SESSION['tk'] ?? ''); }
/** The hidden field every button's form carries. */
function team_tokenfield() {
    if (!team_sessions_work()) { return '<input type="hidden" name="pw" value="' . htmlspecialchars((string)($GLOBALS['TEAM_PW_FALLBACK'] ?? ''), ENT_QUOTES, 'UTF-8') . '">'; }
    return '<input type="hidden" name="tk" value="' . htmlspecialchars(team_token(), ENT_QUOTES, 'UTF-8') . '">';
}
/** May this request's button be carried out? Its token matches, or it brought the password itself. */
function team_may_act($fresh) {
    $t = $_POST['tk'] ?? '';
    return $fresh || (is_string($t) && $t !== '' && team_token() !== '' && hash_equals(team_token(), $t));
}
function team_is_post() { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }

/** Done: keep what to show, then reload as a plain page so a refresh repeats nothing. */
function team_done($flash = [], $query = '') {
    if (!team_sessions_work()) { $GLOBALS['TEAM_FLASH_NOW'] = $flash; return; }   // old way: show it on this page
    $_SESSION['flash'] = $flash;
    session_write_close();
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: '/';
    header('Location: ' . $path . $query, true, 303);
    exit;
}
/** What the last button left to show, once. */
function team_flash() {
    if (isset($GLOBALS['TEAM_FLASH_NOW'])) { return $GLOBALS['TEAM_FLASH_NOW']; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($f) ? $f : [];
}
/** A small Sign out link for the top of each team page. */
function team_signout_link() {
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: '/';
    return '<a href="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '?signout=1" style="color:inherit;font-size:.85rem;font-weight:600">Sign out</a>';
}
