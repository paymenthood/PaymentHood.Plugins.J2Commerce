<?php
/**
 * Where the shop's connection to a PaymentHood license is kept: the license's id and name and, for its live app and
 * its sandbox app, the app id, the API key, PaymentHood's webhook signing secret and the plugin's own webhook token.
 *
 * It is the `custom_data` column of the plugin's row in #__extensions, and NOT the plugin's params. The params belong
 * to the settings form: on every Save Joomla writes them anew from the fields the browser posted, so a value lives
 * there only if the form prints it and the browser posts it back. `custom_data` is no part of that form, so the keys
 * and secrets are never printed in the page or posted, and a Save of the settings leaves them as they are.
 *
 * An earlier version of the plugin did keep the connection in the params, as hidden fields of the form. The first
 * read after an update moves such a connection here (moveLegacyConnection), so an update does not disconnect a shop.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

final class ConnectionStore
{
    /** The values of a connection, all strings. They are stored together and removed together. */
    public const FIELDS = [
        'license_id',
        'license_name',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_signing_secret',
        'sandbox_webhook_secret',
        'live_app_id',
        'live_token',
        'live_webhook_signing_secret',
        'live_webhook_secret',
    ];

    /** The connection's key in the JSON object that `custom_data` holds. */
    private const DATA_KEY = 'connection';

    /**
     * The params in which an earlier version of the plugin kept the connection. Each is named like the one of
     * FIELDS it is moved to.
     */
    private const LEGACY_PARAMS = [
        'license_id',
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
     * The stored connection. Where nothing is stored yet, a connection that an earlier version kept in the params
     * is moved here first.
     *
     * @return array<string, string> Every one of FIELDS; all are '' when the shop is not connected.
     */
    public function load(): array
    {
        $row    = $this->read();
        $stored = $row['data'][self::DATA_KEY] ?? null;

        if (!is_array($stored)) {
            $stored = $this->moveLegacyConnection($row['data'], $row['params']);
        }

        $connection = [];

        foreach (self::FIELDS as $field) {
            $connection[$field] = is_array($stored) && is_string($stored[$field] ?? null) ? $stored[$field] : '';
        }

        return $connection;
    }

    /**
     * Store a connection in place of the one before, whole and in one statement.
     *
     * @param array<string, string> $connection Every one of FIELDS.
     */
    public function save(array $connection): void
    {
        $stored = [];

        foreach (self::FIELDS as $field) {
            $stored[$field] = (string) ($connection[$field] ?? '');
        }

        $data                 = $this->read()['data'];
        $data[self::DATA_KEY] = $stored;

        $this->write($data);
    }

    /**
     * Remove the stored connection, whole and in one statement. What an earlier version left of a connection in the
     * params goes with it: a shop that was disconnected must not get that one back at the next read.
     */
    public function clear(): void
    {
        $row       = $this->read();
        $params    = $this->withoutLegacyParams($row['params']);
        $hasStored = array_key_exists(self::DATA_KEY, $row['data']);
        $hasLegacy = $params !== $row['params'];

        if (!$hasStored && !$hasLegacy) {
            return;
        }

        unset($row['data'][self::DATA_KEY]);

        $this->write($hasStored ? $row['data'] : null, $hasLegacy ? $params : null);
    }

    /**
     * Carry over the connection that an earlier version of the plugin kept in the params, when nothing is stored
     * here yet. Only a whole one is moved: both apps, each with its id and its key. The license's name was never
     * kept and stays empty, as do PaymentHood's signing secrets. One statement puts the connection into
     * `custom_data` and takes the old values out of the params, so the connection is never in neither place. Old
     * values that are not a whole connection are only taken out.
     *
     * @return array<string, string>|null The connection that was moved, or null when there was none to move.
     */
    private function moveLegacyConnection(array $data, array $params): ?array
    {
        $kept = $this->withoutLegacyParams($params);

        // Nothing of an earlier version is there, as at every read but the first after an update: nothing is written.
        if ($kept === $params) {
            return null;
        }

        $legacy = array_fill_keys(self::FIELDS, '');

        foreach (self::LEGACY_PARAMS as $name) {
            $legacy[$name] = is_string($params[$name] ?? null) ? $params[$name] : '';
        }

        $whole = $legacy['sandbox_app_id'] !== '' && $legacy['sandbox_token'] !== ''
            && $legacy['live_app_id'] !== '' && $legacy['live_token'] !== '';

        if (!$whole) {
            $this->write(null, $kept);

            return null;
        }

        $data[self::DATA_KEY] = $legacy;

        $this->write($data, $kept);

        return $legacy;
    }

    private function withoutLegacyParams(array $params): array
    {
        return array_diff_key($params, array_flip(self::LEGACY_PARAMS));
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

    /**
     * Write `custom_data`, the params, or both in one statement. A column that is not given (null) is left as it is;
     * one of the two is always given.
     */
    private function write(?array $data, ?array $params = null): void
    {
        $db    = $this->db;
        $query = $db->getQuery(true)->update($db->quoteName('#__extensions'));

        if ($data !== null) {
            $query->set($db->quoteName('custom_data') . ' = ' . $db->quote($data === [] ? '' : json_encode($data, JSON_THROW_ON_ERROR)));
        }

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
