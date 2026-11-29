<?php
/**
 * The proof that an address naming an order came from that order's buyer: the HMAC-SHA256, in hex, of
 * "paymenthood-order|<order id>|<order token>", keyed with the Joomla site's secret. The token is J2Commerce's own
 * secret of the order. Only the shop can make the proof, as the site's secret never leaves configuration.php, and it is
 * one order's alone. It does not depend on the session, so the buyer's links still work once the session has ended
 * (a bank's page that takes longer than Joomla's session) or in another browser (a phone that hands the return on).
 *
 * Pure: no I/O, no globals. So tests/webhook-order-check.php checks it without Joomla.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

final class OrderProof
{
    /** The address parameter that carries the proof, beside J2Commerce's own parameters. */
    public const PARAM = 'ph_proof';

    public const VALID          = 'valid';
    public const MISSING        = 'missing';
    public const WRONG          = 'wrong';
    public const NO_SITE_SECRET = 'no_site_secret';
    public const NO_ORDER_TOKEN = 'no_order_token';

    /**
     * The proof for an order, or '' when there is nothing to make it with: no order id, an order without its token, or
     * a site without its secret. Made of less, it would be a proof that someone else could make too.
     */
    public static function make(string $orderId, string $orderToken, string $siteSecret): string
    {
        if ($orderId === '' || $orderToken === '' || $siteSecret === '') {
            return '';
        }

        return hash_hmac('sha256', 'paymenthood-order|' . $orderId . '|' . $orderToken, $siteSecret);
    }

    /**
     * Whether what an address carries is the order's proof: VALID, or why not. NO_SITE_SECRET and NO_ORDER_TOKEN are
     * the shop's own fault and no proof is ever valid then; MISSING is no proof, or one that is no text; WRONG is a
     * proof that is not this order's.
     *
     * @param mixed $presented What the address carries, as the request gave it.
     */
    public static function check(string $orderId, string $orderToken, string $siteSecret, mixed $presented): string
    {
        if ($siteSecret === '') {
            return self::NO_SITE_SECRET;
        }

        if ($orderToken === '') {
            return self::NO_ORDER_TOKEN;
        }

        if (!is_string($presented) || $presented === '') {
            return self::MISSING;
        }

        $expected = self::make($orderId, $orderToken, $siteSecret);

        return $expected !== '' && hash_equals($expected, $presented) ? self::VALID : self::WRONG;
    }
}
