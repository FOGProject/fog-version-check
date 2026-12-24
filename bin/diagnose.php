<?php
/**
 * Self-test for the version endpoint. Run ON THE HOST, as the web user:
 *
 *     sudo -u nginx php /var/www/html/website/version/bin/diagnose.php
 *
 * Answers the only question that ever comes up here -- "the site is reporting
 * the wrong version, is that GitHub, the cache, or the deploy?" -- by checking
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
    // The fingerprint that separates this file from older ones: only the
    // version that keys its cache on the git refs reads REPO_REFS. Older ones
    // spend four API calls on every refresh.
    $src = file_get_contents($index);
    line(
        'is the repo version',
        strpos($src, 'REPO_REFS') !== false,
        strpos($src, 'REPO_REFS') !== false ? 'yes' : 'NO -- an older index.php is on disk'
    );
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

head('GitHub');
$raw = 'https://raw.githubusercontent.com/FOGProject/fogproject';
$sources = [
    // 1.6 since the 1.6.0 release: lib/fog/system.class.php is gone (404).
    'stable' => "$raw/stable/packages/web/src/Base/System.php",
    'dev-branch' => "$raw/dev-branch/packages/web/src/Base/System.php",
];
foreach ($sources as $branch => $url) {
    $res = get($url);
    $ver = preg_match("/FOG_VERSION',\s*'([0-9A-Za-z.-]+)'/", $res['body'], $m) ? $m[1] : '';
    line(
        "source $branch",
        $ver !== '',
        $ver !== '' ? "HTTP {$res['code']} -> $ver" : "HTTP {$res['code']} {$res['err']}"
    );
}
// stable is answered from the newest release tag, not from a source file.
// See stableVersion() in index.php.
$res = get('https://api.github.com/repos/FOGProject/fogproject/releases?per_page=100');
$rels = json_decode($res['body'], true);
$tags = is_array($rels) ? array_values(array_filter(array_map(function ($r) {
    $t = isset($r['tag_name']) ? $r['tag_name'] : '';
    return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(\.[0-9]+)?$/', $t) ? $t : '';
}, $rels))) : [];
usort($tags, 'version_compare');
line(
    'releases API (stable)',
    count($tags) > 0,
    count($tags) > 0
        ? "HTTP {$res['code']} -> highest release " . end($tags)
        : "HTTP {$res['code']} {$res['err']}"
);
// index.php keys every answer on the git refs, read from git's smart-HTTP
// ref list rather than the API. If this fails, every answer goes stale.
$res = get('https://github.com/FOGProject/fogproject.git/info/refs?service=git-upload-pack');
$refs = preg_match_all('#[0-9a-f]{40} (refs/[^\x00\n]+)#', $res['body'], $m) ? $m[1] : null;
line(
    'git refs (info/refs)',
    $refs !== null,
    $refs !== null ? "HTTP {$res['code']} -> " . count($refs) . ' refs' : "HTTP {$res['code']} {$res['err']}"
);
// The beta branch is the highest working-X.Y, whose name changes per release
// line. Its version is the branch name plus a commit count. See index.php.
$beta = '';
foreach ($refs !== null ? $refs : [] as $ref) {
    if (preg_match('#^refs/heads/working-([0-9]+\.[0-9]+)$#', $ref, $m)
        && ($beta === '' || version_compare($m[1], $beta, '>'))
    ) {
        $beta = $m[1];
    }
}
if ($beta === '') {
    line('beta branch', $refs !== null, $refs !== null ? 'none published' : 'refs unknown');
} else {
    $res = get("https://api.github.com/repos/FOGProject/fogproject/compare/e445a422e9512ffe1a8e8ab57490dde1165f7de5...working-$beta?per_page=1&page=2");
    $cmp = json_decode($res['body'], true);
    line(
        "compare working-$beta",
        isset($cmp['ahead_by']),
        isset($cmp['ahead_by'])
            ? "HTTP {$res['code']} -> $beta.0-beta.{$cmp['ahead_by']}"
            : sprintf(
                'HTTP %s %s %s',
                $res['code'],
                $res['err'],
                isset($cmp['message']) ? '-- ' . $cmp['message'] : ''
            )
    );
}
// The release candidate lives on the highest rc-* branch, whose name changes
// per release. Resolved the same way as index.php and the installer.
$rc = '';
foreach ($refs !== null ? $refs : [] as $ref) {
    if (preg_match('#^refs/heads/rc-([0-9][0-9.]*)$#', $ref, $m)
        && ($rc === '' || version_compare($m[1], $rc, '>'))
    ) {
        $rc = $m[1];
    }
}
if ($rc === '') {
    // No rc-* branch is a real state between releases, not a failure.
    line('rc branch', $refs !== null, $refs !== null ? 'none published' : 'refs unknown');
} else {
    $res = get("$raw/rc-$rc/packages/web/src/Base/System.php");
    $ver = preg_match("/FOG_VERSION',\s*'([0-9A-Za-z.-]+)'/", $res['body'], $m) ? $m[1] : '';
    line(
        "source rc-$rc",
        $ver !== '',
        $ver !== '' ? "HTTP {$res['code']} -> $ver" : "HTTP {$res['code']} {$res['err']}"
    );
}
$rl = json_decode(get('https://api.github.com/rate_limit')['body'], true);
if (isset($rl['resources']['core'])) {
    $core = $rl['resources']['core'];
    line(
        'API rate limit',
        $core['remaining'] > 0,
        "{$core['remaining']}/{$core['limit']} left, resets " . date('H:i:s', $core['reset'])
    );
}

head('Cache');
$dir = $root . '/cache';
line('cache/ writable', is_writable($dir), $dir);
foreach (['stable-version.txt', 'dev-branch-version.txt', 'betabranch-version.txt', 'rc-version.txt'] as $name) {
    $path = "$dir/$name";
    if (!file_exists($path)) {
        line($name, true, 'absent -- will be fetched on the next request');
        continue;
    }
    // With no rc-* branch the endpoint answers rc as none and never reads
    // this file, so its old value would only mislead.
    if ($name === 'rc-version.txt' && $refs !== null && $rc === '') {
        line($name, true, 'not used -- no rc branch, the endpoint answers none');
        continue;
    }
    if ($name === 'betabranch-version.txt' && $refs !== null && $beta === '') {
        line($name, true, 'not used -- no working branch, the endpoint answers none');
        continue;
    }
    $age = time() - filemtime($path);
    line(
        $name,
        true,
        sprintf('%-18s %ds old%s', trim(file_get_contents($path)), $age, $age > 300 ? ' (re-asked once its refs move, or at 3600s)' : '')
    );
}
$path = "$dir/refs.txt";
line(
    'refs.txt',
    true,
    file_exists($path)
        ? count(file($path)) . ' refs, ' . (time() - filemtime($path)) . 's old'
        : 'absent -- will be fetched on the next request'
);

head($fail ? "$fail check(s) FAILED" : 'All checks passed');
echo "\nTo force a refresh, delete the cache and hit the endpoint:\n";
echo "  rm -f $dir/*.txt && curl -s 'https://fogproject.org/version/index.php?stable&dev&beta&rc'\n\n";

exit($fail ? 1 : 0);
