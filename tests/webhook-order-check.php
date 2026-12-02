<?php
// Plain-PHP checks for the webhook's signature (Standard Webhooks) and for the buyer's pages, which act on the order of
// their address only with that order's proof. No Joomla, no J2Commerce, no network:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// Joomla and J2Commerce are replaced by the stand-ins in tests/support/fake-joomla.php. So these check the plugin's own
// decisions, and not what Joomla and J2Commerce do around them: com_ajax, checkout.confirmPayment and its own gate for
// a gateway's return, the session.

use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\OrderProof;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\WebhookSignature;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
define('JPATH_ROOT', __DIR__ . '/no-site-here');

require __DIR__ . '/support/fake-joomla.php';
require __DIR__ . '/../src/Helper/AssetVersion.php';
require __DIR__ . '/../src/Service/ConnectionStore.php';
require __DIR__ . '/../src/Service/ApiClient.php';
require __DIR__ . '/../src/Service/OrderProof.php';
require __DIR__ . '/../src/Service/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';

const ELEMENT       = 'payment_paymenthood';
const SITE_SECRET   = 'secret-of-configuration-php-8Hq2mZ';
const BUYER_SESSION = 'session-of-the-buyer-of-a';
const OTHER_SESSION = 'session-of-another-browser';

const ORDER_A     = '1764300000012345'; // the buyer's order, paid with PaymentHood
const ORDER_B     = '1764300000067890'; // another buyer's order, paid with PaymentHood
const ORDER_C     = '1764300000099999'; // an order paid otherwise
const NO_ORDER    = '1764300000000001'; // no order has this id
const TOKEN_A     = '5b0e1f6a9c3d48e7a2f1b0c9d8e7f6a5';
const TOKEN_B     = '9a8b7c6d5e4f40312a1b2c3d4e5f6a7b';
const TOKEN_C     = '0f1e2d3c4b5a49687766554433221100';
const WRONG_PROOF = 'c0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ffeec0ff';

// The two apps of the connected project: the plugin's own webhook token of each, and PaymentHood's signing secret.
const SANDBOX_TOKEN          = 'aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11';
const LIVE_TOKEN             = 'bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22';
const SANDBOX_SIGNING_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
const LIVE_SIGNING_SECRET    = 'whsec_bGl2ZSBhcHAgc2lnbmluZyBrZXksIDMyIGJ5dGVzISE=';

const PARAMS = [
    'sandbox'                  => '1',
    'payment_status_success'   => '1',
    'payment_status_pending'   => '4',
    'payment_status_failed'    => '3',
    'payment_status_cancelled' => '6',
];

const CONNECTION = [
    'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
    'project_name'                   => 'Shop A',
    'sandbox_app_id'                 => 'sandboxapp',
    'sandbox_token'                  => 'sandbox.api.key',
    'sandbox_webhook_signing_secret' => SANDBOX_SIGNING_SECRET,
    'sandbox_webhook_secret'         => SANDBOX_TOKEN,
    'live_app_id'                    => 'liveapp',
    'live_token'                     => 'live.api.key',
    'live_webhook_signing_secret'    => LIVE_SIGNING_SECRET,
    'live_webhook_secret'            => LIVE_TOKEN,
];

const CAPTURED = '{"paymentId":91,"paymentState":"Captured","transactionId":"tx-91","redirectUrl":""}';

// J2Commerce's default statuses: 1 Confirmed, 2 Processed, 3 Failed, 4 Pending, 5 New, 6 Cancelled, 7 Shipped, 8 Delivered.
function orders(int $stateOfA = 5, string $tokenOfA = TOKEN_A): array
{
    $order = static function (string $id, string $method, string $email, string $total, int $state, string $token): array {
        return [
            'order_id'          => $id,
            'orderpayment_type' => $method,
            'user_email'        => $email,
            'token'             => $token,
            'order_total'       => $total,
            'currency_code'     => 'USD',
            'order_state_id'    => $state,
            'created_on'        => '2026-11-28 10:00:00',
            'order_tax'         => '0',
            'order_shipping'    => '0',
            'order_discount'    => '0',
            'user_id'           => 0,
        ];
    };

    return [
        ORDER_A => $order(ORDER_A, ELEMENT, 'buyer.a@example.com', '25.00000', $stateOfA, $tokenOfA),
        ORDER_B => $order(ORDER_B, ELEMENT, 'buyer.b@example.com', '40.00000', 5, TOKEN_B),
        ORDER_C => $order(ORDER_C, 'payment_cash', 'buyer.c@example.com', '12.00000', 5, TOKEN_C),
    ];
}

/** An order's proof, made here again as the contract has it: HMAC-SHA256 of "paymenthood-order|id|token", in hex. */
function proof(string $orderId, ?string $token = null, string $siteSecret = SITE_SECRET): string
{
    return hash_hmac('sha256', 'paymenthood-order|' . $orderId . '|' . ($token ?? orders()[$orderId]['token']), $siteSecret);
}

/** J2Commerce's own hash of an order (generateHash), which an address made before this change carried instead. */
function j2commerceHash(string $orderId): string
{
    return hash_hmac('sha256', $orderId . '|' . ELEMENT . '|4|buyer.a@example.com|' . BUYER_SESSION, 'queue-key-of-the-shop');
}

/** PaymentHood's WebhookSigningSecrets.GetStandardKey, written again here from the C#: the key a secret signs with. */
function standardKey(string $secret): string
{
    $encoded = str_replace(['-', '_'], ['+', '/'], strncmp($secret, 'whsec_', 6) === 0 ? substr($secret, 6) : $secret);
    $encoded = str_pad($encoded, strlen($encoded) + (4 - strlen($encoded) % 4) % 4, '=');
    $key     = base64_decode($encoded, true);

    return $key !== false && $key !== '' ? $key : $secret;
}

/** The webhook-signature PaymentHood sends: "v1," and the base64 of the HMAC-SHA256 of "<id>.<time>.<body>". */
function sign(string $secret, string $id, string $timestamp, string $body): string
{
    return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, standardKey($secret), true));
}

// Each request to the plugin runs in a process of its own (see tests/support/fake-joomla.php), which this file starts.
if (($argv[1] ?? '') === 'child') {
    World::run(json_decode(base64_decode((string) ($argv[2] ?? '')), true));
}

$failures = 0;
$logs     = [];

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** One request to the plugin, in a process of its own: what it did (see World::dump). */
function request(array $case): array
{
    global $logs;

    $case += [
        'method'     => 'onAjaxPaymenthood',
        'eventName'  => 'onAjaxPaymenthood',
        'arguments'  => [],
        'query'      => [],
        'server'     => [],
        'body'       => '',
        'allHeaders' => [],
        'session'    => BUYER_SESSION,
        'siteSecret' => SITE_SECRET,
        'params'     => PARAMS,
        'connection' => CONNECTION,
        'orders'     => orders(),
        'http'       => [],
    ];

    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg(base64_encode(json_encode($case)));
    $raw     = (string) shell_exec($command);
    $state   = json_decode($raw, true);

    if (!is_array($state)) {
        echo "      the request's process gave no account of itself: " . substr($raw, 0, 600) . "\n";

        $state = ['ended' => 'broken', 'status' => 0, 'output' => $raw, 'phpErrors' => ['no account'], 'fatal' => null];
    }

    $state += ['logs' => [], 'errorLogs' => [], 'httpCalls' => [], 'orderLoads' => [], 'orderWrites' => [], 'orders' => [],
        'history' => [], 'layouts' => [], 'dbWrites' => [], 'result' => null, 'redirect' => null];
    $logs = array_merge($logs, $state['logs']);

    if ($state['phpErrors'] !== [] || $state['fatal'] !== null) {
        echo '      PHP said: ' . implode(' | ', array_merge($state['phpErrors'], (array) $state['fatal'])) . "\n";
    }

    return $state;
}

/** Ended cleanly: no warning, notice, deprecation or fatal error on the way. */
function clean(array $state): bool
{
    return $state['phpErrors'] === [] && $state['fatal'] === null;
}

function logsWith(array $state, string $text, string $which = 'logs'): array
{
    return array_values(array_filter($state[$which], static function (string $line) use ($text): bool {
        return str_contains($line, $text);
    }));
}

/** The log lines with this text that were logged as errors. */
function errorsWith(array $state, string $text): array
{
    return logsWith($state, $text, 'errorLogs');
}

function asked(array $state, string $method, string $part): bool
{
    foreach ($state['httpCalls'] as $call) {
        if ($call['method'] === $method && str_contains($call['url'], $part)) {
            return true;
        }
    }

    return false;
}

function layout(array $state, string $name): ?array
{
    foreach ($state['layouts'] as $layout) {
        if ($layout['layout'] === $name) {
            return $layout['vars'];
        }
    }

    return null;
}

function stateOf(array $state, string $orderId): int
{
    return (int) ($state['orders'][$orderId]['order_state_id'] ?? -1);
}

/** The query of an address, as an array. */
function queryOf(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

/** Where a page of jsRedirect() sends the browser. */
function redirectOf(array $state): string
{
    return preg_match('/window\.location\.replace\((.*?)\);<\/script>/s', $state['output'], $match) === 1
        ? (string) json_decode($match[1])
        : '';
}

/** The address of the link with this id or class in a piece of HTML. */
function linkOf(string $html, string $marker): string
{
    return preg_match('/<a href="([^"]*)"[^>]*' . preg_quote($marker, '/') . '/', $html, $match) === 1
        ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8')
        : '';
}

/** The answer to a buyer's request without its proof: the neutral page, HTTP 403, the request ended, nothing done. */
function refused(array $state, string $orderId): bool
{
    return $state['ended'] === 'close' && $state['status'] === 403
        && str_contains($state['output'], 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_LINK')
        && ($orderId === '' || !str_contains($state['output'], $orderId))
        && $state['httpCalls'] === [] && $state['orderWrites'] === [] && $state['history'] === [] && $state['dbWrites'] === []
        && $state['layouts'] === [] && clean($state);
}

function webhook(array $server, string $body, array $more = []): array
{
    return request($more + [
        'query'  => ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'j2commerce', 'format' => 'raw', 'action' => 'webhook', 'order_id' => ORDER_A],
        'server' => $server,
        'body'   => $body,
        'http'   => [['GET', '/payments/referenceId:' . ORDER_A, 200, CAPTURED]],
    ]);
}

/** The headers of a webhook PaymentHood sends: the app's token, and its signature made with the secret given. */
function signedHeaders(string $secret, string $body, ?int $time = null, string $token = SANDBOX_TOKEN, string $id = 'msg_2Kx9Qp7Lm3VtW8sN'): array
{
    $timestamp = (string) ($time ?? time());

    return [
        'HTTP_AUTHORIZATION'     => 'Bearer ' . $token,
        'HTTP_WEBHOOK_ID'        => $id,
        'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => sign($secret, $id, $timestamp, $body),
    ];
}

/** A webhook refused for its signature: 401, nothing of an order asked, read or changed, and one log line with the reason. */
function refusedWebhook(array $state, string $reason): bool
{
    return $state['status'] === 401 && $state['ended'] === 'close'
        && $state['httpCalls'] === [] && $state['orderLoads'] === [] && $state['orderWrites'] === [] && $state['history'] === []
        && count(logsWith($state, 'Webhook rejected - signature ')) === 1
        && count(logsWith($state, 'Webhook rejected - signature ' . $reason)) === 1
        && clean($state);
}

function pay(array $query, array $more = []): array
{
    return request($more + [
        'query' => ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'j2commerce', 'format' => 'raw', 'action' => 'pay'] + $query,
    ]);
}

/** A buyer's page at J2Commerce's checkout.confirmPayment, which hands it to the plugin's onJ2CommercePostPayment. */
function buyerPage(array $query, array $more = []): array
{
    return request($more + [
        'method'    => 'onPostPayment',
        'eventName' => 'onJ2CommercePostPayment',
        'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'order_state_id' => 1]],
        'query'     => ['option' => 'com_j2commerce', 'task' => 'checkout.confirmPayment', 'orderpayment_type' => ELEMENT] + $query,
        'http'      => [['GET', '/payments/referenceId:', 200, CAPTURED]],
    ]);
}

function prePaymentCard(array $more = []): array
{
    return request($more + [
        'method'    => 'onPrePayment',
        'eventName' => 'onJ2CommercePrePayment',
        'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'orderpayment_amount' => 25.0]],
        'query'     => ['option' => 'com_j2commerce', 'task' => 'checkout.confirm'],
        'http'      => [['GET', 'payment-checkout-methods', 200, '[{"checkoutMethod":"CreditCard"}]']],
    ]);
}

/** The query of a buyer's page at checkout.confirmPayment for order A, with its proof. */
function pageQuery(string $paction = '', string $phError = ''): array
{
    return ['option' => 'com_j2commerce', 'task' => 'checkout.confirmPayment', 'orderpayment_type' => ELEMENT]
        + ($paction !== '' ? ['paction' => $paction] : []) + ['order_id' => ORDER_A]
        + ($phError !== '' ? ['ph_error' => $phError] : []) + ['ph_proof' => proof(ORDER_A)];
}

/** The query of the pay action for order A, with its proof. */
function payQuery(): array
{
    return ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'j2commerce', 'format' => 'raw', 'action' => 'pay',
        'order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)];
}

// ---------------------------------------------------------------------------------------------------------------------
section('The signature check (WebhookSignature, pure)');

$secret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
$id     = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
$ts     = '1614265330';
$now    = 1614265330;
$body   = '{"test": 2432232314}';
$known  = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';
$wrong  = 'v1,' . base64_encode(str_repeat("\0", 32));

function verify(string $secret, ?string $id, ?string $timestamp, ?string $signature, string $body, int $now): string
{
    return WebhookSignature::verify($secret, $id, $timestamp, $signature, $body, $now);
}

check('the specification\'s example is valid', verify($secret, $id, $ts, $known, $body, $now) === 'valid');
check('and is the signature PaymentHood\'s key makes', sign($secret, $id, $ts, $body) === $known);
check('the same secret without whsec_ gives the same signature', verify('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $id, $ts, $known, $body, $now) === 'valid');
check('a body with one byte changed is a mismatch', verify($secret, $id, $ts, $known, '{"test": 2432232315}', $now) === 'mismatch');
check('the body encoded again as JSON is a mismatch', verify($secret, $id, $ts, $known, (string) json_encode(json_decode($body)), $now) === 'mismatch');
check('another webhook-id is a mismatch', verify($secret, 'msg_p5jXN8AQM9LWM0D4loKWxJel', $ts, $known, $body, $now) === 'mismatch');
check('another webhook-timestamp is a mismatch', verify($secret, $id, '1614265331', $known, $body, $now) === 'mismatch');
check('another secret is a mismatch', verify(LIVE_SIGNING_SECRET, $id, $ts, $known, $body, $now) === 'mismatch');

check('signed 300 s before the shop\'s clock: inside the window', verify($secret, $id, $ts, $known, $body, $now + 300) === 'valid');
check('signed 300 s after the shop\'s clock: inside the window', verify($secret, $id, $ts, $known, $body, $now - 300) === 'valid');
$difference = null;
$result     = WebhookSignature::verify($secret, $id, $ts, $known, $body, $now + 301, $difference);
check('signed 301 s before: outside the window, the clock difference told', $result === 'outside_window' && $difference === 301);
$result = WebhookSignature::verify($secret, $id, $ts, $known, $body, $now - 301, $difference);
check('signed 301 s after: outside the window, the clock difference told', $result === 'outside_window' && $difference === -301);
$result = WebhookSignature::verify($secret, $id, $ts, $known, $body, $now + 86400 * 365, $difference);
check('a year old: outside the window, and no signature is computed to say so', $result === 'outside_window' && $difference === 86400 * 365);

foreach ([
    'no webhook-id'           => [null, $ts, $known],
    'an empty webhook-id'     => ['', $ts, $known],
    'no webhook-timestamp'    => [$id, null, $known],
    'an empty timestamp'      => [$id, '', $known],
    'no webhook-signature'    => [$id, $ts, null],
    'an empty signature'      => [$id, $ts, ''],
    'a signature of spaces'   => [$id, $ts, '   '],
] as $what => [$i, $t, $s]) {
    $result = WebhookSignature::verify($secret, $i, $t, $s, $body, $now, $difference);
    check("$what: missing", $result === 'missing' && $difference === null);
}

foreach ([
    'a timestamp with a letter'              => ['16142653x0', $known],
    'a negative timestamp'                   => ['-1614265330', $known],
    'a timestamp with a fraction'            => ['1614265330.0', $known],
    'a timestamp of 13 digits'               => ['1614265330000', $known],
    'a timestamp with a space before it'     => [' 1614265330', $known],
    'a timestamp with a line break after it' => ["1614265330\n", $known],
    'a signature with no version'            => [$ts, substr($known, 3)],
    'a signature of v2 alone'                => [$ts, 'v2,' . substr($known, 3)],
    'a signature with = for its comma'       => [$ts, 'v1=' . substr($known, 3)],
    'a version in capitals'                  => [$ts, 'V1,' . substr($known, 3)],
] as $what => [$t, $s]) {
    $result = WebhookSignature::verify($secret, $id, $t, $s, $body, $now, $difference);
    check("$what: malformed", $result === 'malformed' && $difference === null);
}

check('two entries, the second right: valid', verify($secret, $id, $ts, "$wrong $known", $body, $now) === 'valid');
check('two entries, the first right: valid', verify($secret, $id, $ts, "$known $wrong", $body, $now) === 'valid');
check('two entries, neither right: mismatch', verify($secret, $id, $ts, "$wrong $wrong", $body, $now) === 'mismatch');
check('more spaces between the entries change nothing', verify($secret, $id, $ts, "  $wrong   $known  ", $body, $now) === 'valid');
check('a v2 entry is passed over, even one with the right value', verify($secret, $id, $ts, 'v2,' . substr($known, 3) . " $wrong", $body, $now) === 'mismatch');
check('a v2 entry beside the right v1 changes nothing', verify($secret, $id, $ts, "v2,anything $known", $body, $now) === 'valid');
check('a v1 entry with nothing after its comma is a mismatch', verify($secret, $id, $ts, 'v1,', $body, $now) === 'mismatch');

// A key whose base64 has + and /, so that its base64url (- and _, no padding) differs, as a secret made before the
// standard one is written.
$bytes     = "\xfb\xff\xfe\xfb\xff\xfe" . str_repeat("\x3e\x3f", 13);
$base64    = base64_encode($bytes);
$base64url = rtrim(strtr($base64, '+/', '-_'), '=');
check('the base64url key for this check has - and _ in it', strpbrk($base64url, '-_') !== false && strlen($bytes) === 32);
check('a base64url secret, with whsec_ or not, is the key of its bytes', WebhookSignature::key('whsec_' . $base64url) === $bytes
    && WebhookSignature::key($base64url) === $bytes && WebhookSignature::key('whsec_' . $base64) === $bytes);
check('a webhook signed with a base64url secret is valid', verify('whsec_' . $base64url, $id, $ts, sign('whsec_' . $base64, $id, $ts, $body), $body, $now) === 'valid');
check('a secret that is not base64 is its own text, whsec_ and all', WebhookSignature::key('whsec_not*base64!') === 'whsec_not*base64!');
check('a webhook signed with such a secret\'s whole text is valid', verify('whsec_not*base64!', $id, $ts,
    'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$body", 'whsec_not*base64!', true)), $body, $now) === 'valid');
check('and one signed with its text after whsec_ is a mismatch', verify('whsec_not*base64!', $id, $ts,
    'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$body", 'not*base64!', true)), $body, $now) === 'mismatch');
check('a secret that is whsec_ alone is its own text', WebhookSignature::key('whsec_') === 'whsec_');

$parity = true;

foreach ([$secret, 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'whsec_' . $base64url, $base64url, 'whsec_' . $base64, 'whsec_not*base64!',
    'whsec_', 'whsec_abc', 'whsec_abcde', 'whsec_YWJj', 'whsec_YW Jj', LIVE_SIGNING_SECRET] as $candidate) {
    $parity = $parity && WebhookSignature::key($candidate) === standardKey($candidate);
}

check('the key is what PaymentHood\'s GetStandardKey gives, for every kind of secret above', $parity);

$headers = ['HTTP_WEBHOOK_ID' => 'id-s', 'HTTP_WEBHOOK_TIMESTAMP' => '1', 'HTTP_WEBHOOK_SIGNATURE' => 'v1,s'];
check('the headers are read from $_SERVER', WebhookSignature::readHeaders($headers, [])
    === ['id' => 'id-s', 'timestamp' => '1', 'signature' => 'v1,s']);
check('and from getallheaders(), in any case, where $_SERVER lacks them', WebhookSignature::readHeaders(['HTTP_WEBHOOK_ID' => ''],
    ['Webhook-Id' => 'id-a', 'WEBHOOK-TIMESTAMP' => '2', 'webhook-signature' => 'v1,a'])
    === ['id' => 'id-a', 'timestamp' => '2', 'signature' => 'v1,a']);
check('$_SERVER goes first', WebhookSignature::readHeaders($headers, ['webhook-id' => 'id-a'])['id'] === 'id-s');
check('a header that is not there is null', WebhookSignature::readHeaders([], ['X-Other' => 'x'])
    === ['id' => null, 'timestamp' => null, 'signature' => null]);

// ---------------------------------------------------------------------------------------------------------------------
section('The webhook: the bearer token, then the signature, then the order');

$hook = '{"paymentId":91,"referenceId":"' . ORDER_A . '","paymentState":"Captured"}';

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook);
check('a webhook with the sandbox app\'s token and signature is taken: the order is settled from the API', $state['status'] === 200
    && asked($state, 'GET', '/api/apps/sandboxapp/payments/referenceId:' . ORDER_A) && stateOf($state, ORDER_A) === 1
    && count($state['history']) === 1 && json_decode($state['output'], true) === ['received' => true, 'order_id' => ORDER_A, 'result' => 'changed']
    && logsWith($state, 'signature') === [] && clean($state));

$time  = (string) time();
$state = webhook(['HTTP_AUTHORIZATION' => 'Bearer ' . SANDBOX_TOKEN], $hook, ['allHeaders' => [
    'Webhook-Id'        => 'msg_fromgetallheaders',
    'WEBHOOK-TIMESTAMP' => $time,
    'webhook-signature' => sign(SANDBOX_SIGNING_SECRET, 'msg_fromgetallheaders', $time, $hook),
]]);
check('the signature headers are found by getallheaders() too, in any case', $state['status'] === 200 && stateOf($state, ORDER_A) === 1 && clean($state));

foreach ([
    'signed with the live app\'s secret, in sandbox mode' => [signedHeaders(LIVE_SIGNING_SECRET, $hook), $hook, 'mismatch'],
    'a body changed after it was signed'                  => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook), str_replace('Captured', 'Refunded', $hook), 'mismatch'],
    'the token alone, no signature'                       => [['HTTP_AUTHORIZATION' => 'Bearer ' . SANDBOX_TOKEN], $hook, 'missing'],
    'no webhook-id'                                       => [array_diff_key(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), ['HTTP_WEBHOOK_ID' => 1]), $hook, 'missing'],
    'a timestamp that is no number'                       => [['HTTP_WEBHOOK_TIMESTAMP' => 'yesterday'] + signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, 'malformed'],
    'a signature of another version alone'                => [['HTTP_WEBHOOK_SIGNATURE' => 'v2,' . base64_encode(str_repeat('x', 32))] + signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, 'malformed'],
    'signed 400 s ago'                                    => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook, time() - 400), $hook, 'outside_window'],
    'signed 400 s ahead'                                  => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook, time() + 400), $hook, 'outside_window'],
    'a wrong signature on a body that is no JSON'         => [signedHeaders(LIVE_SIGNING_SECRET, 'not json'), 'not json', 'mismatch'],
] as $what => [$server, $sent, $reason]) {
    $state = webhook($server, $sent);
    check("$what: refused (401, $reason) before any order is asked for, read or changed", refusedWebhook($state, $reason));

    if ($reason === 'outside_window') {
        $line = logsWith($state, 'Webhook rejected - signature')[0] ?? '';
        check("$what: the log line tells the clock difference", preg_match('/minus the signed time is (-?\d+) s/', $line, $match) === 1
            && abs(abs((int) $match[1]) - 400) <= 2);
    }

    if ($reason === 'mismatch') {
        check("$what: the log line says a rotated secret does this until the shop connects again",
            str_contains(logsWith($state, 'Webhook rejected - signature')[0] ?? '', 'rotated'));
    }
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook, null, LIVE_TOKEN), $hook);
check('the live app\'s token in sandbox mode: refused by the token, before the signature', $state['status'] === 401
    && count(logsWith($state, 'invalid token')) === 1 && logsWith($state, 'signature') === [] && $state['httpCalls'] === []
    && $state['orderLoads'] === [] && clean($state));

$live = ['params' => ['sandbox' => '0'] + PARAMS, 'http' => [['GET', '/api/apps/liveapp/payments/referenceId:' . ORDER_A, 200, CAPTURED]]];
$state = webhook(signedHeaders(LIVE_SIGNING_SECRET, $hook, null, LIVE_TOKEN), $hook, $live);
check('in live mode the live app\'s token and secret are the ones checked', $state['status'] === 200 && stateOf($state, ORDER_A) === 1 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook, null, LIVE_TOKEN), $hook, $live);
check('and a webhook signed with the sandbox app\'s secret is refused there', refusedWebhook($state, 'mismatch'));

$carriedOver = ['connection' => ['sandbox_webhook_signing_secret' => '', 'live_webhook_signing_secret' => ''] + CONNECTION];
$state       = webhook(['HTTP_AUTHORIZATION' => 'Bearer ' . SANDBOX_TOKEN], $hook, $carriedOver);
check('no signing secret stored (a connection carried over): the token alone lets it in', $state['status'] === 200
    && stateOf($state, ORDER_A) === 1 && clean($state));
check('and the log says signatures are not checked, and that connecting again fetches the secret', count(logsWith($state,
    'Webhook signature not checked - no signing secret is stored for the sandbox app')) === 1
    && count(logsWith($state, 'Connecting again (Connect to another project, the same project) fetches the secret')) === 1);
$state = webhook(['HTTP_AUTHORIZATION' => 'Bearer ' . LIVE_TOKEN], $hook, $carriedOver);
check('but never without its token', $state['status'] === 401 && $state['orderLoads'] === [] && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, ''), '');
check('a signed webhook with no body: past the signature, refused for its body', $state['status'] === 400
    && count(logsWith($state, 'empty body')) === 1 && $state['orderLoads'] === [] && clean($state));

// ---------------------------------------------------------------------------------------------------------------------
section('The order\'s proof (OrderProof, pure)');

$proofA = OrderProof::make(ORDER_A, TOKEN_A, SITE_SECRET);
check('the proof is the HMAC-SHA256, in hex, of "paymenthood-order|id|token" keyed with the site\'s secret',
    $proofA === hash_hmac('sha256', 'paymenthood-order|' . ORDER_A . '|' . TOKEN_A, SITE_SECRET) && preg_match('/^[0-9a-f]{64}$/D', $proofA) === 1);
check('the right proof is valid', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, $proofA) === 'valid');
check('with one character changed it is wrong', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, substr($proofA, 0, -1) . ($proofA[63] === '0' ? '1' : '0')) === 'wrong');
check('in capitals it is wrong', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, strtoupper($proofA)) === 'wrong');
check('another order\'s proof is wrong', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, proof(ORDER_B)) === 'wrong');
check('one made with another token of the order is wrong', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, proof(ORDER_A, TOKEN_B)) === 'wrong');
check('one made with another site\'s secret is wrong', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, proof(ORDER_A, TOKEN_A, 'another-site')) === 'wrong');
check('no proof is missing', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, '') === 'missing'
    && OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, null) === 'missing');
check('a proof that is no text is missing', OrderProof::check(ORDER_A, TOKEN_A, SITE_SECRET, [$proofA]) === 'missing');
check('a site without a secret takes no proof', OrderProof::check(ORDER_A, TOKEN_A, '', proof(ORDER_A, TOKEN_A, '')) === 'no_site_secret');
check('an order without a token takes none', OrderProof::check(ORDER_A, '', SITE_SECRET, proof(ORDER_A, '')) === 'no_order_token');
check('and none is made without the site\'s secret, the order\'s token or its id', OrderProof::make(ORDER_A, TOKEN_A, '') === ''
    && OrderProof::make(ORDER_A, '', SITE_SECRET) === '' && OrderProof::make('', TOKEN_A, SITE_SECRET) === '');

// ---------------------------------------------------------------------------------------------------------------------
section('The pre-payment card: its pay button carries the order\'s proof');

$state   = prePaymentCard();
$payLink = linkOf((string) (layout($state, 'prepayment')['html'] ?? ''), 'id="ph_pay_btn"');
check('the button is the pay action for the order, with its proof and nothing of J2Commerce\'s hash', queryOf($payLink) === payQuery()
    && str_starts_with($payLink, World::BASE . 'index.php?') && clean($state));

foreach ([
    'a site with no secret'   => [['siteSecret' => ''], 'the site has no secret'],
    'an order with no token'  => [['orders' => orders(5, '')], 'the order has no token'],
] as $what => [$more, $reason]) {
    $state = prePaymentCard($more);
    check("$what: no link is made, the card says the payment is unavailable, and the log says why, as an error",
        layout($state, 'prepayment') === null && layout($state, 'postpayment') !== null
        && str_contains((string) (layout($state, 'postpayment')['service_card'] ?? ''), 'SERVICE_UNAVAILABLE')
        && count(errorsWith($state, 'Pre-payment: no payment link can be made - ' . $reason . '. orderId=' . ORDER_A)) === 1
        && $state['httpCalls'] === [] && clean($state));
}

// ---------------------------------------------------------------------------------------------------------------------
section('A buyer\'s request without the proof of its order does nothing');

$withoutProof = [
    'no proof'                                        => [['order_id' => ORDER_A], 'the proof is missing'],
    'an empty proof'                                  => [['order_id' => ORDER_A, 'ph_proof' => ''], 'the proof is missing'],
    'a wrong proof'                                   => [['order_id' => ORDER_A, 'ph_proof' => WRONG_PROOF], 'the proof is wrong'],
    'another order\'s proof'                          => [['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_B)], 'the proof is wrong'],
    'its proof in parts'                              => [['order_id' => ORDER_A, 'ph_proof' => [proof(ORDER_A)]], 'the proof is missing'],
    'J2Commerce\'s hash alone, as before this change' => [['order_id' => ORDER_A, 'hash' => j2commerceHash(ORDER_A)], 'the proof is missing'],
    'no order named'                                  => [['ph_proof' => proof(ORDER_A)], 'no such order'],
    'an order that is not there'                      => [['order_id' => NO_ORDER, 'ph_proof' => proof(ORDER_A)], 'no such order'],
    'an order paid otherwise, with its proof'         => [['order_id' => ORDER_C, 'ph_proof' => proof(ORDER_C)], 'not an order of this payment method'],
];

foreach ($withoutProof as $what => [$query, $reason]) {
    $orderId = (string) ($query['order_id'] ?? '');
    // A visitor's mistake is a warning, not one of the shop's errors.
    $logged  = static function (array $state, string $page) use ($reason, $orderId): bool {
        return count(logsWith($state, 'Buyer ' . $page . ' refused - ' . $reason . '. orderId=' . $orderId)) === 1
            && errorsWith($state, 'refused') === [];
    };

    $state = pay($query, ['http' => [['POST', 'hosted-page', 200, '{"redirectUrl":"https://checkout.example/pay"}']]]);
    check("pay, $what: the neutral page with 403, no payment made, nothing changed", refused($state, $orderId) && $logged($state, 'pay'));

    foreach (['' => 'the return', 'display' => 'the result page', 'process' => 'paction=process', 'callback' => 'paction=callback'] as $paction => $page) {
        $state = buyerPage(($paction === '' ? [] : ['paction' => $paction]) + $query);
        check("$page, $what: the neutral page with 403, nothing of the order shown or asked for", refused($state, $orderId)
            && !str_contains($state['output'], '25.00') && $logged($state, 'result page'));
    }

    $state = buyerPage(['paction' => 'cancel'] + $query);
    check("the cancel, $what: the neutral page with 403, the order not cancelled", refused($state, $orderId)
        && ($orderId === '' || stateOf($state, $orderId) === (int) (orders()[$orderId]['order_state_id'] ?? -1)) && $logged($state, 'cancel'));
}

$state = buyerPage(['paction' => 'display', 'ph_error' => 'inactive', 'order_id' => ORDER_A]);
check('the "inactive" page is checked first too', refused($state, ORDER_A));

foreach ([
    'a site with no secret'  => [['siteSecret' => ''], proof(ORDER_A, TOKEN_A, ''), 'the site has no secret, so no proof can be checked'],
    'an order with no token' => [['orders' => orders(5, '')], proof(ORDER_A, ''), 'the order has no token, so no proof can be checked'],
] as $what => [$more, $madeWithout, $reason]) {
    $pages = [
        'pay'         => pay(['order_id' => ORDER_A, 'ph_proof' => $madeWithout], $more),
        'result page' => buyerPage(['order_id' => ORDER_A, 'ph_proof' => $madeWithout], $more),
        'cancel'      => buyerPage(['paction' => 'cancel', 'order_id' => ORDER_A, 'ph_proof' => $madeWithout], $more),
    ];

    foreach ($pages as $page => $state) {
        check("$what: the $page refuses every proof (fail closed), and the log says why, as an error", refused($state, ORDER_A)
            && count(errorsWith($state, 'Buyer ' . $page . ' refused - ' . $reason . '. orderId=' . ORDER_A)) === 1);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
section('The buyer\'s links do not depend on the session, nor on J2Commerce\'s hash');

$hosted = ['POST', '/api/apps/sandboxapp/payments/hosted-page', 200, '{"redirectUrl":"https://checkout.paymenthood.example/pay?appId=sandboxapp&paymentKey=k-91","paymentId":91}'];

foreach (['with no session at all' => '', 'in another browser\'s session' => OTHER_SESSION] as $what => $session) {
    $state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['session' => $session, 'http' => [$hosted]]);
    check("the pay link, $what: the payment is made and the buyer sent to PaymentHood", $state['ended'] === 'exit'
        && str_starts_with(redirectOf($state), 'https://checkout.paymenthood.example/pay?') && stateOf($state, ORDER_A) === 4 && clean($state));

    foreach (['' => 'the return', 'display' => 'the result page', 'process' => 'paction=process', 'callback' => 'paction=callback'] as $paction => $page) {
        $state = buyerPage(pageQuery($paction), ['session' => $session, 'orders' => orders(4)]);
        check("$page, $what: taken, the order settled from the API and shown", $state['ended'] === 'returned' && $state['status'] !== 403
            && asked($state, 'GET', 'referenceId:' . ORDER_A) && stateOf($state, ORDER_A) === 1
            && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), '25.00') && clean($state));
    }

    $state = buyerPage(pageQuery('display', 'create_failed'), ['session' => $session]);
    $retry = linkOf((string) (layout($state, 'postpayment')['service_card'] ?? ''), 'class="phrc-err-retry"');
    check("the retry, $what: the pay action with the proof", queryOf($retry) === payQuery() && clean($state));

    $state = buyerPage(pageQuery('cancel'), ['session' => $session]);
    check("the cancel, $what: the order, which waits for payment, is cancelled", stateOf($state, ORDER_A) === 6
        && count($state['history']) === 1 && clean($state));
}

// ---------------------------------------------------------------------------------------------------------------------
section('The pay action with the proof: every address it sends the buyer to carries the proof');

$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => [$hosted]]);
$sent   = json_decode((string) ($state['httpCalls'][0]['body'] ?? ''), true);
$return = (string) ($sent['returnUrl'] ?? '');
check('the hosted payment is made, and the buyer sent to PaymentHood', $state['ended'] === 'exit'
    && redirectOf($state) === 'https://checkout.paymenthood.example/pay?appId=sandboxapp&paymentKey=k-91' && clean($state));
check('the order is pending from then on', stateOf($state, ORDER_A) === 4);
check('the address PaymentHood sends the buyer back to is the result page, with the order\'s proof', queryOf($return) === pageQuery()
    && str_starts_with($return, World::BASE . 'index.php?'));

$state = buyerPage(queryOf($return), ['orders' => orders(4), 'session' => '']);
check('that address is taken, in no session too: the result page asks the API, settles the order and shows it', $state['ended'] === 'returned'
    && $state['status'] !== 403 && asked($state, 'GET', 'referenceId:' . ORDER_A) && stateOf($state, ORDER_A) === 1
    && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), '25.00') && clean($state));

foreach ([
    'the app is inactive'        => [[['POST', 'hosted-page', 400, '{"TypeName":"AppInactiveException"}']], 'inactive'],
    'the order is paid already'  => [[['POST', 'hosted-page', 400, '{"TypeName":"DuplicateReferenceIdException"}'], ['GET', 'referenceId:' . ORDER_A, 200, CAPTURED]], ''],
    'the payment cannot be made' => [[['POST', 'hosted-page', 500, 'oops']], 'create_failed'],
] as $what => [$answers, $phError]) {
    $state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => $answers]);
    $target = queryOf(redirectOf($state));
    check("$what: the buyer goes to the result page, with the order's proof", $state['ended'] === 'exit'
        && $target === pageQuery('display', $phError) && clean($state));

    $page = buyerPage($target, ['session' => '']);
    check("$what: and that page takes the address, in no session too", $page['ended'] === 'returned' && $page['status'] !== 403 && clean($page));
}

$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['connection' => ['sandbox_app_id' => ''] + CONNECTION]);
$target = queryOf(redirectOf($state));
check('a shop that is not connected: the buyer goes to the cancel page, with the proof, and no payment is made', $state['ended'] === 'exit'
    && $target === pageQuery('cancel') && $state['httpCalls'] === [] && clean($state));
$state = buyerPage($target);
check('and that page takes the address and cancels the order, which waits for payment', stateOf($state, ORDER_A) === 6
    && count($state['history']) === 1 && clean($state));

// ---------------------------------------------------------------------------------------------------------------------
section('The cancel, with the proof, cancels only an order still waiting for payment');

foreach ([5 => 'New', 4 => 'Pending'] as $status => $name) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders($status)]);
    check("an order that is $name is cancelled, with a line in its history", stateOf($state, ORDER_A) === 6
        && $state['history'] === [['order_id' => ORDER_A, 'comment' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_HISTORY_CANCELLED', 'order_state_id' => 6]]
        && (layout($state, 'message')['message'] ?? '') === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CANCELLED_BY_BUYER' && clean($state));
}

foreach ([1 => 'Confirmed (paid)', 2 => 'Processed', 3 => 'Failed (refunded or disputed too)', 6 => 'Cancelled already', 7 => 'Shipped', 8 => 'Delivered'] as $status => $name) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders($status)]);
    check("an order that is $name is left as it is", stateOf($state, ORDER_A) === $status && $state['orderWrites'] === []
        && $state['history'] === [] && (layout($state, 'message')['message'] ?? '') === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST'
        && clean($state));
}

$state = buyerPage(pageQuery('cancel'), ['orders' => orders(1), 'params' => ['payment_status_pending' => '1'] + PARAMS]);
check('a pending status that is the paid status too is never cancelled', stateOf($state, ORDER_A) === 1 && $state['orderWrites'] === []);

// ---------------------------------------------------------------------------------------------------------------------
section('What a visitor\'s address says is logged cleaned only');

$forged = ['paction' => "display\r\nERROR forged-paction", 'order_id' => ORDER_A . "\nERROR forged-order", 'ph_error' => "inactive\nERROR forged-error"];
$state  = buyerPage($forged + ['ph_proof' => proof(ORDER_A)]);
check('the dispatch line has the id\'s digits and a short [a-z_] word, nothing else', logsWith($state, 'PostPayment dispatch:')
    === ['PostPayment dispatch: paction="displayerrorforgedpaction" order_id="' . ORDER_A . '"']);
check('so has the error line', logsWith($state, 'PostPayment ERROR branch') === ['PostPayment ERROR branch (showing "Invalid payment request"): '
    . 'unexpected paction="displayerrorforgedpaction" order_id="' . ORDER_A . '" ph_error="inactiveerrorforgederror"']);
check('and no line of that request breaks into another', preg_grep('/[\r\n]/', $state['logs']) === [] && clean($state));

$state = buyerPage(['paction' => ['cancel'], 'order_id' => [ORDER_A], 'ph_error' => ['x']]);
check('values in parts are no paction, no order and no word, and make PHP say nothing', logsWith($state, 'PostPayment dispatch:')
    === ['PostPayment dispatch: paction="invalid" order_id=""'] && count(logsWith($state, 'ph_error=""')) === 1 && clean($state));

$state = pay(['order_id' => ORDER_A . "\nWARNING forged line", 'ph_proof' => proof(ORDER_A)]);
check('the refusal\'s line has the id\'s digits alone too', refused($state, '')
    && logsWith($state, 'Buyer pay refused') === ['Buyer pay refused - no such order. orderId=' . ORDER_A] && preg_grep('/[\r\n]/', $state['logs']) === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written to the log');

$secrets = [SANDBOX_SIGNING_SECRET, LIVE_SIGNING_SECRET, substr(SANDBOX_SIGNING_SECRET, 6), substr(LIVE_SIGNING_SECRET, 6),
    SANDBOX_TOKEN, LIVE_TOKEN, 'sandbox.api.key', 'live.api.key', SITE_SECRET, TOKEN_A, TOKEN_B, TOKEN_C,
    $hook, 'msg_2Kx9Qp7Lm3VtW8sN', 'msg_fromgetallheaders',
    proof(ORDER_A), proof(ORDER_B), proof(ORDER_C), proof(ORDER_A, TOKEN_A, ''), proof(ORDER_A, ''), WRONG_PROOF, j2commerceHash(ORDER_A)];
$found = [];

foreach ($logs as $line) {
    foreach ($secrets as $value) {
        if (str_contains($line, $value)) {
            $found[] = substr($value, 0, 12) . '...';
        }
    }

    // A signature's value, whatever it was: "v1," followed by base64.
    if (preg_match('/v1,[A-Za-z0-9+\/]{8}/', $line) === 1) {
        $found[] = 'a v1 signature';
    }
}

check(sprintf('no log line holds a secret, a token, a key, a proof, a header\'s value or a webhook\'s body (%d lines)', count($logs))
    . ($found === [] ? '' : ': found ' . implode(', ', array_unique($found))), $found === [] && count($logs) > 50);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
