<?php
/**
 * SetupbuttonField — renders the Paymenthood connection card of the plugin's settings page: the Connect button, or
 * the connected project with its ids, the Sandbox and Live gateway cards, "Connect to another project" and
 * "Disconnect".
 *
 * It only reads and renders. The buttons post to the plugin's administrator-only com_ajax actions (see
 * Paymenthood::onAjaxPaymenthood), which do the connecting: drawing this page starts no connect, and no key or
 * secret is printed in it. The one thing a draw can write is the carry-over, once, of a connection that an earlier
 * version of the plugin kept in the params (ConnectionStore::load).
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
use J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service\ConnectionStore;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Http\HttpFactory;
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

        $connection = (new ConnectionStore(Factory::getContainer()->get(DatabaseInterface::class)))->load();

        $sandboxAppId = $connection['sandbox_app_id'];
        $sandboxToken = $connection['sandbox_token'];
        $liveAppId    = $connection['live_app_id'];
        $liveToken    = $connection['live_token'];

        $sandboxConnected = $sandboxAppId !== '' && $sandboxToken !== '';
        $liveConnected    = $liveAppId !== '' && $liveToken !== '';
        $isConnected      = $sandboxConnected || $liveConnected;

        $logoLight   = AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-light.png');
        $logoDark    = AssetVersion::url('plugins/j2commerce/payment_paymenthood/images/logos/paymenthood-logo-dark.png');

        $this->loadAssets();

        $serverHost  = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl(Uri::root())
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        return $this->renderLayout([
            'isConnected'   => $isConnected,
            'isLocalhost'   => $isLocalhost,
            // The buttons' actions, each a POST with Joomla's form token. No address of the Paymenthood console is
            // made here: the connect action makes it, for the one connect it starts.
            'connectUrl'    => Uri::base() . Paymenthood::CONNECT_ACTION_URL . 'connect',
            'disconnectUrl' => Uri::base() . Paymenthood::CONNECT_ACTION_URL . 'disconnect',
            'formToken'     => Session::getFormToken(),
            'projectName'   => $connection['project_name'],
            'projectId'     => $connection['project_id'],
            'liveAppId'     => $liveAppId,
            'sandboxAppId'  => $sandboxAppId,
            'logoLight'     => $logoLight,
            'logoDark'      => $logoDark,
            'apps'          => [
                [
                    'mode'             => 'sandbox',
                    'isConnected'      => $sandboxConnected,
                    'isSetupCompleted' => $sandboxConnected && $this->isAppSetupCompleted($sandboxAppId, $sandboxToken),
                    'url'              => $sandboxAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($sandboxAppId) . '/gateways' : '',
                ],
                [
                    'mode'             => 'live',
                    'isConnected'      => $liveConnected,
                    'isSetupCompleted' => $liveConnected && $this->isAppSetupCompleted($liveAppId, $liveToken),
                    'url'              => $liveAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($liveAppId) . '/gateways' : '',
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
                'sandbox'           => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_SANDBOX'),
                'live'              => Text::_('PLG_J2COMMERCE_PAYMENT_PAYMENTHOOD_MODE_LIVE'),
            ],
        ]);
    }

    // ---------------- API helpers ----------------

    private function isAppSetupCompleted(string $appId, string $token): bool
    {
        return $this->getAppStatus($appId, $token)['isSetupCompleted'];
    }

    private function getAppStatus(string $appId, string $token): array
    {
        $default = ['isSetupCompleted' => false];

        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/' . urlencode($appId);

        try {
            $response = HttpFactory::getHttp()->get(
                $apiUrl,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token],
                3
            );
        } catch (\RuntimeException $e) {
            return $default;
        }

        if ($response->code !== 200) {
            return $default;
        }

        $data = json_decode((string) $response->body, true);

        if (!is_array($data)) {
            return $default;
        }

        return [
            'isSetupCompleted' => !empty($data['isConnectFirstGateway']),
        ];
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
