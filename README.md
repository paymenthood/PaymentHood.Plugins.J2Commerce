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
- One-click connect to a PaymentHood license — no manual API keys, and no key ever shown in the settings page.
- Server-to-server webhook with `Bearer` token verification.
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
3. Sign in there, choose the license this shop belongs to (or make your first one) and confirm. A license is one live app and one sandbox app.
4. The console sends you back to the plugin settings, which now show **Connected to license** and the license's name, with the license id, the live app id and the sandbox app id. Your server fetches the two apps' keys itself and registers the webhook token with PaymentHood; the keys are stored on the server and never appear in the page.
5. Toggle **Sandbox mode** to switch environments. Connecting never changes this switch.
6. (Optional) Map order statuses for *success / pending / failed / cancelled*.
7. (Optional) Restrict by geo-zone or subtotal limits.

**Connect to another license** runs the same steps again and puts the license you choose in place of the connected one. **Disconnect** removes the stored connection: the shop then takes no PaymentHood payments until it is connected again.

> **Good to know:** the administrator must be served over HTTPS to connect (plain HTTP works only on `localhost` and `127.0.0.1`). A connect must be finished within 15 minutes, in the browser session that started it. A connection made by an earlier build of the plugin is carried over by an update: the shop stays connected, and the card shows the license by its id until you connect again.

## Webhook

Paymenthood calls this URL with `Authorization: Bearer <secret>`:

```
{SITE_URL}/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook
```

The secret is generated and registered automatically each time the shop is connected. The webhook handler verifies the token, calls Paymenthood's `GET /api/apps/{appId}/payments/referenceId:{orderId}` for authoritative state, and updates the order — idempotently.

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
src/Service/ConnectionStore.php    — the connected license, its app ids, keys and secrets (kept outside the settings form)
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

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 30+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 30+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [J2Commerce integration](https://www.paymenthood.com/integrations/j2commerce/) · [Docs](https://docs.paymenthood.com) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://console.paymenthood.com/auth/signup)

## License

GNU General Public License v2 or later.
