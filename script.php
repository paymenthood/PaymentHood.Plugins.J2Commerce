<?php
/**
 * Installation script for plg_j2commerce_payment_paymenthood.
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;

class plgJ2CommercePaymentPaymenthoodInstallerScript
{
    public function preflight($type, InstallerAdapter $parent): bool
    {
        return PHP_VERSION_ID >= 80100;
    }

    public function postflight($type, InstallerAdapter $parent): void
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return;
        }

        $app = Factory::getApplication();
        $app->enqueueMessage(
            'Paymenthood payment plugin installed. Enable it under <strong>Extensions → Plugins</strong> '
            . '(filter: <code>j2commerce</code>) and click <strong>Connect to Paymenthood</strong> in the plugin settings to link your merchant account.',
            'info'
        );
    }
}
