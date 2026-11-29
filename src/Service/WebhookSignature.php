<?php
/**
 * The check of a webhook's signature. PaymentHood signs every webhook as the Standard Webhooks specification says, with
 * the signing secret of the app it comes from, in the headers webhook-id, webhook-timestamp and webhook-signature. (It
 * sends an older X-...-Signature header too, for another plugin's older check; that one is not read here.)
 *
 * Pure: no I/O, no globals, the time passed in. So tests/webhook-order-check.php checks it without Joomla.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

final class WebhookSignature
{
    public const VALID          = 'valid';
    public const MISSING        = 'missing';
    public const MALFORMED      = 'malformed';
    public const OUTSIDE_WINDOW = 'outside_window';
    public const MISMATCH       = 'mismatch';

    /** How far the signed time may be from the shop's clock, in seconds and either way. */
    public const TOLERANCE_SECONDS = 300;

    private const SECRET_PREFIX = 'whsec_';

    /** The headers, by the name verify() takes each one under. */
    private const HEADERS = ['id' => 'webhook-id', 'timestamp' => 'webhook-timestamp', 'signature' => 'webhook-signature'];

    /**
     * The three headers of a request: from $_SERVER, and from getallheaders() where $_SERVER lacks one (its names in
     * any case). A header that is not there is null.
     *
     * @param array<string, mixed> $server     $_SERVER
     * @param array<string, mixed> $allHeaders What getallheaders() gave, or [] where PHP has no such function.
     *
     * @return array{id: ?string, timestamp: ?string, signature: ?string}
     */
    public static function readHeaders(array $server, array $allHeaders): array
    {
        $byName = [];

        foreach ($allHeaders as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $byName[strtolower($name)] = $value;
            }
        }

        $headers = [];

        foreach (self::HEADERS as $key => $name) {
            $value         = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
            $headers[$key] = is_string($value) && $value !== '' ? $value : ($byName[$name] ?? null);
        }

        return $headers;
    }

    /**
     * Whether a webhook carries PaymentHood's signature of its id, its time and its body.
     *
     * @param string   $secret          The app's webhookSigningSecret, as PaymentHood gave it at the connect.
     * @param string   $rawBody         The body exactly as read from php://input: JSON encoded again has other bytes.
     * @param int      $now             The shop's clock, in Unix seconds.
     * @param int|null $clockDifference Set to the shop's clock minus the signed time, in seconds, once that time could
     *                                  be read: the log of an outside_window refusal tells which clock is wrong.
     *
     * @return string VALID, MISSING, MALFORMED, OUTSIDE_WINDOW or MISMATCH.
     */
    public static function verify(
        string $secret,
        ?string $id,
        ?string $timestamp,
        ?string $signature,
        string $rawBody,
        int $now,
        ?int &$clockDifference = null
    ): string {
        $clockDifference = null;

        if ($id === null || $id === '' || $timestamp === null || $timestamp === '' || $signature === null || trim($signature) === '') {
            return self::MISSING;
        }

        // One or more entries with a space between them, each "<version>,<signature>". Only v1 is known: an entry of
        // another version is passed over.
        $presented = [];

        foreach (explode(' ', $signature) as $entry) {
            if (str_starts_with($entry, 'v1,')) {
                $presented[] = substr($entry, 3);
            }
        }

        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1 || $presented === []) {
            return self::MALFORMED;
        }

        $clockDifference = $now - (int) $timestamp;

        if (abs($clockDifference) > self::TOLERANCE_SECONDS) {
            return self::OUTSIDE_WINDOW;
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, self::key($secret), true));
        $matched  = false;

        // Every entry is compared, the one that matches too, so the time taken tells nothing of which one it was.
        foreach ($presented as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }

        return $matched ? self::VALID : self::MISMATCH;
    }

    /**
     * The key a secret stands for, read as PaymentHood reads it (WebhookSigningSecrets.GetStandardKey): the bytes of its
     * base64, or of its base64url as a secret made before the standard one is, with "whsec_" before it or not. A secret
     * that is neither is its own text, "whsec_" and all.
     */
    public static function key(string $secret): string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $encoded = strtr($encoded, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $key     = base64_decode($encoded, true);

        return is_string($key) && $key !== '' ? $key : $secret;
    }
}
