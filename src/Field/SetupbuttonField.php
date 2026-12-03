<?php
/**
 * SetupbuttonField — renders the PaymentHood connection card of the plugin's settings page: the Connect button, or
 * the connected project with its ids, the Sandbox and Live gateway cards, "Connect to another project" and
 * "Disconnect".
 *
 * It only reads and renders. The buttons post to the plugin's administrator-only com_ajax actions (see
 * Paymenthood::onAjaxPaymenthood), which do the connecting: drawing this page starts no connect, and no key or
 * secret is printed in it. A connection that an earlier version made, with tokens of the merchant API v1 that this
 * version never sends, is shown as the Reconnect card: the shop takes no payments until it is connected again. Each
 * app's card shows its state (appState).
 *
 * Used by the J2Commerce plugin manifest:
 *   <field name="setup_button" type="Setupbutton" ... />
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Field;

\defined('_JEXEC') or die;

use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Helper\AdminTheme;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Helper\AssetVersion;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ApiClient;
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ConnectionStore;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

class SetupbuttonField extends FormField
{
    protected $type = 'Setupbutton';

    private const STYLESHEET_PATH = 'media/plg_j2commerce_payment_paymenthood/css/setupbutton.css';

    private const SCRIPT_PATH = 'media/plg_j2commerce_payment_paymenthood/js/setupbutton.js';

    public function getInput(): string
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load(
            'plg_j2commerce_payment_paymenthood',
            $this->getPluginRootPath(),
            null,
            false,
            true
        );

        $store      = new ConnectionStore(Factory::getContainer()->get(DatabaseInterface::class));
        $connection = $store->load();

        $sandboxAppId = $connection['sandbox_app_id'];
        $sandboxToken = $connection['sandbox_token'];
        $liveAppId    = $connection['live_app_id'];
        $liveToken    = $connection['live_token'];

        // Each app with a key of the merchant API v2 of its own mode.
        $sandboxConnected = $sandboxAppId !== '' && ApiClient::isKey($sandboxToken, 'sandbox');
        $liveConnected    = $liveAppId !== '' && ApiClient::isKey($liveToken, 'live');

        // A token of v1 anywhere, in the connection or where versions before 1.1.0 kept it in the params, means Reconnect.
        $needsReconnect = $store->hasLegacyTokens()
            || ($sandboxToken !== '' && !$sandboxConnected)
            || ($liveToken !== '' && !$liveConnected);

        // Connected only with both apps' keys, as the shop takes payments only then; never while a token of v1 is left.
        $isConnected = !$needsReconnect && $sandboxConnected && $liveConnected;

        $logoLight   = AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-light.png');
        $logoDark    = AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-dark.png');

        $this->loadAssets();

        $serverHost  = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl(Uri::root())
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        // the store's currency: an app's setup is complete once a gateway of it takes it, as the checkout asks
        $currency = $isConnected ? self::storeCurrency() : '';

        return $this->renderLayout([
            'isConnected'    => $isConnected,
            'needsReconnect' => $needsReconnect,
            'isLocalhost'    => $isLocalhost,
            // The buttons' actions, each a POST with Joomla's form token. No address of the PaymentHood console is
            // made here: the connect action makes it, for the one connect it starts.
            'connectUrl'     => Uri::base() . Paymenthood::CONNECT_ACTION_URL . 'connect',
            'disconnectUrl'  => Uri::base() . Paymenthood::CONNECT_ACTION_URL . 'disconnect',
            'formToken'      => Session::getFormToken(),
            'projectName'    => $connection['project_name'],
            'projectId'      => $connection['project_id'],
            'liveAppId'      => $liveAppId,
            'sandboxAppId'   => $sandboxAppId,
            'logoLight'      => $logoLight,
            'logoDark'       => $logoDark,
            'apps'           => [
                [
                    'mode'  => 'sandbox',
                    'state' => self::appState($sandboxAppId, $sandboxToken, $sandboxConnected,
                        $connection['sandbox_subscribed'] === '1', $currency),
                    'currency' => $currency,
                    'url'   => $sandboxAppId !== '' ? $this->gatewaysUrl($sandboxAppId) : '',
                ],
                [
                    'mode'  => 'live',
                    'state' => self::appState($liveAppId, $liveToken, $liveConnected, $connection['live_subscribed'] === '1', $currency),
                    'currency' => $currency,
                    'url'   => $liveAppId !== '' ? $this->gatewaysUrl($liveAppId) : '',
                ],
            ],
            'text' => [
                'connect'           => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT'),
                'manage'            => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_GATEWAYS_MANAGE'),
                'setup'             => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_GATEWAYS_SETUP'),
                'connected'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_STATUS_CONNECTED'),
                'connectedTo'       => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECTED_TO_PROJECT'),
                'projectId'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_PROJECT_ID'),
                'liveAppId'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_LIVE_APP_ID'),
                'sandboxAppId'      => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SANDBOX_APP_ID'),
                'connectAnother'    => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_ANOTHER'),
                'disconnect'        => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT'),
                'disconnectConfirm' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_DISCONNECT_CONFIRM'),
                'notConnected'      => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_GATEWAYS_NOT_CONNECTED'),
                'setupRequired'     => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_SETUP_REQUIRED_TITLE'),
                'reconnect'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RECONNECT'),
                'reconnectNotice'   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_RECONNECT_NOTICE'),
                'inactive'          => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_STATUS_INACTIVE'),
                'unavailable'       => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_STATUS_UNAVAILABLE'),
                'noGatewayFor'      => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_GATEWAYS_NO_GATEWAY_FOR'),
                'unsubscribed'      => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_STATUS_UNSUBSCRIBED'),
                'connectAgain'      => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_CONNECT_AGAIN'),
                'sandbox'           => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_SANDBOX'),
                'live'              => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_LIVE'),
            ],
        ]);
    }

    // ---------------- API helpers ----------------

    /**
     * What an app's card shows: 'disconnected' (no key of the merchant API v2); 'unsubscribed' (PaymentHood did not take
     * the shop's events address at the last connect, so the app takes no payments until the next); 'inactive' (its
     * project takes no payments now, as GET /v2/apps/{appId} says); 'incomplete' (no gateway yet: the console lists no
     * checkout method of it, ApiClient::hasGateway); 'ready'; or 'unavailable' where PaymentHood could not tell now,
     * never taken for one of the others. Display only, so nothing is logged.
     */
    public static function appState(string $appId, string $key, bool $connected, bool $subscribed, string $currency = ''): string
    {
        if (!$connected) {
            return 'disconnected';
        }

        if (!$subscribed) {
            return 'unsubscribed';
        }

        $client = new ApiClient(Paymenthood::PAYMENT_APP_API_URL, Paymenthood::PAYMENT_API_URL, $appId, $key,
            static fn () => null);
        $app    = $client->getApp();

        if ($app === null) {
            return 'unavailable';
        }

        if ($app['isActive'] !== true) {
            return 'inactive';
        }

        // The store's currency known, the setup is complete once a gateway of the app takes it, as the checkout asks (the
        // merchant API's list, with the app's key); else once the console lists a checkout method of it.
        $hasGateway = $currency !== '' ? self::takesCurrency($client, $currency) : $client->hasGateway();

        return match ($hasGateway) {
            true    => 'ready',
            false   => 'incomplete',
            default => 'unavailable',
        };
    }

    /** Whether a gateway of the app takes the currency; null where PaymentHood could not tell. */
    private static function takesCurrency(ApiClient $client, string $currency): ?bool
    {
        $profiles = $client->listProfiles($currency);

        return $profiles === null ? null : $profiles !== [];
    }

    /** The store's default currency, as the connect names it; '' where it can't be read. */
    private static function storeCurrency(): string
    {
        try {
            return Paymenthood::storeCurrencyOf(Factory::getContainer()->get(DatabaseInterface::class));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The app's gateways in the console. */
    private function gatewaysUrl(string $appId): string
    {
        return rtrim(Paymenthood::PANEL_URL, '/') . '/apps/' . rawurlencode($appId) . '/gateways';
    }

    // ---------------- Utility ----------------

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

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $document = Factory::getApplication()->getDocument();
        $document->addStyleSheet(AssetVersion::url(self::STYLESHEET_PATH));
        $document->addScript(AssetVersion::url(self::SCRIPT_PATH));
        AdminTheme::register();
        $loaded = true;
    }

    private function renderLayout(array $displayData): string
    {
        $layout = new FileLayout('field.setupbutton', $this->getPluginRootPath() . '/layouts');

        return $layout->render($displayData);
    }

    private function getPluginRootPath(): string
    {
        return dirname(__DIR__, 2);
    }
}
