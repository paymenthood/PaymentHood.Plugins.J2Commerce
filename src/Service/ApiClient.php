<?php
/**
 * PaymentHood API client — the integration / business layer.
 *
 * All HTTP communication with the PaymentHood services lives here, isolated
 * from the plugin's event handling and from any presentation (HTML/CSS/JS).
 * The class is constructed with the base URLs, an app's id and key and a
 * logger callback, and returns plain data structures.
 *
 * Payments go to PaymentHood's merchant API v2 (/v2/apps/{appId}/...) with the app's key, ph_live_... or ph_sandbox_...,
 * which the connect fetched; its refusals are problem details (RFC 9457), told apart by their status and code. The
 * connect, the payment events' subscription, a key's retirement at a disconnect and the display-only lists of checkout
 * methods and providers are the console API's.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Log\Log;

final class ApiClient
{
    /** Seconds to reach PaymentHood, and for a whole call: no page of the shop waits longer for one. */
    public const CONNECT_TIMEOUT = 10;

    public const TIMEOUT = 30;

    /** Seconds for each call of a connection's retirement (an events' end, a key's retire): no page waits long for them. */
    public const RETIRE_TIMEOUT = 10;

    /** startCheckout(): the buyer goes to the checkout session's address. */
    public const REDIRECT = 'redirect';

    /** startCheckout(): the order's payment is paid, or ended unpaid: the result page shows which. */
    public const NOT_OPEN = 'not_open';

    /** startCheckout() and findPaymentByReference(): the app takes no payment now (its project unpaid or closed). */
    public const INACTIVE = 'inactive';

    /** startCheckout(): no gateway of the app takes the order's currency. */
    public const CURRENCY = 'currency';

    /** startCheckout(): PaymentHood refused the payment for good, so it could not be started. */
    public const REFUSED = 'refused';

    /**
     * startCheckout(): the order's reference holds a payment of another amount or currency (a total edited since): an
     * order is paid with one payment, so the store finishes it.
     */
    public const CONTACT = 'contact';

    /** startCheckout(): no answer, or none that tells for sure: the buyer may try again, nothing has ended. */
    public const UNCERTAIN = 'uncertain';

    /** findPaymentByReference(): the order's payment, none, or not known now (no answer, or one that tells nothing). */
    public const FOUND = 'found';

    public const NONE = 'none';

    public const UNKNOWN = 'unknown';

    /** A payment's statuses in the merchant API v2. One this version does not know tells nothing, and nothing is done on it. */
    public const STATUSES = ['created', 'pending', 'authorized', 'captured', 'failed', 'canceled', 'expired'];

    /** @var callable */
    private $logger;

    /**
     * @param string   $consoleApiUrl  The console API's origin (PAYMENT_APP_API_URL); its paths start with /api.
     * @param string   $merchantApiUrl The merchant API's origin (PAYMENT_API_URL); its v2 paths start with /v2.
     * @param string   $appId          The app's id (sandbox or live).
     * @param string   $key            The app's key of the merchant API v2.
     * @param callable $logger         function(string $message, int $priority): void
     */
    public function __construct(
        private string $consoleApiUrl,
        private string $merchantApiUrl,
        private string $appId,
        private string $key,
        callable $logger
    ) {
        $this->logger = $logger;
    }

    /**
     * Whether a stored key is one of the merchant API v2, as a connect of this version stores: of the mode named
     * (ph_sandbox_..., ph_live_...), or of either, with something after its prefix. An earlier version's is a token of v1,
     * which this one never sends: such a shop counts as not connected until it connects again.
     */
    public static function isKey(string $key, string $mode = ''): bool
    {
        if ($mode === '') {
            return self::isKey($key, 'sandbox') || self::isKey($key, 'live');
        }

        $prefix = 'ph_' . $mode . '_';

        return str_starts_with($key, $prefix) && strlen($key) > strlen($prefix);
    }

    /**
     * Joomla's HTTP client, with a connect timeout of its own: Joomla sets the connect timeout to the whole call's, and an
     * unreachable host would then hold a page for all of it. A call passes TIMEOUT (or less) as its total.
     *
     * @param bool $guarded For a call whose key must reach PaymentHood's own address alone: curl or stream, told to follow
     *                      no redirect, as Joomla's transports follow one by default and send the request's headers on to
     *                      wherever it points, and its socket transport does so whatever it is told. Where neither is
     *                      there, Joomla throws, and the call is not made.
     *
     * @return \Joomla\CMS\Http\Http
     */
    public static function http(bool $guarded = false)
    {
        $options = \defined('CURLOPT_CONNECTTIMEOUT') ? ['transport.curl' => [\CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT]] : [];

        return $guarded
            ? HttpFactory::getHttp($options + ['follow_location' => false], ['curl', 'stream'])
            : HttpFactory::getHttp($options);
    }

    /** True when the app's id or a key of the merchant API v2 is missing. */
    public function needsSetup(): bool
    {
        return $this->appId === '' || !self::isKey($this->key);
    }

    /**
     * The app, as GET /v2/apps/{appId} answers it: isActive (false while its project is unpaid or closed), and more.
     *
     * @return array|null Null when it could not be read.
     */
    public function getApp(): ?array
    {
        if ($this->needsSetup()) {
            return null;
        }

        $reply = $this->send('GET', $this->v2Url([]), null, $this->key);

        return $reply['status'] === 200 && is_array($reply['json']) && is_bool($reply['json']['isActive'] ?? null)
            ? $reply['json']
            : null;
    }

    /**
     * Fetch the configured checkout methods (with provider icons inlined): the console's list, which has the icons and
     * groups that v2's list of gateways lacks.
     *
     * @return array Decoded method groups, or [] on any error.
     */
    public function fetchCheckoutMethods(): array
    {
        $methods = $this->checkoutMethods();

        return $methods === null ? [] : $this->inlineCheckoutMethodIcons($methods);
    }

    /**
     * Whether the app has a gateway that takes payments: the console lists no checkout method of it until one is
     * connected and active. (v2's isSetupCompleted is not this: it waits for a first payment too.) A group of the list
     * with no method in it is none.
     *
     * @return bool|null Null when the list could not be read.
     */
    public function hasGateway(): ?bool
    {
        $methods = $this->checkoutMethods();

        if ($methods === null) {
            return null;
        }

        foreach ($methods as $group) {
            $items = is_array($group) ? ($group['paymentCheckoutMethodItems'] ?? null) : null;

            if (is_array($items) && $items !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The app's gateways that take a payment in the currency: GET /v2/apps/{appId}/payment-profiles?currency=...
     *
     * @return array|null The gateways, [] for none, or null when they could not be read.
     */
    public function listProfiles(string $currency): ?array
    {
        if ($this->needsSetup() || $currency === '') {
            return null;
        }

        $reply = $this->send('GET', $this->v2Url(['payment-profiles'], ['currency' => $currency]), null, $this->key);

        if ($reply['status'] !== 200 || !is_array($reply['json']) || !array_is_list($reply['json'])) {
            $this->log('listProfiles: ' . self::describe($reply) . ' currency=' . self::redact($currency), Log::WARNING);

            return null;
        }

        return $reply['json'];
    }

    /**
     * The order's payment: its reference is the order's id, unique in the shop, so there is one at most.
     *
     * @return array{outcome: string, payment: array|null} FOUND with the payment; NONE; INACTIVE; or UNKNOWN where
     *         PaymentHood could not be asked, or answered with something that is not the order's payment.
     */
    public function findPaymentByReference(string $orderId): array
    {
        if ($this->needsSetup() || $orderId === '') {
            return ['outcome' => self::UNKNOWN, 'payment' => null];
        }

        $url   = $this->v2Url(['payments'], ['referenceId' => $orderId, 'pageSize' => 1]);
        $reply = $this->send('GET', $url, null, $this->key);

        if ($reply['status'] !== 200) {
            $this->log('findPaymentByReference: ' . self::describe($reply) . ' orderId=' . $orderId, Log::WARNING);

            return ['outcome' => self::isAppInactive($reply) ? self::INACTIVE : self::UNKNOWN, 'payment' => null];
        }

        $list     = is_array($reply['json']) ? $reply['json'] : [];
        $payments = $list['payments'] ?? null;

        if ($payments === []) {
            return ['outcome' => self::NONE, 'payment' => null];
        }

        $payment = is_array($payments) ? reset($payments) : null;

        // The list is filtered by the reference: a payment of another one, or with no id, is never taken for the order's.
        if (!self::isPaymentOf($payment, $orderId)) {
            $this->log('findPaymentByReference: the answer is not the order\'s payment. orderId=' . $orderId, Log::WARNING);

            return ['outcome' => self::UNKNOWN, 'payment' => null];
        }

        return ['outcome' => self::FOUND, 'payment' => $payment];
    }

    /**
     * A payment by its id, as PaymentHood holds it.
     *
     * @return array{status: int, payment: array|null, inactive: bool} status is the HTTP status, 0 when PaymentHood could
     *         not be reached; payment is the payment of a 200 that is the one asked for, null for any other answer; inactive
     *         tells a refusal because the app takes no payment now.
     */
    public function getPayment(string $paymentId): array
    {
        if ($this->needsSetup() || $paymentId === '') {
            return ['status' => 0, 'payment' => null, 'inactive' => false];
        }

        $reply   = $this->send('GET', $this->v2Url(['payments', $paymentId]), null, $this->key);
        $payment = $reply['status'] === 200 && is_array($reply['json']) && ($reply['json']['paymentId'] ?? null) === $paymentId
            ? $reply['json']
            : null;

        if ($payment === null) {
            $this->log('getPayment: ' . ($reply['status'] === 200 ? 'an answer that is not the payment asked for'
                : self::describe($reply)) . '. paymentId=' . $paymentId, Log::WARNING);
        }

        return ['status' => $reply['status'], 'payment' => $payment, 'inactive' => self::isAppInactive($reply)];
    }

    /**
     * Start an order's checkout: the order's payment (made now, or the one its reference names already, where its amount
     * and currency are the order's) and a checkout session of it, whose address the buyer is sent to. Making a payment
     * calls no provider, so a payment made again for the same order is answered, never charged twice.
     *
     * @return array{outcome: string, payment: array|null, url: string} The outcome (REDIRECT with the session's address in
     *         url, NOT_OPEN, INACTIVE, CURRENCY, CONTACT, REFUSED or UNCERTAIN), and the order's payment where there is
     *         one of a status this version knows.
     *
     * @param string $amount The order's total in its own currency, as v2 writes money (Paymenthood::orderAmount()).
     */
    public function startCheckout(object $order, string $amount, string $currency, string $returnUrl): array
    {
        $orderId = (string) $order->order_id;
        $request = $this->paymentRequest($order, $amount, $currency, $returnUrl);
        $url     = $this->v2Url(['payments']);

        $this->log(sprintf('[Order %s] POST %s amount=%s %s', $orderId, $url, $request['amount']['value'], $currency));

        $reply = $this->send('POST', $url, $request, $this->key);

        if ($reply['status'] >= 200 && $reply['status'] < 300) {
            // A success whose body is no payment of the order (none, no JSON, another's) tells nothing for sure: the
            // payment may have been made.
            if (!self::isPaymentOf($reply['json'], $orderId)) {
                $this->log(sprintf('[Order %s] The answer is not the order\'s payment (HTTP %d).', $orderId, $reply['status']),
                    Log::ERROR);

                return ['outcome' => self::UNCERTAIN, 'payment' => null, 'url' => ''];
            }

            $payment = $reply['json'];
        } else {
            $outcome = $this->refusalOf($reply, $orderId);

            if ($outcome !== 'referenceConflict') {
                return ['outcome' => $outcome, 'payment' => null, 'url' => ''];
            }

            // The reference names a payment made with other input. It is the order's only where its amount and currency
            // are the order's (a customer that changed, say); one of another amount (a total edited since) is never paid
            // for this order, which is paid with one payment: the store finishes it.
            $found = $this->findPaymentByReference($orderId);

            if ($found['outcome'] !== self::FOUND) {
                $outcome = $found['outcome'] === self::INACTIVE ? self::INACTIVE : self::UNCERTAIN;

                return ['outcome' => $outcome, 'payment' => null, 'url' => ''];
            }

            if (!self::isSameMoney($found['payment']['amount'] ?? null, $request['amount'])) {
                $this->log(sprintf('[Order %s] The order\'s reference holds a payment of another amount or currency: nothing'
                    . ' is started. paymentId=%s', $orderId, $found['payment']['paymentId']), Log::ERROR);

                return ['outcome' => self::CONTACT, 'payment' => null, 'url' => ''];
            }

            $payment = $found['payment'];
        }

        $paymentId = $payment['paymentId'];

        $this->log(sprintf('[Order %s] Payment HTTP=%d paymentId=%s status=%s', $orderId, $reply['status'], $paymentId,
            is_string($payment['status'] ?? null) ? self::redact($payment['status']) : '?'));

        // A status this version does not know tells nothing of whether the payment may be paid: nothing starts, and
        // nothing of it is recorded on the order.
        if (!in_array($payment['status'] ?? null, self::STATUSES, true)) {
            $this->log(sprintf('[Order %s] The payment\'s status is none this version knows. paymentId=%s', $orderId,
                $paymentId), Log::WARNING);

            return ['outcome' => self::UNCERTAIN, 'payment' => null, 'url' => ''];
        }

        // Only a payment nobody paid yet takes a checkout session.
        if (!self::isOpen($payment)) {
            return ['outcome' => self::NOT_OPEN, 'payment' => $payment, 'url' => ''];
        }

        $session = $this->send('POST', $this->v2Url(['payments', $paymentId, 'checkout-sessions']), new \stdClass(),
            $this->key);
        $address = $session['status'] === 201 && is_array($session['json']) && is_string($session['json']['url'] ?? null)
            ? $session['json']['url']
            : '';

        if ($address === '') {
            $this->log(sprintf('[Order %s] No checkout session: %s', $orderId, self::describe($session)), Log::WARNING);

            return ['outcome' => match (true) {
                self::isAppInactive($session) => self::INACTIVE,
                // Paid or ended since it was read.
                $session['status'] === 409 && self::problem($session)['code'] === 'paymentNotOpen' => self::NOT_OPEN,
                default => self::UNCERTAIN,
            }, 'payment' => $payment, 'url' => ''];
        }

        // Never the session's address: it is the buyer's secret.
        $this->log(sprintf('[Order %s] Checkout session made. paymentId=%s', $orderId, $paymentId));

        return ['outcome' => self::REDIRECT, 'payment' => $payment, 'url' => $address];
    }

    /** Whether a payment takes a new checkout session: one that nobody has paid yet. */
    public static function isOpen(array $payment): bool
    {
        return in_array($payment['status'] ?? null, ['created', 'pending'], true);
    }

    /**
     * A money of v2 in its currency's minor unit ("1234" JPY is 1234, "12.50" USD 1250), or null where it is none: no
     * decimal string as v2 writes one (a number, "1e3"), or written with more decimals than its currency has ("1234.00"
     * of JPY), which PaymentHood never writes.
     */
    public static function minorUnits(mixed $money): ?int
    {
        return is_array($money) && is_string($money['currency'] ?? null)
            ? CurrencyDecimals::minorUnits($money['value'] ?? null, $money['currency'], true)
            : null;
    }

    // -----------------------------------------------------------------------
    // Connecting the shop to a project
    // -----------------------------------------------------------------------

    /**
     * Trade a project's connection code for the project's two apps and a key of each, of the merchant API v2:
     * POST /api/projects/{projectId}/connections, the code as the bearer token, the code verifier in the body.
     *
     * Neither the code, the verifier nor the answer is logged: the answer holds the apps' keys and signing secrets.
     *
     * @return array{status:int, answer:mixed, projectClosed:bool} status is the HTTP status, or 0 when PaymentHood
     *         could not be reached; answer is the decoded body of a 200, null otherwise.
     */
    public function connectProject(string $projectId, string $authorizationCode, string $codeVerifier): array
    {
        $reply = $this->send(
            'POST',
            rtrim($this->consoleApiUrl, '/') . '/api/projects/' . rawurlencode($projectId) . '/connections',
            ['codeVerifier' => $codeVerifier, 'apiVersion' => 2],
            $authorizationCode
        );

        $body     = $reply['json'];
        $typeName = is_array($body) ? ($body['typeName'] ?? $body['TypeName'] ?? null) : null;

        return [
            'status'        => $reply['status'],
            'answer'        => $reply['status'] === 200 ? $body : null,
            'projectClosed' => $reply['status'] === 400 && is_string($typeName)
                && str_ends_with($typeName, 'ProjectClosedException'),
        ];
    }

    /**
     * Tell an app's shop where to send its payment events, and the token they carry, or, with no address, to send them
     * no more: PUT /api/apps/{appId}/shops/{shopId}/event-subscription, with the app's own key. The plugin's event
     * handler takes an event only with this token.
     *
     * @return int The HTTP status (2xx done), 0 when PaymentHood could not be reached.
     */
    public function subscribeEvents(string $appId, string $shopId, string $key, ?string $eventsUrl, ?string $token): int
    {
        $reply = $this->send(
            'PUT',
            $this->eventSubscriptionUrl($appId, $shopId),
            $eventsUrl === null
                ? ['url' => null]
                : ['url' => $eventsUrl, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $token],
            $key
        );

        $done = $reply['status'] >= 200 && $reply['status'] < 300;

        $this->log('subscribeEvents' . ($eventsUrl === null ? ' (end)' : '') . ': ' . ($done ? 'HTTP ' . $reply['status']
            : self::describe($reply)) . ' appId=' . $appId . ' shopId=' . $shopId, $done ? Log::INFO : Log::ERROR);

        return $reply['status'];
    }

    /**
     * Tell an app's shop, of a connection the shop forgets, to send its payment events no more: the same PUT with no
     * address, with the app's own key, through curl or stream alone, following no redirect, RETIRE_TIMEOUT at most. Nothing
     * is logged here: the retirement logs its own line, with the status alone.
     *
     * @return int The HTTP status (2xx done), 0 when it could not be made or PaymentHood could not be reached.
     */
    public function endEvents(string $appId, string $shopId, string $key): int
    {
        return $this->send('PUT', $this->eventSubscriptionUrl($appId, $shopId), ['url' => null], $key, true)['status'];
    }

    /**
     * Retire a key of the shop's at PaymentHood: DELETE /api/shop-keys/current, the key as its own bearer, as the key that
     * calls retires itself, so a key the shop forgets is no longer one PaymentHood takes. Through curl or stream alone,
     * following no redirect (its 3xx is the answer), RETIRE_TIMEOUT at most. Only 204 says the key is retired (now, or
     * before, so asking again is harmless); a 401 is a key PaymentHood does not take from this server, and anything else
     * (no answer, a fault) tells nothing. Nothing is logged here: the retirement logs its own line, with the status alone.
     *
     * @return int The HTTP status, 0 when it could not be made or PaymentHood could not be reached.
     */
    public function retireKey(string $key): int
    {
        return $this->send('DELETE', rtrim($this->consoleApiUrl, '/') . '/api/shop-keys/current', null, $key, true)['status'];
    }

    /** The address of an app's shop's event subscription at the console API. */
    private function eventSubscriptionUrl(string $appId, string $shopId): string
    {
        return rtrim($this->consoleApiUrl, '/') . '/api/apps/' . rawurlencode($appId) . '/shops/' . rawurlencode($shopId)
            . '/event-subscription';
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /**
     * A text from outside (a problem's detail, a transport error) as the log may keep it: no address's query, nothing
     * that looks like a key, a secret or a token, no line break, and 300 characters at most. A trace id stays readable
     * (a UUID, 32 hex digits, or a W3C traceparent), as PaymentHood's support finds a request by it.
     */
    public static function redact(string $text): string
    {
        $rules = [
            '~\?[^\s#]*~'                                 => '?…',      // an address's query
            '~\b(ph_(?:live|sandbox)_|whsec_)\S*~'        => '$1…',     // a key or a signing secret of PaymentHood's
            '~\b(Bearer|Basic)\s+\S+~i'                   => '$1 …',    // a credential as a header carries it
            '~\beyJ[\w-]*\.[\w.-]*~'                      => 'eyJ…',    // a JSON web token (version 1's keys)
            '~[\x00-\x1f\x7f]+~'                          => ' ',       // a line break, which could forge a log line
        ];

        $text = (string) preg_replace(array_keys($rules), array_values($rules), $text);

        // Any other long opaque value, unless it is a trace id as a whole.
        $text = (string) preg_replace_callback('~\b[A-Za-z0-9_-]{32,}~', static function (array $match): string {
            return preg_match('~^(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-f]{32}|[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}'
                . '-[0-9a-f]{2})$~iD', $match[0]) === 1 ? $match[0] : '…';
        }, $text);

        return strlen($text) > 300 ? substr($text, 0, 300) . '…' : $text;
    }

    /** The console's list of the app's checkout methods, its gateways among them. It is anonymous, so no key is sent. */
    private function checkoutMethods(): ?array
    {
        if ($this->needsSetup()) {
            return null;
        }

        $reply = $this->send('GET', rtrim($this->consoleApiUrl, '/') . '/api/apps/' . rawurlencode($this->appId)
            . '/payment-profiles/payment-checkout-methods');

        if ($reply['status'] !== 200 || !is_array($reply['json'])) {
            $this->log('checkoutMethods: ' . self::describe($reply), Log::WARNING);

            return null;
        }

        return $reply['json'];
    }

    /**
     * What a refused create comes to: INACTIVE, CURRENCY, UNCERTAIN where it may not be final (no answer, a timeout, too
     * many requests, a fault of PaymentHood's), 'referenceConflict', or REFUSED.
     */
    private function refusalOf(array $reply, string $orderId): string
    {
        $code    = self::problem($reply)['code'];
        $outcome = match (true) {
            self::isAppInactive($reply)                                     => self::INACTIVE,
            $code === 'invalidPaymentProfile'                               => self::CURRENCY,
            $reply['status'] === 409 && $code === 'referenceConflict'       => 'referenceConflict',
            in_array($reply['status'], [0, 408, 429], true) || $reply['status'] >= 500 => self::UNCERTAIN,
            default                                                         => self::REFUSED,
        };

        $this->log(sprintf('[Order %s] No payment made (%s): %s', $orderId, $outcome, self::describe($reply)),
            $outcome === self::REFUSED ? Log::ERROR : Log::WARNING);

        return $outcome;
    }

    /** A payment of the order: its reference the order's id, and an id of its own. */
    private static function isPaymentOf(mixed $payment, string $orderId): bool
    {
        return is_array($payment) && ($payment['referenceId'] ?? null) === $orderId
            && is_string($payment['paymentId'] ?? null) && $payment['paymentId'] !== '';
    }

    /** Whether a money of v2 is the same as another: its currency and its value. */
    private static function isSameMoney(mixed $money, array $other): bool
    {
        return is_array($money) && ($money['currency'] ?? null) === $other['currency']
            && self::minorUnits($money) !== null && self::minorUnits($money) === self::minorUnits($other);
    }

    /**
     * An order's payment as the merchant API v2 takes it: nothing more, as it refuses a field it does not know.
     *
     * @return array<string, mixed>
     */
    private function paymentRequest(object $order, string $amount, string $currency, string $returnUrl): array
    {
        $orderId = (string) $order->order_id;

        // J2Commerce surfaces customer info on the order row + order info table.
        $orderInfo = method_exists($order, 'getOrderInformation') ? $order->getOrderInformation() : null;
        $info      = is_object($orderInfo) ? $orderInfo : new \stdClass();
        $userId    = (int) ($order->user_id ?? 0);

        // A guest has no id of the shop's: one of the order, the same at every try, so a payment sent again is the same
        // input and is answered as such.
        $customer = array_filter([
            'customerId' => $userId > 0 ? (string) $userId : 'guest-' . $orderId,
            'givenName'  => trim((string) ($info->billing_first_name ?? $order->first_name ?? '')),
            'familyName' => trim((string) ($info->billing_last_name ?? $order->last_name ?? '')),
            'email'      => trim((string) ($order->user_email ?? $info->billing_email ?? '')),
            'telephone'  => self::telephone((string) ($info->billing_phone_1 ?? $info->billing_mobile_phone ?? '')),
        ], static fn (string $value): bool => $value !== '');

        return [
            'referenceId' => $orderId,
            // In the currency's own decimals ("1234" JPY, "12.50" USD); a fraction it has no room for is sent as it is, for
            // PaymentHood to refuse, never rounded to another amount.
            'amount'      => ['value' => CurrencyDecimals::format($amount, $currency), 'currency' => $currency],
            'captureMode' => 'automatic',
            'customer'    => $customer,
            'order'       => ['id' => $orderId, 'description' => 'Order ' . $orderId],
            'returnUrl'   => $returnUrl,
        ];
    }

    /** A telephone number in E.164, the only form v2 takes; '' for one in any other, which is then not sent. */
    private static function telephone(string $phone): string
    {
        $phone = (string) preg_replace('/[\s.()\-]/', '', $phone);

        return preg_match('/^\+[1-9][0-9]{1,14}$/D', $phone) === 1 ? $phone : '';
    }

    /** An address of the app in the merchant API v2, /v2/apps/{appId}/..., each part of the path encoded. */
    private function v2Url(array $path, array $query = []): string
    {
        $url = rtrim($this->merchantApiUrl, '/') . '/v2/apps/' . rawurlencode($this->appId);

        foreach ($path as $part) {
            $url .= '/' . rawurlencode((string) $part);
        }

        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * One call: its HTTP status, 0 where PaymentHood could not be reached, and its JSON answer. Neither the key nor the
     * answer is logged here: an answer can hold keys, secrets or the buyer's checkout address.
     *
     * Every call that carries a bearer (an app's key, or a connect's code) goes through curl or stream alone, following no
     * redirect (http()'s guard): its 3xx is the answer, and where neither transport is there it is not made, as where
     * PaymentHood cannot be reached. This is the one place the client sends such a call, so none can go another way.
     *
     * @param array|object|null $body     Sent as JSON; an object for {}.
     * @param bool              $retiring A call of a connection's retirement: RETIRE_TIMEOUT at most, and where it cannot
     *                                    be made, its caller logs why in words of its own, so nothing of the transport's
     *                                    error is logged here.
     *
     * @return array{status: int, json: mixed}
     */
    private function send(string $method, string $url, array|object|null $body = null, ?string $bearer = null,
        bool $retiring = false): array
    {
        $headers = ['Accept' => 'application/json'];

        if ($bearer !== null) {
            $headers['Authorization'] = 'Bearer ' . $bearer;
        }

        $data = null;

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $data                    = (string) json_encode(
                $body,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
        }

        $timeout = $retiring ? self::RETIRE_TIMEOUT : self::TIMEOUT;

        try {
            $http     = self::http($bearer !== null);
            $response = match ($method) {
                'GET'    => $http->get($url, $headers, $timeout),
                'POST'   => $http->post($url, $data, $headers, $timeout),
                'PUT'    => $http->put($url, $data, $headers, $timeout),
                'DELETE' => $http->delete($url, $headers, $timeout),
            };
        } catch (\Throwable $e) {
            if (!$retiring) {
                $this->log($method . ' ' . strtok($url, '?') . ': PaymentHood could not be reached (' . get_class($e) . ' - '
                    . self::redact($e->getMessage()) . ').', Log::WARNING);
            }

            return ['status' => 0, 'json' => null];
        }

        return ['status' => (int) $response->code, 'json' => json_decode((string) $response->body, true)];
    }

    /**
     * A refusal's problem details: its code, detail and trace id, '' where it names none.
     *
     * @return array{code: string, detail: string, traceId: string}
     */
    private static function problem(array $reply): array
    {
        $json = is_array($reply['json']) ? $reply['json'] : [];

        return [
            'code'    => is_string($json['code'] ?? null) ? $json['code'] : '',
            'detail'  => is_string($json['detail'] ?? null) ? $json['detail'] : '',
            'traceId' => is_string($json['traceId'] ?? null) ? $json['traceId'] : '',
        ];
    }

    /**
     * A refusal in a line, for the log: its status, code and trace id, by which PaymentHood's support finds it, as they
     * came, and its detail redacted.
     */
    private static function describe(array $reply): string
    {
        if ($reply['status'] === 0) {
            return 'PaymentHood could not be reached';
        }

        $problem = self::problem($reply);

        return 'HTTP ' . $reply['status']
            . ($problem['code'] !== '' ? ' ' . self::redact($problem['code']) : '')
            . ($problem['detail'] !== '' ? ': ' . self::redact($problem['detail']) : '')
            . ($problem['traceId'] !== '' ? ' (trace id ' . self::redact($problem['traceId']) . ')' : '');
    }

    /** Whether PaymentHood refused a call because the app takes no payment now (its project unpaid or closed). */
    private static function isAppInactive(array $reply): bool
    {
        return $reply['status'] >= 400 && self::problem($reply)['code'] === 'appInactive';
    }

    /** Inline each provider's SVG icons as base64 data URIs (CDN MIME workaround). */
    private function inlineCheckoutMethodIcons(array $methods): array
    {
        foreach ($methods as &$group) {
            if (!is_array($group) || empty($group['paymentCheckoutMethodItems'])) {
                continue;
            }

            foreach ($group['paymentCheckoutMethodItems'] as &$item) {
                if (!is_array($item) || empty($item['paymentProfile']['paymentProvider'])) {
                    continue;
                }

                foreach (['iconUri1', 'iconUri2'] as $key) {
                    $item['paymentProfile']['paymentProvider'][$key] = $this->inlineSvgIcon(
                        (string) ($item['paymentProfile']['paymentProvider'][$key] ?? '')
                    );
                }
            }
            unset($item);
        }
        unset($group);

        return $methods;
    }

    private function inlineSvgIcon(string $iconUri): string
    {
        static $cache = [];

        if ($iconUri === '' || stripos($iconUri, '.svg') === false || str_starts_with($iconUri, 'data:image/')) {
            return $iconUri;
        }

        if (isset($cache[$iconUri])) {
            return $cache[$iconUri];
        }

        try {
            $response = self::http()->get($iconUri, ['Accept' => 'image/svg+xml,*/*'], 10);
        } catch (\Throwable $e) {
            return $cache[$iconUri] = $iconUri;
        }

        $svg = trim((string) $response->body);

        if ($response->code !== 200 || stripos($svg, '<svg') === false) {
            return $cache[$iconUri] = $iconUri;
        }

        return $cache[$iconUri] = 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private function log(string $message, int $priority = Log::INFO): void
    {
        ($this->logger)($message, $priority);
    }
}
