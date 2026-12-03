<?php
// Plain-PHP checks of the plugin's manifest. No Joomla needed:
//   php tests/manifest-check.php
// Exits 1 when an expectation fails.
//
// Joomla learns of a release from the update server the manifest names: the website's update manifest for this
// plugin, built from the website's _data/integrations/j2commerce.yml, which a release raises with the version. An update
// server nobody answers at leaves every shop on the version it installed.

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

const UPDATE_SERVER = 'https://www.paymenthood.com/updates/joomla/plg_j2commerce_payment_paymenthood.xml';

$root     = dirname(__DIR__);
$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

$manifest = simplexml_load_file("$root/payment_paymenthood.xml");
check('the manifest parses', $manifest !== false);

$version = (string) ($manifest->version ?? '');
check("the manifest names a version ($version)", preg_match('/^\d+\.\d+\.\d+$/', $version) === 1);

// The order statuses are J2Commerce's own field, as its payment plugins have them: J2Store's (J2storeorderstatus) is gone
// from J2Commerce 6, where Joomla drew a text box of bare status ids instead (paymenthood-98's run on J2Commerce 6.6.6).
$statuses = $manifest->xpath('//field[starts-with(@name, "payment_status_")]') ?: array();
check('the four order statuses are J2Commerce\'s own status choice, none J2Store\'s', count($statuses) === 4
    && count(array_filter($statuses, function ($field) {
        return (string) $field['type'] === 'Orderstatus'
            && (string) $field['addfieldprefix'] === 'J2Commerce\\Component\\J2commerce\\Administrator\\Field';
    })) === 4
    && strpos((string) file_get_contents("$root/payment_paymenthood.xml"), 'J2storeorderstatus') === false);

$servers = $manifest->updateservers->server ?? array();
check('the manifest names one update server, the website\'s for this plugin', count($servers) === 1
    && (string) $servers[0]['type'] === 'extension' && trim((string) $servers[0]) === UPDATE_SERVER);

// Every other place that states the version: the README's table (which pads its cells, as a Markdown table may) and
// the newest entry of its version history.
$readme = (string) file_get_contents("$root/README.md");
check("README.md's table names the manifest's version ($version)",
    preg_match('/^\| Version +\| (\S+) +\|/m', $readme, $match) === 1 && $match[1] === $version);
check("README.md's version history starts with the manifest's version ($version)",
    preg_match('/^## Version history\s+- \*\*(\S+)\*\*/m', $readme, $match) === 1 && $match[1] === $version);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
