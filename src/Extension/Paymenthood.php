<?php
/**
 * PaymentHood Payment Plugin for J2Commerce 6.x.
 *
 * Joomla 4 / 5 / 6 - namespace: J2Commerce\Plugin\J2Commerce\PaymentPaymenthood
 *               class: PaymentHood (\J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood)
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
 * onJ2CommercePrePayment                 - render the PaymentHood payment card
 * onJ2CommercePostPayment                - dispatch on paction (display/process/cancel/callback)
 * onJ2CommerceProcessWebhook             - PaymentHood's payment events
 * onAjaxPaymenthood                      - connect / disconnect (administrator only), checkout-methods JSON,
 *                                          pay-now redirect, payment events
 * onAfterRoute                           - the result page of a return J2Commerce turns away (no session, order settled)
 * onBeforeRender                         - inject the small provider-icon strip on the checkout page
 *
 * Payments are PaymentHood's merchant API v2 (src/Service/ApiClient.php), with the keys a connect of this version
 * stores. A shop that an earlier version connected holds tokens of v1, which are never sent: it counts as not connected
 * until an administrator connects it again.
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
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\CurrencyDecimals;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\OrderProof;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\WebhookSignature;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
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

    /**
     * Single source of truth for PaymentHood service URLs - also referenced by Field classes: the console, the console
     * API's origin (its paths start with /api) and the merchant API's origin (its v2 paths start with /v2/apps/{appId}).
     */
    public const PANEL_URL           = 'https://console.paymenthood.com';
    public const PAYMENT_APP_API_URL = 'https://console-api.paymenthood.com';
    public const PAYMENT_API_URL     = 'https://merchant-api.paymenthood.com';

    /** Where PaymentHood posts the payment events, relative to the site's root address. */
    private const EVENTS_ADDRESS = 'index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook';

    /** The states of a payment (stateOf) that end its checkout: the only ones the buyer's return applies. */
    private const TERMINAL_STATES = ['paid', 'refunded', 'lost', 'failed', 'canceled', 'expired'];

    /** An event's body is a few hundred bytes: one larger than this is refused before it is read further. */
    private const MAX_EVENT_BYTES = 65536;

    /** J2Commerce's orders, whose row is locked while an order's status is changed (changeOrder). */
    private const ORDERS_TABLE = '#__j2commerce_orders';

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

    /** Whether the stored connection could not be read (a database error): not the same as none being stored. */
    private bool $connectionUnreadable = false;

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
            'onAfterRoute'                          => 'onAfterRoute',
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
        // PaymentHood does not add surcharges; this is intentionally a no-op.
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

        // A shop that is not connected, or holds the token of an earlier version, which is never sent, does not offer
        // the method: no payment could be started with it.
        $found = !$this->needsSetup();

        $geozoneId = (int) $this->params->get('geozone_id', 0);

        if ($found && $geozoneId > 0) {
            $order->setAddress();
            $address = $order->getBillingAddress();
            $found   = $this->checkGeozone($geozoneId, $address);
        }

        if ($found) {
            $found = $this->checkSubtotalLimits((float) $order->order_subtotal);
        }

        // Last, as it asks PaymentHood: a gateway of the app takes the cart's currency.
        if ($found) {
            $found = $this->takesCurrency(strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? '')));
        }

        $event->setArgument('result', $found);
    }

    /**
     * The store's default currency as its ISO 4217 code in capitals: J2Commerce's config_currency, which it keeps in its
     * component's params since 6.2.3 dropped its configurations table, and in that table before (read where the params
     * name none); USD where neither does, as ConfigHelper::getDefaultCurrency reads it, so a store that never ran
     * J2Commerce's setup charges in USD; '' where it can't be read or is no code.
     */
    public static function storeCurrencyOf(?DatabaseInterface $db = null): string
    {
        try {
            $code = ComponentHelper::getParams('com_j2commerce')->get('config_currency');
            if (!is_string($code) || trim($code) === '') {
                $code = self::tableCurrencyOf($db) ?? 'USD';
            }

            $code = strtoupper(trim($code));
        } catch (\Throwable $e) {
            return '';
        }

        return preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : '';
    }

    // J2Commerce before 6.2.3: config_currency in its configurations table; null where there is no such table or row
    private static function tableCurrencyOf(?DatabaseInterface $db): ?string
    {
        if ($db === null) {
            return null;
        }

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName('config_meta_value'))
                ->from($db->quoteName('#__j2commerce_configurations'))
                ->where($db->quoteName('config_meta_key') . ' = ' . $db->quote('config_currency'));
            $code  = $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($code) && trim($code) !== '' ? $code : null;
    }

    /** The store's default currency (storeCurrencyOf), as the connect names it; a read that fails sends none. */
    private function storeCurrency(): string
    {
        try {
            return self::storeCurrencyOf($this->getDatabase());
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Whether a gateway of the active app takes payments in the currency, as GET /v2/apps/{appId}/payment-profiles lists
     * them; asked once per request and currency. A currency none takes, or a list that can't be read now, offers nothing.
     */
    private function takesCurrency(string $currency): bool
    {
        static $answers = [];

        if (!isset($answers[$currency])) {
            $profiles           = $currency === '' ? null : $this->api()->listProfiles($currency);
            $answers[$currency] = $profiles !== null && $profiles !== [];

            if (!$answers[$currency]) {
                $this->log('Payment options: not offered, ' . ($profiles === null ? 'the gateways could not be read'
                    : 'no gateway takes the currency') . '. currency=' . self::loggedWord($currency));
            }
        }

        return $answers[$currency];
    }

    /**
     * The console's checkout methods of only the gateways that take a currency, as v2 lists them for it (profiles): a
     * hosted page by its provider's type, and the card form where one of them takes cards (the console's card item
     * names no provider).
     */
    private static function methodsTaking(array $methods, array $profiles): array
    {
        $types = [];
        $cards = false;

        foreach ($profiles as $profile) {
            if (is_array($profile) && is_string($profile['providerType'] ?? null)) {
                $types[] = $profile['providerType'];
                $cards   = $cards || ($profile['paymentMethodType'] ?? null) === 'CreditCard';
            }
        }

        $kept = [];

        foreach ($methods as $group) {
            if (!is_array($group)) {
                continue;
            }

            if (($group['checkoutMethod'] ?? null) === 'CreditCard') {
                if ($cards) {
                    $kept[] = $group;
                }

                continue;
            }

            $items = is_array($group['paymentCheckoutMethodItems'] ?? null) ? $group['paymentCheckoutMethodItems'] : [];
            $items = array_filter($items, static function ($item) use ($types): bool {
                $provider = is_array($item) ? ($item['paymentProfile']['paymentProvider']['provider'] ?? null) : null;

                return in_array($provider, $types, true);
            });

            if ($items !== []) {
                $kept[] = ['paymentCheckoutMethodItems' => array_values($items)] + $group;
            }
        }

        return $kept;
    }

    public function onGetPaymentPlugins(Event $event): void
    {
        // Logo shown next to the method name in the checkout payment list.
        // Falls back to the bundled PaymentHood logo when no custom image is set: the one drawn for a white ground, on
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

    /**
     * A buyer's return that J2Commerce turns away before this plugin runs. Without its form token, J2Commerce 6's
     * checkout.confirmPayment takes a return only for the order its session holds, else for an order of the gateway that
     * is not settled yet; a settled one it sends to the checkout (CheckoutController::isGatewayReturnFor). So a buyer whose
     * session ended while paying (a bank's page can take longer than Joomla's 15 minutes), or who came back in another
     * browser, after a payment event had settled the order, never saw its result page, though the order was paid.
     *
     * Joomla routes the request before J2Commerce's controller runs it, and J2Commerce's system plugin imports this group
     * before that, so such a return is taken here: its result page, kept in the session's slot of that order (two returns
     * in two tabs keep two pages), then J2Commerce's confirmation page of the order, which the order's token opens without
     * a session, and which shows the page J2Commerce's own return keeps for it (j2commerce.confirmation_plugin_html): this
     * hook puts the order's own page there when that page is asked for. J2Commerce's own return does nothing more for a
     * settled order, its steps for a payment taken having run when it was. A return J2Commerce takes is left to it, as is
     * any request without the order's proof, and any order in a status not named settled below.
     */
    public function onAfterRoute(Event $event): void
    {
        $app = Factory::getApplication();

        if (!$app->isClient('site') || $app->getInput()->getCmd('option', '') !== 'com_j2commerce') {
            return;
        }

        $input = $app->getInput();

        if ($input->getCmd('view', '') === 'confirmation' && $input->getCmd('task', '') === '') {
            $this->showKeptResultPage();

            return;
        }

        $task    = $input->getCmd('task', '');
        $paction = $input->getString('paction', '');

        // The result page's addresses alone, as the plugin gives them out (buyerPageUrl): the return and the pay action's.
        if (
            !is_string($task) || strtolower($task) !== 'checkout.confirmpayment'
            || $input->getString('orderpayment_type', '') !== $this->_name
            || $input->getMethod() !== 'GET'
            || !in_array($paction, ['', 'display'], true)
        ) {
            return;
        }

        // J2Commerce takes a return while its session holds an order of this payment method.
        $sessionOrder = $app->getUserState('j2commerce.order_id', '');

        if (is_scalar($sessionOrder) && ($this->loadOrder((string) $sessionOrder)->orderpayment_type ?? '') === $this->_name) {
            return;
        }

        // The order of the address, for its buyer only. Without its proof the request is J2Commerce's to turn away, or this
        // plugin's result page's to refuse.
        $orderId = $input->getString('order_id', '');
        $order   = is_string($orderId) ? $this->loadOrder($orderId) : null;

        if (
            $order === null || ($order->orderpayment_type ?? '') !== $this->_name
            || OrderProof::check((string) $order->order_id, (string) ($order->token ?? ''), $this->siteSecret(),
                $input->getString(OrderProof::PARAM, '')) !== OrderProof::VALID
            || self::resultPageSlot((string) $order->order_id) === ''
        ) {
            return;
        }

        // Settled, as J2Commerce turns its return away: paid (the status the settings name for a payment taken), or
        // cancelled (the status the plugin sets where a payment taken was refunded or lost before the order was paid). Any
        // other is J2Commerce's: one that waits for its payment, one whose payment failed (its return may settle them, and
        // J2Commerce's steps for a payment taken follow), and any status the settings do not name.
        $settled = array_diff(
            [(int) $this->params->get('payment_status_success', 1), (int) $this->params->get('payment_status_cancelled', 6)],
            [
                self::J2COMMERCE_STATUS_NEW,
                (int) $this->params->get('payment_status_pending', 4),
                (int) $this->params->get('payment_status_failed', 3),
            ]
        );

        if (!in_array((int) $order->order_state_id, $settled, true)) {
            return;
        }

        $this->log('Return without the order in the session, of an order settled, which J2Commerce turns away: its result'
            . ' page is shown on J2Commerce\'s confirmation page. orderId=' . self::loggedOrderId((string) $order->order_id));

        $app->setUserState(self::resultPageSlot((string) $order->order_id), $this->postPayment((object) []));
        $app->redirect($this->confirmationPageUrl($order));
    }

    /**
     * J2Commerce's confirmation page, before J2Commerce renders it: the result page kept for its order (onAfterRoute), in
     * the slot it reads, and out of the order's own. A page asked for with no page kept is left as J2Commerce's own return
     * set it.
     */
    private function showKeptResultPage(): void
    {
        $app     = Factory::getApplication();
        $orderId = $app->getInput()->getString('order_id', '');
        $slot    = is_string($orderId) ? self::resultPageSlot($orderId) : '';
        $page    = $slot === '' ? null : $app->getUserState($slot);

        if (!is_string($page)) {
            return;
        }

        $app->setUserState('j2commerce.confirmation_plugin_html', $page);
        $app->setUserState($slot, null);
    }

    /** The session's slot of an order's result page; '' for an order id that can name none. */
    private static function resultPageSlot(string $orderId): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $orderId) === 1 ? 'plg_j2commerce_payment_paymenthood.result_' . $orderId : '';
    }

    /** J2Commerce's confirmation page of an order, which the order's token opens without a session (its ConfirmationModel). */
    private function confirmationPageUrl(object $order): string
    {
        $url = 'index.php?option=com_j2commerce&view=confirmation&order_id=' . urlencode((string) $order->order_id)
            . '&token=' . urlencode((string) ($order->token ?? ''));

        // Joomla's router answers null for an address it cannot route (and will throw from Joomla 7): the address as it is.
        try {
            $routed = Route::_($url, false);
        } catch (\Throwable) {
            $routed = null;
        }

        return is_string($routed) && $routed !== '' ? $routed : $url;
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
     * Admin order detail: render a PaymentHood card under the order's payment
     * section, showing the PaymentHood logo + payment id and a button that opens
     * the payment directly in the PaymentHood console. Only renders for orders
     * paid with PaymentHood that already have a payment session.
     *
     * Styling uses J2Commerce's own admin card/Bootstrap classes (no injected
     * CSS); the only inline style is the logo's intrinsic sizing.
     */
    public function onAfterAdminOrderPayment(Event $event): void
    {
        $order = $event->getArguments()[0] ?? null;

        if (!is_object($order) || ($order->orderpayment_type ?? '') !== $this->_name || !$this->hasConnection()) {
            return;
        }

        $orderId = (string) ($order->order_id ?? '');

        if ($orderId === '') {
            return;
        }

        // The PaymentHood payment id is loaded in the browser (skeleton -> value)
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
            . '<img src="' . $logoLight . '" alt="PaymentHood" class="ph-od-logo ph-od-logo--lt">'
            . '<img src="' . $logoDark . '" alt="" aria-hidden="true" class="ph-od-logo ph-od-logo--dk">'
            . '</div>'
            . '<div>'
            . '<div class="fw-bold fs-6">PaymentHood</div>'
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
     * Admin-only JSON endpoint: return the PaymentHood payment id + console URL
     * for an order, used by the order-detail card to fill in after a skeleton.
     */
    private function handleAjaxOrderPaymentInfo(): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);

        // A visitor who is not logged in has a session and a form token of their own in the administrator
        // application too, so the token alone does not make this endpoint the administrator's.
        if (!$this->isBackendUser() || !Session::checkToken('get') || !$this->hasConnection()) {
            echo json_encode(['paymentId' => '']);
            $app->close();
        }

        // The payment recorded on the order, of the app it was made in; else the active app's payment of the order.
        $orderId = $app->getInput()->getString('order_id', '');
        $order   = is_string($orderId) ? $this->loadOrder($orderId) : null;
        $record  = $order === null ? null : self::recordOf($order);

        if ($record === null && $order !== null) {
            $found  = $this->api()->findPaymentByReference((string) $order->order_id);
            $record = $found['outcome'] === ApiClient::FOUND
                ? ['appId' => $this->getActiveCredentials()['app_id'], 'paymentId' => $found['payment']['paymentId']]
                : null;
        }

        if ($record === null) {
            echo json_encode(['paymentId' => '']);
            $app->close();
        }

        // The console opens a payment by its v2 id.
        $paymentId  = $record['paymentId'];
        $consoleUrl = rtrim(self::PANEL_URL, '/') . '/apps/' . rawurlencode($record['appId'])
            . '/payments/' . rawurlencode($paymentId);

        echo json_encode(['paymentId' => $paymentId, 'consoleUrl' => $consoleUrl]);
        $app->close();
    }

    // -----------------------------------------------------------------------
    // Pre / Post payment
    // -----------------------------------------------------------------------

    private function prePayment(array $data): string
    {
        if ($this->needsSetup()) {
            $this->log('Pre-payment requested but plugin is not connected to PaymentHood.', Log::ERROR);

            return $this->renderServiceUnavailable();
        }

        $orderId = (string) ($data['order_id'] ?? '');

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

        // The button names the amount the pay action asks, never another J2Commerce figure.
        $amount = $this->orderAmount($order);

        // The tiles: the console's checkout methods, which have the icons, of only the gateways that v2 lists for the
        // order's currency. Rendered here, so they show without the page's script. None, or a list that can't be read
        // now, leaves the card without a pay button.
        $profiles        = $this->api()->listProfiles($currency);
        $checkoutMethods = $profiles === null || $profiles === []
            ? []
            : self::methodsTaking($this->api()->fetchCheckoutMethods(), $profiles);

        $vars       = new \stdClass();
        $vars->html = $this->buildPaymentMethodSelectionForm(
            $checkoutMethods,
            $profiles ?? [],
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
        $phError = Factory::getApplication()->getInput()->getString('ph_error', '');

        // What the pay action could not do has a card of its own, the order left as it is; but only while the order may
        // still be paid. An address kept since (a reload, a bookmark) shows an order paid or settled since as it is now.
        if (in_array((int) $order->order_state_id, $this->payableStatuses(), true)) {
            switch ($phError) {
                case 'inactive':
                case 'unavailable':
                    return $this->renderServiceUnavailable();
                case 'create_failed':
                    return $this->renderPaymentError($order, 'PAYMENT_ERROR', true);
                case 'retry':
                    return $this->renderPaymentError($order, 'PAYMENT_RETRY', true);
                case 'currency':
                    return $this->renderPaymentError($order, 'CURRENCY', false);
                case 'contact':
                    return $this->renderPaymentError($order, 'CONTACT', false);
            }
        }

        // Best-effort terminal-only status sync (in case the event was missed)
        $read = $this->readPaymentOf($order, 'ReturnFallback', true);

        // An app that takes no payment now can't tell what became of the payment: the buyer is told the store's payments
        // are unavailable, unless the shop has confirmed the order.
        if ($read['outcome'] === ApiClient::INACTIVE && $this->displayStateOf($order, null) !== 'paid') {
            return $this->renderServiceUnavailable();
        }

        return $this->renderResult($order, $read['payment']);
    }

    /**
     * The order's payment as PaymentHood holds it now (paymentOf), applied to the order (applyPayment).
     *
     * @return array{outcome: string, payment: array|null} FOUND with the payment to show; NONE; INACTIVE (the app takes
     *         no payment now); or UNKNOWN where PaymentHood could not tell, or the payment is not the order's own.
     */
    private function readPaymentOf(object $order, string $trigger, bool $terminalOnly): array
    {
        $orderId = (string) $order->order_id;
        $found   = $this->paymentOf($order);

        $this->log($trigger . ': the order\'s payment is ' . $found['outcome'] . '. orderId=' . $orderId);

        if ($found['outcome'] !== ApiClient::FOUND) {
            return ['outcome' => $found['outcome'], 'payment' => null];
        }

        $applied = $this->applyPayment($orderId, (string) $found['payment']['paymentId'], $found['mode'], $trigger,
            $terminalOnly, self::revisionOf($found['payment']));

        if ($applied['result'] === 'other' || $applied['result'] === 'gone') {
            return ['outcome' => ApiClient::UNKNOWN, 'payment' => null];
        }

        // The read under the order's lock where there was one, which is the newer.
        return ['outcome' => ApiClient::FOUND, 'payment' => $applied['payment'] ?? $found['payment']];
    }

    /**
     * The order's payment as PaymentHood holds it now: the one bound to the order, read by its id from the app it was
     * made in (whatever the mode now); else the active app's payment of the order's reference.
     *
     * @return array{outcome: string, payment: array|null, mode: string} FOUND with the payment and its app's mode; NONE;
     *         INACTIVE; or UNKNOWN where it can't be known now (its app no longer connected, no answer, another payment).
     */
    private function paymentOf(object $order): array
    {
        $orderId = (string) $order->order_id;
        $record  = self::recordOf($order);
        $unknown = ['outcome' => ApiClient::UNKNOWN, 'payment' => null, 'mode' => ''];

        if (!$this->hasConnection()) {
            return $unknown;
        }

        if ($record === null) {
            $mode = $this->activeMode();

            return ['mode' => $mode] + $this->api($mode)->findPaymentByReference($orderId);
        }

        $mode = $this->modeOfApp($record['appId']);

        if ($mode === null) {
            $this->log('The order\'s payment was made in an app that is not connected now. orderId=' . $orderId
                . ' appId=' . $record['appId'], Log::WARNING);

            return $unknown;
        }

        $read = $this->api($mode)->getPayment($record['paymentId']);

        if ($read['payment'] !== null && ($read['payment']['referenceId'] ?? null) === $orderId) {
            return ['outcome' => ApiClient::FOUND, 'payment' => $read['payment'], 'mode' => $mode];
        }

        return ['outcome' => $read['inactive'] ? ApiClient::INACTIVE : ApiClient::UNKNOWN] + $unknown;
    }

    /**
     * The result page: the order as its payment left it, which the card shows (displayStateOf), with Continue Payment
     * where its payment is still open to pay.
     */
    private function renderResult(object $order, ?array $payment): string
    {
        $orderId      = (string) $order->order_id;
        $order        = $this->loadOrder($orderId) ?? $order;
        $paymentState = $this->displayStateOf($order, $payment);

        // A payment nobody paid yet takes a new checkout session: its button is the pay action, which makes one.
        $redirectUrl = $payment !== null && ApiClient::isOpen($payment) ? $this->payActionUrl($order) : '';

        $this->log('Result page: payment state=' . $paymentState . ' orderId=' . $orderId);

        $vars                 = new \stdClass();
        $vars->order_id       = $orderId;
        $vars->currency_code  = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));
        $vars->amount         = CurrencyDecimals::display($this->orderAmount($order), $vars->currency_code);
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

    /**
     * The buyer's cancel. Only PaymentHood's word that the order's own payment is unpaid cancels the order: the payment
     * bound to it, read from the app it was made in, else the active app's payment of its reference, found, and in a
     * status that is unpaid. No payment found, an answer that tells nothing, a status this version does not know, a payment
     * that is not the order's own or a write that fails leaves the order as it is, and the buyer sees it as it is.
     */
    private function postPaymentCancel(): string
    {
        // Before anything else: the order of the address, for its buyer only.
        $order   = $this->loadBuyerOrder('cancel');
        $orderId = (string) $order->order_id;
        $state   = (int) $order->order_state_id;
        $found   = $this->paymentOf($order);
        $payment = $found['outcome'] === ApiClient::FOUND ? $found['payment'] : null;
        $status  = $payment['status'] ?? null;

        if (!$this->isAwaitingPayment($state)) {
            $this->log('Cancel: the order is not waiting for payment and is left as it is. orderId=' . $orderId
                . ' state=' . $state);

            return $this->renderResult($order, $payment);
        }

        if ($payment === null) {
            $this->log('Cancel: the order is left as it is - ' . match ($found['outcome']) {
                ApiClient::NONE     => 'PaymentHood has no payment of it',
                ApiClient::INACTIVE => 'its app takes no payment now',
                default             => 'PaymentHood could not be asked about the order\'s payment',
            } . '. orderId=' . $orderId, Log::WARNING);

            return $this->renderResult($order, null);
        }

        // One captured or authorized is never cancelled here: it is applied instead (one taken in full confirms the
        // order), and the result page shows it.
        if (in_array($status, ['captured', 'authorized'], true)) {
            $applied = $this->applyPayment($orderId, (string) $payment['paymentId'], $found['mode'], 'Cancel', false,
                self::revisionOf($payment));

            return $this->renderResult($order, in_array($applied['result'], ['other', 'gone'], true) ? null
                : ($applied['payment'] ?? $payment));
        }

        if (!in_array($status, ['created', 'pending', 'failed', 'canceled', 'expired'], true)) {
            $this->log('Cancel: the payment\'s status is none this version knows, so the order is left as it is. orderId='
                . $orderId, Log::WARNING);

            return $this->renderResult($order, null);
        }

        $cancelled = (int) $this->params->get('payment_status_cancelled', 6);
        $appId     = $this->connection()[$found['mode'] . '_app_id'];
        $paymentId = (string) $payment['paymentId'];

        // Judged again on the order's row under its lock: one that holds another payment, or that a payment confirmed
        // meanwhile, is left as it is.
        $result = $this->changeOrder($orderId, function (object $fresh) use ($cancelled, $appId, $paymentId): ?array {
            if (!$this->mayTake($fresh, $appId, $paymentId, 'Cancel')) {
                return ['result' => 'other'];
            }

            if (!$this->isAwaitingPayment((int) $fresh->order_state_id)) {
                return null;
            }

            $fresh->order_state_id = $cancelled;

            return [
                'result'  => 'changed',
                'store'   => true,
                'comment' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_ORDER_HISTORY_CANCELLED'),
            ];
        });

        if ($result !== 'changed') {
            return $this->renderResult($order, $result === 'other' ? null : $payment);
        }

        $vars          = new \stdClass();
        $vars->message = Text::_($this->params->get('oncancelpayment', 'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CANCELLED_BY_BUYER'));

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

    /**
     * A payment event of PaymentHood's (merchant API v2): a CloudEvent that tells that a payment changed. The payment is
     * then read back from PaymentHood, and the order its reference names is settled from what it says (applyPayment): an
     * event tells that something changed, the payment tells what.
     *
     * Nothing of a request is read before its bearer token is one of the connected apps' own, nothing of its body is acted
     * on before that app's signature (Standard Webhooks) is checked, and the event must name that same app as its source.
     * The live app's events act whichever mode the shop is in, so a switch of the mode strands no payment; the sandbox
     * app's only while the shop is in sandbox mode, so a test payment never settles an order of a live shop.
     *
     * The answer is 2xx for an event taken, and for one the shop will never act on (a payment it does not have, an order
     * that is not there), logged as skipped: PaymentHood sends any other again, a live shop's for 10 days. 4xx is for one
     * refused (no token of the shop's, no valid signature, no event), 5xx for one that may be taken later. The log says
     * why, never with a token, a secret, a header's value or the body.
     */
    private function handleWebhook(): void
    {
        $this->log('Webhook received.');

        // A connection that can't be read now may be later: PaymentHood sends the event again.
        $connection = $this->connection();

        if ($this->connectionUnreadable) {
            http_response_code(500);
            $this->log('Webhook not taken - the stored connection could not be read.', Log::ERROR);
            return;
        }

        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers    = getallheaders() ?: [];
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        $receivedToken = stripos($authHeader, 'Bearer ') === 0 ? substr($authHeader, 7) : '';
        $mode          = null;

        // Each connected app's token is compared, the one that matches too, so the time taken tells nothing of which.
        foreach (['sandbox', 'live'] as $candidate) {
            $token = $connection[$candidate . '_webhook_secret'];

            if ($this->isConnected($candidate) && $token !== '' && hash_equals($token, $receivedToken)) {
                $mode = $candidate;
            }
        }

        if ($mode === null) {
            http_response_code(401);
            // The length and the header's presence alone: they show a proxy that strips the header.
            $this->log('Webhook rejected - invalid token. receivedLen=' . strlen($receivedToken)
                . ' authHeaderPresent=' . ($authHeader !== '' ? 'yes' : 'NO'), Log::WARNING);
            return;
        }

        // The body exactly as it came, as the signature is over these bytes, and no more of it than an event can be.
        $rawBody = file_get_contents('php://input', false, null, 0, self::MAX_EVENT_BYTES + 1);
        $rawBody = is_string($rawBody) ? $rawBody : '';

        if (strlen($rawBody) > self::MAX_EVENT_BYTES) {
            http_response_code(413);
            $this->log('Webhook rejected - a body larger than ' . self::MAX_EVENT_BYTES . ' bytes.', Log::WARNING);
            return;
        }

        $event = json_decode($rawBody, true);

        if (!is_array($event) || !is_string($event['source'] ?? null)) {
            http_response_code(400);
            $this->log('Webhook rejected - not an event.', Log::WARNING);
            return;
        }

        if ($this->modeOfSource($event['source']) !== $mode) {
            http_response_code(401);
            $this->log('Webhook rejected - the event names another app than the ' . $mode . ' app, whose token it carries.',
                Log::WARNING);
            return;
        }

        if (!$this->checkWebhookSignature($connection[$mode . '_webhook_signing_secret'], $rawBody, $mode)) {
            http_response_code(401);
            return;
        }

        $type = $event['type'] ?? null;

        if (!is_string($type) || $type === '') {
            http_response_code(400);
            $this->log('Webhook rejected - the event has no type.', Log::WARNING);
            return;
        }

        // A test event shows the subscription works; a type this version does not act on is passed over, as PaymentHood
        // asks, since more will come; and so is the sandbox app's event while the shop is live.
        $ignored = match (true) {
            $type === 'test'                                         => 'a test event',
            $type !== 'payment.updated'                              => 'an event of a type this version does not act on',
            $mode === 'sandbox' && $this->activeMode() !== 'sandbox' => 'an event of the sandbox app while the shop is live',
            default                                                  => '',
        };

        if ($ignored !== '') {
            http_response_code(200);
            $this->log('Webhook: ' . $ignored . ', nothing to do. app=' . $mode);
            echo json_encode(['received' => true]);
            return;
        }

        $data      = is_array($event['data'] ?? null) ? $event['data'] : [];
        $paymentId = is_string($data['paymentId'] ?? null) ? $data['paymentId'] : '';

        if ($paymentId === '') {
            http_response_code(400);
            $this->log('Webhook rejected - the event names no payment.', Log::WARNING);
            return;
        }

        // Never the event for the payment's state: the payment as PaymentHood holds it, read with the same app's key, for
        // the order its reference names (and read again under that order's lock, by applyPayment). One it does not have
        // can never be taken: answered 200, skipped, as any other answer is only sent again (for 10 days, mailed to the
        // owners). An answer that is not that payment, names no reference, or has a status this version does not know, may
        // be later.
        $read    = $this->api($mode)->getPayment($paymentId);
        $payment = $read['payment'];
        $orderId = is_string($payment['referenceId'] ?? null) ? $payment['referenceId'] : '';

        if ($payment === null && $read['status'] === 404) {
            http_response_code(200);
            $this->log('Webhook skipped - the payment the event names is none of the ' . $mode . ' app\'s shop (HTTP 404).'
                . ' paymentId=' . $paymentId, Log::WARNING);
            echo json_encode(['received' => true, 'result' => 'skipped']);
            return;
        }

        if ($payment === null || $orderId === '') {
            http_response_code(502);
            $this->log('Webhook not taken - the payment could not be read (HTTP ' . $read['status']
                . ($payment !== null ? ', no reference' : '') . '). paymentId=' . $paymentId, Log::ERROR);
            return;
        }

        if (self::stateOf($payment) === 'unknown') {
            http_response_code(502);
            $this->log('Webhook not taken - the payment\'s status is none this version knows. paymentId=' . $paymentId,
                Log::WARNING);
            return;
        }

        // The newest revision seen of the payment, the event's or this read's: the read under the order's lock must be no
        // older, or the event comes again.
        $eventRevision = self::revisionOf(['revision' => $data['revision'] ?? null]);
        $readRevision  = self::revisionOf($payment);
        $seen          = self::isOlderRevision($readRevision, $eventRevision) || $readRevision === '' ? $eventRevision : $readRevision;

        $result = $this->applyPayment($orderId, $paymentId, $mode, 'Webhook process', false, $seen)['result'];

        // An order that is not there (deleted since, or never this shop's), or a payment PaymentHood no longer has, is never
        // to be taken: 200, skipped.
        if ($result === 'missing' || $result === 'gone') {
            http_response_code(200);
            $this->log('Webhook skipped - ' . ($result === 'missing' ? 'the payment\'s reference names no order'
                : 'PaymentHood no longer has the payment') . '. paymentId=' . $paymentId . ' orderId=' . self::loggedOrderId($orderId),
                Log::WARNING);
            echo json_encode(['received' => true, 'result' => 'skipped']);
            return;
        }

        // An order that could not be written, or a payment that could not be read again or told nothing then, may be
        // later: PaymentHood sends the event again.
        if ($result === 'failed' || $result === 'unknown') {
            http_response_code($result === 'failed' ? 500 : 502);
            $this->log('Webhook not taken - ' . ($result === 'failed' ? 'the order could not be written'
                : 'the payment told nothing for sure under the order\'s lock') . '. paymentId=' . $paymentId, Log::WARNING);
            return;
        }

        http_response_code(200);
        echo json_encode([
            'received' => true,
            'order_id' => $orderId,
            'result'   => $result,
        ]);
    }

    /**
     * The mode of the app an event's source names ("/v2/apps/{appId}"): one of the connected project's two, connected
     * with a key of the merchant API v2. Null for any other source.
     */
    private function modeOfSource(mixed $source): ?string
    {
        if (!is_string($source) || preg_match('~^/v2/apps/([^/?#]+)$~D', $source, $match) !== 1) {
            return null;
        }

        foreach (['sandbox', 'live'] as $mode) {
            if ($this->isConnected($mode) && hash_equals($this->connection()[$mode . '_app_id'], $match[1])) {
                return $mode;
            }
        }

        return null;
    }

    /**
     * True when the event carries PaymentHood's signature (Standard Webhooks), made with the signing secret of the app
     * whose token it carried. A connect of this version always stores the secret: an event is never taken unsigned.
     *
     * A refusal's log line has the reason alone, and for an event outside the time window the clock difference: never
     * the secret, a header's value or the body.
     */
    private function checkWebhookSignature(string $signingSecret, string $rawBody, string $mode): bool
    {
        if ($signingSecret === '') {
            $this->log('Webhook rejected - signature unverifiable: no signing secret is stored for the ' . $mode . ' app.'
                . ' Connecting again (Connect to another project, the same project) fetches it.', Log::WARNING);

            return false;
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
            WebhookSignature::MISMATCH       => '. A signing secret rotated at the PaymentHood console makes every event'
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
                // PaymentHood's payment events. Authenticated inside
                // handleWebhook() by its bearer token and PaymentHood's signature -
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
        $state   = (int) $order->order_state_id;

        // Not connected, or its connection unreadable now: a card the buyer may come back to. Never the cancel page,
        // which would cancel the order.
        if ($this->needsSetup() || $this->siteUrl() === '') {
            $this->log('Pay aborted - the shop is not connected to PaymentHood. orderId=' . $orderId, Log::WARNING);
            $this->jsRedirect($this->buyerPageUrl($order, 'display', 'unavailable'));
        }

        // An order paid already, or settled otherwise, is not paid again: its result page shows it.
        if (!in_array($state, $this->payableStatuses(), true)) {
            $this->log('Pay: the order is not open to pay, so no payment is started. orderId=' . $orderId . ' state=' . $state);
            $this->jsRedirect($this->buyerPageUrl($order, 'display'));
        }

        $amount   = $this->orderAmount($order);
        $currency = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? 'USD'));

        // Where PaymentHood sends the buyer back: the result page, with the order's proof in its address. (The events
        // go to the site's one address, which the connect gave PaymentHood.)
        $start = $this->api()->startCheckout($order, $amount, $currency, $this->buyerPageUrl($order));

        // Paid already: the result page shows it. An order is paid with one payment, so one that ended unpaid, or one of
        // another amount (a total edited since), is the store's to finish. An outcome that is not sure (no answer, a lost
        // session) is never shown as an end: the buyer may try again.
        $phError = match ($start['outcome']) {
            ApiClient::REDIRECT => null,
            ApiClient::NOT_OPEN => is_array($start['payment'])
                && in_array(self::stateOf($start['payment']), ['failed', 'canceled', 'expired'], true) ? 'contact' : '',
            ApiClient::INACTIVE => 'inactive',
            ApiClient::CURRENCY => 'currency',
            ApiClient::CONTACT  => 'contact',
            ApiClient::REFUSED  => 'create_failed',
            default             => 'retry',
        };

        // The order's payment, made or found, is bound to the order (takePayment), so events and returns of any other
        // payment do nothing. An order that holds another payment, or another gateway's transaction, is never sent to pay
        // this one; nor is any buyer before the binding is written.
        if ($start['payment'] !== null) {
            $taken = $this->takePayment($orderId, $start['payment'], $start['outcome'] === ApiClient::REDIRECT);

            if ($taken === 'other') {
                $phError = 'contact';
            } elseif ($taken !== 'bound' && $phError === null) {
                $phError = 'retry';
            }
        }

        if ($phError !== null) {
            $this->jsRedirect($this->buyerPageUrl($order, 'display', $phError));
        }

        $this->jsRedirect($start['url']);
    }

    /**
     * The statuses an order may be paid in: J2Commerce's New, the pending status, and, for a buyer who comes back to pay,
     * the failed and the cancelled ones (a payment taken then confirms it). Never one paid, shipped or settled otherwise.
     *
     * @return int[]
     */
    private function payableStatuses(): array
    {
        $statuses = [
            self::J2COMMERCE_STATUS_NEW,
            (int) $this->params->get('payment_status_pending', 4),
            (int) $this->params->get('payment_status_failed', 3),
            (int) $this->params->get('payment_status_cancelled', 6),
        ];

        // Settings that name the paid status for one of these too never let a paid order be paid again.
        return array_values(array_diff($statuses, [(int) $this->params->get('payment_status_success', 1)]));
    }

    // -----------------------------------------------------------------------
    // Connecting the shop to a PaymentHood project (administrator only)
    //
    // com_ajax has no access control of its own: it runs in the site and in the
    // administrator application, and for a visitor who is not logged in too. So
    // each of the three actions first makes sure of who asks (isConnectAdmin).
    // -----------------------------------------------------------------------

    /**
     * Start of a connect: the administrator pressed Connect, or "Connect to another project", on the settings page.
     *
     * A POST with Joomla's form token. It makes the state and the code verifier, keeps them in the administrator's
     * session as the pending connect, and sends the browser to the PaymentHood console with the verifier's challenge.
     * The form token goes to this request alone, and the verifier leaves the server only in the callback's own call
     * to PaymentHood.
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

        // Where PaymentHood sends the browser back: the callback in the shop's own administrator. It is built from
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

        // One pending connect at a time: a new start takes the place of an older one. It keeps the site's public address
        // as it is now, which the connect gives PaymentHood and the shop's buyer pages use from then on: an https
        // live_site where configuration.php has one, else the site's root as this administrator's own request reached it.
        $app->getSession()->set(self::PENDING_CONNECT_KEY, [
            'state'         => $state,
            'code_verifier' => $codeVerifier,
            'user_id'       => $userId,
            'created'       => time(),
            'site_url'      => $this->configuredSiteUrl() !== '' ? $this->configuredSiteUrl() : Uri::root(),
        ]);

        $this->log('Connect: started. userId=' . $userId);

        // apiVersion=2: the console makes the code for keys of the merchant API v2, which alone this version calls. The
        // store's currency: where no gateway of the project's sandbox app takes it, the connect adds the Test provider in
        // it, so a test order works at once in any currency, as in USD.
        $currency = $this->storeCurrency();
        $app->redirect(
            self::PANEL_URL . '/connect?returnUrl=' . urlencode($returnUrl . '&paymenthood_state=' . $state)
            . '&codeChallenge=' . $codeChallenge . '&apiVersion=2'
            . ($currency !== '' ? '&currency=' . $currency : '')
        );
    }

    /**
     * End of a connect: PaymentHood sent the browser back with the project the merchant chose and a code for it.
     *
     * The checks are made in this order, and each one that fails ends the request with nothing stored. The connection
     * is stored whole, in one statement, and only after PaymentHood has answered with both apps of the project; the keys
     * of a connection it replaces are retired once it is stored (retireConnection).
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

        // 2. A pending connect in this session, started by this user, not older than 15 minutes, with the site's address
        //    of its start.
        if (
            !is_array($pending)
            || (int) ($pending['user_id'] ?? 0) !== (int) $app->getIdentity()->id
            || time() - (int) ($pending['created'] ?? 0) > self::PENDING_CONNECT_LIFETIME
            || !is_string($pending['site_url'] ?? null) || $pending['site_url'] === ''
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
        // is looked at and before PaymentHood is called, so the same address cannot be used a second time.
        $codeVerifier = (string) ($pending['code_verifier'] ?? '');
        $siteUrl      = $pending['site_url'];
        $session->remove(self::PENDING_CONNECT_KEY);

        if ($this->getConnectParameter('error') !== '') {
            $this->log('Connect: cancelled at the PaymentHood console.');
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
        $connection = $result['status'] === 200 ? $this->buildConnection($projectId, $result['answer'], $siteUrl) : null;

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

        // Everything of the connection at once, in place of the project that was connected before, which is read just
        // before, with no call between, so the keys retired below are the ones this store takes the place of. The sandbox
        // switch is a setting of the shop and is left as it is.
        try {
            $replaced = $this->connectionStore()->load();
            $this->connectionStore()->save($connection);
        } catch (\Throwable $e) {
            // Only the kind of the error is logged: a database error's text can quote the statement, which holds the keys.
            // The connection before stays as it is, working: none of its keys is retired.
            $this->log('Connect: the connection could not be stored (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_STORE_ERROR'), 'error');
        }

        $this->log('Connect: connected. projectId=' . $connection['project_id']
            . ' liveAppId=' . $connection['live_app_id'] . ' sandboxAppId=' . $connection['sandbox_app_id']);

        // The keys of the connection it replaced are retired, as a disconnect retires them, before the new shops are
        // subscribed; a warning for each that PaymentHood did not confirm goes with the connect's own result.
        $warnings = $this->retireConnection($api, 'Connect: the old', $replaced, $connection);

        // Each app's shop is told where to post its payment events, the site's one address, and the token they carry.
        // One that is not told takes no events, and its app takes no payments (needsSetup) until the shop connects again:
        // the connect is not finished, and the administrator is told so. Which were told is stored with the connection,
        // which was stored first, so no event is ever sent with a token the shop does not hold.
        $failed = [];

        foreach (['sandbox', 'live'] as $mode) {
            $status = $api->subscribeEvents(
                $connection[$mode . '_app_id'],
                $connection[$mode . '_shop_id'],
                $connection[$mode . '_token'],
                $connection['site_url'] . self::EVENTS_ADDRESS,
                $connection[$mode . '_webhook_secret']
            );

            $connection[$mode . '_subscribed'] = $status >= 200 && $status < 300 ? '1' : '';

            if ($connection[$mode . '_subscribed'] === '') {
                $failed[] = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_' . strtoupper($mode));
                $this->log('Connect: the ' . $mode . ' app\'s payment events could not be subscribed (HTTP ' . $status
                    . '); the shop must connect again. appId=' . $connection[$mode . '_app_id'], Log::ERROR);
            }
        }

        try {
            $this->connectionStore()->save($connection);
        } catch (\Throwable $e) {
            $this->log('Connect: the subscriptions could not be stored (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_UNFINISHED'), 'error', $warnings);
        }

        if ($failed !== []) {
            $this->endConnectRequest(Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED',
                implode(', ', $failed)), 'error', $warnings);
        }

        $this->endConnectRequest(
            Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_SUCCESS',
                htmlspecialchars($connection['project_name'], ENT_QUOTES, 'UTF-8')
            ),
            'message',
            $warnings
        );
    }

    /**
     * Disconnect: a POST with Joomla's form token. The connection is read once, at the start, and every call is made with
     * that reading: for each key of the merchant API v2 it holds, its app's shop is told to send its events no more, then
     * the key is retired at PaymentHood (retireConnection), as far as PaymentHood can be told (a disconnect never fails for
     * it). Then the stored connection is removed, whole, where it is still that one: the shop then takes no PaymentHood
     * payments until it is connected again. A connect finished while the calls were on their way is kept, and the
     * administrator told so. What PaymentHood did not confirm (a key retired, events stopped) is told too, with where in
     * the console to see to it.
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

        // Read here, past the request's cache, before any call: the one connection every call below acts on.
        try {
            $connection = $this->connectionStore()->load();
        } catch (\Throwable $e) {
            $this->log('Disconnect: the connection could not be read (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_ERROR'), 'error');
        }

        $warnings = $this->retireConnection($this->api(), 'Disconnect: the', $connection, null);

        try {
            $removed = $this->connectionStore()->clearIfStill($connection);
        } catch (\Throwable $e) {
            $this->log('Disconnect: the connection could not be removed (' . get_class($e) . ').', Log::ERROR);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_ERROR'), 'error', $warnings);
        }

        // A connect that was started and not finished must not bring a connection back after this.
        $app->getSession()->remove(self::PENDING_CONNECT_KEY);

        if (!$removed) {
            $this->log('Disconnect: the shop was connected again meanwhile, so that connection is kept. projectId='
                . $connection['project_id'] . ' userId=' . (int) $app->getIdentity()->id, Log::WARNING);
            $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_NEWER_KEPT'), 'warning', $warnings);
        }

        $this->log('Disconnected. projectId=' . $connection['project_id'] . ' userId=' . (int) $app->getIdentity()->id);
        $this->endConnectRequest(Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_SUCCESS'), 'message', $warnings);
    }

    /**
     * Retire a connection the shop forgets, by a disconnect, or by a connect in its place (another project, or the same
     * one again): for each key of the merchant API v2 it holds, in either place, its app's shop is told to send its events
     * no more, with that key, then the key is retired at PaymentHood with itself. Which keys are sent, and the mode each is
     * named by (its own prefix's, whatever place it is in), is settled before any call; a token of v1 is never sent. A
     * connect's new connection keeps its own: a shop of it is not ended (its new subscription replaces the old one, and
     * ending it first would lose the events in between), and a key of it is not retired.
     *
     * Each app has one line in the log: its events' and its key's outcome, each with its HTTP status, never anything of an
     * answer. For each that PaymentHood did not confirm, the administrator gets a warning, with the app's shop page in the
     * console, or the console's apps where the app's or the shop's id is not held.
     *
     * @param string                     $subject     What the log line starts with: "Disconnect: the", "Connect: the old".
     * @param array<string, string>      $connection  The connection forgotten, as read before any call.
     * @param array<string, string>|null $replacement The connect's new connection, stored in its place; null for a
     *                                                disconnect.
     *
     * @return string[] The warnings.
     */
    private function retireConnection(ApiClient $api, string $subject, array $connection, ?array $replacement): array
    {
        $apps = [];

        foreach (['sandbox', 'live'] as $place) {
            $key = $connection[$place . '_token'];

            if (!ApiClient::isKey($key)) {
                continue;
            }

            $appId  = $connection[$place . '_app_id'];
            $shopId = $connection[$place . '_shop_id'];

            $apps[] = [
                'mode'     => ApiClient::isKey($key, 'live') ? 'live' : 'sandbox',
                'appId'    => $appId,
                'shopId'   => $shopId,
                'key'      => $key,
                'keepShop' => $replacement !== null && $appId !== '' && $shopId !== ''
                    && $appId === $replacement[$place . '_app_id'] && $shopId === $replacement[$place . '_shop_id'],
                'keepKey'  => $replacement !== null && in_array($key, [$replacement['sandbox_token'], $replacement['live_token']], true),
            ];
        }

        $warnings = [];

        foreach ($apps as $app) {
            $events = match (true) {
                $app['keepShop']       => ['kept (the new connection\'s)', true],
                $app['appId'] === ''   => ['no_app_id', false],
                $app['shopId'] === ''  => ['no_shop_id', false],
                default                => self::retireOutcome($api->endEvents($app['appId'], $app['shopId'], $app['key']), 'stopped'),
            };
            $key    = $app['keepKey'] ? ['kept (the new connection\'s)', true]
                : self::retireOutcome($api->retireKey($app['key']), 'retired', 204);

            $this->log($subject . ' ' . $app['mode'] . ' app\'s events: ' . $events[0] . '; its key: ' . $key[0] . '. appId='
                . $app['appId'], $events[1] && $key[1] ? Log::INFO : Log::WARNING);

            $page = $app['appId'] !== '' && $app['shopId'] !== ''
                ? self::PANEL_URL . '/apps/' . rawurlencode($app['appId']) . '/shops/' . rawurlencode($app['shopId'])
                : self::PANEL_URL . '/apps';

            foreach (['EVENTS' => $events[1], 'KEY' => $key[1]] as $what => $confirmed) {
                if (!$confirmed) {
                    $warnings[] = Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RETIRE_' . $what . '_UNCONFIRMED',
                        Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_' . strtoupper($app['mode'])),
                        htmlspecialchars($page, ENT_QUOTES, 'UTF-8'));
                }
            }
        }

        return $warnings;
    }

    /**
     * What a call of a retirement came to, in the log's words: the outcome asked for where its status says so (a 2xx, or
     * the one status given), else why not, with the status where one came.
     *
     * @return array{0: string, 1: bool} The words, and whether PaymentHood confirmed it.
     */
    private static function retireOutcome(int $status, string $done, ?int $doneStatus = null): array
    {
        $confirmed = $doneStatus === null ? $status >= 200 && $status < 300 : $status === $doneStatus;

        return match (true) {
            $confirmed      => [$done . ' (HTTP ' . $status . ')', true],
            $status === 0   => ['unreachable', false],
            $status === 401 => ['refused (HTTP 401)', false],
            default         => ['unexpected_status (HTTP ' . $status . ')', false],
        };
    }

    /**
     * The connection to store, made of PaymentHood's answer to a connect and the site's public address its start kept.
     * Null unless the answer is whole: the project that was asked for, with exactly one live app and one sandbox app, each
     * with its id, its shop, its key of the merchant API v2 and its shop's signing secret. No app is subscribed to its
     * events yet.
     *
     * @return array<string, string>|null Every one of ConnectionStore::FIELDS.
     */
    private function buildConnection(string $projectId, mixed $answer, string $siteUrl): ?array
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
            'project_id'         => $answer['projectId'],
            'project_name'       => is_string($answer['projectName'] ?? null) ? $answer['projectName'] : '',
            // The site's public address, which the shop gives out for itself from now on, never a later request's host.
            'site_url'           => $siteUrl,
            'sandbox_subscribed' => '',
            'live_subscribed'    => '',
        ];

        foreach ($answer['apps'] as $app) {
            if (!is_array($app) || !is_bool($app['isSandbox'] ?? null)) {
                return null;
            }

            $mode   = $app['isSandbox'] ? 'sandbox' : 'live';
            $appId  = $app['appId'] ?? null;
            $shopId = $app['shopId'] ?? null;
            $key    = $app['apiKey'] ?? null;
            $secret = $app['webhookSigningSecret'] ?? null;

            // A second app of the same kind, the other app's id, or an app without its id, its shop, a key of the merchant
            // API v2 of its own mode or its signing secret, makes the whole answer worthless: a token of v1, or a live
            // key in the sandbox app's place, is never stored.
            if (
                isset($connection[$mode . '_app_id'])
                || !is_string($appId) || $appId === ''
                || ($connection[($mode === 'sandbox' ? 'live' : 'sandbox') . '_app_id'] ?? null) === $appId
                || !is_string($shopId) || $shopId === ''
                || !is_string($key) || !ApiClient::isKey($key, $mode)
                || !is_string($secret) || $secret === ''
            ) {
                return null;
            }

            $connection[$mode . '_app_id']                 = $appId;
            $connection[$mode . '_token']                  = $key;
            $connection[$mode . '_shop_id']                = $shopId;
            $connection[$mode . '_webhook_signing_secret'] = $secret;

            // The plugin's own token, which the app's events carry. A new one is made at every connect, so a
            // project's apps are never given the token that was made for another project's.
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
     * message, and after it each warning. Nothing of the request's own address is kept, so no state or code stays in the
     * address bar.
     *
     * @param string[] $warnings
     */
    private function endConnectRequest(string $message, string $type, array $warnings = []): never
    {
        $app = Factory::getApplication();
        $app->enqueueMessage($message, $type);

        foreach ($warnings as $warning) {
            $app->enqueueMessage($warning, 'warning');
        }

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

    /** PaymentHood sends a browser back only to an https address, or to http on localhost or 127.0.0.1. */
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
// (a PaymentHood API call - a few seconds) before redirecting to PaymentHood;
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

// Full-page loader while the PaymentHood payment card loads into the confirm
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

    /** The mode of the app that takes the shop's payments: the sandbox switch of the settings. */
    private function activeMode(): string
    {
        return (int) $this->params->get('sandbox', 1) === 1 ? 'sandbox' : 'live';
    }

    /** Return the active app_id + token (its key) based on sandbox/live mode. */
    private function getActiveCredentials(): array
    {
        $mode       = $this->activeMode();
        $connection = $this->connection();

        return [
            'app_id' => $connection[$mode . '_app_id'],
            'token'  => $connection[$mode . '_token'],
        ];
    }

    /**
     * True when the app of the mode is connected with a key of the merchant API v2 of that mode (ph_sandbox_..., ph_live_
     * ...). One an earlier version connected holds a token of v1, which is never sent: it counts as not connected.
     */
    private function isConnected(string $mode): bool
    {
        $connection = $this->connection();

        return $connection[$mode . '_app_id'] !== '' && ApiClient::isKey($connection[$mode . '_token'], $mode);
    }

    /**
     * The stored connection to a PaymentHood project, read once per request. Every value is '' when the shop is not
     * connected, and when the connection cannot be read (connectionUnreadable): the plugin then takes no payments.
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
                $this->projectConnection    = array_fill_keys(ConnectionStore::FIELDS, '');
                $this->connectionUnreadable = true;
            }
        }

        return $this->projectConnection;
    }

    /**
     * The site's public address, the start of every address the shop gives out for its buyers' pages: the one the connect
     * gave PaymentHood for its events (see handleAjaxConnect). Never the host of the request at hand, which its sender
     * chooses; and a live_site changed since is taken at the next connect, which subscribes the events there too, so
     * the two never part.
     */
    private function siteUrl(): string
    {
        return $this->connection()['site_url'];
    }

    /** configuration.php's live_site, ending in a slash, where it is an https address; '' for none or any other. */
    private function configuredSiteUrl(): string
    {
        $liveSite = Factory::getApplication()->get('live_site', '');
        $liveSite = is_string($liveSite) ? trim($liveSite) : '';

        return strtolower((string) parse_url($liveSite, PHP_URL_SCHEME)) === 'https'
            && (string) parse_url($liveSite, PHP_URL_HOST) !== ''
            ? rtrim($liveSite, '/') . '/'
            : '';
    }

    private function connectionStore(): ConnectionStore
    {
        return new ConnectionStore($this->getDatabase());
    }

    /** Whether both apps of the project are connected with their keys of the merchant API v2: what a payment's read needs. */
    private function hasConnection(): bool
    {
        return $this->isConnected('sandbox') && $this->isConnected('live');
    }

    /**
     * Whether the shop takes no new payments: it has no whole connection, or the active app's shop is not subscribed to
     * its payment events (a connect whose subscription failed, until the next), whose payments would never be confirmed.
     */
    private function needsSetup(): bool
    {
        return !$this->hasConnection() || $this->connection()[$this->activeMode() . '_subscribed'] !== '1';
    }

    /** The mode of a connected app by its id: the app a payment bound to an order was made in. Null for any other. */
    private function modeOfApp(string $appId): ?string
    {
        foreach (['sandbox', 'live'] as $mode) {
            if ($appId !== '' && $this->isConnected($mode) && $this->connection()[$mode . '_app_id'] === $appId) {
                return $mode;
            }
        }

        return null;
    }

    /** Build an API client for an app: the active mode's, or the one named (an event's). */
    private function api(?string $mode = null): ApiClient
    {
        $mode       ??= $this->activeMode();
        $connection = $this->connection();

        return new ApiClient(
            self::PAYMENT_APP_API_URL,
            self::PAYMENT_API_URL,
            $connection[$mode . '_app_id'],
            $connection[$mode . '_token'],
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
     * carries its proof, on the site's public address (siteUrl), never the host the request named.
     */
    private function buyerPageUrl(object $order, string $paction = '', string $phError = ''): string
    {
        return $this->siteUrl()
            . 'index.php?option=com_j2commerce&task=checkout.confirmPayment'
            . '&orderpayment_type=' . $this->_name
            . ($paction !== '' ? '&paction=' . $paction : '')
            . '&order_id=' . urlencode((string) $order->order_id)
            . ($phError !== '' ? '&ph_error=' . $phError : '')
            . '&' . OrderProof::PARAM . '=' . $this->orderProof($order);
    }

    /**
     * The address of the pay action for an order (the pre-payment card's button and the retry), with its proof, on the
     * site's public address too.
     */
    private function payActionUrl(object $order): string
    {
        return $this->siteUrl()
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
     * A payment of the merchant API v2 in the words its order is changed by (applyPayment), the spec's mapping put onto
     * J2Commerce's statuses: 'paid' captured and ready to fulfil; 'refunded' refunded in whole; 'lost' its dispute lost;
     * 'noted' a part refunded or a dispute open, and 'held' captured but held back otherwise (a review, a refund on its
     * way, an outcome not known yet), which change no status and which the order's history notes; 'failed', 'canceled' or
     * 'expired', ended unpaid; 'pending', not paid yet; and 'unknown' for a status this version does not know, which does
     * nothing.
     *
     * A refund is told whole only against the captured amount, in its currency: never against the payment's amount.
     */
    private static function stateOf(array $payment): string
    {
        $status = $payment['status'] ?? null;

        if ($status === 'captured') {
            $captured = is_array($payment['capturedAmount'] ?? null) ? $payment['capturedAmount'] : null;
            $refund   = is_array($payment['refundedAmount'] ?? null) ? $payment['refundedAmount'] : null;
            $refunded = ApiClient::minorUnits($refund) ?? 0;
            $whole    = $captured !== null && ApiClient::minorUnits($captured) !== null && $refunded >= ApiClient::minorUnits($captured)
                && ($refund['currency'] ?? null) === ($captured['currency'] ?? null);
            $dispute  = is_array($payment['dispute'] ?? null) ? ($payment['dispute']['status'] ?? null) : null;

            return match (true) {
                $refunded > 0 && $whole                             => 'refunded',
                $dispute === 'lost'                                 => 'lost',
                $refunded > 0 || $dispute === 'open'                => 'noted',
                ($payment['readyForFulfillment'] ?? false) === true => 'paid',
                default                                             => 'held',
            };
        }

        return match ($status) {
            'created', 'pending', 'authorized' => 'pending',
            'failed', 'canceled', 'expired'    => $status,
            default                            => 'unknown',
        };
    }

    /**
     * A payment's state in a line: kept on the order (transaction_status) and written in its history. It names what was
     * captured, refunded and disputed (with the dispute's reason) and what holds the payment back, so a read that shows
     * several of them at once is told whole. Each value is PaymentHood's words alone; an amount is never cut, and the
     * dispute's reason, then the operation's name, give way to keep the line within 255 bytes, so the line is not cut and
     * is its own key (noteKeyOf()): what it shows is what is told again.
     */
    private static function summaryOf(array $payment): string
    {
        $status = self::told($payment['status'] ?? null, 10);
        $status = $status !== '' ? $status : 'unknown';

        // A refund of nothing is no refund.
        $refunded = (ApiClient::minorUnits($payment['refundedAmount'] ?? null) ?? 0) > 0;

        // A capture held back for none of the reasons below is said to be, so the line never reads as paid.
        $named = $refunded || in_array($payment['dispute']['status'] ?? null, ['open', 'lost'], true)
            || ($payment['review']['status'] ?? null) === 'held' || is_string($payment['pendingOperation'] ?? null)
            || ($payment['lastOperationResult'] ?? null) === 'unknown';

        $line = static function (string $reason, string $operation) use ($payment, $status, $refunded, $named): string {
            // A monetary value is never cut.
            $money = static fn (array $money): string => self::told($money['value'] ?? null, 255) . ' ' . self::told($money['currency'] ?? null, 255);
            $parts = [$status];

            // What was captured goes with its status ("captured 25.00 USD"), so a refund or a dispute is told beside it.
            if (is_array($payment['capturedAmount'] ?? null)) {
                $captured = $money($payment['capturedAmount']);
                $parts[0] = $status === 'captured' ? $status . ' ' . $captured : $status . ', captured ' . $captured;
            }

            if ($refunded) {
                $parts[] = 'refunded ' . $money($payment['refundedAmount']);
            }

            if (is_array($payment['dispute'] ?? null)) {
                $parts[] = 'dispute ' . self::told($payment['dispute']['status'] ?? null, 6) . ($reason !== '' ? ', reason ' . $reason : '');
            }

            if (is_array($payment['review'] ?? null) && ($payment['review']['status'] ?? null) === 'held') {
                $parts[] = 'held for review';
            }

            if (is_string($payment['pendingOperation'] ?? null)) {
                $parts[] = ($operation !== '' ? $operation . ' ' : '') . 'on its way';
            }

            if (($payment['lastOperationResult'] ?? null) === 'unknown') {
                $parts[] = 'outcome unknown';
            }

            if ($status === 'captured' && ($payment['readyForFulfillment'] ?? false) !== true && !$named) {
                $parts[] = 'not ready to fulfil';
            }

            return implode(', ', $parts);
        };

        // Within 255 bytes: what gives way is the dispute's reason, then the operation's name, never an amount.
        $reason    = is_array($payment['dispute'] ?? null) ? self::told($payment['dispute']['reason'] ?? null, 100) : '';
        $operation = is_string($payment['pendingOperation'] ?? null) ? self::told($payment['pendingOperation'], 10) : '';
        $summary   = $line($reason, $operation);

        if (strlen($summary) > 255) {
            $reason  = rtrim(substr($reason, 0, max(0, strlen($reason) - (strlen($summary) - 255))));
            $summary = $line($reason, $operation);
        }

        if (strlen($summary) > 255) {
            $operation = rtrim(substr($operation, 0, max(0, strlen($operation) - (strlen($summary) - 255))));
            $summary   = $line($reason, $operation);
        }

        // Only amounts longer than any currency has could still pass 255 bytes: the guard cuts them.
        return substr($summary, 0, 255);
    }

    /** A value PaymentHood tells, as the order's history shows it: its letters, digits, spaces and . , _ - alone, cut. */
    private static function told(mixed $value, int $length): string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? trim(substr((string) preg_replace('/[^A-Za-z0-9 .,_-]/', '', (string) $value), 0, $length))
            : '';
    }

    /**
     * The key of a line of the order's history (summaryOf()'s), which the order keeps with the line its history last told
     * of its payment: a line is written again only where what it shows changed, so two lines alike never follow.
     */
    private static function noteKeyOf(string $summary): string
    {
        return sha1($summary);
    }

    /**
     * The payment bound to an order: its app, its id, the newest revision of it the order has taken ('' where none was
     * told), the newest one any request saw of it but could not take ('' where none: the floor no read may fall below),
     * the key of what the order's history last told of it (noteKeyOf(), '' where none), and whether this plugin confirmed
     * the order for it (null for a binding made before 1.2.1, which tells nothing of it). Null where none is.
     */
    private static function recordOf(object $order): ?array
    {
        $details = json_decode((string) ($order->transaction_details ?? ''), true);
        $record  = is_array($details) ? ($details['paymenthood'] ?? null) : null;

        return is_array($record) && is_string($record['appId'] ?? null) && is_string($record['paymentId'] ?? null)
            && $record['appId'] !== '' && $record['paymentId'] !== ''
            ? ['appId' => $record['appId'], 'paymentId' => $record['paymentId'],
                'revision' => is_string($record['revision'] ?? null) ? $record['revision'] : '',
                'floor'    => is_string($record['floor'] ?? null) ? $record['floor'] : '',
                'noted'    => is_string($record['noted'] ?? null) ? $record['noted'] : '',
                'paid'     => is_bool($record['paid'] ?? null) ? $record['paid'] : null]
            : null;
    }

    /**
     * Bind a payment to the order as its own: J2Commerce's transaction id, and in the transaction details the app it was
     * made in, the newest revision of it the order has taken, the newest one seen and not taken, the key of what the
     * order's history last told of it, and whether this plugin confirmed the order for it.
     *
     * @param array{appId: string, paymentId: string, revision: string, floor?: string, noted: string, paid: bool|null} $record
     */
    private static function recordPayment(object $order, array $record): void
    {
        $order->transaction_id      = $record['paymentId'];
        $order->transaction_details = (string) json_encode(['paymenthood' => ['appId' => $record['appId'],
            'paymentId' => $record['paymentId'], 'revision' => $record['revision'], 'floor' => $record['floor'] ?? '',
            'noted' => $record['noted'], 'paid' => $record['paid'] === true]]);
    }

    /** The newer of two revisions ('' where neither is told). */
    private static function newerRevision(string $revision, string $than): string
    {
        return self::isOlderRevision($revision, $than) || $revision === '' ? $than : $revision;
    }

    /** A payment's revision ('' where it has none of digits): it grows at each change of the payment. */
    private static function revisionOf(array $payment): string
    {
        $revision = $payment['revision'] ?? null;

        return is_string($revision) && preg_match('/^[0-9]{1,30}$/D', $revision) === 1 ? ltrim($revision, '0') : '';
    }

    /** Whether a revision is older than another, both told; compared as numbers of any length. */
    private static function isOlderRevision(string $revision, string $than): bool
    {
        if ($revision === '' || $than === '') {
            return false;
        }

        return strlen($revision) !== strlen($than) ? strlen($revision) < strlen($than) : strcmp($revision, $than) < 0;
    }

    /**
     * Whether a payment may act on the order (and be bound to it): an order of this payment method, bound to this
     * payment of this app or to none, and holding no other gateway's transaction. Why not is logged.
     */
    private function mayTake(object $order, string $appId, string $paymentId, string $trigger): bool
    {
        $record = self::recordOf($order);
        $reason = match (true) {
            ($order->orderpayment_type ?? '') !== $this->_name
                => 'the order is not one of this payment method',
            $record !== null && ($record['paymentId'] !== $paymentId || $record['appId'] !== $appId)
                => 'the order holds another payment (' . $record['paymentId'] . ')',
            $record === null && !in_array((string) ($order->transaction_id ?? ''), ['', $paymentId], true)
                => 'the order holds another transaction',
            default
                => '',
        };

        if ($reason !== '') {
            $this->log($trigger . ' skipped - the payment is not the order\'s own: ' . $reason . '. orderId='
                . self::loggedOrderId((string) $order->order_id) . ' paymentId=' . $paymentId, Log::WARNING);
        }

        return $reason === '';
    }

    /**
     * Bind the payment the pay action made (or found) to the order, under the lock of its row: only where it may take it
     * (mayTake), so never in place of another binding. Where the buyer is sent to pay it, a New order goes to pending,
     * its history noting it. A settled order never does.
     *
     * @return string 'bound' (the order holds the payment), 'other' (it may not), 'missing' or 'failed' (not written).
     */
    private function takePayment(string $orderId, array $payment, bool $initiated): string
    {
        $appId     = $this->getActiveCredentials()['app_id'];
        $paymentId = (string) $payment['paymentId'];
        $summary   = self::summaryOf($payment);
        $revision  = self::revisionOf($payment);

        return $this->changeOrder($orderId, function (object $order) use (
            $appId, $paymentId, $summary, $revision, $initiated
        ): array {
            if (!$this->mayTake($order, $appId, $paymentId, 'Pay')) {
                return ['result' => 'other'];
            }

            $store = self::recordOf($order) === null;

            if ($store) {
                self::recordPayment($order, ['appId' => $appId, 'paymentId' => $paymentId, 'revision' => $revision, 'floor' => '',
                    'noted' => '', 'paid' => false]);
            }

            if (!$initiated || (int) $order->order_state_id !== self::J2COMMERCE_STATUS_NEW) {
                return ['result' => 'bound', 'store' => $store];
            }

            // What the order's history last told of its payment goes with the line that tells it.
            $order->order_state_id     = (int) $this->params->get('payment_status_pending', 4);
            $order->transaction_status = $summary;

            return ['result' => 'bound', 'store' => true, 'comment' => Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT', 'PaymentInitiated', $summary, 'paymentId=' . $paymentId
            )];
        });
    }

    /**
     * Apply a payment to the order its reference names, under the lock of the order's row (changeOrder), so it is judged
     * on the order as it is now, never on an earlier read of it:
     *
     * - Only the order's own payment acts on it (mayTake): the one bound to it, or, where none is, this one.
     * - The payment is read again there, by its id from its app, and judged on that read: an older read (an event's, a
     *   return's) never undoes what a newer one did. A read older than the newest revision the order has seen is passed
     *   over, and every read of the payment bound to the order keeps its revision there, whatever it does. A read older
     *   than the one the caller saw before the lock ($seen: the event's revision, the read before it) is no answer: it is
     *   told again ('unknown'). A payment PaymentHood no longer has (404) is 'gone'.
     * - It moves the order only as statusFor allows: a settled order never goes back to pending, a payment that ended
     *   unpaid ends only an order still waiting for payment, only a capture of the order's total confirms it, and only
     *   once: the binding keeps whether this plugin confirmed the order for the payment, which no read does again. The
     *   buyer's return ($terminalOnly) moves the order only for a payment that has ended.
     * - A read that changes no status but tells what the merchant must look at (a part refunded, a dispute, a hold, a
     *   review hold of an authorized payment, a refund in whole or a lost dispute of an order its status keeps) is a line
     *   in the order's history, the buyer's return's too: so an order still waiting for payment stays pending for the
     *   merchant, its history naming what was captured, refunded or disputed, and why the payment is held. A line is
     *   written once for what it shows (noteKeyOf()); a read that tells nothing to look at clears that, so a hold that
     *   comes back is told again.
     * - It is bound to the order only with a change it makes, a line in its history among them, so a payment the rules
     *   turn away is never the order's; an order that holds no payment yet takes one only where it was made for the
     *   order (madeForOrder()).
     *
     * @return array{result: string, payment: array|null} The result: 'changed', 'noted', 'skipped', 'other' (not the
     *         order's own), 'unknown' (not read again, read older than one seen before, or of a status this version does not
     *         know: nothing done), 'gone' (PaymentHood has no such payment), 'missing' (no such order) or 'failed' (not
     *         written); and the payment as read under the lock.
     */
    private function applyPayment(string $orderId, string $paymentId, string $mode, string $trigger, bool $terminalOnly,
        string $seen = ''): array
    {
        $appId = $this->connection()[$mode . '_app_id'];
        $read  = null;

        $result = $this->changeOrder($orderId, function (object $order) use (
            $orderId, $paymentId, $mode, $appId, $trigger, $terminalOnly, $seen, &$read
        ): array {
            if (!$this->mayTake($order, $appId, $paymentId, $trigger)) {
                return ['result' => 'other'];
            }

            $fetched = $this->api($mode)->getPayment($paymentId);
            $payment = $fetched['payment'];

            if ($payment === null && $fetched['status'] === 404) {
                $this->log($trigger . ' skipped - PaymentHood has no such payment (HTTP 404 under the order\'s lock). orderId='
                    . self::loggedOrderId($orderId) . ' paymentId=' . $paymentId, Log::WARNING);

                return ['result' => 'gone'];
            }

            if ($payment === null || ($payment['referenceId'] ?? null) !== $orderId) {
                $this->log($trigger . ' skipped - the payment could not be read again under the order\'s lock. orderId='
                    . self::loggedOrderId($orderId) . ' paymentId=' . $paymentId, Log::WARNING);

                return ['result' => 'unknown'];
            }

            $revision = self::revisionOf($payment);

            // An older read than one seen before, by this request or by one before it that could not take it (the floor the
            // binding keeps), is never the payment as it is: it is told again, and the floor is kept for every later read.
            $record = self::recordOf($order);
            $floor  = self::newerRevision($seen, $record['floor'] ?? '');

            if (self::isOlderRevision($revision, $floor)) {
                $this->log($trigger . ' not taken - the payment read under the order\'s lock is older than the one seen before'
                    . ' it (' . $floor . '), so it is told again. orderId=' . self::loggedOrderId($orderId) . ' paymentId='
                    . $paymentId, Log::WARNING);

                if ($record === null || $record['floor'] === $floor) {
                    return ['result' => 'unknown'];
                }

                self::recordPayment($order, ['floor' => $floor] + $record);

                return ['result' => 'unknown', 'store' => true];
            }

            $read  = $payment;
            $state = self::stateOf($payment);

            if ($record !== null && self::isOlderRevision($revision, $record['revision'])) {
                $this->log($trigger . ' skipped - a revision of the payment older than the order took. orderId='
                    . self::loggedOrderId($orderId) . ' paymentId=' . $paymentId);

                return ['result' => 'skipped'];
            }

            if ($state === 'unknown') {
                $this->log($trigger . ' skipped - a payment status this version does not know. orderId='
                    . self::loggedOrderId($orderId), Log::WARNING);

                return ['result' => 'unknown'];
            }

            // Whether this plugin confirmed the order for this payment: its own mark; a binding made before 1.2.1 has none,
            // so the order's status tells (confirmed, or a status past it). An order bound to no payment yet was not.
            $paid    = $record === null ? false : ($record['paid'] ?? $this->isPastConfirmation((int) $order->order_state_id));
            $newest  = $revision !== '' ? $revision : ($record['revision'] ?? '');
            $summary = self::summaryOf($payment);
            $key     = self::noteKeyOf($summary);
            $tells   = in_array($state, ['noted', 'held', 'refunded', 'lost'], true) || ($payment['review']['status'] ?? null) === 'held';

            // A read that writes no line still keeps its revision with the binding (no read older than it passes the check
            // above), where the order is bound to this payment already: a read never binds a payment it writes nothing for.
            // One that tells nothing to look at clears the key of the last line told, so a hold that comes back is told again.
            $skip = static function () use ($order, $record, $newest, $paid, $tells): array {
                $noted = $tells ? ($record['noted'] ?? '') : '';

                if ($record === null || ($record['revision'] === $newest && $record['paid'] === $paid && $record['noted'] === $noted)) {
                    return ['result' => 'skipped'];
                }

                self::recordPayment($order, ['revision' => $newest, 'paid' => $paid, 'noted' => $noted] + $record);

                return ['result' => 'skipped', 'store' => true];
            };

            // The buyer's return moves the order only for a payment that has ended; it writes a line as an event does.
            $status = $terminalOnly && !in_array($state, self::TERMINAL_STATES, true)
                ? null
                : $this->statusFor($order, $payment, $state, $trigger, $paid);
            $noted  = $status === null && $tells && ($record['noted'] ?? '') !== $key;

            if ($status === null && !$noted) {
                return $skip();
            }

            if ($record === null && !$this->madeForOrder($order, $payment)) {
                $this->log($trigger . ' skipped - the payment was not made for the order\'s total in its currency, so the order,'
                    . ' which holds no payment yet, does not take it. orderId=' . self::loggedOrderId($orderId) . ' paymentId='
                    . $paymentId, Log::WARNING);

                return ['result' => 'skipped'];
            }

            // Bound now, its rules passed, at the newest revision the order has seen; the key of a line that tells what the
            // merchant must look at goes with it, so the same is never told twice (a line that tells nothing to look at keeps
            // none, so its replay writes nothing); and the order confirmed for the payment is marked so, never to be
            // confirmed again.
            self::recordPayment($order, ['appId' => $appId, 'paymentId' => $paymentId, 'revision' => $newest,
                'floor' => $record['floor'] ?? '', 'noted' => $tells ? $key : '', 'paid' => $paid || ($state === 'paid' && $status !== null)]);
            $order->transaction_status = $summary;

            if ($status !== null) {
                $order->order_state_id = $status;
            }

            return [
                'result'  => $status !== null ? 'changed' : 'noted',
                'store'   => true,
                'comment' => Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_HISTORY_COMMENT', $trigger, $summary,
                    'paymentId=' . $paymentId),
            ];
        });

        return ['result' => $result, 'payment' => $read];
    }

    /**
     * The status a payment moves the order to, or null where it moves it to none (and why is logged):
     *
     * - paid: the success status, from New, pending, failed or cancelled (a payment taken late), and only where it holds
     *   the order's total in the order's currency; and once: an order this plugin confirmed for the payment ($paid) is
     *   never confirmed again, though a person put it back to pending (its success's mails, stock and downloads run once);
     * - refunded in whole, or its dispute lost: for an order this plugin confirmed for the payment ($paid), the failed
     *   status, from pending too; for one never paid that still waits for its payment, the cancelled status (its payment
     *   did not go through); none for an order cancelled already, or another never paid;
     * - failed or expired: the failed status, canceled: the cancelled one, both only for an order still waiting for payment;
     * - not paid yet: pending, from New alone, so a settled order never goes back to pending;
     * - anything else (noted, held, unknown): none.
     */
    private function statusFor(object $order, array $payment, string $state, string $trigger, bool $paid): ?int
    {
        $current   = (int) $order->order_state_id;
        $success   = (int) $this->params->get('payment_status_success', 1);
        $pending   = (int) $this->params->get('payment_status_pending', 4);
        $failed    = (int) $this->params->get('payment_status_failed', 3);
        $cancelled = (int) $this->params->get('payment_status_cancelled', 6);

        if ($state === 'paid' && $paid) {
            if ($current !== $success) {
                $this->log($trigger . ' skipped - the order was confirmed for this payment already, and is never confirmed again.'
                    . ' orderId=' . $order->order_id);
            }

            return null;
        }

        [$status, $allowed] = match ($state) {
            'paid'              => [$success, in_array($current, [self::J2COMMERCE_STATUS_NEW, $pending, $failed, $cancelled], true)],
            'refunded', 'lost'  => [$paid ? $failed : ($this->isAwaitingPayment($current) ? $cancelled : null), $current !== $cancelled],
            'failed', 'expired' => [$failed, $this->isAwaitingPayment($current)],
            'canceled'          => [$cancelled, $this->isAwaitingPayment($current)],
            'pending'           => [$pending, $current === self::J2COMMERCE_STATUS_NEW],
            default             => [null, false],
        };

        if ($status === null || $status === $current) {
            return null;
        }

        if (!$allowed) {
            $this->log($trigger . ' skipped - the order\'s status ' . $current . ' does not take the payment\'s ' . $state
                . '. orderId=' . $order->order_id);

            return null;
        }

        if ($state === 'paid' && !$this->coversOrder($order, $payment)) {
            $this->log($trigger . ' skipped - the payment holds less than the order\'s total, or another currency, so the'
                . ' order is not confirmed. orderId=' . $order->order_id, Log::WARNING);

            return null;
        }

        return $status;
    }

    /**
     * The order's total in its own currency, as v2 writes money: what the buyer is asked and shown. J2Commerce keeps an
     * order's money in the store's base currency, with the rate to the order's currency (currency_value), so a total of
     * 10.00 dollars at 150 is "1500" yen. Converted or not, it is rounded once, half up, to the currency's decimals, as
     * J2Commerce shows it (a total of 1234.5 yen a tax left is "1235", 12.345 dollars "12.35").
     */
    private function orderAmount(object $order): string
    {
        return CurrencyDecimals::converted($order->order_total ?? 0, self::orderRate($order),
            strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? '')));
    }

    /**
     * The rate of an order's money to its currency: J2Commerce's own (CurrencyHelper::orderRate(), which falls back to
     * its currency table) where it has one, else the order's currency_value where more than 0, else 1.
     */
    private static function orderRate(object $order): float
    {
        $helper = 'J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper';

        try {
            if (class_exists($helper) && method_exists($helper, 'orderRate')
                && (new \ReflectionMethod($helper, 'orderRate'))->isStatic()) {
                $rate = $helper::orderRate($order);

                if (is_numeric($rate) && (float) $rate > 0) {
                    return (float) $rate;
                }
            }
        } catch (\Throwable) {
            // An orderRate() of another shape than this version knows: the order's own rate.
        }

        $rate = $order->currency_value ?? null;

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : 1.0;
    }

    /**
     * Whether a payment's captured amount, in the order's currency, is at least the order's total in it (orderAmount()),
     * both in the currency's minor unit ("1234" of JPY covers a total of 1234.00000). A payment that tells no captured
     * amount never covers it: its amount is what was asked, not what was taken; nor does any cover a total with a
     * fraction its currency has no room for, which PaymentHood takes no payment of.
     */
    private function coversOrder(object $order, array $payment): bool
    {
        $captured = is_array($payment['capturedAmount'] ?? null) ? $payment['capturedAmount'] : null;
        $currency = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? ''));
        $paid     = ApiClient::minorUnits($captured);
        $total    = $paid !== null ? $this->totalOf($order, $currency) : null;

        return $total !== null && ($captured['currency'] ?? null) === $currency && $paid >= $total;
    }

    /**
     * Whether a payment was made for the order: its amount, in the order's currency, at least the order's total, as a
     * capture must cover it to confirm the order (coversOrder()). An order that holds no payment yet takes no other.
     */
    private function madeForOrder(object $order, array $payment): bool
    {
        $amount   = is_array($payment['amount'] ?? null) ? $payment['amount'] : null;
        $currency = strtoupper((string) ($order->currency_code ?? $order->order_currency_code ?? ''));
        $asked    = ApiClient::minorUnits($amount);
        $total    = $asked !== null ? $this->totalOf($order, $currency) : null;

        return $total !== null && ($amount['currency'] ?? null) === $currency && $asked >= $total;
    }

    /**
     * The order's total in its own currency (orderAmount()), in that currency's minor unit ("1500" yen is 1500, 12.50
     * dollars 1250), or null (logged) where it is missing, no number, or not above zero in that currency (0.10 dollars at
     * 2 is no yen): no payment covers such an order, nor is bound to it.
     */
    private function totalOf(object $order, string $currency): ?int
    {
        $total = $order->order_total ?? null;
        $minor = is_numeric($total) && (float) $total > 0 ? CurrencyDecimals::minorUnits($this->orderAmount($order), $currency) : null;

        if ($minor === null || $minor <= 0) {
            $this->log('The order\'s total is missing, no number or not above zero in its currency, so no payment covers it or is'
                . ' bound to it. orderId=' . self::loggedOrderId((string) ($order->order_id ?? '')), Log::WARNING);

            return null;
        }

        return $minor;
    }

    /**
     * Whether an order's status is the success status or one past it (processed, shipped, delivered): neither New, pending,
     * failed nor cancelled. What a binding made before 1.2.1 tells of whether the order was paid.
     */
    private function isPastConfirmation(int $state): bool
    {
        return !in_array($state, [self::J2COMMERCE_STATUS_NEW, (int) $this->params->get('payment_status_pending', 4),
            (int) $this->params->get('payment_status_failed', 3), (int) $this->params->get('payment_status_cancelled', 6)], true);
    }

    /**
     * Change an order under a lock of its row (SELECT ... FOR UPDATE in a transaction): it is read again there, so what
     * changes it is judged on the order as it is now, never on an earlier read of it, this request's or another's; and
     * J2Commerce's store() then writes it, its own side effects with it (stock, downloads, its events and history). The
     * history's line of the change is written in the same transaction, before the order: the order never keeps what the
     * line tells (its transaction_status) without the line.
     *
     * @param callable(object): ?array $change Sets what it changes on the order it is given and answers ['result' => ...,
     *                                         'store' => bool, 'comment' => the history's line where one is due], or null
     *                                         for no change.
     *
     * @return string The change's result ('skipped' for none); 'missing' for no such order; 'failed' where the order could
     *                not be written.
     */
    private function changeOrder(string $orderId, callable $change): string
    {
        $db      = $this->getDatabase();
        $order   = null;
        $outcome = ['result' => 'missing'];

        try {
            $db->transactionStart();

            $lock = $db->getQuery(true)
                ->select($db->quoteName('order_state_id'))
                ->from($db->quoteName(self::ORDERS_TABLE))
                ->where($db->quoteName('order_id') . ' = ' . $db->quote($orderId));
            $db->setQuery($lock . ' FOR UPDATE')->loadResult();

            $order = $this->loadOrder($orderId);

            if ($order !== null) {
                $outcome = $change($order) ?? ['result' => 'skipped'];
            }

            if ($order !== null && ($outcome['comment'] ?? null) !== null) {
                OrderHistoryHelper::add(
                    orderId: $orderId,
                    comment: $outcome['comment'],
                    orderStateId: (int) $order->order_state_id,
                );
            }

            if (($outcome['store'] ?? false) && !$order->store()) {
                throw new \RuntimeException('J2Commerce did not store the order.');
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            try {
                $db->transactionRollback();
            } catch (\Throwable $ignored) {
                // The rollback of a transaction that did not start: nothing was written.
            }

            // The kind of the error alone: a database error's text can quote the statement.
            $this->log('The order could not be changed (' . get_class($e) . '). orderId=' . self::loggedOrderId($orderId),
                Log::ERROR);

            return 'failed';
        }

        if (($outcome['result'] ?? '') === 'changed') {
            $this->log('Order ' . self::loggedOrderId($orderId) . ': status ' . (int) $order->order_state_id . '.');
        }

        return $outcome['result'];
    }

    /**
     * The state the result page shows: an order the shop has confirmed is confirmed, whatever PaymentHood says now or
     * whether it can be asked; so is one the shop has taken further (processed, shipped, delivered) whose payment is
     * captured in full and ready; else the payment's, where there is one of the order's; else the order's own.
     */
    private function displayStateOf(object $order, ?array $payment): string
    {
        $status    = (int) $order->order_state_id;
        $state     = $payment === null ? '' : self::stateOf($payment);
        $failed    = (int) $this->params->get('payment_status_failed', 3);
        $cancelled = (int) $this->params->get('payment_status_cancelled', 6);
        $before    = [self::J2COMMERCE_STATUS_NEW, (int) $this->params->get('payment_status_pending', 4), $failed, $cancelled];
        $furthered = $state === 'paid' && !in_array($status, $before, true) && $this->coversOrder($order, $payment);

        return match (true) {
            $status === (int) $this->params->get('payment_status_success', 1) => 'paid',
            $furthered                                                        => 'paid',
            // Taken at PaymentHood, and not confirmed here (yet, or for a shortfall): awaiting confirmation.
            $state === 'paid'                                                 => 'pending',
            $state !== ''                                                     => $state,
            $status === $failed                                               => 'failed',
            $status === $cancelled                                            => 'canceled',
            default                                                           => 'pending',
        };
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

    /**
     * A card of what the pay action could not do, by its texts' key (PLG_..._<key>_TITLE, _SUB, _MESSAGE): could not be
     * started (PAYMENT_ERROR), could not be opened now (PAYMENT_RETRY), a currency no gateway takes (CURRENCY), the
     * store's to finish (CONTACT: the order's one payment ended, or is of another total); with the retry, the pay action
     * for the same order, where trying again can help.
     */
    private function renderPaymentError(object $order, string $key, bool $retry): string
    {
        $vars               = new \stdClass();
        $vars->service_card = $this->buildPaymentErrorCard($retry ? $this->payActionUrl($order) : '', $key);

        return $this->renderLayout('postpayment', $vars);
    }

    // -----------------------------------------------------------------------
    // Payment-card HTML builders (ported from PhocaCart)
    // -----------------------------------------------------------------------

    private function buildPaymentMethodSelectionForm(
        array $methods,
        array $profiles,
        ?string $payUrl,
        string $amount = '',
        string $currency = '',
        string $orderId = ''
    ): string {
        $uriBase    = Uri::base();
        $serverHost = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl($uriBase)
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        $creditCardSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><line x1="5" y1="15" x2="9" y2="15"/></svg>';

        // The card form's tile where a gateway takes cards, then a tile per provider of the gateways v2 lists for the
        // order's currency, as Phoca Cart draws them: its icon from the console's checkout methods (https or an image's
        // data: address) where they have one, else its name, so a gateway with no icon (the sandbox's Test provider)
        // still gets its tile and the pay button.
        $icons    = [];
        $cardForm = false;
        foreach ($methods as $group) {
            $checkoutMethod = (string) ($group['checkoutMethod'] ?? '');
            $cardForm       = $cardForm || $checkoutMethod === 'CreditCard';

            foreach ($checkoutMethod === 'ProviderHostedPage' ? ($group['paymentCheckoutMethodItems'] ?? []) : [] as $item) {
                $provider = is_array($item) ? ($item['paymentProfile']['paymentProvider'] ?? null) : null;
                if (!is_array($provider) || !is_string($provider['provider'] ?? null)) {
                    continue;
                }

                $iconUri1 = (string) ($provider['iconUri1'] ?? '');
                $iconUri2 = (string) ($provider['iconUri2'] ?? '');
                $iconUri1 = str_starts_with($iconUri1, 'https://') || str_starts_with($iconUri1, 'data:image/') ? $iconUri1 : '';
                $iconUri2 = str_starts_with($iconUri2, 'https://') || str_starts_with($iconUri2, 'data:image/') ? $iconUri2 : '';
                if ($iconUri1 !== '' || $iconUri2 !== '') {
                    $icons[strtolower($provider['provider'])] ??= [$iconUri1, $iconUri2];
                }
            }
        }

        $cards = $cardForm
            ? '<div class="ph-method-tile"><span class="ph-icon ph-icon-card">' . $creditCardSvg . '</span></div>'
            : '';
        $drawn = [];
        foreach ($profiles as $profile) {
            $name = is_array($profile) && is_string($profile['providerType'] ?? null) ? $profile['providerType'] : '';
            $type = strtolower($name);
            if ($type === '' || isset($drawn[$type])) {
                continue;
            }

            $drawn[$type]          = true;
            [$iconUri1, $iconUri2] = $icons[$type] ?? ['', ''];
            $safeProvider          = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

            if ($iconUri1 !== '') {
                $iconHtml = '<span class="ph-icon"><img src="' . htmlspecialchars($iconUri1, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeProvider . '" class="ph-provider-logo"></span>';
            } elseif ($iconUri2 !== '') {
                $iconHtml = '<span class="ph-icon"><span class="ph-dark-pill"><img src="' . htmlspecialchars($iconUri2, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeProvider . '" class="ph-provider-logo"></span></span>';
            } else {
                $iconHtml = '<span class="ph-icon ph-icon-name">' . $safeProvider . '</span>';
            }

            $cards .= '<div class="ph-method-tile">' . $iconHtml . '</div>';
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
            . '.ph-icon-name{font-size:12px;font-weight:600;line-height:1.2;color:#334155;text-align:center;word-break:break-word}'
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
                . '<a href="https://www.paymenthood.com/docs/test-your-checkout/#local-store" target="_blank" rel="noopener noreferrer">Learn how to set up a Cloudflare Tunnel &rarr;</a>'
                . '</div>'
                . '</div>';
        }

        $amountLabel  = is_numeric($amount) && (float) $amount > 0
            ? ' - ' . htmlspecialchars(CurrencyDecimals::display($amount, $currency) . ' ' . $currency, ENT_QUOTES, 'UTF-8')
            : '';
        $safeContinue = htmlspecialchars($continueText, ENT_QUOTES, 'UTF-8') . $amountLabel;
        $safeRedirect = htmlspecialchars($redirectText, ENT_QUOTES, 'UTF-8');
        $arrowSvg     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>';

        $isSandbox    = (int) $this->params->get('sandbox', 1) === 1;
        $sandboxBadge = $isSandbox
            ? '<span class="ph-sandbox-badge"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/><path d="M12 17h.01"/></svg>Sandbox</span>'
            : '';

        if ($cards === '') {
            return $css . $localhostBanner
                . '<div id="ph-wrap"><div id="ph-card"><div id="ph-card-header"><div class="ph-brand">'
                . '<img src="' . $logoUrl . '" alt="PaymentHood" class="ph-brand-logo">'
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
            . '<div id="ph-card-header"><div class="ph-brand"><img src="' . $logoUrl . '" alt="PaymentHood" class="ph-brand-logo"></div></div>'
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
        // A sign only where it names one currency; the code below the amount names every other.
        $currencySymbol = match ($currency) {
            'USD' => '$',
            'EUR' => '&euro;',
            'GBP' => '&pound;',
            'JPY' => '&yen;',
            default => '',
        };

        // The words of displayStateOf: a payment that ended unpaid, or was taken back, shows as failed.
        $isConfirmed = ($paymentState === 'paid');
        $isFailed    = in_array($paymentState, ['failed', 'canceled', 'expired', 'refunded', 'lost'], true);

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
      <div class="phrc-row"><span class="phrc-lbl">Payment Method</span><span class="phrc-val">PaymentHood</span></div>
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
     * Friendly error card shown in the checkout area when the payment could not
     * be started or its page opened. No charge has been made (making a payment or
     * its session charges nothing), so we reassure the buyer and offer a one-click
     * retry where one can help. $key names its texts (see renderPaymentError).
     */
    private function buildPaymentErrorCard(string $retryUrl, string $key = 'PAYMENT_ERROR'): string
    {
        $title    = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_' . $key . '_TITLE');
        $sub      = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_' . $key . '_SUB');
        $msg      = Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_' . $key . '_MESSAGE');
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
