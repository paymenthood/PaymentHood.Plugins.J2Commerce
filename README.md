# Paymenthood — J2Commerce Payment Plugin

A standard Joomla 4 / 5 / 6 payment plugin that integrates **Paymenthood** hosted-page checkout with **J2Commerce 6.x**. Buyers can pay with credit card, Apple Pay, Google Pay and any provider you connect in your Paymenthood dashboard.

| Item       | Value                                                                |
| ---------- | -------------------------------------------------------------------- |
| Joomla     | 4.x / 5.x / 6.x                                                      |
| J2Commerce | 6.x                                                                  |
| PHP        | 8.1+                                                                 |
| Plugin     | `plg_j2commerce_payment_paymenthood`                                 |
| Namespace  | `J2Commerce\Plugin\J2Commerce\PaymentPaymenthood`                    |
| Main class | `Paymenthood` (in `src/Extension/Paymenthood.php`)                   |
| Element    | `payment_paymenthood` (group `j2commerce`)                           |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider grid rendered on the J2Commerce payment page.
- Sandbox + Live credentials stored side-by-side; switch with one toggle.
- One-click connect to a PaymentHood project — no manual API keys, and no key ever shown in the settings page.
- Server-to-server webhook, checked by its `Bearer` token and by PaymentHood's signature (Standard Webhooks).
- The buyer's pages act on an order only for its buyer: their addresses carry a proof of the order, made with the site's secret.
- Idempotent order-status sync (webhook + return-page fallback).
- Custom admin fields:
  - `Setupbutton` — connect / manage Paymenthood gateways.
  - `Providers` — supported providers preview.
  - `Logviewer` — shows the absolute log-file path.
- Geo-zone restriction + min / max subtotal limits.
- Full Joomla logging into `plg_j2commerce_payment_paymenthood.php`.

## Installation

1. Build a zip of this folder:

   ```powershell
   Compress-Archive -Path * -DestinationPath plg_j2commerce_payment_paymenthood.zip
   ```

2. Install via **System → Install → Extensions** in Joomla.
3. Enable the plugin at **System → Plugins → `Paymenthood`** (group `j2commerce`).

## Configuration

1. Open the plugin settings as an administrator who may edit plugins.
2. Click **Connect to Paymenthood** in the Paymenthood card. Your browser goes to the PaymentHood console.
3. Sign in there, choose the project this shop belongs to (or make your first one) and confirm. A project is one live app and one sandbox app.
4. The console sends you back to the plugin settings, which now show **Connected to project** and the project's name, with the project id, the live app id and the sandbox app id. Your server fetches the two apps' keys itself and registers the webhook token with PaymentHood; the keys are stored on the server and never appear in the page.
5. Toggle **Sandbox mode** to switch environments. Connecting never changes this switch.
6. (Optional) Map order statuses for *success / pending / failed / cancelled*.
7. (Optional) Restrict by geo-zone or subtotal limits.

**Connect to another project** runs the same steps again and puts the project you choose in place of the connected one. **Disconnect** removes the stored connection: the shop then takes no PaymentHood payments until it is connected again.

> **Good to know:** the administrator must be served over HTTPS to connect (plain HTTP works only on `localhost` and `127.0.0.1`). A connect must be finished within 15 minutes, in the browser session that started it. A connection made by an earlier build of the plugin is carried over by an update: the shop stays connected, and the card shows the project by its id until you connect again.

## Webhook

Paymenthood calls this URL with `Authorization: Bearer <secret>`:

```
{SITE_URL}/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook
```

The secret is generated and registered automatically each time the shop is connected. The webhook handler checks, in this order:

1. the token, of the active app (sandbox or live);
2. PaymentHood's signature of the webhook (`webhook-id`, `webhook-timestamp`, `webhook-signature`, as the Standard Webhooks specification has them): an HMAC-SHA256 of the id, the time and the raw body, made with the same app's signing secret, which the shop fetches when it connects. The signed time must be within 5 minutes of the shop's clock.

A webhook that fails either check gets HTTP 401, and no order is read or changed; the log says why, without the secret, the headers or the body. Only then does the handler call Paymenthood's `GET /api/apps/{appId}/payments/referenceId:{orderId}` for authoritative state and update the order — idempotently.

A shop connected by an earlier version of the plugin has no signing secret stored: its webhooks are checked by the token alone, and the log says so each time, until it is connected again (**Connect to another project**, the same project). A secret rotated at the PaymentHood console makes every webhook fail the same way until the shop connects again.

## Buyer's pages

The pay action, the result page PaymentHood sends the buyer back to, and the cancel page act on the order named in their address only when the address carries that order's proof (`ph_proof`): an HMAC-SHA256 of the order id and J2Commerce's token of the order, keyed with the Joomla site's secret. Every address the plugin builds for the buyer carries it. Without it, nothing is paid, shown or changed: the visitor gets HTTP 403 and "This payment link is not valid. Please return to the shop." The cancel cancels only an order still waiting for payment (J2Commerce's *New*, or the pending status above), never one paid, failed, refunded or cancelled.

The proof does not depend on the session, so the buyer's links still work when the session ended while the buyer paid (a bank's page can take longer than Joomla's 15 minutes) or when a phone opens the return in another browser. A site with no secret in its configuration, or an order without a token, gets no payment link (the checkout says the payment is unavailable) and every such page refuses; the log says why, as an error.

> **Localhost:** webhooks cannot reach a private address. The plugin shows a banner and falls back to status sync on the buyer's return page (terminal states only — never downgrades to pending).

## Folder layout

```
payment_paymenthood.xml            — plugin manifest
payment_paymenthood.php            — bootstrap stub
script.php                         — installer script (PHP 8.1+ check)
services/provider.php              — DI service provider
src/Extension/Paymenthood.php
src/Field/{Setupbutton,Providers,Logviewer}Field.php
src/Service/ApiClient.php          — calls to the PaymentHood APIs
src/Service/ConnectionStore.php    — the connected project, its app ids, keys and secrets (kept outside the settings form)
src/Service/OrderProof.php         — the proof of an order that the buyer's addresses carry
src/Service/WebhookSignature.php   — the check of a webhook's signature
src/Helper/AssetVersion.php        — the address of a stylesheet, script or image with its version (?v=)
tests/webhook-order-check.php      — plain-PHP checks of the webhook and the buyer's pages (php tests/webhook-order-check.php; not installed)
tests/asset-version-check.php      — every file the plugin serves carries its version (php tests/asset-version-check.php; not installed)
tests/manifest-check.php           — the manifest names the website's update server (php tests/manifest-check.php; not installed)
tests/admin-theme-check.php        — the admin cards are dark exactly where the admin is (php tests/admin-theme-check.php; not installed)
layouts/field/{setupbutton,providers}.php
tmpl/{prepayment,postpayment,message}.php
language/en-GB/plg_j2commerce_payment_paymenthood.ini
language/en-GB/plg_j2commerce_payment_paymenthood.sys.ini
media/css/{setupbutton,providers}.css
media/js/setupbutton.js
images/logos/paymenthood-logo-{light,dark,plate}.png — plate: the light one on a white plate, the checkout's default image
```

## Events handled

| Event                                   | Purpose                                                                         |
| --------------------------------------- | ------------------------------------------------------------------------------- |
| `onJ2CommerceGetPaymentPlugins`         | Advertise the plugin in the payment-method picker                               |
| `onJ2CommerceGetPaymentOptions`         | Geo-zone + subtotal gate                                                        |
| `onJ2CommerceCalculateFees`             | No surcharge applied                                                            |
| `onJ2CommerceAcceptSubscriptionPayment` | Returns `false` (no subscriptions)                                              |
| `onJ2CommercePrePayment`                | Render the Paymenthood card                                                     |
| `onJ2CommercePostPayment`               | Display / cancel / process / callback                                           |
| `onJ2CommerceProcessWebhook`            | Server-to-server IPN                                                            |
| `onAjaxPaymenthood`                     | Connect / disconnect (admin only), checkout-methods JSON, pay redirect, webhook |
| `onBeforeRender`                        | Inject the provider-icon strip at checkout                                      |

## Releasing

A release raises `<version>` in `payment_paymenthood.xml`, tags the commit `v<version>` and attaches the plugin's zip, `paymenthood-j2commerece.zip`, to its GitHub release; the zip is the tagged files without `tests/`:

```
git archive --format=zip -o paymenthood-j2commerece.zip v<version> -- . ':(exclude).git*' ':(exclude)tests'
```

Joomla learns of the release from the update server the manifest names, <https://www.paymenthood.com/updates/joomla/plg_j2commerce_payment_paymenthood.xml>. The website builds it from `_data/integrations/j2commerce.yml`: the release raises `software.version` there and puts the zip's SHA-256 in `joomla_update.sha256`, which Joomla checks before it installs the update. `php tests/manifest-check.php` fails when the manifest names another update server.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [J2Commerce integration](https://www.paymenthood.com/integrations/j2commerce/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)

## License

GNU General Public License v2 or later.
