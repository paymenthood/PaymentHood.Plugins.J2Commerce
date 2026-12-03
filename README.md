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
| Version    | 1.2.0                                                                |
| API        | PaymentHood merchant API v2                                          |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider grid rendered on the J2Commerce payment page.
- Sandbox + Live credentials stored side-by-side; switch with one toggle.
- One-click connect to a PaymentHood project — no manual API keys, and no key ever shown in the settings page.
- PaymentHood's payment events, checked by their `Bearer` token and by PaymentHood's signature (Standard Webhooks).
- The buyer's pages act on an order only for its buyer: their addresses carry a proof of the order, made with the site's secret.
- Idempotent order-status sync (payment events + return-page fallback).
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
4. The console sends you back to the plugin settings, which now show **Connected to project** and the project's name, with the project id, the live app id and the sandbox app id. Your server fetches the two apps' keys of PaymentHood's merchant API v2 (`ph_live_…` for the live app, `ph_sandbox_…` for the sandbox app, each with more after its prefix; an answer with any other is refused) and their signing secrets itself, and gives each app's shop the site's events address with a token of its own; the keys are stored on the server and never appear in the page. Where PaymentHood does not take an app's events address, the connect is not finished: the settings say so, that app's card says **Payment events not set up**, and the app takes no payments (in its mode the checkout does not offer PaymentHood) until you connect again (**Connect to another project**, the same project).
5. Toggle **Sandbox mode** to switch environments. Connecting never changes this switch. The card says **Connected** only while both apps hold their keys, and each app's card tells its state: ready, **Setup incomplete** (no gateway yet), **Inactive** (its project takes no payments now, as `GET /v2/apps/{appId}` says), **Status unavailable** (PaymentHood could not be asked; never shown as a setup to complete) or **Payment events not set up**.
6. (Optional) Map order statuses for *success / pending / failed / cancelled*. Give each of them a status of its own: the same status for *pending* and *success* is not supported.
7. (Optional) Restrict by geo-zone or subtotal limits.

**Connect to another project** runs the same steps again and puts the project you choose in place of the connected one. **Disconnect** first tells both apps' shops to send their payment events no more (as far as PaymentHood can be reached), then removes the stored connection: the shop then takes no PaymentHood payments until it is connected again.

The shop gives PaymentHood and its buyers addresses on its public address, the one it was connected at: configuration.php's `live_site` where it is an `https` address (any other is ignored), else the site's address as the administrator's own request reached it when the connect started — never the host a later request names, which its sender chooses. A `live_site` set or changed since is taken at the next connect, which moves the payment events there with the buyers' pages, never before: connect again when the shop's address changes.

> **Good to know:** the administrator must be served over HTTPS to connect (plain HTTP works only on `localhost` and `127.0.0.1`), and PaymentHood sends payment events to an HTTPS address only. A connect must be finished within 15 minutes, in the browser session that started it.
>
> **Upgrading from 1.1.0 or earlier:** an earlier version connected the shop with keys of PaymentHood's merchant API v1, which this version does not use. Until you connect again, the settings show **Reconnect to PaymentHood** (for a v1 token in the stored connection, or where versions before 1.1.0 kept one in the plugin's params) and the checkout does not offer PaymentHood. Press it and choose the same project.

## Payment events

PaymentHood posts each change of the shop's payments to this address, as a CloudEvent with the payment's id, with `Authorization: Bearer <token>`:

```text
{SITE_URL}/index.php?option=com_ajax&plugin=paymenthood&group=j2commerce&format=raw&action=webhook
```

The connect gives this address and a new token to each app's shop (`PUT /api/apps/{appId}/shops/{shopId}/event-subscription` at the console API). The event handler checks, in this order:

1. the token: one of the connected apps' own, before anything of the request's body is read;
2. the body: 64 KB at most (413 otherwise), a CloudEvent whose `source` (`/v2/apps/{appId}`) names that same app;
3. PaymentHood's signature of the event (`webhook-id`, `webhook-timestamp`, `webhook-signature`, as the Standard Webhooks specification has them): an HMAC-SHA256 of the id, the time and the raw body, made with that app's signing secret, which the shop fetches when it connects. The signed time must be within 5 minutes of the shop's clock.

An event that fails a check gets HTTP 401 (400 for a body that is no event), and no order is read or changed; the log says why, without the token, the secret, the headers or the body. A `test` event, and one of a type this version does not act on, is answered 200 and does nothing; one with no type gets 400. The live app's events act whichever mode the shop is in, so a switch of the sandbox mode strands no payment; the sandbox app's act only while the shop is in sandbox mode (in live mode they are answered 200 and change nothing), so a test payment never settles an order of a live shop.

For a `payment.updated` event the handler reads the payment back, `GET /v2/apps/{appId}/payments/{paymentId}` with that app's key, never trusting the event for its state, and settles the order its `referenceId` names — idempotently. The answer is 2xx only for an event taken, 4xx for one that can never be (no such payment, or a reference that names no order), and 5xx for one that may be later: a stored connection that cannot be read now (500), an order that cannot be written (500), or PaymentHood's answer that is not the payment asked for, names no reference, has a status this version does not know or did not come (502). PaymentHood sends any event not answered 2xx again.

An order takes one payment, its own, bound to it (J2Commerce's transaction id, and in the transaction details its app and the payment's revision the order last took): the one the pay action made or found, or, where none is bound, the first one whose change the rules below allow. Nothing acts on an order of another payment method, on one bound to another payment, or on one that holds another gateway's transaction id; and a payment the rules turn away (a shortfall, another currency, a state that changes nothing) is never bound. An event or a return for any other payment changes nothing, and the log says so. Each change is judged under a lock of the order's row, on the order as it is then and on the payment read again there by its id from its app, never on an earlier read: a confirmation made meanwhile by another request is never overwritten, an older capture never confirms a refunded or failed order again, and a payment read at a revision older than the one the order took is passed over. J2Commerce's own store then writes the order, with its stock, downloads, events and history, and the plugin's line in the order's history is written in the same transaction.

A payment's state sets the order's status:

| Payment (v2)                                                  | Order status                                                                        |
| ------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| `captured`, `readyForFulfillment`                             | success, from New, pending, failed or cancelled, once the captured amount (`capturedAmount`: a payment without one never confirms), in the order's currency, is at least the order's total (else unchanged, and the log says why) |
| `captured`, refunded in whole, or its dispute `lost`          | failed (J2Commerce has no refunded or disputed status); a refund is whole only against the captured amount, in its currency |
| `captured`, a part refunded, or a dispute `open`              | unchanged, a note in the history of the order it is bound to (once)                 |
| `captured`, held for review, a refund on its way, or an outcome not known yet | unchanged                                                           |
| `failed`, `expired`                                           | failed, only for an order still waiting for payment                                |
| `canceled`                                                    | cancelled, only for an order still waiting for payment                             |
| `created`, `pending`, `authorized`                            | pending, from New alone: a settled order never goes back to pending                |
| a status this version does not know, or none                  | unchanged, nothing bound (an event is answered 502)                                 |

A secret rotated at the PaymentHood console makes every event fail the signature check until the shop connects again (**Connect to another project**, the same project).

## PaymentHood API calls

Payments go to the merchant API v2, `https://merchant-api.paymenthood.com/v2/apps/{appId}/…`, with the active app's key; a refusal is a problem (RFC 9457), told apart by its status and `code`. Every call has a 10 s connect timeout and a 30 s total. The log keeps a refusal's status, code and trace id; its detail, and any error of the connection, are redacted first (no address's query, nothing like a key, a secret or a token; a trace id — a UUID, 32 hex digits or a W3C traceparent — stays readable).

- **Checkout:** the method is offered only where `GET /v2/apps/{appId}/payment-profiles?currency={the cart's currency}` lists a gateway, the shop is connected with both apps' keys, and the active app's shop is subscribed to its payment events.
- **Pay:** `POST /v2/apps/{appId}/payments` with the order's id as `referenceId`, its total and currency, `captureMode: automatic`, the customer (the shop's user id, or `guest-<order id>` for a guest, the same at every try; the name, the e-mail, and the telephone where it is in E.164) and the return address with the order's proof. A payment sent again for the same order is answered (200), never made twice; one the order's reference holds with other input (`409 referenceConflict`) is gone on with only where its amount and currency are the order's. Then `POST /v2/apps/{appId}/payments/{paymentId}/checkout-sessions` makes the address the buyer is sent to, once the payment is bound to the order. A captured payment takes no session: the buyer goes to the result page, which shows it. An order paid already is not paid again. What the buyer sees otherwise: an inactive app (`appInactive`) or a shop not connected, the service-unavailable card (never the cancel page); a currency no gateway takes (`invalidPaymentProfile`), "This store can't take payments in this currency right now"; an answer that tells nothing for sure (none came, PaymentHood failed, a success with no payment of the order in it, a payment of a status this version does not know, the session could not be made, the binding could not be written), "The payment page couldn't be opened", with **Try again** for the same order; a refusal for good, "Payment could not be started". An order is paid with one payment, so where its payment ended unpaid, is of another amount or currency (a total edited since), or the order holds another payment or another gateway's transaction, the buyer sees "Please contact the store", with no **Try again**.
- **Result page and order card:** the payment bound to the order, `GET /v2/apps/{appId}/payments/{paymentId}` from the app it was made in, else `GET /v2/apps/{appId}/payments?referenceId={orderId}&pageSize=1` of the active app, which tells the order's payment, none, or that PaymentHood could not tell. An order the shop has confirmed shows as confirmed even when PaymentHood cannot be asked, and so does one it has taken further (processed, shipped, delivered) whose payment is captured in full and ready; one PaymentHood could not tell of is never shown as failed or expired, and an inactive app's shows the service-unavailable card. A card of what the pay action could not do is shown only while the order may still be paid: a link kept since shows the order as it is now. A payment nobody paid yet gets a **Continue Payment** button, which makes a new session. The order card's **View in Paymenthood** opens the order's recorded payment in the console by its id, `https://console.paymenthood.com/apps/{appId}/payments/{paymentId}`.
- **Cancel:** the cancel page reads the order's payment as the result page does, from the app it was made in. Only PaymentHood's word that the order's own payment is unpaid (`created`, `pending`, `failed`, `canceled` or `expired`) cancels an order still waiting for payment, and only then does the buyer read "Payment was cancelled". One captured or authorized is never cancelled there (one captured is applied); no payment found, an answer that tells nothing, a status this version does not know, a payment that is not the order's own, or a write that fails leaves the order as it is, and the buyer sees it as it is.
- **Payment events:** `GET /v2/apps/{appId}/payments/{paymentId}`, above.
- **Connect:** the console page `/connect?…&apiVersion=2`, then `POST https://console-api.paymenthood.com/api/projects/{projectId}/connections` with `{"codeVerifier": "…", "apiVersion": 2}`, then the two event subscriptions above. **Disconnect:** the same subscriptions with no address, each with its app's key.
- **Display only:** the console API's anonymous `GET /api/apps/{appId}/payment-profiles/payment-checkout-methods` gives the provider icons, which the merchant API's list of gateways lacks. The payment card's tiles are its methods of only the gateways `GET /v2/apps/{appId}/payment-profiles?currency=…` lists for the order's currency (matched by provider type; the card form where one of them takes cards); the icon strip beside the method at checkout shows the app's whole list. The settings card reads `GET /v2/apps/{appId}` for whether the app is active, and that console list for its setup: an app with no method in it has no gateway yet, and its card says **Setup incomplete**. The settings page's providers come from the anonymous `GET /api/apps/providers`.

## Buyer's pages

The pay action, the result page PaymentHood sends the buyer back to, and the cancel page act on the order named in their address only when the address carries that order's proof (`ph_proof`): an HMAC-SHA256 of the order id and J2Commerce's token of the order, keyed with the Joomla site's secret. Every address the plugin builds for the buyer carries it. Without it, nothing is paid, shown or changed: the visitor gets HTTP 403 and "This payment link is not valid. Please return to the shop." The cancel cancels only an order still waiting for payment (J2Commerce's *New*, or the pending status above), never one paid, failed, refunded or cancelled, and only on PaymentHood's word that its payment is unpaid (above).

The proof does not depend on the session, so the buyer's links still work when the session ended while the buyer paid (a bank's page can take longer than Joomla's 15 minutes) or when a phone opens the return in another browser. A site with no secret in its configuration, or an order without a token, gets no payment link (the checkout says the payment is unavailable) and every such page refuses; the log says why, as an error.

> **Localhost:** payment events cannot reach a private address. The plugin shows a banner and falls back to status sync on the buyer's return page (terminal states only — never downgrades to pending).

## Folder layout

```
payment_paymenthood.xml            — plugin manifest
payment_paymenthood.php            — bootstrap stub
script.php                         — installer script (PHP 8.1+ check)
services/provider.php              — DI service provider
src/Extension/Paymenthood.php
src/Field/{Setupbutton,Providers,Logviewer}Field.php
src/Service/ApiClient.php          — calls to the PaymentHood APIs (merchant API v2, console API)
src/Service/ConnectionStore.php    — the connected project, its app ids, shops, keys and secrets (kept outside the settings form)
src/Service/OrderProof.php         — the proof of an order that the buyer's addresses carry
src/Service/WebhookSignature.php   — the check of a payment event's signature (Standard Webhooks)
src/Helper/AssetVersion.php        — the address of a stylesheet, script or image with its version (?v=)
tests/webhook-order-check.php      — plain-PHP checks of the connect, the payment events, the buyer's pages and the settings card's states (php tests/webhook-order-check.php; not installed)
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
| `onJ2CommerceProcessWebhook`            | PaymentHood's payment events                                                    |
| `onAjaxPaymenthood`                     | Connect / disconnect (admin only), checkout-methods JSON, pay redirect, events  |
| `onBeforeRender`                        | Inject the provider-icon strip at checkout                                      |

## Releasing

A release raises `<version>` in `payment_paymenthood.xml`, tags the commit `v<version>` and attaches the plugin's zip, `paymenthood-j2commerece.zip`, to its GitHub release; the zip is the tagged files without `tests/`:

```
git archive --format=zip -o paymenthood-j2commerece.zip v<version> -- . ':(exclude).git*' ':(exclude)tests'
```

Joomla learns of the release from the update server the manifest names, <https://www.paymenthood.com/updates/joomla/plg_j2commerce_payment_paymenthood.xml>. The website builds it from `_data/integrations/j2commerce.yml`: the release raises `software.version` there and puts the zip's SHA-256 in `joomla_update.sha256`, which Joomla checks before it installs the update. `php tests/manifest-check.php` fails when the manifest names another update server, or when this README's table names another version than the manifest.

## Version history

- **1.2.0** — PaymentHood's merchant API v2: payments made once by the order's reference and paid through a checkout session, payment events (CloudEvents) checked by their app's token and signature and read back from PaymentHood, and a connect that fetches v2 keys and subscribes each app's shop to the events (a disconnect ends them). An order is changed only by its own payment, bound to it, and under a lock of its row, on the payment as PaymentHood holds it then: a settled order never goes back to pending, a payment that ended unpaid moves only an order still waiting for payment, an order is confirmed only for its whole total, captured, and a part refunded or an open dispute is a note in its history. An order is paid with one payment: where that one ended or is of another total, the buyer is asked to contact the store. The sandbox app's events act only in sandbox mode. The checkout offers PaymentHood only where a gateway takes the cart's currency, and the buyer sees what went wrong (another currency, a page that couldn't be opened) without an order ever shown as failed for an answer that did not come. A shop connected by an earlier version must connect again (**Reconnect to PaymentHood**); until then the checkout does not offer PaymentHood. The settings card's link opens the app's gateways in the console, and the order card's opens the payment there. The connect names the store's currency, so a new project's sandbox app gets a Test gateway in it and takes a sandbox payment at once. The store's currency is read where J2Commerce keeps it (its settings since 6.2.3, its configurations table before). The order statuses are J2Commerce 6's own status choices, where J2Commerce 6 showed text boxes of bare ids. A gateway with no icon (the sandbox's Test provider) gets a tile with its name and the pay button, and the setup cards say "No gateway takes EUR" where none takes the store's currency.
- **1.1.0** — The project connect, PaymentHood's new production addresses, security fixes, the hood mark and versioned files.
- **1.0.0** — First release.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [J2Commerce integration](https://www.paymenthood.com/integrations/j2commerce/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)

## License

GNU General Public License v2 or later.
