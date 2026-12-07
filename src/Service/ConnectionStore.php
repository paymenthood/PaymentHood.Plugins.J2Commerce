<?php
/**
 * Where the shop's connection to a PaymentHood project is kept: the project's id and name, the site's address as the
 * shop gives it to PaymentHood (site_url) and, for its live app and its sandbox app, the app id, the API key (of the
 * merchant API v2, ph_live_... or ph_sandbox_...), the app's shop, its signing secret of the payment events, the
 * plugin's own token, which the events carry, and whether the app's shop is subscribed to them.
 *
 * It is the `custom_data` column of the plugin's row in #__extensions, and NOT the plugin's params. The params belong
 * to the settings form: on every Save Joomla writes them anew from the fields the browser posted, so a value lives
 * there only if the form prints it and the browser posts it back. `custom_data` is no part of that form, so the keys
 * and secrets are never printed in the page or posted, and a Save of the settings leaves them as they are.
 *
 * Earlier versions' connections hold tokens of the merchant API v1, which this version never sends: one in
 * `custom_data`, or one in the params where versions before 1.1.0 kept it. Either tells the administrator to connect
 * again (hasLegacyTokens, ApiClient::isKey); a connect, and a disconnect, take the params' one out.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

final class ConnectionStore
{
    /** The values of a connection, all strings. They are stored together and removed together. */
    public const FIELDS = [
        'project_id',
        'project_name',
        'site_url',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_shop_id',
        'sandbox_webhook_signing_secret',
        'sandbox_webhook_secret',
        'live_app_id',
        'live_token',
        'live_shop_id',
        'live_webhook_signing_secret',
        'live_webhook_secret',
        // '1' where PaymentHood took the shop's events address for the app at the last connect; the app takes no
        // payments without it.
        'sandbox_subscribed',
        'live_subscribed',
    ];

    /** The connection's key in the JSON object that `custom_data` holds. */
    private const DATA_KEY = 'connection';

    /** The params in which versions before 1.1.0 kept the connection, its tokens of v1 among them. */
    private const LEGACY_PARAMS = [
        'project_id',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
    ];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * The stored connection.
     *
     * @return array<string, string> Every one of FIELDS; all are '' when the shop is not connected.
     */
    public function load(): array
    {
        $stored     = $this->read()['data'][self::DATA_KEY] ?? null;
        $connection = [];

        foreach (self::FIELDS as $field) {
            $connection[$field] = is_array($stored) && is_string($stored[$field] ?? null) ? $stored[$field] : '';
        }

        return $connection;
    }

    /** Whether the params still hold a token that a version before 1.1.0 kept there. */
    public function hasLegacyTokens(): bool
    {
        $params = $this->read()['params'];

        foreach (['sandbox_token', 'live_token'] as $name) {
            if (is_string($params[$name] ?? null) && $params[$name] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Store a connection in place of the one before, whole and in one statement, which takes what versions before
     * 1.1.0 left of a connection in the params out with it.
     *
     * @param array<string, string> $connection Every one of FIELDS.
     */
    public function save(array $connection): void
    {
        $stored = [];

        foreach (self::FIELDS as $field) {
            $stored[$field] = (string) ($connection[$field] ?? '');
        }

        $row                         = $this->read();
        $row['data'][self::DATA_KEY] = $stored;

        $this->write($row['data'], $this->withoutLegacyParams($row['params']));
    }

    /**
     * Remove the stored connection, and what versions before 1.1.0 left of one in the params, in one statement; only where
     * it is still the one given (the same apps and keys), read again here: a disconnect's calls to PaymentHood take time,
     * and a connect finished meanwhile is never removed by it.
     *
     * @param array<string, string> $connection The connection as load() gave it before.
     *
     * @return bool Whether it was removed; false where another is stored in its place, which is kept.
     */
    public function clearIfStill(array $connection): bool
    {
        $row    = $this->read();
        $stored = $row['data'][self::DATA_KEY] ?? null;

        foreach (['sandbox_app_id', 'sandbox_token', 'live_app_id', 'live_token'] as $field) {
            $now = is_array($stored) && is_string($stored[$field] ?? null) ? $stored[$field] : '';

            if ($now !== ($connection[$field] ?? '')) {
                return false;
            }
        }

        unset($row['data'][self::DATA_KEY]);

        $this->write($row['data'], $this->withoutLegacyParams($row['params']));

        return true;
    }

    /** The params without the legacy ones; null where there were none, so the params are left as they are. */
    private function withoutLegacyParams(array $params): ?array
    {
        $kept = array_diff_key($params, array_flip(self::LEGACY_PARAMS));

        return $kept === $params ? null : $kept;
    }

    /**
     * The plugin's row: the JSON object in `custom_data` ([] when the column is empty or holds something else), and
     * the params.
     *
     * @return array{data: array, params: array}
     */
    private function read(): array
    {
        $db    = $this->db;
        $query = $db->getQuery(true)
            ->select([$db->quoteName('custom_data'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'));

        $this->wherePlugin($query);

        $row    = $db->setQuery($query)->loadObject();
        $data   = json_decode((string) ($row->custom_data ?? ''), true);
        $params = json_decode((string) ($row->params ?? ''), true);

        return [
            'data'   => is_array($data) ? $data : [],
            'params' => is_array($params) ? $params : [],
        ];
    }

    /** Write `custom_data`, with the params where they are given, in one statement. */
    private function write(array $data, ?array $params): void
    {
        $db    = $this->db;
        $json  = $data === [] ? '' : json_encode($data, JSON_THROW_ON_ERROR);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('custom_data') . ' = ' . $db->quote($json));

        if ($params !== null) {
            $query->set($db->quoteName('params') . ' = ' . $db->quote(json_encode((object) $params, JSON_THROW_ON_ERROR)));
        }

        $this->wherePlugin($query);

        $db->setQuery($query)->execute();
    }

    /** Narrow a query to the plugin's own row. */
    private function wherePlugin($query): void
    {
        $db = $this->db;

        $query
            ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder')  . ' = ' . $db->quote('j2commerce'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('payment_paymenthood'));
    }
}
