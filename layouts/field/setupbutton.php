<?php
/**
 * Setup button field layout — renders the Connect card, or the connected project with its ids, the Sandbox and Live
 * gateway cards, "Connect to another project" and "Disconnect".
 *
 * The buttons that connect or disconnect carry their action's address in data-ph-post. The script at the end sends
 * each as a POST of its own with Joomla's form token: this markup sits inside the settings form, which cannot hold
 * another form, and a submit button here would also be what the Enter key presses in any of the form's fields.
 *
 * @var array $displayData
 */

defined('_JEXEC') or die;

$isConnected     = !empty($displayData['isConnected']);
$needsReconnect  = !empty($displayData['needsReconnect']);
$isLocalhost     = !empty($displayData['isLocalhost']);
$connectUrl      = (string) ($displayData['connectUrl'] ?? '');
$disconnectUrl   = (string) ($displayData['disconnectUrl'] ?? '');
$formToken       = (string) ($displayData['formToken'] ?? '');
$projectName     = (string) ($displayData['projectName'] ?? '');
$projectId       = (string) ($displayData['projectId'] ?? '');
$liveAppId       = (string) ($displayData['liveAppId'] ?? '');
$sandboxAppId    = (string) ($displayData['sandboxAppId'] ?? '');
$logoLight       = (string) ($displayData['logoLight'] ?? '');
$logoDark        = (string) ($displayData['logoDark'] ?? '');
$apps            = is_array($displayData['apps'] ?? null) ? $displayData['apps'] : [];
$text            = $displayData['text'] ?? [];

$connectText           = (string) ($text['connect'] ?? 'Connect');
$manageText            = (string) ($text['manage'] ?? 'Manage Gateways');
$setupText             = (string) ($text['setup'] ?? 'Complete Setup');
$connectedText         = (string) ($text['connected'] ?? 'Connected');
$connectedToText       = (string) ($text['connectedTo'] ?? 'Connected to project %s');
$projectIdText         = (string) ($text['projectId'] ?? 'Project ID');
$liveAppIdText         = (string) ($text['liveAppId'] ?? 'Live app ID');
$sandboxAppIdText      = (string) ($text['sandboxAppId'] ?? 'Sandbox app ID');
$connectAnotherText    = (string) ($text['connectAnother'] ?? 'Connect to another project');
$disconnectText        = (string) ($text['disconnect'] ?? 'Disconnect');
$disconnectConfirmText = (string) ($text['disconnectConfirm'] ?? 'Disconnect this shop from PaymentHood?');
$notConnectedText      = (string) ($text['notConnected'] ?? 'Not connected');
$setupRequiredText     = (string) ($text['setupRequired'] ?? 'Setup required');
$reconnectText         = (string) ($text['reconnect'] ?? 'Reconnect to PaymentHood');
$reconnectNoticeText   = (string) ($text['reconnectNotice'] ?? '');
$sandboxText           = (string) ($text['sandbox'] ?? 'Sandbox');
$liveText              = (string) ($text['live'] ?? 'Live');
$inactiveText          = (string) ($text['inactive'] ?? 'Inactive');
$unavailableText       = (string) ($text['unavailable'] ?? 'Status unavailable');
$noGatewayForText      = (string) ($text['noGatewayFor'] ?? 'No gateway takes %s');
$unsubscribedText      = (string) ($text['unsubscribed'] ?? 'Payment events not set up');
$connectAgainText      = (string) ($text['connectAgain'] ?? 'Connect again');

$connectUrlEscaped    = htmlspecialchars($connectUrl, ENT_QUOTES, 'UTF-8');
$disconnectUrlEscaped = htmlspecialchars($disconnectUrl, ENT_QUOTES, 'UTF-8');
$logoLightEscaped     = htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8');
$logoDarkEscaped      = htmlspecialchars($logoDark, ENT_QUOTES, 'UTF-8');

// "Connected to project {name}", the name in bold. A connection carried over from an earlier version of the plugin
// has no name and shows by its project id: "Connected to project {id}". With neither, the card says "Connected".
$projectLabel    = $projectName !== '' ? $projectName : $projectId;
$connectedToHtml = $projectLabel !== ''
    ? str_replace(
        '%s',
        '<strong>' . htmlspecialchars($projectLabel, ENT_QUOTES, 'UTF-8') . '</strong>',
        htmlspecialchars($connectedToText, ENT_QUOTES, 'UTF-8')
    )
    : htmlspecialchars($connectedText, ENT_QUOTES, 'UTF-8');
?>
<style>
.ph-logo-dk{display:none}.ph-logo-lt{display:block}
[data-bs-theme="dark"] .ph-logo-lt,[data-ph-dark] .ph-logo-lt{display:none}
[data-bs-theme="dark"] .ph-logo-dk,[data-ph-dark] .ph-logo-dk{display:block}
@keyframes ph-skeleton-shimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}
.ph-card-disconnected.ph-is-loading{position:relative;overflow:hidden}
.ph-card-disconnected.ph-is-loading>*{opacity:0}
.ph-card-disconnected.ph-is-loading::before{content:'';position:absolute;inset:0;z-index:2;background:linear-gradient(#e2e8f0 0 0) 1.15rem 1rem/148px 40px no-repeat,linear-gradient(#e2e8f0 0 0) 11.2rem 1.35rem/270px 16px no-repeat,linear-gradient(#e2e8f0 0 0) 1.15rem calc(100% - 3rem)/190px 38px no-repeat,linear-gradient(90deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.72) 50%,rgba(255,255,255,0) 100%) 0 0/200% 100% no-repeat;animation:ph-skeleton-shimmer 1.15s ease-in-out infinite}
[data-bs-theme="dark"] .ph-card-disconnected.ph-is-loading::before,[data-ph-dark] .ph-card-disconnected.ph-is-loading::before{background:linear-gradient(#334155 0 0) 1.15rem 1rem/148px 40px no-repeat,linear-gradient(#334155 0 0) 11.2rem 1.35rem/270px 16px no-repeat,linear-gradient(#334155 0 0) 1.15rem calc(100% - 3rem)/190px 38px no-repeat,linear-gradient(90deg,rgba(15,23,42,0) 0%,rgba(148,163,184,.24) 50%,rgba(15,23,42,0) 100%) 0 0/200% 100% no-repeat}
.ph-connection-ids{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:.25rem 1rem;max-width:720px;margin:0 0 1rem;font-size:.875rem;color:#1e293b}
.ph-connection-ids dt{font-weight:600}
.ph-connection-ids dd{margin:0;font-family:monospace;overflow-wrap:anywhere}
.ph-connection-actions{display:flex;flex-wrap:wrap;gap:.5rem}
.ph-card-connected-title{min-width:0;overflow-wrap:anywhere}
[data-bs-theme="dark"] .ph-connection-ids,[data-ph-dark] .ph-connection-ids{color:#e2e8f0}
</style>

<?php if ($isLocalhost) : ?>
<style>
#ph-localhost-warn{display:flex!important;gap:12px;max-width:720px;margin:0 0 18px;padding:14px 16px;border-radius:10px;background:#fffbeb;border:1.5px solid #f59e0b;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;box-sizing:border-box}
#ph-localhost-warn p{margin:4px 0 10px;font-size:13px;line-height:1.55;color:#78350f}
#ph-localhost-warn strong{color:#92400e}
#ph-localhost-warn a{font-size:13px;font-weight:600;color:#b45309;text-decoration:underline}
#ph-localhost-warn-title{font-size:13px;font-weight:700;color:#92400e;margin:0}
</style>
<div id="ph-localhost-warn">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;width:20px;height:20px;color:#b45309;margin-top:1px"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    <div>
        <p id="ph-localhost-warn-title">Webhook delivery unavailable</p>
        <p>Your Joomla site is running on a <strong>localhost / private network URL</strong>. PaymentHood cannot reach a local/private network address, so its events address cannot be registered and the checkout does not offer PaymentHood.</p>
        <p style="margin-bottom:0">To take payments, deploy your site to a public URL or use a tunnel such as Cloudflare Tunnel or ngrok.</p>
        <a href="https://www.paymenthood.com/docs/test-your-checkout/#local-store" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin-top:6px">
            Learn how to set up a Cloudflare Tunnel &rarr;
        </a>
    </div>
</div>
<?php endif; ?>

<?php /* ── Connect banner — shown when no account has been connected yet, or only by an earlier version (Reconnect) ── */ ?>
<?php if (!$isConnected) : ?>
<div class="card mb-3 ph-card-disconnected ph-is-loading" style="max-width:720px; border:1px solid #000; box-shadow:none">
    <div class="card-header ph-card-disconnected-header d-flex align-items-center gap-3 fw-semibold">
        <div class="ph-logo-wrap">
            <img src="<?= $logoLightEscaped; ?>" alt="PaymentHood" class="ph-logo ph-logo-lt" loading="eager" decoding="async">
            <img src="<?= $logoDarkEscaped; ?>" alt="PaymentHood" class="ph-logo ph-logo-dk" loading="eager" decoding="async">
        </div>
        <span class="ph-card-disconnected-title"><?= htmlspecialchars($needsReconnect ? $reconnectText : $setupRequiredText, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <div class="card-body ph-card-disconnected-body">
        <?php if ($needsReconnect && $reconnectNoticeText !== '') : ?>
        <p class="ph-reconnect-notice"><?= htmlspecialchars($reconnectNoticeText, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
        <button type="button" class="btn btn-primary" data-ph-post="<?= $connectUrlEscaped; ?>">
            &#128279;&nbsp;<?= htmlspecialchars($needsReconnect ? $reconnectText : $connectText, ENT_QUOTES, 'UTF-8'); ?>
        </button>
    </div>
</div>
<?php endif; ?>

<?php /* ── Gateway cards — only shown when account is connected (sandbox + live) ── */ ?>
<?php if ($isConnected) : ?>
<div class="card mb-3 ph-card-connected">
    <div class="card-header ph-card-connected-header d-flex align-items-center gap-3 fw-semibold">
        <div class="ph-logo-wrap">
            <img src="<?= $logoLightEscaped; ?>" alt="PaymentHood" class="ph-logo ph-logo-lt" loading="eager" decoding="async">
            <img src="<?= $logoDarkEscaped; ?>" alt="PaymentHood" class="ph-logo ph-logo-dk" loading="eager" decoding="async">
        </div>
        <span class="ph-card-connected-title"><?= $connectedToHtml; ?></span>
    </div>
    <div class="card-body ph-card-connected-body">
<dl class="ph-connection-ids">
<?php if ($projectId !== '') : ?>
    <dt><?= htmlspecialchars($projectIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($projectId, ENT_QUOTES, 'UTF-8'); ?></dd>
<?php endif; ?>
    <dt><?= htmlspecialchars($liveAppIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($liveAppId, ENT_QUOTES, 'UTF-8'); ?></dd>
    <dt><?= htmlspecialchars($sandboxAppIdText, ENT_QUOTES, 'UTF-8'); ?></dt>
    <dd><?= htmlspecialchars($sandboxAppId, ENT_QUOTES, 'UTF-8'); ?></dd>
</dl>
<div class="ph-gateway-apps">
<?php foreach ($apps as $app) : ?>
    <?php if (!is_array($app)) { continue; } ?>
    <?php
    $mode             = (string) ($app['mode'] ?? '');
    $isSandbox        = $mode === 'sandbox';
    $modeLabel        = $isSandbox ? $sandboxText : $liveText;
    $modeSubtitle     = $isSandbox
        ? 'Test environment for trial transactions'
        : 'Production environment for real payments';
    $appState = (string) ($app['state'] ?? 'disconnected');
    // the store's currency, where no gateway of the app takes it: the card names it
    $appCurrency = preg_match('/^[A-Z]{3}$/D', (string) ($app['currency'] ?? '')) === 1 ? (string) $app['currency'] : '';
    $url      = htmlspecialchars((string) ($app['url'] ?? ''), ENT_QUOTES, 'UTF-8');
    $primary  = 'btn btn-primary btn-sm ph-gateway-card__action';
    $warning  = 'btn btn-warning btn-sm ph-gateway-card__action';
    $muted    = 'btn btn-outline-secondary btn-sm ph-gateway-card__action';

    // The card's look, status line and button by the app's state (SetupbuttonField::appState). A state PaymentHood could
    // not tell now says so, and is never shown as a setup to complete.
    [$stateClass, $statusLabel, $statusText, $btnClass] = match ($appState) {
        'ready'        => ['ready', $modeLabel . ' account is ready', $manageText, $primary],
        'incomplete'   => ['incomplete', $appCurrency !== '' ? sprintf($noGatewayForText, $appCurrency) : 'Setup incomplete', $setupText, $warning],
        'inactive'     => ['incomplete', $inactiveText, $manageText, $warning],
        'unavailable'  => ['disconnected', $unavailableText, $manageText, $muted],
        'unsubscribed' => ['incomplete', $unsubscribedText, $connectAgainText, $warning],
        default        => ['disconnected', $notConnectedText, $connectText, $muted],
    };
    $statusLabel = htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8');

    $modeIcon = $isSandbox
        ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2v6.5L4.5 18a2 2 0 0 0 1.7 3h11.6a2 2 0 0 0 1.7-3L14 8.5V2"/><path d="M9 2h6"/><path d="M7 14h10"/></svg>'
        : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/></svg>';

    // A connected app opens in the PaymentHood console. An app that is missing, or whose payment events PaymentHood did
    // not take, gets the connect action in its place.
    $opensConsole = !in_array($appState, ['disconnected', 'unsubscribed'], true) && $url !== '';
    ?>
    <div class="ph-gateway-card ph-gateway-card--<?= $mode; ?> ph-gateway-card--<?= $stateClass; ?> ph-is-loading">
        <div class="ph-gateway-card__accent"></div>
        <div class="ph-gateway-card__body">

            <div class="ph-gateway-card__head">
                <span class="ph-gateway-card__icon">
                    <?= $modeIcon; ?>
                </span>
                <div class="ph-gateway-card__title-wrap">
                    <div class="ph-gateway-card__title"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="ph-gateway-card__subtitle"><?= htmlspecialchars($modeSubtitle, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <div class="ph-gateway-card__status">
                <span class="ph-gateway-card__dot"></span>
                <span><?= $statusLabel; ?></span>
            </div>

            <?php if ($opensConsole) : ?>
            <a href="<?= $url; ?>" target="_blank" rel="noopener noreferrer" class="<?= htmlspecialchars($btnClass, ENT_QUOTES, 'UTF-8'); ?>">
                <?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8'); ?>
            </a>
            <?php else : ?>
            <button type="button" class="<?= htmlspecialchars($btnClass, ENT_QUOTES, 'UTF-8'); ?>" data-ph-post="<?= $connectUrlEscaped; ?>">
                <?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8'); ?>
            </button>
            <?php endif; ?>

        </div>
    </div>
<?php endforeach; ?>
</div>
<div class="ph-connection-actions">
    <button type="button" class="btn btn-secondary btn-sm" data-ph-post="<?= $connectUrlEscaped; ?>">
        <?= htmlspecialchars($connectAnotherText, ENT_QUOTES, 'UTF-8'); ?>
    </button>
    <button type="button" class="btn btn-danger btn-sm" data-ph-post="<?= $disconnectUrlEscaped; ?>" data-ph-confirm="<?= htmlspecialchars($disconnectConfirmText, ENT_QUOTES, 'UTF-8'); ?>">
        <?= htmlspecialchars($disconnectText, ENT_QUOTES, 'UTF-8'); ?>
    </button>
</div>
    </div>
</div>
<?php endif; ?>
<script>
(function(){
    var rel=function(el){if(el)el.classList.remove('ph-is-loading');};
    var visibleLogo=function(card){
        var logos=card.querySelectorAll('.ph-logo-lt,.ph-logo-dk'),vis=null;
        logos.forEach(function(img){if(window.getComputedStyle(img).display!=='none')vis=img;});
        return vis||logos[0]||null;
    };
    var settle=function(img,cb){
        if(!img){cb();return;}
        if(img.complete&&img.currentSrc){cb();return;}
        img.addEventListener('load',cb,{once:true});
        img.addEventListener('error',cb,{once:true});
    };
    // Disconnected "Connect" card — release once its header logo settles.
    document.querySelectorAll('.ph-card-disconnected').forEach(function(card){
        settle(visibleLogo(card),function(){rel(card);});
    });
    // Connected card — release the Sandbox/Live gateway cards (incl. the
    // Complete Setup button) once the header logo settles, so they get a real
    // skeleton instead of flashing for one frame. The timeout is a safety net
    // in case the image load/error events never fire (cached/blocked images).
    document.querySelectorAll('.ph-card-connected').forEach(function(card){
        var release=function(){
            card.querySelectorAll('.ph-gateway-card.ph-is-loading').forEach(rel);
        };
        settle(visibleLogo(card),release);
        window.setTimeout(release,2500);
    });
    // Connect, "Connect to another project" and Disconnect — each is sent as a POST of its own, with Joomla's form
    // token and nothing of the settings form. One press sends one request.
    var token=<?= json_encode($formToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var buttons=document.querySelectorAll('[data-ph-post]');
    buttons.forEach(function(button){
        button.addEventListener('click',function(){
            var question=button.getAttribute('data-ph-confirm');
            if(button.disabled||(question&&!window.confirm(question))){return;}
            buttons.forEach(function(other){other.disabled=true;});
            var form=document.createElement('form');
            var field=document.createElement('input');
            form.method='post';
            form.action=button.getAttribute('data-ph-post');
            field.type='hidden';
            field.name=token;
            field.value='1';
            form.appendChild(field);
            document.body.appendChild(form);
            form.submit();
        });
    });
    // Back from the PaymentHood console with the browser's Back button, the buttons work again.
    window.addEventListener('pageshow',function(){
        buttons.forEach(function(button){button.disabled=false;});
    });
}());
</script>