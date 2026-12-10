<?php
// Plain-PHP checks for the connect, the payment events of PaymentHood's merchant API v2 (their app, token and signature,
// Standard Webhooks, and what a payment's state does to its order), the pay action, and the buyer's pages, which act on
// the order of their address only with that order's proof. No Joomla, no J2Commerce, no network:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// Joomla and J2Commerce are replaced by the stand-ins in tests/support/fake-joomla.php, and PaymentHood by the answers
// each case gives. So these check the plugin's own decisions, and not what Joomla and J2Commerce do around them:
// com_ajax, checkout.confirmPayment and its own gate for a gateway's return, the session.

use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\CurrencyDecimals;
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
require __DIR__ . '/../src/Service/CurrencyDecimals.php';
require __DIR__ . '/../src/Service/ApiClient.php';
require __DIR__ . '/../src/Service/OrderProof.php';
require __DIR__ . '/../src/Service/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';
require __DIR__ . '/../src/Field/SetupbuttonField.php';
require __DIR__ . '/../src/Field/ProvidersField.php';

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

// The two apps of the connected project: their ids, shops and keys of the merchant API v2, PaymentHood's signing secret
// of each, and the plugin's own token of each, which its events carry.
const SANDBOX_APP            = 'sandboxapp';
const LIVE_APP               = 'liveapp';
const SANDBOX_KEY            = 'ph_sandbox_Q2hlY2tLZXlTYW5kYm94MDAwMDE';
const LIVE_KEY               = 'ph_live_Q2hlY2tLZXlMaXZlMDAwMDAwMDAwMDE';
const SANDBOX_SHOP           = '0b9c2d4e-5f60-4a1b-8c2d-3e4f5a6b7c8d';
const LIVE_SHOP              = '1c0d3e5f-6071-4b2c-9d3e-4f5a6b7c8d9e';
const SANDBOX_TOKEN          = 'aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11';
const LIVE_TOKEN             = 'bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22';
const SANDBOX_SIGNING_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
const LIVE_SIGNING_SECRET    = 'whsec_bGl2ZSBhcHAgc2lnbmluZyBrZXksIDMyIGJ5dGVzISE=';

// What an earlier version stored: tokens of the merchant API v1, which this one never sends.
const V1_SANDBOX_TOKEN = 'eyJhbGciOiJIUzI1NiJ9.djEtc2FuZGJveC10b2tlbg.c2lnbmF0dXJl';
const V1_LIVE_TOKEN    = 'eyJhbGciOiJIUzI1NiJ9.djEtbGl2ZS10b2tlbg.c2lnbmF0dXJl';

const PAYMENT_ID  = '06ABQ3Z1M8K2XRWD';
const SESSION_URL = 'https://checkout-api.paymenthood.example/api/sessions/the-payers-secret-link-7Hk2';
const EVENTS_URL  = 'https://shop.example/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook';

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
    'site_url'                       => 'https://shop.example/',
    'sandbox_app_id'                 => SANDBOX_APP,
    'sandbox_token'                  => SANDBOX_KEY,
    'sandbox_shop_id'                => SANDBOX_SHOP,
    'sandbox_webhook_signing_secret' => SANDBOX_SIGNING_SECRET,
    'sandbox_webhook_secret'         => SANDBOX_TOKEN,
    'live_app_id'                    => LIVE_APP,
    'live_token'                     => LIVE_KEY,
    'live_shop_id'                   => LIVE_SHOP,
    'live_webhook_signing_secret'    => LIVE_SIGNING_SECRET,
    'live_webhook_secret'            => LIVE_TOKEN,
    'sandbox_subscribed'             => '1',
    'live_subscribed'                => '1',
];

/** A connection 1.1.0 stored: no shops, and tokens of v1. */
const V1_CONNECTION = ['sandbox_token' => V1_SANDBOX_TOKEN, 'live_token' => V1_LIVE_TOKEN, 'sandbox_shop_id' => '', 'live_shop_id' => '']
    + CONNECTION;

/** A payment nobody paid yet, as a create answers it. */
const OPEN = ['status' => 'created', 'capturedAmount' => null, 'readyForFulfillment' => false, 'gateway' => null, 'fees' => null];

// J2Commerce's default statuses: 1 Confirmed, 2 Processed, 3 Failed, 4 Pending, 5 New, 6 Cancelled, 7 Shipped, 8 Delivered.
function orders(int $stateOfA = 5, string $tokenOfA = TOKEN_A, int $userOfA = 0): array
{
    $order = static function (string $id, string $method, string $email, string $total, int $state, string $token, int $user): array {
        return [
            'order_id'            => $id,
            'orderpayment_type'   => $method,
            'user_email'          => $email,
            'token'               => $token,
            'order_total'         => $total,
            'currency_code'       => 'USD',
            'order_state_id'      => $state,
            'created_on'          => '2026-11-28 10:00:00',
            'order_tax'           => '0',
            'order_shipping'      => '0',
            'order_discount'      => '0',
            'user_id'             => $user,
            'transaction_id'      => '',
            'transaction_status'  => '',
            'transaction_details' => '',
        ];
    };

    return [
        ORDER_A => $order(ORDER_A, ELEMENT, 'buyer.a@example.com', '25.00000', $stateOfA, $tokenOfA, $userOfA),
        ORDER_B => $order(ORDER_B, ELEMENT, 'buyer.b@example.com', '40.00000', 5, TOKEN_B, 0),
        ORDER_C => $order(ORDER_C, 'payment_cash', 'buyer.c@example.com', '12.00000', 5, TOKEN_C, 0),
    ];
}

/**
 * Order A with the payment bound to it, of the app named, what its history last told of it, and the revision of it the
 * order took ('' for none told, as a binding of the pay action can be).
 */
function recorded(int $state, string $paymentId = PAYMENT_ID, string $appId = SANDBOX_APP, string $summary = 'created',
    string $revision = ''): array
{
    $orders = orders($state);

    $orders[ORDER_A]['transaction_id']      = $paymentId;
    $orders[ORDER_A]['transaction_status']  = $summary;
    $orders[ORDER_A]['transaction_details'] = json_encode(['paymenthood' => ['appId' => $appId, 'paymentId' => $paymentId]
        + ($revision !== '' ? ['revision' => $revision] : [])]);

    return $orders;
}

/** The revision of order A's binding, as a request left it ('' for none). */
function revisionOfA(array $state): string
{
    $details = json_decode((string) ($state['orders'][ORDER_A]['transaction_details'] ?? ''), true);

    return (string) ($details['paymenthood']['revision'] ?? '');
}

/** The floor of order A's binding: the newest revision a request saw and could not take ('' for none). */
function floorOfA(array $state): string
{
    $details = json_decode((string) ($state['orders'][ORDER_A]['transaction_details'] ?? ''), true);

    return (string) ($details['paymenthood']['floor'] ?? '');
}

/** A payment of the merchant API v2, order A's, captured and ready to fulfil unless changed. */
function payment(array $changes = []): array
{
    return array_replace([
        'paymentId'           => PAYMENT_ID,
        'referenceId'         => ORDER_A,
        'status'              => 'captured',
        'amount'              => ['value' => '25.00', 'currency' => 'USD'],
        'capturedAmount'      => ['value' => '25.00', 'currency' => 'USD'],
        'refundedAmount'      => null,
        'dispute'             => null,
        'captureMode'         => 'automatic',
        'customer'            => ['customerId' => '42'],
        'order'               => ['id' => ORDER_A, 'description' => 'Order ' . ORDER_A],
        'review'              => ['status' => 'notRequired', 'reasons' => []],
        'pendingOperation'    => null,
        'lastOperationResult' => null,
        'failureReason'       => null,
        'readyForFulfillment' => true,
        'revision'            => '639010134724410000',
        'profileId'           => 'b6c1e0a2-1d2e-4f3a-8b4c-5d6e7f8a9b0c',
        'gateway'             => ['type' => 'Stripe', 'transactionId' => 'pi_3Q2hlY2s'],
        'fees'                => [
            'appFee'              => ['value' => '0.25', 'currency' => 'USD'],
            'providerFee'         => ['value' => '1.03', 'currency' => 'USD'],
            'net'                 => ['value' => '23.72', 'currency' => 'USD'],
            'isProviderFeeActual' => false,
        ],
        'createTime'          => '2026-12-02T10:00:00Z',
        'updateTime'          => '2026-12-02T10:01:00Z',
        'expireTime'          => null,
    ], $changes);
}

function paymentJson(array $changes = []): string
{
    return json_encode(payment($changes));
}

/**
 * PaymentHood's answers about order A's payment, of the app named: its list by the order's reference, and its read by its
 * id (which applyPayment makes again under the order's lock).
 */
function paymentAnswers(array $changes = [], string $app = SANDBOX_APP): array
{
    return [
        ['GET', '/v2/apps/' . $app . '/payments?referenceId=' . ORDER_A, 200, listJson(payment($changes))],
        ['GET', '/v2/apps/' . $app . '/payments/' . PAYMENT_ID, 200, paymentJson($changes)],
    ];
}

/** A page of the payments list. */
function listJson(array ...$payments): string
{
    return json_encode(['payments' => $payments, 'nextPageToken' => null]);
}

/** A checkout session, as its create answers it. */
function sessionJson(): string
{
    return json_encode(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => SESSION_URL, 'status' => 'open',
        'createTime' => '2026-12-02T10:00:00Z', 'expireTime' => '2026-12-03T10:00:00Z']);
}

/** A refusal of the merchant API v2: a problem (RFC 9457). */
function problem(int $status, string $code, ?string $detail = null): string
{
    return json_encode(['type' => 'https://paymenthood.com/developer/v2/#errors', 'title' => 'Refused', 'status' => $status,
        'detail' => $detail, 'instance' => '/v2/apps/' . SANDBOX_APP . '/payments', 'code' => $code, 'traceId' => '00-4bf92f35-01']);
}

/** A payment event, as PaymentHood posts it: a CloudEvent of the app named, with the payment's id. */
function event(string $app = SANDBOX_APP, string $type = 'payment.updated', ?array $data = null): string
{
    return json_encode([
        'specversion'     => '1.0',
        'id'              => '5f0c7f6e-2a8e-4c86-9a8c-0f1d4a0c2f11',
        'source'          => '/v2/apps/' . $app,
        'type'            => $type,
        'subject'         => 'payments/' . PAYMENT_ID,
        'time'            => '2026-12-02T10:01:00.0000000Z',
        'datacontenttype' => 'application/json',
        'data'            => $data ?? ['paymentId' => PAYMENT_ID, 'revision' => '639010134724410000'],
    ], JSON_UNESCAPED_SLASHES);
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
$calls    = [];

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
    global $logs, $calls;

    $case += [
        'method'     => 'onAjaxPaymentHood',
        'eventName'  => 'onAjaxPaymentHood',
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
        'history' => [], 'layouts' => [], 'dbWrites' => [], 'messages' => [], 'sessionData' => [], 'locks' => [],
        'transactions' => [], 'dbWritesAt' => [], 'result' => null, 'redirect' => null, 'historyOutside' => 0, 'userState' => []];
    $logs  = array_merge($logs, $state['logs']);
    $calls = array_merge($calls, $state['httpCalls']);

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
    return callTo($state, $method, $part) !== null;
}

/** The first call of this method to an address with this part in it, or null. */
function callTo(array $state, string $method, string $part): ?array
{
    foreach ($state['httpCalls'] as $call) {
        if ($call['method'] === $method && str_contains($call['url'], $part)) {
            return $call;
        }
    }

    return null;
}

/** The calls of this method, in their order. */
function callsOf(array $state, string $method): array
{
    return array_values(array_filter($state['httpCalls'], static function (array $call) use ($method): bool {
        return $call['method'] === $method;
    }));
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

/**
 * A column a request wrote to the plugin's row of #__extensions, decoded, as its last write left it (or the write named):
 * [] where it wrote none, null for no JSON.
 */
function written(array $state, string $column, ?int $write = null): ?array
{
    $found = [];

    foreach ($state['dbWrites'] as $sets) {
        foreach ($sets as $set) {
            if (preg_match("/^`" . $column . "` = '(.*)'$/s", $set, $match) === 1) {
                $data    = json_decode(str_replace("''", "'", $match[1]), true);
                $found[] = is_array($data) ? $data : null;
            }
        }
    }

    return $found === [] ? [] : ($write === null ? end($found) : ($found[$write] ?? []));
}

/** The connection a request stored: the JSON its last write (or the write named) put in custom_data. Null for none. */
function storedConnection(array $state, ?int $write = null): ?array
{
    $data = written($state, 'custom_data', $write);

    return is_array($data['connection'] ?? null) ? $data['connection'] : null;
}

/** The order's payment record, as a request left it on order A: [transaction_id, its app, transaction_status]. */
function recordOfA(array $state): array
{
    $order   = $state['orders'][ORDER_A] ?? [];
    $details = json_decode((string) ($order['transaction_details'] ?? ''), true);

    return [(string) ($order['transaction_id'] ?? ''), (string) ($details['paymenthood']['appId'] ?? ''),
        (string) ($order['transaction_status'] ?? '')];
}

/**
 * Whether every status change of the request was made under the order's row lock, in a transaction it committed, its
 * history's lines written in that transaction.
 */
function locked(array $state, string $orderId = ORDER_A): bool
{
    return in_array($orderId, $state['locks'], true) && $state['transactions'] !== []
        && !in_array('rollback', $state['transactions'], true) && $state['historyOutside'] === 0
        && count(array_keys($state['transactions'], 'start', true)) === count(array_keys($state['transactions'], 'commit', true));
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

/** A payment event posted to the plugin's events address; PaymentHood answers the payment's read with order A's. */
function webhook(array $server, string $body, array $more = []): array
{
    return request($more + [
        'query'  => ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'j2commerce', 'format' => 'raw', 'action' => 'webhook'],
        'server' => $server,
        'body'   => $body,
        'http'   => [['GET', '/v2/apps/' . SANDBOX_APP . '/payments/' . PAYMENT_ID, 200, paymentJson()]],
    ]);
}

/** The headers of an event PaymentHood sends: the app's token, and its signature made with the secret given. */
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

/** An event refused before anything of it is acted on: its status, no call, no order read or changed, its log line. */
function refusedEvent(array $state, int $status, string $logLine): bool
{
    return $state['status'] === $status && $state['ended'] === 'close'
        && $state['httpCalls'] === [] && $state['orderLoads'] === [] && $state['orderWrites'] === [] && $state['history'] === []
        && count(logsWith($state, $logLine)) === 1 && clean($state);
}

/** An event refused for its signature: 401, and one log line with the reason. */
function refusedWebhook(array $state, string $reason): bool
{
    return refusedEvent($state, 401, 'Webhook rejected - signature ' . $reason)
        && count(logsWith($state, 'Webhook rejected - signature ')) === 1;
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
        'http'      => paymentAnswers(),
    ]);
}

/** A gateway as v2 lists it for a currency: its provider's type, and the kind of method it takes. */
function profile(string $providerType, ?string $methodType): array
{
    return ['profileId' => 'b6c1e0a2-1d2e-4f3a-8b4c-' . substr(md5($providerType), 0, 12), 'name' => $providerType,
        'providerType' => $providerType, 'currency' => 'USD', 'paymentMethodType' => $methodType, 'canSaveMethods' => true];
}

/** The console's checkout methods: the card form, and a hosted page of each provider named, with its icon. */
function checkoutMethods(string ...$providers): string
{
    $items = array_map(static function (string $provider): array {
        return ['paymentProfile' => ['paymentProvider' => ['provider' => $provider,
            'iconUri1' => 'https://cdn.paymenthood.io/icons/' . strtolower($provider) . '.png', 'iconUri2' => '']]];
    }, $providers);

    return json_encode([
        ['checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => [['paymentProfile' => null]]],
        ['checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => $items],
    ]);
}

/** The pre-payment card of order A, with the gateways v2 lists for USD (a card-taking Stripe unless given). */
function prePaymentCard(array $more = [], ?array $profiles = null, string $methods = '[{"checkoutMethod":"CreditCard"}]'): array
{
    return request($more + [
        'method'    => 'onPrePayment',
        'eventName' => 'onJ2CommercePrePayment',
        'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'orderpayment_amount' => 25.0]],
        'query'     => ['option' => 'com_j2commerce', 'task' => 'checkout.confirm'],
        'http'      => [
            ['GET', '/payment-profiles?currency=USD', 200, json_encode($profiles ?? [profile('Stripe', 'CreditCard')])],
            ['GET', 'payment-checkout-methods', 200, $methods],
        ],
    ]);
}

/**
 * J2Commerce's checkout asking whether the method is offered for a cart (its subtotal and currency, as given), with
 * PaymentHood's answers to the gateways' list ($http, one gateway of USD unless given).
 */
function options(array $cart = [], ?array $http = null, array $more = []): array
{
    $gateway = '[{"profileId":"b6c1e0a2-1d2e-4f3a-8b4c-5d6e7f8a9b0c","name":"Stripe","providerType":"Stripe","currency":"USD",'
        . '"paymentMethodType":null,"canSaveMethods":true}]';

    return request($more + [
        'method'          => 'onGetPaymentOptions',
        'eventName'       => 'onJ2CommerceGetPaymentOptions',
        'arguments'       => [ELEMENT, $cart + ['order_subtotal' => '25.00', 'currency_code' => 'USD']],
        'objectArguments' => [1],
        'http'            => $http ?? [['GET', '/payment-profiles?currency=USD', 200, $gateway]],
    ]);
}

/** A pending connect of the administrator in the session, as its start keeps it, with the site's address of then. */
function pendingConnect(string $state, string $siteUrl = 'https://shop.example/'): array
{
    return ['state' => $state, 'code_verifier' => VERIFIER, 'user_id' => 7, 'created' => time(), 'site_url' => $siteUrl];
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

/** PaymentHood's answers to a pay action that starts a checkout: the session's first, as its address holds the create's. */
function checkoutAnswers(array $create = [201, null]): array
{
    return [
        ['POST', '/checkout-sessions', 201, sessionJson()],
        ['POST', '/v2/apps/' . SANDBOX_APP . '/payments', $create[0], $create[1] ?? paymentJson(OPEN)],
    ];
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
section('A payment event: an app\'s token, then the body, then that app\'s signature, then the payment');

$hook = event();

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook);
$read  = callTo($state, 'GET', '/v2/apps/' . SANDBOX_APP . '/payments/' . PAYMENT_ID);
check('a signed event of the sandbox app is taken: its payment read back, the order settled', $state['status'] === 200
    && $read !== null && stateOf($state, ORDER_A) === 1
    && json_decode($state['output'], true) === ['received' => true, 'order_id' => ORDER_A, 'result' => 'changed']
    && logsWith($state, 'signature') === [] && clean($state));
check('the payment is read at the merchant API v2 by its id, with the sandbox app\'s key alone, and read again under the'
    . ' order\'s lock', ($read['url'] ?? '') === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP . '/payments/' . PAYMENT_ID
    && ($read['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY && count($state['httpCalls']) === 2
    && $state['httpCalls'][1]['url'] === $read['url']);
check('the order\'s history names the payment\'s id, and what it captured', ($state['history'][0]['comment'] ?? '')
    === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT(Webhook process, captured 25.00 USD, paymentId=' . PAYMENT_ID . ')');
check('the order is changed under its row\'s lock, in a transaction, its history\'s line in it', locked($state)
    && $state['transactions'] === ['start', 'commit']);
check('and the payment is bound to it as its own: its id, its app, its state, and the revision it took',
    recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, 'captured 25.00 USD'] && revisionOfA($state) === '639010134724410000');

$time  = (string) time();
$state = webhook(['HTTP_AUTHORIZATION' => 'Bearer ' . SANDBOX_TOKEN], $hook, ['allHeaders' => [
    'Webhook-Id'        => 'msg_fromgetallheaders',
    'WEBHOOK-TIMESTAMP' => $time,
    'webhook-signature' => sign(SANDBOX_SIGNING_SECRET, 'msg_fromgetallheaders', $time, $hook),
]]);
check('the signature headers are found by getallheaders() too, in any case', $state['status'] === 200 && stateOf($state, ORDER_A) === 1 && clean($state));

foreach ([
    'signed with the live app\'s secret, the sandbox app named' => [signedHeaders(LIVE_SIGNING_SECRET, $hook), $hook, 'mismatch'],
    'a body changed after it was signed'                       => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook), str_replace(PAYMENT_ID, '06ABQ3Z1M8K2XRWE', $hook), 'mismatch'],
    'the token alone, no signature'                            => [['HTTP_AUTHORIZATION' => 'Bearer ' . SANDBOX_TOKEN], $hook, 'missing'],
    'no webhook-id'                                            => [array_diff_key(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), ['HTTP_WEBHOOK_ID' => 1]), $hook, 'missing'],
    'a timestamp that is no number'                            => [['HTTP_WEBHOOK_TIMESTAMP' => 'yesterday'] + signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, 'malformed'],
    'a signature of another version alone'                     => [['HTTP_WEBHOOK_SIGNATURE' => 'v2,' . base64_encode(str_repeat('x', 32))] + signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, 'malformed'],
    // signed when the case runs, not when this list is built: the seconds the cases ahead take never reach its difference
    'signed 400 s ago'                                         => [-400, $hook, 'outside_window'],
    'signed 400 s ahead'                                       => [400, $hook, 'outside_window'],
] as $what => [$server, $sent, $reason]) {
    $offset = is_int($server) ? $server : 0;
    if (is_int($server)) {
        $server = signedHeaders(SANDBOX_SIGNING_SECRET, $hook, time() + $offset);
    }

    $state = webhook($server, $sent);
    check("$what: refused (401, $reason) before any payment is read or any order looked at", refusedWebhook($state, $reason));

    if ($reason === 'outside_window') {
        $line = logsWith($state, 'Webhook rejected - signature')[0] ?? '';
        // now minus the signed time, with its sign: 400 for a signature 400 s old, -400 for one 400 s ahead, within a few
        // seconds of the case's own run
        check("$what: the log line tells the clock difference", preg_match('/minus the signed time is (-?\d+) s/', $line, $match) === 1
            && abs((int) $match[1] + $offset) <= 5);
    }

    if ($reason === 'mismatch') {
        check("$what: the log line says a rotated secret does this until the shop connects again",
            str_contains(logsWith($state, 'Webhook rejected - signature')[0] ?? '', 'rotated'));
    }
}

// The token first, before anything of the body is read: a body too large, or no event at all, is never looked at.
$wrongToken = str_repeat('cc33', 16);

foreach ([
    'a token of no app'                         => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook, null, $wrongToken), $hook, 'receivedLen=64 authHeaderPresent=yes'],
    'no token'                                  => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook, null, ''), $hook, 'receivedLen=0 authHeaderPresent=yes'],
    'no Authorization header'                   => [array_diff_key(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), ['HTTP_AUTHORIZATION' => 1]), $hook, 'receivedLen=0 authHeaderPresent=NO'],
    'a token of no app, and a body too large'   => [signedHeaders(SANDBOX_SIGNING_SECRET, 'x', null, $wrongToken), str_repeat('x', 70000), 'receivedLen=64'],
    'a token of no app, and a body of no event' => [signedHeaders(SANDBOX_SIGNING_SECRET, 'x', null, $wrongToken), 'not json', 'receivedLen=64'],
] as $what => [$server, $sent, $lengths]) {
    $state = webhook($server, $sent);
    check("$what: refused (401) by the token, before the body, and the log has the lengths alone",
        refusedEvent($state, 401, 'Webhook rejected - invalid token. ' . $lengths) && logsWith($state, 'signature') === []);
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, 'x'), str_repeat('x', 65537));
check('with an app\'s token, a body over 64 KB: refused (413), nothing of it read further', refusedEvent($state, 413,
    'Webhook rejected - a body larger than 65536 bytes'));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, 'x'), str_repeat('x', 65536));
check('one of 64 KB is read, and refused as no event (400)', refusedEvent($state, 400, 'Webhook rejected - not an event'));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['connectionFails' => true]);
check('a connection that cannot be read: answered 500, so PaymentHood sends the event again, and nothing is read',
    refusedEvent($state, 500, 'Webhook not taken - the stored connection could not be read'));

// The live app's events act in either mode, so a switch of the mode strands no payment; the sandbox app's in sandbox mode alone.
$liveHook = event(LIVE_APP);
$liveRead = [['GET', '/v2/apps/' . LIVE_APP . '/payments/' . PAYMENT_ID, 200, paymentJson()]];
$liveMode = ['sandbox' => '0'] + PARAMS;
$state    = webhook(signedHeaders(LIVE_SIGNING_SECRET, $liveHook, null, LIVE_TOKEN), $liveHook, ['http' => $liveRead]);
check('in sandbox mode, an event of the live app is taken with the live app\'s token, secret and key', $state['status'] === 200
    && (callTo($state, 'GET', '/v2/apps/' . LIVE_APP . '/')['headers']['Authorization'] ?? '') === 'Bearer ' . LIVE_KEY
    && stateOf($state, ORDER_A) === 1 && recordOfA($state) === [PAYMENT_ID, LIVE_APP, 'captured 25.00 USD'] && clean($state));
$state = webhook(signedHeaders(LIVE_SIGNING_SECRET, $liveHook, null, LIVE_TOKEN), $liveHook, ['http' => $liveRead, 'params' => $liveMode]);
check('and in live mode', $state['status'] === 200 && stateOf($state, ORDER_A) === 1 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['params' => $liveMode]);
check('in live mode, an event of the sandbox app is answered 200 and changes nothing: no payment read, no order looked at',
    $state['status'] === 200 && $state['httpCalls'] === [] && $state['orderLoads'] === [] && stateOf($state, ORDER_A) === 5
    && count(logsWith($state, 'an event of the sandbox app while the shop is live')) === 1 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $liveHook, null, LIVE_TOKEN), $liveHook, ['http' => $liveRead]);
check('an event of the live app signed with the sandbox app\'s secret is refused', refusedWebhook($state, 'mismatch'));

foreach ([
    'the live app\'s token on an event of the sandbox app' => [signedHeaders(SANDBOX_SIGNING_SECRET, $hook, null, LIVE_TOKEN), $hook, 'live'],
    'the sandbox app\'s token on one of the live app'      => [signedHeaders(LIVE_SIGNING_SECRET, $liveHook), $liveHook, 'sandbox'],
    'an event of an app of another project'               => [signedHeaders(SANDBOX_SIGNING_SECRET, event('anotherapp')), event('anotherapp'), 'sandbox'],
    'a source that is not an app\'s'                      => [signedHeaders(SANDBOX_SIGNING_SECRET, 'x'), str_replace('/v2/apps/' . SANDBOX_APP, '/v2/apps/' . SANDBOX_APP . '/payments', $hook), 'sandbox'],
] as $what => [$server, $sent, $tokenApp]) {
    $state = webhook($server, $sent);
    check("$what: refused (401), before the signature", refusedEvent($state, 401, 'Webhook rejected - the event names another app than the '
        . $tokenApp . ' app') && logsWith($state, 'signature') === []);
}

foreach ([
    'an event with no source'         => (string) json_encode(['specversion' => '1.0', 'type' => 'payment.updated', 'data' => ['paymentId' => PAYMENT_ID]]),
    'a body of version 1\'s webhooks' => '{"payment":{"paymentId":91,"referenceId":"' . ORDER_A . '","paymentState":"Captured"}}',
    'a body that is no JSON'          => 'not json',
    'no body'                         => '',
] as $what => $sent) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $sent), $sent);
    check("$what: refused (400), nothing read or changed", refusedEvent($state, 400, 'Webhook rejected - not an event'));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['connection' => ['sandbox_webhook_signing_secret' => ''] + CONNECTION]);
check('an app with no signing secret stored takes no event: refused (401), unverifiable', refusedWebhook($state, 'unverifiable'));

$testEvent = event(SANDBOX_APP, 'test', ['shopId' => SANDBOX_SHOP]);
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $testEvent), $testEvent);
check('a test event, signed: answered 200, and nothing read or changed', $state['status'] === 200 && $state['httpCalls'] === []
    && $state['orderLoads'] === [] && $state['orderWrites'] === [] && json_decode($state['output'], true) === ['received' => true]
    && count(logsWith($state, 'a test event, nothing to do. app=sandbox')) === 1 && clean($state));
$state = webhook(signedHeaders(LIVE_SIGNING_SECRET, $testEvent), $testEvent);
check('a test event signed with another secret: refused', refusedWebhook($state, 'mismatch'));

$otherType = event(SANDBOX_APP, 'refund.updated');
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $otherType), $otherType);
check('an event of a type this version does not act on: answered 200, passed over', $state['status'] === 200
    && $state['httpCalls'] === [] && $state['orderWrites'] === [] && clean($state));

foreach ([
    'no type'          => (string) json_encode(array_diff_key(json_decode($hook, true), ['type' => 1]), JSON_UNESCAPED_SLASHES),
    'a type of number' => (string) json_encode(['type' => 5] + json_decode($hook, true), JSON_UNESCAPED_SLASHES),
    'an empty type'    => (string) json_encode(['type' => ''] + json_decode($hook, true), JSON_UNESCAPED_SLASHES),
] as $what => $sent) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $sent), $sent);
    check("an event with $what: refused (400)", refusedEvent($state, 400, 'Webhook rejected - the event has no type'));
}

$noPayment = event(SANDBOX_APP, 'payment.updated', ['revision' => '1']);
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $noPayment), $noPayment);
check('an event that names no payment: refused (400)', refusedEvent($state, 400, 'Webhook rejected - the event names no payment'));

// One the shop will never act on is answered 200, skipped: any other answer is only sent again, for 10 days.
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 404,
    problem(404, 'notFound', 'Payment was not found.')]]]);
check('PaymentHood has no such payment (404): answered 200, skipped, no order looked at', $state['status'] === 200
    && json_decode($state['output'], true) === ['received' => true, 'result' => 'skipped'] && count($state['httpCalls']) === 1
    && $state['orderLoads'] === [] && $state['orderWrites'] === [] && count(logsWith($state, 'Webhook skipped - the payment the event'
    . ' names is none of the sandbox app\'s shop')) === 1 && clean($state));

foreach ([
    'PaymentHood fails to answer (500)'                => [[['GET', PAYMENT_ID, 500, problem(500, 'internalError')]], 502],
    'PaymentHood cannot be reached'                    => [[], 502],
    'an answer of 200 that is no JSON'                 => [[['GET', PAYMENT_ID, 200, '<html>proxy</html>']], 502],
    'an answer of 200 that is another payment'         => [[['GET', PAYMENT_ID, 200, paymentJson(['paymentId' => '06ABQ3Z1M8K2XRWE'])]], 502],
    'an answer of 200 that names no reference'         => [[['GET', PAYMENT_ID, 200, paymentJson(['referenceId' => null])]], 502],
] as $what => [$answers, $status]) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => $answers]);
    check("$what: answered $status, no order looked at", $state['status'] === $status && count($state['httpCalls']) === 1
        && $state['orderLoads'] === [] && $state['orderWrites'] === [] && clean($state));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['storeFails' => true]);
check('an order that cannot be written: answered 500, so PaymentHood sends the event again, its transaction undone, its'
    . ' history\'s line with it', $state['status'] === 500 && stateOf($state, ORDER_A) === 5 && $state['history'] === []
    && $state['transactions'] === ['start', 'rollback'] && recordOfA($state) === ['', '', ''] && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['historyFails' => true]);
check('a history\'s line that cannot be written: answered 500, and the order is not written either (no state kept'
    . ' without its line)', $state['status'] === 500 && stateOf($state, ORDER_A) === 5 && $state['orderWrites'] === []
    && recordOfA($state) === ['', '', ''] && $state['transactions'] === ['start', 'rollback'] && clean($state));

$unknown = [
    'a status this version does not know' => ['status' => 'reversed'] + OPEN,
    'no status'                           => ['status' => null] + OPEN,
];

foreach ($unknown as $what => $changes) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 200, paymentJson($changes)]]]);
    check("a payment of $what: answered 502, so PaymentHood sends it again; no order looked at, nothing bound",
        $state['status'] === 502 && $state['orderLoads'] === [] && $state['orderWrites'] === [] && count($state['httpCalls']) === 1
        && count(logsWith($state, 'the payment\'s status is none this version knows')) === 1 && clean($state));
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 200, paymentJson(OPEN), 1],
        ['GET', PAYMENT_ID, 200, paymentJson($changes)]]]);
    check("one read again under the order's lock as $what: answered 502, nothing changed or bound", $state['status'] === 502
        && stateOf($state, ORDER_A) === 5 && $state['orderWrites'] === [] && recordOfA($state) === ['', '', ''] && clean($state));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 200, paymentJson(), 1]]]);
check('a payment that cannot be read again under the order\'s lock: answered 502, nothing changed or bound',
    $state['status'] === 502 && count($state['httpCalls']) === 2 && stateOf($state, ORDER_A) === 5 && $state['orderWrites'] === []
    && count(logsWith($state, 'could not be read again under the order\'s lock')) === 1 && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 200, paymentJson(['referenceId' => NO_ORDER])]]]);
check('a payment whose reference names no order (deleted, say): answered 200, skipped, nothing changed', $state['status'] === 200
    && json_decode($state['output'], true) === ['received' => true, 'result' => 'skipped']
    && $state['orderLoads'] === [NO_ORDER] && $state['orderWrites'] === [] && $state['history'] === []
    && count(logsWith($state, 'Webhook skipped - the payment\'s reference names no order')) === 1 && clean($state));

// ---------------------------------------------------------------------------------------------------------------------
section('Only the order\'s own payment acts on it, judged on the order as it is under its row\'s lock');

foreach ([
    'another payment recorded on the order'              => recorded(4, '06ABQ3Z1M8K2XRWE'),
    'the same payment id, recorded as the live app\'s'  => recorded(4, PAYMENT_ID, LIVE_APP),
] as $what => $orders) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $orders]);
    check("$what: an event of this payment changes nothing, and the log says so", $state['status'] === 200
        && (json_decode($state['output'], true)['result'] ?? '') === 'other' && stateOf($state, ORDER_A) === 4
        && $state['orderWrites'] === [] && $state['history'] === [] && count(logsWith($state, 'the payment is not the order\'s own')) === 1
        && clean($state));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4)]);
check('the order\'s own payment recorded on it: taken', stateOf($state, ORDER_A) === 1 && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['referenceId' => ORDER_C])]]]);
check('a payment whose reference names an order of another payment method: nothing changed or bound, and the log says so',
    $state['status'] === 200 && (json_decode($state['output'], true)['result'] ?? '') === 'other'
    && stateOf($state, ORDER_C) === 5 && $state['orderWrites'] === [] && count($state['httpCalls']) === 1
    && count(logsWith($state, 'the order is not one of this payment method')) === 1 && clean($state));

$gatewayOrders = orders(4);
$gatewayOrders[ORDER_A]['transaction_id'] = 'pi_3OtherGatewayTransaction';
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $gatewayOrders]);
check('an order that holds another gateway\'s transaction: nothing changed or bound', stateOf($state, ORDER_A) === 4
    && (json_decode($state['output'], true)['result'] ?? '') === 'other' && $state['orderWrites'] === []
    && count(logsWith($state, 'the order holds another transaction')) === 1 && clean($state));

foreach ([
    'holds less than the order\'s total' => ['capturedAmount' => ['value' => '20.00', 'currency' => 'USD']],
    'tells no captured amount'           => ['capturedAmount' => null],
] as $what => $changes) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(4), 'http' => [['GET', PAYMENT_ID, 200,
        paymentJson($changes)]]]);
    check("a payment that $what changes nothing, and is never bound to the order (another may still pay it)",
        stateOf($state, ORDER_A) === 4 && recordOfA($state) === ['', '', ''] && $state['orderWrites'] === []
        && (json_decode($state['output'], true)['result'] ?? '') === 'skipped' && clean($state));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['review' => ['status' => 'held', 'reasons' => ['velocity']], 'readyForFulfillment' => false])]]]);
check('a payment held for review, of an order that holds no payment yet: the order stays pending, its history notes the hold,'
    . ' and the payment is bound to it with the note', stateOf($state, ORDER_A) === 4 && (json_decode($state['output'], true)['result']
    ?? '') === 'noted' && recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, 'captured 25.00 USD, held for review']
    && count($state['history']) === 1 && clean($state));

// The payment is judged as PaymentHood holds it under the order's lock: an older read never undoes a newer one.
$refunded = ['refundedAmount' => ['value' => '25.00', 'currency' => 'USD'], 'readyForFulfillment' => false,
    'revision' => '639010134724420000'];
$failedBy = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(1, PAYMENT_ID, SANDBOX_APP, 'captured 25.00 USD'),
    'http' => [['GET', PAYMENT_ID, 200, paymentJson($refunded)]]]);
check('a confirmed order whose payment is refunded in whole fails, its line naming the refund', stateOf($failedBy, ORDER_A) === 3
    && recordOfA($failedBy)[2] === 'captured 25.00 USD, refunded 25.00 USD' && count($failedBy['history']) === 1 && clean($failedBy));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, [
    'orders' => $failedBy['orders'],
    'http'   => [['GET', PAYMENT_ID, 200, paymentJson(), 1], ['GET', PAYMENT_ID, 200, paymentJson($refunded)]],
]);
check('a capture read before the payment was refunded, which the read under the lock shows refunded: the refunded'
    . ' order is never confirmed again, nor noted again', $state['status'] === 200 && stateOf($state, ORDER_A) === 3
    && $state['orderWrites'] === [] && $state['history'] === [] && count($state['httpCalls']) === 2 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, [
    'orders' => recorded(3, PAYMENT_ID, SANDBOX_APP, 'captured 25.00 USD, refunded 25.00 USD', '639010134724420000'),
]);
check('a payment read at a revision older than the one the order took is passed over', stateOf($state, ORDER_A) === 3
    && $state['orderWrites'] === [] && (json_decode($state['output'], true)['result'] ?? '') === 'skipped'
    && count(logsWith($state, 'older than the order took')) === 1 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, [
    'orders' => recorded(1, PAYMENT_ID, SANDBOX_APP, 'captured 25.00 USD', '639010134724410000'),
    'http'   => [['GET', PAYMENT_ID, 200, paymentJson($refunded)]],
]);
check('a newer one is taken, and its revision kept with the binding', stateOf($state, ORDER_A) === 3
    && revisionOfA($state) === '639010134724420000' && recordOfA($state)[2] === 'captured 25.00 USD, refunded 25.00 USD' && clean($state));

$state = buyerPage(pageQuery(), ['orders' => recorded(4, '06ABQ3Z1M8K2XRWE'), 'http' => array_merge(paymentAnswers(),
    [['GET', '/payments/06ABQ3Z1M8K2XRWE', 200, paymentJson(['paymentId' => '06ABQ3Z1M8K2XRWE'] + OPEN)]])]);
check('the buyer\'s return reads the payment bound to the order, by its id, never the reference\'s list: the order shown'
    . ' as it is, the revision read kept with the binding', stateOf($state, ORDER_A) === 4
    && $state['orderWrites'] === [['order_id' => ORDER_A, 'order_state_id' => 4]] && revisionOfA($state) === '639010134724410000'
    && $state['history'] === [] && !asked($state, 'GET', 'referenceId=')
    && asked($state, 'GET', '/v2/apps/' . SANDBOX_APP . '/payments/06ABQ3Z1M8K2XRWE')
    && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), 'RESULT_PENDING_TITLE') && clean($state));
$state = buyerPage(pageQuery(), ['orders' => recorded(4, PAYMENT_ID, LIVE_APP), 'http' => paymentAnswers([], LIVE_APP)]);
check('one bound to the live app is read from the live app with its key, in sandbox mode too, and settles the order',
    stateOf($state, ORDER_A) === 1 && (callTo($state, 'GET', '/v2/apps/' . LIVE_APP . '/payments/' . PAYMENT_ID)['headers']['Authorization']
    ?? '') === 'Bearer ' . LIVE_KEY && !asked($state, 'GET', '/v2/apps/' . SANDBOX_APP . '/') && clean($state));
$state = buyerPage(pageQuery(), ['orders' => recorded(4, PAYMENT_ID, 'anotherprojectsapp')]);
check('one bound to an app that is not connected now is not asked for: the order shown as it is', $state['httpCalls'] === []
    && stateOf($state, ORDER_A) === 4 && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''),
    'RESULT_PENDING_TITLE') && clean($state));

$failedHook = [['GET', PAYMENT_ID, 200, paymentJson(['status' => 'failed'] + OPEN)]];
$state      = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(4), 'http' => $failedHook,
    'onLock' => [ORDER_A => ['order_state_id' => 1]]]);
check('a failed payment read while the order was pending, which another writer confirmed before the lock: the confirmation stays',
    $state['status'] === 200 && stateOf($state, ORDER_A) === 1 && $state['history'] === [] && locked($state)
    && (json_decode($state['output'], true)['result'] ?? '') === 'skipped' && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(5), 'http' => [['GET', PAYMENT_ID, 200, paymentJson(OPEN)]],
    'onLock' => [ORDER_A => ['order_state_id' => 6]]]);
check('an open payment, the order cancelled by its buyer before the lock: never back to pending', stateOf($state, ORDER_A) === 6
    && $state['history'] === [] && clean($state));

// ---------------------------------------------------------------------------------------------------------------------
section('What a payment\'s state does to its order');

$part   = ['refundedAmount' => ['value' => '3.75', 'currency' => 'USD'], 'readyForFulfillment' => false];
$open   = ['dispute' => ['status' => 'open', 'reason' => 'fraudulent'], 'readyForFulfillment' => false];
$held   = ['review' => ['status' => 'held', 'reasons' => ['velocity']], 'readyForFulfillment' => false];
$whole  = ['refundedAmount' => ['value' => '25.00', 'currency' => 'USD'], 'readyForFulfillment' => false];
$lost   = ['dispute' => ['status' => 'lost', 'reason' => null], 'readyForFulfillment' => false];
$cases  = [
    'captured and ready to fulfil'                    => [[], 4, 1, 'changed'],
    'captured, from New'                              => [[], 5, 1, 'changed'],
    'captured, after the order failed'                => [[], 3, 1, 'changed'],
    'captured, after its buyer cancelled the order'   => [[], 6, 1, 'changed'],
    'captured, the order shipped already'             => [[], 7, 7, 'skipped'],
    'captured, less than the order\'s total'          => [['capturedAmount' => ['value' => '20.00', 'currency' => 'USD']], 4, 4, 'skipped'],
    'captured, in another currency'                   => [['capturedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 4, 4, 'skipped'],
    'captured, refunded in whole'                     => [$whole, 1, 3, 'changed', true],
    'captured, refunded in whole, the order shipped'  => [$whole, 7, 3, 'changed', true],
    'captured, refunded in whole, a confirmed order bound to no payment: never paid by the plugin, a note' => [$whole, 1, 1, 'noted'],
    'captured, refunded in whole, the order new: never paid, cancelled' => [$whole, 5, 6, 'changed'],
    'captured, refunded in whole, the order pending: never paid, cancelled' => [$whole, 4, 6, 'changed', true],
    'captured, refunded in whole, the order cancelled already: never failed, a note' => [$whole, 6, 6, 'noted', true],
    'captured, refunded in whole, the order cancelled by its buyer, not bound: a note' => [$whole, 6, 6, 'noted'],
    'captured, refunded in whole, the order failed already: a note' => [$whole, 3, 3, 'noted', true],
    'captured, a part refunded'                       => [$part, 7, 7, 'noted', true],
    'captured, a part refunded, the order not bound'  => [$part, 7, 7, 'noted'],
    'captured, a dispute open'                        => [$open, 1, 1, 'noted', true],
    'captured, no captured amount told'               => [['capturedAmount' => null], 4, 4, 'skipped'],
    'captured, a captured amount that is no money'    => [['capturedAmount' => '25.00'], 4, 4, 'skipped'],
    'captured, refunded 25.00 in another currency than its capture: a note, not a refund'
        => [['refundedAmount' => ['value' => '25.00', 'currency' => 'EUR'], 'readyForFulfillment' => false], 1, 1, 'noted', true],
    'captured, refunded, no captured amount told: a note, not a refund'
        => [['refundedAmount' => ['value' => '25.00', 'currency' => 'USD'], 'capturedAmount' => null, 'readyForFulfillment' => false], 1, 1, 'noted', true],
    'captured, a dispute lost'                        => [$lost, 1, 3, 'changed', true],
    'captured, a dispute lost, the order pending: never paid, cancelled' => [$lost, 4, 6, 'changed', true],
    'captured, a dispute lost, the order cancelled already: a note' => [$lost, 6, 6, 'noted', true],
    'captured, a dispute won, ready'                  => [['dispute' => ['status' => 'won', 'reason' => null]], 4, 1, 'changed'],
    'captured, held for review, the order bound'      => [$held, 4, 4, 'noted', true],
    'captured, held for review, not bound'            => [$held, 4, 4, 'noted'],
    'captured, held for review, the order confirmed'  => [$held, 1, 1, 'noted'],
    'captured, a refund on its way, the order bound'  => [['pendingOperation' => 'refund', 'readyForFulfillment' => false], 1, 1, 'noted', true],
    'captured, a refund on its way, not bound'        => [['pendingOperation' => 'refund', 'readyForFulfillment' => false], 1, 1, 'noted'],
    'captured, an outcome not known yet, the order bound' => [['lastOperationResult' => 'unknown', 'readyForFulfillment' => false], 4, 4, 'noted', true],
    'captured, an outcome not known yet, not bound'   => [['lastOperationResult' => 'unknown', 'readyForFulfillment' => false], 4, 4, 'noted'],
    'authorized, held for review, the order pending'  => [['status' => 'authorized', 'review' => ['status' => 'held', 'reasons' => ['velocity']]] + OPEN, 4, 4, 'noted', true],
    'authorized, held for review, the order new'      => [['status' => 'authorized', 'review' => ['status' => 'held', 'reasons' => ['velocity']]] + OPEN, 5, 4, 'changed', true],
    'failed, the order pending'                       => [['status' => 'failed', 'failureReason' => 'Declined'] + OPEN, 4, 3, 'changed'],
    'canceled, the order new: the cancelled status'   => [['status' => 'canceled'] + OPEN, 5, 6, 'changed'],
    'expired, the order pending'                      => [['status' => 'expired'] + OPEN, 4, 3, 'changed'],
    'failed, the order confirmed by an administrator' => [['status' => 'failed'] + OPEN, 1, 1, 'skipped'],
    'expired, the order cancelled by its buyer'       => [['status' => 'expired'] + OPEN, 6, 6, 'skipped'],
    'canceled, the order shipped'                     => [['status' => 'canceled'] + OPEN, 7, 7, 'skipped'],
    'created, the order new'                          => [OPEN, 5, 4, 'changed'],
    'pending, the order new'                          => [['status' => 'pending', 'pendingOperation' => 'authorize'] + OPEN, 5, 4, 'changed'],
    'authorized, the order new'                       => [['status' => 'authorized'] + OPEN, 5, 4, 'changed'],
    'created, the order cancelled: never back'        => [OPEN, 6, 6, 'skipped'],
    'created, the order failed: never back'           => [OPEN, 3, 3, 'skipped'],
    'created, the order confirmed: never back'        => [OPEN, 1, 1, 'skipped'],
];

foreach ($cases as $what => $case) {
    [$changes, $from, $to, $result] = $case;

    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, [
        'orders' => ($case[4] ?? false) ? recorded($from) : orders($from),
        'http'   => [['GET', '/payments/' . PAYMENT_ID, 200, paymentJson($changes)]],
    ]);
    check("$what: the order goes from $from to $to ($result)", $state['status'] === 200 && stateOf($state, ORDER_A) === $to
        && (json_decode($state['output'], true)['result'] ?? null) === $result
        && count($state['history']) === ($result === 'skipped' ? 0 : 1)
        && ($result === 'skipped' ? $state['orderWrites'] === [] : recordOfA($state)[0] === PAYMENT_ID) && clean($state));
}

$noted = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(7), 'http' => [['GET', PAYMENT_ID, 200, paymentJson($part)]]]);
check('the note of a part refunded tells it beside what was captured, and its state is kept on the order with it',
    ($noted['history'][0]['comment'] ?? '') === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT(Webhook process, captured 25.00 USD,'
    . ' refunded 3.75 USD, paymentId=' . PAYMENT_ID . ')' && ($noted['history'][0]['order_state_id'] ?? 0) === 7
    && recordOfA($noted)[2] === 'captured 25.00 USD, refunded 3.75 USD' && locked($noted));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(7), 'historyFails' => true,
    'http' => [['GET', PAYMENT_ID, 200, paymentJson($part)]]]);
check('a note that cannot be written leaves its state off the order too, so the next event notes it', $state['status'] === 500
    && recordOfA($state)[2] === 'created' && $state['orderWrites'] === [] && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $noted['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($part)]]]);
check('the same event again notes nothing more, and writes nothing', $state['history'] === [] && $state['orderWrites'] === []
    && (json_decode($state['output'], true)['result'] ?? '') === 'skipped' && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['capturedAmount' => ['value' => '20.00', 'currency' => 'USD']])]]]);
check('a payment that holds less than the order\'s total: the log says why the order is not confirmed', count(logsWith($state,
    'the payment holds less than the order\'s total, or another currency')) === 1);

// The store's first read of a payment that shows several steps at once: the pay action left the order pending, bound to
// its payment, and the payment's first event reads it captured and then refunded, disputed or held. It is never confirmed:
// one whose money went back is cancelled (it was never paid), one the merchant must look at stays pending; the history names
// what was captured, refunded or disputed, with the dispute's reason, or why the payment is held, once.
const NEWER_REVISION = '639010134724430000';

$firstReads = [
    'captured and refunded in whole'
        => [$whole, 6, 'changed', 'captured 25.00 USD, refunded 25.00 USD'],
    'captured, its dispute lost'
        => [['dispute' => ['status' => 'lost', 'reason' => 'fraudulent'], 'readyForFulfillment' => false], 6, 'changed',
            'captured 25.00 USD, dispute lost, reason fraudulent'],
    'captured, a part refunded'                     => [$part, 4, 'noted', 'captured 25.00 USD, refunded 3.75 USD'],
    'captured, a dispute open'                      => [$open, 4, 'noted', 'captured 25.00 USD, dispute open, reason fraudulent'],
    'captured, a part refunded and a dispute open'
        => [$part + $open, 4, 'noted', 'captured 25.00 USD, refunded 3.75 USD, dispute open, reason fraudulent'],
    'captured, held for review'                     => [$held, 4, 'noted', 'captured 25.00 USD, held for review'],
    'captured, a refund on its way'
        => [['pendingOperation' => 'refund', 'readyForFulfillment' => false], 4, 'noted', 'captured 25.00 USD, refund on its way'],
    'captured, an outcome not known yet'
        => [['lastOperationResult' => 'unknown', 'readyForFulfillment' => false], 4, 'noted', 'captured 25.00 USD, outcome unknown'],
    'captured, held back for a reason it does not tell'
        => [['readyForFulfillment' => false], 4, 'noted', 'captured 25.00 USD, not ready to fulfil'],
    'captured, a refund of nothing: no refund, held back'
        => [['refundedAmount' => ['value' => '0.00', 'currency' => 'USD'], 'readyForFulfillment' => false], 4, 'noted',
            'captured 25.00 USD, not ready to fulfil'],
    'authorized, held for review'
        => [['status' => 'authorized', 'review' => ['status' => 'held', 'reasons' => ['velocity']]] + OPEN, 4, 'noted',
            'authorized, held for review'],
];

foreach ($firstReads as $what => [$changes, $to, $result, $summary]) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4),
        'http' => [['GET', PAYMENT_ID, 200, paymentJson($changes)]]]);
    check("a first read, $what: the pending order goes to $to, never confirmed, its history naming \"$summary\"",
        $state['status'] === 200 && stateOf($state, ORDER_A) === $to && (json_decode($state['output'], true)['result'] ?? null) === $result
        && $state['history'] === [['order_id' => ORDER_A, 'comment' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT(Webhook process, '
            . $summary . ', paymentId=' . PAYMENT_ID . ')', 'order_state_id' => $to]]
        && recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, $summary] && revisionOfA($state) === '639010134724410000'
        && locked($state) && clean($state));

    // The same, read at a newer revision: nothing more changed or told, and the newer revision kept with the binding.
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $state['orders'],
        'http' => [['GET', PAYMENT_ID, 200, paymentJson(['revision' => NEWER_REVISION] + $changes)]]]);
    check("... and read again, newer: nothing more changed or noted, its revision kept", $state['status'] === 200
        && stateOf($state, ORDER_A) === $to && $state['history'] === [] && (json_decode($state['output'], true)['result'] ?? null) === 'skipped'
        && revisionOfA($state) === NEWER_REVISION && recordOfA($state)[2] === $summary && clean($state));
}

// Every read of the order's payment keeps the newest revision the order has seen, those that change and tell nothing too: a
// read older than it, coming after it, is passed over.
$noted  = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($part)]]]);
$newer  = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $noted['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION] + $part)]]]);
$state  = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $newer['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => '639010134724420000'])]]]);
check('a capture read before the refund, coming after a newer read that told nothing new, is passed over: never confirmed',
    stateOf($state, ORDER_A) === 4 && $state['history'] === [] && $state['orderWrites'] === []
    && count(logsWith($state, 'older than the order took')) === 1 && revisionOfA($state) === NEWER_REVISION && clean($state));

// A line is told again only where what it shows changed: never a line like the one before it.
$first = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($held)]]]);
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $first['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION, 'review' => ['status' => 'held', 'reasons' => ['another rule']],
    'lastOperationResult' => 'failed'] + $held)]]]);
check('a newer read that changes only what the line does not show (the review\'s reasons, a failed last operation) writes no'
    . ' line like the one before, and keeps its revision', count($first['history']) === 1 && $state['history'] === []
    && (json_decode($state['output'], true)['result'] ?? null) === 'skipped' && revisionOfA($state) === NEWER_REVISION && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $first['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION, 'pendingOperation' => 'refund'] + $held)]]]);
check('one that changes what it shows is told', count($state['history']) === 1
    && recordOfA($state)[2] === 'captured 25.00 USD, held for review, refund on its way' && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['pendingOperation' => str_repeat('a', 240), 'lastOperationResult' => 'unknown', 'readyForFulfillment' => false])]]]);
check('the line is never cut: each value told within its length, so what is told last shows', recordOfA($state)[2]
    === 'captured 25.00 USD, aaaaaaaaaa on its way, outcome unknown' && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['dispute' => ['status' => 'open', 'reason' => str_repeat('r', 150)], 'readyForFulfillment' => false])]]]);
check('a dispute\'s reason is told at 100 characters at most', recordOfA($state)[2] === 'captured 25.00 USD, dispute open, reason '
    . str_repeat('r', 100) && clean($state));

// An order is confirmed for its payment once: a person may put it back to pending, and no read confirms it again (its success's
// mails, stock and downloads run once); a refund in whole or a lost dispute then fails it as a paid order.
$confirmed = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson()]]]);
$reset     = $confirmed['orders'];
$reset[ORDER_A]['order_state_id'] = 4;
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $reset, 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION])]]]);
check('an order confirmed for its payment, which a person put back to pending: the same capture read again, newer, never'
    . ' confirms it again, and its revision is kept', stateOf($confirmed, ORDER_A) === 1 && stateOf($state, ORDER_A) === 4
    && $state['history'] === [] && $state['orderWrites'] === [['order_id' => ORDER_A, 'order_state_id' => 4]]
    && revisionOfA($state) === NEWER_REVISION && count(logsWith($state, 'is never confirmed again')) === 1 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $reset, 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION] + $whole)]]]);
check('... and refunded in whole then: failed, as a paid order, never cancelled as one never paid', stateOf($state, ORDER_A) === 3
    && recordOfA($state)[2] === 'captured 25.00 USD, refunded 25.00 USD' && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $reset, 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION] + $lost)]]]);
check('... or its dispute lost: failed too', stateOf($state, ORDER_A) === 3 && clean($state));

$held1 = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($held)]]]);
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $held1['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION])]]]);
check('a hold released: the first confirmation, as ever', stateOf($state, ORDER_A) === 1 && count($state['history']) === 1 && clean($state));

// A hold that ends without a change of status (the order paid already) clears the key of its line, so a hold that comes back is
// told again.
$refunding = ['pendingOperation' => 'refund', 'readyForFulfillment' => false];
$held1     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $confirmed['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => '639010134724420000'] + $refunding)]]]);
$released  = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $held1['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION])]]]);
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $released['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => '639010134724440000'] + $refunding)]]]);
check('a paid order\'s refund on its way, noted, then over with no refund, then on its way again: told again', count($held1['history']) === 1
    && $released['history'] === [] && stateOf($released, ORDER_A) === 1 && count($state['history']) === 1
    && recordOfA($state)[2] === 'captured 25.00 USD, refund on its way' && clean($state));

// An order that holds no payment yet takes one, a note's too, only where it was made for the order's total in its currency.
foreach ([
    'held for review, made for another amount'    => ['amount' => ['value' => '20.00', 'currency' => 'USD'],
        'capturedAmount' => ['value' => '20.00', 'currency' => 'USD']] + $held,
    'held for review, made in another currency'   => ['amount' => ['value' => '25.00', 'currency' => 'EUR'],
        'capturedAmount' => ['value' => '25.00', 'currency' => 'EUR']] + $held,
    'refunded in whole, made for another amount'  => ['amount' => ['value' => '20.00', 'currency' => 'USD'],
        'capturedAmount' => ['value' => '20.00', 'currency' => 'USD'], 'refundedAmount' => ['value' => '20.00', 'currency' => 'USD']] + $whole,
] as $what => $changes) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(4), 'http' => [['GET', PAYMENT_ID, 200,
        paymentJson($changes)]]]);
    check("a payment $what, of an order that holds no payment yet: nothing noted, changed or bound", stateOf($state, ORDER_A) === 4
        && $state['history'] === [] && $state['orderWrites'] === [] && recordOfA($state) === ['', '', '']
        && (json_decode($state['output'], true)['result'] ?? null) === 'skipped' && count(logsWith($state, 'was not made for the order')) === 1
        && clean($state));
}

// The read under the order's lock is the newest one seen, or no answer: an older one is told again.
foreach ([
    'the event\'s'                 => [event(SANDBOX_APP, 'payment.updated', ['paymentId' => PAYMENT_ID, 'revision' => '639010134724420000']),
        [['GET', PAYMENT_ID, 200, paymentJson(), 1], ['GET', PAYMENT_ID, 200, paymentJson()]]],
    'the read before the lock\'s' => [$hook, [['GET', PAYMENT_ID, 200, paymentJson(['revision' => '639010134724420000'] + $whole), 1],
        ['GET', PAYMENT_ID, 200, paymentJson()]]],
] as $what => [$sent, $answers]) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $sent), $sent, ['orders' => recorded(4), 'http' => $answers]);
    check("a read under the order's lock older than $what revision: answered 502, so the event comes again; the order not"
        . ' confirmed, the revision seen kept as the floor of every later read', $state['status'] === 502 && stateOf($state, ORDER_A) === 4
        && $state['orderWrites'] === [['order_id' => ORDER_A, 'order_state_id' => 4]] && floorOfA($state) === '639010134724420000'
        && $state['history'] === [] && count(logsWith($state, 'is older than the one seen before it')) === 1 && clean($state));
}

// A second delivery, of an older revision, while the API still answers it: below the floor the first one kept, never taken.
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $state['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson()]]]);
check('... then a delivery of an older revision, read at that revision twice: below the floor, answered 502, never confirmed',
    $state['status'] === 502 && stateOf($state, ORDER_A) === 4 && $state['orderWrites'] === [] && $state['history'] === [] && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(), 1], ['GET', PAYMENT_ID, 404, problem(404, 'notFound', 'Payment was not found.')]]]);
check('a payment PaymentHood no longer has when it is read under the order\'s lock (404): answered 200, skipped, as at the first'
    . ' read, nothing changed', $state['status'] === 200 && json_decode($state['output'], true) === ['received' => true, 'result' => 'skipped']
    && stateOf($state, ORDER_A) === 4 && $state['orderWrites'] === [] && count(logsWith($state, 'HTTP 404 under the order\'s lock')) === 1
    && clean($state));

// A binding this version makes, a note's too, starts unconfirmed: only a binding made before 1.2.1 has its paid state guessed.
$custom = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => orders(9), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($held)]]]);
$moved  = $custom['orders'];
$moved[ORDER_A]['order_state_id'] = 4;
$state  = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $moved, 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['revision' => NEWER_REVISION])]]]);
check('an order in a status of the shop\'s own, bound to no payment, whose held payment is noted and bound, then moved to pending:'
    . ' the hold released confirms it, once', (json_decode($custom['output'], true)['result'] ?? null) === 'noted'
    && stateOf($custom, ORDER_A) === 9 && stateOf($state, ORDER_A) === 1 && clean($state));

// An order with no usable total is covered by no capture, and takes no payment it holds none of yet.
foreach (['missing' => null, 'no number' => 'abc', 'zero' => '0.00000', 'below zero' => '-5.00000'] as $what => $total) {
    $orders                            = recorded(4);
    $orders[ORDER_A]['order_total']    = $total;
    $state                             = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $orders]);
    check("an order whose total is $what: no capture confirms it, and the log says why", stateOf($state, ORDER_A) === 4
        && count(logsWith($state, 'The order\'s total is missing, no number or not above zero')) === 1 && clean($state));
    $orders                            = orders(4);
    $orders[ORDER_A]['order_total']    = $total;
    $state                             = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $orders,
        'http' => [['GET', PAYMENT_ID, 200, paymentJson($held)]]]);
    check("... nor is a held payment noted on it, or bound, where it holds none yet", $state['history'] === [] && $state['orderWrites'] === []
        && recordOfA($state) === ['', '', ''] && clean($state));
}

// An ordinary confirmation, then its event again: nothing written the second time.
$confirmed = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4)]);
$state     = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $confirmed['orders']]);
check('a confirmation\'s event again saves nothing of the order', stateOf($confirmed, ORDER_A) === 1 && $state['orderWrites'] === []
    && $state['history'] === [] && clean($state));

// An amount is never cut: what gives way to keep the line within 255 bytes is the dispute's reason.
$long  = str_repeat('9', 67) . '.99';
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['capturedAmount' => ['value' => $long, 'currency' => 'USD'], 'dispute' => ['status' => 'open', 'reason' => str_repeat('r', 150)],
    'pendingOperation' => 'refund', 'lastOperationResult' => 'unknown', 'readyForFulfillment' => false] + $held)]]]);
check('a long amount is told whole, the dispute\'s reason cut to keep the line within 255 bytes', recordOfA($state)[2]
    === 'captured ' . $long . ' USD, dispute open, reason ' . str_repeat('r', 96) . ', held for review, refund on its way, outcome unknown'
    && strlen(recordOfA($state)[2]) === 255 && clean($state));
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => recorded(4), 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson(['capturedAmount' => ['value' => '1234567890123.45', 'currency' => 'USD']] + $held)]]]);
check('... and an amount of 16 characters is never cut at 15', recordOfA($state)[2] === 'captured 1234567890123.45 USD, held for review'
    && clean($state));

$returnCases = [
    'captured'       => [[], 4, 1],
    'failed'         => [['status' => 'failed'] + OPEN, 4, 3],
    'expired'        => [['status' => 'expired'] + OPEN, 4, 3],
    'still open'     => [OPEN, 5, 5],
    'captured, held' => [$held, 4, 4],
    'a part refunded' => [$part, 1, 1],
];

foreach ($returnCases as $what => [$changes, $from, $to]) {
    $state = buyerPage(pageQuery(), ['orders' => recorded($from), 'http' => paymentAnswers($changes)]);
    check("the buyer's return, a payment $what, the order bound to it: the order goes from $from to $to (only a payment's end is"
        . ' applied there)', $state['ended'] === 'returned' && stateOf($state, ORDER_A) === $to && clean($state));
}

check('a part refunded is noted by the return as an event notes it, its revision kept with the binding', count($state['history']) === 1
    && recordOfA($state)[2] === 'captured 25.00 USD, refunded 3.75 USD' && revisionOfA($state) === '639010134724410000');
$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $state['orders'], 'http' => [['GET', PAYMENT_ID, 200,
    paymentJson($part)]]]);
check('so the event of that revision notes nothing more', $state['history'] === [] && stateOf($state, ORDER_A) === 1 && clean($state));
$state = buyerPage(pageQuery(), ['orders' => recorded(4), 'http' => paymentAnswers($held)]);
check('the return that sees a hold first notes it: the history keeps what the shop saw, released before an event comes or not',
    count($state['history']) === 1 && recordOfA($state)[2] === 'captured 25.00 USD, held for review' && stateOf($state, ORDER_A) === 4
    && clean($state));

$state = buyerPage(pageQuery(), ['orders' => orders(4), 'http' => paymentAnswers(OPEN)]);
$card  = (string) (layout($state, 'postpayment')['confirmation_card'] ?? '');
check('a payment nobody paid yet: the result page\'s Continue Payment is the pay action, with the proof',
    queryOf(linkOf($card, 'class="phrc-continue"')) === payQuery() && str_contains($card, 'RESULT_PENDING_TITLE') && clean($state));
$state = buyerPage(pageQuery(), ['orders' => orders(4)]);
$card  = (string) (layout($state, 'postpayment')['confirmation_card'] ?? '');
check('a captured one: the result page confirms it, with no Continue Payment', str_contains($card, 'RESULT_SUCCESS_TITLE')
    && linkOf($card, 'class="phrc-continue"') === '' && clean($state));
$state = buyerPage(pageQuery(), ['orders' => orders(4), 'http' => paymentAnswers(['status' => 'canceled'] + OPEN)]);
check('a canceled one: the result page says it failed, with no Continue Payment', str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), 'RESULT_FAILED_TITLE')
    && linkOf((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), 'class="phrc-continue"') === '' && clean($state));

foreach ([7 => 'shipped', 2 => 'processed', 8 => 'delivered'] as $status => $name) {
    $state = buyerPage(pageQuery(), ['orders' => orders($status)]);
    check("an order $name, its payment captured in full and ready: shown as paid", str_contains((string) (layout($state,
        'postpayment')['confirmation_card'] ?? ''), 'RESULT_SUCCESS_TITLE') && stateOf($state, ORDER_A) === $status && clean($state));
}

$state = buyerPage(pageQuery(), ['orders' => orders(7), 'http' => paymentAnswers(['capturedAmount' => ['value' => '20.00', 'currency' => 'USD']])]);
check('one shipped whose capture is short of its total is not shown as paid', str_contains((string) (layout($state,
    'postpayment')['confirmation_card'] ?? ''), 'RESULT_PENDING_TITLE') && clean($state));

$inactive = [['GET', 'referenceId=', 400, problem(400, 'appInactive', 'App is not active.')]];
$state    = buyerPage(pageQuery(), ['orders' => orders(4), 'http' => $inactive]);
check('an app that takes no payment now: the return shows the service-unavailable card, the order left as it is',
    str_contains((string) (layout($state, 'postpayment')['service_card'] ?? ''), 'SERVICE_UNAVAILABLE') && stateOf($state, ORDER_A) === 4
    && clean($state));
$state = buyerPage(pageQuery(), ['orders' => orders(1), 'http' => $inactive]);
check('and an order the shop has confirmed still shows as confirmed', str_contains((string) (layout($state,
    'postpayment')['confirmation_card'] ?? ''), 'RESULT_SUCCESS_TITLE') && clean($state));

$state = buyerPage(pageQuery(), ['orders' => recorded(4), 'http' => [['GET', '/payments/' . PAYMENT_ID, 400, problem(400, 'appInactive')]]]);
check('the bound payment\'s read refused as appInactive: the service-unavailable card too', str_contains((string) (layout($state,
    'postpayment')['service_card'] ?? ''), 'SERVICE_UNAVAILABLE') && clean($state));
$state = buyerPage(pageQuery(), ['orders' => orders(4), 'http' => [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment(['referenceId' => ORDER_B]))]]]);
check('a listed payment of another reference is never taken for the order\'s', stateOf($state, ORDER_A) === 4
    && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), 'RESULT_PENDING_TITLE') && clean($state));

foreach (['PaymentHood cannot be reached' => [], 'PaymentHood fails (500)' => [['GET', 'referenceId=', 500, problem(500, 'internalError')]]] as $what => $answers) {
    $state = buyerPage(pageQuery(), ['orders' => orders(1), 'http' => $answers]);
    check("$what: an order the shop has confirmed shows as confirmed", str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''),
        'RESULT_SUCCESS_TITLE') && stateOf($state, ORDER_A) === 1 && clean($state));
    $state = buyerPage(pageQuery(), ['orders' => orders(4), 'http' => $answers]);
    check("$what: one waiting for payment shows as pending, never failed or expired", str_contains((string) (layout($state,
        'postpayment')['confirmation_card'] ?? ''), 'RESULT_PENDING_TITLE') && stateOf($state, ORDER_A) === 4 && clean($state));
}

// ---------------------------------------------------------------------------------------------------------------------
section('The checkout offers the method only where a gateway takes the cart\'s currency');

$profiles = '[{"profileId":"b6c1e0a2-1d2e-4f3a-8b4c-5d6e7f8a9b0c","name":"Stripe","providerType":"Stripe","currency":"USD",'
    . '"paymentMethodType":null,"canSaveMethods":true}]';

$state = options();
$asked = callTo($state, 'GET', '/payment-profiles');
check('a gateway takes the cart\'s currency: the method is offered', $state['result'] === true && clean($state));
check('the gateways asked for are the active app\'s, of the cart\'s currency, with its key', ($asked['url'] ?? '')
    === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP . '/payment-profiles?currency=USD'
    && ($asked['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY);
// The connect and the setup card name the store's currency as J2Commerce keeps it since 6.2.3: its component's
// config_currency, USD where the store never set it; one that is no code, or a component that can't be read, names none.
$currencyOf = function ($params, bool $throws = false): string {
    \Joomla\CMS\Component\ComponentHelper::$params = $params === null ? [] : ['com_j2commerce' => $params];
    \Joomla\CMS\Component\ComponentHelper::$throws = $throws;
    $code = \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood::storeCurrencyOf();
    \Joomla\CMS\Component\ComponentHelper::$params = [];
    \Joomla\CMS\Component\ComponentHelper::$throws = false;

    return $code;
};
check('the store\'s currency is J2Commerce\'s config_currency in its component\'s params, in capitals; USD where never set',
    $currencyOf(['config_currency' => 'eur']) === 'EUR' && $currencyOf(['config_currency' => ' GBP ']) === 'GBP'
    && $currencyOf([]) === 'USD' && $currencyOf(null) === 'USD');
check('a currency that is no code, or a component that can\'t be read, names none',
    $currencyOf(['config_currency' => 'EURO']) === '' && $currencyOf(['config_currency' => '978']) === ''
    && $currencyOf(['config_currency' => 'eur'], true) === '');

$state = options(['currency_code' => 'eur'], [['GET', '/payment-profiles?currency=EUR', 200, '[]']]);
check('none takes it (another currency, asked as EUR): not offered, and the log says so', $state['result'] === false
    && count($state['httpCalls']) === 1 && logsWith($state, 'Payment options:') === ['Payment options: not offered, no gateway takes'
    . ' the currency. currency=eur'] && clean($state));
$state = options([], [['GET', '/payment-profiles', 500, problem(500, 'internalError')]]);
check('the gateways cannot be read: not offered', $state['result'] === false && clean($state));
$state = options([], []);
check('PaymentHood cannot be reached: not offered, and the log says the gateways could not be read', $state['result'] === false
    && logsWith($state, 'Payment options:') === ['Payment options: not offered, the gateways could not be read. currency=usd']
    && clean($state));
$state = options(['order_subtotal' => '25.00'], [], ['params' => ['max_subtotal' => '10'] + PARAMS]);
check('a cart over the subtotal limit: not offered, and PaymentHood not asked', $state['result'] === false && $state['httpCalls'] === []);

// ---------------------------------------------------------------------------------------------------------------------
section('A stored token of version 1, or a key of the other mode, counts as not connected: nothing is sent with it');

$v1    = ['connection' => V1_CONNECTION];
$mixed = ['connection' => ['sandbox_token' => LIVE_KEY] + CONNECTION];

foreach ([
    'tokens of v1'                                    => $v1,
    'the live key in the sandbox app\'s place'        => $mixed,
    'no connection'                                   => ['connection' => []],
    'a key that is its prefix alone'                  => ['connection' => ['sandbox_token' => 'ph_sandbox_'] + CONNECTION],
    'no live app, in sandbox mode too'                => ['connection' => ['live_token' => '', 'live_app_id' => ''] + CONNECTION],
    'the active app\'s shop not subscribed to events' => ['connection' => ['sandbox_subscribed' => ''] + CONNECTION],
] as $what => $more) {
    $state = options([], [['GET', '/payment-profiles', 200, $profiles]], $more);
    check("$what: the method is not offered, and nothing is asked", $state['result'] === false && $state['httpCalls'] === [] && clean($state));
}

$state = options([], [['GET', '/payment-profiles', 200, $profiles]], ['connection' => ['sandbox_subscribed' => ''] + CONNECTION,
    'params' => ['sandbox' => '0'] + PARAMS]);
check('the sandbox app\'s shop not subscribed, in live mode: offered (the live app takes the payments)', $state['result'] === true
    && clean($state));
$state = pay(payQuery(), ['connection' => ['sandbox_subscribed' => ''] + CONNECTION, 'http' => checkoutAnswers()]);
check('and the pay action of an app not subscribed makes no payment: the service-unavailable card', queryOf(redirectOf($state))
    === pageQuery('display', 'unavailable') && $state['httpCalls'] === [] && clean($state));

$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], $v1 + ['http' => checkoutAnswers()]);
$target = queryOf(redirectOf($state));
check('v1 tokens: the pay action makes no call and sends the buyer to the unavailable card, never the cancel page',
    $state['ended'] === 'exit' && $target === pageQuery('display', 'unavailable') && $state['httpCalls'] === []
    && stateOf($state, ORDER_A) === 5 && clean($state));
$state = buyerPage($target);
check('and that card leaves the order as it is', str_contains((string) (layout($state, 'postpayment')['service_card'] ?? ''),
    'SERVICE_UNAVAILABLE') && $state['orderWrites'] === [] && $state['httpCalls'] === [] && clean($state));

$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['connectionFails' => true]);
check('a connection that cannot be read: the same card, never the cancel page', queryOf(redirectOf($state))
    === pageQuery('display', 'unavailable') && $state['httpCalls'] === [] && clean($state));

$state = prePaymentCard($v1);
check('v1 tokens: the pre-payment card says the payment is unavailable, and makes no call', layout($state, 'prepayment') === null
    && str_contains((string) (layout($state, 'postpayment')['service_card'] ?? ''), 'SERVICE_UNAVAILABLE') && $state['httpCalls'] === [] && clean($state));

$state = buyerPage(pageQuery(), $v1 + ['orders' => orders(4)]);
check('v1 tokens: the result page makes no call and changes nothing', $state['ended'] === 'returned' && $state['httpCalls'] === []
    && stateOf($state, ORDER_A) === 4 && clean($state));

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, $v1);
check('v1 tokens: an event, signed, is refused (401) by the token, and nothing is read', refusedEvent($state, 401,
    'Webhook rejected - invalid token'));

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
check('its tiles are the gateways v2 lists for the order\'s currency, with the key, drawn with the console\'s anonymous list'
    . ' of checkout methods, with no key sent', count($state['httpCalls']) === 2
    && $state['httpCalls'][0]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP . '/payment-profiles?currency=USD'
    && ($state['httpCalls'][0]['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY
    && str_starts_with($state['httpCalls'][1]['url'], 'https://console-api.paymenthood.com/api/apps/'
        . SANDBOX_APP . '/payment-profiles/payment-checkout-methods') && !isset($state['httpCalls'][1]['headers']['Authorization']));

$tilesOf = static function (array $state): string {
    return (string) (layout($state, 'prepayment')['html'] ?? '');
};
$state = prePaymentCard([], [profile('Stripe', 'CreditCard')], checkoutMethods('Stripe', 'PayPal'));
check('the tiles: the card form and Stripe, which take USD, never PayPal, which v2 does not list for it',
    str_contains($tilesOf($state), 'class="ph-icon ph-icon-card"') && str_contains($tilesOf($state), 'alt="Stripe"')
    && !str_contains($tilesOf($state), 'alt="PayPal"') && clean($state));
$state = prePaymentCard([], [profile('PayPal', 'Paypal')], checkoutMethods('Stripe', 'PayPal'));
check('only PayPal for USD: its tile alone, and no card form, as no gateway of USD takes cards',
    !str_contains($tilesOf($state), 'class="ph-icon ph-icon-card"') && str_contains($tilesOf($state), 'alt="PayPal"')
    && !str_contains($tilesOf($state), 'alt="Stripe"') && linkOf($tilesOf($state), 'id="ph_pay_btn"') !== '' && clean($state));

$state = prePaymentCard([], [profile('Test', null)], checkoutMethods('Stripe'));
check('a gateway the console has no icon for (the sandbox\'s Test provider): a tile with its name, and the pay button',
    str_contains($tilesOf($state), '<span class="ph-icon ph-icon-name">Test</span>') && !str_contains($tilesOf($state), 'alt="Stripe"')
    && linkOf($tilesOf($state), 'id="ph_pay_btn"') !== '' && !str_contains($tilesOf($state), 'SERVICE_UNAVAILABLE') && clean($state));
$state = prePaymentCard([], [profile('Stripe', 'CreditCard'), profile('Stripe', 'CreditCard')], checkoutMethods('Stripe'));
check('two gateways of one provider: one tile', substr_count($tilesOf($state), 'alt="Stripe"') === 1 && clean($state));

foreach (['none takes USD' => [[], 200], 'the list cannot be read' => [null, 500]] as $what => [$listed, $code]) {
    $state = request([
        'method'    => 'onPrePayment',
        'eventName' => 'onJ2CommercePrePayment',
        'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'orderpayment_amount' => 25.0]],
        'http'      => [['GET', '/payment-profiles?currency=USD', $code, $listed === null ? problem(500, 'internalError') : '[]'],
            ['GET', 'payment-checkout-methods', 200, checkoutMethods('Stripe')]],
    ]);
    check("$what: no tile and no pay button, the card says the payment is unavailable, and the console is not asked",
        str_contains($tilesOf($state), 'SERVICE_UNAVAILABLE') && linkOf($tilesOf($state), 'id="ph_pay_btn"') === ''
        && count($state['httpCalls']) === 1 && clean($state));
}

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

    $state = pay($query, ['http' => checkoutAnswers()]);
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

foreach (['with no session at all' => '', 'in another browser\'s session' => OTHER_SESSION] as $what => $session) {
    $state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['session' => $session, 'http' => checkoutAnswers()]);
    check("the pay link, $what: the payment is made and the buyer sent to PaymentHood", $state['ended'] === 'exit'
        && redirectOf($state) === SESSION_URL && stateOf($state, ORDER_A) === 4 && clean($state));

    foreach (['' => 'the return', 'display' => 'the result page', 'process' => 'paction=process', 'callback' => 'paction=callback'] as $paction => $page) {
        $state = buyerPage(pageQuery($paction), ['session' => $session, 'orders' => orders(4)]);
        check("$page, $what: taken, the order settled from the API and shown", $state['ended'] === 'returned' && $state['status'] !== 403
            && asked($state, 'GET', 'referenceId=' . ORDER_A) && stateOf($state, ORDER_A) === 1
            && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), '25.00') && clean($state));
    }

    $state = buyerPage(pageQuery('display', 'create_failed'), ['session' => $session]);
    $retry = linkOf((string) (layout($state, 'postpayment')['service_card'] ?? ''), 'class="phrc-err-retry"');
    check("the retry, $what: the pay action with the proof", queryOf($retry) === payQuery() && clean($state));

    $state = buyerPage(pageQuery('cancel'), ['session' => $session, 'http' => paymentAnswers(OPEN)]);
    check("the cancel, $what: the order, which waits for payment, is cancelled", stateOf($state, ORDER_A) === 6
        && count($state['history']) === 1 && clean($state));
}

// ---------------------------------------------------------------------------------------------------------------------
section('A return J2Commerce turns away before the plugin runs (no order in the session, the order settled): its result page');

// Joomla routes a request (onAfterRoute) before J2Commerce's checkout.confirmPayment runs it, and J2Commerce's system plugin
// imports this group before that. Without a form token, J2Commerce 6 takes a return only for the order its session holds,
// else for an order of the gateway that is not settled yet (CheckoutController::isGatewayReturnFor); a settled one it sends
// to the checkout before any payment plugin runs. These checks stand in for the request as Joomla routed it.
const CONFIRMATION_OF_A = 'index.php?option=com_j2commerce&view=confirmation&order_id=' . ORDER_A . '&token=' . TOKEN_A;

// The result page the plugin keeps for an order's confirmation page, in the session's slot of that order; and J2Commerce's
// own slot, which its confirmation page reads.
const PAGE_OF           = 'plg_j2commerce_payment_paymenthood.result_';
const J2COMMERCE_PAGE   = 'j2commerce.confirmation_plugin_html';

function routedReturn(array $query, array $more = []): array
{
    return request($more + [
        'method'    => 'onAfterRoute',
        'eventName' => 'onAfterRoute',
        'query'     => $query,
        'orders'    => recorded(1),
        'http'      => paymentAnswers(),
    ]);
}

/** A request the plugin leaves to J2Commerce: nothing asked, shown, kept or changed, and no end of its own. */
function leftToJ2Commerce(array $state, array $userState = []): bool
{
    return $state['ended'] === 'returned' && $state['redirect'] === null && $state['output'] === '' && $state['httpCalls'] === []
        && $state['layouts'] === [] && $state['orderWrites'] === [] && $state['userState'] === $userState && clean($state);
}

check('the plugin takes Joomla\'s onAfterRoute', (\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood::getSubscribedEvents()
    ['onAfterRoute'] ?? null) === 'onAfterRoute');

foreach (['no session' => [], 'another payment method\'s order in the session' => ['j2commerce.order_id' => ORDER_C]] as $what => $userState) {
    foreach (['' => 'the return', 'display' => 'the result page'] as $paction => $page) {
        $state = routedReturn(pageQuery($paction), ['userState' => $userState, 'session' => '']);
        check("$page, $what, of an order a payment event confirmed: its result page, kept in the session's slot of that order"
            . ' alone, J2Commerce\'s own slot left as it is', ($state['userState'][PAGE_OF . ORDER_A] ?? null) === '[layout:postpayment]'
            && !array_key_exists(J2COMMERCE_PAGE, $state['userState'])
            && (layout($state, 'postpayment')['payment_state'] ?? '') === 'paid' && stateOf($state, ORDER_A) === 1);
        check("and the buyer sent to J2Commerce's confirmation page of the order, by its token", $state['ended'] === 'redirect'
            && $state['redirect'] === CONFIRMATION_OF_A && count(logsWith($state, 'Return without the order in the session')) === 1
            && clean($state));
    }
}

$state = routedReturn(pageQuery(), ['orders' => recorded(6)]);
check('an order cancelled (the status the plugin sets for a payment taken and then refunded or lost), no session: taken the'
    . ' same way', $state['redirect'] === CONFIRMATION_OF_A && is_string($state['userState'][PAGE_OF . ORDER_A] ?? null) && clean($state));

// Two returns of two orders, in two tabs of one session: each order keeps its own page.
$bothSettled = recorded(1);
$bothSettled[ORDER_B]['order_state_id'] = 1;
$first       = routedReturn(pageQuery(), ['orders' => $bothSettled]);
$second      = routedReturn(['order_id' => ORDER_B, 'ph_proof' => proof(ORDER_B)] + pageQuery(),
    ['orders' => $bothSettled, 'userState' => $first['userState']]);
check('two returns of two orders keep two pages, each in its order\'s slot', is_string($second['userState'][PAGE_OF . ORDER_A] ?? null)
    && is_string($second['userState'][PAGE_OF . ORDER_B] ?? null)
    && $second['redirect'] === 'index.php?option=com_j2commerce&view=confirmation&order_id=' . ORDER_B . '&token=' . TOKEN_B
    && clean($first) && clean($second));

// J2Commerce's confirmation page, as Joomla routed it: the page kept for its order goes into J2Commerce's slot, which the page
// reads next, and leaves the order's slot; another order's page stays kept for its own.
$kept         = [PAGE_OF . ORDER_A => 'page of A', PAGE_OF . ORDER_B => 'page of B'];
$confirmation = static fn (string $orderId, string $token, array $userState): array => routedReturn(['option' => 'com_j2commerce',
    'view' => 'confirmation', 'order_id' => $orderId, 'token' => $token], ['userState' => $userState, 'http' => []]);
$state = $confirmation(ORDER_B, TOKEN_B, $kept);
check('the confirmation page of order B: B\'s page in J2Commerce\'s slot, B\'s slot emptied, A\'s page still kept',
    ($state['userState'][J2COMMERCE_PAGE] ?? null) === 'page of B' && ($state['userState'][PAGE_OF . ORDER_B] ?? null) === null
    && ($state['userState'][PAGE_OF . ORDER_A] ?? null) === 'page of A' && $state['ended'] === 'returned' && $state['redirect'] === null
    && $state['httpCalls'] === [] && clean($state));
$state = $confirmation(ORDER_A, TOKEN_A, $state['userState']);
check('then the confirmation page of order A, in the other tab: A\'s page', ($state['userState'][J2COMMERCE_PAGE] ?? null) === 'page of A'
    && ($state['userState'][PAGE_OF . ORDER_A] ?? null) === null && clean($state));
$state = $confirmation(ORDER_A, TOKEN_A, [J2COMMERCE_PAGE => 'J2Commerce\'s own return']);
check('the confirmation page of an order with no page kept: J2Commerce\'s slot left as its own return set it',
    leftToJ2Commerce($state, [J2COMMERCE_PAGE => 'J2Commerce\'s own return']));

foreach ([
    'the session holds the order'                       => [[], ['j2commerce.order_id' => ORDER_A]],
    'the session holds another order of PaymentHood\'s'  => [[], ['j2commerce.order_id' => ORDER_B]],
    'an order New (no payment yet)'                     => [['orders' => recorded(5)], []],
    'an order pending'                                  => [['orders' => recorded(4)], []],
    'an order failed'                                   => [['orders' => recorded(3)], []],
    'an order shipped (no status the settings name)'    => [['orders' => recorded(7)], []],
    'an order processed (no status the settings name)'  => [['orders' => recorded(2)], []],
    'an order in a custom unpaid status'                => [['orders' => recorded(9)], []],
    'no proof'                                          => [['query' => ['ph_proof' => ''] + pageQuery()], []],
    'a wrong proof'                                     => [['query' => ['ph_proof' => WRONG_PROOF] + pageQuery()], []],
    'an order paid otherwise, with its proof'           => [['query' => ['order_id' => ORDER_C, 'ph_proof' => proof(ORDER_C)] + pageQuery()], []],
    'an order that is not there'                        => [['query' => ['order_id' => NO_ORDER] + pageQuery()], []],
    'the cancel'                                        => [['query' => pageQuery('cancel')], []],
    'paction=process'                                   => [['query' => pageQuery('process')], []],
    'a POST'                                            => [['httpMethod' => 'POST'], []],
    'another payment method\'s return'                  => [['query' => ['orderpayment_type' => 'payment_cash'] + pageQuery()], []],
    'another task of the checkout'                      => [['query' => ['task' => 'checkout.confirm'] + pageQuery()], []],
    'another component'                                 => [['query' => ['option' => 'com_content'] + pageQuery()], []],
    'the administrator'                                 => [['client' => 'administrator', 'user' => ['id' => 7]], []],
    'values in parts'                                   => [['query' => ['task' => ['checkout.confirmPayment'], 'paction' => ['']] + pageQuery()], []],
] as $what => [$more, $userState]) {
    $state = routedReturn($more['query'] ?? pageQuery(), ['userState' => $userState] + $more);
    check("$what: left to J2Commerce, which takes it to the plugin's own page, or turns it away", leftToJ2Commerce($state, $userState));
}

// ---------------------------------------------------------------------------------------------------------------------
section('The pay action: the payment of the merchant API v2, its checkout session, and the proof on every address');

$state   = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => checkoutAnswers()]);
$create  = callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments');
$session = callTo($state, 'POST', '/checkout-sessions');
$sent    = json_decode((string) ($create['body'] ?? ''), true);
$return  = (string) ($sent['returnUrl'] ?? '');
check('the payment is made, then its checkout session, and the buyer sent to the session\'s address', $state['ended'] === 'exit'
    && redirectOf($state) === SESSION_URL && count($state['httpCalls']) === 2 && $state['httpCalls'][0] === $create && clean($state));
check('the payment is made at the merchant API v2 with the sandbox app\'s key',
    ($create['url'] ?? '') === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP . '/payments'
    && ($create['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY
    && ($create['headers']['Content-Type'] ?? '') === 'application/json');
check('it is the order\'s, by its reference, with its amount as v2 writes money, captured at once', is_array($sent)
    && $sent['referenceId'] === ORDER_A && $sent['amount'] === ['value' => '25.00', 'currency' => 'USD']
    && $sent['captureMode'] === 'automatic' && $sent['order'] === ['id' => ORDER_A, 'description' => 'Order ' . ORDER_A]);
check('and nothing v2 does not take: no webhook address, no line items, no profile chosen',
    is_array($sent) && array_keys($sent) === ['referenceId', 'amount', 'captureMode', 'customer', 'order', 'returnUrl']);
check('a guest is the customer guest-<order id>, the same at every try, with the e-mail', is_array($sent)
    && $sent['customer'] === ['customerId' => 'guest-' . ORDER_A, 'email' => 'buyer.a@example.com']);
check('the checkout session is asked for that payment, with {}, and the same key',
    ($session['url'] ?? '') === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP . '/payments/' . PAYMENT_ID . '/checkout-sessions'
    && ($session['body'] ?? null) === '{}' && ($session['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY);
check('the order is pending from then on, its payment bound to it, under its row\'s lock, with the line of its history that'
    . ' tells it', stateOf($state, ORDER_A) === 4 && recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, 'created'] && locked($state)
    && ($state['history'][0]['comment'] ?? '') === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT(PaymentInitiated, created,'
        . ' paymentId=' . PAYMENT_ID . ')');
check('the binding says the order is not confirmed for its payment yet', (json_decode((string) ($state['orders'][ORDER_A]['transaction_details']
    ?? ''), true)['paymenthood']['paid'] ?? null) === false);
check('the address PaymentHood sends the buyer back to is the result page, with the order\'s proof', queryOf($return) === pageQuery()
    && str_starts_with($return, World::BASE . 'index.php?'));

// The addresses the shop gives out are on its public address, never the host a request names, which its sender chooses.
$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => checkoutAnswers(), 'requestBase' => 'https://forged.example/']);
$return = (string) (json_decode((string) (callTo($state, 'POST', '/payments')['body'] ?? ''), true)['returnUrl'] ?? '');
check('a request naming another host: the return address is on the address the shop was connected from', str_starts_with($return,
    'https://shop.example/index.php?') && queryOf($return) === pageQuery() && clean($state));
$state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => checkoutAnswers(), 'requestBase' => 'https://forged.example/',
    'liveSite' => 'https://www.shop.example/store']);
$return = (string) (json_decode((string) (callTo($state, 'POST', '/payments')['body'] ?? ''), true)['returnUrl'] ?? '');
check('and a live_site set since the connect changes nothing until the next connect, which moves the events there too',
    str_starts_with($return, 'https://shop.example/index.php?') && clean($state));

$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], [
    'orders'    => orders(5, TOKEN_A, 42),
    'orderInfo' => [ORDER_A => ['billing_first_name' => 'Ada', 'billing_last_name' => 'Lovelace', 'billing_phone_1' => '+44 20 7946-0958']],
    'http'      => checkoutAnswers(),
]);
$sent = json_decode((string) (callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments')['body'] ?? ''), true);
check('a registered buyer is the customer of the shop\'s user id, with the names and the telephone in E.164', is_array($sent)
    && $sent['customer'] === ['customerId' => '42', 'givenName' => 'Ada', 'familyName' => 'Lovelace', 'email' => 'buyer.a@example.com',
        'telephone' => '+442079460958'] && clean($state));
$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], [
    'orders'    => orders(5, TOKEN_A, 42),
    'orderInfo' => [ORDER_A => ['billing_phone_1' => '020 7946 0958']],
    'http'      => checkoutAnswers(),
]);
$sent = json_decode((string) (callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments')['body'] ?? ''), true);
check('a telephone that is not E.164 is not sent', is_array($sent) && !isset($sent['customer']['telephone']) && clean($state));

$state = buyerPage(pageQuery(), ['orders' => orders(4), 'session' => '']);
check('the return address is taken, in no session too: the result page asks the API, settles the order and shows it', $state['ended'] === 'returned'
    && $state['status'] !== 403 && asked($state, 'GET', 'referenceId=' . ORDER_A) && stateOf($state, ORDER_A) === 1
    && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), '25.00') && clean($state));

$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => checkoutAnswers([200, null])]);
check('the same payment sent again (200): its checkout goes on', redirectOf($state) === SESSION_URL && stateOf($state, ORDER_A) === 4
    && clean($state));

$conflict = [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.')];
$state    = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => array_merge(checkoutAnswers($conflict),
    [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment(OPEN))]])]);
check('the order\'s reference holds a payment of its amount and currency, other input (a customer that changed): it is gone on with',
    redirectOf($state) === SESSION_URL && asked($state, 'GET', '/v2/apps/' . SANDBOX_APP . '/payments?referenceId=' . ORDER_A . '&pageSize=1')
    && asked($state, 'POST', '/checkout-sessions') && recordOfA($state)[0] === PAYMENT_ID && clean($state));

foreach ([
    'another amount'   => ['amount' => ['value' => '20.00', 'currency' => 'USD']],
    'another currency' => ['amount' => ['value' => '25.00', 'currency' => 'EUR']],
] as $what => $changes) {
    $state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => array_merge(checkoutAnswers($conflict),
        [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment($changes + OPEN))]])]);
    check("the order's reference holds a payment of $what (a total edited since): nothing starts, \"contact the store\", nothing"
        . ' recorded', queryOf(redirectOf($state)) === pageQuery('display', 'contact') && !asked($state, 'POST', '/checkout-sessions')
        && recordOfA($state)[0] === '' && stateOf($state, ORDER_A) === 5 && clean($state));
}

$state = pay(payQuery(), ['orders' => recorded(5, '06ABQ3Z1M8K2XRWE'), 'http' => array_merge(checkoutAnswers($conflict),
    [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment(OPEN))]])]);
check('a payment of the order\'s amount its reference holds, the order bound to another one: never bound in its place, and'
    . ' the buyer is not sent to pay it ("contact the store")', queryOf(redirectOf($state)) === pageQuery('display', 'contact')
    && recordOfA($state)[0] === '06ABQ3Z1M8K2XRWE' && $state['orderWrites'] === [] && clean($state));

// The order's payment is bound to it before the buyer is sent to pay it, and never in place of another.
$bindings = [
    'the order bound to another payment'            => [['orders' => recorded(5, '06ABQ3Z1M8K2XRWE')], 'contact'],
    'the order holding another gateway\'s transaction' => [['orders' => array_replace_recursive(orders(), [ORDER_A => ['transaction_id' => 'pi_3OtherGateway']])], 'contact'],
    'the order turned to another payment method meanwhile' => [['onLock' => [ORDER_A => ['orderpayment_type' => 'payment_cash']]], 'contact'],
    'the binding that cannot be written'            => [['storeFails' => true], 'retry'],
];

foreach ($bindings as $what => [$more, $phError]) {
    $state = pay(payQuery(), $more + ['http' => checkoutAnswers()]);
    check("$what: the buyer is not sent to pay (\"$phError\"), and the order is not changed", queryOf(redirectOf($state))
        === pageQuery('display', $phError) && redirectOf($state) !== SESSION_URL && $state['history'] === []
        && stateOf($state, ORDER_A) === 5 && clean($state));
}

$state = pay(payQuery(), ['orders' => orders(4), 'http' => checkoutAnswers([200, null])]);
check('a pay retry binds the order\'s payment without a line in its history, so it writes no state of the payment either',
    redirectOf($state) === SESSION_URL && recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, ''] && $state['history'] === []
    && clean($state));
$state = pay(payQuery(), ['orders' => recorded(4, PAYMENT_ID, SANDBOX_APP, ''), 'http' => checkoutAnswers([200, null])]);
check('and one bound already writes nothing', redirectOf($state) === SESSION_URL && $state['orderWrites'] === [] && clean($state));

$problemDetail = 'Rejected ph_live_SECRETKEY0123456789 at https://merchant-api.example/x?token=abc and a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0';

foreach ([
    'the app is inactive (the payment refused)'          => [[['POST', '/payments', 400, problem(400, 'appInactive', 'App is not active.')]], 'inactive'],
    'the app is inactive (its checkout session refused)' => [[['POST', '/checkout-sessions', 400, problem(400, 'appInactive', 'App is not active.')],
        ['POST', '/payments', 201, paymentJson(OPEN)]], 'inactive'],
    'the order is paid already'                          => [array_merge(checkoutAnswers($conflict), [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment())]]), ''],
    'the order\'s payment expired (one payment per order)' => [checkoutAnswers([200, paymentJson(['status' => 'expired'] + OPEN)]), 'contact'],
    'the order\'s payment failed (one payment per order)'  => [checkoutAnswers([200, paymentJson(['status' => 'failed'] + OPEN)]), 'contact'],
    'the payment ended as its session was asked for'     => [[['POST', '/checkout-sessions', 409, problem(409, 'paymentNotOpen', 'The payment is paid or ended.')],
        ['POST', '/payments', 201, paymentJson(OPEN)]], ''],
    'a currency no gateway takes'                        => [[['POST', '/payments', 400, problem(400, 'invalidPaymentProfile',
        'Can not find any profile for the app for specific currency.')]], 'currency'],
    'a refusal for good (400 invalidRequest)'            => [[['POST', '/payments', 400, problem(400, 'invalidRequest', $problemDetail)]], 'create_failed'],
    'a fault of PaymentHood\'s (500)'                    => [[['POST', '/payments', 500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')]], 'retry'],
    'PaymentHood cannot be reached'                      => [[], 'retry'],
    'an answer of 201 that is not the order\'s payment'  => [checkoutAnswers([201, paymentJson(['referenceId' => ORDER_B] + OPEN)]), 'retry'],
    'an answer of 201 with an empty body'                => [[['POST', '/payments', 201, '']], 'retry'],
    'an answer of 200 that is null'                      => [[['POST', '/payments', 200, 'null']], 'retry'],
    'an answer of 201 that is no JSON'                   => [[['POST', '/payments', 201, '<html>proxy</html>']], 'retry'],
    'an answer of 202 with no payment'                   => [[['POST', '/payments', 202, '{}']], 'retry'],
    'a payment of a status this version does not know'   => [checkoutAnswers([201, paymentJson(['status' => 'reversed'] + OPEN)]), 'retry'],
    'a conflict whose payment cannot be read'            => [array_merge(checkoutAnswers($conflict), [['GET', 'referenceId=', 500, problem(500, 'internalError')]]), 'retry'],
    'no checkout session can be made'                    => [[['POST', '/checkout-sessions', 500, problem(500, 'internalError')], ['POST', '/payments', 201, paymentJson(OPEN)]], 'retry'],
] as $what => [$answers, $phError]) {
    $state  = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => $answers]);
    $target = queryOf(redirectOf($state));
    check("$what: the buyer goes to the result page (" . ($phError === '' ? 'as it is' : $phError) . "), with the order's proof",
        $state['ended'] === 'exit' && $target === pageQuery('display', $phError) && stateOf($state, ORDER_A) === 5 && clean($state));

    if ($phError === '' && $what !== 'the payment ended as its session was asked for') {
        check("$what: no checkout session is asked for", !asked($state, 'POST', '/checkout-sessions'));
    }

    if ($phError === 'create_failed') {
        $line = logsWith($state, 'No payment made (refused)')[0] ?? '';
        check("$what: the log keeps the problem's status, code and trace id, and redacts its detail", str_contains($line,
            'HTTP 400 invalidRequest: Rejected ph_live_…') && str_contains($line, 'trace id 00-4bf92f35-01')
            && !str_contains($line, 'SECRETKEY') && !str_contains($line, 'token=abc') && !str_contains($line, 'a1b2c3d4e5f6a7b8'));
    }

    $page = buyerPage($target, ['session' => '']);
    check("$what: and that page takes the address, in no session too", $page['ended'] === 'returned' && $page['status'] !== 403 && clean($page));
}

$state = pay(payQuery(), ['http' => checkoutAnswers([201, paymentJson(['status' => 'reversed'] + OPEN)])]);
check('a payment of a status this version does not know is never bound, nor its checkout asked for', recordOfA($state)
    === ['', '', ''] && !asked($state, 'POST', '/checkout-sessions') && $state['orderWrites'] === [] && clean($state));

foreach ([
    'create_failed' => ['PAYMENT_ERROR_TITLE', true],
    'retry'         => ['PAYMENT_RETRY_TITLE', true],
    'currency'      => ['CURRENCY_TITLE', false],
    'contact'       => ['CONTACT_TITLE', false],
] as $phError => [$title, $retry]) {
    $state = buyerPage(pageQuery('display', $phError));
    $card  = (string) (layout($state, 'postpayment')['service_card'] ?? '');
    check("the $phError card: its own texts, " . ($retry ? 'and the pay action to try again' : 'and no retry'), str_contains($card, $title)
        && (queryOf(linkOf($card, 'class="phrc-err-retry"')) === ($retry ? payQuery() : [])) && $state['httpCalls'] === []
        && $state['orderWrites'] === [] && clean($state));
}

foreach ([1 => 'confirmed', 7 => 'shipped'] as $status => $name) {
    $state = buyerPage(pageQuery('display', 'retry'), ['orders' => orders($status)]);
    check("a card of the pay action kept in an address, the order $name since: the order shown as it is, never the card",
        (layout($state, 'postpayment')['service_card'] ?? null) === null && str_contains((string) (layout($state, 'postpayment')
        ['confirmation_card'] ?? ''), 'RESULT_SUCCESS_TITLE') && clean($state));
}

check('the currency card says the store can\'t take payments in this currency', str_contains((string) (layout(buyerPage(pageQuery('display',
    'currency')), 'postpayment')['service_card'] ?? ''), 'CURRENCY_MESSAGE'));

foreach ([1 => 'confirmed', 7 => 'shipped'] as $status => $name) {
    $state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['orders' => orders($status), 'http' => checkoutAnswers()]);
    check("an order $name already is not paid again: the result page, and no call", queryOf(redirectOf($state)) === pageQuery('display')
        && $state['httpCalls'] === [] && stateOf($state, ORDER_A) === $status && clean($state));
}

$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['orders' => orders(6), 'http' => checkoutAnswers()]);
check('an order its buyer cancelled may still be paid, and stays cancelled until it is: never back to pending',
    redirectOf($state) === SESSION_URL && stateOf($state, ORDER_A) === 6 && recordOfA($state)[0] === PAYMENT_ID && clean($state));

// ---------------------------------------------------------------------------------------------------------------------
section('Money in its currency\'s own decimals, as PaymentHood takes and writes it (CurrencyDecimals, ISO 4217)');

/** The orders, order A's total and currency the ones given, as J2Commerce keeps a total: with five decimals. */
function ordersIn(string $currency, string $total, int $stateOfA = 5, ?array $orders = null): array
{
    $orders = $orders ?? orders($stateOfA);

    $orders[ORDER_A]['currency_code'] = $currency;
    $orders[ORDER_A]['order_total']   = $total;

    return $orders;
}

check('the decimals are ISO 4217\'s, as PaymentHood\'s table has them: JPY and KRW none, USD and EUR two, KWD three, CLF'
    . ' four, a code it does not name two, in any case', CurrencyDecimals::of('JPY') === 0 && CurrencyDecimals::of('KRW') === 0
    && CurrencyDecimals::of('USD') === 2 && CurrencyDecimals::of('EUR') === 2 && CurrencyDecimals::of('KWD') === 3
    && CurrencyDecimals::of('CLF') === 4 && CurrencyDecimals::of('XYZ') === 2 && CurrencyDecimals::of(' jpy ') === 0);

foreach ([
    ['1234.00000', 'JPY', '1234'],
    [1234.0, 'JPY', '1234'],
    [1233.9999999999998, 'JPY', '1234'],
    ['12.50000', 'USD', '12.50'],
    [12.5, 'USD', '12.50'],
    [25, 'USD', '25.00'],
    [0.1 + 0.2, 'USD', '0.30'],
    ['1.50000', 'KWD', '1.500'],
    ['2.5', 'CLF', '2.5000'],
    ['1234.56000', 'JPY', '1235'],
    ['1234.49999', 'JPY', '1234'],
    ['12.34500', 'USD', '12.35'],
    ['999.99500', 'USD', '1000.00'],
    [100000000.01, 'USD', '100000000.01'],
    ['123456789012345678.99', 'USD', '123456789012345678.99'],
    [1.4999999994, 'JPY', '1'],
] as [$amount, $currency, $text]) {
    check(var_export($amount, true) . " $currency is written \"$text\"" . match ($text) {
        '1235', '1234', '12.35', '1000.00' => ': rounded once, half up, to its currency\'s decimals, as J2Commerce shows it',
        '100000000.01', '123456789012345678.99' => ': a large amount with no float\'s noise',
        '1'                                => ': rounded once, never first to other decimals',
        default                            => '',
    }, CurrencyDecimals::format($amount, $currency) === $text);
}

check('an amount PaymentHood writes is read in its currency\'s minor unit: "1234" JPY 1234, "12.50" USD 1250, "1.500" KWD 1500',
    ApiClient::minorUnits(['value' => '1234', 'currency' => 'JPY']) === 1234
    && ApiClient::minorUnits(['value' => '12.50', 'currency' => 'USD']) === 1250
    && ApiClient::minorUnits(['value' => '1.500', 'currency' => 'KWD']) === 1500
    && CurrencyDecimals::minorUnits('1234.00000', 'JPY') === 1234);
check('and one that is no amount of its currency is none: a fraction of a yen, no number, no value',
    ApiClient::minorUnits(['value' => '1234.5', 'currency' => 'JPY']) === null
    && ApiClient::minorUnits(['value' => 'abc', 'currency' => 'USD']) === null && ApiClient::minorUnits(['currency' => 'USD']) === null
    && ApiClient::minorUnits(null) === null);
check('nor one PaymentHood never writes: "1234.00" of JPY, "1e3", a number, a sign, or one past PHP_INT_MAX in minor units',
    ApiClient::minorUnits(['value' => '1234.00', 'currency' => 'JPY']) === null
    && ApiClient::minorUnits(['value' => '1e3', 'currency' => 'JPY']) === null
    && ApiClient::minorUnits(['value' => 1234, 'currency' => 'JPY']) === null
    && ApiClient::minorUnits(['value' => '-12.50', 'currency' => 'USD']) === null
    && ApiClient::minorUnits(['value' => '92233720368547758.08', 'currency' => 'USD']) === null
    && ApiClient::minorUnits(['value' => '92233720368547758.07', 'currency' => 'USD']) === PHP_INT_MAX);
check('a buyer reads an amount in its currency\'s decimals, its thousands grouped: "1,234" yen, "1,234.50" dollars',
    CurrencyDecimals::display('1234.00000', 'JPY') === '1,234' && CurrencyDecimals::display(1234.5, 'USD') === '1,234.50');

foreach ([
    'a yen order of 1234.00000'    => ['JPY', '1234.00000', '1234'],
    'a dollar order of 12.50000'   => ['USD', '12.50000', '12.50'],
    'a dinar order of 1.50000 KWD' => ['KWD', '1.50000', '1.500'],
] as $what => [$currency, $total, $value]) {
    $state = pay(payQuery(), ['orders' => ordersIn($currency, $total), 'http' => checkoutAnswers()]);
    $sent  = json_decode((string) (callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments')['body'] ?? ''), true);
    check("$what: the payment asks \"$value\" $currency, in its currency's own decimals, and the buyer goes to pay it",
        ($sent['amount'] ?? null) === ['value' => $value, 'currency' => $currency] && redirectOf($state) === SESSION_URL
        && recordOfA($state)[0] === PAYMENT_ID && clean($state));
}

$state = pay(payQuery(), ['orders' => ordersIn('JPY', '1234.56000'), 'http' => checkoutAnswers()]);
$sent  = json_decode((string) (callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments')['body'] ?? ''), true);
check('a yen order whose total has a fraction (a tax\'s): asked as J2Commerce shows it, rounded half up to "1235", and the'
    . ' buyer goes to pay it', ($sent['amount'] ?? null) === ['value' => '1235', 'currency' => 'JPY']
    && redirectOf($state) === SESSION_URL && recordOfA($state)[0] === PAYMENT_ID && clean($state));

$refusal = [400, problem(400, 'invalidRequest', 'The amount is above the gateway\'s limit.')];
$state   = pay(payQuery(), ['orders' => ordersIn('JPY', '1234.00000'), 'http' => checkoutAnswers($refusal)]);
check('a yen payment PaymentHood refuses: the buyer\'s payment error, its reason in the log as an error, and nothing is recorded',
    queryOf(redirectOf($state)) === pageQuery('display', 'create_failed') && !asked($state, 'POST', '/checkout-sessions')
    && recordOfA($state) === ['', '', ''] && stateOf($state, ORDER_A) === 5
    && str_contains(errorsWith($state, 'No payment made (refused)')[0] ?? '', 'above the gateway') && clean($state));

$state = pay(payQuery(), ['orders' => ordersIn('JPY', '1234.00000'), 'http' => array_merge(checkoutAnswers($conflict),
    [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment(['amount' => ['value' => '1234', 'currency' => 'JPY']] + OPEN))]])]);
check('a yen order whose reference holds a payment of "1234" JPY: its amount, so the order\'s own, gone on with',
    redirectOf($state) === SESSION_URL && recordOfA($state)[0] === PAYMENT_ID && clean($state));

$yen    = ['amount' => ['value' => '1234', 'currency' => 'JPY'], 'capturedAmount' => ['value' => '1234', 'currency' => 'JPY'], 'fees' => null];
$dinars = ['amount' => ['value' => '1.500', 'currency' => 'KWD'], 'capturedAmount' => ['value' => '1.500', 'currency' => 'KWD'], 'fees' => null];
foreach ([
    'captured "1234" JPY, the order\'s total 1234.00000 JPY: paid'
        => [ordersIn('JPY', '1234.00000', 4), $yen, 1, 'changed', 'captured 1234 JPY'],
    'captured "1233" JPY: less than the order\'s total, unchanged'
        => [ordersIn('JPY', '1234.00000', 4), ['capturedAmount' => ['value' => '1233', 'currency' => 'JPY']] + $yen, 4, 'skipped', ''],
    'captured "1234" JPY of an order of 1234.56000 JPY, which is 1235 yen: less, unchanged'
        => [ordersIn('JPY', '1234.56000', 4), $yen, 4, 'skipped', ''],
    'captured "1235" JPY of an order of 1234.56000 JPY: paid'
        => [ordersIn('JPY', '1234.56000', 4), ['amount' => ['value' => '1235', 'currency' => 'JPY'],
            'capturedAmount' => ['value' => '1235', 'currency' => 'JPY']] + $yen, 1, 'changed', 'captured 1235 JPY'],
    'captured "1234.00" JPY, as PaymentHood never writes yen: unchanged'
        => [ordersIn('JPY', '1234.00000', 4), ['capturedAmount' => ['value' => '1234.00', 'currency' => 'JPY']] + $yen, 4, 'skipped', ''],
    'captured "1.500" KWD, the order\'s total 1.50000 KWD: paid'
        => [ordersIn('KWD', '1.50000', 4), $dinars, 1, 'changed', 'captured 1.500 KWD'],
    'captured "1.499" KWD, a fils less than the order\'s total: unchanged'
        => [ordersIn('KWD', '1.50000', 4), ['capturedAmount' => ['value' => '1.499', 'currency' => 'KWD']] + $dinars, 4, 'skipped', ''],
    'refunded "1234" of "1234" JPY captured: refunded in whole, the failed status'
        => [ordersIn('JPY', '1234.00000', 1, recorded(1)), ['refundedAmount' => ['value' => '1234', 'currency' => 'JPY'],
            'readyForFulfillment' => false] + $yen, 3, 'changed', 'captured 1234 JPY, refunded 1234 JPY'],
    'refunded "234" of "1234" JPY captured: a part, a note in the order\'s history'
        => [ordersIn('JPY', '1234.00000', 1, recorded(1)), ['refundedAmount' => ['value' => '234', 'currency' => 'JPY'],
            'readyForFulfillment' => false] + $yen, 1, 'noted', 'captured 1234 JPY, refunded 234 JPY'],
] as $what => [$orders, $changes, $to, $result, $summary]) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => $orders,
        'http' => [['GET', '/payments/' . PAYMENT_ID, 200, paymentJson($changes)]]]);
    check("$what ($result)", $state['status'] === 200 && stateOf($state, ORDER_A) === $to
        && (json_decode($state['output'], true)['result'] ?? null) === $result
        && ($result === 'skipped' ? $state['orderWrites'] === [] : recordOfA($state) === [PAYMENT_ID, SANDBOX_APP, $summary])
        && clean($state));
}

$state = buyerPage(pageQuery(), ['orders' => ordersIn('JPY', '1234.00000', 4), 'http' => paymentAnswers($yen)]);
$card  = (string) (layout($state, 'postpayment')['confirmation_card'] ?? '');
check('the yen order\'s return: "1234" JPY read back settles it, and the page shows ¥1,234, never 1,234.00',
    stateOf($state, ORDER_A) === 1 && str_contains($card, '<p class="phrc-amt">&yen;1,234</p>') && !str_contains($card, '1,234.00')
    && clean($state));
$state = buyerPage(pageQuery(), ['orders' => ordersIn('SEK', '100.00000', 4), 'http' => paymentAnswers(['amount'
    => ['value' => '100.00', 'currency' => 'SEK'], 'capturedAmount' => ['value' => '100.00', 'currency' => 'SEK'], 'fees' => null])]);
$card  = (string) (layout($state, 'postpayment')['confirmation_card'] ?? '');
check('a krona order\'s page shows 100.00 and its code, with no dollar sign', stateOf($state, ORDER_A) === 1
    && str_contains($card, '<p class="phrc-amt">100.00</p>') && str_contains($card, '<p class="phrc-cur">SEK</p>') && clean($state));

$state = request([
    'method'    => 'onPrePayment',
    'eventName' => 'onJ2CommercePrePayment',
    'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'orderpayment_amount' => 1234.0]],
    'orders'    => ordersIn('JPY', '1234.00000'),
    'http'      => [['GET', '/payment-profiles?currency=JPY', 200, json_encode([profile('Stripe', 'CreditCard')])],
        ['GET', 'payment-checkout-methods', 200, '[{"checkoutMethod":"CreditCard"}]']],
]);
check('the yen order\'s pay button says 1,234 JPY, never 1,234.00', str_contains((string) (layout($state, 'prepayment')['html']
    ?? ''), ' - 1,234 JPY</a>') && clean($state));

// J2Commerce keeps an order's money in the store's base currency, with the rate to the order's currency (currency_value):
// the buyer is asked, and shown, the total converted at that rate, in the order's currency's decimals.
foreach ([
    [10, 150.0, 'JPY', '1500'],
    ['10.00000', 0.9234, 'EUR', '9.23'],
    ['25.00000', 0.9234, 'EUR', '23.09'],
    ['10.00000', 0.375, 'KWD', '3.750'],
    ['1234.56000', 1.0, 'JPY', '1235'],
    ['1.50003', 0.99998, 'JPY', '1'],
    ['25.00000', 0.0, 'USD', '25.00'],
    ['25.00000', -2.0, 'USD', '25.00'],
] as [$amount, $rate, $currency, $text]) {
    check(var_export($amount, true) . " at $rate is \"$text\" $currency" . match (true) {
        $text === '23.09'   => ': 23.085 rounded half up, in decimal',
        $text === '1235'    => ': at a rate of 1, rounded as well',
        $text === '1'       => ': 1.4999999994 rounded once, never first to 8 decimals',
        $rate <= 0          => ': a rate not more than 0 is 1',
        default             => '',
    }, CurrencyDecimals::converted($amount, $rate, $currency) === $text);
}

/** Order A of a store whose base currency is not the order's: its total in the base currency, at the rate given. */
function convertedOrders(string $currency, string $total, ?string $rate, int $stateOfA = 5): array
{
    $orders = ordersIn($currency, $total, $stateOfA);

    if ($rate !== null) {
        $orders[ORDER_A]['currency_value'] = $rate;
    }

    return $orders;
}

foreach ([
    'a dollar store\'s yen order: 10.00000 at 150'          => [convertedOrders('JPY', '10.00000', '150.00000000'), 'JPY', '1500'],
    'a dollar store\'s euro order: 10.00000 at 0.9234'      => [convertedOrders('EUR', '10.00000', '0.92340000'), 'EUR', '9.23'],
    'a yen order of 1234.00000 at a rate of 0'              => [convertedOrders('JPY', '1234.00000', '0.00000000'), 'JPY', '1234'],
    'a yen order of 1234.00000 with no rate'                => [convertedOrders('JPY', '1234.00000', null), 'JPY', '1234'],
    'a dollar order of 12.50000 at a rate of 1.00000000'    => [convertedOrders('USD', '12.50000', '1.00000000'), 'USD', '12.50'],
] as $what => [$orders, $currency, $value]) {
    $state = pay(payQuery(), ['orders' => $orders, 'http' => checkoutAnswers()]);
    $sent  = json_decode((string) (callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments')['body'] ?? ''), true);
    check("$what: the payment asks \"$value\" $currency", ($sent['amount'] ?? null) === ['value' => $value, 'currency' => $currency]
        && redirectOf($state) === SESSION_URL && clean($state));
}

$converted = ['amount' => ['value' => '1500', 'currency' => 'JPY'], 'capturedAmount' => ['value' => '1500', 'currency' => 'JPY'], 'fees' => null];
foreach ([
    'captured "1500" JPY of the dollar store\'s yen order of 10.00000 at 150: paid'      => [$converted, 1, 'changed'],
    'captured "10" JPY, the base currency\'s figure, of that order: unchanged'           => [['capturedAmount'
        => ['value' => '10', 'currency' => 'JPY']] + $converted, 4, 'skipped'],
] as $what => [$changes, $to, $result]) {
    $state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => convertedOrders('JPY', '10.00000', '150.00000000', 4),
        'http' => [['GET', '/payments/' . PAYMENT_ID, 200, paymentJson($changes)]]]);
    check("$what ($result)", $state['status'] === 200 && stateOf($state, ORDER_A) === $to
        && (json_decode($state['output'], true)['result'] ?? null) === $result && clean($state));
}

$state = webhook(signedHeaders(SANDBOX_SIGNING_SECRET, $hook), $hook, ['orders' => convertedOrders('JPY', '0.10000', '2.00000000', 4),
    'http' => [['GET', '/payments/' . PAYMENT_ID, 200, paymentJson(['amount' => ['value' => '0', 'currency' => 'JPY'],
        'capturedAmount' => ['value' => '0', 'currency' => 'JPY'], 'fees' => null])]]]);
check('an order of 0.10 dollars at 2, which is no yen, is covered by no capture, not even of "0" yen: unchanged, and logged',
    $state['status'] === 200 && stateOf($state, ORDER_A) === 4 && $state['orderWrites'] === []
    && count(logsWith($state, 'not above zero in its currency')) >= 1);

$state = pay(payQuery(), ['orders' => convertedOrders('JPY', '10.00000', '150.00000000'), 'http' => array_merge(checkoutAnswers($conflict),
    [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment(['amount' => ['value' => '1500', 'currency' => 'JPY']] + OPEN))]])]);
check('the yen order of 10.00000 at 150, its reference holding a payment of "1500" JPY: the order\'s own, gone on with',
    redirectOf($state) === SESSION_URL && recordOfA($state)[0] === PAYMENT_ID && clean($state));

$state = buyerPage(pageQuery(), ['orders' => convertedOrders('JPY', '10.00000', '150.00000000', 4), 'http' => paymentAnswers($converted)]);
check('its return: settled, and the page shows ¥1,500', stateOf($state, ORDER_A) === 1 && str_contains((string) (layout($state,
    'postpayment')['confirmation_card'] ?? ''), '<p class="phrc-amt">&yen;1,500</p>') && clean($state));
$state = request([
    'method'    => 'onPrePayment',
    'eventName' => 'onJ2CommercePrePayment',
    'arguments' => [ELEMENT, ['order_id' => ORDER_A, 'orderpayment_amount' => 10.0]],
    'orders'    => convertedOrders('JPY', '10.00000', '150.00000000'),
    'http'      => [['GET', '/payment-profiles?currency=JPY', 200, json_encode([profile('Stripe', 'CreditCard')])],
        ['GET', 'payment-checkout-methods', 200, '[{"checkoutMethod":"CreditCard"}]']],
]);
check('and its pay button says 1,500 JPY, the amount the pay action asks', str_contains((string) (layout($state, 'prepayment')['html']
    ?? ''), ' - 1,500 JPY</a>') && clean($state));

// J2Commerce's own rate, where its CurrencyHelper has orderRate() (it falls back to its currency table): a stand-in here,
// defined in this process only, after every request above.
eval('namespace J2Commerce\Component\J2commerce\Administrator\Helper; final class CurrencyHelper { public static float $rate = 151.0;'
    . ' public static function orderRate(object $order): float { return self::$rate; } }');
$rateOf = new \ReflectionMethod(\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood::class, 'orderRate');
$order  = (object) ['currency_code' => 'JPY', 'currency_value' => '150.00000000'];
check('J2Commerce\'s CurrencyHelper::orderRate(), where it is there, gives the rate', $rateOf->invoke(null, $order) === 151.0);
\J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper::$rate = 0.0;
check('and one of 0 from it leaves the order\'s own', $rateOf->invoke(null, $order) === 150.0);

// ---------------------------------------------------------------------------------------------------------------------
section('The cancel, with the proof, reads the payment first, and cancels only an order still waiting for payment');

/** The cancel was not made: the order as it was, nothing written, the result page, never "Payment was cancelled". */
$notCancelled = static function (array $state, int $status): bool {
    return stateOf($state, ORDER_A) === $status && $state['orderWrites'] === [] && $state['history'] === []
        && layout($state, 'message') === null && layout($state, 'postpayment') !== null && clean($state);
};

foreach ([5 => 'New', 4 => 'Pending'] as $status => $name) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders($status), 'http' => paymentAnswers(OPEN)]);
    check("an order that is $name, its payment not paid yet, is cancelled, with a line in its history, under its row's lock",
        stateOf($state, ORDER_A) === 6 && locked($state)
        && $state['history'] === [['order_id' => ORDER_A, 'comment' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_HISTORY_CANCELLED', 'order_state_id' => 6]]
        && (layout($state, 'message')['message'] ?? '') === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CANCELLED_BY_BUYER' && clean($state));
}

foreach (['pending' => ['status' => 'pending'], 'failed' => ['status' => 'failed'], 'canceled' => ['status' => 'canceled'],
    'expired' => ['status' => 'expired']] as $what => $changes) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => paymentAnswers($changes + OPEN)]);
    check("its payment $what: the order is cancelled", stateOf($state, ORDER_A) === 6 && clean($state));
}

$state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => paymentAnswers()]);
check('its payment captured: never cancelled, the order is confirmed and the result page shows it', stateOf($state, ORDER_A) === 1
    && str_contains((string) (layout($state, 'postpayment')['confirmation_card'] ?? ''), 'RESULT_SUCCESS_TITLE')
    && layout($state, 'message') === null && clean($state));
$state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => paymentAnswers(['status' => 'authorized'] + OPEN)]);
check('its payment authorized: never cancelled, the order left as it is', stateOf($state, ORDER_A) === 4 && $state['history'] === []
    && layout($state, 'postpayment') !== null && layout($state, 'message') === null && clean($state));

foreach ([
    'PaymentHood has no payment of the order'      => [[['GET', 'referenceId=', 200, listJson()]], 'PaymentHood has no payment of it'],
    'PaymentHood cannot be reached'                => [[], 'PaymentHood could not be asked about the order\'s payment'],
    'PaymentHood fails (500)'                      => [[['GET', 'referenceId=', 500, problem(500, 'internalError')]],
        'PaymentHood could not be asked about the order\'s payment'],
    'the app is inactive'                          => [[['GET', 'referenceId=', 400, problem(400, 'appInactive')]], 'its app takes no payment now'],
    'its payment of a status this version does not know' => [paymentAnswers(['status' => 'reversed'] + OPEN), 'none this version knows'],
] as $what => [$answers, $line]) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => $answers]);
    check("$what: the order is left as it is, the buyer shown it as it is", $notCancelled($state, 4)
        && count(logsWith($state, $line)) === 1);
}

$gatewayOrders = orders(4);
$gatewayOrders[ORDER_A]['transaction_id'] = 'pi_3OtherGatewayTransaction';
$state = buyerPage(pageQuery('cancel'), ['orders' => $gatewayOrders, 'http' => paymentAnswers(OPEN)]);
check('an order that holds another gateway\'s transaction is not cancelled by a payment of its reference', $notCancelled($state, 4)
    && count(logsWith($state, 'the order holds another transaction')) === 1);
$state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => paymentAnswers(OPEN), 'storeFails' => true]);
check('a cancel that cannot be written: never "Payment was cancelled", the order shown as it is', stateOf($state, ORDER_A) === 4
    && $state['history'] === [] && layout($state, 'message') === null && layout($state, 'postpayment') !== null && clean($state));

$state = buyerPage(pageQuery('cancel'), ['orders' => recorded(4, PAYMENT_ID, LIVE_APP), 'http' => array_merge(paymentAnswers(OPEN, LIVE_APP),
    [['GET', '/v2/apps/' . SANDBOX_APP . '/', 200, listJson()]])]);
check('an order bound to the live app, in sandbox mode: its payment is read from the live app by its id, and the order cancelled',
    stateOf($state, ORDER_A) === 6 && (callTo($state, 'GET', '/v2/apps/' . LIVE_APP . '/payments/' . PAYMENT_ID)['headers']['Authorization']
    ?? '') === 'Bearer ' . LIVE_KEY && !asked($state, 'GET', '/v2/apps/' . SANDBOX_APP . '/') && clean($state));

$state = buyerPage(pageQuery('cancel'), ['orders' => orders(4), 'http' => paymentAnswers(OPEN), 'onLock' => [ORDER_A => ['order_state_id' => 1]]]);
check('an order a payment confirmed after the cancel read it, before the lock: the confirmation stays', stateOf($state, ORDER_A) === 1
    && $state['history'] === [] && layout($state, 'message') === null && clean($state));

foreach ([1 => 'Confirmed (paid)', 2 => 'Processed', 3 => 'Failed (refunded or disputed too)', 6 => 'Cancelled already', 7 => 'Shipped', 8 => 'Delivered'] as $status => $name) {
    $state = buyerPage(pageQuery('cancel'), ['orders' => orders($status), 'http' => paymentAnswers(OPEN)]);
    check("an order that is $name is left as it is, and shown as it is", $notCancelled($state, $status));
}

$state = buyerPage(pageQuery('cancel'), ['orders' => orders(1), 'params' => ['payment_status_pending' => '1'] + PARAMS, 'http' => paymentAnswers(OPEN)]);
check('a pending status that is the paid status too is never cancelled', stateOf($state, ORDER_A) === 1 && $state['orderWrites'] === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The connect: keys of the merchant API v2, and each app\'s shop subscribed to the payment events');

const PROJECT_ID         = '7a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
const CODE               = 'one-minute-code-of-the-console-5Jq';
const VERIFIER           = 'verifier-of-the-pending-connect-Zk8mQ2rT6vY1wX4pL7nB3cF9';
const NEW_SANDBOX_KEY    = 'ph_sandbox_TmV3U2FuZGJveEtleU9mVGhlQ29ubmVjdA';
const NEW_LIVE_KEY       = 'ph_live_TmV3TGl2ZUtleU9mVGhlQ29ubmVjdDAwMDA';
const NEW_SANDBOX_SECRET = 'whsec_bmV3IHNhbmRib3ggc2lnbmluZyBzZWNyZXQgMzI=';
const NEW_LIVE_SECRET    = 'whsec_bmV3IGxpdmUgc2lnbmluZyBzZWNyZXQgb2YgMzI=';
const NEW_SANDBOX_SHOP   = '2d1e4f6a-7182-4c3d-8e4f-5a6b7c8d9e0f';
const NEW_LIVE_SHOP      = '3e2f5a7b-8293-4d4e-9f5a-6b7c8d9e0f1a';
const PENDING_KEY        = 'plg_j2commerce_payment_paymenthood_pending_connect';

$admin       = ['client' => 'administrator', 'user' => ['id' => 7]];
$actionQuery = ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'j2commerce', 'format' => 'raw'];

$state   = request($admin + ['httpMethod' => 'POST', 'formTokenValid' => true, 'query' => $actionQuery + ['action' => 'connect']]);
$pending = $state['sessionData'][PENDING_KEY] ?? [];
$console = queryOf((string) $state['redirect']);
check('the connect starts at the console, asking for keys of the merchant API v2 (apiVersion=2)', $state['ended'] === 'redirect'
    && str_starts_with((string) $state['redirect'], 'https://console.paymenthood.com/connect?') && ($console['apiVersion'] ?? '') === '2'
    && $state['httpCalls'] === [] && clean($state));
check('with the S256 challenge of the verifier its session keeps, and the callback in the administrator as the return',
    is_string($pending['code_verifier'] ?? null)
    && ($console['codeChallenge'] ?? '') === rtrim(strtr(base64_encode(hash('sha256', $pending['code_verifier'], true)), '+/', '-_'), '=')
    && ($console['returnUrl'] ?? '') === World::BASE . 'administrator/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
        . '&action=connectcallback&paymenthood_state=' . ($pending['state'] ?? ''));
check('the pending connect keeps the site\'s address as the administrator\'s own request reached it', ($pending['site_url'] ?? '')
    === World::BASE);

foreach ([
    'an https live_site'                     => ['https://www.shop.example/store', 'https://www.shop.example/store/'],
    'an http live_site, which is ignored'    => ['http://www.shop.example/store', World::BASE],
    'a live_site that is no address'         => ['www.shop.example', World::BASE],
] as $what => [$liveSite, $kept]) {
    $state = request($admin + ['httpMethod' => 'POST', 'formTokenValid' => true, 'query' => $actionQuery + ['action' => 'connect'],
        'liveSite' => $liveSite]);
    check("with $what: the pending connect keeps $kept", ($state['sessionData'][PENDING_KEY]['site_url'] ?? '') === $kept && clean($state));
}

$state = request(['client' => 'site', 'httpMethod' => 'POST', 'formTokenValid' => true, 'query' => $actionQuery + ['action' => 'connect']]);
check('a visitor cannot start a connect', $state['status'] === 403 && $state['redirect'] === null && $state['sessionData'] === [] && clean($state));

$answer = static function (array $changes = []): string {
    $apps = [
        ['isSandbox' => false, 'appId' => 'newliveapp', 'shopId' => NEW_LIVE_SHOP, 'authorizationCode' => NEW_LIVE_KEY,
            'apiKey' => NEW_LIVE_KEY, 'webhookSigningSecret' => NEW_LIVE_SECRET],
        ['isSandbox' => true, 'appId' => 'newsandboxapp', 'shopId' => NEW_SANDBOX_SHOP, 'authorizationCode' => NEW_SANDBOX_KEY,
            'apiKey' => NEW_SANDBOX_KEY, 'webhookSigningSecret' => NEW_SANDBOX_SECRET],
    ];

    foreach ($changes as $index => $change) {
        $apps[$index] = array_replace($apps[$index], $change);
    }

    return json_encode(['projectId' => PROJECT_ID, 'projectName' => 'Shop B', 'apps' => $apps]);
};

// The callback of a shop's first connect, holding no connection, unless the case gives one.
$callback = static function (array $http, array $more = []) use ($admin, $actionQuery): array {
    $state = 'c0ffee' . str_repeat('0123456789', 5) . 'abcdefab';

    return request($more + $admin + [
        'sessionData' => [PENDING_KEY => pendingConnect($state)],
        'query'       => $actionQuery + ['action' => 'connectcallback', 'paymenthood_state' => $state, 'projectId' => PROJECT_ID,
            'authorizationCode' => CODE],
        'http'        => $http,
        'connection'  => [],
    ]);
};

$state     = $callback([['POST', '/api/projects/' . PROJECT_ID . '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}']]);
$exchange  = callTo($state, 'POST', '/connections');
$stored    = storedConnection($state) ?? [];
$puts      = callsOf($state, 'PUT');
$subscribe = static function (array $put, string $appId, string $shopId, string $key, string $token): bool {
    return $put['url'] === 'https://console-api.paymenthood.com/api/apps/' . $appId . '/shops/' . $shopId . '/event-subscription'
        && ($put['headers']['Authorization'] ?? '') === 'Bearer ' . $key
        && json_decode((string) $put['body'], true) === ['url' => EVENTS_URL, 'authorizationHeaderScheme' => 'Bearer',
            'authorizationHeaderParameter' => $token];
};

check('the code is exchanged at the console API with the verifier and apiVersion 2, the code as the bearer token',
    ($exchange['url'] ?? '') === 'https://console-api.paymenthood.com/api/projects/' . PROJECT_ID . '/connections'
    && json_decode((string) ($exchange['body'] ?? ''), true) === ['codeVerifier' => VERIFIER, 'apiVersion' => 2]
    && ($exchange['headers']['Authorization'] ?? '') === 'Bearer ' . CODE && clean($state));
check('the connection is stored whole: the project, each app\'s id, key, shop and signing secret, and both apps subscribed',
    $stored !== [] && array_diff_key($stored, ['sandbox_webhook_secret' => 1, 'live_webhook_secret' => 1]) === [
        'project_id'                     => PROJECT_ID,
        'project_name'                   => 'Shop B',
        'site_url'                       => 'https://shop.example/',
        'sandbox_app_id'                 => 'newsandboxapp',
        'sandbox_token'                  => NEW_SANDBOX_KEY,
        'sandbox_shop_id'                => NEW_SANDBOX_SHOP,
        'sandbox_webhook_signing_secret' => NEW_SANDBOX_SECRET,
        'live_app_id'                    => 'newliveapp',
        'live_token'                     => NEW_LIVE_KEY,
        'live_shop_id'                   => NEW_LIVE_SHOP,
        'live_webhook_signing_secret'    => NEW_LIVE_SECRET,
        'sandbox_subscribed'             => '1',
        'live_subscribed'                => '1',
    ] && count($state['dbWrites']) === 2);
check('stored first, subscribed to no events, before PaymentHood is told the tokens; the subscriptions stored after',
    $state['dbWritesAt'] === [1, 3] && (storedConnection($state, 0)['sandbox_subscribed'] ?? '-') === ''
    && (storedConnection($state, 0)['live_subscribed'] ?? '-') === ''
    && (storedConnection($state, 0)['sandbox_webhook_secret'] ?? '') === ($stored['sandbox_webhook_secret'] ?? '-'));
check('with a new token of the plugin\'s own for each app, of 64 hex', preg_match('/^[0-9a-f]{64}$/D', $stored['sandbox_webhook_secret'] ?? '') === 1
    && preg_match('/^[0-9a-f]{64}$/D', $stored['live_webhook_secret'] ?? '') === 1
    && $stored['sandbox_webhook_secret'] !== $stored['live_webhook_secret'] && $stored['sandbox_webhook_secret'] !== SANDBOX_TOKEN);
check('then each app\'s shop is subscribed to the events, at the site\'s address, with the app\'s key and token', count($puts) === 2
    && $subscribe($puts[0], 'newsandboxapp', NEW_SANDBOX_SHOP, NEW_SANDBOX_KEY, (string) ($stored['sandbox_webhook_secret'] ?? '-'))
    && $subscribe($puts[1], 'newliveapp', NEW_LIVE_SHOP, NEW_LIVE_KEY, (string) ($stored['live_webhook_secret'] ?? '-')));
check('and no app is patched as version 1 did', callsOf($state, 'PATCH') === [] && count($state['httpCalls']) === 3);
check('the administrator is sent back to the settings, told it is connected, and the pending connect is used up',
    $state['redirect'] === World::BASE . 'administrator/index.php?option=com_plugins&task=plugin.edit&extension_id=42'
    && $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_SUCCESS(Shop B)', 'type' => 'message']]
    && !isset($state['sessionData'][PENDING_KEY]));

$state = $callback([['POST', '/connections', 200, $answer()], ['PUT', '/apps/newliveapp/', 500, '{"TypeName":"Exception"}'],
    ['PUT', '/event-subscription', 200, '{}']]);
check('a shop that could not be subscribed: both are tried, and the administrator is told the connect is not finished, not'
    . ' that it is connected', count(callsOf($state, 'PUT')) === 2 && $state['messages'] === [['message'
    => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED(PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_LIVE)', 'type' => 'error']]
    && clean($state));
check('the connection is stored with the live app not subscribed, so the live app takes no payments until a connect',
    (storedConnection($state)['live_subscribed'] ?? '-') === '' && (storedConnection($state)['sandbox_subscribed'] ?? '') === '1');
check('and the log has it, as an error', count(errorsWith($state, 'Connect: the live app\'s payment events could not be subscribed'
    . ' (HTTP 500); the shop must connect again. appId=newliveapp')) === 1);

$state = $callback([['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}']], [
    'sessionData'  => [PENDING_KEY => pendingConnect('c0ffee' . str_repeat('0123456789', 5) . 'abcdefab', 'https://www.shop.example/store/')],
    'liveSite'     => 'https://elsewhere.example/',
    'requestBase'  => 'https://admin-host.example/',
    'pluginParams' => ['sandbox' => '1', 'sandbox_token' => V1_SANDBOX_TOKEN, 'live_token' => V1_LIVE_TOKEN, 'project_id' => 'old'],
]);
check('the site\'s address is the one the connect\'s start kept, whatever the callback\'s host or live_site, and the events go'
    . ' there', (storedConnection($state)['site_url'] ?? '') === 'https://www.shop.example/store/'
    && json_decode((string) (callsOf($state, 'PUT')[0]['body'] ?? ''), true)['url']
        === 'https://www.shop.example/store/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook');
check('and what a version before 1.1.0 left in the params is taken out with the connect, the shop\'s own settings kept',
    written($state, 'params') === ['sandbox' => '1'] && count($state['dbWrites']) === 2);

$state = $callback([['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}']], [
    'sessionData' => [PENDING_KEY => ['site_url' => ''] + pendingConnect('c0ffee' . str_repeat('0123456789', 5) . 'abcdefab')],
]);
check('a pending connect without the site\'s address of its start: refused, nothing asked or stored', $state['httpCalls'] === []
    && $state['dbWrites'] === [] && $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_EXPIRED_ERROR',
    'type' => 'error']] && clean($state));

foreach ([
    'an answer with tokens of version 1'      => [[0 => ['apiKey' => null, 'authorizationCode' => V1_LIVE_TOKEN], 1 => ['apiKey' => null, 'authorizationCode' => V1_SANDBOX_TOKEN]]],
    'an app without its shop'                 => [[1 => ['shopId' => null]]],
    'an app without its signing secret'       => [[0 => ['webhookSigningSecret' => '']]],
    'two live apps'                           => [[1 => ['isSandbox' => false]]],
    'a sandbox key in the live app\'s place'  => [[0 => ['apiKey' => NEW_SANDBOX_KEY]]],
    'a live key in the sandbox app\'s place'  => [[1 => ['apiKey' => NEW_LIVE_KEY]]],
    'the two apps of one id'                  => [[1 => ['appId' => 'newliveapp']]],
] as $what => [$changes]) {
    $state = $callback([['POST', '/connections', 200, $answer($changes)], ['PUT', '/event-subscription', 200, '{}']]);
    check("$what: nothing is stored or subscribed, and the administrator is told the answer was not the one expected",
        $state['dbWrites'] === [] && callsOf($state, 'PUT') === []
        && $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_UNEXPECTED_ANSWER', 'type' => 'error']] && clean($state));
}

// A key the shop forgets is retired at PaymentHood with the key itself (the key that calls retires itself), after its shop's
// events are ended with it: by a disconnect, and by a connect in place of the connection the shop holds. Those calls, and
// the connect's own subscriptions, go through curl or stream alone (Joomla's socket transport follows a redirect with the
// key), follow no redirect, and the retirement's wait 10 s at most.
const SHOP_KEYS_URL = 'https://console-api.paymenthood.com/api/shop-keys/current';
const BODY_MARK     = 'of-the-answer-body-not-for-a-log-or-a-page-7Rq2';
const CONSOLE_APPS  = 'https://console.paymenthood.com/apps';

/** The connection another request saves (a reconnect) while a call of a disconnect is on its way. */
const NEWER_CONNECTION = ['sandbox_app_id' => 'newsandboxapp', 'sandbox_token' => NEW_SANDBOX_KEY, 'sandbox_shop_id' => NEW_SANDBOX_SHOP,
    'live_app_id' => 'newliveapp', 'live_token' => NEW_LIVE_KEY, 'live_shop_id' => NEW_LIVE_SHOP] + CONNECTION;

$retired  = ['DELETE', '/api/shop-keys/current', 204, ''];
$ended    = static function (array $put, string $appId, string $shopId, string $key): bool {
    return $put['url'] === 'https://console-api.paymenthood.com/api/apps/' . $appId . '/shops/' . $shopId . '/event-subscription'
        && ($put['headers']['Authorization'] ?? '') === 'Bearer ' . $key && json_decode((string) $put['body'], true) === ['url' => null];
};
$retiring = static function (array $delete, string $key): bool {
    return $delete['url'] === SHOP_KEYS_URL && ($delete['headers']['Authorization'] ?? '') === 'Bearer ' . $key
        && ($delete['headers']['Accept'] ?? '') === 'application/json' && $delete['body'] === null
        && $delete['followsRedirects'] === false;
};
// A call of the retirement: curl or stream alone, no redirect followed, 10 s at most.
$restricted = static fn (array $call): bool => $call['transports'] === ['curl', 'stream'] && $call['followsRedirects'] === false
    && $call['timeout'] === 10;
// Where among a request's calls the one of this method with this key came; -1 for none.
$at = static function (array $state, string $method, string $key): int {
    foreach ($state['httpCalls'] as $index => $call) {
        if ($call['method'] === $method && ($call['headers']['Authorization'] ?? '') === 'Bearer ' . $key) {
            return $index;
        }
    }

    return -1;
};
// The calls of this method with this key.
$callsWith = static function (array $state, string $method, string $key): array {
    return array_values(array_filter($state['httpCalls'], static function (array $call) use ($method, $key): bool {
        return $call['method'] === $method && ($call['headers']['Authorization'] ?? '') === 'Bearer ' . $key;
    }));
};
// The warnings where PaymentHood did not confirm an app's key retired, or its events stopped: each with its shop's page in
// the console, or the console's apps where the app's or the shop's id is not held.
$link          = static fn (string $appId, string $shopId): string => $appId !== '' && $shopId !== ''
    ? CONSOLE_APPS . '/' . $appId . '/shops/' . $shopId : CONSOLE_APPS;
$keyWarning    = static fn (string $mode, string $appId, string $shopId): array => ['message'
    => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RETIRE_KEY_UNCONFIRMED(PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_' . strtoupper($mode) . ', '
    . $link($appId, $shopId) . ')', 'type' => 'warning'];
$eventsWarning = static fn (string $mode, string $appId, string $shopId): array => ['message'
    => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RETIRE_EVENTS_UNCONFIRMED(PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_' . strtoupper($mode) . ', '
    . $link($appId, $shopId) . ')', 'type' => 'warning'];
// Nothing of an answer (its body, type, code, detail) nor of a transport's error in a log line or a message.
$nothingOfTheAnswer = static function (array $state): bool {
    $said = implode("\n", $state['logs']) . json_encode($state['messages']);

    foreach ([BODY_MARK, 'AuthenticationException', 'ApiException', 'internalError', 'RuntimeException', 'There is no network',
        'No transport driver'] as $text) {
        if (str_contains($said, $text)) {
            return false;
        }
    }

    return true;
};
$apps  = ['sandbox' => [SANDBOX_KEY, SANDBOX_APP, SANDBOX_SHOP], 'live' => [LIVE_KEY, LIVE_APP, LIVE_SHOP]];
$error = static fn (string $type): string => json_encode(['TypeName' => $type, 'Message' => BODY_MARK]);
// Each answer of a key's retire, what the plugin makes of it, and the line's words for it.
$keyAnswers = [
    'cannot be reached'                          => [null, 'unreachable'],
    'answers 500'                                => [[500, problem(500, 'internalError', BODY_MARK)], 'unexpected_status (HTTP 500)'],
    'answers 401 (no such key from this server)' => [[401, $error('AuthenticationException')], 'refused (HTTP 401)'],
    'answers 200, which is no 204'               => [[200, '{}'], 'unexpected_status (HTTP 200)'],
    'answers a redirect (307), not followed'     => [[307, ''], 'unexpected_status (HTTP 307)'],
];

// A connect in place of the connection the shop holds (another project, or the same one again) retires the old one's keys
// as a disconnect does: once the new connection is stored, with the old one as it was read just before that store, and
// before the new shops are subscribed.
$connected    = ['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_SUCCESS(Shop B)', 'type' => 'message'];
$replacements = [];
$replace      = static function (array $http, array $more = []) use ($callback): array {
    return $callback($http, $more + ['connection' => CONNECTION]);
};
$storedNew = static function (array $state, string $sandboxApp = 'newsandboxapp', string $sandboxShop = NEW_SANDBOX_SHOP,
    string $liveApp = 'newliveapp', string $liveShop = NEW_LIVE_SHOP): bool {
    $stored = storedConnection($state) ?? [];

    return count($state['dbWrites']) === 2 && ($stored['project_id'] ?? '') === PROJECT_ID
        && ($stored['sandbox_app_id'] ?? '') === $sandboxApp && ($stored['sandbox_token'] ?? '') === NEW_SANDBOX_KEY
        && ($stored['sandbox_shop_id'] ?? '') === $sandboxShop && ($stored['live_app_id'] ?? '') === $liveApp
        && ($stored['live_token'] ?? '') === NEW_LIVE_KEY && ($stored['live_shop_id'] ?? '') === $liveShop
        && ($stored['sandbox_subscribed'] ?? '') === '1' && ($stored['live_subscribed'] ?? '') === '1';
};

$state          = $replace([['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}'], $retired]);
$replacements[] = $state;
$oldCalls       = [$at($state, 'PUT', SANDBOX_KEY), $at($state, 'DELETE', SANDBOX_KEY), $at($state, 'PUT', LIVE_KEY),
    $at($state, 'DELETE', LIVE_KEY)];
$newPuts        = [$callsWith($state, 'PUT', NEW_SANDBOX_KEY)[0] ?? [], $callsWith($state, 'PUT', NEW_LIVE_KEY)[0] ?? []];
$tokens         = storedConnection($state) ?? [];
check('a connect to another project: each old app\'s shop told to send its events no more, with its old key, then that key'
    . ' retired (DELETE /api/shop-keys/current, its own bearer, no redirect followed)', min($oldCalls) >= 0
    && $ended($callsWith($state, 'PUT', SANDBOX_KEY)[0], SANDBOX_APP, SANDBOX_SHOP, SANDBOX_KEY)
    && $ended($callsWith($state, 'PUT', LIVE_KEY)[0], LIVE_APP, LIVE_SHOP, LIVE_KEY)
    && $retiring($callsWith($state, 'DELETE', SANDBOX_KEY)[0], SANDBOX_KEY) && $retiring($callsWith($state, 'DELETE', LIVE_KEY)[0], LIVE_KEY)
    && $oldCalls[0] < $oldCalls[1] && $oldCalls[2] < $oldCalls[3]);
check('only once the new connection is stored (the exchange its one call before), and before the new shops are subscribed',
    min($oldCalls) >= 0 && ($state['dbWritesAt'][0] ?? -1) === 1 && $at($state, 'POST', CODE) === 0 && min($oldCalls) >= 1
    && max($oldCalls) < $at($state, 'PUT', NEW_SANDBOX_KEY) && max($oldCalls) < $at($state, 'PUT', NEW_LIVE_KEY));
check('the old shops\' ends and keys\' retires through curl or stream alone, no redirect followed, 10 s at most; the new'
    . ' subscriptions through curl or stream alone, no redirect followed, 30 s', min($oldCalls) >= 0
    && count(array_filter($oldCalls, static fn (int $index): bool => $restricted($state['httpCalls'][$index]))) === 4
    && ($newPuts[0]['transports'] ?? null) === ['curl', 'stream'] && ($newPuts[0]['followsRedirects'] ?? null) === false
    && ($newPuts[0]['timeout'] ?? null) === 30 && ($newPuts[1]['transports'] ?? null) === ['curl', 'stream']);
check('the new connection stored and subscribed as before, the administrator told it is connected, with no warning',
    $storedNew($state) && $state['dbWritesAt'] === [1, 7]
    && $subscribe($newPuts[0], 'newsandboxapp', NEW_SANDBOX_SHOP, NEW_SANDBOX_KEY, (string) ($tokens['sandbox_webhook_secret'] ?? '-'))
    && $subscribe($newPuts[1], 'newliveapp', NEW_LIVE_SHOP, NEW_LIVE_KEY, (string) ($tokens['live_webhook_secret'] ?? '-'))
    && $state['messages'] === [$connected] && clean($state));
check('the log has a line for each old app, its events and its key, each with its HTTP status', count(logsWith($state,
    'Connect: the old sandbox app\'s events: stopped (HTTP 200); its key: retired (HTTP 204). appId=' . SANDBOX_APP)) === 1
    && count(logsWith($state, 'Connect: the old live app\'s events: stopped (HTTP 200); its key: retired (HTTP 204). appId=' . LIVE_APP)) === 1);

// The same project again: its apps and shops are the ones held, with new keys.
$same           = [0 => ['appId' => LIVE_APP, 'shopId' => LIVE_SHOP], 1 => ['appId' => SANDBOX_APP, 'shopId' => SANDBOX_SHOP]];
$state          = $replace([['POST', '/connections', 200, $answer($same)], ['PUT', '/event-subscription', 200, '{}'], $retired]);
$replacements[] = $state;
$tokens         = storedConnection($state) ?? [];
check('a reconnect to the same shops: their events not ended (the new subscription replaces each), no warning of them, set as'
    . ' before, and the old keys retired all the same', $callsWith($state, 'PUT', SANDBOX_KEY) === [] && $callsWith($state, 'PUT', LIVE_KEY) === []
    && count($callsWith($state, 'DELETE', SANDBOX_KEY)) === 1 && count($callsWith($state, 'DELETE', LIVE_KEY)) === 1
    && $subscribe($callsWith($state, 'PUT', NEW_SANDBOX_KEY)[0] ?? [], SANDBOX_APP, SANDBOX_SHOP, NEW_SANDBOX_KEY,
        (string) ($tokens['sandbox_webhook_secret'] ?? '-'))
    && $subscribe($callsWith($state, 'PUT', NEW_LIVE_KEY)[0] ?? [], LIVE_APP, LIVE_SHOP, NEW_LIVE_KEY, (string) ($tokens['live_webhook_secret'] ?? '-'))
    && $storedNew($state, SANDBOX_APP, SANDBOX_SHOP, LIVE_APP, LIVE_SHOP) && $state['messages'] === [$connected]
    && count(logsWith($state, 'Connect: the old live app\'s events: kept (the new connection\'s); its key: retired (HTTP 204). appId=' . LIVE_APP)) === 1
    && clean($state));

$state          = $replace([['POST', '/connections', 200, $answer([0 => ['appId' => LIVE_APP]])], ['PUT', '/event-subscription', 200, '{}'],
    $retired]);
$replacements[] = $state;
check('the same app with another shop: the old shop\'s events are ended, then its key retired', count($callsWith($state, 'PUT', LIVE_KEY)) === 1
    && $ended($callsWith($state, 'PUT', LIVE_KEY)[0], LIVE_APP, LIVE_SHOP, LIVE_KEY) && $at($state, 'PUT', LIVE_KEY) < $at($state, 'DELETE', LIVE_KEY)
    && $storedNew($state, 'newsandboxapp', NEW_SANDBOX_SHOP, LIVE_APP, NEW_LIVE_SHOP) && clean($state));

foreach ($keyAnswers + ['answers 500, for the sandbox app' => [[500, $error('GrayMint.Common.Exceptions.ApiException')], 'unexpected_status (HTTP 500)']]
    as $what => [$reply, $reason]) {
    $mode  = str_ends_with($what, 'sandbox app') ? 'sandbox' : 'live';
    $other = $mode === 'live' ? 'sandbox' : 'live';
    $http  = [['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}'],
        ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . $apps[$other][0]]];

    if ($reply !== null) {
        $http[] = ['DELETE', '/api/shop-keys/current', $reply[0], $reply[1], null, 'Bearer ' . $apps[$mode][0]];
    }

    $state          = $replace($http);
    $replacements[] = $state;
    check("the old $mode app's key, PaymentHood $what: the new connection stored and subscribed all the same", $storedNew($state)
        && count(callsOf($state, 'DELETE')) === 2 && clean($state));
    check("the administrator told it is connected, and that the old $mode app's key could not be confirmed retired, with its"
        . " shop's page; nothing of the old $other app", $state['messages'] === [$connected, $keyWarning($mode, $apps[$mode][1], $apps[$mode][2])]);
    check("the log has the old $mode app's line, with the status and the plugin's own reason, nothing of the answer",
        count(logsWith($state, 'Connect: the old ' . $mode . ' app\'s events: stopped (HTTP 200); its key: ' . $reason . '. appId='
        . $apps[$mode][1])) === 1 && $nothingOfTheAnswer($state));
}

$state          = $replace([['POST', '/connections', 200, $answer()], ['PUT', '/apps/' . LIVE_APP . '/', 500, '{}'],
    ['PUT', '/event-subscription', 200, '{}'], $retired]);
$replacements[] = $state;
check('the old live shop\'s events not confirmed stopped, its key retired: the administrator told it is connected, and that'
    . ' PaymentHood may still send the old live app\'s events, with its shop\'s page', $storedNew($state)
    && $state['messages'] === [$connected, $eventsWarning('live', LIVE_APP, LIVE_SHOP)] && clean($state));

$state          = $replace([['POST', '/connections', 200, $answer()], ['PUT', '/apps/newliveapp/', 500, '{}'],
    ['PUT', '/event-subscription', 200, '{}'], ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . SANDBOX_KEY]]);
$replacements[] = $state;
check('an old key not confirmed retired, and the new live shop not subscribed: the connect\'s own error, then the warning',
    $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED(PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_LIVE)',
        'type' => 'error'], $keyWarning('live', LIVE_APP, LIVE_SHOP)] && clean($state));

$state          = $replace([['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}'], $retired],
    ['connectionWriteFails' => true]);
$replacements[] = $state;
check('the new connection\'s store refused: no old shop\'s events ended, no old key retired, nothing subscribed; the old'
    . ' connection kept, and the connect\'s own error alone', callsOf($state, 'DELETE') === [] && callsOf($state, 'PUT') === []
    && $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_STORE_ERROR', 'type' => 'error']] && clean($state));

$state          = $replace([['POST', '/connections', 200, $answer([0 => ['apiKey' => LIVE_KEY]])], ['PUT', '/event-subscription', 200, '{}'],
    $retired]);
$replacements[] = $state;
check('an old key the new connection holds again is never retired; the other old key is', $callsWith($state, 'DELETE', LIVE_KEY) === []
    && count($callsWith($state, 'DELETE', SANDBOX_KEY)) === 1 && (storedConnection($state)['live_token'] ?? '') === LIVE_KEY
    && clean($state));

foreach ([
    'PaymentHood cannot be reached'       => [],
    'the code refused (403)'              => [['POST', '/connections', 403, '{}']],
    'the code expired (401)'              => [['POST', '/connections', 401, '{}']],
    'a fault of PaymentHood\'s (500)'      => [['POST', '/connections', 500, '{}']],
    'an answer the plugin refuses'        => [['POST', '/connections', 200, $answer([1 => ['shopId' => null]])]],
] as $what => $exchange) {
    $state          = $replace(array_merge($exchange, [['PUT', '/event-subscription', 200, '{}'], $retired]));
    $replacements[] = $state;
    check("a connect in place of one held, $what: nothing ended or retired, the old connection kept as it is", callsOf($state, 'PUT') === []
        && callsOf($state, 'DELETE') === [] && $state['dbWrites'] === [] && count($state['messages']) === 1
        && $state['messages'][0]['type'] === 'error' && clean($state));
}

$state          = $replace([['POST', '/connections', 200, $answer()], ['PUT', '/event-subscription', 200, '{}'], $retired],
    ['connection' => V1_CONNECTION]);
$replacements[] = $state;
check('a shop connected by tokens of v1, connected again: no token of v1 sent, none retired; the new connection as before',
    callsOf($state, 'DELETE') === [] && $callsWith($state, 'PUT', V1_SANDBOX_TOKEN) === [] && $callsWith($state, 'PUT', V1_LIVE_TOKEN) === []
    && count(callsOf($state, 'PUT')) === 2 && $state['messages'] === [$connected] && clean($state));

$keyShown = array_filter($replacements, static function (array $state): bool {
    $messages = json_encode($state['messages'], JSON_UNESCAPED_SLASHES);

    foreach ([SANDBOX_KEY, LIVE_KEY, NEW_SANDBOX_KEY, NEW_LIVE_KEY, V1_SANDBOX_TOKEN, V1_LIVE_TOKEN, BODY_MARK] as $secret) {
        if (str_contains($messages, $secret)) {
            return true;
        }
    }

    return false;
});
check('no message of a connect in place of one held holds a key or anything of an answer\'s body', $keyShown === []
    && count($replacements) === 19);

// A disconnect reads the connection once, at its start; ends each app's event subscription, then retires its key, as far as
// PaymentHood can be told; and removes the stored connection only where it is still that one.
$disconnect = static function (array $more) use ($admin, $actionQuery, $retired): array {
    return request($more + $admin + [
        'httpMethod'     => 'POST',
        'formTokenValid' => true,
        'query'          => $actionQuery + ['action' => 'disconnect'],
        'http'           => [['PUT', '/event-subscription', 200, '{}'], $retired],
    ]);
};
$removed = static function (array $state): bool {
    return count($state['dbWrites']) === 1 && in_array("`custom_data` = ''", $state['dbWrites'][0], true);
};
$told    = ['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_SUCCESS', 'type' => 'message'];
$cleared = static function (array $state) use ($removed, $told): bool {
    return $removed($state) && $state['messages'] === [$told];
};
$disconnects = [];

$state         = $disconnect([]);
$disconnects[] = $state;
$puts          = callsOf($state, 'PUT');
$deletes       = callsOf($state, 'DELETE');
check('a disconnect ends both apps\' event subscriptions, each with its own key and no address', count($puts) === 2
    && $ended($puts[0], SANDBOX_APP, SANDBOX_SHOP, SANDBOX_KEY) && $ended($puts[1], LIVE_APP, LIVE_SHOP, LIVE_KEY) && clean($state));
check('then retires each app\'s key at PaymentHood: DELETE /api/shop-keys/current with that key alone as its bearer, JSON'
    . ' accepted, no body, no redirect followed', count($deletes) === 2 && $retiring($deletes[0], SANDBOX_KEY)
    && $retiring($deletes[1], LIVE_KEY));
check('each key after its own app\'s subscription is ended', $at($state, 'PUT', SANDBOX_KEY) >= 0
    && $at($state, 'PUT', SANDBOX_KEY) < $at($state, 'DELETE', SANDBOX_KEY)
    && $at($state, 'PUT', LIVE_KEY) >= 0 && $at($state, 'PUT', LIVE_KEY) < $at($state, 'DELETE', LIVE_KEY));
check('the events\' ends and the keys\' retires through curl or stream alone (never the socket transport, which follows a'
    . ' redirect with the key), no redirect followed, 10 s at most', count($puts) === 2 && count($deletes) === 2
    && $restricted($puts[0]) && $restricted($puts[1]) && $restricted($deletes[0]) && $restricted($deletes[1]));
check('both confirmed (200, 204): only then is the stored connection removed, the administrator told as before, with no warning',
    $cleared($state) && $state['dbWritesAt'] === [4]);
check('the log has one line for each app, its events and its key, each with its HTTP status', count(logsWith($state,
    'Disconnect: the sandbox app\'s events: stopped (HTTP 200); its key: retired (HTTP 204). appId=' . SANDBOX_APP)) === 1
    && count(logsWith($state, 'Disconnect: the live app\'s events: stopped (HTTP 200); its key: retired (HTTP 204). appId=' . LIVE_APP)) === 1);

foreach ($keyAnswers + ['answers 500, for the sandbox app' => [[500, $error('GrayMint.Common.Exceptions.ApiException')], 'unexpected_status (HTTP 500)']]
    as $what => [$reply, $reason]) {
    $mode  = str_ends_with($what, 'sandbox app') ? 'sandbox' : 'live';
    $other = $mode === 'live' ? 'sandbox' : 'live';
    $http  = [['PUT', '/event-subscription', 200, '{}'], ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . $apps[$other][0]]];

    if ($reply !== null) {
        $http[] = ['DELETE', '/api/shop-keys/current', $reply[0], $reply[1], null, 'Bearer ' . $apps[$mode][0]];
    }

    $state         = $disconnect(['http' => $http]);
    $disconnects[] = $state;
    check("the $mode app's key, PaymentHood $what: the connection is removed all the same", count(callsOf($state, 'DELETE')) === 2
        && $removed($state) && clean($state));
    check("the administrator is told the disconnect, and that the $mode app's key could not be confirmed retired, with its"
        . " shop's page; nothing of the $other app", $state['messages'] === [$told, $keyWarning($mode, $apps[$mode][1], $apps[$mode][2])]);
    check("the log has the $mode app's line, with the status and the plugin's own reason, nothing of the answer", count(logsWith($state,
        'Disconnect: the ' . $mode . ' app\'s events: stopped (HTTP 200); its key: ' . $reason . '. appId=' . $apps[$mode][1])) === 1
        && count(logsWith($state, 'Disconnect: the ' . $other . ' app\'s events: stopped (HTTP 200); its key: retired (HTTP 204).')) === 1
        && $nothingOfTheAnswer($state));
}

foreach ([
    'answers 500'                    => [[500, problem(500, 'internalError', BODY_MARK)], 'unexpected_status (HTTP 500)'],
    'answers 401'                    => [[401, $error('AuthenticationException')], 'refused (HTTP 401)'],
    'cannot be reached'              => [null, 'unreachable'],
] as $what => [$reply, $reason]) {
    $http = [['PUT', '/event-subscription', 200, '{}', null, 'Bearer ' . SANDBOX_KEY], $retired];

    if ($reply !== null) {
        $http[] = ['PUT', '/event-subscription', $reply[0], $reply[1], null, 'Bearer ' . LIVE_KEY];
    }

    $state         = $disconnect(['http' => $http]);
    $disconnects[] = $state;
    check("the live app's events' end, PaymentHood $what, its key retired: removed all the same, and the administrator told"
        . ' that PaymentHood may still send the live app\'s events, with its shop\'s page', $removed($state)
        && $state['messages'] === [$told, $eventsWarning('live', LIVE_APP, LIVE_SHOP)] && count(logsWith($state,
        'Disconnect: the live app\'s events: ' . $reason . '; its key: retired (HTTP 204). appId=' . LIVE_APP)) === 1
        && $nothingOfTheAnswer($state) && clean($state));
}

$state         = $disconnect(['http' => [['PUT', '/event-subscription', 200, '{}'], ['DELETE', '/api/shop-keys/current', 503, '']]]);
$disconnects[] = $state;
check('neither key confirmed retired: the connection is removed all the same, and a warning for each app', $removed($state)
    && $state['messages'] === [$told, $keyWarning('sandbox', SANDBOX_APP, SANDBOX_SHOP), $keyWarning('live', LIVE_APP, LIVE_SHOP)]
    && clean($state));

$state         = $disconnect(['http' => [['PUT', '/event-subscription', 500, '{}'], $retired]]);
$disconnects[] = $state;
check('subscriptions PaymentHood does not end: the connection is removed all the same, and a warning of each app\'s events',
    count(callsOf($state, 'PUT')) === 2 && $removed($state) && $state['messages'] === [$told,
    $eventsWarning('sandbox', SANDBOX_APP, SANDBOX_SHOP), $eventsWarning('live', LIVE_APP, LIVE_SHOP)] && clean($state));

$state         = $disconnect(['connection' => ['live_shop_id' => ''] + CONNECTION]);
$disconnects[] = $state;
check('an app whose shop the plugin does not hold: no events\' end sent, its key retired all the same, and the warning that'
    . ' its events may still come, linking the console\'s apps', count(callsOf($state, 'PUT')) === 1 && count(callsOf($state, 'DELETE')) === 2
    && $removed($state) && $state['messages'] === [$told, $eventsWarning('live', LIVE_APP, '')] && count(logsWith($state,
    'Disconnect: the live app\'s events: no_shop_id; its key: retired (HTTP 204). appId=' . LIVE_APP)) === 1 && clean($state));

$state         = $disconnect(['connection' => ['live_shop_id' => ''] + CONNECTION, 'http' => [['PUT', '/event-subscription', 200, '{}'],
    ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . SANDBOX_KEY]]]);
$disconnects[] = $state;
check('and its key not confirmed retired either: both warnings, linking the console\'s apps', $removed($state)
    && $state['messages'] === [$told, $eventsWarning('live', LIVE_APP, ''), $keyWarning('live', LIVE_APP, '')] && clean($state));

$state         = $disconnect(['connection' => ['live_app_id' => ''] + CONNECTION]);
$disconnects[] = $state;
check('a key of v2 whose app the plugin does not hold: retired with the key alone, no events\' end sent, and the warning of its'
    . ' events, linking the console\'s apps', count($callsWith($state, 'DELETE', LIVE_KEY)) === 1 && $callsWith($state, 'PUT', LIVE_KEY) === []
    && $removed($state) && $state['messages'] === [$told, $eventsWarning('live', '', LIVE_SHOP)] && count(logsWith($state,
    'Disconnect: the live app\'s events: no_app_id; its key: retired (HTTP 204). appId=')) === 1 && clean($state));

$wrongSlot     = 'ph_live_QSBsaXZlIGtleSBpbiB0aGUgc2FuZGJveCBzbG90';
$state         = $disconnect(['connection' => ['sandbox_token' => $wrongSlot] + CONNECTION, 'http' => [['PUT', '/event-subscription', 200, '{}'],
    ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . LIVE_KEY]]]);
$disconnects[] = $state;
check('a key of v2 in the other mode\'s place: retired all the same, its warning named by its own mode (Live), with its place\'s'
    . ' shop page', count($callsWith($state, 'DELETE', $wrongSlot)) === 1 && $removed($state)
    && $state['messages'] === [$told, $keyWarning('live', SANDBOX_APP, SANDBOX_SHOP)] && clean($state));

$state         = $disconnect(['transports' => ['socket']]);
$disconnects[] = $state;
check('a server with neither curl nor stream: no events\' end and no retire sent (never through the socket transport), the'
    . ' connection removed, and both warnings for each app', $state['httpCalls'] === [] && $removed($state)
    && $state['messages'] === [$told, $eventsWarning('sandbox', SANDBOX_APP, SANDBOX_SHOP), $keyWarning('sandbox', SANDBOX_APP, SANDBOX_SHOP),
        $eventsWarning('live', LIVE_APP, LIVE_SHOP), $keyWarning('live', LIVE_APP, LIVE_SHOP)]
    && count(logsWith($state, 'Disconnect: the live app\'s events: unreachable; its key: unreachable. appId=' . LIVE_APP)) === 1
    && $nothingOfTheAnswer($state) && clean($state));

$state         = $disconnect(['http' => [['PUT', '/event-subscription', 200, '{}'],
    ['DELETE', '/api/shop-keys/current', 503, '', null, 'Bearer ' . LIVE_KEY, NEWER_CONNECTION], $retired]]);
$disconnects[] = $state;
check('a reconnect saved while the disconnect\'s calls were on their way: kept, not removed; the administrator told so, with'
    . ' the warnings of the connection disconnected', $state['dbWrites'] === []
    && $state['messages'] === [['message' => 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_NEWER_KEPT', 'type' => 'warning'],
        $keyWarning('live', LIVE_APP, LIVE_SHOP)] && clean($state));

$state         = $disconnect(['http' => [['PUT', '/event-subscription', 200, '{}'],
    ['DELETE', '/api/shop-keys/current', 204, '', null, 'Bearer ' . SANDBOX_KEY, NEWER_CONNECTION], $retired]]);
$disconnects[] = $state;
check('every call made with the connection as read at the start: one saved during the first app\'s calls changes none of the'
    . ' second\'s', count($callsWith($state, 'PUT', LIVE_KEY)) === 1 && count($callsWith($state, 'DELETE', LIVE_KEY)) === 1
    && $callsWith($state, 'DELETE', NEW_LIVE_KEY) === [] && $callsWith($state, 'PUT', NEW_LIVE_KEY) === [] && clean($state));

$state         = $disconnect(['connection' => V1_CONNECTION, 'pluginParams' => ['sandbox' => '0', 'live_token' => V1_LIVE_TOKEN]]);
$disconnects[] = $state;
check('a connection of tokens of v1: nothing to end or retire, no token of v1 sent; it is removed, and the params\' old one with it',
    callsOf($state, 'PUT') === [] && callsOf($state, 'DELETE') === [] && $cleared($state)
    && written($state, 'params') === ['sandbox' => '0'] && clean($state));

$keyShown = array_filter($disconnects, static function (array $state): bool {
    $messages = json_encode($state['messages'], JSON_UNESCAPED_SLASHES);

    return str_contains($messages, SANDBOX_KEY) || str_contains($messages, LIVE_KEY) || str_contains($messages, BODY_MARK);
});
check('no message of a disconnect holds a key or anything of an answer\'s body', $keyShown === [] && count($disconnects) === 20);

// ---------------------------------------------------------------------------------------------------------------------
section('The administrator\'s pages: the settings card\'s setup, and the order card\'s link to the payment');

// The settings card itself is Joomla's form field, which these checks do not stand in for: its signal is checked here.
$gateway = static function (string $key, array $answers): array {
    World::$httpAnswers = $answers;
    World::$httpCalls   = [];
    $client = new \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient('https://console-api.paymenthood.com',
        'https://merchant-api.paymenthood.com', SANDBOX_APP, $key, static fn () => null);

    return [$client->hasGateway(), World::$httpCalls];
};
$methods = '[{"checkoutMethod":"ProviderHostedPage","paymentCheckoutMethodItems":[{"paymentProfile":{"paymentProfileId":3}}]}]';

[$has, $asked] = $gateway(SANDBOX_KEY, [['GET', '/payment-checkout-methods', 200, $methods]]);
check('an app the console lists a checkout method of has a gateway: its card is set up', $has === true && count($asked) === 1
    && $asked[0]['url'] === 'https://console-api.paymenthood.com/api/apps/' . SANDBOX_APP . '/payment-profiles/payment-checkout-methods'
    && !isset($asked[0]['headers']['Authorization']));
[$has] = $gateway(SANDBOX_KEY, [['GET', '/payment-checkout-methods', 200, '[]']]);
check('one it lists none of has none: "Setup incomplete", whatever its payments', $has === false);
[$has] = $gateway(SANDBOX_KEY, [['GET', '/payment-checkout-methods', 503, '']]);
check('a list that cannot be read tells nothing', $has === null);
[$has, $asked] = $gateway(V1_SANDBOX_TOKEN, [['GET', '/payment-checkout-methods', 200, $methods]]);
check('an app of a v1 token is not asked', $has === null && $asked === []);
[$has] = $gateway(SANDBOX_KEY, [['GET', '/payment-checkout-methods', 200, '[{"checkoutMethod":"CreditCard","paymentCheckoutMethodItems":[]}]']]);
check('a group with no method in it is no gateway', $has === false);

// The card says Reconnect for a token of v1 anywhere: the connection's (ApiClient::isKey), or the params' of before 1.1.0.
$legacy = static function (array $params): bool {
    World::$extensionParams = $params;
    World::$extensionFails  = false;

    return (new \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ConnectionStore(new \PaymenthoodChecks\FakeDatabase()))
        ->hasLegacyTokens();
};
check('a token of v1 left in the params is found; the shop\'s own settings are no token', $legacy(['sandbox' => '1', 'live_token' => V1_LIVE_TOKEN])
    && !$legacy(['sandbox' => '1', 'payment_status_success' => '1']));
$isKey = static fn (string $key, string $mode = ''): bool => \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient::isKey($key, $mode);
check('a key is one of v2 of its own mode alone', $isKey(SANDBOX_KEY, 'sandbox') && !$isKey(SANDBOX_KEY, 'live')
    && !$isKey(V1_LIVE_TOKEN, 'live') && $isKey(LIVE_KEY) && $isKey(SANDBOX_KEY));
check('and only with something after its prefix', !$isKey('ph_sandbox_', 'sandbox') && !$isKey('ph_live_', 'live')
    && !$isKey('ph_live_') && !$isKey('ph_') && !$isKey('ph_test_abc') && $isKey('ph_live_x', 'live'));

// What an app's card on the settings page shows (SetupbuttonField::appState), each app by its own key.
$appState = static function (array $answers, bool $connected = true, bool $subscribed = true): array {
    World::$httpAnswers = $answers;
    World::$httpCalls   = [];
    World::$httpUses    = [];
    $state = \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Field\SetupbuttonField::appState(SANDBOX_APP, SANDBOX_KEY, $connected,
        $subscribed);

    return [$state, World::$httpCalls];
};
$appRead = static fn (bool $active): array => ['GET', 'merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP, 200,
    json_encode(['appId' => SANDBOX_APP, 'isSandbox' => true, 'isActive' => $active, 'isSetupCompleted' => false])];

[$card, $asked] = $appState([$appRead(true), ['GET', '/payment-checkout-methods', 200, $methods]]);
check('an active app with a gateway: ready, its activity read at GET /v2/apps/{appId} with its key', $card === 'ready'
    && ($asked[0]['url'] ?? '') === 'https://merchant-api.paymenthood.com/v2/apps/' . SANDBOX_APP
    && ($asked[0]['headers']['Authorization'] ?? '') === 'Bearer ' . SANDBOX_KEY);
[$card] = $appState([$appRead(true), ['GET', '/payment-checkout-methods', 200, '[]']]);
check('an active app with no gateway: setup incomplete', $card === 'incomplete');
[$card, $asked] = $appState([$appRead(false), ['GET', '/payment-checkout-methods', 200, '[]']]);
check('an app that is not active: inactive, never setup incomplete', $card === 'inactive' && count($asked) === 1);

foreach ([
    'its activity cannot be read (500)'       => [['GET', 'merchant-api.paymenthood.com/v2/apps/', 500, problem(500, 'internalError')]],
    'PaymentHood cannot be reached'           => [],
    'an answer that tells no activity'        => [['GET', 'merchant-api.paymenthood.com/v2/apps/', 200, '{"appId":"' . SANDBOX_APP . '"}']],
    'its gateways cannot be read'             => [$appRead(true), ['GET', '/payment-checkout-methods', 503, '']],
] as $what => $answers) {
    [$card] = $appState($answers);
    check("$what: status unavailable, never setup incomplete", $card === 'unavailable');
}

[$card, $asked] = $appState([$appRead(true)], true, false);
check('an app whose events PaymentHood did not take: not subscribed, and nothing asked', $card === 'unsubscribed' && $asked === []);
[$card, $asked] = $appState([$appRead(true)], false);
check('an app with no key of v2: disconnected, and nothing asked', $card === 'disconnected' && $asked === []);

$orderCard = static function (array $more) use ($actionQuery): array {
    return request($more + [
        'client'         => 'administrator',
        'user'           => ['id' => 7],
        'formTokenValid' => true,
        'query'          => $actionQuery + ['action' => 'orderpaymentinfo', 'order_id' => ORDER_A],
        'http'           => [['GET', 'referenceId=' . ORDER_A, 200, listJson(payment())]],
    ]);
};

$state = $orderCard([]);
check('the order card: the payment\'s v2 id, and the console\'s page of that payment', $state['ended'] === 'close'
    && json_decode($state['output'], true) === ['paymentId' => PAYMENT_ID,
        'consoleUrl' => 'https://console.paymenthood.com/apps/' . SANDBOX_APP . '/payments/' . PAYMENT_ID] && clean($state));
$state = $orderCard(['params' => ['sandbox' => '0'] + PARAMS, 'http' => [['GET', '/v2/apps/' . LIVE_APP . '/payments?referenceId=' . ORDER_A, 200,
    listJson(payment())]]]);
check('in live mode, the live app\'s page', (json_decode($state['output'], true)['consoleUrl'] ?? '')
    === 'https://console.paymenthood.com/apps/' . LIVE_APP . '/payments/' . PAYMENT_ID && clean($state));
$state = $orderCard(['http' => [['GET', 'referenceId=' . ORDER_A, 200, listJson()]]]);
check('an order with no payment: no id and no link', json_decode($state['output'], true) === ['paymentId' => ''] && clean($state));
$state = $orderCard(['orders' => recorded(1, '06ABQ3Z1M8K2XRWE', LIVE_APP)]);
check('an order with its payment recorded: that payment, of the app it was made in, and nothing asked',
    json_decode($state['output'], true) === ['paymentId' => '06ABQ3Z1M8K2XRWE',
        'consoleUrl' => 'https://console.paymenthood.com/apps/' . LIVE_APP . '/payments/06ABQ3Z1M8K2XRWE'] && $state['httpCalls'] === []
    && clean($state));
$state = $orderCard(['client' => 'site', 'user' => null]);
check('a visitor gets nothing, and nothing is asked', json_decode($state['output'], true) === ['paymentId' => '']
    && $state['httpCalls'] === [] && clean($state));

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
section('Every call that carries the shop\'s key: curl or stream alone, no redirect followed');

// A server without curl, where Joomla's own order takes its socket transport, which follows a redirect with the request's
// headers, the key among them.
$socketFirst = ['socket', 'stream'];
$guardedCall = static fn (array $call): bool => $call['transports'] === ['curl', 'stream'] && $call['followsRedirects'] === false
    && $call['transport'] !== 'socket';

$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => checkoutAnswers(), 'transports' => $socketFirst]);
check('the pay action on a server whose default is the socket transport: the payment\'s create and its checkout session through'
    . ' stream, no redirect followed, and the buyer sent to PaymentHood as before', count($state['httpCalls']) === 2
    && array_filter($state['httpCalls'], $guardedCall) === $state['httpCalls'] && redirectOf($state) === SESSION_URL && clean($state));
$state = buyerPage(pageQuery(), ['orders' => recorded(4), 'transports' => $socketFirst]);
check('the result page on that server: the payment read through stream, no redirect followed, the order settled as before',
    $state['httpCalls'] !== [] && array_filter($state['httpCalls'], $guardedCall) === $state['httpCalls'] && stateOf($state, ORDER_A) === 1
    && clean($state));
$state = options([], null, ['transports' => $socketFirst]);
check('the checkout\'s gateways read on that server through stream, no redirect followed, the method offered as before',
    count($state['httpCalls']) === 1 && $guardedCall($state['httpCalls'][0]) && clean($state));

$state = pay(['order_id' => ORDER_A, 'ph_proof' => proof(ORDER_A)], ['http' => [['POST', '/v2/apps/' . SANDBOX_APP . '/payments', 302, '']]]);
$made  = callTo($state, 'POST', '/v2/apps/' . SANDBOX_APP . '/payments') ?? [];
check('a payment\'s create answered by a redirect (302): not followed, and the payment could not be started, as for a refusal',
    ($made['followsRedirects'] ?? null) === false && count($state['httpCalls']) === 1
    && (queryOf(redirectOf($state))['ph_error'] ?? '') === 'create_failed' && clean($state));
$state = buyerPage(pageQuery(), ['orders' => recorded(4), 'http' => [['GET', '/payments/' . PAYMENT_ID, 302, '']]]);
$read  = callTo($state, 'GET', '/payments/' . PAYMENT_ID) ?? [];
check('a payment\'s read answered by a redirect (302): not followed, and the order left as it is, as for an answer that tells'
    . ' nothing', ($read['followsRedirects'] ?? null) === false && count($state['httpCalls']) === 1 && stateOf($state, ORDER_A) === 4
    && clean($state));

// Every public call of the client, each with arguments of its types, every request answered: each request that carries a key
// (or a connect's code) takes the guarded path, so a call added later can't slip past it.
$client = new \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient('https://console-api.paymenthood.com',
    'https://merchant-api.paymenthood.com', SANDBOX_APP, SANDBOX_KEY, static fn () => null);
$order  = (object) ['order_id' => ORDER_A, 'user_id' => 0, 'user_email' => 'buyer.a@example.com'];
$sent   = [];

World::$httpTransports = $socketFirst;
World::$httpAnswers    = [['GET', '', 200, '{}'], ['POST', '', 200, '{}'], ['PUT', '', 200, '{}'], ['DELETE', '', 204, '']];

foreach ((new \ReflectionClass($client))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
    if ($method->isStatic() || $method->isConstructor()) {
        continue;
    }

    $arguments = array_map(static function (\ReflectionParameter $parameter) use ($order) {
        return match (ltrim((string) $parameter->getType(), '?')) {
            'object' => $order,
            'float'  => 25.0,
            'int'    => 1,
            'array'  => [],
            default  => 'x' . $parameter->getPosition(),
        };
    }, $method->getParameters());

    World::$httpCalls = [];
    $method->invokeArgs($client, $arguments);

    foreach (World::$httpCalls as $call) {
        $sent[] = ['call' => $method->getName()] + $call;
    }
}

World::$httpTransports = ['curl', 'socket', 'stream'];
World::$httpAnswers    = [];
$keyed     = array_filter($sent, static fn (array $call): bool => isset($call['headers']['Authorization']));
$keyedBy   = array_values(array_unique(array_column($keyed, 'call')));
$anonymous = array_values(array_unique(array_column(array_filter($sent, static fn (array $call): bool
    => !isset($call['headers']['Authorization'])), 'call')));
check(sprintf('every request of the client that carries a key or a code, from each of its public calls (%s): curl or stream'
    . ' alone, no redirect followed, never the socket transport; only %s send none', implode(', ', $keyedBy), implode(', ', $anonymous)),
    count($keyedBy) >= 9 && array_filter($keyed, $guardedCall) === $keyed);

$keyedCalls = array_filter($calls, static fn (array $call): bool => isset($call['headers']['Authorization']));
check(sprintf('every call that carries a key or a code, in every check above (%d calls): curl or stream alone, no redirect followed',
    count($keyedCalls)), count($keyedCalls) > 300 && array_filter($keyedCalls, $guardedCall) === $keyedCalls);

// ---------------------------------------------------------------------------------------------------------------------
section('Every call to PaymentHood has its timeouts, and nothing secret is written to the log');

$merchantCalls = array_filter($calls, static function (array $call): bool {
    return str_starts_with($call['url'], 'https://merchant-api.paymenthood.com/') || str_starts_with($call['url'], 'https://console-api.paymenthood.com/');
});
// The retirement's calls (an events' end, a key's retire) wait 10 s at most; every other call 30 s.
$retiringCall = static fn (array $call): bool => $call['method'] === 'DELETE'
    || ($call['method'] === 'PUT' && json_decode((string) $call['body'], true) === ['url' => null]);
$timed = array_filter($merchantCalls, static function (array $call) use ($retiringCall): bool {
    return $call['timeout'] === ($retiringCall($call) ? 10 : 30) && in_array($call['connectTimeout'], [10, 'no curl'], true);
});
check(sprintf('every call has a 10 s connect timeout, and a 30 s total, the retirement\'s 10 s (%d calls, %d of them the'
    . ' retirement\'s)', count($merchantCalls), count(array_filter($merchantCalls, $retiringCall))),
    count($merchantCalls) > 50 && count(array_filter($merchantCalls, $retiringCall)) > 40 && count($timed) === count($merchantCalls));

// Every call that carries a key to the console API (an event subscription, its end, a key's retire) goes through curl or
// stream alone and follows no redirect: Joomla's socket transport follows one with the request's headers.
$keyCalls = array_filter($calls, static fn (array $call): bool => str_contains($call['url'], '/event-subscription')
    || str_contains($call['url'], '/api/shop-keys/'));
check(sprintf('every event subscription, its end and every key\'s retire: curl or stream alone, no redirect followed (%d calls)',
    count($keyCalls)), count($keyCalls) > 60 && array_filter($keyCalls, static fn (array $call): bool => $call['transports'] !== ['curl', 'stream']
    || $call['followsRedirects'] !== false) === []);

// What the log may keep of a text from outside (a problem's detail, a transport error).
$redact = static fn (string $text): string => \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient::redact($text);
check('a query, a key, a signing secret, a bearer credential, a token and a line break are redacted', $redact(
    "Failed https://x.example/a?token=abc ph_live_abc123 whsec_abc= Bearer eyJhbGciOiJIUzI1NiJ9.e30.sig " . str_repeat('ab12', 10) . "\nFORGED")
    === 'Failed https://x.example/a?… ph_live_… whsec_… Bearer … … FORGED');
check('the words of a refusal are kept, and a payment\'s id, which is no secret', $redact('Payment \'06ABQ3Z1M8K2XRWD\' was not found.')
    === 'Payment \'06ABQ3Z1M8K2XRWD\' was not found.');
check('and the whole is 300 characters at most', strlen($redact(str_repeat('word ', 200))) <= 303);

$traceIds = ['0f8fad5b-d9cb-469f-a165-70867728950e', '4bf92f3577b34da6a3ce929d0e0e4736',
    '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', '4BF92F3577B34DA6A3CE929D0E0E4736'];
$kept = true;

foreach ($traceIds as $traceId) {
    $kept = $kept && $redact('Refused (trace id ' . $traceId . ').') === 'Refused (trace id ' . $traceId . ').';
}

check('a trace id stays readable: a UUID, 32 hex digits, a W3C traceparent', $kept);
check('but 64 hex digits, a UUID with more after it, or 33 hex digits are redacted', $redact('a ' . str_repeat('ab12', 16) . ' b')
    === 'a … b' && $redact('0f8fad5b-d9cb-469f-a165-70867728950e-x') === '…' && $redact(str_repeat('a', 33)) === '…');

// The settings page's providers: a transport's error, from outside, is redacted before the log keeps it.
World::$logs        = [];
World::$httpAnswers = [];
World::$httpFailure = 'Could not resolve https://console-api.example/api/apps/providers?key=ph_live_SECRET123 for Bearer abc.def';
$providersOf        = new \ReflectionMethod(\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Field\ProvidersField::class, 'doFetchAllProviders');
$providers          = $providersOf->invoke(new \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Field\ProvidersField());
World::$httpFailure = 'There is no network in the checks.';
$logs               = array_merge($logs, World::$logs);
check('the providers list that cannot be fetched: none, and its error logged redacted', $providers === []
    && World::$logs === ['providers API unreachable: RuntimeException - Could not resolve https://console-api.example/api/apps/providers?…'
        . ' for Bearer …']);

$secrets = [SANDBOX_SIGNING_SECRET, LIVE_SIGNING_SECRET, substr(SANDBOX_SIGNING_SECRET, 6), substr(LIVE_SIGNING_SECRET, 6),
    SANDBOX_TOKEN, LIVE_TOKEN, SANDBOX_KEY, LIVE_KEY, V1_SANDBOX_TOKEN, V1_LIVE_TOKEN, SITE_SECRET, TOKEN_A, TOKEN_B, TOKEN_C,
    NEW_SANDBOX_KEY, NEW_LIVE_KEY, NEW_SANDBOX_SECRET, NEW_LIVE_SECRET, CODE, VERIFIER, SESSION_URL, 'the-payers-secret-link',
    $hook, 'msg_2Kx9Qp7Lm3VtW8sN', 'msg_fromgetallheaders', 'SECRETKEY0123456789', 'token=abc', 'a1b2c3d4e5f6a7b8c9d0',
    'SECRET123', 'abc.def', BODY_MARK,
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

check(sprintf('no log line holds a secret, a token, a key, a proof, a header\'s value, a checkout\'s address or an event\'s body (%d lines)', count($logs))
    . ($found === [] ? '' : ': found ' . implode(', ', array_unique($found))), $found === [] && count($logs) > 50);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
