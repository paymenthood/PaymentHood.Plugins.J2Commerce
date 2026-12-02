<?php
/**
 * Paymenthood Payment Plugin for J2Commerce 6.x.
 *
 * Joomla 4 / 5 / 6 - namespace: J2Commerce\Plugin\J2Commerce\PaymentPaymenthood
 *               class: Paymenthood (\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood)
 *
 * Plugin group : j2commerce
 * Element      : payment_paymenthood
 *
 * J2Commerce events handled
 * -------------------------
 * onJ2CommerceAcceptSubscriptionPayment  - returns false (no subscriptions)
 * onJ2CommerceCalculateFees              - no-op
 * onJ2CommerceGetPaymentOptions          - geozone + subtotal gate
 * onJ2CommerceGetPaymentPlugins          - advertise this plugin in the picker
 * onJ2CommercePrePayment                 - render the Paymenthood payment card
 * onJ2CommercePostPayment                - dispatch on paction (display/process/cancel/callback)
 * onJ2CommerceProcessWebhook             - server-to-server IPN handler
 * onAjaxPaymenthood                      - connect / disconnect (administrator only), checkout-methods JSON,
 *                                          pay-now redirect, webhook
 * onBeforeRender                         - inject the small provider-icon strip on the checkout page
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension;

\defined('_JEXEC') or die;


use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\PluginLayoutTrait;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Helper\AdminTheme;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Helper\AssetVersion;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ConnectionStore;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\OrderProof;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\WebhookSignature;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

final class Paymenthood extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use PluginLayoutTrait;

    protected $autoloadLanguage = true;

    protected $_name = 'payment_paymenthood';

    protected $_type = 'j2commerce';

    /** Single source of truth for Paymenthood service URLs - also referenced by Field classes. */
    public const PANEL_URL           = 'https://console.paymenthood.com';
    public const PAYMENT_APP_API_URL = 'https://console-api.paymenthood.com';
    public const PAYMENT_API_URL     = 'https://merchant-api.paymenthood.com';

    /**
     * com_ajax address of the administrator-only connect actions (connect, connectcallback, disconnect), without the
     * action's name and relative to the administrator's base address. SetupbuttonField builds its buttons from it.
     */
    public const CONNECT_ACTION_URL = 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=';

    /** Session key of the pending connect: the one the logged-in administrator started and has not finished. */
    private const PENDING_CONNECT_KEY = 'plg_j2commerce_payment_paymenthood_pending_connect';

    /** A pending connect can be finished for 15 minutes. */
    private const PENDING_CONNECT_LIFETIME = 900;

    /** J2Commerce's own New status (its core row J2COMMERCE_NEW), which an order has until a payment is started. */
    private const J2COMMERCE_STATUS_NEW = 5;

    /** The stored connection to a project, read once per request (see connection()). */
    private ?array $projectConnection = null;

    public function __construct(
        DispatcherInterface $dispatcher,
        array $config,
        private Language $language,
        DatabaseInterface $db
    ) {
        parent::__construct($dispatcher, $config);

        $this->setDatabase($db);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'onJ2CommerceAcceptSubscriptionPayment' => 'onAcceptSubscriptionPayment',
            'onJ2CommerceCalculateFees'             => 'onCalculateFees',
            'onJ2CommerceGetPaymentOptions'         => 'onGetPaymentOptions',
            'onJ2CommerceGetPaymentPlugins'         => 'onGetPaymentPlugins',
            'onJ2CommercePrePayment'                => 'onPrePayment',
            'onJ2CommercePostPayment'               => 'onPostPayment',
            'onJ2CommerceProcessWebhook'            => 'onProcessWebhook',
            'onJ2CommerceAfterAdminOrderPayment'     => 'onAfterAdminOrderPayment',
            'onAjaxPaymenthood'                     => 'onAjaxPaymenthood',
            'onBeforeRender'                        => 'onBeforeRender',
        ];
    }

    // -----------------------------------------------------------------------
    // J2Commerce lifecycle events
    // -----------------------------------------------------------------------

    public function onAcceptSubscriptionPayment(Event $event): void
    {
        if (($event->getArguments()[0] ?? null) !== $this->_name) {
            return;
        }
        $event->setArgument('result', false);
    }

    public function onCalculateFees(Event $event): void
    {
        // Paymenthood does not add surcharges; this is intentionally a no-op.
        if (($event->getArguments()[0] ?? null) !== $this->_name) {
            return;
        }
    }

    public function onGetPaymentOptions(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_name || $order === null) {
            return;
        }

        $found = true;

        $geozoneId = (int) $this->params->get('geozone_id', 0);

        if ($geozoneId > 0) {
            $order->setAddress();
            $address = $order->getBillingAddress();
            $found   = $this->checkGeozone($geozoneId, $address);
        }

        if ($found) {
            $found = $this->checkSubtotalLimits((float) $order->order_subtotal);
        }

        $event->setArgument('result', $found);
    }

    public function onGetPaymentPlugins(Event $event): void
    {
        // Logo shown next to the method name in the checkout payment list.
        // Falls back to the bundled Paymenthood logo when no custom image is set: the one drawn for a white ground, on
        // a white plate of its own, as the site template may be dark and J2Commerce renders the image itself.
        $image = (string) $this->params->get('display_image', '');

        if ($image === '') {
            $image = AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-plate.png');
        }

        $result   = $event->getArgument('result', []);
        $result[] = [
            'element' => $this->_name,
            'name'    => Text::_($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD')),
            'image'   => $image,
        ];
        $event->setArgument('result', $result);
    }

    public function onPrePayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->prePayment((array) $data);
        $event->setArgument('result', $result);
    }

    public function onPostPayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->postPayment((object) $data);
        $event->setArgument('result', $result);
    }

    public function onProcessWebhook(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';

        if ($element !== $this->_name) {
            return;
        }

        $this->handleWebhook();
    }

    /**
     * Admin order detail: render a Paymenthood card under the order's payment
     * section, showing the Paymenthood logo + payment id and a button that opens
     * the payment directly in the Paymenthood console. Only renders for orders
     * paid with Paymenthood that already have a payment session.
     *
     * Styling uses J2Commerce's own admin card/Bootstrap classes (no injected
     * CSS); the only inline style is the logo's intrinsic sizing.
     */
    public function onAfterAdminOrderPayment(Event $event): void
    {
        $order = $event->getArguments()[0] ?? null;

        if (!is_object($order) || ($order->orderpayment_type ?? '') !== $this->_name || $this->needsSetup()) {
            return;
        }

        $orderId = (string) ($order->order_id ?? '');

        if ($orderId === '') {
            return;
        }

        // The Paymenthood payment id is loaded in the browser (skeleton -> value)
        // so the order page never blocks on the API call.
        $infoUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=orderpaymentinfo&order_id=' . urlencode($orderId)
            . '&' . Session::getFormToken() . '=1';

        $logoLight = htmlspecialchars(AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-light.png'), ENT_QUOTES, 'UTF-8');
        $logoDark  = htmlspecialchars(AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-dark.png'), ENT_QUOTES, 'UTF-8');
        $safeInfo  = htmlspecialchars($infoUrl, ENT_QUOTES, 'UTF-8');
        $idLabel   = htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_ID'), ENT_QUOTES, 'UTF-8');
        $viewLabel = htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_VIEW_IN_CONSOLE'), ENT_QUOTES, 'UTF-8');

        // Logo + shimmer-skeleton styling, registered in the document head (not
        // inline in the card body). Light variant (dark artwork) for light themes;
        // dark variant (light artwork) for Bootstrap / Joomla dark mode. The card is
        // J2Commerce's admin card, dark only where the admin is: Joomla 5.1 and later
        // say so on <html> (data-bs-theme), Joomla 5.0 through AdminTheme's script
        // (data-ph-dark), and Joomla 4 has no dark admin. The system's dark mode alone
        // put the light artwork on a light card there.
        AdminTheme::register();
        Factory::getDocument()->addStyleDeclaration(
            '.ph-od-logo{height:52px;width:auto;max-width:230px;object-fit:contain;vertical-align:middle}'
            . '.ph-od-logo--dk{display:none}'
            . '[data-bs-theme="dark"] .ph-od-logo--lt,[data-ph-dark] .ph-od-logo--lt{display:none}'
            . '[data-bs-theme="dark"] .ph-od-logo--dk,[data-ph-dark] .ph-od-logo--dk{display:inline-block}'
            . '.ph-od-sk{position:relative;overflow:hidden;display:inline-block;background:#e2e8f0;border-radius:6px;vertical-align:middle}'
            . '.ph-od-sk::after{content:"";position:absolute;inset:0;transform:translateX(-100%);background:linear-gradient(90deg,rgba(255,255,255,0),rgba(255,255,255,.65) 50%,rgba(255,255,255,0));animation:ph-od-sweep 1.2s infinite}'
            . '@keyframes ph-od-sweep{100%{transform:translateX(100%)}}'
            . '[data-bs-theme="dark"] .ph-od-sk,[data-ph-dark] .ph-od-sk{background:#334155}'
            . '[data-bs-theme="dark"] .ph-od-sk::after,[data-ph-dark] .ph-od-sk::after{background:linear-gradient(90deg,rgba(255,255,255,0),rgba(148,163,184,.28) 50%,rgba(255,255,255,0))}'
        );

        $html = '<div id="ph-od-card" data-url="' . $safeInfo . '" class="j2c-detail-card-payment j2c-detail-card d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 mb-3">'
            . '<div class="d-flex align-items-center">'
            . '<div class="me-3">'
            . '<img src="' . $logoLight . '" alt="Paymenthood" class="ph-od-logo ph-od-logo--lt">'
            . '<img src="' . $logoDark . '" alt="" aria-hidden="true" class="ph-od-logo ph-od-logo--dk">'
            . '</div>'
            . '<div>'
            . '<div class="fw-bold fs-6">Paymenthood</div>'
            . '<div class="text-muted small">' . $idLabel . ': '
            . '<strong class="text-body" id="ph-od-id"><span class="ph-od-sk" style="width:160px;height:12px"></span></strong></div>'
            . '</div>'
            . '</div>'
            . '<span id="ph-od-btn-sk" class="ph-od-sk" style="width:120px;height:31px;border-radius:6px"></span>'
            . '<a id="ph-od-btn" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary rounded-1" style="display:none">'
            . $viewLabel . '</a>'
            . '</div>';

        Factory::getDocument()->addScriptDeclaration(<<<'JS'
(function () {
    function run() {
        var card = document.getElementById('ph-od-card');
        if (!card || card.dataset.phDone) { return; }
        card.dataset.phDone = '1';
        function fail() { card.style.display = 'none'; }
        fetch(card.getAttribute('data-url'), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.paymentId) { fail(); return; }
                var idEl = document.getElementById('ph-od-id');
                if (idEl) { idEl.textContent = d.paymentId; }
                var sk = document.getElementById('ph-od-btn-sk');
                if (sk && sk.parentNode) { sk.parentNode.removeChild(sk); }
                var btn = document.getElementById('ph-od-btn');
                if (btn) { btn.href = d.consoleUrl || '#'; btn.style.display = ''; }
            })
            .catch(fail);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
JS);

        $result   = $event->getArgument('result', []);
        $result[] = $html;
        $event->setArgument('result', $result);
    }

    /**
     * Admin-only JSON endpoint: return the Paymenthood payment id + console URL
     * for an order, used by the order-detail card to fill in after a skeleton.
     */
    private function handleAjaxOrderPaymentInfo(): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);

        // A visitor who is not logged in has a session and a form token of their own in the administrator
        // application too, so the token alone does not make this endpoint the administrator's.
        if (!$this->isBackendUser() || !Session::checkToken('get') || $this->needsSetup()) {
            echo json_encode(['paymentId' => '']);
            $app->close();
        }

        $orderId   = (string) $app->getInput()->getString('order_id', '');
        $payment   = $orderId !== '' ? $this->api()->getPaymentByReference($orderId) : null;
        $paymentId = is_array($payment) ? (string) ($payment['paymentId'] ?? '') : '';

        if ($paymentId === '') {
            echo json_encode(['paymentId' => '']);
            $app->close();
        }

        $creds      = $this->getActiveCredentials();
        $consoleUrl = rtrim(self::PANEL_URL, '/') . '/' . urlencode($creds['app_id'])
            . '/payments/detail?appId=' . urlencode($creds['app_id'])
            . '&paymentId=' . urlencode($paymentId);

        echo json_encode(['paymentId' => $paymentId, 'consoleUrl' => $consoleUrl]);
        $app->close();
    }

    // -----------------------------------------------------------------------
    // Pre / Post payment
    // -----------------------------------------------------------------------

    private function prePayment(array $data): string
    {
        if ($this->needsSetup()) {
            $this->log('Pre-payment requested but plugin is not connected to Paymenthood.', Log::ERROR);

            return $this->renderServiceUnavailable();
        }

        $orderId = (string) ($data['order_id'] ?? '');
        $amount  = (float) ($data['orderpayment_amount'] ?? 0.0);

        $order = $this->loadOrder($orderId);

        if ($order === null) {
            $this->log('Pre-payment: order not found. orderId=' . $orderId, Log::ERROR);

            return $this->renderServiceUnavailable();
        }

        // Every address made for the buyer carries the order's proof. Without the site's secret or the order's token
        // none can be made, and no link is given that the pages would then refuse.
        if ($this->orderProof($order) === '') {
            $this->log('Pre-payment: no payment link can be made - ' . ($this->siteSecret() === '' ? 'the site has no secret'
                : 'the order has no token') . '. orderId=' . $order->order_id, Log::ERROR);

            return $this->renderServiceUnavailable();
        }

        $currency = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));

        if ($amount <= 0) {
            $amount = (float) ($order->order_total ?? 0);
        }

        // Fetch the supported providers server-side and render their tiles directly
        // in the card, so they always show without depending on client-side JS.
        $checkoutMethods = $this->api()->fetchCheckoutMethods();

        $vars       = new \stdClass();
        $vars->html = $this->buildPaymentMethodSelectionForm(
            $checkoutMethods,
            $this->payActionUrl($order),
            $amount,
            $currency,
            $orderId
        );

        return $this->renderLayout('prepayment', $vars);
    }

    private function postPayment(object $data): string
    {
        $app     = Factory::getApplication();
        $input   = $app->getInput();
        // Default to '' so an ABSENT paction (the normal buyer return) maps to the
        // display handler. getString() returns null when the param is missing, and
        // match() uses strict comparison - null would NOT equal '' and would wrongly
        // fall through to the error branch. One in parts (paction[]=) is no paction.
        $paction = $input->getString('paction', '');
        $paction = is_string($paction) ? $paction : 'invalid';

        // What the address says is logged cleaned only, so that no address can forge a line of the log.
        $this->log('PostPayment dispatch: paction="' . self::loggedWord($paction) . '" order_id="'
            . self::loggedOrderId($input->getString('order_id', '')) . '"');

        try {
            return match ($paction) {
                '', 'display' => $this->postPaymentDisplay(),
                'callback'    => $this->postPaymentCallback(),
                'cancel'      => $this->postPaymentCancel(),
                'process'     => $this->postPaymentDisplay(),
                default       => $this->postPaymentError($paction),
            };
        } catch (\Throwable $e) {
            $this->log('PostPayment EXCEPTION: ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine(), Log::ERROR);

            $vars          = new \stdClass();
            $vars->message = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST');

            return $this->renderLayout('message', $vars);
        }
    }

    private function postPaymentDisplay(): string
    {
        // Before anything else: the order of the address, for its buyer only.
        $order   = $this->loadBuyerOrder('result page');
        $orderId = (string) $order->order_id;
        $phError = Factory::getApplication()->getInput()->getString('ph_error', '');

        if ($phError === 'inactive') {
            return $this->renderServiceUnavailable();
        }

        if ($phError === 'create_failed') {
            $vars               = new \stdClass();
            $vars->service_card = $this->buildPaymentErrorCard($this->payActionUrl($order));

            return $this->renderLayout('postpayment', $vars);
        }

        $paymentState  = 'pending';
        $redirectUrl   = '';
        $phPaymentId   = 0;
        $transactionId = '';

        $apiData = $this->api()->getPaymentByReference($orderId);

        if (is_array($apiData)) {
            $paymentState  = strtolower((string) ($apiData['paymentState'] ?? 'pending'));
            $redirectUrl   = (string) ($apiData['redirectUrl'] ?? '');
            $phPaymentId   = (int) ($apiData['paymentId'] ?? 0);
            $transactionId = (string) ($apiData['transactionId'] ?? '');
        }

        $this->log('Result page: API state=' . $paymentState . ' orderId=' . $orderId . ' phPaymentId=' . $phPaymentId);

        // Best-effort terminal-only status sync (in case the webhook was missed)
        $this->syncPaymentStatus($order, $paymentState, $phPaymentId, $transactionId, 'ReturnFallback', true);

        $vars                 = new \stdClass();
        $vars->order_id       = $orderId;
        $vars->amount         = number_format((float) ($order->order_total ?? 0), 2);
        $vars->currency_code  = strtoupper((string) ($order->currency_code ?? 'USD'));
        $vars->date           = !empty($order->created_on) ? date('M j, Y', strtotime((string) $order->created_on)) : '';
        $vars->payment_state  = $paymentState;
        $vars->redirect_url   = $redirectUrl;
        $vars->is_sandbox     = (int) $this->params->get('sandbox', 1) === 1;
        $vars->confirmation_card = $this->buildConfirmationCard(
            $orderId,
            $vars->amount,
            $vars->currency_code,
            $vars->date,
            $paymentState,
            $redirectUrl
        );
        $vars->onafterpayment_text = (string) $this->params->get('onafterpayment', '');

        return $this->renderLayout('postpayment', $vars);
    }

    private function postPaymentCallback(): string
    {
        // J2Commerce calls this on the return URL when paction=callback.
        // Mirror display behaviour but keep a separate log entry for traceability.
        $this->log('Return callback hit (paction=callback) - delegating to display handler.');

        return $this->postPaymentDisplay();
    }

    private function postPaymentCancel(): string
    {
        // Before anything else: the order of the address, for its buyer only.
        $order = $this->loadBuyerOrder('cancel');
        $state = (int) $order->order_state_id;
        $vars  = new \stdClass();

        if (!$this->isAwaitingPayment($state)) {
            $this->log('Cancel: the order is not waiting for payment and is left as it is. orderId=' . $order->order_id
                . ' state=' . $state);
            $vars->message = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST');

            return $this->renderLayout('message', $vars);
        }

        $cancelStatus          = (int) $this->params->get('payment_status_cancelled', 6);
        $order->order_state_id = $cancelStatus;
        $order->store();
        OrderHistoryHelper::add(
            orderId: (string) $order->order_id,
            comment: Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_HISTORY_CANCELLED'),
            orderStateId: $cancelStatus,
        );

        $vars->message = Text::_($this->params->get(
            'oncancelpayment',
            'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CANCELLED_BY_BUYER'
        ));

        return $this->renderLayout('message', $vars);
    }

    private function postPaymentError(string $paction = ''): string
    {
        $input = Factory::getApplication()->getInput();

        $this->log('PostPayment ERROR branch (showing "Invalid payment request"): '
            . 'unexpected paction="' . self::loggedWord($paction) . '" order_id="' . self::loggedOrderId($input->getString('order_id', ''))
            . '" ph_error="' . self::loggedWord($input->getString('ph_error', '')) . '"',
            Log::WARNING);

        $vars          = new \stdClass();
        $vars->message = $this->params->get(
            'onerrorpayment',
            Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST')
        );

        return $this->renderLayout('message', $vars);
    }

    // -----------------------------------------------------------------------
    // Webhook handler
    // -----------------------------------------------------------------------

    private function handleWebhook(): void
    {
        $this->log('Webhook received.');

        $mode          = (int) $this->params->get('sandbox', 1) === 1 ? 'sandbox' : 'live';
        $webhookSecret = $this->connection()[$mode . '_webhook_secret'];

        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers    = getallheaders() ?: [];
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        $receivedToken = stripos($authHeader, 'Bearer ') === 0 ? substr($authHeader, 7) : '';

        // Diagnostic: always logged so mismatches are visible (helps debug proxy header-stripping)
        $this->log(
            'Webhook secret check: storedLen=' . strlen($webhookSecret)
            . ' receivedLen=' . strlen($receivedToken)
            . ' authHeaderPresent=' . ($authHeader !== '' ? 'yes' : 'NO'),
            Log::WARNING
        );

        if ($webhookSecret === '' || !hash_equals($webhookSecret, $receivedToken)) {
            http_response_code(401);
            $this->log('Webhook rejected - invalid token.', Log::WARNING);
            return;
        }

        // The body exactly as it came: the signature is over these bytes, and JSON encoded again would have others.
        $rawBody = file_get_contents('php://input');
        $rawBody = is_string($rawBody) ? $rawBody : '';

        // Then PaymentHood's signature, made with the signing secret of the same app, before the body is used at all.
        if (!$this->checkWebhookSignature($this->connection()[$mode . '_webhook_signing_secret'], $rawBody, $mode)) {
            http_response_code(401);
            return;
        }

        if ($rawBody === '') {
            http_response_code(400);
            $this->log('Webhook rejected - empty body.', Log::WARNING);
            return;
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            http_response_code(400);
            $this->log('Webhook rejected - invalid JSON.', Log::WARNING);
            return;
        }

        $payload       = isset($data['payment']) && is_array($data['payment']) ? $data['payment'] : $data;
        $orderId       = (string) ($payload['referenceId'] ?? $payload['order_id'] ?? '');
        $phPaymentId   = (int) ($payload['paymentId'] ?? 0);
        $transactionId = (string) ($payload['transactionId'] ?? $payload['id'] ?? '');

        if ($orderId === '') {
            http_response_code(400);
            $this->log('Webhook rejected - orderId missing. phPaymentId=' . $phPaymentId, Log::WARNING);
            return;
        }

        // Verify by calling the API directly - never trust the webhook body for state.
        $apiData = $this->api()->getPaymentByReference($orderId, 30);

        if (!is_array($apiData)) {
            http_response_code(502);
            $this->log('Webhook rejected - could not verify payment via API. orderId=' . $orderId, Log::ERROR);
            return;
        }

        $paymentState  = strtolower((string) ($apiData['paymentState'] ?? ''));
        $transactionId = (string) ($apiData['transactionId'] ?? $transactionId);

        $order = $this->loadOrder($orderId);
        if ($order === null) {
            http_response_code(404);
            $this->log('Webhook: order not found. orderId=' . $orderId, Log::WARNING);
            return;
        }

        $result = $this->syncPaymentStatus($order, $paymentState, $phPaymentId, $transactionId, 'Webhook process', false);

        http_response_code(200);
        echo json_encode([
            'received' => true,
            'order_id' => $orderId,
            'result'   => $result,
        ]);
    }

    /**
     * True when the webhook carries PaymentHood's signature (Standard Webhooks), made with the signing secret of the
     * app whose token it carried. Where no such secret is stored, as for a shop that an earlier version connected and
     * an update carried over, the token alone lets it in, and the log says so every time.
     *
     * A refusal's log line has the reason alone, and for a webhook outside the time window the clock difference:
     * never the secret, a header's value or the body.
     */
    private function checkWebhookSignature(string $signingSecret, string $rawBody, string $mode): bool
    {
        if ($signingSecret === '') {
            $this->log('Webhook signature not checked - no signing secret is stored for the ' . $mode . ' app, so only'
                . ' its bearer token was checked. Connecting again (Connect to another project, the same project)'
                . ' fetches the secret.', Log::WARNING);

            return true;
        }

        $headers         = WebhookSignature::readHeaders($_SERVER, function_exists('getallheaders') ? (getallheaders() ?: []) : []);
        $clockDifference = null;
        $result          = WebhookSignature::verify(
            $signingSecret,
            $headers['id'],
            $headers['timestamp'],
            $headers['signature'],
            $rawBody,
            time(),
            $clockDifference
        );

        if ($result === WebhookSignature::VALID) {
            return true;
        }

        $this->log('Webhook rejected - signature ' . $result . match ($result) {
            WebhookSignature::OUTSIDE_WINDOW => ': the shop\'s clock minus the signed time is ' . $clockDifference . ' s.',
            WebhookSignature::MISMATCH       => '. A signing secret rotated at the PaymentHood console makes every webhook'
                . ' fail like this until the shop is connected again (Connect to another project, the same project).',
            default                          => '.',
        }, Log::WARNING);

        return false;
    }

    // -----------------------------------------------------------------------
    // com_ajax handler (connect / disconnect / checkout-methods JSON / pay redirect / webhook)
    // -----------------------------------------------------------------------

    public function onAjaxPaymenthood(Event $event): void
    {
        $app    = Factory::getApplication();
        $input  = $app->getInput();
        $action = $input->getString('action', '');

        // The request's address is never logged: it can hold an administrator's form token, or the state and the
        // authorization code of a connect. An action that is not listed below is answered with nothing.
        switch ($action) {
            case 'checkoutmethods':
                $this->handleAjaxCheckoutMethods();
                break;

            case 'pay':
                $this->handleAjaxPay();
                break;

            case 'webhook':
                // Server-to-server IPN from Paymenthood. Authenticated inside
                // handleWebhook() by its bearer token and Paymenthood's signature -
                // NOT by a Joomla CSRF token (an external caller can't carry one).
                $this->handleWebhook();
                $app->close();
                break;

            case 'orderpaymentinfo':
                $this->handleAjaxOrderPaymentInfo();
                break;

            case 'connect':
                $this->handleAjaxConnect();
                break;

            case 'connectcallback':
                $this->handleAjaxConnectCallback();
                break;

            case 'disconnect':
                $this->handleAjaxDisconnect();
                break;
        }
    }

    private function handleAjaxCheckoutMethods(): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);

        if ($this->needsSetup()) {
            echo json_encode([]);
            $app->close();
        }

        echo json_encode($this->api()->fetchCheckoutMethods());
        $app->close();
    }

    private function handleAjaxPay(): void
    {
        // Before anything else: the order of the address, for its buyer only.
        $order   = $this->loadBuyerOrder('pay');
        $orderId = (string) $order->order_id;

        if ($this->needsSetup()) {
            $this->log('Pay aborted - plugin not configured. orderId=' . $orderId, Log::WARNING);
            $this->jsRedirect($this->buyerPageUrl($order, 'cancel'), Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_NOT_CONFIGURED'), 'error');
        }

        $amount     = (float) ($order->order_total ?? 0);
        $currency   = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));

        // Where PaymentHood sends the buyer back: the result page, with the order's proof in its address.
        $returnUrl  = $this->buyerPageUrl($order);

        $webhookUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook'
            . '&order_id=' . urlencode($orderId);

        $redirectUrl = $this->api()->createHostedPayment($order, $amount, $currency, $returnUrl, $webhookUrl);

        if ($redirectUrl === 'APP_INACTIVE') {
            $this->jsRedirect($this->buyerPageUrl($order, 'display', 'inactive'));
        }

        if ($redirectUrl === 'ALREADY_PAID') {
            $this->jsRedirect($this->buyerPageUrl($order, 'display'));
        }

        if ($redirectUrl === null || $redirectUrl === '') {
            $this->jsRedirect($this->buyerPageUrl($order, 'display', 'create_failed'));
        }

        $this->syncPaymentStatus($order, 'pending', 0, '', 'PaymentInitiated', false);
        $this->jsRedirect($redirectUrl);
    }

    // -----------------------------------------------------------------------
    // Connecting the shop to a Paymenthood project (administrator only)
    //
    // com_ajax has no access control of its own: it runs in the site and in the
    // administrator application, and for a visitor who is not logged in too. So
    // each of the three actions first makes sure of who asks (isConnectAdmin).
    // -----------------------------------------------------------------------

    /**
     * Start of a connect: the administrator pressed Connect, or "Connect to another project", on the settings page.
     *
     * A POST with Joomla's form token. It makes the state and the code verifier, keeps them in the administrator's
     * session as the pending connect, and sends the browser to the Paymenthood console with the verifier's challenge.
     * The form token goes to this request alone, and the verifier leaves the server only in the callback's own call
     * to Paymenthood.
     */
    private function handleAjaxConnect(): void
    {
        if (!$this->isConnectAdmin()) {
            $this->refuseConnectRequest();
        }

        $app = Factory::getApplication();

        if ($app->getInput()->getMethod() !== 'POST' || !Session::checkToken('post')) {
            $this->log('Connect: start refused - no valid form token.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_TOKEN_ERROR'), 'error');
        }

        // Where Paymenthood sends the browser back: the callback in the shop's own administrator. It is built from
        // Joomla's base address, which is the configured live_site where the site has one and else the host that
        // this administrator's own request came to. Joomla keeps no other address of the site.
        $returnUrl = Uri::base() . self::CONNECT_ACTION_URL . 'connectcallback';

        if (!$this->isAcceptedReturnUrl($returnUrl)) {
            $this->log('Connect: start refused - the administrator is not served over https.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_HTTPS_ERROR'), 'error');
        }

        $userId        = (int) $app->getIdentity()->id;
        $state         = bin2hex(random_bytes(32));
        $codeVerifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        // One pending connect at a time: a new start takes the place of an older one.
        $app->getSession()->set(self::PENDING_CONNECT_KEY, [
            'state'         => $state,
            'code_verifier' => $codeVerifier,
            'user_id'       => $userId,
            'created'       => time(),
        ]);

        $this->log('Connect: started. userId=' . $userId);

        $app->redirect(
            self::PANEL_URL . '/connect?returnUrl=' . urlencode($returnUrl . '&paymenthood_state=' . $state)
            . '&codeChallenge=' . $codeChallenge
        );
    }

    /**
     * End of a connect: Paymenthood sent the browser back with the project the merchant chose and a code for it.
     *
     * The checks are made in this order, and each one that fails ends the request with nothing stored. The connection
     * is stored whole, in one statement, and only after Paymenthood has answered with both apps of the project.
     */
    private function handleAjaxConnectCallback(): void
    {
        // 1. A logged-in administrator who may edit plugins, in the administrator application.
        if (!$this->isConnectAdmin()) {
            $this->refuseConnectRequest();
        }

        $app     = Factory::getApplication();
        $session = $app->getSession();
        $pending = $session->get(self::PENDING_CONNECT_KEY);

        // 2. A pending connect in this session, started by this user, not older than 15 minutes.
        if (
            !is_array($pending)
            || (int) ($pending['user_id'] ?? 0) !== (int) $app->getIdentity()->id
            || time() - (int) ($pending['created'] ?? 0) > self::PENDING_CONNECT_LIFETIME
        ) {
            $session->remove(self::PENDING_CONNECT_KEY);
            $this->log('Connect: callback refused - no pending connect of this administrator, or it has expired.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_EXPIRED_ERROR'), 'error');
        }

        // 3. The state in the address is the pending connect's own. A wrong one leaves the pending connect as it is:
        //    a made-up link must not be able to end a connect that is under way.
        $state = (string) ($pending['state'] ?? '');

        if ($state === '' || !hash_equals($state, $this->getConnectParameter('paymenthood_state'))) {
            $this->log('Connect: callback refused - the state is not the pending connect\'s.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_STATE_ERROR'), 'error');
        }

        // This is the one callback the pending connect allows. It is used up now, before anything else of the address
        // is looked at and before Paymenthood is called, so the same address cannot be used a second time.
        $codeVerifier = (string) ($pending['code_verifier'] ?? '');
        $session->remove(self::PENDING_CONNECT_KEY);

        if ($this->getConnectParameter('error') !== '') {
            $this->log('Connect: cancelled at the Paymenthood console.');
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_CANCELLED'), 'warning');
        }

        // 4. A project id that is a GUID, and a code. The code goes into a request header, so it may hold no
        //    whitespace and no control character.
        $projectId         = $this->getConnectParameter('projectId');
        $authorizationCode = $this->getConnectParameter('authorizationCode');

        if (
            preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $projectId) !== 1
            || $authorizationCode === ''
            || preg_match('/[\x00-\x20\x7f]/', $authorizationCode) === 1
            || $codeVerifier === ''
        ) {
            $this->log('Connect: callback refused - no project id or no authorization code.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_MISSING_CODE'), 'error');
        }

        $api        = $this->api();
        $result     = $api->connectProject($projectId, $authorizationCode, $codeVerifier);
        $connection = $result['status'] === 200 ? $this->buildConnection($projectId, $result['answer']) : null;

        if ($connection === null) {
            $this->log('Connect: failed. projectId=' . $projectId . ' http=' . $result['status'], Log::ERROR);
            $this->endConnectRequest(
                match (true) {
                    $result['status'] === 0   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_UNREACHABLE'),
                    $result['status'] === 200 => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_UNEXPECTED_ANSWER'),
                    $result['status'] === 401 => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_CODE_EXPIRED'),
                    $result['status'] === 403 => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_REFUSED'),
                    $result['projectClosed']  => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_PROJECT_CLOSED'),
                    default                   => Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_FAILED', $result['status']),
                },
                'error'
            );
        }

        // Everything of the connection at once, in place of the project that was connected before. The sandbox switch
        // is a setting of the shop and is left as it is.
        try {
            $this->connectionStore()->save($connection);
        } catch (\Throwable $e) {
            // Only the kind of the error is logged: a database error's text can quote the statement, which holds the keys.
            $this->log('Connect: the connection could not be stored (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_STORE_ERROR'), 'error');
        }

        $this->log('Connect: connected. projectId=' . $connection['project_id']
            . ' liveAppId=' . $connection['live_app_id'] . ' sandboxAppId=' . $connection['sandbox_app_id']);

        // As before: each app is told the token to send with its webhooks.
        $sandboxRegistered = $api->registerWebhookAuth(
            $connection['sandbox_app_id'],
            $connection['sandbox_token'],
            $connection['sandbox_webhook_secret']
        );
        $liveRegistered = $api->registerWebhookAuth(
            $connection['live_app_id'],
            $connection['live_token'],
            $connection['live_webhook_secret']
        );

        if (!$sandboxRegistered || !$liveRegistered) {
            $app->enqueueMessage(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING'), 'warning');
        }

        $this->endConnectRequest(
            Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_SUCCESS',
                htmlspecialchars($connection['project_name'], ENT_QUOTES, 'UTF-8')
            ),
            'message'
        );
    }

    /**
     * Disconnect: a POST with Joomla's form token. It removes the stored connection, whole, and the shop then takes no
     * Paymenthood payments until it is connected again.
     */
    private function handleAjaxDisconnect(): void
    {
        if (!$this->isConnectAdmin()) {
            $this->refuseConnectRequest();
        }

        $app = Factory::getApplication();

        if ($app->getInput()->getMethod() !== 'POST' || !Session::checkToken('post')) {
            $this->log('Disconnect refused - no valid form token.', Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_TOKEN_ERROR'), 'error');
        }

        $projectId = $this->connection()['project_id'];

        try {
            $this->connectionStore()->clear();
        } catch (\Throwable $e) {
            $this->log('Disconnect: the connection could not be removed (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_ERROR'), 'error');
        }

        // A connect that was started and not finished must not bring a connection back after this.
        $app->getSession()->remove(self::PENDING_CONNECT_KEY);

        $this->log('Disconnected. projectId=' . $projectId . ' userId=' . (int) $app->getIdentity()->id);
        $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_SUCCESS'), 'message');
    }

    /**
     * The connection to store, made of Paymenthood's answer to a connect. Null unless the answer is whole: the project
     * that was asked for, with exactly one live app and one sandbox app, each with its id and its key.
     *
     * @return array<string, string>|null Every one of ConnectionStore::FIELDS.
     */
    private function buildConnection(string $projectId, mixed $answer): ?array
    {
        if (
            !is_array($answer)
            || !is_string($answer['projectId'] ?? null)
            || strcasecmp($answer['projectId'], $projectId) !== 0
            || !is_array($answer['apps'] ?? null)
            || count($answer['apps']) !== 2
        ) {
            return null;
        }

        $connection = [
            'project_id'   => $answer['projectId'],
            'project_name' => is_string($answer['projectName'] ?? null) ? $answer['projectName'] : '',
        ];

        foreach ($answer['apps'] as $app) {
            if (!is_array($app) || !is_bool($app['isSandbox'] ?? null)) {
                return null;
            }

            $mode   = $app['isSandbox'] ? 'sandbox' : 'live';
            $appId  = $app['appId'] ?? null;
            $token  = $app['authorizationCode'] ?? null;
            $secret = $app['webhookSigningSecret'] ?? null;

            // A second app of the same kind, or an app without its id or its key, makes the whole answer worthless.
            if (
                isset($connection[$mode . '_app_id'])
                || !is_string($appId) || $appId === ''
                || !is_string($token) || $token === ''
            ) {
                return null;
            }

            $connection[$mode . '_app_id']                 = $appId;
            $connection[$mode . '_token']                  = $token;
            $connection[$mode . '_webhook_signing_secret'] = is_string($secret) ? $secret : '';

            // The plugin's own token, which the app sends with its webhooks. A new one is made at every connect, so
            // a project's apps are never given the token that was made for another project's.
            $connection[$mode . '_webhook_secret'] = bin2hex(random_bytes(32));
        }

        return $connection;
    }

    /** True in the administrator application, for a logged-in user who may log in there. */
    private function isBackendUser(): bool
    {
        $app = Factory::getApplication();

        if (!$app->isClient('administrator')) {
            return false;
        }

        $user = $app->getIdentity();

        return $user !== null && (int) $user->id > 0 && $user->authorise('core.login.admin');
    }

    /**
     * True for the only one who may connect or disconnect the shop: a logged-in administrator who may change a
     * plugin's settings (what com_plugins itself asks for before it shows or saves them), in a request that names
     * this plugin's own group.
     */
    private function isConnectAdmin(): bool
    {
        $app = Factory::getApplication();

        if (!$this->isBackendUser() || $app->getInput()->getCmd('group', '') !== $this->_type) {
            return false;
        }

        $user = $app->getIdentity();

        return $user->authorise('core.manage', 'com_plugins') && $user->authorise('core.edit', 'com_plugins');
    }

    /** The answer to anyone else: a bare 403 page that tells nothing about the plugin or the shop. */
    private function refuseConnectRequest(): never
    {
        http_response_code(403);
        echo htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_NOT_ALLOWED'), ENT_QUOTES, 'UTF-8');
        Factory::getApplication()->close();
        exit;
    }

    /**
     * End a connect action of the administrator: the browser goes to the plugin's settings page, which shows the
     * message. Nothing of the request's own address is kept, so no state or code stays in the address bar.
     */
    private function endConnectRequest(string $message, string $type): never
    {
        $app = Factory::getApplication();
        $app->enqueueMessage($message, $type);
        $app->redirect($this->getSettingsUrl());
        exit;
    }

    /**
     * The plugin's settings page: com_plugins' own address for opening a plugin, which checks the right to edit it
     * again and then goes on to the plain edit address.
     */
    private function getSettingsUrl(): string
    {
        $extensionId = $this->getExtensionId();

        return Uri::base() . ($extensionId > 0
            ? 'index.php?option=com_plugins&task=plugin.edit&extension_id=' . $extensionId
            : 'index.php?option=com_plugins&view=plugins&filter[folder]=j2commerce');
    }

    /** Paymenthood sends a browser back only to an https address, or to http on localhost or 127.0.0.1. */
    private function isAcceptedReturnUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host   = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true));
    }

    /** A value of the callback's address as it was sent; '' when it is missing or is not a single value. */
    private function getConnectParameter(string $name): string
    {
        $value = Factory::getApplication()->getInput()->get($name, '', 'RAW');

        return is_string($value) ? trim($value) : '';
    }

    // -----------------------------------------------------------------------
    // Checkout: inject the small provider-icon strip next to the radio option
    // -----------------------------------------------------------------------

    public function onBeforeRender(Event $event): void
    {
        $app = Factory::getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        $input = $app->getInput();

        if ($input->getString('option') !== 'com_j2commerce') {
            return;
        }

        if ($this->needsSetup()) {
            return;
        }

        $ajaxUrl     = Uri::base() . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&action=checkoutmethods&format=raw';
        $jsAjaxUrl   = json_encode($ajaxUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $jsElement   = json_encode($this->_name);

        $loadingText = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_LOADING');
        if ($loadingText === 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_LOADING') {
            $loadingText = 'Preparing secure payment...';
        }
        $jsLoadingText = json_encode($loadingText, JSON_UNESCAPED_UNICODE);

        $script = <<<JS
(function () {
    var ajaxUrl = {$jsAjaxUrl};
    var element = {$jsElement};

    function init() {
        var inputs = document.querySelectorAll('input[name="payment_plugin"], input[name^="payment_plugin"]');
        var target = null;
        for (var i = 0; i < inputs.length; i++) {
            if ((inputs[i].value || '') === element) { target = inputs[i]; break; }
        }
        if (!target) return;

        var label = target.closest('label') || target.parentElement;
        if (!label || label.querySelector('.phh-icons')) return;

        if (!document.getElementById('phh-ico-css')) {
            var s = document.createElement('style');
            s.id = 'phh-ico-css';
            s.textContent =
                '.phh-icons{display:inline-flex;flex-wrap:wrap;align-items:center;gap:6px;margin-left:10px;vertical-align:middle}'
                + '.phh-icons img{height:20px;width:auto;max-width:48px;object-fit:contain;vertical-align:middle}'
                + '.phh-icons .phh-cc{display:inline-flex;align-items:center}'
                + '.phh-icons .phh-cc svg{height:18px;width:auto;color:#374151;vertical-align:middle}'
                + '.phh-icons .phh-sk{display:inline-block;width:30px;height:20px;border-radius:4px;position:relative;overflow:hidden;background:#e2e8f0}'
                + '.phh-icons .phh-sk::after{content:"";position:absolute;inset:0;transform:translateX(-100%);background:linear-gradient(90deg,rgba(255,255,255,0),rgba(255,255,255,.65) 50%,rgba(255,255,255,0));animation:phh-sk-sweep 1.2s infinite}'
                + '@keyframes phh-sk-sweep{100%{transform:translateX(100%)}}';
            document.head.appendChild(s);
        }

        var strip = document.createElement('span');
        strip.className = 'phh-icons';
        // Shimmer skeleton placeholders shown until the real provider icons load.
        strip.innerHTML = '<span class="phh-sk"></span><span class="phh-sk"></span><span class="phh-sk"></span>';
        label.appendChild(strip);

        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                if (!Array.isArray(methods) || !methods.length) { strip.innerHTML = ''; return; }
                var html = '';
                for (var i = 0; i < methods.length; i++) {
                    var group  = methods[i];
                    var method = group.checkoutMethod || '';
                    var items  = group.paymentCheckoutMethodItems || [];

                    if (method === 'CreditCard') {
                        html += '<span class="phh-cc"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="18" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><line x1="5" y1="15" x2="9" y2="15"/></svg></span>';
                    } else if (method === 'ProviderHostedPage') {
                        for (var j = 0; j < items.length; j++) {
                            var profile = items[j] && items[j].paymentProfile;
                            if (!profile) continue;
                            var prov = profile.paymentProvider;
                            if (!prov) continue;
                            var iconUrl = prov.iconUri1 || prov.iconUri2 || '';
                            var name = (prov.provider || '').replace(/</g,'&lt;').replace(/"/g,'&quot;');
                            if (iconUrl && (iconUrl.indexOf('https://') === 0 || iconUrl.indexOf('data:image/') === 0)) {
                                html += '<img src="' + iconUrl + '" alt="' + name + '" title="' + name + '">';
                            }
                        }
                    }
                }
                strip.innerHTML = html;
            })
            .catch(function () { strip.innerHTML = ''; });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

// "Continue to pay" button: show a spinner the moment it is clicked. The link
// navigates to the pay endpoint, which creates the hosted-payment session
// (a Paymenthood API call - a few seconds) before redirecting to Paymenthood;
// the prepayment card stays on screen during that wait, so the spinner gives
// the buyer feedback. Delegated on document because the card is injected via AJAX.
document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('#ph_pay_btn') : null;
    if (!btn || btn.classList.contains('ph-pay-busy')) { return; }
    if (btn.tagName === 'BUTTON' && btn.disabled) { return; }
    btn.classList.add('ph-pay-busy');
    btn.setAttribute('aria-busy', 'true');
    // Do not preventDefault - let the link navigate to the pay endpoint.
});

// Full-page loader while the Paymenthood payment card loads into the confirm
// step. J2Commerce sets aria-busy="true" on the confirm step's content while it
// fetches/renders (which includes our server-rendered card), then "false" when
// done. We show a brief-delayed overlay so fast steps never flicker, and hide it
// when the step finishes (the card is in the DOM by then).
(function () {
    var loadingText = {$jsLoadingText};
    var showTimer = null, safetyTimer = null;

    function overlay() {
        var o = document.getElementById('ph-loading-overlay');
        if (!o) {
            o = document.createElement('div');
            o.id = 'ph-loading-overlay';
            o.setAttribute('role', 'status');
            o.setAttribute('aria-live', 'polite');
            o.innerHTML = '<div class="ph-spin"></div><div class="ph-load-text"></div>';
            o.querySelector('.ph-load-text').textContent = loadingText;
            document.body.appendChild(o);
        }
        return o;
    }

    function show() { overlay().classList.add('is-on'); }

    function hide() {
        if (showTimer) { clearTimeout(showTimer); showTimer = null; }
        if (safetyTimer) { clearTimeout(safetyTimer); safetyTimer = null; }
        var o = document.getElementById('ph-loading-overlay');
        if (o) { o.classList.remove('is-on'); }
    }

    function onBusy(content) {
        if (content.getAttribute('aria-busy') === 'true') {
            if (showTimer) { clearTimeout(showTimer); }
            showTimer = setTimeout(show, 350);
            if (safetyTimer) { clearTimeout(safetyTimer); }
            safetyTimer = setTimeout(hide, 30000);
        } else {
            hide();
        }
    }

    function init() {
        var obs = new MutationObserver(function (muts) {
            for (var i = 0; i < muts.length; i++) {
                var t = muts[i].target;
                if (t && t.nodeType === 1 && t.classList && t.classList.contains('checkout-content')
                    && t.closest && t.closest('#confirm')) {
                    onBusy(t);
                }
            }
        });
        obs.observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['aria-busy'] });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
    window.addEventListener('pageshow', hide);
})();
JS;

        Factory::getDocument()->addStyleDeclaration(
            '#ph-loading-overlay{position:fixed;inset:0;z-index:100000;display:none;align-items:center;justify-content:center;flex-direction:column;gap:14px;background:rgba(248,250,252,.86);-webkit-backdrop-filter:blur(2px);backdrop-filter:blur(2px)}'
            . '#ph-loading-overlay.is-on{display:flex}'
            . '#ph-loading-overlay .ph-spin{width:46px;height:46px;border:4px solid rgba(99,91,255,.25);border-top-color:#1d4ed8;border-radius:50%;animation:ph-ld-spin .8s linear infinite}'
            . '#ph-loading-overlay .ph-load-text{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:14px;font-weight:600;color:#1e293b}'
            . '@keyframes ph-ld-spin{to{transform:rotate(360deg)}}'
            . '@media(prefers-color-scheme:dark){#ph-loading-overlay{background:rgba(15,23,42,.86)}#ph-loading-overlay .ph-load-text{color:#e2e8f0}}'
        );
        Factory::getDocument()->addScriptDeclaration($script);
    }

    // -----------------------------------------------------------------------
    // Helpers - credentials, order loading, hashing, status sync
    // -----------------------------------------------------------------------

    /** Return the active app_id + token based on sandbox/live mode. */
    private function getActiveCredentials(): array
    {
        $isSandbox  = (int) $this->params->get('sandbox', 1) === 1;
        $connection = $this->connection();

        return [
            'app_id' => $connection[$isSandbox ? 'sandbox_app_id' : 'live_app_id'],
            'token'  => $connection[$isSandbox ? 'sandbox_token'  : 'live_token'],
        ];
    }

    /**
     * The stored connection to a Paymenthood project, read once per request. Every value is '' when the shop is not
     * connected, and when the connection cannot be read: the plugin then takes no payments.
     *
     * @return array<string, string> Every one of ConnectionStore::FIELDS.
     */
    private function connection(): array
    {
        if ($this->projectConnection === null) {
            try {
                $this->projectConnection = $this->connectionStore()->load();
            } catch (\Throwable $e) {
                $this->log('The stored connection could not be read (' . get_class($e) . ').', Log::ERROR);
                $this->projectConnection = array_fill_keys(ConnectionStore::FIELDS, '');
            }
        }

        return $this->projectConnection;
    }

    private function connectionStore(): ConnectionStore
    {
        return new ConnectionStore($this->getDatabase());
    }

    private function needsSetup(): bool
    {
        $creds = $this->getActiveCredentials();

        return $creds['app_id'] === '' || $creds['token'] === '';
    }

    /** Build an API client for the active environment's credentials. */
    private function api(): ApiClient
    {
        $creds = $this->getActiveCredentials();

        return new ApiClient(
            self::PAYMENT_APP_API_URL,
            self::PAYMENT_API_URL,
            $creds['app_id'],
            $creds['token'],
            fn (string $message, int $priority = Log::INFO) => $this->log($message, $priority)
        );
    }

    private function loadOrder(string $orderId)
    {
        if ($orderId === '') {
            return null;
        }

        try {
            $factory = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory();
            $order   = $factory->createTable('Order', 'Administrator');
        } catch (\Throwable $e) {
            $this->log('loadOrder: could not create Order table - ' . $e->getMessage(), Log::ERROR);
            return null;
        }

        if (!$order->load(['order_id' => $orderId])) {
            return null;
        }

        return $order;
    }

    /**
     * The order named in the address of a buyer's page or action (the pay action, the result page, the cancel), when
     * the address carries the proof that it came from that order's buyer (OrderProof), as every address made here for
     * the buyer does. The proof does not depend on the session: the page works for a buyer whose session has ended, or
     * in another browser. Without it the request ends here (refuseBuyerRequest), before the order is paid for, shown or
     * changed.
     */
    private function loadBuyerOrder(string $page): object
    {
        $input   = Factory::getApplication()->getInput();
        $orderId = $input->getString('order_id', '');
        $orderId = is_string($orderId) ? $orderId : '';
        $order   = $this->loadOrder($orderId);

        if ($order === null || ($order->orderpayment_type ?? '') !== $this->_name) {
            $this->refuseBuyerRequest($page, $orderId, $order === null ? 'no such order' : 'not an order of this payment method');
        }

        $result = OrderProof::check(
            (string) $order->order_id,
            (string) ($order->token ?? ''),
            $this->siteSecret(),
            $input->getString(OrderProof::PARAM, '')
        );

        if ($result !== OrderProof::VALID) {
            // Without the site's secret or the order's token no proof is ever valid: the shop's fault, logged as an error.
            $this->refuseBuyerRequest($page, $orderId, match ($result) {
                OrderProof::NO_SITE_SECRET => 'the site has no secret, so no proof can be checked',
                OrderProof::NO_ORDER_TOKEN => 'the order has no token, so no proof can be checked',
                OrderProof::MISSING        => 'the proof is missing',
                default                    => 'the proof is wrong',
            }, in_array($result, [OrderProof::NO_SITE_SECRET, OrderProof::NO_ORDER_TOKEN], true) ? Log::ERROR : Log::WARNING);
        }

        return $order;
    }

    /**
     * The answer to a buyer's page or action without its order's proof: HTTP 403 and a neutral page, which tells
     * nothing of the order, not even whether there is one. The log line names the order and why, never the proof.
     */
    private function refuseBuyerRequest(string $page, string $orderId, string $reason, int $priority = Log::WARNING): never
    {
        $this->log('Buyer ' . $page . ' refused - ' . $reason . '. orderId=' . self::loggedOrderId($orderId), $priority);

        http_response_code(403);
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"></head>'
            . '<body style="font-family:sans-serif">'
            . '<p>' . htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_LINK'), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><a href="' . htmlspecialchars(Uri::root(), ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RETURN_TO_SHOP'), ENT_QUOTES, 'UTF-8') . '</a></p>'
            . '</body></html>';
        Factory::getApplication()->close();
        exit;
    }

    /**
     * True for an order that still waits for its payment: J2Commerce's New, or the pending status set here once a
     * payment is started, and none of the statuses set here for a payment made, failed (a refund or a dispute is that
     * too) or cancelled. A buyer's cancel changes no other order.
     */
    private function isAwaitingPayment(int $state): bool
    {
        $waiting = [self::J2COMMERCE_STATUS_NEW, (int) $this->params->get('payment_status_pending', 4)];
        $settled = [
            (int) $this->params->get('payment_status_success', 1),
            (int) $this->params->get('payment_status_failed', 3),
            (int) $this->params->get('payment_status_cancelled', 6),
        ];

        return in_array($state, $waiting, true) && !in_array($state, $settled, true);
    }

    /**
     * The address of a buyer's page, J2Commerce's checkout.confirmPayment for this payment method: the result page
     * (paction '' or display, ph_error when the payment could not be started) or the cancel. It names the order and
     * carries its proof.
     */
    private function buyerPageUrl(object $order, string $paction = '', string $phError = ''): string
    {
        return Uri::base()
            . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
            . '&orderpayment_type=' . $this->_name
            . ($paction !== '' ? '&paction=' . $paction : '')
            . '&order_id=' . urlencode((string) $order->order_id)
            . ($phError !== '' ? '&ph_error=' . $phError : '')
            . '&' . OrderProof::PARAM . '=' . $this->orderProof($order);
    }

    /** The address of the pay action for an order (the pre-payment card's button and the retry), with its proof. */
    private function payActionUrl(object $order): string
    {
        return Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=pay&order_id=' . urlencode((string) $order->order_id)
            . '&' . OrderProof::PARAM . '=' . $this->orderProof($order);
    }

    /** The order's proof for the buyer's addresses: '' without the site's secret or the order's token. */
    private function orderProof(object $order): string
    {
        return OrderProof::make((string) $order->order_id, (string) ($order->token ?? ''), $this->siteSecret());
    }

    /** Joomla's site secret (configuration.php), with which the buyer's proofs are made. */
    private function siteSecret(): string
    {
        $secret = Factory::getApplication()->get('secret', '');

        return is_string($secret) ? $secret : '';
    }

    /** The visitor's order id, for the log: its digits alone, so that no address can forge a line of the log. */
    private static function loggedOrderId(mixed $value): string
    {
        return is_string($value) ? substr((string) preg_replace('/\D+/', '', $value), 0, 32) : '';
    }

    /** A word of the visitor's address (paction, ph_error), for the log: a short [a-z_] word, for the same reason. */
    private static function loggedWord(mixed $value): string
    {
        return is_string($value) ? substr((string) preg_replace('/[^a-z_]+/', '', strtolower($value)), 0, 32) : '';
    }

    private function getExtensionId(): int
    {
        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder')  . ' = ' . $db->quote('j2commerce'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('payment_paymenthood'));

            return (int) $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function checkGeozone(int $geozoneId, $address): bool
    {
        if ($geozoneId <= 0 || $address === null) {
            return true;
        }

        try {
            $db        = $this->getDatabase();
            $countryId = (int) ($address->country_id ?? 0);
            $zoneId    = (int) ($address->zone_id ?? 0);

            $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__j2store_geozones_xref'))
                ->where($db->quoteName('geozone_id') . ' = ' . $geozoneId)
                ->where($db->quoteName('country_id') . ' = ' . $countryId)
                ->extendWhere('AND', [
                    $db->quoteName('zone_id') . ' = ' . $zoneId,
                    $db->quoteName('zone_id') . ' = 0',
                ], 'OR');

            return (int) $db->setQuery($query)->loadResult() > 0;
        } catch (\Throwable $e) {
            return true;
        }
    }

    private function checkSubtotalLimits(float $subtotal): bool
    {
        $min = (float) $this->params->get('min_subtotal', 0);
        $max = (float) $this->params->get('max_subtotal', -1);

        if ($min > 0 && $subtotal < $min) {
            return false;
        }

        if ($max >= 0 && $subtotal > $max) {
            return false;
        }

        return true;
    }

    /**
     * Apply a Paymenthood payment state to a J2Commerce order.
     * Idempotent - skips if already at the target status.
     *
     * @return string 'changed'|'skipped'|'not_found'
     */
    private function syncPaymentStatus(
        object $order,
        string $paymentState,
        int $phPaymentId,
        string $transactionId,
        string $trigger,
        bool $terminalOnly
    ): string {
        if ($terminalOnly && !in_array($paymentState, ['captured', 'failed', 'disputed', 'refunded'], true)) {
            $this->log($trigger . ' skipped - non-terminal state. paymentState=' . $paymentState);
            return 'skipped';
        }

        // Map Paymenthood states to J2Commerce's NATIVE order statuses (defaults:
        // 1=Confirmed, 3=Failed, 4=Pending). J2Commerce ships no "Refunded" or
        // "Disputed" status, so refunds and disputes both map to Failed.
        $newStatus = match ($paymentState) {
            'captured'                       => (int) $this->params->get('payment_status_success', 1),
            'failed', 'refunded', 'disputed' => (int) $this->params->get('payment_status_failed', 3),
            default                          => (int) $this->params->get('payment_status_pending', 4),
        };

        if ((int) $order->order_state_id === $newStatus) {
            $this->log($trigger . ' skipped - already at status ' . $newStatus . '. orderId=' . $order->order_id);
            return 'skipped';
        }

        $order->order_state_id = $newStatus;

        if (!$order->store()) {
            $this->log($trigger . ' save failed: ' . $order->getError(), Log::ERROR);
            return 'not_found';
        }

        $comment = Text::sprintf(
            'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT',
            $trigger,
            $paymentState,
            $transactionId !== '' ? $transactionId : (string) $phPaymentId
        );

        OrderHistoryHelper::add(
            orderId: (string) $order->order_id,
            comment: $comment,
            orderStateId: $newStatus,
        );

        $this->log($trigger . ' completed. orderId=' . $order->order_id . ' state=' . $paymentState . ' newStatus=' . $newStatus);

        return 'changed';
    }

    private function isLocalhostUrl(string $url): bool
    {
        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));

        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($host);
            return ($long & 0xFF000000) === 0x0A000000
                || ($long & 0xFFF00000) === 0xAC100000
                || ($long & 0xFFFF0000) === 0xC0A80000
                || ($long & 0xFF000000) === 0x7F000000;
        }

        return false;
    }

    private function jsRedirect(string $url, string $message = '', string $type = 'message'): never
    {
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $jsUrl   = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $msgHtml = '';
        if ($message !== '') {
            $colour  = $type === 'error' ? '#f8d7da' : '#d1e7dd';
            $msgHtml = '<p style="font-family:sans-serif;padding:8px 12px;background:' . $colour . ';border-radius:4px">'
                . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        }

        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $safeUrl . '">'
            . '</head><body>' . $msgHtml
            . '<script>window.location.replace(' . $jsUrl . ');</script>'
            . '</body></html>';
        exit;
    }

    private function log(string $message, int $priority = Log::INFO): void
    {
        static $registered = false;

        if (!$registered) {
            Log::addLogger(
                ['text_file' => 'plg_j2commerce_payment_paymenthood.php'],
                Log::ALL,
                ['plg_j2commerce_payment_paymenthood']
            );
            $registered = true;
        }

        Log::add($message, $priority, 'plg_j2commerce_payment_paymenthood');
    }

    // -----------------------------------------------------------------------
    // Layout helpers
    // -----------------------------------------------------------------------

    private function renderLayout(string $layout, ?\stdClass $vars = null): string
    {
        return $this->resolvePluginLayout($layout, ['vars' => $vars]);
    }

    private function renderServiceUnavailable(): string
    {
        $vars                 = new \stdClass();
        $vars->service_card   = $this->buildServiceUnavailableCard();

        return $this->renderLayout('postpayment', $vars);
    }

    // -----------------------------------------------------------------------
    // Payment-card HTML builders (ported from PhocaCart)
    // -----------------------------------------------------------------------

    private function buildPaymentMethodSelectionForm(
        array $methods,
        ?string $payUrl,
        float $amount = 0,
        string $currency = '',
        string $orderId = ''
    ): string {
        $uriBase    = Uri::base();
        $serverHost = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl($uriBase)
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        $creditCardSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><line x1="5" y1="15" x2="9" y2="15"/></svg>';

        $cards = '';
        foreach ($methods as $group) {
            $checkoutMethod = (string) ($group['checkoutMethod'] ?? '');
            $items          = $group['paymentCheckoutMethodItems'] ?? [];

            if ($checkoutMethod === 'CreditCard') {
                $cards .= '<div class="ph-method-tile"><span class="ph-icon ph-icon-card">' . $creditCardSvg . '</span></div>';
            } elseif ($checkoutMethod === 'ProviderHostedPage') {
                foreach ($items as $item) {
                    $profile = $item['paymentProfile'] ?? null;
                    if (!is_array($profile)) {
                        continue;
                    }
                    $iconUri1 = (string) ($profile['paymentProvider']['iconUri1'] ?? '');
                    $iconUri2 = (string) ($profile['paymentProvider']['iconUri2'] ?? '');
                    $provider = (string) ($profile['paymentProvider']['provider'] ?? '');
                    $safeProvider = htmlspecialchars($provider !== '' ? $provider : 'Payment Provider', ENT_QUOTES, 'UTF-8');

                    if ($iconUri1 !== '' && !str_starts_with($iconUri1, 'https://') && !str_starts_with($iconUri1, 'data:image/')) {
                        $iconUri1 = '';
                    }
                    if ($iconUri2 !== '' && !str_starts_with($iconUri2, 'https://') && !str_starts_with($iconUri2, 'data:image/')) {
                        $iconUri2 = '';
                    }
                    if ($iconUri1 === '' && $iconUri2 === '') {
                        continue;
                    }

                    if ($iconUri1 !== '') {
                        $iconHtml = '<img src="' . htmlspecialchars($iconUri1, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeProvider . '" class="ph-provider-logo">';
                    } else {
                        $iconHtml = '<span class="ph-dark-pill"><img src="' . htmlspecialchars($iconUri2, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeProvider . '" class="ph-provider-logo"></span>';
                    }

                    $cards .= '<div class="ph-method-tile"><span class="ph-icon">' . $iconHtml . '</span></div>';
                }
            }
        }

        $continueText = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONTINUE_TO_PAY');
        $redirectText = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_REDIRECT_TO_PAYMENTHOOD');

        $logoPng = dirname(__DIR__, 2) . '/images/logos/paymenthood-logo-dark.png';
        $logoUrl = is_file($logoPng)
            ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPng))
            : htmlspecialchars(AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-dark.png'), ENT_QUOTES, 'UTF-8');

        $css = '<style>'
            . '#ph-wrap{max-width:460px;margin:32px auto;padding:0 16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
            . '#ph-card{background:#fff;border-radius:24px;border:1.5px solid rgba(99,91,255,.18);box-shadow:0 0 0 4px rgba(99,91,255,.06),0 8px 40px rgba(15,23,42,.13),0 2px 8px rgba(99,91,255,.08);overflow:hidden}'
            . '#ph-card-header{display:flex;align-items:center;justify-content:space-between;padding:20px 24px;background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)}'
            . '#ph-card-header .ph-brand{display:flex;align-items:center}'
            . '#ph-card-header .ph-brand-logo{display:block!important;flex:0 0 auto;height:56px!important;min-height:56px!important;max-height:56px!important;width:auto!important;max-width:none!important}'
            . '.ph-order-ref{display:flex;align-items:center;justify-content:center;gap:8px;text-align:center;margin-bottom:14px;font-size:12px;font-weight:600;color:#64748b;letter-spacing:.03em}'
            . '.ph-order-ref span{display:inline-flex;align-items:center;gap:5px;padding:4px 12px;border-radius:8px;background:#f1f5f9;border:1px solid #e2e8f0;color:#475569;font-weight:700;font-size:12px}'
            . '.ph-order-ref svg{width:12px;height:12px;flex-shrink:0;color:#94a3b8}'
            . '#ph-card-body{padding:24px}'
            . '.ph-methods{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:24px}'
            . '.ph-method-tile{display:inline-flex;align-items:center;justify-content:center;width:100%;height:68px;padding:8px;border:1.5px solid #e2e8f0;border-radius:14px;background:#f8fafc}'
            . '.ph-method-tile .ph-icon{display:flex;align-items:center;justify-content:center;width:100%;height:100%}'
            . '.ph-icon-card svg{width:40px;height:40px;color:#334155}'
            . '.ph-provider-logo{display:block;max-height:40px;max-width:64px;width:auto;object-fit:contain}'
            . '.ph-dark-pill{display:inline-flex;align-items:center;justify-content:center;width:56px;height:40px;border-radius:8px;background:#1e293b;padding:5px}'
            . '.ph-dark-pill .ph-provider-logo{max-height:30px;max-width:46px}'
            . '.ph-divider{height:1px;background:#f1f5f9;margin:0 0 20px}'
            . '.ph-redirect-msg{display:flex;align-items:flex-start;gap:10px;margin-bottom:20px;padding:12px 14px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}'
            . '.ph-redirect-msg svg{flex-shrink:0;width:15px;height:15px;margin-top:2px;color:#64748b}'
            . '.ph-redirect-msg span{font-size:13px;line-height:1.55;color:#64748b}'
            . '#ph_pay_btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:14px;border:0;border-radius:14px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:15px;font-weight:700;cursor:pointer;letter-spacing:-.01em;transition:opacity .15s,transform .1s;text-decoration:none;box-sizing:border-box}'
            . '#ph_pay_btn:hover{opacity:.92;transform:translateY(-1px)}'
            . '#ph_pay_btn:active{transform:translateY(0)}'
            . '#ph_pay_btn svg{width:16px;height:16px}'
            . '#ph_pay_btn.ph-pay-busy{pointer-events:none;opacity:.92}'
            . '#ph_pay_btn.ph-pay-busy svg{display:none}'
            . '#ph_pay_btn.ph-pay-busy::before{content:"";display:inline-block;width:16px;height:16px;border:2px solid rgba(255,255,255,.45);border-top-color:#fff;border-radius:50%;animation:ph-pay-spin .7s linear infinite;vertical-align:middle}'
            . '@keyframes ph-pay-spin{to{transform:rotate(360deg)}}'
            . '.ph-sandbox-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.ph-sandbox-badge svg{width:12px;height:12px;flex-shrink:0}'
            . '@media(max-width:380px){.ph-methods{grid-template-columns:repeat(2,1fr)}.ph-provider-logo{max-height:34px;max-width:54px}}'
            . '</style>';

        $localhostBanner = '';
        if ($isLocalhost) {
            $localhostBanner = '<style>'
                . '#ph-localhost-warn{display:flex;gap:12px;max-width:460px;margin:0 auto 18px;padding:14px 16px;border-radius:14px;background:#fffbeb;border:1.5px solid #f59e0b;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;box-sizing:border-box}'
                . '#ph-localhost-warn p{margin:4px 0 10px;font-size:13px;line-height:1.55;color:#78350f}'
                . '#ph-localhost-warn strong{color:#92400e}'
                . '#ph-localhost-warn a{font-size:13px;font-weight:600;color:#b45309;text-decoration:underline}'
                . '#ph-localhost-warn-title{font-size:13px;font-weight:700;color:#92400e;margin:0}'
                . '</style>'
                . '<div id="ph-localhost-warn">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;width:20px;height:20px;color:#b45309;margin-top:1px"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>'
                . '<div>'
                . '<p id="ph-localhost-warn-title">Webhook delivery unavailable</p>'
                . '<p>Your store is running on a <strong>localhost / private network URL</strong>. Payment webhooks cannot reach this address from outside your machine. Use a public domain or a tunnel (Cloudflare Tunnel, ngrok) before accepting live payments.</p>'
                . '<a href="https://github.com/paymenthood/paymenthood-docs/blob/main/CLOUDFLARE-TUNNEL-INSTRUCTIONS.md" target="_blank" rel="noopener noreferrer">Learn how to set up a Cloudflare Tunnel &rarr;</a>'
                . '</div>'
                . '</div>';
        }

        $amountLabel  = $amount > 0 ? ' - ' . htmlspecialchars(number_format($amount, 2) . ' ' . $currency, ENT_QUOTES, 'UTF-8') : '';
        $safeContinue = htmlspecialchars($continueText, ENT_QUOTES, 'UTF-8') . $amountLabel;
        $safeRedirect = htmlspecialchars($redirectText, ENT_QUOTES, 'UTF-8');
        $arrowSvg     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>';

        $isSandbox    = (int) $this->params->get('sandbox', 1) === 1;
        $sandboxBadge = $isSandbox
            ? '<span class="ph-sandbox-badge"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/><path d="M12 17h.01"/></svg>Sandbox</span>'
            : '';

        if (empty($methods) || $cards === '') {
            return $css . $localhostBanner
                . '<div id="ph-wrap"><div id="ph-card"><div id="ph-card-header"><div class="ph-brand">'
                . '<img src="' . $logoUrl . '" alt="Paymenthood" class="ph-brand-logo">'
                . '</div></div><div id="ph-card-body"><div class="ph-redirect-msg" style="margin-bottom:0">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
                . '<span>' . htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE'), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div></div></div></div>';
        }

        if ($payUrl !== null && $payUrl !== '') {
            $safeHref = htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8');
            $payBtn   = '<a href="' . $safeHref . '" id="ph_pay_btn">' . $arrowSvg . $safeContinue . '</a>';
        } else {
            $payBtn = '<button type="button" id="ph_pay_btn" disabled>' . $arrowSvg . $safeContinue . '</button>';
        }

        $orderRefHtml = $orderId !== ''
            ? '<div class="ph-order-ref">' . $sandboxBadge . '<span>'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>'
                . 'Order ' . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8')
                . '</span></div>'
            : '';

        return $css . $localhostBanner
            . '<div id="ph-wrap"><div id="ph-card">'
            . '<div id="ph-card-header"><div class="ph-brand"><img src="' . $logoUrl . '" alt="Paymenthood" class="ph-brand-logo"></div></div>'
            . '<div id="ph-card-body">'
            . '<div class="ph-methods">' . $cards . '</div>'
            . '<div class="ph-divider"></div>'
            . '<div class="ph-redirect-msg">'
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
            . '<span>' . $safeRedirect . '</span></div>'
            . $orderRefHtml
            . $payBtn
            . '</div></div></div>';
    }

    private function buildConfirmationCard(
        string $orderId,
        string $amount,
        string $currency,
        string $date,
        string $paymentState = 'pending',
        string $redirectUrl = ''
    ): string {
        $currencySymbol = match ($currency) {
            'EUR' => '&euro;',
            'GBP' => '&pound;',
            'JPY' => '&yen;',
            default => '$',
        };

        $isConfirmed = ($paymentState === 'captured');
        $isFailed    = in_array($paymentState, ['failed', 'disputed'], true);

        if ($isConfirmed) {
            $headerTitle = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_SUCCESS_TITLE');
            $headerSub   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_SUCCESS_SUB');
            $headerIcon  = '<polyline points="20 6 9 17 4 12"/>';
            $badgeBg     = 'background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)';
            $badgeText   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_CONFIRMED');
            $dotColor    = '#34d399';
        } elseif ($isFailed) {
            $headerTitle = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_FAILED_TITLE');
            $headerSub   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_FAILED_SUB');
            $headerIcon  = '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>';
            $badgeBg     = 'background:#dc2626';
            $badgeText   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_FAILED');
            $dotColor    = '#fca5a5';
        } else {
            $headerTitle = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_PENDING_TITLE');
            $headerSub   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_PENDING_SUB');
            $headerIcon  = '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>';
            $badgeBg     = 'background:#f59e0b';
            $badgeText   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RESULT_PENDING');
            $dotColor    = '#fde68a';
        }

        $continueBtn = '';
        if (!$isConfirmed && $redirectUrl !== '') {
            $continueBtn = '<a href="' . htmlspecialchars($redirectUrl, ENT_QUOTES, 'UTF-8') . '" class="phrc-continue">'
                . Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONTINUE_PAYMENT') . ' &rarr;</a>';
        }

        $isSandbox   = (int) $this->params->get('sandbox', 1) === 1;
        $sandboxHtml = $isSandbox
            ? '<div class="phrc-sandbox"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/><path d="M12 17h.01"/></svg>Sandbox</div>'
            : '';

        $orderIdSafe = htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8');
        $dateSafe    = htmlspecialchars($date, ENT_QUOTES, 'UTF-8');
        $amountSafe  = htmlspecialchars($amount, ENT_QUOTES, 'UTF-8');
        $currencySafe = htmlspecialchars($currency, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<style>
.phrc{max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:24px;border:1.5px solid #e2e8f0;overflow:hidden;text-align:center}
.phrc-top{padding:40px 32px 28px;background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)}
.phrc-check{width:64px;height:64px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px}
.phrc-check svg{width:32px;height:32px;stroke:#fff;fill:none}
.phrc-h{font-size:22px;font-weight:700;color:#fff;margin:0;letter-spacing:-.3px}
.phrc-sub{font-size:15px;color:rgba(255,255,255,.7);margin:8px 0 0;font-weight:400}
.phrc-body{padding:32px 32px 28px}
.phrc-amt{font-size:38px;font-weight:800;color:#111827;margin:0 0 4px;letter-spacing:-.5px}
.phrc-cur{font-size:13px;color:#6b7280;text-transform:uppercase;letter-spacing:1px;font-weight:600;margin-bottom:24px}
.phrc-rows{border-top:1px solid #f1f5f9;padding-top:20px}
.phrc-row{display:flex;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid #f8fafc}
.phrc-row:last-child{border-bottom:none}
.phrc-lbl{font-size:14px;color:#94a3b8;font-weight:500}
.phrc-val{font-size:15px;color:#1e293b;font-weight:600}
.phrc-badge{display:inline-flex;align-items:center;gap:6px;margin-top:20px;{$badgeBg};color:#fff;font-size:14px;font-weight:600;padding:10px 20px;border-radius:20px}
.phrc-dot{width:8px;height:8px;background:{$dotColor};border-radius:50%;animation:phrc-p 2s infinite}
@keyframes phrc-p{0%,100%{opacity:1}50%{opacity:.3}}
.phrc-continue{display:inline-flex;align-items:center;justify-content:center;margin-top:20px;padding:14px 28px;border-radius:14px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:15px;font-weight:700;text-decoration:none}
.phrc-sandbox{display:inline-flex;align-items:center;gap:4px;margin-top:12px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
.phrc-sandbox svg{width:12px;height:12px;flex-shrink:0}
</style>
<div class="phrc">
  <div class="phrc-top">
    <div class="phrc-check"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">{$headerIcon}</svg></div>
    <h3 class="phrc-h">{$headerTitle}</h3>
    <p class="phrc-sub">{$headerSub}</p>
  </div>
  <div class="phrc-body">
    <p class="phrc-amt">{$currencySymbol}{$amountSafe}</p>
    <p class="phrc-cur">{$currencySafe}</p>
    <div class="phrc-rows">
      <div class="phrc-row"><span class="phrc-lbl">Order</span><span class="phrc-val">{$sandboxHtml} {$orderIdSafe}</span></div>
      <div class="phrc-row"><span class="phrc-lbl">Date</span><span class="phrc-val">{$dateSafe}</span></div>
      <div class="phrc-row"><span class="phrc-lbl">Payment Method</span><span class="phrc-val">Paymenthood</span></div>
    </div>
    <div class="phrc-badge"><span class="phrc-dot"></span>{$badgeText}</div>
    {$continueBtn}
  </div>
</div>
HTML;
    }

    private function buildServiceUnavailableCard(): string
    {
        $title = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_TITLE');
        $sub   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_SUB');
        $msg   = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_MESSAGE');
        $hint  = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_HINT');

        return <<<HTML
<style>
.phrc-unavail{max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:24px;border:1.5px solid #e2e8f0;overflow:hidden;text-align:center}
.phrc-unavail-top{padding:40px 32px 28px;background:linear-gradient(135deg,#7f1d1d 0%,#991b1b 100%)}
.phrc-unavail-icon{width:64px;height:64px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px}
.phrc-unavail-icon svg{width:32px;height:32px;stroke:#fff;fill:none}
.phrc-unavail h3{font-size:22px;font-weight:700;color:#fff;margin:0;letter-spacing:-.3px}
.phrc-unavail .phrc-unavail-sub{font-size:15px;color:rgba(255,255,255,.7);margin:8px 0 0;font-weight:400}
.phrc-unavail-body{padding:32px 32px 28px}
.phrc-unavail-msg{font-size:16px;color:#1e293b;font-weight:500;line-height:1.6;margin:0 0 16px}
.phrc-unavail-hint{font-size:14px;color:#64748b;margin:0}
</style>
<div class="phrc-unavail">
  <div class="phrc-unavail-top">
    <div class="phrc-unavail-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg></div>
    <h3>{$title}</h3>
    <p class="phrc-unavail-sub">{$sub}</p>
  </div>
  <div class="phrc-unavail-body">
    <p class="phrc-unavail-msg">{$msg}</p>
    <p class="phrc-unavail-hint">{$hint}</p>
  </div>
</div>
HTML;
    }

    /**
     * Friendly error card shown in the checkout area when the hosted-payment
     * session could not be created (e.g. the API returned an error). No charge
     * has been made, so we reassure the buyer and offer a one-click retry.
     */
    private function buildPaymentErrorCard(string $retryUrl): string
    {
        $title    = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_ERROR_TITLE');
        $sub      = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_ERROR_SUB');
        $msg      = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_ERROR_MESSAGE');
        $retryTxt = htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_ERROR_RETRY'), ENT_QUOTES, 'UTF-8');

        $retryBtn = $retryUrl !== ''
            ? '<a href="' . htmlspecialchars($retryUrl, ENT_QUOTES, 'UTF-8') . '" class="phrc-err-retry">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>'
                . $retryTxt . '</a>'
            : '';

        return <<<HTML
<style>
.phrc-err{max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:24px;border:1.5px solid #e2e8f0;overflow:hidden;text-align:center}
.phrc-err-top{padding:40px 32px 28px;background:linear-gradient(135deg,#7f1d1d 0%,#b91c1c 100%)}
.phrc-err-icon{width:64px;height:64px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px}
.phrc-err-icon svg{width:32px;height:32px;stroke:#fff;fill:none}
.phrc-err h3{font-size:22px;font-weight:700;color:#fff;margin:0;letter-spacing:-.3px}
.phrc-err-sub{font-size:15px;color:rgba(255,255,255,.78);margin:8px 0 0;font-weight:400}
.phrc-err-body{padding:32px 32px 28px}
.phrc-err-msg{font-size:16px;color:#1e293b;font-weight:500;line-height:1.6;margin:0 0 22px}
.phrc-err-retry{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:14px 28px;border-radius:14px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:15px;font-weight:700;text-decoration:none;transition:opacity .15s}
.phrc-err-retry svg{width:16px;height:16px}
.phrc-err-retry:hover{opacity:.92}
</style>
<div class="phrc-err">
  <div class="phrc-err-top">
    <div class="phrc-err-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
    <h3>{$title}</h3>
    <p class="phrc-err-sub">{$sub}</p>
  </div>
  <div class="phrc-err-body">
    <p class="phrc-err-msg">{$msg}</p>
    {$retryBtn}
  </div>
</div>
HTML;
    }
}
