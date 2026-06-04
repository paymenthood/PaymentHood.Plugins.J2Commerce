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
 * onAjaxPaymenthood                      - OAuth callback / checkout-methods JSON / pay-now redirect
 * onBeforeRender                         - inject the small provider-icon strip on the checkout page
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

    /** Single source of truth for Paymenthood service URLs - also referenced by Field classes. */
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
            'onJ2CommerceAfterAdminOrderPaymentButton' => 'onAfterAdminOrderPaymentButton',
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
        // Falls back to the bundled Paymenthood logo when no custom image is set.
        $image = (string) $this->params->get('display_image', '');

        if ($image === '') {
            $image = Uri::root() . 'plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-light.png';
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
     * Admin order detail: add a "View in Paymenthood" button to the payment card.
     * J2Commerce dispatches this with the order item; we append HTML to 'result'.
     * The button links to a plugin endpoint that looks up the Paymenthood payment
     * id on demand and redirects to the console (so the order view itself never
     * blocks on an API call).
     */
    public function onAfterAdminOrderPaymentButton(Event $event): void
    {
        $order = $event->getArguments()[0] ?? null;

        if (!is_object($order) || ($order->orderpayment_type ?? '') !== $this->_name) {
            return;
        }

        if ($this->needsSetup()) {
            return;
        }

        $orderId = (string) ($order->order_id ?? '');

        if ($orderId === '') {
            return;
        }

        $url = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=consoleredirect&order_id=' . urlencode($orderId)
            . '&' . Session::getFormToken() . '=1';

        $label = htmlspecialchars(
            Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_VIEW_IN_CONSOLE'),
            ENT_QUOTES,
            'UTF-8'
        );

        $result   = $event->getArgument('result', []);
        $result[] = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"'
            . ' target="_blank" rel="noopener noreferrer"'
            . ' class="btn btn-sm btn-outline-primary rounded-1">'
            . '<span class="icon-out-2" aria-hidden="true"></span> ' . $label . '</a>';
        $event->setArgument('result', $result);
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

        $payUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=pay&order_id=' . urlencode($orderId);

        // The provider tiles are decorative and slow to build server-side (one
        // API call plus a per-icon SVG download to inline them). Fetching them
        // here would block the whole #ph-card render for several seconds. Instead
        // we render the card instantly with skeleton tiles and let the browser
        // load the real icons from this endpoint afterwards.
        $methodsAjaxUrl = Uri::base()
            . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
            . '&action=checkoutmethods';

        $hash = $this->getPayment()->generateHash($order);

        $vars       = new \stdClass();
        $vars->html = $this->buildPaymentMethodSelectionForm(
            [],
            $payUrl . '&hash=' . urlencode($hash),
            $amount,
            $currency,
            $orderId,
            $methodsAjaxUrl
        );

        return $this->renderLayout('prepayment', $vars);
    }

    private function postPayment(object $data): string
    {
        $app     = Factory::getApplication();
        $paction = $app->getInput()->getString('paction');

        return match ($paction) {
            '', 'display' => $this->postPaymentDisplay(),
            'callback'    => $this->postPaymentCallback(),
            'cancel'      => $this->postPaymentCancel(),
            'process'     => $this->postPaymentDisplay(),
            default       => $this->postPaymentError(),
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

        if ($phError === 'create_failed') {
            $retryUrl = Uri::base()
                . 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw'
                . '&action=pay&order_id=' . urlencode($orderId)
                . '&hash=' . urlencode($this->getPayment()->generateHash($order));

            $vars               = new \stdClass();
            $vars->service_card = $this->buildPaymentErrorCard($retryUrl);

            return $this->renderLayout('postpayment', $vars);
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
            $this->log('Result page: API call failed - ' . $e->getMessage(), Log::WARNING);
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

        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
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
                $this->log('Webhook rejected - verify API HTTP=' . $apiResponse->code . ' orderId=' . $orderId, Log::ERROR);
                return;
            }

            $apiData = json_decode((string) $apiResponse->body, true);

            if (!is_array($apiData)) {
                http_response_code(502);
                $this->log('Webhook rejected - verify API invalid JSON. orderId=' . $orderId, Log::ERROR);
                return;
            }

            $paymentState  = strtolower((string) ($apiData['paymentState'] ?? ''));
            $transactionId = (string) ($apiData['transactionId'] ?? $transactionId);
        } catch (\RuntimeException $e) {
            http_response_code(502);
            $this->log('Webhook rejected - verify exception: ' . $e->getMessage(), Log::ERROR);
            return;
        }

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

            case 'consoleredirect':
                $this->handleAjaxConsoleRedirect();
                break;

            default:
                // OAuth activation return - must validate CSRF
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

                // The actual activation work happens in SetupbuttonField::getInput() -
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
            . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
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
            . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
            . '&orderpayment_type=' . $this->_name
            . '&order_id=' . urlencode($orderId);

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
                . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
                . '&orderpayment_type=' . $this->_name
                . '&paction=display&order_id=' . urlencode($orderId)
                . '&ph_error=inactive'
            );
        }

        if ($redirectUrl === 'ALREADY_PAID') {
            $this->jsRedirect(
                Uri::base()
                . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
                . '&orderpayment_type=' . $this->_name
                . '&paction=display&order_id=' . urlencode($orderId)
            );
        }

        if ($redirectUrl === null || $redirectUrl === '') {
            $this->jsRedirect(
                Uri::base()
                . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
                . '&orderpayment_type=' . $this->_name
                . '&paction=display&order_id=' . urlencode($orderId)
                . '&ph_error=create_failed'
            );
        }

        $this->syncPaymentStatus($order, 'pending', 0, '', 'PaymentInitiated', false);
        $this->jsRedirect($redirectUrl);
    }

    /**
     * Admin-only: look up the Paymenthood payment id for an order and redirect
     * the merchant to the payment's detail page in the Paymenthood console.
     * Invoked from the "View in Paymenthood" button on the admin order view.
     */
    private function handleAjaxConsoleRedirect(): void
    {
        $app = Factory::getApplication();

        // Back-office only, and protect against CSRF (token is on the button URL).
        if (!$app->isClient('administrator') || !Session::checkToken('get')) {
            $this->jsRedirect(
                Uri::base(),
                Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_INVALID_REQUEST'),
                'error'
            );
        }

        $orderId = (string) $app->getInput()->getString('order_id', '');
        $back    = (string) ($_SERVER['HTTP_REFERER'] ?? (Uri::base() . 'index.php?option=com_j2commerce&view=orders'));

        if ($orderId === '' || $this->needsSetup()) {
            $this->jsRedirect($back, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONSOLE_UNAVAILABLE'), 'error');
        }

        $creds     = $this->getActiveCredentials();
        $paymentId = '';

        $verifyUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($creds['app_id']) . '/payments/referenceId:' . urlencode($orderId);

        try {
            $response = HttpFactory::getHttp()->get(
                $verifyUrl,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $creds['token']],
                15
            );

            if ($response->code === 200) {
                $data = json_decode((string) $response->body, true);
                if (is_array($data)) {
                    $paymentId = (string) ($data['paymentId'] ?? '');
                }
            }
        } catch (\RuntimeException $e) {
            $this->log('Console redirect: API error - ' . $e->getMessage(), Log::WARNING);
        }

        if ($paymentId === '') {
            $this->log('Console redirect: no paymentId for orderId=' . $orderId, Log::WARNING);
            $this->jsRedirect($back, Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONSOLE_UNAVAILABLE'), 'error');
        }

        $consoleUrl = rtrim(self::PANEL_URL, '/') . '/' . urlencode($creds['app_id'])
            . '/payments/detail?appId=' . urlencode($creds['app_id'])
            . '&paymentId=' . urlencode($paymentId);

        $this->jsRedirect($consoleUrl);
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
                + '.phh-icons .phh-cc svg{height:18px;width:auto;color:#374151;vertical-align:middle}';
            document.head.appendChild(s);
        }

        var strip = document.createElement('span');
        strip.className = 'phh-icons';
        label.appendChild(strip);

        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                if (!Array.isArray(methods) || !methods.length) return;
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
            .catch(function () {});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

// Fill the deferred provider tiles on the Paymenthood payment card (#ph-methods).
// The card is rendered by onPrePayment and may be injected into the page via AJAX,
// so we watch the DOM with a MutationObserver instead of relying on an inline
// <script> (which would not execute when inserted through innerHTML).
(function () {
    var ajaxUrl = {$jsAjaxUrl};
    var ccSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><line x1="5" y1="15" x2="9" y2="15"/></svg>';

    function fillGrid(grid) {
        if (!grid || grid.dataset.phLoaded) { return; }
        grid.dataset.phLoaded = '1';

        var ccTile = '<div class="ph-method-tile"><span class="ph-icon ph-icon-card">' + ccSvg + '</span></div>';

        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                if (!Array.isArray(methods) || !methods.length) { grid.style.display = 'none'; return; }
                var html = '';
                for (var i = 0; i < methods.length; i++) {
                    var group  = methods[i];
                    var method = group.checkoutMethod || '';
                    var items  = group.paymentCheckoutMethodItems || [];
                    if (method === 'CreditCard') {
                        html += ccTile;
                    } else if (method === 'ProviderHostedPage') {
                        for (var j = 0; j < items.length; j++) {
                            var profile = items[j] && items[j].paymentProfile;
                            if (!profile) { continue; }
                            var prov = profile.paymentProvider;
                            if (!prov) { continue; }
                            var u1 = prov.iconUri1 || '', u2 = prov.iconUri2 || '';
                            var name = (prov.provider || 'Payment Provider').replace(/</g, '&lt;').replace(/"/g, '&quot;');
                            var ok1 = u1 && (u1.indexOf('https://') === 0 || u1.indexOf('data:image/') === 0);
                            var ok2 = u2 && (u2.indexOf('https://') === 0 || u2.indexOf('data:image/') === 0);
                            if (ok1) {
                                html += '<div class="ph-method-tile"><span class="ph-icon"><img src="' + u1 + '" alt="' + name + '" class="ph-provider-logo"></span></div>';
                            } else if (ok2) {
                                html += '<div class="ph-method-tile"><span class="ph-icon"><span class="ph-dark-pill"><img src="' + u2 + '" alt="' + name + '" class="ph-provider-logo"></span></span></div>';
                            }
                        }
                    }
                }
                if (html === '') { grid.style.display = 'none'; return; }
                grid.innerHTML = html;
            })
            .catch(function () { grid.style.display = 'none'; });
    }

    function scan() {
        fillGrid(document.getElementById('ph-methods'));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }

    if (window.MutationObserver) {
        new MutationObserver(scan).observe(document.documentElement, { childList: true, subtree: true });
    }
})();
JS;

        Factory::getDocument()->addScriptDeclaration($script);
    }

    // -----------------------------------------------------------------------
    // Helpers - credentials, order loading, hashing, status sync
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
            $this->log('loadOrder: could not create Order table - ' . $e->getMessage(), Log::ERROR);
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

        $newStatus = match ($paymentState) {
            'captured' => (int) $this->params->get('payment_status_success', 4),
            'failed'   => (int) $this->params->get('payment_status_failed', 11),
            'disputed' => (int) $this->params->get('payment_status_disputed', 11),
            'refunded' => (int) $this->params->get('payment_status_refunded', 11),
            default    => (int) $this->params->get('payment_status_pending', 1),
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

        // Paymenthood's ValidateAmount requires the line items to reconcile with
        // the amount breakdown: total + totalTax == SUM((item.amount + item.tax) * qty).
        // We send the order as a SINGLE net line item built from the same breakdown,
        // so that equality holds exactly regardless of J2Commerce per-line rounding.
        $amountBreakdown = $this->buildOrderAmountBreakdown($order, $amount);

        $items = [[
            'name'        => 'Order ' . $orderId,
            'description' => '',
            'amount'      => $amountBreakdown['total'],
            'quantity'    => 1,
            'tax'         => $amountBreakdown['totalTax'],
            'sku'         => $orderId,
            'category'    => 'PhysicalGoods',
        ]];

        $payload = [
            'referenceId'                 => $orderId,
            'amount'                      => round($amount, 2),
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
                'amount'      => $amountBreakdown,
                'items' => $items,
            ],
        ];

        $apiUrl = rtrim(self::PAYMENT_API_URL, '/')
            . '/api/apps/' . urlencode($appId) . '/payments/hosted-page';

        $this->log(sprintf('[Order %s] POST %s amount=%.2f %s', $orderId, $apiUrl, $amount, $currency));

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
     * Build the customerOrder.amount breakdown so it passes Paymenthood's
     * server-side ValidateAmount check, which enforces TWO equalities:
     *
     *   (1) amount.total + amount.totalTax
     *         == SUM over items of (item.amount + item.tax) * item.quantity
     *   (2) <payment amount>
     *         == total + totalTax + shipping + insurance + handling
     *            - discount - shippingDiscount
     *
     * J2Commerce stores flat per-order totals already in the order currency. The
     * authoritative number is the charge (order total); we derive the NET items
     * subtotal from it so rule (2) holds exactly. The caller then emits a single
     * line item equal to this net subtotal (+ tax) so rule (1) holds exactly too
     * (see createHostedPayment). Using one consolidated line avoids per-line
     * rounding drift that would otherwise break rule (1).
     *
     * @param object $order         The loaded J2Commerce order row.
     * @param float  $paymentAmount The authoritative amount charged (order total).
     *
     * @return array{total:float,handling:int,insurance:int,discount:float,shipping:float,shippingDiscount:int,totalTax:float}
     */
    private function buildOrderAmountBreakdown(object $order, float $paymentAmount): array
    {
        $paymentAmount = round($paymentAmount, 2);
        $tax           = round((float) ($order->order_tax ?? 0), 2);
        $shipping      = round((float) ($order->order_shipping ?? 0), 2);
        $discount      = round(abs((float) ($order->order_discount ?? 0)), 2);

        // Net goods subtotal (excluding tax), derived so rule (2) is exact:
        //   payment = netSubtotal + tax + shipping - discount
        $netSubtotal = round($paymentAmount - $tax - $shipping + $discount, 2);

        // Guard against unusual totals (e.g. a discount larger than the goods)
        // that would make the subtotal negative. Fall back to a single net line
        // equal to the full charge with no tax/shipping/discount split - this
        // still satisfies both rules exactly.
        if ($netSubtotal < 0) {
            return [
                'total'            => $paymentAmount,
                'handling'         => 0,
                'insurance'        => 0,
                'discount'         => 0,
                'shipping'         => 0,
                'shippingDiscount' => 0,
                'totalTax'         => 0,
            ];
        }

        return [
            'total'            => $netSubtotal,
            'handling'         => 0,
            'insurance'        => 0,
            'discount'         => $discount,
            'shipping'         => $shipping,
            'shippingDiscount' => 0,
            'totalTax'         => $tax,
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
        string $orderId = '',
        ?string $methodsAjaxUrl = null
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
            . '.ph-sandbox-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.ph-sandbox-badge svg{width:12px;height:12px;flex-shrink:0}'
            . '@media(max-width:380px){.ph-methods{grid-template-columns:repeat(2,1fr)}.ph-provider-logo{max-height:34px;max-width:54px}}'
            . '.ph-skeleton-tile{position:relative;overflow:hidden;background:#f1f5f9;border-color:#e2e8f0}'
            . '.ph-skeleton-tile::after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(226,232,240,0) 0,rgba(148,163,184,.45) 50%,rgba(226,232,240,0) 100%);background-size:200% 100%;animation:ph-skl 1.15s ease-in-out infinite}'
            . '@keyframes ph-skl{0%{background-position:200% 0}100%{background-position:-200% 0}}'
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

        // Deferred mode: render skeleton tiles now. The real provider icons are
        // loaded in the browser by the onBeforeRender loader, which uses a
        // MutationObserver so it works even when J2Commerce injects this card
        // into the checkout page via AJAX (where an inline <script> would NOT run).
        $deferred = $methodsAjaxUrl !== null;

        if ($deferred) {
            $cards = str_repeat('<div class="ph-method-tile ph-skeleton-tile"></div>', 4);
        }

        if (!$deferred && (empty($methods) || $cards === '')) {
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
            . '<div class="ph-methods" id="ph-methods">' . $cards . '</div>'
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
