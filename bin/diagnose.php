<?php
/**
 * Self-test for the version endpoint. Run ON THE HOST, as the web user:
 *
 *     sudo -u nginx php /var/www/html/website/version/bin/diagnose.php
 *
 * Answers the only question that ever comes up here -- "the site is reporting
 * the wrong version, is that the build, the sync, or the deploy?" -- by checking
 * the three independently.
 *
 * Deliberately shares NO code with index.php. A diagnostic built on the thing
 * under test cannot tell you the thing under test is broken; running the same
 * curl by hand can.
 */

$root = dirname(__DIR__);
$fail = 0;

function head($t)
{
    echo "\n== $t ==\n";
}

function line($label, $ok, $detail)
{
    global $fail;
    if (!$ok) {
        $fail++;
    }
    printf("  [%s] %-28s %s\n", $ok ? 'ok' : 'FAIL', $label, $detail);
}

function get($url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'fogproject.org-version-check/diagnose',
    ]);
    $body = curl_exec($ch);
    $info = ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'err' => curl_error($ch)];
    curl_close($ch);
    $info['body'] = is_string($body) ? $body : '';

    return $info;
}

head('Deploy');
$index = $root . '/index.php';
line(
    'index.php present',
    is_readable($index),
    is_readable($index) ? $index : 'MISSING'
);
if (is_readable($index)) {
    line('index.php modified', true, date('Y-m-d H:i:s', filemtime($index)));
    // The fingerprint that separates this file from older ones, which asked
    // GitHub themselves.
    $new = strpos(file_get_contents($index), 'VERSIONS_FILE') !== false;
    line('reads versions.json', $new, $new ? 'yes' : 'NO -- an older index.php is on disk');
}
// The classic "I replaced the file and nothing changed": php-fpm is serving a
// cached COMPILE of the previous file. Only a reload clears it.
if (function_exists('opcache_get_configuration')) {
    $cfg = opcache_get_configuration()['directives'];
    $stale = empty($cfg['opcache.validate_timestamps'])
        || (int) $cfg['opcache.revalidate_freq'] > 60;
    line(
        'opcache revalidation',
        !$stale,
        $stale
            ? sprintf(
                'validate_timestamps=%s revalidate_freq=%s -- RELOAD php-fpm after a pull',
                var_export($cfg['opcache.validate_timestamps'], true),
                $cfg['opcache.revalidate_freq']
            )
            : 'timestamps validated, a pull takes effect on its own'
    );
} else {
    line('opcache revalidation', true, 'opcache not loaded in this SAPI');
}

head('versions.json');
// index.php reads the web root's copy. The website build writes the file and
// the server's fog-sync-site cron job copies it, so an old copy means one of
// those two stopped. GitHub Pages holds the newest build, which tells them apart.
$file = dirname($root) . '/versions.json';
$local = json_decode((string) @file_get_contents($file), true);
line('readable', is_array($local), $file);
$pages = get('https://fogproject.github.io/fogproject.org/versions.json');
$built = json_decode($pages['body'], true);
line('newest build', is_array($built), "HTTP {$pages['code']} {$pages['err']}");
foreach (['web root' => $local, 'newest build' => $built] as $label => $data) {
    if (!is_array($data) || !isset($data['generated'])) {
        continue;
    }
    // Builds are hourly, but GitHub can start a scheduled one hours late.
    $age = time() - strtotime($data['generated']);
    line("$label age", $age < 6 * 3600, sprintf('%s, %d min old', $data['generated'], $age / 60));
    foreach (['stable', 'dev', 'beta', 'rc'] as $key) {
        line("$label $key", true, isset($data[$key]) ? $data[$key] : 'none published');
    }
}

head($fail ? "$fail check(s) FAILED" : 'All checks passed');
echo "\nWeb root old, newest build fresh: the sync stopped. Run /usr/local/sbin/fog-sync-site --apply\n";
echo "Both old: the build stopped. See the Actions tab of FOGProject/fogproject.org\n\n";

exit($fail ? 1 : 0);
