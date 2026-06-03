<?php
/**
 * Paymenthood Payment Plugin for J2Commerce 6.x.
 *
 * Joomla 4 / 5 / 6 — namespace: J2Commerce\Plugin\J2Commerce\PaymentPaymenthood
 *               class: Paymenthood (\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood)
 *
 * Plugin group : j2commerce
 * Element      : payment_paymenthood
 *
 * J2Commerce events handled
 * -------------------------
 * onJ2CommerceAcceptSubscriptionPayment  – returns false (no subscriptions)
 * onJ2CommerceCalculateFees              – no-op
 * onJ2CommerceGetPaymentOptions          – geozone + subtotal gate
 * onJ2CommerceGetPaymentPlugins          – advertise this plugin in the picker
 * onJ2CommercePrePayment                 – render the Paymenthood payment card
 * onJ2CommercePostPayment                – dispatch on paction (display/process/cancel/callback)
 * onJ2CommerceProcessWebhook             – server-to-server IPN handler
 * onAjaxPaymenthood                      – OAuth callback / checkout-methods JSON / pay-now redirect
 * onBeforeRender                         – inject the small provider-icon strip on the checkout page
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension;

\defined('_JEXEC') or die;


use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Base;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Payment;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\PluginLayoutTrait;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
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

    /** Single source of truth for Paymenthood service URLs — also referenced by Field classes. */
    public const PANEL_URL           = 'https://console.paymenthood.com';
    public const PAYMENT_APP_API_URL = 'https://appapi.paymenthood.com';
    public const PAYMENT_API_URL     = 'https://api.paymenthood.com';

    private ?Payment $payment = null;

    private ?Base $base = null;

    private DispatcherInterface $pluginDispatcher;

    private array $pluginConfig;

    public function __construct(
        DispatcherInterface $dispatcher,
        array $config,
        private Language $language,
        DatabaseInterface $db
    ) {
        parent::__construct($dispatcher, $config);

        $this->pluginDispatcher = $dispatcher;
        $this->pluginConfig     = $config;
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
        $result   = $event->getArgument('result', []);
        $result[] = [
            'element' => $this->_name,
            'name'    => Text::_($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD')),
            'image'   => $this->params->get('display_image', ''),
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

        $currency = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));

        if ($amount <= 0) {
            $amount = (float) ($order->order_total ?? 0);
        }

        $creds            = $this->getActiveCredentials();
        $checkoutMethods  = $this->fetchCheckoutMethods($creds['app_id'], $creds['token']);

        $payUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=pay&order_id=' . urlencode($orderId);

        $hash = $this->getPayment()->generateHash($order);

        $vars       = new \stdClass();
        $vars->html = $this->buildPaymentMethodSelectionForm(
            $checkoutMethods,
            $payUrl . '&hash=' . urlencode($hash),
            $amount,
            $currency,
            $orderId
        );

        return $this->renderLayout('prepayment', $vars);
    }

    private function postPayment(object $data): string
    {
        $app     = Factory::getApplication();
        $paction = $app->getInput()->getString('paction');

        return match ($paction) {
            'display'  => $this->postPaymentDisplay(),
            'callback' => $this->postPaymentCallback(),
            'cancel'   => $this->postPaymentCancel(),
            'process'  => $this->postPaymentDisplay(),
            default    => $this->postPaymentError(),
        };
    }

    private function postPaymentDisplay(): string
    {
        $app     = Factory::getApplication();
        $input   = $app->getInput();
        $orderId = (string) $input->getString('order_id', '');
        $phError = (string) $input->getString('ph_error', '');

        if ($phError === 'inactive') {
            return $this->renderServiceUnavailable();
        }

        $order = $this->loadOrder($orderId);

        if ($order === null) {
            $vars          = new \stdClass();
            $vars->message = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_NOT_FOUND');

            return $this->renderLayout('message', $vars);
        }

        $creds         = $this->getActiveCredentials();
        $paymentState  = 'pending';
        $redirectUrl   = '';
        $phPaymentId   = 0;
        $transactionId = '';

        $verifyUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($creds['app_id']) . '/payments/referenceId:' . urlencode($orderId);

        try {
            $response = HttpFactory::getHttp()->get(
                $verifyUrl,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $creds['token']],
                15
            );

            if ($response->code === 200) {
                $apiData = json_decode((string) $response->body, true);

                if (is_array($apiData)) {
                    $paymentState  = strtolower((string) ($apiData['paymentState'] ?? 'pending'));
                    $redirectUrl   = (string) ($apiData['redirectUrl'] ?? '');
                    $phPaymentId   = (int) ($apiData['paymentId'] ?? 0);
                    $transactionId = (string) ($apiData['transactionId'] ?? '');
                }
            }

            $this->log('Result page: API state=' . $paymentState . ' orderId=' . $orderId . ' phPaymentId=' . $phPaymentId);
        } catch (\RuntimeException $e) {
            $this->log('Result page: API call failed — ' . $e->getMessage(), Log::WARNING);
        }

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
            $redirectUrl,
            $phPaymentId
        );
        $vars->onafterpayment_text = (string) $this->params->get('onafterpayment', '');

        return $this->renderLayout('postpayment', $vars);
    }

    private function postPaymentCallback(): string
    {
        // J2Commerce calls this on the return URL when paction=callback.
        // Mirror display behaviour but keep a separate log entry for traceability.
        $this->log('Return callback hit (paction=callback) — delegating to display handler.');

        return $this->postPaymentDisplay();
    }

    private function postPaymentCancel(): string
    {
        $vars          = new \stdClass();
        $vars->message = Text::_($this->params->get(
            'oncancelpayment',
            'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CANCELLED_BY_BUYER'
        ));

        $app     = Factory::getApplication();
        $orderId = (string) $app->getInput()->getString('order_id', '');

        if ($orderId !== '') {
            $order = $this->loadOrder($orderId);
            if ($order !== null) {
                $cancelStatus = (int) $this->params->get('payment_status_cancelled', 9);
                if ((int) $order->order_state_id !== $cancelStatus) {
                    $order->order_state_id = $cancelStatus;
                    $order->store();
                    OrderHistoryHelper::add(
                        orderId: (string) $order->order_id,
                        comment: Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_HISTORY_CANCELLED'),
                        orderStateId: $cancelStatus,
                    );
                }
            }
        }

        return $this->renderLayout('message', $vars);
    }

    private function postPaymentError(): string
    {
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
        try {
        $this->log('Webhook received.');

        $isSandbox     = (int) $this->params->get('sandbox', 1) === 1;
        $webhookSecret = $isSandbox
            ? (string) $this->params->get('sandbox_webhook_secret', '')
            : (string) $this->params->get('live_webhook_secret', '');

        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers    = getallheaders() ?: [];
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        $receivedToken = stripos($authHeader, 'Bearer ') === 0 ? substr($authHeader, 7) : '';

        if ($webhookSecret === '' || !hash_equals($webhookSecret, $receivedToken)) {
            http_response_code(401);
            $this->log('Webhook rejected — invalid token.', Log::WARNING);
            exit;
        }

        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
            http_response_code(400);
            $this->log('Webhook rejected — empty body.', Log::WARNING);
            exit;
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            http_response_code(400);
            $this->log('Webhook rejected — invalid JSON.', Log::WARNING);
            exit;
        }

        $payload       = isset($data['payment']) && is_array($data['payment']) ? $data['payment'] : $data;
        $orderId       = (string) ($payload['referenceId'] ?? $payload['order_id'] ?? '');
        $phPaymentId   = (int) ($payload['paymentId'] ?? 0);
        $transactionId = (string) ($payload['transactionId'] ?? $payload['id'] ?? '');

        if ($orderId === '') {
            http_response_code(400);
            $this->log('Webhook rejected — orderId missing. phPaymentId=' . $phPaymentId, Log::WARNING);
            exit;
        }

        // Verify by calling the API directly — never trust the webhook body for state.
        $creds = $this->getActiveCredentials();

        $verifyUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($creds['app_id']) . '/payments/referenceId:' . urlencode($orderId);

        $paymentState = '';

        try {
            $apiResponse = HttpFactory::getHttp()->get(
                $verifyUrl,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $creds['token']],
                30
            );

            if ($apiResponse->code !== 200) {
                http_response_code(502);
                $this->log('Webhook rejected — verify API HTTP=' . $apiResponse->code . ' orderId=' . $orderId, Log::ERROR);
                exit;
            }

            $apiData = json_decode((string) $apiResponse->body, true);

            if (!is_array($apiData)) {
                http_response_code(502);
                $this->log('Webhook rejected — verify API invalid JSON. orderId=' . $orderId, Log::ERROR);
                exit;
            }

            $paymentState  = strtolower((string) ($apiData['paymentState'] ?? ''));
            $transactionId = (string) ($apiData['transactionId'] ?? $transactionId);
        } catch (\RuntimeException $e) {
            http_response_code(502);
            $this->log('Webhook rejected — verify exception: ' . $e->getMessage(), Log::ERROR);
            exit;
        }

        $order = $this->loadOrder($orderId);
        if ($order === null) {
            http_response_code(404);
            $this->log('Webhook: order not found. orderId=' . $orderId, Log::WARNING);
            exit;
        }

        $result = $this->syncPaymentStatus($order, $paymentState, $phPaymentId, $transactionId, 'Webhook process', false);

        http_response_code(200);
        echo json_encode([
            'received' => true,
            'order_id' => $orderId,
            'result'   => $result,
        ]);
        exit;
        } catch (\Throwable $e) {
            http_response_code(500);
            $this->log('Webhook unhandled exception: ' . $e->getMessage(), Log::ERROR);
            exit;
        }
    }

    // -----------------------------------------------------------------------
    // com_ajax handler (OAuth callback / checkout-methods JSON / pay redirect)
    // -----------------------------------------------------------------------

    public function onAjaxPaymenthood(Event $event): void
    {
        $app    = Factory::getApplication();
        $input  = $app->getInput();
        $action = $input->getString('action', '');

        $this->log('AJAX endpoint hit. action=' . $action . ' uri=' . Uri::getInstance()->toString());

        switch ($action) {
            case 'checkoutmethods':
                $this->handleAjaxCheckoutMethods();
                break;

            case 'pay':
                $this->handleAjaxPay();
                break;

            case 'webhook':
                $this->handleWebhook();
                break;

            default:
                // OAuth activation return — must validate CSRF
                if (!Session::checkToken('get')) {
                    $this->log('Activation: CSRF token mismatch.', Log::WARNING);
                    $this->jsRedirect(
                        Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=j2commerce',
                        Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ACTIVATION_CSRF_ERROR'),
                        'error'
                    );
                }

                $licenseId         = $input->getString('licenseId', '');
                $authorizationCode = $input->getString('authorizationCode', '');

                if ($licenseId === '' || $authorizationCode === '') {
                    $this->log('Activation: missing licenseId or authorizationCode.', Log::ERROR);
                    $this->jsRedirect(
                        Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=j2commerce',
                        Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ACTIVATION_MISSING_CODE'),
                        'error'
                    );
                }

                // The actual activation work happens in SetupbuttonField::getInput() —
                // redirect the admin back to the plugin edit page so it can run there
                // (it reads licenseId / authorizationCode from the URL).
                $extensionId = $this->getExtensionId();
                $this->jsRedirect(
                    Uri::base()
                    . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $extensionId
                    . '&licenseId=' . urlencode($licenseId)
                    . '&authorizationCode=' . urlencode($authorizationCode)
                );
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

        $creds   = $this->getActiveCredentials();
        $methods = $this->fetchCheckoutMethods($creds['app_id'], $creds['token']);

        echo json_encode($methods);
        $app->close();
    }

    private function handleAjaxPay(): void
    {
        $app     = Factory::getApplication();
        $input   = $app->getInput();
        $orderId = (string) $input->getString('order_id', '');

        $cancelUrl = Uri::base()
            . 'index.php?option=com_j2commerce&view=checkout&task=confirmPayment'
            . '&orderpayment_type=' . $this->_name
            . '&paction=cancel&order_id=' . urlencode($orderId);

        if ($orderId === '') {
            $this->jsRedirect($cancelUrl, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST'), 'error');
        }

        if ($this->needsSetup()) {
            $this->jsRedirect($cancelUrl, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_NOT_CONFIGURED'), 'error');
        }

        $order = $this->loadOrder($orderId);
        if ($order === null) {
            $this->jsRedirect($cancelUrl, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_NOT_FOUND'), 'error');
        }

        if ($order->orderpayment_type !== $this->_name || !$this->getPayment()->validateHash($order)) {
            $this->jsRedirect($cancelUrl, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST'), 'error');
        }

        $creds      = $this->getActiveCredentials();
        $amount     = (float) ($order->order_total ?? 0);
        $currency   = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));

        $returnUrl  = Uri::base()
            . 'index.php?option=com_j2commerce&view=checkout&task=confirmPayment'
            . '&orderpayment_type=' . $this->_name
            . '&paction=display&order_id=' . urlencode($orderId);

        $webhookUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook'
            . '&order_id=' . urlencode($orderId);

        $redirectUrl = $this->createHostedPayment(
            $creds['app_id'],
            $creds['token'],
            $order,
            $amount,
            $currency,
            $returnUrl,
            $webhookUrl
        );

        if ($redirectUrl === 'APP_INACTIVE') {
            $this->jsRedirect(
                Uri::base()
                . 'index.php?option=com_j2commerce&view=checkout&task=confirmPayment'
                . '&orderpayment_type=' . $this->_name
                . '&paction=display&order_id=' . urlencode($orderId)
                . '&ph_error=inactive'
            );
        }

        if ($redirectUrl === 'ALREADY_PAID') {
            $this->jsRedirect(
                Uri::base()
                . 'index.php?option=com_j2commerce&view=checkout&task=confirmPayment'
                . '&orderpayment_type=' . $this->_name
                . '&paction=display&order_id=' . urlencode($orderId)
            );
        }

        if ($redirectUrl === null || $redirectUrl === '') {
            $this->jsRedirect($cancelUrl, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PAYMENT_CREATE_FAILED'), 'error');
        }

        $this->jsRedirect($redirectUrl);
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
                + '@keyframes phh-shimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}'
                + '.phh-skel{display:inline-block;width:38px;height:20px;border-radius:4px;background:linear-gradient(90deg,#e2e8f0 0%,#f1f5f9 50%,#e2e8f0 100%);background-size:200% 100%;animation:phh-shimmer 1.2s ease-in-out infinite}';
            document.head.appendChild(s);
        }

        var strip = document.createElement('span');
        strip.className = 'phh-icons';
        strip.innerHTML = '<span class="phh-skel"></span><span class="phh-skel"></span><span class="phh-skel"></span>';
        label.appendChild(strip);

        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                strip.innerHTML = '';
                if (!Array.isArray(methods) || !methods.length) { return; }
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
JS;

        Factory::getDocument()->addScriptDeclaration($script);
    }

    // -----------------------------------------------------------------------
    // Helpers — credentials, order loading, hashing, status sync
    // -----------------------------------------------------------------------

    /** Return the active app_id + token based on sandbox/live mode. */
    private function getActiveCredentials(): array
    {
        $isSandbox = (int) $this->params->get('sandbox', 1) === 1;

        return [
            'app_id' => (string) $this->params->get($isSandbox ? 'sandbox_app_id' : 'live_app_id', ''),
            'token'  => (string) $this->params->get($isSandbox ? 'sandbox_token'  : 'live_token',  ''),
        ];
    }

    private function needsSetup(): bool
    {
        $creds = $this->getActiveCredentials();

        return $creds['app_id'] === '' || $creds['token'] === '';
    }

    private function getPayment(): Payment
    {
        if ($this->payment === null) {
            $this->payment           = new Payment($this->pluginDispatcher, $this->pluginConfig);
            $this->payment->_element = $this->_name;
        }

        return $this->payment;
    }

    private function getBase(): Base
    {
        if ($this->base === null) {
            $this->base = new Base($this->pluginDispatcher, $this->pluginConfig);
        }

        return $this->base;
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
            $this->log('loadOrder: could not create Order table — ' . $e->getMessage(), Log::ERROR);
            return null;
        }

        if (!$order->load(['order_id' => $orderId])) {
            return null;
        }

        return $order;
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
     * Idempotent — skips if already at the target status.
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
            $this->log($trigger . ' skipped — non-terminal state. paymentState=' . $paymentState);
            return 'skipped';
        }

        $newStatus = match ($paymentState) {
            'captured' => (int) $this->params->get('payment_status_success', 4),
            'failed'   => (int) $this->params->get('payment_status_failed', 11),
            'disputed' => (int) $this->params->get('payment_status_disputed', 11),
            'refunded' => (int) $this->params->get('payment_status_refunded', 11),
            default    => (int) $this->params->get('payment_status_pending', 1),
        };

        if ((int) $order->order_state_id === $newStatus) {
            $this->log($trigger . ' skipped — already at status ' . $newStatus . '. orderId=' . $order->order_id);
            return 'skipped';
        }

        $order->order_state_id    = $newStatus;
        $order->transaction_status = strtoupper($paymentState);
        if ($phPaymentId > 0) {
            $order->transaction_id = (string) $phPaymentId;
        }
        $order->transaction_details = json_encode([
            'paymentId'     => $phPaymentId,
            'transactionId' => $transactionId,
            'paymentState'  => $paymentState,
            'trigger'       => $trigger,
            'updatedAt'     => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_UNESCAPED_SLASHES);

        if (!$order->store()) {
            $this->log($trigger . ' save failed: ' . $order->getError(), Log::ERROR);
            return 'not_found';
        }

        // Remove the J2Commerce auto-generated "Order status changed from X to Y" entry
        // that OrderTable::store() creates on every status change — we add our own entry below.
        try {
            $db      = Factory::getContainer()->get(DatabaseInterface::class);
            $oid     = (string) $order->order_id;
            $langStr = Text::_('COM_J2COMMERCE_STATUS_CHANGED');
            $prefix  = str_contains($langStr, '%')
                ? rtrim(explode('%', $langStr)[0]) . '%'
                : 'Order status changed%';
            $cleanQuery = $db->getQuery(true)
                ->delete($db->quoteName('#__j2commerce_orderhistories'))
                ->where($db->quoteName('order_id') . ' = :oid')
                ->where($db->quoteName('comment') . ' LIKE :prefix')
                ->bind(':oid', $oid)
                ->bind(':prefix', $prefix);
            $db->setQuery($cleanQuery);
            $db->execute();
        } catch (\Throwable) {
            // Non-critical — do not abort status sync
        }

        $idDisplay = $transactionId !== ''
            ? 'transactionId=' . $transactionId
            : 'paymentId=' . $phPaymentId;
        $comment = Text::sprintf(
            'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT',
            $trigger,
            $paymentState,
            $idDisplay
        );

        OrderHistoryHelper::add(
            orderId: (string) $order->order_id,
            comment: $comment,
            orderStateId: $newStatus,
        );

        $this->log($trigger . ' completed. orderId=' . $order->order_id . ' state=' . $paymentState . ' newStatus=' . $newStatus);

        return 'changed';
    }

    // -----------------------------------------------------------------------
    // Paymenthood API calls
    // -----------------------------------------------------------------------

    private function fetchCheckoutMethods(string $appId, string $token): array
    {
        if ($appId === '' || $token === '') {
            return [];
        }

        $apiUrl = rtrim(self::PAYMENT_APP_API_URL, '/')
            . '/api/apps/' . urlencode($appId) . '/payment-profiles/payment-checkout-methods';

        try {
            $response = HttpFactory::getHttp()->get(
                $apiUrl,
                ['accept' => 'text/plain', 'Authorization' => 'Bearer ' . $token],
                15
            );

            if ($response->code !== 200) {
                $this->log('fetchCheckoutMethods: HTTP ' . $response->code, Log::WARNING);
                return [];
            }

            $data = json_decode((string) $response->body, true);

            return is_array($data) ? $this->inlineCheckoutMethodIcons($data) : [];
        } catch (\RuntimeException $e) {
            $this->log('fetchCheckoutMethods: ' . $e->getMessage(), Log::WARNING);
            return [];
        }
    }

    private function createHostedPayment(
        string $appId,
        string $token,
        object $order,
        float $amount,
        string $currency,
        string $returnUrl,
        string $webhookUrl
    ): ?string {
        $orderId = (string) $order->order_id;

        // J2Commerce surfaces customer info on the order row + order info table.
        $orderInfo = method_exists($order, 'getOrderInformation') ? $order->getOrderInformation() : null;

        $info = is_object($orderInfo) ? $orderInfo : new \stdClass();

        $firstName = (string) ($info->billing_first_name ?? $order->first_name ?? '');
        $lastName  = (string) ($info->billing_last_name  ?? $order->last_name  ?? '');
        $email     = (string) ($order->user_email ?? $info->billing_email ?? '');
        $phone     = (string) ($info->billing_phone_1 ?? $info->billing_mobile_phone ?? '');
        $address1  = (string) ($info->billing_address_1 ?? '');
        $address2  = (string) ($info->billing_address_2 ?? '');
        $zip       = (string) ($info->billing_zip ?? '');
        $city      = (string) ($info->billing_city ?? '');
        $country   = (string) ($info->billing_country_name ?? '');
        $countryCd = (string) ($info->billing_country_code ?? '');
        $userId    = (int) ($order->user_id ?? 0);

        // ── Amount breakdown (items, totals, adjustments) ────────────────────
        $breakdown = $this->buildOrderAmountBreakdown($order, $amount);

        $payload = [
            'referenceId'                 => $orderId,
            'amount'                      => $breakdown['amount'],
            'currency'                    => $currency,
            'autoCapture'                 => true,
            'showPayRecurringInCheckout'  => false,
            'webhookUrl'                  => $webhookUrl,
            'returnUrl'                   => $returnUrl,
            'customerOrder'               => [
                'customer' => [
                    'customerId'         => $userId > 0 ? (string) $userId : $this->generateUuid(),
                    'accountCreatedTime' => null,
                    'firstName'          => $firstName,
                    'lastName'           => $lastName,
                    'email'              => $email,
                    'phoneNumber'        => $phone,
                    'mobileNumber'       => $phone,
                    'address'            => [
                        'streetAddressLine1' => $address1,
                        'streetAddressLine2' => $address2,
                        'zipCode'            => $zip,
                        'city'               => $city,
                        'state'              => '',
                        'country'            => $country,
                        'countryCode'        => $countryCd,
                    ],
                ],
                'orderId'     => $orderId,
                'description' => 'Order ' . $orderId,
                'customId'    => null,
                'amount'      => $breakdown['orderAmount'],
                'items'       => $breakdown['items'],
            ],
        ];

        $apiUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($appId) . '/payments/hosted-page';

        $this->log(sprintf('[Order %s] POST %s amount=%.2f %s items=%d', $orderId, $apiUrl, $breakdown['amount'], $currency, count($breakdown['items'])));

        try {
            $response = HttpFactory::getHttp()->post(
                $apiUrl,
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                [
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ],
                30
            );

            if ($response->code < 200 || $response->code >= 300) {
                $this->log(sprintf('[Order %s] Hosted payment failed. HTTP=%d body=%s',
                    $orderId, $response->code, substr((string) $response->body, 0, 2000)), Log::ERROR);

                if ($response->code === 400) {
                    $errorBody = json_decode((string) $response->body, true);
                    if (is_array($errorBody) && ($errorBody['TypeName'] ?? '') === 'AppInactiveException') {
                        return 'APP_INACTIVE';
                    }

                    $existing = $this->fetchExistingPaymentRedirectUrl($appId, $token, $orderId);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                return null;
            }

            $data        = json_decode((string) $response->body, true);
            $redirectUrl = is_array($data) ? (string) ($data['redirectUrl'] ?? '') : '';

            if ($redirectUrl === '') {
                $this->log(sprintf('[Order %s] No redirectUrl in response.', $orderId), Log::ERROR);
                return null;
            }

            $this->log(sprintf('[Order %s] Hosted payment created. paymentId=%s',
                $orderId, $data['paymentId'] ?? '?'));

            return $redirectUrl;
        } catch (\RuntimeException $e) {
            $this->log(sprintf('[Order %s] Hosted payment exception: %s', $orderId, $e->getMessage()), Log::ERROR);
            return null;
        }
    }

    /**
     * Build the amount breakdown required by Paymenthood's ValidateAmount rules.
     *
     * Rules enforced server-side:
     *   1. If totalTax is supplied → every item must have non-null tax
     *   2. totalTax = Σ (item.tax × item.quantity)
     *   3. amount.total + totalTax = Σ ((item.amount + item.tax) × item.quantity)
     *      → item.amount is per-unit price EXCLUDING tax
     *   4. payment.amount = total + totalTax + shipping + handling − discount − shippingDiscount
     *
     * @param  object $order          J2Commerce order row (must expose order_* columns)
     * @param  float  $fallbackAmount order_total to use when no items are found in DB
     * @return array{amount: float, orderAmount: array<string, float>, items: list<array<string, mixed>>}
     */
    private function buildOrderAmountBreakdown(object $order, float $fallbackAmount): array
    {
        $orderId  = (string) ($order->order_id ?? '');
        $items    = [];
        $itemsNet = 0.0; // Σ (unit_price_excl_tax × qty)
        $itemsTax = 0.0; // Σ (unit_tax × qty)
        $hasItems = false;

        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select([
                    $db->quoteName('orderitem_name', 'name'),
                    $db->quoteName('orderitem_sku', 'sku'),
                    $db->quoteName('orderitem_quantity', 'quantity'),
                    $db->quoteName('orderitem_finalprice_without_tax', 'line_net'),
                    $db->quoteName('orderitem_per_item_tax', 'unit_tax'),
                ])
                ->from($db->quoteName('#__j2commerce_orderitems'))
                ->where($db->quoteName('order_id') . ' = ' . $db->quote($orderId));

            foreach ($db->setQuery($query)->loadAssocList() ?: [] as $row) {
                $qty     = max(1, (int) $row['quantity']);
                $lineNet = round((float) $row['line_net'], 5);
                $unitTax = round((float) $row['unit_tax'], 5);
                $unitNet = round($lineNet / $qty, 5);

                $items[] = [
                    'name'        => (string) $row['name'],
                    'description' => '',
                    'amount'      => round($unitNet, 2),
                    'quantity'    => $qty,
                    'tax'         => round($unitTax, 2),
                    'sku'         => (string) $row['sku'],
                    'category'    => 'PhysicalGoods',
                ];

                $itemsNet += round($unitNet * $qty, 2);
                $itemsTax += round($unitTax * $qty, 2);
            }

            $itemsNet = round($itemsNet, 2);
            $itemsTax = round($itemsTax, 2);
            $hasItems = !empty($items);
        } catch (\Throwable $e) {
            $this->log('[Order ' . $orderId . '] Item query failed: ' . $e->getMessage(), Log::WARNING);
        }

        $shipping         = round((float) ($order->order_shipping    ?? 0) + (float) ($order->order_shipping_tax ?? 0), 2);
        $discount         = round((float) ($order->order_discount    ?? 0) + (float) ($order->order_credit      ?? 0), 2);
        $handling         = round((float) ($order->order_surcharge   ?? 0) + (float) ($order->order_fees        ?? 0), 2);
        $shippingDiscount = 0.0;
        $insurance        = 0.0;

        if ($hasItems) {
            $paymentAmount  = round($itemsNet + $itemsTax + $shipping + $handling - $discount - $shippingDiscount, 2);
            $orderAmountNet = $itemsNet;
            $orderAmountTax = $itemsTax;

            $orderTotal = round((float) ($order->order_total ?? 0), 2);
            if (abs($paymentAmount - $orderTotal) > 0.01) {
                $this->log(sprintf(
                    '[Order %s] Amount mismatch: derived=%.2f order_total=%.2f (diff=%.5f). Using derived.',
                    $orderId, $paymentAmount, $orderTotal, $paymentAmount - $orderTotal
                ), Log::WARNING);
            }
        } else {
            $paymentAmount  = round($fallbackAmount, 2);
            $orderAmountTax = null;
            $orderAmountNet = round($paymentAmount - $shipping - $handling + $discount, 2);
            $this->log('[Order ' . $orderId . '] No items found — sending breakdown without totalTax.', Log::WARNING);
        }

        return [
            'amount'      => $paymentAmount,
            'orderAmount' => array_filter([
                'total'            => $orderAmountNet,
                'handling'         => $handling,
                'insurance'        => $insurance,
                'discount'         => $discount,
                'shipping'         => $shipping,
                'shippingDiscount' => $shippingDiscount,
                'totalTax'         => $orderAmountTax,
            ], static fn ($v) => $v !== null),
            'items'       => $items,
        ];
    }

    private function fetchExistingPaymentRedirectUrl(string $appId, string $token, string $orderId): ?string
    {
        $verifyUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($appId) . '/payments/referenceId:' . urlencode($orderId);

        try {
            $response = HttpFactory::getHttp()->get(
                $verifyUrl,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token],
                15
            );

            if ($response->code !== 200) {
                return null;
            }

            $data        = json_decode((string) $response->body, true);
            $state       = strtolower((string) ($data['paymentState'] ?? ''));
            $redirectUrl = (string) ($data['redirectUrl'] ?? '');

            if ($state === 'captured') {
                return 'ALREADY_PAID';
            }

            return $redirectUrl !== '' ? $redirectUrl : null;
        } catch (\RuntimeException $e) {
            return null;
        }
    }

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
            $response = HttpFactory::getHttp()->get($iconUri, ['Accept' => 'image/svg+xml,*/*'], 10);
        } catch (\RuntimeException $e) {
            return $cache[$iconUri] = $iconUri;
        }

        $svg = trim((string) $response->body);

        if ($response->code !== 200 || stripos($svg, '<svg') === false) {
            return $cache[$iconUri] = $iconUri;
        }

        return $cache[$iconUri] = 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private function generateUuid(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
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
            : htmlspecialchars(Uri::root() . 'plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-dark.png', ENT_QUOTES, 'UTF-8');

        $css = '<style>'
            . '#ph-wrap{max-width:460px;margin:32px auto;padding:0 16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
            . '#ph-card{position:relative;background:#fff;border-radius:24px;border:1.5px solid rgba(99,91,255,.18);box-shadow:0 0 0 4px rgba(99,91,255,.06),0 8px 40px rgba(15,23,42,.13),0 2px 8px rgba(99,91,255,.08);overflow:hidden}'
            . '#ph-card-header{display:flex;align-items:center;justify-content:space-between;padding:20px 24px;background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)}'
            . '#ph-card-header .ph-brand{display:flex;align-items:center}'
            . '#ph-card-header .ph-brand-logo{display:block!important;flex:0 0 auto;height:56px!important;min-height:56px!important;max-height:56px!important;width:auto!important;max-width:none!important}'
            . '.ph-order-ref{display:flex;align-items:center;justify-content:center;gap:8px;text-align:center;margin-bottom:14px;font-size:12px;font-weight:600;color:#64748b;letter-spacing:.03em}'
            . '.ph-order-ref span{display:inline-flex;align-items:center;gap:5px;padding:4px 12px;border-radius:8px;background:#f1f5f9;border:1px solid #e2e8f0;color:#475569;font-weight:700;font-size:12px}'
            . '.ph-order-ref svg{width:12px;height:12px;flex-shrink:0;color:#94a3b8}'
            . '#ph-card-body{padding:24px;transition:opacity .2s}'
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
            . '.ph-sandbox-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.ph-sandbox-badge svg{width:12px;height:12px;flex-shrink:0}'
            . '@media(max-width:380px){.ph-methods{grid-template-columns:repeat(2,1fr)}.ph-provider-logo{max-height:34px;max-width:54px}}'
            . '#ph_pay_btn .ph-spinner{display:none;width:16px;height:16px;border:2.5px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;flex-shrink:0;animation:ph-spin .7s linear infinite}'
            . '#ph_pay_btn.ph-loading{opacity:.7;pointer-events:none;cursor:default}'
            . '#ph_pay_btn.ph-loading>svg{display:none}'
            . '#ph_pay_btn.ph-loading .ph-spinner{display:block}'
            . '@keyframes ph-spin{to{transform:rotate(360deg)}}'
            . '@keyframes ph-spin{to{transform:rotate(360deg)}}'
            . '#ph-overlay{display:none;position:absolute;inset:0;z-index:10;background:#fff;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:32px;box-sizing:border-box;border-radius:24px}'
            . '#ph-card.ph-redirecting #ph-overlay{display:flex}'
            . '#ph-card.ph-redirecting #ph-card-body{opacity:0;pointer-events:none}'
            . '.ph-ov-spinner{width:48px;height:48px;border:4px solid #e2e8f0;border-top-color:#1d4ed8;border-radius:50%;animation:ph-spin .75s linear infinite}'
            . '.ph-ov-title{font-size:15px;font-weight:700;color:#0f172a;margin:0;text-align:center}'
            . '.ph-ov-sub{font-size:13px;color:#64748b;margin:0;text-align:center;line-height:1.5}'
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

        $amountLabel  = $amount > 0 ? ' — ' . htmlspecialchars(number_format($amount, 2) . ' ' . $currency, ENT_QUOTES, 'UTF-8') : '';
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
            $payBtn   = '<a href="' . $safeHref . '" id="ph_pay_btn" onclick="this.classList.add(\'ph-loading\');document.getElementById(\'ph-card\').classList.add(\'ph-redirecting\')">' . $arrowSvg . $safeContinue . '<span class="ph-spinner"></span></a>';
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
            . '<div id="ph-overlay"><div class="ph-ov-spinner"></div><p class="ph-ov-title">Redirecting to Paymenthood</p><p class="ph-ov-sub">Please wait while we prepare your secure payment&hellip;</p></div>'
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
        string $redirectUrl = '',
        int $paymentId = 0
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

        $html = <<<HTML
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

        if ($paymentId > 0) {
            $creds        = $this->getActiveCredentials();
            $logoDir      = dirname(__DIR__, 2) . '/images/logos/';
            $pluginBase   = Uri::root() . 'plugins/j2commerce/payment_paymenthood/images/logos/';
            $logoDarkUrl  = is_file($logoDir . 'paymenthood-logo-dark.png')
                ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoDir . 'paymenthood-logo-dark.png'))
                : htmlspecialchars($pluginBase . 'paymenthood-logo-dark.png', ENT_QUOTES, 'UTF-8');
            $logoLightUrl = is_file($logoDir . 'paymenthood-logo-light.png')
                ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoDir . 'paymenthood-logo-light.png'))
                : htmlspecialchars($pluginBase . 'paymenthood-logo-light.png', ENT_QUOTES, 'UTF-8');
            $consoleUrl   = htmlspecialchars(
                rtrim(self::PANEL_URL, '/') . '/' . $creds['app_id'] . '/payments/detail'
                . '?appId='     . urlencode($creds['app_id'])
                . '&paymentId=' . $paymentId,
                ENT_QUOTES, 'UTF-8'
            );
            $pidSafe = (string) $paymentId;
            $html .= <<<PHCONSOLE
<style>
.phdc{max-width:560px;margin:16px auto 0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:20px;border:1.5px solid #e2e8f0;overflow:hidden;box-shadow:0 2px 8px rgba(15,23,42,.07)}
.phdc-header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;background:#f8fafc;border-bottom:1px solid #e2e8f0}
.phdc-logo{height:22px;width:auto}
.phdc-logo-dk{display:none}.phdc-logo-lt{display:block}
.phdc-header-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#94a3b8}
.phdc-body{padding:20px 22px 22px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
.phdc-pid-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;margin-bottom:4px}
.phdc-pid-value{font-size:28px;font-weight:800;color:#0f172a;letter-spacing:-.5px;line-height:1}
.phdc-btn{display:inline-flex;align-items:center;gap:7px;padding:11px 20px;border-radius:12px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:13px;font-weight:700;text-decoration:none;white-space:nowrap;flex-shrink:0;transition:opacity .15s}
.phdc-btn:hover{opacity:.88}.phdc-btn svg{width:13px;height:13px;flex-shrink:0}
@media(prefers-color-scheme:dark){.phdc{background:#1e293b;border-color:#334155;box-shadow:0 2px 8px rgba(0,0,0,.3)}.phdc-header{background:#0f172a;border-color:#334155}.phdc-logo-dk{display:block}.phdc-logo-lt{display:none}.phdc-header-label{color:#475569}.phdc-pid-label{color:#475569}.phdc-pid-value{color:#f1f5f9}}
</style>
<div class="phdc">
  <div class="phdc-header">
    <img src="{$logoDarkUrl}" alt="Paymenthood" class="phdc-logo phdc-logo-dk">
    <img src="{$logoLightUrl}" alt="Paymenthood" class="phdc-logo phdc-logo-lt">
    <span class="phdc-header-label">Payment Details</span>
  </div>
  <div class="phdc-body">
    <div>
      <div class="phdc-pid-label">Payment ID</div>
      <div class="phdc-pid-value">{$pidSafe}</div>
    </div>
    <a href="{$consoleUrl}" target="_blank" rel="noopener noreferrer" class="phdc-btn">
      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
      View Payment Details
    </a>
  </div>
</div>
PHCONSOLE;
        }

        return $html;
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
}
