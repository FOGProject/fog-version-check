<?php
/**
 * fogproject.org/version/index.php
 *
 * Reports the newest version of each FOG branch, and tells a server that
 * POSTs its own FOG_VERSION whether it is current.
 *
 * The versions come from versions.json in the web root. The website build
 * writes that file (tools/fetch-versions.sh in FOGProject/fogproject.org).
 * This script only reads and compares, so it never calls GitHub.
 *
 * Deployed as a git checkout of FOGProject/fog-version-check. See README.md.
 */

const VERSIONS_FILE = __DIR__ . '/../versions.json';

/**
 * The published versions, keyed by the request parameter each one answers to.
 *
 * 'beta' is the working-X.Y branch: a nightly that can have bugs but does not
 * break FOG as a whole. FOG publishes no alpha.
 *
 * @return array '' for a branch that is not published, and for every branch
 *               when the file cannot be read
 */
function publishedVersions()
{
    $data = json_decode((string) @file_get_contents(VERSIONS_FILE), true);
    $versions = [];
    foreach (['stable', 'dev', 'beta', 'rc'] as $key) {
        $value = is_array($data) && isset($data[$key]) ? $data[$key] : '';
        $versions[$key] = is_string($value) && preg_match('/^[0-9A-Za-z.-]+$/D', $value) ? $value : '';
    }
    return $versions;
}

/**
 * The branch $version is current on, or '' when it is out of date.
 *
 * The file is as old as the last website build, so a server that just updated
 * can be NEWER than it. Such a server is current, so beta, rc and dev-branch
 * compare by order and not by equality.
 */
function currentBranch($version, array $versions)
{
    // A stable install with no generated commons/version.php reports the bare
    // release, 1.6.1. The file says 1.6.1.0. Both mean build 0 of 1.6.1
    // (FOGProject/fogproject#2247).
    if (preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
        $version .= '.0';
    }
    $reached = function ($key) use ($version, $versions) {
        if ($versions[$key] !== '') {
            return version_compare($version, $versions[$key], '>=');
        }
        // The file lists no such branch yet. A first beta or rc is newer than
        // every release; one left from a finished line is not.
        return version_compare($version, $versions['stable'], '>')
            && version_compare($version, $versions['dev'], '>');
    };
    if (preg_match('/^\d+\.\d+\.\d+-beta\.\d+$/D', $version)) {
        return $reached('beta') ? 'beta' : '';
    }
    if (preg_match('/^\d+(\.\d+)+-RC-\d+$/D', $version)) {
        return $reached('rc') ? 'rc' : '';
    }
    if (!preg_match('/^\d+(\.\d+){3}$/D', $version)) {
        return '';
    }
    if ($version === $versions['stable']) {
        return 'stable';
    }
    // Stable and dev-branch versions look the same. A build of dev-branch's
    // release is judged by dev-branch's number: between the two numbers it is
    // an old dev-branch build. Any other version must be newer than both.
    $release = function ($v) {
        return implode('.', array_slice(explode('.', $v), 0, 3));
    };
    if ($release($version) === $release($versions['dev'])) {
        return $reached('dev') ? 'dev' : '';
    }
    return $reached('stable') && $reached('dev') ? 'stable' : '';
}

$versions = publishedVersions();

// JSON: any combination of ?stable, ?dev, ?beta, ?rc returns just those.
// ?alpha is the old name of ?beta. It still answers, for callers we cannot see.
$requested = array_intersect_key($versions + ['alpha' => $versions['beta']], $_REQUEST);
if ($requested) {
    // The 1.5 updater reads stable or dev, and takes an empty value as a new
    // version to download. An error with no body makes it stop instead.
    foreach (['stable', 'dev'] as $key) {
        if (isset($requested[$key]) && $requested[$key] === '') {
            http_response_code(503);
            exit;
        }
    }
    header('Content-Type: application/json');
    echo json_encode($requested);
    exit;
}

// Otherwise: the HTML blob the About page renders.
$labels = [
    'stable' => 'stable',
    'dev' => 'dev-branch',
    'beta' => 'beta-branch',
    'rc' => 'release-candidate',
];
$curversion = trim(isset($_REQUEST['version']) && is_string($_REQUEST['version']) ? $_REQUEST['version'] : '');
// Escaped: $curversion is reflected straight back out of the request.
$shown = htmlspecialchars($curversion, ENT_QUOTES);

// Never tell a server it is out of date because this side has no answer.
if ($versions['stable'] === '' || $versions['dev'] === '') {
    echo '<b>The latest FOG version is not available right now.</b><br/>';
    echo 'You are currently running version: ' . $shown;
    exit;
}

$running = currentBranch($curversion, $versions);
if ($running === '') {
    echo '<font face="arial" color="RED" size="4"><b>You are not running the most current version of FOG!</b></font>';
    echo '<p>You are currently running version: ' . $shown . '</p>';
    foreach ($versions as $key => $version) {
        // Not published, such as rc between releases: print no line.
        if ($version === '') {
            continue;
        }
        echo '<p>Latest ' . $labels[$key] . ' version is ' . $version . '</p>';
    }
} else {
    echo "<b>Your version of FOG is up to date.</b><br/>";
    echo "You're running the latest " . $labels[$running] . ' version: ' . $shown;
}
