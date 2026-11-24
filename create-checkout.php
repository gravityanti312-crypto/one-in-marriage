<?php
/**
 * ONE in Marriage — starts Stripe Checkout for the $3,000 program.
 * The "Begin the Experience" form posts here. On success, redirects the person to Stripe.
 */
require __DIR__ . '/payment-config.php';

// ---- the weekends being sold ----
// Everything about each weekend lives here, not in payment-config.php, because
// that file holds the live Stripe key and is never re-uploaded.
//   key      = the exact wording of the choice on the registration form (index.html)
//   name     = what the couple sees on the Stripe page and on their receipt
//   closes   = first day registration is shut (the weekend's first day)
//   feedback = whether the $1,500 feedback rate is offered for this weekend
//   max      = couples per weekend (null = $MAX_COUPLES from payment-config.php)
// To add a weekend: add a line here AND a matching choice in index.html.
$PROGRAMS = array(
    'December 3rd-5th - Alpine Utah' => array(
        'name' => 'Weekend Marriage Experience — Dec 3-5, Alpine UT (per couple)',
        'closes' => '2026-12-03', 'feedback' => true, 'max' => null),
    'February 4th-6th, 2027 - Sandy Utah' => array(
        'name' => 'Weekend Marriage Experience — Feb 4-6 2027, Sandy UT (per couple)',
        'closes' => '2027-02-04', 'feedback' => false, 'max' => null),
);
// Paid registrations that name no weekend above (the old November date, which
// moved to December) count toward this one.
$LEGACY_PROGRAM = 'December 3rd-5th - Alpine Utah';

// ---- feedback pricing (first program only) ----
$FEEDBACK_PRICE_CENTS  = 150000;    // $1,500.00

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed.'); }
if (!empty($_POST['company'])) { header('Location: ' . $THANK_YOU); exit; } // honeypot

// Collect form fields into Stripe metadata (so we can email them AFTER payment).
$metadata = array();
$customer_email = '';
foreach ($_POST as $k => $v) {
    if ($k === 'company') { continue; }
    if (is_array($v)) { $v = implode(', ', $v); }
    $v = trim($v);
    if ($v === '') { continue; }
    if ($k === 'email' && filter_var($v, FILTER_VALIDATE_EMAIL)) { $customer_email = $v; }
    $metadata[$k] = function_exists('mb_substr') ? mb_substr($v, 0, 480) : substr($v, 0, 480); // Stripe metadata value limit
}

// ---- which weekend? It must be one of $PROGRAMS and still open ----
$chosen = trim((string)($_POST['date'] ?? ''));
if (!isset($PROGRAMS[$chosen]) || date('Y-m-d') >= $PROGRAMS[$chosen]['closes']) {
    http_response_code(400);
    exit('Sorry — registration for that weekend is closed. <a href="index.html">Go back and choose another weekend</a>.');
}
$program = $PROGRAMS[$chosen];

// ---- capacity check: stop selling a weekend once it is full ----
$max  = $program['max'] !== null ? $program['max'] : $MAX_COUPLES;
$paid = count_paid_for($chosen, $PROGRAMS, $LEGACY_PROGRAM, $STRIPE_SECRET_KEY);
if ($paid !== null && $paid >= $max) {
    header('Location: sold-out.html');
    exit;
}

// which price did they choose? (feedback rate only where that weekend offers it)
$wantsFeedbackRate = (!empty($program['feedback']) && ($_POST['price_option'] ?? '') === 'feedback');
$amount      = $wantsFeedbackRate ? $FEEDBACK_PRICE_CENTS : $PRICE_CENTS;
$productName = $program['name'] . ($wantsFeedbackRate ? ' — feedback rate' : '');
$metadata['feedback_agreed'] = $wantsFeedbackRate ? 'YES — owes feedback + review' : 'no';
$metadata['price_paid']      = '$' . number_format($amount / 100, 2);

$base = base_url();
$params = array(
    'mode'        => 'payment',
    'success_url' => $base . '/payment-success.php?session_id={CHECKOUT_SESSION_ID}',
    'cancel_url'  => $base . '/index.html',
    'line_items'  => array(
        array(
            'quantity'   => 1,
            'price_data' => array(
                'currency'     => 'usd',
                'unit_amount'  => $amount,
                'product_data' => array('name' => $productName),
            ),
        ),
    ),
    'metadata' => $metadata,
    'custom_text' => array(
        'submit' => array('message' => $REFUND_POLICY
            . ($wantsFeedbackRate ? ' At this rate you agree to give written feedback and a review after the program.' : '')),
    ),
);
if ($customer_email !== '') { $params['customer_email'] = $customer_email; }

$res = stripe_call('POST', 'checkout/sessions', $params, $STRIPE_SECRET_KEY);

if ($res['code'] === 200 && !empty($res['body']['url'])) {
    header('Location: ' . $res['body']['url']);
    exit;
}

http_response_code(500);
$msg = isset($res['body']['error']['message']) ? $res['body']['error']['message'] : 'Unknown error. Check that the Stripe secret key in payment-config.php is correct.';
exit('Sorry — we could not start checkout right now. (' . esc($msg) . ')');

/**
 * Paid registrations for one weekend, or null if Stripe can't be reached.
 * A paid session belongs to the weekend named in its "date" field; one naming
 * no current weekend belongs to $legacy.
 */
function count_paid_for($key, $programs, $legacy, $secret) {
    $count = 0;
    $starting_after = '';
    for ($page = 0; $page < 10; $page++) {           // up to 1000 sessions
        $path = 'checkout/sessions?limit=100&status=complete';
        if ($starting_after !== '') { $path .= '&starting_after=' . urlencode($starting_after); }
        $res = stripe_call('GET', $path, array(), $secret);
        if ($res['code'] !== 200 || !isset($res['body']['data'])) { return null; }
        foreach ($res['body']['data'] as $s) {
            $starting_after = $s['id'];
            if (!isset($s['payment_status']) || $s['payment_status'] !== 'paid') { continue; }
            $d = isset($s['metadata']['date']) ? trim((string)$s['metadata']['date']) : '';
            if ((isset($programs[$d]) ? $d : $legacy) === $key) { $count++; }
        }
        if (empty($res['body']['has_more'])) { break; }
    }
    return $count;
}
