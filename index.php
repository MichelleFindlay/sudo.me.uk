<?php
// ---- local config (version number + secrets) — see config.sample.php ----
require_once __DIR__ . '/config.php';

// ---- security headers ----
// a fresh nonce per response lets the page's own inline <style>/<script> blocks run
// without allowing 'unsafe-inline' for anything else; method files load from 'self'
$CSP_NONCE = base64_encode(random_bytes(16));
header_remove('X-Powered-By');
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$CSP_NONCE}'; style-src 'nonce-{$CSP_NONCE}'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; upgrade-insecure-requests");
header('Strict-Transport-Security: max-age=31536000');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=(), browsing-topics=(), web-share=(self)');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');

// ---- version & update check ----
$GITHUB_REPO = 'MichelleFindlay/sudo.me.uk';
$CACHE_FILE = sys_get_temp_dir() . '/sudo_me_uk_version_cache.json';
$CACHE_TTL = 3600; // seconds — don't hammer the GitHub API on every page load

function fetchLatestGithubVersion($repo) {
    $url = "https://api.github.com/repos/{$repo}/releases/latest";
    $context = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'header'  => "User-Agent: sudo.me.uk-version-check\r\nAccept: application/vnd.github+json\r\n",
            'timeout' => 3,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) return null;
    $data = json_decode($response, true);
    if (!isset($data['tag_name'])) return null;
    return ltrim($data['tag_name'], 'vV');
}

function getLatestVersion($repo, $cacheFile, $ttl, $currentVersion) {
    $cached = null;
    if (is_readable($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        // a cache entry recorded under a different $VERSION predates this deploy — its
        // "latest release" snapshot may be from before this version was even released,
        // so don't trust it just because it's within the TTL
        $sameDeploy = is_array($cached) && isset($cached['checked_version']) && $cached['checked_version'] === $currentVersion;
        if ($sameDeploy && isset($cached['fetched_at'], $cached['version']) && (time() - $cached['fetched_at']) < $ttl) {
            return $cached['version'];
        }
    }
    $latest = fetchLatestGithubVersion($repo);
    if ($latest !== null) {
        @file_put_contents($cacheFile, json_encode(['version' => $latest, 'fetched_at' => time(), 'checked_version' => $currentVersion]));
        return $latest;
    }
    // GitHub unreachable — fall back to a stale cache rather than showing nothing
    return (is_array($cached) && isset($cached['version'])) ? $cached['version'] : null;
}

$latestVersion = getLatestVersion($GITHUB_REPO, $CACHE_FILE, $CACHE_TTL, $VERSION);
// red whenever we can't positively confirm this build matches a published release —
// either a newer one exists, or there's no release published at all yet
$updateAvailable = $latestVersion === null || version_compare($latestVersion, $VERSION, '>');
$updateTitle = $latestVersion === null
    ? 'No published release found on GitHub — unable to verify this is up to date.'
    : "A newer version (v{$latestVersion}) is available on GitHub — go update!";
// this build is ahead of the latest published release — label it DEV rather than a version number
$isDevBuild = $latestVersion !== null && version_compare($VERSION, $latestVersion, '>');
$displayVersion = $isDevBuild ? 'DEV' : $VERSION;

// cache-busting query string for the lazy-loaded js/methods/*.js files: the newest mtime
// across all of them, so a CDN (which has no way to know a method file changed underneath
// an unchanged URL) is forced to fetch fresh content the moment any of them is edited,
// without needing a full $VERSION bump just to see a fix.
$JS_ASSET_VERSION = 0;
foreach (glob(__DIR__ . '/js/methods/*.js') ?: [] as $methodFile) {
    $JS_ASSET_VERSION = max($JS_ASSET_VERSION, (int)@filemtime($methodFile));
}

// ---- server-side destruction statistics (shared across every visitor) ----
// stored as a small JSON file under a dot-directory next to this script; a .htaccess
// alongside it denies direct HTTP access on Apache. Not a database — this is a one-file
// joke site, so a flock()-guarded JSON file is the right amount of infrastructure.
$STATS_DIR = __DIR__ . '/.data';
$STATS_FILE = $STATS_DIR . '/stats.json';
// salted hash of the visitor's IP, never the raw address, so we can count unique
// visitors without actually storing anyone's IP on disk.
const IP_HASH_SALT = 'sudo.me.uk-stats-v1';

function clientIpHash() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return hash('sha256', $ip . IP_HASH_SALT);
}

function statsRead($path) {
    if (!is_readable($path)) return ['total' => 0, 'methods' => new stdClass(), 'uniqueVisitors' => 0];
    $raw = @file_get_contents($path);
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) return ['total' => 0, 'methods' => new stdClass(), 'uniqueVisitors' => 0];
    $ips = (isset($data['ips']) && is_array($data['ips'])) ? $data['ips'] : [];
    return [
        'total'          => isset($data['total']) ? (int)$data['total'] : 0,
        'methods'        => (isset($data['methods']) && is_array($data['methods'])) ? $data['methods'] : new stdClass(),
        'uniqueVisitors' => count($ips),
    ];
}

// atomically increments the total + one method's count + the visitor's IP hash,
// guarded by a file lock so concurrent requests from different visitors can't
// clobber each other's writes
function statsRecord($dir, $path, $methodId, $ipHash) {
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fp = @fopen($path, 'c+');
    if (!$fp) return ['total' => 0, 'methods' => new stdClass(), 'uniqueVisitors' => 0];
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) $data = [];
    $total = isset($data['total']) ? (int)$data['total'] : 0;
    $methods = (isset($data['methods']) && is_array($data['methods'])) ? $data['methods'] : [];
    $ips = (isset($data['ips']) && is_array($data['ips'])) ? $data['ips'] : [];
    $total += 1;
    $methods[$methodId] = (isset($methods[$methodId]) ? (int)$methods[$methodId] : 0) + 1;
    $ips[$ipHash] = true;
    $out = ['total' => $total, 'methods' => $methods, 'ips' => $ips];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($out));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return ['total' => $total, 'methods' => $methods, 'uniqueVisitors' => count($ips)];
}

function statsReset($dir, $path) {
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $out = ['total' => 0, 'methods' => new stdClass(), 'ips' => new stdClass()];
    @file_put_contents($path, json_encode($out), LOCK_EX);
    return ['total' => 0, 'methods' => new stdClass(), 'uniqueVisitors' => 0];
}

if (isset($_GET['stats'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $action = $_GET['stats'];
    if ($action === 'get') {
        echo json_encode(statsRead($STATS_FILE));
        exit;
    }
    if ($action === 'record' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        $methodId = isset($body['method']) ? preg_replace('/[^0-9]/', '', (string)$body['method']) : '';
        if ($methodId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'invalid method']);
            exit;
        }
        echo json_encode(statsRecord($STATS_DIR, $STATS_FILE, $methodId, clientIpHash()));
        exit;
    }
    if ($action === 'reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        echo json_encode(statsReset($STATS_DIR, $STATS_FILE));
        exit;
    }
    http_response_code(400);
    echo json_encode(['error' => 'unknown stats action']);
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#000000">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<title>sudo rm -rf /* <?= $isDevBuild ? 'DEV' : 'v'.htmlspecialchars($VERSION) ?></title>
<style nonce="<?= $CSP_NONCE ?>">
  * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
  html, body {
    margin: 0; padding: 0; background: #000;
    height: 100%; height: 100dvh; width: 100%;
    overflow: hidden; font-family: "Courier New", monospace;
    -webkit-user-select: none; user-select: none;
    touch-action: manipulation; overscroll-behavior: none;
  }
  #stage { position: absolute; inset: 0; display: flex; flex-direction: column;
    align-items: center; justify-content: flex-end; }
  #scene { margin: 0; line-height: 1; white-space: pre; font-size: var(--fs, 12px);
    color: #9ad; text-shadow: none; width: 100%; text-align: center;
    flex: 1 1 auto; display: block; overflow: hidden; }
  #cmd { font-size: clamp(28px,7vw,84px); color:#f00; text-shadow:0 0 18px #f00;
    letter-spacing:4px; padding:12px 0; font-weight:bold; }
  #methodBox { border:1px solid #4a5568; border-radius:8px; padding:8px 14px;
    margin:0 6px 6px; background:rgba(10,14,22,0.72); text-align:center;
    box-shadow:0 0 14px rgba(0,0,0,.5); max-width:min(960px, 96vw);
    max-height:52vh; overflow-y:auto; -webkit-overflow-scrolling:touch;
    scrollbar-width:thin; scrollbar-color:#3a4658 transparent; }
  #methodBox::-webkit-scrollbar { width:6px; }
  #methodBox::-webkit-scrollbar-track { background:transparent; }
  #methodBox::-webkit-scrollbar-thumb { background:#3a4658; border-radius:3px; }
  #methodBox::-webkit-scrollbar-thumb:hover { background:#556680; }
  /* minimise: the picker shrinks to just its title line; tapping that line opens it again */
  #methodBox .mbTitle { position:relative; padding:0 36px; }
  #methodBox .mbMin { position:absolute; right:0; top:50%; transform:translateY(-50%); width:30px; height:26px; padding:0;
    font-family:"Courier New", monospace; font-weight:bold; font-size:15px; line-height:1; color:#8a97ac;
    background:rgba(255,255,255,0.04); border:1px solid #3a4658; border-radius:6px; cursor:pointer; touch-action:manipulation; }
  #methodBox .mbMin:hover { color:#dfe6f0; border-color:#5a6a86; }
  #methodBox .mbMiniMode { display:none; color:#ffb070; }
  #methodBox.mini { cursor:pointer; padding-top:6px; padding-bottom:6px; }
  #methodBox.mini > :not(.mbTitle) { display:none; }
  #methodBox.mini .mbTitle { margin-bottom:0; }
  #methodBox.mini .mbMiniMode { display:inline; }
  #methodBox .mbTitle { font-size:clamp(10px,2.4vw,16px); letter-spacing:2px;
    color:#c7d2e0; text-shadow:0 0 6px #38507a; margin-bottom:6px; }
  #methodBox .mbFilters { display:flex; flex-wrap:wrap; justify-content:center; gap:6px;
    margin-bottom:10px; }
  #methodBox .filterBtn { font-family:"Courier New", monospace; font-size:clamp(10px,1.8vw,13px);
    letter-spacing:0.5px; font-weight:bold; color:#8a97ac; background:rgba(255,255,255,0.04);
    border:1px solid #3a4658; border-radius:14px; padding:5px 12px; cursor:pointer;
    transition:transform .1s, background .15s, color .15s, border-color .15s; }
  #methodBox .filterBtn:hover { color:#dfe6f0; border-color:#5a6a86; transform:scale(1.05); }
  #methodBox .filterBtn.active { color:#0f0; border-color:#0f0; background:rgba(0,255,0,0.08);
    text-shadow:0 0 6px #0f0; }
  #methodBox .mbList { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:6px 10px;
    font-size:clamp(12px,2.2vw,18px); letter-spacing:0.5px; font-weight:bold; justify-items:stretch; }
  #methodBox .pick.mHidden { display:none; }
  /* seasonal methods outside their season: gone from the picker whatever the filter (their ?m= links still work) */
  #methodBox .pick.mOff { display:none !important; }
  #methodBox .filterBtn[data-cat="christmas"] { color:#ff6060; border-color:#30a050; }
  #methodBox .filterBtn[data-cat="christmas"].active { color:#fff; background:rgba(192,48,48,0.5); border-color:#30a050; text-shadow:0 0 6px #ff4040; }
  #methodBox .pick { cursor:pointer; padding:7px 6px; border-radius:5px; transition:transform .1s;
    white-space:nowrap; text-align:center; overflow:hidden; text-overflow:ellipsis;
    border:1px solid rgba(255,255,255,0.06); text-decoration:none; }
  #methodBox .pick:hover { transform:scale(1.08); filter:brightness(1.4); text-decoration:underline; }
  #methodBox .pick:active { transform:scale(0.94); filter:brightness(1.6); }
  #methodBox .m-sep { color:#5a6472; margin:0 6px; }
  #methodBox .m-nuke { color:#ff5030; text-shadow:0 0 8px #f00; }
  #methodBox .m-wave { color:#22aaff; text-shadow:0 0 8px #22aaff; }
  #methodBox .m-ast  { color:#ffffff; text-shadow:0 0 8px #fff; }
  #methodBox .m-gz   { color:#a86a30; text-shadow:0 0 8px #7a4a1a; }
  #methodBox .m-nap  { color:#ff8c1a; text-shadow:0 0 8px #ff6a00; }
  #methodBox .m-sun  { background:linear-gradient(0deg,#ff2a00,#ff8c00,#ffd000,#fff6a0);
    -webkit-background-clip:text; background-clip:text; -webkit-text-fill-color:transparent;
    color:#ffd000; text-shadow:0 0 10px #ff6a00; }
  #methodBox .m-alien { color:#39ff14; text-shadow:0 0 8px #39ff14; }
  #methodBox .m-zombie { color:#9caf3a; text-shadow:0 0 8px #4a5a14; }
  #methodBox .m-locust { color:#d9b45a; text-shadow:0 0 8px #8a6a1a; }
  #methodBox .m-torn  { color:#cdd6e0; text-shadow:0 0 8px #7a8694; }
  #methodBox .m-quake { color:#c68a4a; text-shadow:0 0 8px #6a3a10; }
  #methodBox .m-volc  { color:#ff7a2a; text-shadow:0 0 8px #ff2a00; }
  #methodBox .m-riot  { color:#ff9a3a; text-shadow:0 0 8px #b04010; }
  #methodBox .m-crash { color:#e0e6ee; text-shadow:0 0 8px #99a; }
  #methodBox .m-toxic { color:#7fff4a; text-shadow:0 0 8px #2a8a10; }
  #methodBox .m-iss   { color:#8ad0ff; text-shadow:0 0 8px #2a6a9a; }
  #methodBox .m-shark { color:#5ae0d0; text-shadow:0 0 8px #1a7a6a; }
  #methodBox .m-sauron { color:#ff6a3a; text-shadow:0 0 8px #b01000; }
  #methodBox .m-freeze { color:#dff2ff; text-shadow:0 0 8px #6ab0e0; }
  #methodBox .m-thanos { color:#d090ff; text-shadow:0 0 8px #6a20a0; }
  #methodBox .m-inc   { color:#aa9aee; text-shadow:0 0 8px #4a3a8a; }
  #methodBox .m-drag  { color:#ffb050; text-shadow:0 0 8px #c04000; }
  #methodBox .m-ai    { color:#33ff88; text-shadow:0 0 8px #00aa44; }
  #methodBox .m-bttf  { color:#80e0ff; text-shadow:0 0 8px #a040ff; }
  #methodBox .m-steel { color:#7a9aff; text-shadow:0 0 8px #c02020; }
  #methodBox .m-dino  { color:#aae050; text-shadow:0 0 8px #3a6a10; }
  #methodBox .m-satan { color:#ff4020; text-shadow:0 0 8px #800000; }
  #methodBox .m-titanic { color:#8ac0e0; text-shadow:0 0 8px #103a5a; }
  #methodBox .m-jum   { color:#7ad04a; text-shadow:0 0 8px #6a4a10; }
  #methodBox .m-naut  { color:#c090ff; text-shadow:0 0 8px #2a8a7a; }
  #methodBox .m-emp   { color:#a0f0ff; text-shadow:0 0 8px #2080c0; }
  #methodBox .m-war   { color:#b0b060; text-shadow:0 0 8px #4a4a20; }
  #methodBox .m-ghost { color:#fafaf0; text-shadow:0 0 8px #e02020; }
  #methodBox .m-frozen { color:#c0f0ff; text-shadow:0 0 8px #4a90c0; }
  #methodBox .m-land  { color:#c08a50; text-shadow:0 0 8px #4a2a10; }
  #methodBox .m-avp   { color:#8aff40; text-shadow:0 0 8px #a02020; }
  #methodBox .m-mortal { color:#e0b030; text-shadow:0 0 8px #8a6a20; }
  #methodBox .m-simp  { color:#ffd90f; text-shadow:0 0 8px #c89a00; }
  #methodBox .m-emu   { color:#c89050; text-shadow:0 0 8px #6a4020; }
  #methodBox .m-neil  { color:#c8ccd0; text-shadow:0 0 8px #4a4e54; }
  #methodBox .m-kool  { color:#ff2a40; text-shadow:0 0 8px #a00010; }
  #methodBox .m-goo   { color:#b8c4cc; text-shadow:0 0 8px #5a6068; }
  #methodBox .m-mine  { color:#6a8ad0; text-shadow:0 0 8px #203050; }
  #methodBox .m-triff { color:#7ad07a; text-shadow:0 0 8px #2a5a2a; }
  #methodBox .m-tikes { color:#ff4a30; text-shadow:0 0 8px #8a1010; }
  #methodBox .m-ion   { color:#7ad4ff; text-shadow:0 0 8px #2a5a8a; }
  #methodBox .m-ds    { color:#7affa0; text-shadow:0 0 8px #1a6a2a; }
  #methodBox .m-pride { background:linear-gradient(90deg,#e40303,#ff8c00,#ffed00,#008026,#004dff,#750787);
    -webkit-background-clip:text; background-clip:text; -webkit-text-fill-color:transparent;
    color:#ff9ad6; text-shadow:0 0 8px #a0308a; }
  #methodBox .m-joker { color:#7a2a9a; text-shadow:0 0 8px #3a1a4a; }
  #methodBox .m-squad { color:#e0c000; text-shadow:0 0 8px #4a1a6a; }
  #methodBox .m-squad2 { color:#4080ff; text-shadow:0 0 8px #1a2a6a; }
  #methodBox .m-monkeys { color:#8a6a3a; text-shadow:0 0 8px #4a2a10; }
  #methodBox .m-gta { color:#ffcc00; text-shadow:0 0 8px #ff3030; }
  #methodBox .m-sim { color:#7aca5a; text-shadow:0 0 8px #2a5a1a; }
  #methodBox .m-duke { color:#ff8000; text-shadow:0 0 8px #ff3000; }
  #methodBox .m-dolly { color:#ff8fc0; text-shadow:0 0 8px #a0308a; }
  #methodBox .m-curry { color:#e0203a; text-shadow:0 0 8px #ffd700; }
  #methodBox .m-wicked { background:linear-gradient(90deg,#1fae5a 50%,#ff6ec7 50%);
    -webkit-background-clip:text; background-clip:text; -webkit-text-fill-color:transparent;
    color:#1fae5a; text-shadow:0 0 8px #0a5a2a; }
  #methodBox .m-ltt { color:#ff7b00; text-shadow:0 0 8px #cc5c00; }
  #methodBox .m-tusk { color:#d0d4d8; text-shadow:0 0 8px #2a6a9a; }
  #methodBox .m-fart { color:#a0d040; text-shadow:0 0 8px #5a7a1a; }
  #methodBox .m-rubber { color:#3a3a3a; text-shadow:0 0 8px #8a2ab0; }
  #methodBox .m-tomato { color:#e0201a; text-shadow:0 0 8px #2a6a1a; }
  #methodBox .m-cocainebear { color:#a85a2a; text-shadow:0 0 8px #c81810; }
  #methodBox .m-catsdogs { color:#e0a458; text-shadow:0 0 8px #8a5a2a; }
  #methodBox .m-lube { color:#7fe0e8; text-shadow:0 0 8px #1a6a70; }
  #methodBox .m-who { color:#3a9ad0; text-shadow:0 0 8px #1a5a8a; }
  #methodBox .m-sd { color:#c89050; text-shadow:0 0 8px #6a3a18; }
  #methodBox .m-ricks { color:#4dff8a; text-shadow:0 0 8px #0d5c2e; }
  #methodBox .m-minecraft { color:#7ed321; text-shadow:0 0 8px #2a5a10; }
  #methodBox .m-toothpaste { color:#ff2fb0; text-shadow:0 0 8px #7a0a4a; }
  #methodBox .m-idiocracy { color:#c0e030; text-shadow:0 0 8px #4a6a10; }
  #methodBox .m-blobby { color:#ff5ac0; text-shadow:0 0 8px #a01a70; }
  #methodBox .m-dumpster { color:#4a9a5a; text-shadow:0 0 8px #ff6a00; }
  #methodBox .m-barney { color:#a0308a; text-shadow:0 0 8px #3aa050; }
  #methodBox .m-clash { color:#ff5ac0; text-shadow:0 0 8px #a0308a; }
  #methodBox .m-matilda { color:#8ab04a; text-shadow:0 0 8px #c0302a; }
  #methodBox .m-elmo { color:#e8262a; text-shadow:0 0 8px #ff8a1a; }
  #methodBox .m-pingu { color:#e8f0ff; text-shadow:0 0 8px #ff8a1a; }
  #methodBox .m-cheese { color:#ffd23a; text-shadow:0 0 8px #c08a10; }
  #methodBox .m-oops { color:#ffd890; text-shadow:0 0 8px #3a7aff; }
  #methodBox .m-pacman { color:#ffe600; text-shadow:0 0 8px #2121de; }
  #methodBox .m-goat { color:#f0ece4; text-shadow:0 0 8px #3a9a3a; }
  #methodBox .m-thx { color:#e8d8a0; text-shadow:0 0 8px #806020; }
  #methodBox .m-lego { color:#ffd500; text-shadow:0 0 8px #d01010; }
  #methodBox .m-thomas { color:#3a7aff; text-shadow:0 0 8px #d02020; }
  #methodBox .m-tankengine { color:#6ab0ff; text-shadow:0 0 8px #ff8a1a; }
  #methodBox .m-tubbies { color:#ffe066; text-shadow:0 0 8px #9a4ad0; }
  #methodBox .m-trashpanda { color:#c8c0b0; text-shadow:0 0 8px #5a5a6a; }
  #methodBox .m-doomx { color:#8ad040; text-shadow:0 0 8px #ff3010; }
  #methodBox .m-nokia { color:#9adf5a; text-shadow:0 0 8px #4a6a9a; }
  #methodBox .m-disney { color:#7fff7f; text-shadow:0 0 8px #3a6aff; }
  #methodBox .m-nature { color:#a8e080; text-shadow:0 0 8px #2a7a2a; }
  #methodBox .m-teamamerica { color:#ffffff; text-shadow:0 0 8px #c02020; }
  #methodBox .m-blessed { color:#ff4040; text-shadow:0 0 8px #ffd020; }
  #methodBox .m-redbull { color:#ffcc33; text-shadow:0 0 8px #c81e3c; }
  #methodBox .m-doommusic { color:#ff4020; text-shadow:0 0 8px #ffa020; }
  #methodBox .m-bigbird { color:#ffe040; text-shadow:0 0 8px #ff8a1a; }
  #methodBox .m-grimace { color:#a050e0; text-shadow:0 0 8px #ff70d0; }
  #methodBox .m-jingle { color:#ff4040; text-shadow:0 0 8px #30c050; }
  #methodBox .m-snowman { color:#e8f6ff; text-shadow:0 0 8px #40a0ff; }
  #methodBox .m-polar { color:#ffd040; text-shadow:0 0 8px #b03a3a; }
  #methodBox .m-spirited { color:#ffd040; text-shadow:0 0 8px #c03030; }
  #methodBox .m-cola { color:#ff3030; text-shadow:0 0 8px #ffffff; }
  #methodBox .m-grinch { color:#5cbf2a; text-shadow:0 0 8px #e02020; }
  #methodBox .m-nye { color:#ffd040; text-shadow:0 0 8px #c9a0ff; }
  #methodBox .m-cracker { color:#ff4040; text-shadow:0 0 8px #ffd040; }
  #methodBox .m-advent { color:#e8e0c8; text-shadow:0 0 8px #c03030; }
  #methodBox .m-snowinv { color:#e8f6ff; text-shadow:0 0 8px #ff2020; }
  #methodBox .m-jack { color:#ff8020; text-shadow:0 0 8px #a050e0; }
  #methodBox .m-violent { color:#ff3030; text-shadow:0 0 8px #ffffff; }
  /* animated flame gradient text (for the SUN command) */
  .flametext { background:linear-gradient(0deg,#c81400,#ff2a00,#ff8c00,#ffd000,#fff6a0);
    background-size:100% 300%; -webkit-background-clip:text; background-clip:text;
    -webkit-text-fill-color:transparent; color:#ffb000;
    filter:drop-shadow(0 0 16px #ff5a00); animation:flameShift 0.8s linear infinite; }
  @keyframes flameShift { 0%{background-position:50% 0%;} 100%{background-position:50% 300%;} }
  #sub { font-size: clamp(11px,2.5vw,22px); color:#ff0; text-shadow:0 0 8px #ff0; padding-bottom:14px; }
  .blink { animation: blink 0.55s steps(1) infinite; }
  @keyframes blink { 50% { opacity: 0; } }
  .shake { animation: shake 0.08s infinite; }
  @keyframes shake {
    0%{transform:translate(2px,1px)} 25%{transform:translate(-2px,-1px)}
    50%{transform:translate(1px,-2px)} 75%{transform:translate(-1px,2px)}
    100%{transform:translate(2px,-1px)} }
  #flash { position:absolute; inset:0; background:#fff; opacity:0; pointer-events:none; }
  /* wanted-system citywide alert: a pulsing red vignette at max heat, never intercepts clicks */
  #wantedAlert { position:absolute; inset:0; z-index:5; pointer-events:none; opacity:0; transition:opacity .3s;
    background:radial-gradient(ellipse at center, rgba(255,0,0,0) 55%, rgba(255,0,0,.35) 100%); }
  #wantedAlert.on { opacity:1; animation: wantedPulse 1s ease-in-out infinite; }
  @keyframes wantedPulse { 0%,100% { opacity:.55; } 50% { opacity:1; } }
  #topBar { position:absolute; top:max(10px, env(safe-area-inset-top)); right:max(10px, env(safe-area-inset-right)); z-index:10;
    display:flex; align-items:center; gap:8px; }
  #topBarLeft { position:absolute; top:max(10px, env(safe-area-inset-top)); left:max(10px, env(safe-area-inset-left)); z-index:10;
    display:flex; align-items:center; gap:8px; }
  #versionBox { background:#111; color:#0f0; border:1px solid #0f0; font-family:"Courier New",monospace;
    font-size:14px; padding:10px 12px; min-height:40px; display:flex; align-items:center;
    text-shadow:0 0 6px #0f0; box-shadow:0 0 10px rgba(0,255,0,.3); border-radius:5px; opacity:0.85; }
  #versionBox.update-needed { background:#2a0505; color:#ff4040; border-color:#ff4040;
    text-shadow:0 0 8px #ff4040; box-shadow:0 0 12px rgba(255,0,0,.5); opacity:1; cursor:help; }
  #githubBtn { background:#111; color:#0f0; border:1px solid #0f0;
    min-height:40px; min-width:40px; padding:8px; display:flex; align-items:center; justify-content:center;
    box-shadow:0 0 10px rgba(0,255,0,.3); border-radius:5px; touch-action:manipulation; }
  #githubBtn svg { width:20px; height:20px; fill:currentColor; filter:drop-shadow(0 0 4px #0f0); }
  #githubBtn:hover { background:#0f0; color:#000; }
  #githubBtn:active { background:#0f0; color:#000; transform:scale(0.94); }
  #statsBtn { background:#111; color:#0f0; border:1px solid #0f0;
    min-height:40px; min-width:40px; padding:8px; display:flex; align-items:center; justify-content:center;
    box-shadow:0 0 10px rgba(0,255,0,.3); border-radius:5px; touch-action:manipulation; cursor:pointer; }
  #statsBtn svg { width:20px; height:20px; fill:currentColor; filter:drop-shadow(0 0 4px #0f0); }
  #statsBtn:hover { background:#0f0; color:#000; }
  #statsBtn:active { background:#0f0; color:#000; transform:scale(0.94); }
  /* picker mode switch: City Wide (the destruction methods) or Cannon (the cannon's controls) */
  #methodBox .mbMode { display:inline-flex; margin:0 auto 10px; border:1px solid #3a4658; border-radius:16px; overflow:hidden; }
  #methodBox .modeBtn { font-family:"Courier New", monospace; font-size:clamp(11px,1.9vw,14px); font-weight:bold; letter-spacing:1px;
    color:#8a97ac; background:rgba(255,255,255,0.04); border:0; padding:6px 16px; min-height:32px; cursor:pointer;
    touch-action:manipulation; transition:background .15s, color .15s; }
  #methodBox .modeBtn + .modeBtn { border-left:1px solid #3a4658; }
  #methodBox .modeBtn:hover { color:#dfe6f0; }
  #methodBox .modeBtn[data-mode="city"][aria-checked="true"] { color:#0f0; background:rgba(0,255,0,0.1); text-shadow:0 0 6px #0f0; }
  #methodBox .modeBtn[data-mode="cannon"][aria-checked="true"] { color:#ffb070; background:rgba(255,144,80,0.14); text-shadow:0 0 6px #ff9050; }
  /* the cannon's controls, shown in the picker in Cannon mode, styled to match the method picker */
  #mbCannon { font-family:"Courier New", monospace; color:#c7d2e0; font-size:12px; }
  #mbCannon .cHint { color:#9ad; margin-bottom:8px; }
  #mbCannon .cHint.warn { color:#ff9050; }
  #mbCannon .cTabs { display:flex; flex-wrap:wrap; justify-content:center; gap:6px; margin-bottom:10px; }
  #mbCannon .cTabs button { font-family:inherit; font-size:clamp(10px,1.8vw,13px); letter-spacing:0.5px; font-weight:bold;
    color:#8a97ac; background:rgba(255,255,255,0.04); border:1px solid #3a4658; border-radius:14px; padding:5px 12px;
    cursor:pointer; touch-action:manipulation; transition:transform .1s, background .15s, color .15s, border-color .15s; }
  #mbCannon .cTabs button:hover { color:#dfe6f0; border-color:#5a6a86; transform:scale(1.05); }
  #mbCannon .cTabs button[aria-pressed="true"] { color:#ffb070; border-color:#ff9050; background:rgba(255,144,80,0.1); text-shadow:0 0 6px #ff9050; }
  #mbCannon .cTabs button[data-cat="christmas"] { color:#ff6060; border-color:#30a050; }
  #mbCannon .cTabs button[data-cat="christmas"][aria-pressed="true"] { background:#c03030; color:#fff; border-color:#30a050; text-shadow:none; }
  #mbCannon .cChoices[data-opt="ammo"] { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:6px 10px; }
  #mbCannon .cChoices[data-opt="ammo"] button { font-family:inherit; font-size:clamp(12px,2vw,16px); font-weight:bold; letter-spacing:0.5px;
    color:#ffc890; background:transparent; border:1px solid rgba(255,255,255,0.06); border-radius:5px; padding:7px 6px;
    cursor:pointer; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; touch-action:manipulation; transition:transform .1s; }
  #mbCannon .cChoices[data-opt="ammo"] button:hover { transform:scale(1.05); filter:brightness(1.3); text-decoration:underline; }
  #mbCannon .cChoices[data-opt="ammo"] button[aria-pressed="true"] { color:#000; background:#ff9050; box-shadow:0 0 10px rgba(255,144,80,.6); text-decoration:none; }
  #mbCannon .cChoices button.cHide { display:none; }
  #mbCannon .cDesc { margin:8px auto 10px; color:#ffe9a0; font-style:italic; line-height:1.35; max-width:640px; min-height:1.35em; }
  #mbCannon .cAim { display:flex; flex-wrap:wrap; gap:6px 24px; justify-content:center; margin-bottom:10px; }
  #mbCannon .cSlider { flex:1 1 200px; max-width:320px; text-align:left; }
  #mbCannon .cSlider .cLabel { display:flex; justify-content:space-between; }
  #mbCannon .cLabel { color:#0f0; letter-spacing:1px; font-weight:bold; }
  #mbCannon .cLabel b { color:#dfe6f0; }
  #mbCannon input[type=range] { width:100%; height:26px; margin:2px 0 0; accent-color:#ff9050; }
  #mbCannon .cFire { display:flex; flex-wrap:wrap; align-items:center; justify-content:center; gap:8px 12px; }
  #mbCannon .cChoices[data-opt="shots"] { display:flex; gap:5px; }
  #mbCannon .cChoices[data-opt="shots"] button { font-family:inherit; font-size:13px; font-weight:bold; background:#111; color:#0f0;
    border:1px solid #0f0; border-radius:5px; padding:6px 12px; min-height:34px; cursor:pointer; touch-action:manipulation; }
  #mbCannon .cChoices[data-opt="shots"] button:hover { background:#0f0; color:#000; }
  #mbCannon .cChoices[data-opt="shots"] button[aria-pressed="true"] { background:#0f0; color:#000; box-shadow:0 0 8px rgba(0,255,0,.5); }
  #mbCannon #cannonFireBtn { font-family:inherit; font-size:clamp(14px,2.4vw,18px); font-weight:bold; letter-spacing:3px;
    padding:8px 28px; min-height:40px; border-radius:20px; cursor:pointer; touch-action:manipulation;
    background:#111; color:#ff9050; border:1px solid #ff9050; box-shadow:0 0 12px rgba(255,144,80,.35); text-shadow:0 0 6px #ff5020; }
  #mbCannon #cannonFireBtn:hover, #mbCannon #cannonFireBtn:active { background:#ff9050; color:#000; text-shadow:none; }
  #mbCannon #cannonFireBtn:active { transform:scale(0.95); }
  #mbCannon #cannonFireBtn:disabled { opacity:.4; cursor:not-allowed; background:#111; color:#ff9050; transform:none; }
  /* hovering the cannon in the city: a tooltip pointing at its controls, and the Cannon switch pulses */
  #cannonTip { position:fixed; z-index:30; pointer-events:none; display:none; max-width:calc(100vw - 20px);
    background:rgba(10,14,22,.94); border:1px solid #d4a24a; color:#ffe9a0; font-family:"Courier New", monospace;
    font-size:12px; padding:6px 9px; border-radius:5px; box-shadow:0 0 10px rgba(212,162,74,.35); white-space:nowrap; }
  #cannonTip.show { display:block; }
  #scene.overCannon { cursor:pointer; }
  #methodBox .modeBtn.hint { animation: cannonHint .8s ease-in-out infinite; }
  @keyframes cannonHint { 50% { background:#ff9050; color:#000; text-shadow:none; } }
  /* share button: bottom-right corner, opens a small menu that pops upward */
  #shareBox { position:absolute; bottom:max(10px, env(safe-area-inset-bottom)); right:max(10px, env(safe-area-inset-right)); z-index:15;
    display:flex; flex-direction:column-reverse; align-items:flex-end; gap:8px; }
  #shareBtn { background:#111; color:#0f0; border:1px solid #0f0;
    min-height:44px; min-width:44px; padding:10px; display:flex; align-items:center; justify-content:center;
    box-shadow:0 0 10px rgba(0,255,0,.3); border-radius:50%; touch-action:manipulation; cursor:pointer; }
  #shareBtn svg { width:20px; height:20px; fill:currentColor; filter:drop-shadow(0 0 4px #0f0); }
  #shareBtn:hover { background:#0f0; color:#000; }
  #shareBtn:active { background:#0f0; color:#000; transform:scale(0.94); }
  #shareMenu { display:flex; flex-direction:column; gap:6px; background:rgba(10,14,22,0.92); border:1px solid #0f0;
    border-radius:8px; padding:8px; box-shadow:0 0 14px rgba(0,255,0,.25); }
  #shareMenu.hidden { display:none; }
  #shareMenu button { font-family:"Courier New", monospace; background:#111; color:#0f0; border:1px solid #0f0;
    border-radius:5px; padding:8px 12px; cursor:pointer; font-size:12px; white-space:nowrap; touch-action:manipulation; }
  #shareMenu button:hover { background:#0f0; color:#000; }
  #shareToast { position:absolute; bottom:56px; right:0; background:#0f0; color:#000; font-size:11px; font-weight:bold;
    padding:6px 10px; border-radius:5px; opacity:0; pointer-events:none; transition:opacity .25s; white-space:nowrap; }
  #shareToast.show { opacity:1; }
  /* wanted-system star HUD: only shown during the GTA method; glows yellow and flashes while pursued */
  #wantedBox { background:#111; color:#444; border:1px solid #333; font-family:"Courier New",monospace;
    font-size:16px; letter-spacing:3px; padding:9px 12px; min-height:40px; display:none; align-items:center;
    border-radius:5px; box-shadow:0 0 10px rgba(0,0,0,.3); opacity:0.85; transition:opacity .2s, color .2s, border-color .2s; }
  #wantedBox.wanted-active { color:#ffd400; border-color:#ffd400; text-shadow:0 0 8px #ffd400;
    box-shadow:0 0 14px rgba(255,212,0,.5); opacity:1; }
  #wantedBox.wanted-pursuit { animation: blink 0.5s steps(1) infinite; }
  #statsOverlay { position:fixed; inset:0; background:rgba(0,0,0,0.75); z-index:50;
    display:none; align-items:center; justify-content:center; padding:20px; }
  #statsOverlay.open { display:flex; }
  #statsPanel { background:#0a0e14; border:1px solid #0f0; border-radius:8px; padding:18px 20px;
    max-width:760px; width:100%; max-height:80vh; overflow-y:auto; box-shadow:0 0 24px rgba(0,255,0,.25);
    font-family:"Courier New", monospace; color:#c7d2e0; }
  #statsPanel h2 { margin:0 0 4px; font-size:16px; color:#0f0; text-shadow:0 0 8px #0f0; letter-spacing:1px; }
  #statsPanel .statsTotal { font-size:13px; color:#9ad; margin-bottom:12px; }
  #statsList { column-count:2; column-gap:20px; }
  #statsList .statsRow { display:flex; justify-content:space-between; gap:10px; padding:4px 0;
    border-bottom:1px solid rgba(255,255,255,0.06); font-size:13px; break-inside:avoid; -webkit-column-break-inside:avoid; }
  #statsList .statsRow .cnt { color:#0f0; font-weight:bold; min-width:2.5em; text-align:right; }
  #statsPanel .statsFooter { display:flex; justify-content:flex-end; gap:8px; margin-top:14px; }
  #statsPanel button { font-family:inherit; background:#111; color:#0f0; border:1px solid #0f0;
    border-radius:5px; padding:6px 12px; cursor:pointer; font-size:12px; touch-action:manipulation; }
  #statsPanel button:hover { background:#0f0; color:#000; }
  #resetBtn, #randomBtn {
    background:#111; color:#0f0; border:1px solid #0f0; font-family:"Courier New",monospace;
    font-size:14px; padding:10px 16px; min-height:40px; cursor:pointer; text-shadow:0 0 6px #0f0;
    box-shadow:0 0 10px rgba(0,255,0,.3); border-radius:5px; touch-action:manipulation; }
  #resetBtn:hover, #randomBtn:hover { background:#0f0; color:#000; }
  #resetBtn:active, #randomBtn:active { background:#0f0; color:#000; transform:scale(0.94); }
  #cmd, #sub { text-align:center; padding-left:8px; padding-right:8px; word-break:break-word; }
  #stage { padding-bottom:env(safe-area-inset-bottom); }

  /* ---- tablets / small landscape ---- */
  @media (max-width: 720px){
    #methodBox .mbList { grid-template-columns:repeat(3, minmax(0,1fr)); }
    #mbCannon .cChoices[data-opt="ammo"] { grid-template-columns:repeat(3, minmax(0,1fr)); }
    #cmd { letter-spacing:2px; padding:8px 0; }
  }
  /* ---- phones (portrait) ---- */
  @media (max-width: 480px){
    #methodBox { padding:6px 6px; margin:0 4px 4px; max-height:58vh; }
    #methodBox .mbList { grid-template-columns:repeat(3, minmax(0,1fr)); gap:4px 4px; font-size:11px; }
    #methodBox .pick { padding:6px 2px; border-radius:4px; white-space:normal; line-height:1.15; }
    #methodBox .mbTitle { font-size:10px; letter-spacing:1px; margin-bottom:4px; }
    #cmd { font-size:clamp(20px,6.5vw,34px); letter-spacing:1px; padding:5px 0; }
    #sub { font-size:11px; padding-bottom:6px; }
    #resetBtn, #randomBtn { font-size:12px; padding:8px 11px; min-height:36px; }
    #versionBox { font-size:12px; padding:8px 10px; min-height:36px; }
    #githubBtn { min-height:36px; min-width:36px; padding:6px; }
    #githubBtn svg { width:18px; height:18px; }
    #statsBtn { min-height:36px; min-width:36px; padding:6px; }
    #statsBtn svg { width:18px; height:18px; }
    #mbCannon .cChoices[data-opt="ammo"] { gap:4px 4px; }
    #mbCannon .cChoices[data-opt="ammo"] button { font-size:11px; padding:6px 2px; white-space:normal; line-height:1.15; border-radius:4px; }
    #mbCannon .cTabs { gap:4px; margin-bottom:6px; }
    #mbCannon .cTabs button { font-size:10px; padding:4px 8px; }
    #mbCannon .cDesc { font-size:11px; margin:6px auto 8px; }
    #mbCannon .cHint { display:none; }
    #wantedBox { font-size:13px; letter-spacing:2px; padding:7px 9px; min-height:36px; }
    #topBar { gap:6px; }
    #topBarLeft { gap:6px; }
    #statsPanel { padding:14px 12px; max-height:86vh; }
    #statsPanel h2 { font-size:13px; }
    #statsPanel .statsTotal { font-size:12px; }
    #statsList { column-count:1; }
    #statsList .statsRow { font-size:12px; }
  }
  /* very narrow phones: shrink tile text a touch more */
  @media (max-width: 380px){
    #methodBox .mbList { font-size:10px; gap:3px 3px; }
    #methodBox .pick { padding:5px 1px; }
  }
  /* ---- very short landscape (keep picker from eating the scene) ---- */
  @media (max-height: 430px){
    #methodBox { max-height:56vh; padding:5px 8px; }
    #methodBox .mbList { grid-template-columns:repeat(6, minmax(0,1fr)); gap:3px 5px; font-size:11px; }
    #methodBox .pick { padding:5px 3px; }
    #cmd { padding:4px 0; }
  }
</style>
<style nonce="<?= $CSP_NONCE ?>" id="paintColors"></style>
</head>
<body>
<div id="topBarLeft">
  <button id="statsBtn" aria-label="View destruction statistics" title="Statistics">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h16v2H2V2h2v18zm3-2h2V9H7v9zm5 0h2V4h-2v14zm5 0h2v-6h-2v6z"/></svg>
  </button>
  <div id="wantedBox" title="Wanted level">&#9734;&#9734;&#9734;&#9734;&#9734;</div>
</div>
<div id="topBar">
  <a id="githubBtn" href="https://github.com/MichelleFindlay/sudo.me.uk" target="_blank" rel="noopener noreferrer" aria-label="View source on GitHub">
    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8Z"/></svg>
  </a>
  <div id="versionBox"<?php if ($updateAvailable): ?> class="update-needed" title="<?= htmlspecialchars($updateTitle) ?>"<?php endif; ?>><?= $isDevBuild ? 'DEV' : 'v'.htmlspecialchars($VERSION) ?></div>
  <button id="randomBtn" aria-label="Random destruction" title="Random destruction">&#127921; RANDOM</button>
  <button id="resetBtn">&#8635; RESET</button>
</div>
<div id="stage">
  <pre id="scene"></pre>
  <div id="methodBox">
    <div class="mbTitle">PICK YOUR METHOD<span class="mbMiniMode"></span><button class="mbMin" aria-label="Minimise the picker" aria-expanded="true" title="Minimise">&#8211;</button></div>
    <div class="mbMode" role="radiogroup" aria-label="Destruction mode">
      <button class="modeBtn" data-mode="city" role="radio" aria-checked="true">City Wide</button>
      <button class="modeBtn" data-mode="cannon" role="radio" aria-checked="false">Cannon</button>
    </div>
    <div id="mbCity">
    <div class="mbFilters">
      <button class="filterBtn" data-cat="all">All</button>
      <button class="filterBtn active" data-cat="popular">Popular</button>
      <button class="filterBtn" data-cat="classic">Classic Disasters</button>
      <button class="filterBtn" data-cat="scifi">Kaiju &amp; Sci-Fi</button>
      <button class="filterBtn" data-cat="movie">Movies &amp; Games</button>
      <button class="filterBtn" data-cat="fun">Whimsical</button>
      <button class="filterBtn" data-cat="christmas">Christmas</button>
    </div>
    <div class="mbList">
      <a href="?m=0" class="m-nuke pick" data-method="0" data-cat="classic">Nuclear Bomb</a>
      <a href="?m=1" class="m-wave pick" data-method="1" data-cat="classic">Tsunami</a>
      <a href="?m=2" class="m-ast pick" data-method="2" data-cat="classic">Asteroid</a>
      <a href="?m=3" class="m-gz pick" data-method="3" data-cat="scifi">Godzilla</a>
      <a href="?m=4" class="m-nap pick" data-method="4" data-cat="classic">Napalm</a>
      <a href="?m=5" class="m-sun pick" data-method="5" data-cat="scifi">The Sun</a>
      <a href="?m=6" class="m-alien pick" data-method="6" data-cat="scifi">Aliens</a>
      <a href="?m=7" class="m-zombie pick" data-method="7" data-cat="scifi">Zombies</a>
      <a href="?m=8" class="m-locust pick" data-method="8" data-cat="classic">Locusts</a>
      <a href="?m=9" class="m-torn pick" data-method="9" data-cat="classic">Tornado</a>
      <a href="?m=10" class="m-quake pick" data-method="10" data-cat="classic">Earthquake</a>
      <a href="?m=11" class="m-volc pick" data-method="11" data-cat="classic">Volcano</a>
      <a href="?m=12" class="m-riot pick" data-method="12" data-cat="classic">Riots</a>
      <a href="?m=13" class="m-crash pick" data-method="13" data-cat="classic">Air Crash</a>
      <a href="?m=14" class="m-toxic pick" data-method="14" data-cat="classic">Toxic Waste</a>
      <a href="?m=15" class="m-iss pick" data-method="15" data-cat="classic">ISS Crash</a>
      <a href="?m=16" class="m-shark pick" data-method="16" data-cat="scifi">Sharknado</a>
      <a href="?m=17" class="m-sauron pick" data-method="17" data-cat="movie">Sauron</a>
      <a href="?m=18" class="m-freeze pick" data-method="18" data-cat="movie">Snowpiercer</a>
      <a href="?m=19" class="m-thanos pick" data-method="19" data-cat="movie">Thanos</a>
      <a href="?m=20" class="m-inc pick" data-method="20" data-cat="movie">Inception</a>
      <a href="?m=21" class="m-drag pick" data-method="21" data-cat="movie">Dragons</a>
      <a href="?m=22" class="m-ai pick" data-method="22" data-cat="scifi">AI Takeover</a>
      <a href="?m=23" class="m-bttf pick" data-method="23" data-cat="movie">Back to Future</a>
      <a href="?m=24" class="m-steel pick" data-method="24" data-cat="movie">Man of Steel</a>
      <a href="?m=25" class="m-dino pick" data-method="25" data-cat="movie">Jurassic Park</a>
      <a href="?m=26" class="m-satan pick" data-method="26" data-cat="movie">Satan</a>
      <a href="?m=27" class="m-titanic pick" data-method="27" data-cat="movie">Titanic</a>
      <a href="?m=31" class="m-jum pick" data-method="31" data-cat="movie">Jumanji</a>
      <a href="?m=28" class="m-naut pick" data-method="28" data-cat="movie">Baldur's Gate</a>
      <a href="?m=29" class="m-emp pick" data-method="29" data-cat="scifi">EMP</a>
      <a href="?m=30" class="m-war pick" data-method="30" data-cat="scifi">War</a>
      <a href="?m=32" class="m-ghost pick" data-method="32" data-cat="movie">Ghostbusters</a>
      <a href="?m=33" class="m-frozen pick" data-method="33" data-cat="movie">Frozen</a>
      <a href="?m=34" class="m-land pick" data-method="34" data-cat="classic">Landslide</a>
      <a href="?m=35" class="m-avp pick" data-method="35" data-cat="movie">Alien vs Pred</a>
      <a href="?m=36" class="m-mortal pick" data-method="36" data-cat="movie">Mortal Engines</a>
      <a href="?m=37" class="m-simp pick" data-method="37" data-cat="movie">Simpsons</a>
      <a href="?m=38" class="m-emu pick" data-method="38" data-cat="fun">Emu War</a>
      <a href="?m=39" class="m-neil pick" data-method="39" data-cat="fun">Neil the Seal</a>
      <a href="?m=40" class="m-kool pick" data-method="40" data-cat="fun">Kool-Aid</a>
      <a href="?m=41" class="m-goo pick" data-method="41" data-cat="scifi">Gray Goo</a>
      <a href="?m=42" class="m-mine pick" data-method="42" data-cat="fun">Mine Turtle</a>
      <a href="?m=43" class="m-triff pick" data-method="43" data-cat="movie">Triffids</a>
      <a href="?m=44" class="m-tikes pick" data-method="44" data-cat="fun">Little Tikes</a>
      <a href="?m=45" class="m-ion pick" data-method="45" data-cat="scifi">Ion Cannon</a>
      <a href="?m=46" class="m-ds pick" data-method="46" data-cat="movie">Death Star</a>
      <a href="?m=47" class="m-pride pick" data-method="47" data-cat="fun">LGBT Agenda</a>
      <a href="?m=48" class="m-joker pick" data-method="48" data-cat="movie">The Joker</a>
      <a href="?m=49" class="m-squad pick" data-method="49" data-cat="movie">Suicide Squad</a>
      <a href="?m=51" class="m-squad2 pick" data-method="51" data-cat="movie">Suicide Squad 2</a>
      <a href="?m=50" class="m-monkeys pick" data-method="50" data-cat="movie">12 Monkeys</a>
      <a href="?m=52" class="m-gta pick" data-method="52" data-cat="movie">GTA</a>
      <a href="?m=53" class="m-sim pick" data-method="53" data-cat="movie">Sim City</a>
      <a href="?m=54" class="m-duke pick" data-method="54" data-cat="movie">Duke Nukem 3D</a>
      <a href="?m=55" class="m-dolly pick" data-method="55" data-cat="fun">Dolly</a>
      <a href="?m=56" class="m-curry pick" data-method="56" data-cat="movie">Tim Curry</a>
      <a href="?m=57" class="m-wicked pick" data-method="57" data-cat="movie">Wicked</a>
      <a href="?m=58" class="m-ltt pick" data-method="58" data-cat="movie">LTT</a>
      <a href="?m=59" class="m-tusk pick" data-method="59" data-cat="movie">Melon Tusk</a>
      <a href="?m=60" class="m-fart pick" data-method="60" data-cat="fun">Fart</a>
      <a href="?m=61" class="m-rubber pick" data-method="61" data-cat="movie">Rubber</a>
      <a href="?m=62" class="m-tomato pick" data-method="62" data-cat="movie">Tomatoes</a>
      <a href="?m=63" class="m-cocainebear pick" data-method="63" data-cat="movie">Cocaine Bear</a>
      <a href="?m=64" class="m-catsdogs pick" data-method="64" data-cat="fun">Cats and Dogs</a>
      <a href="?m=65" class="m-lube pick" data-method="65" data-cat="fun">Lube</a>
      <a href="?m=66" class="m-who pick" data-method="66" data-cat="movie">Doctor Who</a>
      <a href="?m=67" class="m-sd pick" data-method="67" data-cat="fun">Sports Direct</a>
      <a href="?m=68" class="m-ricks pick" data-method="68" data-cat="movie">Ricks</a>
      <a href="?m=69" class="m-minecraft pick" data-method="69" data-cat="movie">Minecraft</a>
      <a href="?m=70" class="m-toothpaste pick" data-method="70" data-cat="fun">🐘's Toothpaste</a>
      <a href="?m=71" class="m-idiocracy pick" data-method="71" data-cat="movie">Idiocracy</a>
      <a href="?m=72" class="m-blobby pick" data-method="72" data-cat="fun">Blobby</a>
      <a href="?m=73" class="m-dumpster pick" data-method="73" data-cat="fun">Dumpster Fire</a>
      <a href="?m=74" class="m-barney pick" data-method="74" data-cat="fun">Barney</a>
      <a href="?m=75" class="m-clash pick" data-method="75" data-cat="fun">Blobby vs Barney</a>
      <a href="?m=76" class="m-matilda pick" data-method="76" data-cat="movie">Matilda</a>
      <a href="?m=77" class="m-elmo pick" data-method="77" data-cat="fun">Elmo</a>
      <a href="?m=78" class="m-pingu pick" data-method="78" data-cat="fun">Pingu</a>
      <a href="?m=79" class="m-cheese pick" data-method="79" data-cat="fun">Cheese</a>
      <a href="?m=80" class="m-oops pick" data-method="80" data-cat="fun">Oops</a>
      <a href="?m=81" class="m-pacman pick" data-method="81" data-cat="movie">Pac-Man</a>
      <a href="?m=82" class="m-goat pick" data-method="82" data-cat="movie">Goat Simulator</a>
      <a href="?m=83" class="m-thx pick" data-method="83" data-cat="movie">THX</a>
      <a href="?m=84" class="m-lego pick" data-method="84" data-cat="fun">Lego</a>
      <a href="?m=85" class="m-thomas pick" data-method="85" data-cat="movie">Thomas</a>
      <a href="?m=86" class="m-tankengine pick" data-method="86" data-cat="movie">Tank Engine</a>
      <a href="?m=87" class="m-tubbies pick" data-method="87" data-cat="fun">Teletubbies</a>
      <a href="?m=88" class="m-trashpanda pick" data-method="88" data-cat="fun">Trashpanda</a>
      <a href="?m=89" class="m-doomx pick" data-method="89" data-cat="movie">Doom Crossing</a>
      <a href="?m=90" class="m-nokia pick" data-method="90" data-cat="fun">Nokia 3310</a>
      <a href="?m=91" class="m-disney pick" data-method="91" data-cat="fun">Disney</a>
      <a href="?m=92" class="m-nature pick" data-method="92" data-cat="fun">Nature</a>
      <a href="?m=93" class="m-teamamerica pick" data-method="93" data-cat="movie">Team America</a>
      <a href="?m=94" class="m-blessed pick" data-method="94" data-cat="fun">Brian Blessed</a>
      <a href="?m=95" class="m-redbull pick" data-method="95" data-cat="fun">Red Bull</a>
      <a href="?m=96" class="m-doommusic pick" data-method="96" data-cat="movie">Doom Music</a>
      <a href="?m=97" class="m-bigbird pick" data-method="97" data-cat="fun">Big Bird</a>
      <a href="?m=98" class="m-grimace pick" data-method="98" data-cat="fun">Grimace</a>
      <a href="?m=99" class="m-jingle pick" data-method="99" data-cat="christmas">Jingle Impact</a>
      <a href="?m=100" class="m-snowman pick" data-method="100" data-cat="christmas">The Snowman</a>
      <a href="?m=101" class="m-polar pick" data-method="101" data-cat="christmas">Polar Express</a>
      <a href="?m=102" class="m-spirited pick" data-method="102" data-cat="christmas">Spirited</a>
      <a href="?m=103" class="m-cola pick" data-method="103" data-cat="christmas">Coca-Cola Lorry</a>
      <a href="?m=104" class="m-grinch pick" data-method="104" data-cat="christmas">The Grinch</a>
      <a href="?m=105" class="m-nye pick" data-method="105" data-cat="christmas">NYE Ball Drop</a>
      <a href="?m=106" class="m-cracker pick" data-method="106" data-cat="christmas">The Cracker</a>
      <a href="?m=107" class="m-advent pick" data-method="107" data-cat="christmas">Advent Calendar</a>
      <a href="?m=108" class="m-snowinv pick" data-method="108" data-cat="christmas">Snow Invasion</a>
      <a href="?m=109" class="m-jack pick" data-method="109" data-cat="christmas">Jack</a>
      <a href="?m=110" class="m-violent pick" data-method="110" data-cat="christmas">Violent Night</a>
    </div>
    </div>
    <div id="mbCannon" hidden>
      <div class="cHint" id="cannonMsg"></div>
      <div class="cTabs" role="group" aria-label="Ammo categories"></div>
      <div class="cChoices" data-opt="ammo"></div>
      <div class="cDesc" id="cannonDesc"></div>
      <div class="cAim">
        <label class="cSlider" for="cannonAngle"><span class="cLabel">ANGLE <b id="cannonAngleVal"></b></span>
          <input type="range" id="cannonAngle" min="10" max="85" step="1"></label>
        <label class="cSlider" for="cannonPower"><span class="cLabel">POWER <b id="cannonPowerVal"></b></span>
          <input type="range" id="cannonPower" min="1" max="10" step="1"></label>
      </div>
      <div class="cFire">
        <span class="cLabel">SHOTS</span>
        <div class="cChoices" data-opt="shots">
          <button data-val="1">1</button>
          <button data-val="3">3</button>
          <button data-val="5">5</button>
        </div>
        <button id="cannonFireBtn">FIRE</button>
      </div>
    </div>
  </div>
  <div id="cmd">sudo rm -rf /*</div>
  <div id="sub" class="blink">INCOMING...</div>
</div>
<div id="flash"></div>
<div id="wantedAlert"></div>
<div id="shareBox">
  <button id="shareBtn" aria-label="Share" title="Share">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 16.08c-.76 0-1.44.3-1.96.77L8.91 12.7c.05-.23.09-.46.09-.7s-.04-.47-.09-.7l7.05-4.11c.54.5 1.25.81 2.04.81 1.66 0 3-1.34 3-3s-1.34-3-3-3-3 1.34-3 3c0 .24.04.47.09.7L8.04 9.81C7.5 9.31 6.79 9 6 9c-1.66 0-3 1.34-3 3s1.34 3 3 3c.79 0 1.5-.31 2.04-.81l7.12 4.16c-.05.21-.08.43-.08.65 0 1.61 1.31 2.92 2.92 2.92 1.61 0 2.92-1.31 2.92-2.92s-1.31-2.92-2.92-2.92z"/></svg>
  </button>
  <div id="shareMenu" class="hidden">
    <button id="shareCurrentBtn">Share this destruction</button>
    <button id="shareSiteBtn">Share the site</button>
  </div>
  <div id="shareToast"></div>
</div>
<div id="statsOverlay">
  <div id="statsPanel">
    <h2>DESTRUCTION STATISTICS</h2>
    <div class="statsTotal" id="statsTotal">Total city destructions: 0</div>
    <div class="statsTotal" id="statsUnique">Unique visitors: 0</div>
    <div id="statsList"></div>
    <div class="statsFooter">
      <button id="statsCloseBtn">Close</button>
    </div>
  </div>
</div>
<div id="cannonTip" role="tooltip">Switch the picker below to CANNON to aim and fire me &#8600;</div>

<script nonce="<?= $CSP_NONCE ?>">
const scene=document.getElementById('scene'),cmd=document.getElementById('cmd'),
      sub=document.getElementById('sub'),flash=document.getElementById('flash'),
      stage=document.getElementById('stage'),root=document.documentElement,
      methodBox=document.getElementById('methodBox'),
      wantedBox=document.getElementById('wantedBox'),wantedAlert=document.getElementById('wantedAlert');

// ---- destruction statistics: total runs + per-method counts, stored server-side (shared across every visitor) ----
const statsBtn=document.getElementById('statsBtn'), statsOverlay=document.getElementById('statsOverlay'),
      statsTotal=document.getElementById('statsTotal'), statsUnique=document.getElementById('statsUnique'),
      statsList=document.getElementById('statsList'), statsCloseBtn=document.getElementById('statsCloseBtn');
const methodNames={};
methodBox.querySelectorAll('.pick').forEach(el=>{ methodNames[el.getAttribute('data-method')]=el.textContent; });
// Christmas: the picker's Christmas section (and the cannon's Christmas ammo) only appear from 15 November to
// 31 December every year, by the visitor's own date. Out of season the section is hidden, and RANDOM and the colour
// cycle skip it, but ?m= links to its methods still work.
function christmasSeason(){ const d=new Date(), m=d.getMonth(), day=d.getDate(); return (m===10 && day>=15) || m===11; }
const SEASONAL_OFF=new Set();
if(!christmasSeason()){
  methodBox.querySelectorAll('.pick[data-cat="christmas"]').forEach(el=>{ el.classList.add('mOff'); SEASONAL_OFF.add(el.getAttribute('data-method')); });
  const xmasBtn=methodBox.querySelector('.filterBtn[data-cat="christmas"]'); if(xmasBtn) xmasBtn.remove();
}
// direct-call links: ?m=<method id> launches that method immediately on load, skipping the picker
let pendingLaunchMethod=null;
(function(){
  try{
    const params=new URLSearchParams(location.search);
    const m=params.get('m');
    if(m!==null && methodNames.hasOwnProperty(m)) pendingLaunchMethod=parseInt(m,10);
  }catch(e){}
})();
function getShareableURL(methodId){
  const base=location.origin+location.pathname;
  return (methodId!==undefined && methodId!==null) ? base+'?m='+methodId : base;
}
let stats={total:0, methods:{}, uniqueVisitors:0};
const POPULAR_COUNT=12;   // how many top methods "Popular" shows
function normalizeStats(d){ return (d && typeof d==='object') ? { total:d.total||0, methods:d.methods||{}, uniqueVisitors:d.uniqueVisitors||0 } : {total:0, methods:{}, uniqueVisitors:0}; }
function fetchStats(){
  return fetch(location.pathname+'?stats=get', {cache:'no-store'})
    .then(r=>r.ok?r.json():null)
    .then(d=>{ stats=normalizeStats(d); })
    .catch(()=>{});
}
function recordDestruction(methodId){
  // optimistic local bump so the number feels instant; the server response is the source of truth
  stats.total=(stats.total||0)+1;
  stats.methods=stats.methods||{};
  stats.methods[methodId]=(stats.methods[methodId]||0)+1;
  fetch(location.pathname+'?stats=record', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({method:methodId})
  }).then(r=>r.ok?r.json():null).then(d=>{ if(d) stats=normalizeStats(d); }).catch(()=>{});
}
function renderStats(){
  statsTotal.textContent="Total city destructions: "+(stats.total||0);
  statsUnique.textContent="Unique visitors: "+(stats.uniqueVisitors||0);
  const entries=Object.keys(methodNames).map(id=>({ name:methodNames[id], count:(stats.methods&&stats.methods[id])||0 }));
  entries.sort((a,b)=> b.count-a.count || a.name.localeCompare(b.name));
  statsList.innerHTML=entries.map(e=>{
    const safe=e.name.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    return `<div class="statsRow"><span>${safe}</span><span class="cnt">${e.count}</span></div>`;
  }).join('');
}
statsBtn.addEventListener('click', (e)=>{
  e.stopPropagation();
  renderStats();                       // show cached numbers immediately
  statsOverlay.classList.add('open');
  fetchStats().then(renderStats);      // then refresh with the latest server totals
});
statsCloseBtn.addEventListener('click', (e)=>{ e.stopPropagation(); statsOverlay.classList.remove('open'); });
statsOverlay.addEventListener('click', (e)=>{ if(e.target===statsOverlay) statsOverlay.classList.remove('open'); });
// "Popular" is the default filter — apply it immediately (falls back to showing everything
// until real numbers arrive), then re-apply once the server's counts have loaded
applyPopularFilter();
fetchStats().then(()=>{
  const activeBtn=methodBox.querySelector('.filterBtn.active');
  if(activeBtn && activeBtn.getAttribute('data-cat')==='popular') applyPopularFilter();
});

let COLS,ROWS,cx;
function vpW(){ return (window.visualViewport && window.visualViewport.width) || window.innerWidth; }
function vpH(){ return (window.visualViewport && window.visualViewport.height) || window.innerHeight; }
function resize(){
  const W=vpW(), H=vpH();
  // aim for a char cell ~7-9px wide; more columns on wide screens, fewer (but not too few) on phones
  const cell = W < 480 ? 6.2 : (W < 900 ? 7.5 : 8.5);
  COLS = Math.max(64, Math.min(240, Math.floor(W / cell)));
  const fs = Math.max(5, (W / COLS) / 0.6);
  root.style.setProperty('--fs', fs+'px');
  // leave room for the picker + command line: less scene height on short/portrait screens
  const sceneFrac = (H < 560 || H < W*0.9) ? 0.62 : 0.72;
  ROWS = Math.max(22, Math.floor((H * sceneFrac) / fs));
  cx = Math.floor(COLS/2);
}
function doResize(){ resize(); }
window.addEventListener('resize', doResize);
window.addEventListener('orientationchange', ()=>{ setTimeout(doResize, 150); });
if(window.visualViewport){ window.visualViewport.addEventListener('resize', doResize); }
resize();


function blankGrid(rows){return Array.from({length:rows},()=>" ".repeat(COLS));}
function setCh(grid,r,c,ch){if(r>=0&&r<grid.length&&c>=0&&c<COLS)grid[r]=grid[r].substring(0,c)+ch+grid[r].substring(c+1);}

// ---- color mapping: char -> hex, depending on mode ----
function colorFor(ch,r,c,mode){
  if(ch===" ")return null;
  if(typeof mode==='string' && mode[0]==='#')return mode;           // literal colour (cannon, its ammo and effects)
  if(mode==='city'){
    // ---- underground elements (earthy / utility tones) ----
    if(ch==="\u00b7")return "#4a3a2a";                             // soil dots ·
    if(ch==="`")return "#5c4630";                                  // soil clumps
    if(ch==="\u2588")return "#2a2018";                             // bedrock █
    if(ch==="+")return "#8a8f99";                                  // rail ties
    if(ch==="o")return "#b8c0cc";                                  // pipe joints / train wheels
    if(ch==="H")return "#7a7f88";                                  // manhole shaft
    if(ch==="\u2248")return "#2e8b8b";                             // sewer water ≈
    // building lights & materials
    if(ch==="."||ch===":")return (r+c)%3===0?"#ffdd55":"#ffee88";  // lit windows (warm)
    if(ch==="|")return "#6b7fa3";                                   // walls (steel blue-grey)
    if(ch==="_")return "#55627a";                                   // floors/roofs
    if(ch==="/"||ch==="\\")return "#8fa5c8";                        // spires
    if(ch==="[" || ch==="]")return "#7d8fb0";
    if(ch==="=" )return "#89b0d0";
    if(ch==="-")return "#9aa0aa";                                   // pipe body
    if(ch==="#")return "#9fb3d6";
    if(ch==="^")return "#5a6472";                                   // street/pavement line
    if(ch==="~")return "#2e8b8b";                                   // sewer water flow
    return "#8090b0";
  }
  if(mode==='rain')return (c%2===0)?"#4da6ff":"#2f6fd0";            // blue rain
  if(mode==='plane')return "#e8eefc";                              // bright planes
  if(mode==='train')return (ch==="o")?"#ffcc33":"#ffd24a";        // lit train (amber windows/body)
  if(mode==='bomb')return "#ff3030";
  if(mode==='fire'){
    if(ch==="|")return "#c9c9d0";                                   // stem (smoke-grey)
    return (Math.random()<0.5)?"#ff9500":"#ff5722";                // cloud fire
  }
  if(mode==='rubble')return "#6b5540";
  if(mode==='xeno'){                                              // Xenomorph
    if(ch==="V"||ch==="v"||ch==="^"||ch==="/"||ch==="\\")return "#3a4a3a"; // ridged limbs/tail
    if(ch==="=")return "#c0c0c0";                              // metallic teeth
    if(ch==="#"||ch==="H")return "#101418";                    // elongated head
    return "#1a221e";                                          // black carapace
  }
  if(mode==='predator'){                                         // Predator
    if(ch==="o"||ch==="O")return "#c02020";                    // targeting laser / mask lights
    if(ch==="|"||ch==="/"||ch==="\\"||ch==="S")return "#6a5a3a"; // dreadlocks
    if(ch==="#"||ch==="M"||ch==="=")return "#7a6a4a";          // armor / mask
    return "#8a7a58";                                          // tan skin
  }
  if(mode==='plasma'){                                          // plasma caster bolts
    const rpl=Math.random();
    return rpl<0.4?"#e0f0ff":(rpl<0.7?"#40c0ff":"#a040ff");
  }
  if(mode==='acid'){                                            // Xenomorph acid blood
    const ra=Math.random();
    if(ch==="~"||ch==="S")return ra<0.5?"#aaff20":"#7ad010";   // dripping acid
    return (ra<0.5)?"#8aff30":"#5ad020";                       // acid green glow
  }
  if(mode==='landslide'){                                         // rock, mud, boulders
    const rl=Math.random();
    if(ch==="O"||ch==="0"||ch==="@")return rl<0.5?"#5a4028":"#6a4a2e"; // boulders
    if(ch==="#"||ch==="%")return "#7a5638";                     // rock mass
    if(ch==="~"||ch===".")return "#8a6a48";                     // mud/dust
    if(ch==="'"||ch==="*")return "#a88860";                     // debris spray
    return rl<0.5?"#6a4c30":"#7a5838";                          // earthy brown
  }
  if(mode==='frost'){                                             // ice encasing the city
    if(ch==="#"||ch==="=")return "#bfe8ff";
    if(ch==="/"||ch==="\\"||ch==="^"||ch==="V"||ch==="v")return "#9cd4f0";
    if(ch==="*"||ch==="+"||ch===".")return "#eafaff";           // frost sparkle
    return "#cfeeff";
  }
  if(mode==='castle'){                                            // Elsa's ice palace
    if(ch==="*"||ch==="+"||ch===".")return "#eafaff";           // glinting spires
    if(ch==="/"||ch==="\\"||ch==="^"||ch==="V")return "#a0dcf8";
    if(ch==="#"||ch==="|"||ch==="=")return "#7ec4ec";           // translucent ice walls
    return "#bfe8ff";
  }
  if(mode==='olaf'){                                              // Olaf the snowman
    if(ch==="o"||ch==="O")return "#2a2018";                     // coal eyes/buttons
    if(ch===">")return "#e08020";                              // carrot nose
    if(ch==="/"||ch==="\\"||ch==="Y")return "#6a4a2a";          // twig arms/hair
    return "#fbffff";                                          // snowy white
  }
  if(mode==='puft'){                                              // Stay Puft Marshmallow Man
    if(ch==="o"||ch==="O"||ch==="_")return "#3a3020";           // eyes/mouth
    if(ch==="^"||ch==="v"||ch==="=")return "#c02020";          // sailor hat/collar (red)
    if(ch==="~")return "#40a0e0";                              // sailor scarf (blue)
    return "#f4f0e4";                                          // marshmallow white
  }
  if(mode==='ghost'){                                            // ghosts & ectoplasm
    const rg2=Math.random();
    if(ch==="o"||ch==="O"||ch==="@")return "#e0f0d0";          // ghost eyes
    if(ch==="~"||ch==="S"||ch==="%")return rg2<0.5?"#8aff6a":"#40d060"; // slime/ectoplasm
    return (rg2<0.5)?"#c0f0ff":"#a0e0d0";                      // spectral glow
  }
  if(mode==='proton'){                                           // proton pack beams
    const rp2=Math.random();
    return rp2<0.4?"#ffe040":(rp2<0.7?"#ff4020":"#40e0ff");
  }
  if(mode==='slimer'){                                           // Slimer the green blob
    if(ch==="o"||ch==="O")return "#203010";                     // eyes
    if(ch==="V"||ch==="v")return "#c02020";                     // gaping red mouth
    if(ch==="@"||ch==="~")return "#6aff30";                     // slimy green blobs
    return "#8aff40";                                           // bright ghost green
  }
  if(mode==='ecto'){                                             // Ecto-1 car
    if(ch==="*"||ch==="!")return (Math.random()<0.5)?"#ff2020":"#40a0ff"; // roof light bar
    if(ch==="O"||ch==="o")return "#181818";                     // wheels
    if(ch==="=")return "#c0c0c8";                               // chrome
    return "#f0f0f4";                                           // white ambulance body
  }
  if(mode==='firehouse'){                                        // Ghostbusters HQ firehouse
    if(ch==="!")return "#ff2020";                              // NO-GHOST sign red
    if(ch==="#"||ch==="=")return "#8a4a3a";                     // brick
    if(ch==="H"||ch==="|")return "#6a3a2a";                     // arch / trim
    if(ch==="O"||ch==="o")return "#e0e0e0";                     // ghost logo / garage
    return "#7a4436";                                          // firehouse brick
  }
  if(mode==='jungle'){                                            // Jumanji overgrowth
    if(ch==="Y"||ch==="^"||ch==="V"||ch==="v"||ch==="*")return "#3a8a2a"; // leaves/fronds
    if(ch==="@"||ch==="O"||ch==="o")return "#c05030";           // jungle fruit/flowers
    if(ch==="|"||ch==="/"||ch==="\\"||ch==="S"||ch==="j"||ch==="(")return "#4a7a20"; // vines
    if(ch==="#"||ch==="H")return "#5a3a1a";                     // tree trunks
    return "#3a7a24";                                           // green foliage
  }
  if(mode==='beast'){                                             // stampeding animals
    if(ch==="O"||ch==="o"||ch==="@")return "#e0d0a0";           // eyes/tusks
    if(ch==="^"||ch==="Y"||ch==="v")return "#6a4a2a";           // ears/manes
    return "#7a5a38";                                           // hide
  }
  if(mode==='board'){                                            // the glowing game board
    if(ch==="J")return "#e0b020";                              // JUMANJI gold
    if(ch==="#"||ch==="=")return "#6a4a2a";                    // wooden board
    if(ch==="*"||ch==="+")return "#40e0a0";                    // magic glow
    return "#8a6a3a";
  }
  if(mode==='war'){                                               // military hardware
    if(ch==="O"||ch==="o"||ch==="@")return "#3a3a20";           // wheels/treads
    if(ch==="="||ch==="-"||ch==="#"||ch==="[" || ch==="]")return "#6a6a3a"; // hull/barrel
    if(ch==="^"||ch==="/"||ch==="\\"||ch==="<"||ch===">")return "#8a8a4a"; // jets
    return "#7a7a44";                                           // olive drab
  }
  if(mode==='warfire'){                                           // shells, tracers, explosions
    const rw2=Math.random();
    if(ch==="#"||ch==="@"||ch==="%")return rw2<0.4?"#ffe040":(rw2<0.7?"#ff8000":"#ff3000"); // blasts
    if(ch==="|"||ch==="."||ch===":"||ch==="*")return "#ffd060"; // tracer fire
    if(ch==="'"||ch===",")return "#5a5a52";                     // smoke
    return "#ff6a10";
  }
  if(mode==='emp'){                                               // electromagnetic pulse
    const re2=Math.random();
    if(ch==="*"||ch==="+"||ch==="x"||ch==="X")return re2<0.5?"#e0ffff":"#a0f0ff"; // sparks
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="~"||ch==="z")return re2<0.5?"#80e0ff":"#40b0ff"; // lightning arcs
    if(ch===")"||ch==="("||ch===">"||ch==="<")return "#d0faff";  // pulse ring
    return "#a0f0ff";
  }
  if(mode==='dead'){                                              // powered-down dark city
    if(ch==="|"||ch==="_"||ch==="[" || ch==="]" || ch==="#")return "#2a3038"; // dark silhouettes
    return "#1e242c";
  }
  if(mode==='nautiloid'){                                         // the mind flayer ship
    if(ch==="@"||ch==="O"||ch==="o")return "#c0a0d0";           // fleshy nodules
    if(ch===")"||ch==="("||ch==="~"||ch==="S"||ch==="J")return "#8a5aa0"; // curling tentacles
    if(ch==="#"||ch==="=")return "#5a3a6a";                     // chitinous hull
    if(ch==="*"||ch==="."||ch==="+")return "#40e0c0";           // psionic glow
    return "#7a4a9a";                                           // purple-grey flesh
  }
  if(mode==='illithid'){                                          // portal / psionics / tadpoles
    const ri=Math.random();
    if(ch==="@"||ch==="O")return "#40ffd0";                    // portal core
    if(ch==="~"||ch==="S"||ch==="e")return ri<0.5?"#c060ff":"#40e0c0"; // tadpoles
    if(ch==="#"||ch==="%")return "#ff4a20";                    // hellfire (planar breach)
    return (ri<0.5)?"#a040e0":"#30d0b0";
  }
  if(mode==='ship'){                                              // the RMS Titanic
    if(ch==="|"||ch==="H")return "#2a2a2a";                     // black funnels
    if(ch==="=")return "#d0b040";                               // funnel bands (buff)
    if(ch===".")return "#ffe080";                               // portholes lit
    if(ch==="#"||ch==="_"||ch==="/"||ch==="\\")return "#1a1a22"; // black hull
    if(ch==="o"||ch==="O")return "#c0c8d0";                     // rivets / lifeboats
    return "#e8e8e8";                                           // white superstructure
  }
  if(mode==='steam'){                                            // funnel smoke
    return (Math.random()<0.5)?"#5a5a60":"#8a8a92";
  }
  if(mode==='domeglass'){                                         // the giant glass dome
    return (Math.random()<0.5)?"#bfe8ff":"#eaf8ff";
  }
  if(mode==='landmark'){                                          // the water tower & nuclear plant
    if(/[A-Za-z]/.test(ch))return "#8aff40";                     // glowing signage
    return "#9aa2ac";                                             // steel-grey structure
  }
  if(mode==='emu'){                                               // the unstoppable emu horde
    if(ch==="o")return "#8a9aa0";                                // small blue-grey head
    if(ch===">"||ch==="<")return "#2a2018";                      // beak
    if(ch==="("||ch===")"||ch==="_")return "#8a6a3a";            // fluffy feathered body
    return "#c89858";                                             // neck & legs
  }
  if(mode==='neil'){                                              // Neil the Seal
    if(ch==="o")return "#101214";                                // eye
    if(ch==="z"||ch==="Z")return "#9ad0ff";                       // contented little zzz
    return "#9aa2a8";                                             // grey seal body
  }
  if(mode==='cone'){                                              // the traffic cone
    if(ch==="-")return "#ffffff";                                 // reflective band
    return "#ff7a1a";                                             // safety orange
  }
  if(mode==='koolaid'){                                           // the Kool-Aid Man
    if(ch==="o"||ch==="^")return "#ffffff";                       // eyes
    if(ch===">"||ch==="-")return "#5a0808";                       // face features
    return "#e0102a";                                             // red pitcher body
  }
  if(mode==='koolaidburst'){                                      // OH YEAH! — shattered glass & spilled punch
    const rk=Math.random();
    if(rk<0.45) return "#e0102a";                                 // red punch
    if(rk<0.75) return "#ff5a70";                                 // splash highlight
    return "#eafcff";                                             // glass glint
  }
  if(mode==='goo'){                                               // settled grey-goo nanite mass
    return (Math.random()<0.5)?"#8a9098":"#5a6068";
  }
  if(mode==='goofront'){                                          // the consuming wavefront — brighter, more agitated
    const rg=Math.random();
    return rg<0.4?"#e8f0f4":(rg<0.7?"#b8c4cc":"#7a8890");
  }
  if(mode==='mine'){                                              // the mine turtle
    if(ch==="^")return "#2a2a2a";                                 // spikes
    if(ch==="o")return "#3a2a10";                                 // head & feet
    return "#3a7a30";                                             // shell
  }
  if(mode==='body'){                                              // do the flop
    if(ch==="o")return "#e8c090";                                 // head
    return (Math.random()<0.5)?"#4a6ab0":"#b04a4a";              // shirt, varied
  }
  if(mode==='speech'){                                            // speech bubble text
    return "#f0f0f0";
  }
  if(mode==='triffid'){                                           // the triffid stalks
    if(ch==="@")return "#a030a0";                                 // venomous bulb head
    return "#2a6a2a";                                             // sickly green stalk
  }
  if(mode==='triffidwhip'){                                       // the stinger lash
    return "#d0208a";
  }
  if(mode==='comet'){                                             // the blinding green meteor shower
    return (Math.random()<0.5)?"#c0ffa0":"#e8ffd0";
  }
  if(mode==='tikes'){                                             // the Little Tikes monster truck
    if(ch==="o")return "#ffffff";                                // round headlight eyes
    if(ch==="@")return "#1a1a1a";                                // monster-truck tire tread
    if(ch==="("||ch===")")return "#f0c800";                      // yellow wheel-well trim
    return "#e0201a";                                            // Cozy Coupe red body
  }
  if(mode==='mom'){                                               // one furious, doomed mother
    if(ch==="o")return "#ff6a4a";                                 // red-faced with rage
    return "#8a3a8a";                                             // cardigan
  }
  if(mode==='ion'){                                               // the Ion Cannon
    const ri=Math.random();
    if(ri<0.4) return "#eaffff";
    if(ri<0.7) return "#7ad4ff";
    return "#2a8ad0";
  }
  if(mode==='deathstar'){                                         // the Death Star's hull
    if(ch==="("||ch===")")return "#14161a";                      // the dish crater, dark
    if(ch==="."||ch==="'")return "#4a4e54";                       // panel seams
    return "#8a9098";                                             // grey hull plating
  }
  if(mode==='superlaser'){                                        // the superlaser beam & blast
    const rs=Math.random();
    if(rs<0.4) return "#eaffea";
    if(rs<0.7) return "#4aff6a";
    return "#0ac02a";
  }
  if(mode==='pride'){                                             // buildings + flags, freshly repainted
    if(ch==="."||ch===":")return "#ffffff";                      // festive window sparkle
    if(ch==="|")return "#8a8f99";                                 // flagpoles stay neutral
    return prideColors[((c%prideColors.length)+prideColors.length)%prideColors.length];
  }
  if(mode==='pridevenue'){                                        // the community centre, fabulous as ever
    if(/[A-Za-z&]/.test(ch)) return prideColors[(Math.random()*prideColors.length)|0];
    if(ch==="["||ch==="]")return "#ffe680";
    return "#7a7a82";
  }
  if(mode==='parade'){                                            // the marchers
    if(ch==="o")return "#e8c090";
    return prideColors[(Math.random()*prideColors.length)|0];
  }
  if(mode==='joker'){                                             // the clown gang
    if(ch==="o")return "#eafce0";                                 // white grease-paint face
    return (Math.random()<0.5)?"#8a1ab0":"#1a9a4a";              // purple suit / green hair
  }
  if(mode==='jokergas'){                                          // the laughing gas
    const rj=Math.random();
    if(rj<0.4) return "#aaffb0";
    if(rj<0.7) return "#5ad06a";
    return "#8a2ab0";
  }
  if(mode==='batman'){                                            // the Batmobile, and Batman himself
    if(ch==="o")return "#e0c000";                                 // headlamp / emblem glow
    return "#1a1a20";                                             // matte black
  }
  if(mode==='enchantress'){                                       // the sky machine
    const re=Math.random();
    if(re<0.4) return "#40ffb0";
    if(re<0.7) return "#a040e0";
    return "#20c080";
  }
  if(mode==='creature'){                                          // the faceless, blackened army
    return (Math.random()<0.5)?"#1a1a1a":"#2a0a30";
  }
  if(mode==='squad'){                                             // Task Force X
    if(ch==="D")return "#e0c000";                                 // Deadshot
    if(ch==="H")return "#ff40a0";                                 // Harley Quinn
    if(ch==="B")return "#4080ff";                                 // Captain Boomerang
    if(ch==="C")return "#40a040";                                 // Killer Croc
    if(ch==="E")return "#ff6020";                                 // El Diablo
    if(ch==="W")return "#c0c0c0";                                 // Amanda Waller
    return "#d0d0d0";
  }
  if(mode==='jotunheim'){                                         // the Nazi-era lab tower
    if(/[A-Z]/.test(ch)) return "#8aff40";
    return "#5a6068";
  }
  if(mode==='starro'){                                            // the giant alien starfish
    if(ch==="O") return "#ff2020";
    return "#c060e0";
  }
  if(mode==='spore'){                                             // mind-control spores
    return "#e080ff";
  }
  if(mode==='thrall'){                                            // Starro's mind-controlled army
    return "#a040c0";
  }
  if(mode==='ratswarm'){                                          // Ratcatcher 2's swarm
    return "#8a6a4a";
  }
  if(mode==='squad2'){                                            // Bloodsport, Peacemaker, King Shark, Ratcatcher 2, Polka-Dot Man
    if(ch==="B")return "#4080ff";
    if(ch==="P")return "#e0c000";
    if(ch==="K")return "#40a0a0";
    if(ch==="R")return "#a06040";
    if(ch==="D")return "#ff60c0";
    return "#d0d0d0";
  }
  if(mode==='decoy'){                                             // the doomed decoy team
    if(ch==="x")return "#800000";
    return "#ff4040";
  }
  if(mode==='peters'){                                            // Dr. Peters, patient zero
    if(ch==="o")return "#c0a080";                                 // face
    return "#4a3a2a";                                             // trench coat
  }
  if(mode==='virus'){                                             // the vials, and what pours from them
    const rv=Math.random();
    if(rv<0.4) return "#8a2ab0";
    if(rv<0.7) return "#4a1a6a";
    return "#c060e0";
  }
  if(mode==='quarantine'){                                        // hazard tape, biohazard placards, the empty cage
    if(ch==="%")return "#ffcc00";
    return "#5a5a5a";
  }
  if(mode==='cole'){                                               // James Cole, both of him
    if(ch==="o")return "#c0a080";
    return "#5a5a5a";
  }
  if(mode==='simpsons'){                                          // Springfield, sealed and painted up
    if(ch==="."||ch===":")return "#ffffff";                      // bright TV-glow windows
    if(ch==="|")return "#3a8fd9";                                 // Marge-blue walls
    if(ch==="_")return "#e4000f";                                 // red floors/roofs
    if(ch==="/"||ch==="\\")return "#ff8c19";                      // Bart/Lisa-orange spires
    if(ch==="="||ch==="#")return "#ffffff";                       // white trim
    return "#ffd90f";                                             // Simpsons yellow (everything else)
  }
  if(mode==='crane'){                                             // demolition cranes
    if(ch==="O"||ch==="o")return "#ffcc33";                     // hook / cab light
    return "#d0a020";                                           // yellow crane steelwork
  }
  if(mode==='traction'){                                          // the Traction City rig
    if(ch==="O"||ch==="o")return "#1a1a1a";                     // wheels/treads
    if(ch==="[" || ch==="]")return "#e0c060";                   // lit windows
    if(ch==="#"||ch==="_"||ch==="/"||ch==="\\"||ch==="|")return "#5a6068"; // steel hull
    return "#848c96";                                           // grey superstructure
  }
  if(mode==='hellfire'){                                          // the chasm & flames
    const rh2=Math.random();
    if(ch==="#"||ch==="@"||ch==="%")return rh2<0.4?"#ffd000":(rh2<0.7?"#ff6a00":"#ff2000");
    if(ch==="V"||ch==="\\"||ch==="/"||ch==="|")return "#8a0a00"; // chasm walls
    if(ch==="~"||ch==="\u2248")return (rh2<0.5)?"#ff3000":"#c01000"; // lava
    if(ch==="'"||ch==="."||ch==="*")return "#ff8040";           // embers
    return "#ff4010";
  }
  if(mode==='demon'){                                             // Satan's army
    if(ch==="O"||ch==="o"||ch==="@")return "#ff3020";           // burning eyes
    if(ch==="V"||ch==="v"||ch==="Y"||ch==="^")return "#5a0a0a"; // horns/wings
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="T")return "#7a1010"; // spears/limbs
    return "#3a0808";                                           // dark demon bodies
  }
  if(mode==='satan'){                                             // the devil himself
    if(ch==="O"||ch==="o"||ch==="@")return "#ff4020";           // eyes
    if(ch==="V"||ch==="Y"||ch==="^"||ch==="W")return "#c00000"; // horns/wings
    if(ch==="#"||ch==="="||ch==="H")return "#2a0606";          // throne
    if(ch==="*"||ch==="+")return "#ffb020";                    // hellglow
    return "#8a0000";                                          // crimson body
  }
  if(mode==='dino'){                                              // roaming dinosaurs
    if(ch==="O"||ch==="o"||ch==="@")return "#ffd000";           // eye
    if(ch==="V"||ch==="v"||ch==="w"||ch==="W")return "#e8e0d0";  // teeth
    if(ch==="/"||ch==="\\"||ch==="^")return "#5a7a2a";          // spines/claws
    return "#6a9a3a";                                           // scaly green body
  }
  if(mode==='jpsign'){                                            // Jurassic Park / amphitheater
    if(ch==="J"||ch==="P")return "#e0b020";                     // JP logo gold
    if(ch==="#"||ch==="=")return "#c04020";                     // red banner
    if(ch==="|"||ch==="/"||ch==="\\")return "#8a6a4a";          // amphitheater timber
    return "#b09060";
  }
  if(mode==='worldengine'){                                       // Kryptonian terraforming rig
    const rw=Math.random();
    if(ch==="#"||ch==="H"||ch==="M"||ch==="W")return "#3a4a6a";  // black-alien machinery
    if(ch==="|"||ch==="="||ch==="/"||ch==="\\")return "#5a6a8a";
    if(ch==="@"||ch==="O"||ch==="o")return rw<0.5?"#80c0ff":"#c0e0ff"; // pulse core
    if(ch==="*"||ch==="."||ch===":")return "#a0d0ff";           // gravity particles
    return "#4a5a7a";
  }
  if(mode==='gravbeam'){                                          // the world-engine gravity beam
    const rb=Math.random();
    return rb<0.4?"#e0f0ff":(rb<0.7?"#80c0ff":"#4060d0");
  }
  if(mode==='krypton'){                                           // the super-brawlers
    if(ch==="S")return "#e02020";                               // the "S" / cape red
    if(ch==="O"||ch==="o")return "#f0e0d0";                     // heads
    if(ch==="#"||ch==="X"||ch==="x")return "#8090b0";
    return "#c0d0e0";
  }
  if(mode==='heatvision'){                                        // heat-vision beams
    return (Math.random()<0.5)?"#ff2000":"#ff8020";
  }
  if(mode==='era50s'){                                            // 1955 pastel town
    if(ch==="o"||ch==="O")return "#ff6a9a";                     // diner neon
    if(ch==="#"||ch==="=")return "#5aa0c0";                     // teal storefronts
    if(ch===".")return "#ffe080";                               // lit windows
    if(ch==="~")return "#b0a080";
    return "#8ab0c0";
  }
  if(mode==='era2015'){                                          // 2015 neon future
    const re=Math.random();
    if(ch==="=")return re<0.5?"#ff30d0":"#30d0ff";             // neon signage
    if(ch==="#"||ch==="|")return "#4a5a8a";                     // chrome towers
    if(ch==="o"||ch==="O"||ch==="@")return "#ffe030";          // hover glow
    if(ch==="^"||ch==="v"||ch==="<"||ch===">")return "#40ffd0"; // flying cars
    if(ch===".")return "#c0f0ff";
    return "#7a90d0";
  }
  if(mode==='hell'){                                            // 1985-A Hell Valley
    const rh=Math.random();
    if(ch==="#"||ch==="@"||ch==="%")return rh<0.5?"#ff3000":"#ff8000"; // fires
    if(ch==="="||ch==="|"||ch==="H")return "#3a2a2a";          // grimy towers
    if(ch==="$"||ch==="o"||ch==="O")return "#ffd000";          // BIFFCO casino gold
    if(ch==="'"||ch===".")return "#8a6a6a";                    // smoke
    return "#5a3a3a";
  }
  if(mode==='delorean'){                                          // the time machine
    if(ch==="o"||ch==="O")return "#1a1a20";                     // wheels
    if(ch==="="||ch==="#"||ch==="_"||ch==="\\"||ch==="/")return "#c8d0d8"; // stainless body
    return "#aab4be";
  }
  if(mode==='fluxfire'){                                          // the flaming time-travel trail
    const rf=Math.random();
    if(ch==="O"||ch==="o"||ch==="0")return rf<0.5?"#40d0ff":"#a040ff"; // flux blue/purple
    return (rf<0.4)?"#ffe040":(rf<0.7?"#ff8000":"#ff3000");     // fire trail
  }
  if(mode==='west'){                                             // old west town
    if(ch==="=")return "#4a3a2a";                               // rail ties / track
    if(ch===":")return "#6a5238";                               // rail spacing
    if(ch==="|"||ch==="H")return "#7a5a3a";                     // wood posts
    if(ch==="#"||ch==="/"||ch==="\\"||ch==="_")return "#8a6a4a"; // timber buildings
    if(ch==="["||ch==="]")return "#6a4a30";                     // window frames / shutters
    if(ch===".")return "#c8a860";                               // lit windows (lamplight)
    if(ch==="o"||ch==="O")return "#c04030";                     // saloon lamp / sign dot
    if(ch==="^")return "#3a6a3a";                               // cactus / brush
    if(ch==="Y"||ch==="T")return "#2a5a2a";                     // cactus arms / trees
    if(ch==="*"||ch==="+")return "#e8d090";                     // stars / sign sparkle
    if(ch==="~")return "#b89860";                               // dust / sand
    if(ch==="m"||ch==="n")return "#5a3a20";                     // horses/livestock
    return "#9a7a5a";                                           // dusty wood
  }
  if(mode==='fold'){                                              // Inception folding city
    if(ch==="#"||ch==="|"||ch==="=")return "#7a6ac0";
    if(ch==="/"||ch==="\\")return "#9a8ae0";
    if(ch==="."||ch==="*")return "#b0a0f0";
    return "#8a7ad0";
  }
  if(mode==='dragon'){                                            // dragon body
    if(ch==="V"||ch==="v"||ch==="<"||ch===">"||ch==="^")return "#3a2a1a"; // wings
    if(ch==="O"||ch==="o"||ch==="@")return "#ff3000";           // eye
    return "#2a1a10";                                           // dark scaly body
  }
  if(mode==='dragonfire'){                                        // dragon breath
    const rd=Math.random();
    if(ch==="#"||ch==="@"||ch==="%")return rd<0.4?"#ffe040":(rd<0.7?"#ff8000":"#ff3000");
    return (rd<0.5)?"#ff6000":"#ffaa20";
  }
  if(mode==='matrix'){                                            // AI takeover code rain
    if(ch==="_"||ch==="=")return "#00ff66";
    return (Math.random()<0.2)?"#aaffcc":"#00cc44";             // digital green
  }
  if(mode==='thanos'){                                            // the mad titan
    if(ch==="O"||ch==="o"||ch==="@")return "#a060d0";           // head
    if(ch==="M"||ch==="W"||ch==="#")return "#7a3aa0";           // armor
    return "#9050c0";                                           // purple body
  }
  if(mode==='gauntlet'){                                          // infinity gauntlet
    const rg=Math.random();
    return rg<0.2?"#ff3020":(rg<0.4?"#ffd000":(rg<0.6?"#40a0ff":(rg<0.8?"#a040ff":"#ff8000"))); // 6 stones glinting
  }
  if(mode==='hero'){                                              // the avengers
    if(ch==="o"||ch==="O")return "#e0e6ee";                     // heads
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="+"||ch==="X")return "#c04030"; // gear
    return "#4a6a9a";
  }
  if(mode==='dust'){                                              // disintegration ash
    return (Math.random()<0.5)?"#8a6a9a":"#6a4a7a";
  }
  if(mode==='stark'){                                            // Stark Tower / Avengers HQ
    if(ch==="A")return "#e0e6ee";                               // the big "A"
    if(ch==="#"||ch==="H"||ch==="|")return "#5a6a80";           // glass tower
    if(ch==="=")return "#8090a8";
    return "#6a7a90";
  }
  if(mode==='tower'){                                             // Barad-dûr dark tower
    if(ch==="#"||ch==="|"||ch==="H"||ch==="/"||ch==="\\")return "#2a2028"; // black stone
    if(ch==="^"||ch==="V"||ch==="M")return "#1a1420";
    return "#2a2230";
  }
  if(mode==='eye'){                                               // the flaming Eye of Sauron
    const r9=Math.random();
    if(ch==="(" || ch===")")return "#ff2a00";                    // fiery lid
    if(ch==="@"||ch==="0"||ch==="O")return r9<0.5?"#ffd000":"#ff6a00"; // burning iris
    if(ch==="|"||ch==="I")return "#1a0a00";                      // slit pupil
    return "#ff4a00";
  }
  if(mode==='orc'){                                               // orc horde
    if(ch==="o"||ch==="O"||ch==="@")return "#4a5a3a";           // heads
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="Y"||ch==="T")return "#6a5a2a"; // weapons/spears
    return "#3a4a2e";                                           // dark green-brown bodies
  }
  if(mode==='ice'){                                               // ice sheets over the city
    if(ch==="#"||ch==="=")return "#bfe6ff";
    if(ch==="/"||ch==="\\"||ch==="^"||ch==="V")return "#9ccef0";
    if(ch==="*"||ch==="+"||ch===".")return "#eaf6ff";           // frost sparkle
    return "#cfeaff";
  }
  if(mode==='snow'){                                              // falling snow / blizzard
    return (Math.random()<0.5)?"#ffffff":"#cfe8ff";
  }
  if(mode==='sptrain'){                                           // the Snowpiercer
    if(ch==="=")return "#3a4a5a";                               // track
    if(ch==="o"||ch==="O")return "#1a2430";                     // wheels
    if(ch==="["||ch==="]"||ch==="#")return "#8a95a4";           // cars
    if(ch==="@"||ch==="D")return "#d04030";                     // engine nose / lights
    return "#6a7686";
  }
  if(mode==='waterspout'){                                        // watery storm funnel
    if(ch==="~"||ch==="\u2248")return (Math.random()<0.5)?"#2a9aca":"#3ad0c0";
    if(ch==="/"||ch==="\\"||ch==="("||ch==="|")return (Math.random()<0.5)?"#4ad0d8":"#2a8ab0";
    if(ch==="@"||ch==="#"||ch==="0")return "#8aa0a8";            // debris
    return "#3ad0c0";
  }
  if(mode==='shark'){                                             // flying sharks
    if(ch==="v"||ch==="V"||ch==="^"||ch==="<"||ch===">")return "#5a7a88"; // fins/tail
    if(ch==="o"||ch==="O"||ch===".")return "#e8f0f4";           // eye
    if(ch==="w"||ch==="W"||ch==="x")return "#c0ccd0";           // teeth
    return "#7a95a0";                                           // grey body
  }
  if(mode==='riot'){                                              // rioting crowd
    if(ch==="o"||ch==="O"||ch==="@")return "#d0d8e0";           // heads
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="!"||ch==="I")return "#c0863a"; // raised arms/signs/torches
    if(ch==="#"||ch==="@"||ch==="^")return (Math.random()<0.5)?"#ff6a00":"#ff9a3a"; // fires
    return "#b8bcc4";                                            // bodies
  }
  if(mode==='crashfire'){                                         // airliner + wreck fire
    if(ch==="=")return "#c8ced8";                               // fuselage
    if(ch==="<"||ch===">"||ch==="+"||ch==="X")return "#aab2be"; // wings/tail
    if(ch==="#"||ch==="@"||ch==="%")return (Math.random()<0.5)?"#ff3000":"#ff8000"; // fireball
    if(ch==="*"||ch==="'"||ch===".")return "#ffd070";
    return "#d0d6de";
  }
  if(mode==='toxic'){                                             // toxic waste sludge
    const r8=Math.random();
    if(ch==="O"||ch==="o"||ch==="\u00b0")return r8<0.5?"#aaff5a":"#7fff4a"; // bubbles
    if(ch==="~"||ch==="\u2248")return (r8<0.5)?"#5aae1a":"#7fdf2a";          // sludge surface
    if(ch==="\u2620"||ch==="x")return "#caff8a";
    return (r8<0.5)?"#6fcf2a":"#8fdf3a";
  }
  if(mode==='iss'){                                              // space station
    if(ch==="#"||ch==="@"||ch==="H"||ch==="=")return "#d0dae6";  // modules/hull
    if(ch==="["||ch==="]"||ch==="|")return "#4a6a9a";           // solar panels
    if(ch==="*"||ch==="'"||ch===".")return "#ff9a3a";           // reentry sparks
    return "#aeb8c6";
  }
  if(mode==='tornado'){                                           // funnel + flying debris
    if(ch==="@"||ch==="#"||ch==="0")return "#8a94a0";            // debris chunks
    if(ch==="/"||ch==="\\"||ch==="|"||ch==="(")return (Math.random()<0.5)?"#c0c8d4":"#98a2b0";
    return "#aab4c0";
  }
  if(mode==='quake'){                                             // cracks + collapse
    if(ch==="\\"||ch==="/"||ch==="V"||ch==="Y"||ch==="Z")return "#3a2412"; // fissures (dark)
    if(ch==="#"||ch==="@"||ch==="=")return "#8a5a2a";            // toppling rubble
    return "#a9743a";
  }
  if(mode==='lava'){                                              // volcanic
    const r7=Math.random();
    if(ch==="#"||ch==="@"||ch==="%")return r7<0.4?"#ffd000":(r7<0.7?"#ff6a00":"#ff2a00");
    if(ch==="*"||ch==="\u00b0"||ch==="'"||ch===".")return "#ffb060"; // sparks/ash
    if(ch==="~"||ch==="\u2248")return (r7<0.5)?"#ff4a00":"#ff7a10"; // flowing lava
    if(ch==="\u2588")return "#2a1408";                            // cooled crust
    return "#ff5a1a";
  }
  if(mode==='locust'){                                            // swarming insects
    const r6=Math.random();
    if(ch==="}"||ch==="{"||ch==="x"||ch==="X")return r6<0.5?"#d9b45a":"#b8862a"; // bodies
    if(ch==="`"||ch==="'"||ch===".")return "#8a6a1a";            // dust/frass
    return (r6<0.5)?"#c99a3a":"#a67c22";
  }
  if(mode==='zombie'){                                            // shambling undead
    if(ch==="O"||ch==="o"||ch==="@"||ch==="x"||ch==="X")return "#c0d040"; // heads (sickly)
    if(ch==="V"||ch==="v"||ch==="/"||ch==="\\"||ch==="|")return "#5a6a1e"; // limbs
    return "#7a8c2a";                                            // rotten green body
  }
  if(mode==='blood'){                                             // gore / infection spread
    return (Math.random()<0.5)?"#8a1010":"#5a0808";
  }
  if(mode==='ufo'){                                               // mothership hull
    if(ch==="o"||ch==="O"||ch==="0"||ch==="@")return (Math.random()<0.5)?"#39ff14":"#7fffa0"; // glowing lights
    if(ch==="="||ch==="-")return "#aab4c0";                       // hull rim
    return "#6a7580";                                             // metallic body
  }
  if(mode==='beam'){                                              // abduction / death ray
    const r5=Math.random();
    if(ch==="#"||ch==="@")return r5<0.5?"#39ff14":"#9dff5a";
    if(ch==="*"||ch==="\u00b0"||ch===".")return "#ccffb0";
    return (r5<0.5)?"#2ecc0f":"#39ff14";
  }
  if(mode==='sun'){                                               // swelling star surface
    const r4=Math.random();
    if(ch==="@"||ch==="#")return r4<0.4?"#fff2b0":(r4<0.7?"#ffd000":"#ff8c00");
    if(ch==="%"||ch==="&")return "#ff6a00";
    if(ch==="*"||ch==="\u00b0"||ch===".")return "#ffe8a0";       // flares/prominences
    return "#ffb000";
  }
  if(mode==='scorch'){                                            // charred, glowing earth
    if(ch==="\u2588")return "#1a0d06";
    if(ch==="^"||ch==="~")return (Math.random()<0.5)?"#5a1a00":"#8a2a00";
    if(ch==="#"||ch==="@")return (Math.random()<0.5)?"#ff3000":"#ff7a00";
    return "#3a1400";
  }
  if(mode==='napalm'){                                            // falling incendiary blobs
    return (Math.random()<0.5)?"#ff6a00":"#ffb020";
  }
  if(mode==='flames'){                                            // spreading ground fire
    const r3=Math.random();
    if(ch==="#"||ch==="@")return r3<0.5?"#ff3000":"#ff7a00";
    if(ch==="^"||ch==="A"||ch==="/"||ch==="\\")return r3<0.5?"#ff8c1a":"#ffc040";
    if(ch==="'"||ch==="\u00b0"||ch===".")return "#ffe08a";       // smoke/embers
    return "#ff5a00";
  }
  if(mode==='godzilla'){                                          // the big lizard
    if(ch==="V"||ch==="v"||ch==="^"||ch==="/"||ch==="\\")return "#3a5a2a"; // spines/claws
    if(ch==="O"||ch==="o"||ch==="@")return "#e33";               // eye / glow
    return "#2f4a24";                                            // scaly green-brown body
  }
  if(mode==='breath'){                                            // atomic breath ray
    return (Math.random()<0.5)?"#7fffd4":"#33e0ff";
  }
  if(mode==='asteroid'){                                          // flaming space rock
    if(ch==="@"||ch==="0"||ch==="O")return "#5a4a42";            // rocky body
    if(ch==="#"||ch==="%")return "#8a6a4a";
    return "#c9b8a8";
  }
  if(mode==='trail'){                                             // fiery tail
    return (Math.random()<0.5)?"#ffb020":"#ff5010";
  }
  if(mode==='impact'){                                            // blast / crater fire
    if(ch==="#"||ch==="@"||ch==="%")return (Math.random()<0.5)?"#ffdd55":"#ff7a1a";
    if(ch==="*"||ch==="\u00b0"||ch==="'")return "#ffcf7a";
    if(ch==="\u2588")return "#3a2a1a";                            // scorched crater floor
    return "#ff9030";
  }
  if(mode==='water'){                                             // tidal wave / flood
    if(ch==="#"||ch==="@")return "#dff3ff";                       // white foam crest
    if(ch==="*"||ch==="\u00b0")return "#bfe6ff";                  // spray
    if(ch==="~"||ch==="\u2248")return (Math.random()<0.5)?"#1e78d0":"#2e9bd8";
    return "#2b8fd6";
  }
  if(mode==='wanted'){                                            // wanted-system pursuers (cop cars, SWAT, heli, tanks)
    if(ch==="*")return (Math.random()<0.5)?"#ff3030":"#3a7bff";   // light-bar flash, alternating red/blue
    if(ch==="^")return "#e8e8e8";                                 // spike strip
    if(ch===":")return "#ffe066";                                 // helicopter spotlight beam
    if(ch==="P"||ch==="D"||ch==="S"||ch==="W"||ch==="A"||ch==="T"||ch==="L")return "#dfe6f0"; // lettering
    if(ch==="o")return "#111318";                                 // wheels
    return "#9aa4b2";                                              // hull / frame
  }
  if(mode==='baddie'){                                            // the GTA baddie, staying just ahead of the law
    if(ch==="o")return "#ffcf9a";                                 // face
    if(ch==="$")return "#ffd400";                                 // stolen cash
    return "#202226";                                             // dark hoodie
  }
  if(mode==='grass'){                                             // the empty field, before the city rises
    return (Math.random()<0.5)?"#4a9a3a":"#3a7a2a";
  }
  if(mode==='duke'){                                              // Duke Nukem himself (and his mirror reflection)
    if(ch==="o")return "#f0c060";                                 // blonde hair
    if(ch==="#")return "#c02020";                                 // gun
    if(ch==="<"||ch===">")return "#8a8a8a";                       // gun barrel
    if(ch==="|")return "#3a3a3a";                                 // mirror frame
    return "#e8d8c0";                                             // skin / tank top
  }
  if(mode==='pigalien'){                                          // Pig Cops & Octabrains
    if(ch==="o"||ch==="@")return "#ff5050";                       // eyes/glow
    return "#4a9a3a";                                             // green alien hide
  }
  if(mode==='dolly'){                                             // the 9 to 5 crowd, and the big clock
    if(ch==="o")return "#f0c060";                                 // blonde head
    if(/[0-9:APM]/.test(ch))return "#ffd700";                     // the clock face, rhinestone gold
    return "#ff8fc0";                                             // denim-pink workwear
  }
  if(mode==='curryfrank'){                                        // Frank-N-Furter: sequins and fishnets
    if(ch==="o")return "#f0c8a0";                                 // face
    if(ch==="="||ch==="~")return "#000000";                       // fishnets
    return "#e0203a";                                             // corset red
  }
  if(mode==='currypenny'){                                        // the clown with the red balloon
    if(ch==="o")return "#fff0f0";                                 // greasepaint white face
    if(ch==="^"||ch==="V")return "#ff2020";                       // painted grin
    if(ch==="@")return "#ff2020";                                 // the balloon
    return "#e8a800";                                             // ruff / pompoms, sickly gold
  }
  if(mode==='currydark'){                                         // the horned Lord of Darkness, looming
    if(ch==="o"||ch==="O")return "#ff3010";                       // burning eyes
    if(ch==="Y"||ch==="V"||ch==="\\"||ch==="/")return "#8a1010";  // horns
    return "#1a0808";                                             // charcoal hide
  }
  if(mode==='currywads'){                                         // Wadsworth, and the wrench
    if(ch==="o")return "#e8d0b0";                                 // face
    if(ch==="T"||ch==="/")return "#909090";                       // the wrench
    return "#1a1a1e";                                             // butler's tails
  }
  if(mode==='currylechuck'){                                      // LeChuck, ghost pirate
    if(ch==="o"||ch==="O")return "#c0ffd0";                       // hollow eyes
    return "#2aa060";                                             // spectral green
  }
  if(mode==='curryconcierge'){                                    // the suspicious hotel concierge
    if(ch==="o")return "#e8d0b0";                                 // face
    if(ch==="$")return "#ffd700";                                 // bellhop gold trim
    return "#7a1a2a";                                             // hotel-maroon uniform
  }
  if(mode==='currywarp'){                                         // the dance floor gives way
    const rcw=Math.random();
    if(rcw<0.34) return "#ff2050";
    if(rcw<0.67) return "#ffd700";
    return "#40e0ff";
  }
  if(mode==='emerald'){                                           // the Emerald City
    if(ch==="."||ch===":")return "#eaffea";                       // sparkling windows
    if(ch==="|")return "#0a5a2a";                                 // deep emerald walls
    return "#1fae5a";                                             // emerald green
  }
  if(mode==='witch'){                                             // the Wicked Witch of the West
    if(ch==="O"||ch==="o")return "#7ad020";                       // green skin
    if(ch==="/"||ch==="\\")return "#1a1a1a";                      // pointed hat
    if(ch==="="||ch==="#"||ch===">")return "#5a3a1a";             // broomstick
    if(ch==="~")return "#8a6a2a";                                 // broom bristles
    return "#1a1a1a";                                             // black robes
  }
  if(mode==='flyingmonkey'){                                      // the flying monkeys, in pursuit
    if(ch==="o")return "#c0a060";                                 // face
    if(ch==="^"||ch==="-")return "#8a6a3a";                       // wings
    return "#6a4a2a";                                             // fur
  }
  if(mode==='glindabubble'){                                      // Glinda, watching from her bubble
    if(ch==="o")return "#f0c060";                                 // golden hair
    if(ch==="."||ch==="'"||ch==="-")return "#ffc0e8";             // the pink bubble
    return "#ffe0f4";
  }
  if(mode==='ltttower'){                                          // the Linus Media Group skyline
    if(/[A-Za-z]/.test(ch)) return "#fff2e0";                     // tower signage
    if(ch==="."||ch===":") return "#ffb347";                      // lit windows, LTT orange
    return "#8a5a20";                                             // steel & orange trim
  }
  if(mode==='lttgpu'){                                            // the priceless prototype GPU
    if(ch==="=") return "#ffae42";
    return "#3a2a10";
  }
  if(mode==='lttflood'){                                          // the watercooling leak
    return (Math.random()<0.5)?"#2a9ad0":"#5ad0e0";
  }
  if(mode==='lttdata'){                                           // DATA LOSS, spreading through the racks
    if(/[A-Z ]/.test(ch)) return "#ff3030";
    return "#4a4a4a";
  }
  if(mode==='lttperson'){                                         // Linus, Anthony, Jake
    if(ch==="o") return "#e8c090";
    return "#ff7b00";                                             // LTT orange
  }
  if(mode==='lttsponsor'){                                        // the ad-read save: rubble frozen in golden light
    return (Math.random()<0.5)?"#ffd700":"#ff9a2a";
  }
  if(mode==='tuskstar'){                                          // the star field in orbit
    return (Math.random()<0.5)?"#ffffff":"#a0c0ff";
  }
  if(mode==='tuskearth'){                                         // the curve of the Earth below
    return (Math.random()<0.5)?"#2a6a9a":"#3a9a6a";
  }
  if(mode==='tuskroadster'){                                      // the Roadster, Optimus strapped in
    if(ch==="Y")return "#d0e0ff";                                 // the frozen waving arm
    if(ch==="o")return "#1a1a1a";                                 // wheels
    return "#c81020";                                             // cherry-red chassis
  }
  if(mode==='tuskflame'){                                         // reentry / impact flame
    const rf=Math.random();
    return rf<0.4?"#ffe040":(rf<0.7?"#ff8000":"#ff3000");
  }
  if(mode==='tuskoptimus'){                                       // Optimus, undamaged and unbothered
    if(ch==="O"||ch==="o")return "#40c0ff";                       // glowing blue eyes
    return "#c0c4c8";                                             // brushed steel
  }
  if(mode==='tuskcyber'){                                         // the Cybertruck, appeared from nowhere
    if(ch==="o")return "#1a1a1a";
    return "#b8bcc0";                                             // stainless steel
  }
  if(mode==='tuskperson'){                                        // Melon Tusk: hard hat, hi-vis, mug
    if(ch==="^")return "#ffd400";                                 // hard hat
    if(ch==="o")return "#e8c090";                                 // face
    return "#ff7a1a";                                             // hi-vis vest
  }
  if(mode==='tuskreporter'){                                      // the shell-shocked reporter
    if(ch==="o")return "#e8c090";
    return "#7a8290";
  }
  if(mode==='tuskember'){                                         // embers drifting over the ruins
    return (Math.random()<0.5)?"#ff9a3a":"#ffd070";
  }
  if(mode==='fartperson'){                                        // the performer, mic in hand
    if(ch==="o")return "#e8c090";                                 // face
    if(ch==="q")return "#1a1a1a";                                 // the microphone
    if(ch==="*")return "#eaffea";                                 // the cough
    return "#7a5aa0";                                             // stage outfit
  }
  if(mode==='fartstage'){                                         // the stage and the two big speakers
    if(ch==="#")return "#1a1a1a";                                 // speaker cones
    return "#5a5a62";                                             // rig, grey steel
  }
  if(mode==='fartcrowd'){                                         // the crowd, watching (then recoiling)
    return "#8a9ab0";
  }
  if(mode==='fartwave'){                                          // the sound wave rolling outward
    return (Math.random()<0.5)?"#c8f050":"#a0d040";
  }
  if(mode==='fartbroken'){                                        // shattered glass, everywhere
    return (Math.random()<0.5)?"#eaf6ff":"#a8c8d8";
  }
  if(mode==='rubbertire'){                                        // Robert, a telepathic car tire
    if(ch==="o"||ch==="O")return "#1a1a1a";                       // hubcap
    return "#2a2a2a";                                             // black rubber
  }
  if(mode==='rubberperson'){                                      // an unsuspecting bystander
    if(ch==="o")return "#e8c090";                                 // face
    return "#5a6a8a";                                             // clothes
  }
  if(mode==='rubberbeam'){                                        // the telepathic focus
    return (Math.random()<0.5)?"#c060ff":"#8a2ab0";
  }
  if(mode==='rubberburst'){                                       // heads exploding — no further explanation
    const rr=Math.random();
    if(rr<0.4) return "#ff3030";
    if(rr<0.7) return "#e8c090";
    return "#8a1010";
  }
  if(mode==='tomato'){                                            // a giant killer tomato
    if(ch===","||ch==="^"||ch===".")return "#2a6a1a";             // stem & leaf
    return (Math.random()<0.5)?"#e0201a":"#ff3020";               // glossy red skin
  }
  if(mode==='tomatosplat'){                                       // squashed — nothing left but pulp
    return (Math.random()<0.5)?"#c81810":"#8a1010";
  }
  if(mode==='cocainebear'){                                       // a very large, extremely motivated bear
    if(ch==="*")return (Math.random()<0.5)?"#ff2020":"#ffffff";  // manic, dilated eyes
    if(ch==="^"||ch==="o")return "#1a1008";                       // ears / normal eyes
    return "#5a3a1a";                                             // brown fur
  }
  if(mode==='cocainebag'){                                        // the duffel bags, mid-air or landed
    return "#3a3a30";
  }
  if(mode==='cocainegore'){                                       // mauled — the bear does not share
    return (Math.random()<0.5)?"#8a1010":"#c81810";
  }
  if(mode==='catsdogsfall'){                                      // cats and dogs, still airborne
    if(ch==="C")return "#e8b04a";                                 // cat silhouette, ginger
    if(ch==="D")return "#a9744a";                                 // dog silhouette, brown
    return "#dfe0e2";                                             // little motion-tail
  }
  if(mode==='catsdogs'){                                          // cats and dogs, landed and milling about
    if(ch==="c")return "#e8b04a";                                 // cat
    if(ch==="d")return "#a9744a";                                 // dog
    return "#c9a06e";
  }
  if(mode==='lubeshine'){                                         // glossy highlight glints on everything, slicked up
    return (Math.random()<0.5)?"#eafcff":"#9ee8f0";
  }
  if(mode==='who'){                                               // the array of Doctor Who baddies
    if(ch==="D")return "#c9a227";                                 // Dalek, bronze/gold
    if(ch==="C")return "#b0b8c0";                                 // Cyberman, silver
    if(ch==="A")return "#8a9aa0";                                 // Weeping Angel, stone grey
    return "#8a8a8a";
  }
  if(mode==='whodoctor'){                                         // the Doctor
    return "#3a6ea8";
  }
  if(mode==='whobeam'){                                           // the sonic screwdriver
    return (Math.random()<0.5)?"#8ad4ff":"#eaffff";
  }
  if(mode==='tardis'){                                            // the TARDIS, materializing
    if(ch==="*")return "#ffe060";                                 // beacon light
    if(ch==="P"||ch==="O"||ch==="L")return "#eaf2ff";             // POLICE BOX signage
    return "#1a3a8a";                                             // police-box blue
  }
  if(mode==='tardismaterialize'){                                 // dust motes swirling as it forms
    return (Math.random()<0.5)?"#8ad4ff":"#eaffff";
  }
  if(mode==='sdmug'){                                             // the Sports Direct mug — white ceramic body
    return "#eef0f2";
  }
  if(mode==='sdmugblue'){                                         // "SPORT", in the mug's blue
    return "#2a4fd0";
  }
  if(mode==='sdmugred'){                                          // "DIRECT", in the mug's red
    return "#e0201a";
  }
  if(mode==='coffee'){                                            // the coffee flood
    if(ch==="#"||ch==="@")return "#c89050";                       // foaming crema crest
    if(ch==="*"||ch==="°")return "#e8c890";                  // splashed cream flecks
    if(ch==="~"||ch==="≈")return (Math.random()<0.5)?"#4a2810":"#6a3a18";
    return "#5a3018";
  }
  if(mode==='dukefire'){                                          // muzzle flashes & explosions
    const rdk=Math.random();
    if(rdk<0.4) return "#ffe040";
    if(rdk<0.7) return "#ff8000";
    return "#ff3000";
  }
  if(mode==='ricksportal'){                                       // the portals the Ricks pour through
    const rv=Math.random();
    if(rv<0.4) return "#39ff6a";
    if(rv<0.7) return "#0aff9a";
    return "#0d5c2e";
  }
  if(mode==='ricksworker'){ return "#7fd9c4"; }                   // the rank and file
  if(mode==='rickselite'){ return "#ffd700"; }                    // the ruling class, and the Council
  if(mode==='rickscop'){ return "#3a7bff"; }                      // the police state
  if(mode==='ricksassassin'){ return "#ff2a2a"; }                 // the one who makes a move
  if(mode==='minecraft'){                                         // the whole city, repainted blocky
    if(ch==="."||ch===":")return (r+c)%3===0?"#ffd700":"#ffaa00"; // glowstone windows
    if(ch==="|")return (r+c)%2===0?"#8a8a8a":"#7a7a7a";           // cobblestone walls
    if(ch==="_")return (r+c)%2===0?"#4c9a2a":"#5aa832";           // grass-block roofs
    if(ch==="/"||ch==="\\")return "#8b5a2b";                      // oak-plank spires
    if(ch==="["||ch==="]")return "#6b4423";                       // dirt trim
    if(ch==="="||ch==="-")return "#a8a8a8";                       // stone trim
    if(ch==="#")return (r+c)%2===0?"#8a8a8a":"#6d6d6d";           // cobblestone
    if(ch==="^")return "#b0a080";                                 // gravel path
    if(ch==="~"||ch==="≈")return "#3060d0";                  // water blocks
    if(ch==="·")return "#7a4a2a";                            // dirt
    if(ch==="`")return "#5c3a1f";                                 // dirt clump
    if(ch==="█")return "#2a2a2a";                            // bedrock (already on-theme)
    if(ch==="+"||ch==="o"||ch==="H")return "#b0b0b0";             // iron/stone fixtures
    return "#8a8a8a";
  }
  if(mode==='mctnt'){                                             // the TNT stack, town-square-ready
    if(ch==="T"||ch==="N")return "#1a1a1a";
    return (Math.random()<0.5)?"#c21807":"#8f1005";
  }
  if(mode==='mccreeper'){                                         // camo-green creeper texture
    if(ch==="X")return "#0a1a0a";
    return (r+c)%2===0?"#3ea62f":"#2d7a1f";
  }
  if(mode==='mccreeperflash'){ return "#eafff0"; }                // the pre-detonation flash
  if(mode==='mcsteve'){                                           // Steve, wisely running for it
    if(ch==="^")return "#5a3a1a";                                 // hair
    if(ch==="o")return "#1a1a1a";                                 // eye
    if(ch==="=")return "#2a9a9a";                                 // shirt
    if(ch==="/"||ch==="\\"||ch==="|")return "#2a4a9a";            // legs
    return "#e8b088";                                             // skin
  }
  if(mode==='mcblast'){                                           // the crater and its debris
    const rmc=Math.random();
    if(rmc<0.4) return "#ff9500";
    if(rmc<0.7) return "#2a2a2a";
    return "#ffe070";
  }
  if(mode==='etflask'){                                           // the flask's glass and stand
    if(ch==="=")return "#3a3a3a";
    return "#cfe6ea";
  }
  if(mode==='etliquid'){                                          // the reacting catalyst, still contained
    const rel=Math.random();
    if(rel<0.4) return "#ff2fb0";
    if(rel<0.7) return "#c020e0";
    return "#ffffff";
  }
  if(mode==='etfoam'){                                            // the foam — everywhere, and rising
    const ref=Math.random();
    if(ref<0.35) return "#ffffff";
    if(ref<0.65) return "#f0ece0";
    if(ref<0.85) return "#e8c8e0";
    return "#d8a8d8";
  }
  if(mode==='idiopod'){ return "#8a95a4"; }                       // the hibernation pods
  if(mode==='idiosleep'){ return "#9ad0ff"; }                     // sound asleep for 500 years
  if(mode==='idiogarbage'){                                       // mountains of trash, coast to coast
    const rig=Math.random();
    if(rig<0.08) return ["#ff5aa0","#5ad0ff","#ffe040"][(Math.random()*3)|0]; // the odd bright bit of plastic
    if(rig<0.5) return "#7a6a4a";
    return "#5a4e38";
  }
  if(mode==='idiobrawndo'){                                       // it's got what plants crave
    const rib=Math.random();
    if(rib<0.5) return "#c0e030";
    return "#ff8c1a";
  }
  if(mode==='idioplant'){ return "#8a6a2a"; }                     // wilted, Brawndo-fed crops
  if(mode==='idiosprout'){ return "#4a9a3a"; }                    // a first, tiny sign of recovery
  if(mode==='idiojoe'){                                           // Joe Bauers, smartest man alive by default
    if(ch==="o")return "#e8c090";
    return "#6a7a8a";
  }
  if(mode==='idiorita'){                                          // Rita
    if(ch==="o")return "#e8c090";
    return "#c07aa0";
  }
  if(mode==='idiocamacho'){                                       // President Camacho, former pro wrestler
    if(ch==="o")return "#e8c090";
    return "#ffd700";
  }
  if(mode==='blobby'){                                            // Blobby: pink, spotted, and delighted about it
    if(ch==="o"||ch==="O")return "#3adf6a";                       // eyes (mismatched sizes, like the costume)
    if(ch==="n")return "#c81020";                                 // nose
    if(ch==="m")return "#8a0010";                                 // big grin
    if(ch==="b")return "#ffe066";                                 // bow tie
    if(ch==="k")return "#c81020";                                 // bow knot
    if(ch==="#")return (Math.random()<0.16) ? "#ffe680" : ((Math.random()<0.5)?"#ff5ac0":"#ff8fd6"); // spotted body
    return "#a01a70";                                             // outline
  }
  if(mode==='blobbyfriend'){                                      // the giant inflatable bouncy-castle friend
    if(ch==="o"||ch==="O")return "#7a3a00";
    if(ch==="n")return "#c04000";
    if(ch==="m")return "#8a2800";
    if(ch==="b"||ch==="k")return "#fff0b0";
    if(ch==="#")return (Math.random()<0.16) ? "#fff0b0" : ((Math.random()<0.5)?"#ffb020":"#ffd060");
    return "#c07000";
  }
  if(mode==='nelson'){                                            // Nelson's Column, still standing (for now)
    if(ch==="A")return "#2a2a2a";                                 // the man himself, silhouetted
    return "#9a978a";                                             // weathered stone
  }
  if(mode==='bigben'){                                            // the Elizabeth Tower
    if(/[0-9]/.test(ch)||ch===":")return "#ffd700";               // gold clock face
    return "#c9b878";                                             // sandstone
  }
  if(mode==='londoneye'){                                         // the London Eye, now a hula hoop
    if(ch==="o")return "#dfeaf2";                                 // capsules
    return "#8a97a4";                                             // steel rim/spokes
  }
  if(mode==='gherkin'){                                           // 30 St Mary Axe, now a hat
    return (Math.random()<0.5)?"#7ec4d0":"#a0dce8";               // glass diagonal lattice
  }
  if(mode==='o2dome'){                                            // the O2, moments from popping
    if(ch==="|")return "#e0201a";                                 // mast tips
    return "#e8e0d0";                                             // cream fabric roof
  }
  if(mode==='towerbridge'){                                       // Tower Bridge, briefly, then not
    if(ch==="A")return "#3a5a8a";                                 // blue steelwork
    return "#b89858";                                             // stone towers
  }
  if(mode==='greggs'){                                            // a Greggs, i.e. lunch
    if(/[A-Z]/.test(ch))return "#ffd700";                         // signage
    return "#0a3a6a";                                             // Greggs blue
  }
  if(mode==='lido'){                                              // a Blobby-shaped crater, now a beloved public pool
    if(ch==="#"||ch==="@")return "#dff3ff";                       // foam edge
    return (Math.random()<0.5)?"#2e9bd8":"#4db0e8";               // clear blue water
  }
  if(mode==='dumpster'){                                          // a dumpster, on fire, rolling through the streets
    if(ch==="o")return "#1a1a1a";                                 // caster wheels
    return "#2a7a3a";                                             // dumpster green
  }
  if(mode==='barney'){                                            // a purple dinosaur, deeply overstimulated
    if(ch==="O")return "#1a1410";                                 // eyes
    if(ch==="m")return "#c81030";                                 // big smile
    if(ch==="g")return "#3aa050";                                 // green belly patch
    return (Math.random()<0.5)?"#a0308a":"#c060b0";               // purple hide
  }
  if(mode==='roundabout'){                                        // Milton Keynes' one true love
    return "#9aa2ac";
  }
  if(mode==='custard'){                                           // six hours of imagined rain
    return (Math.random()<0.5)?"#ffd700":"#ffe680";
  }
  if(mode==='sandwich'){                                          // stadium-sized, imagined, landed on the station
    if(ch==="v"||ch==="^")return "#7aa040";                       // lettuce
    if(ch==="o")return "#c81818";                                 // tomato
    return "#d8a858";                                             // bread
  }
  if(mode==='concretecow'){                                       // Milton Keynes' famous concrete cows, now mobile
    if(ch==="@")return "#2a2a2a";                                 // patches
    return "#d8d8d0";                                             // concrete white
  }
  if(mode==='babybop'){                                           // Baby Bop, here to "help"
    return "#4a9a5a";
  }
  if(mode==='bj'){                                                // BJ, also here to "help"
    return "#ffb020";
  }
  if(mode==='car'){                                                // flung from the roundabout, mid-flight
    return (Math.random()<0.5)?"#c0c8d0":"#d02020";
  }
  if(mode==='interchange'){                                        // a motorway interchange, briefly
    return "#8a92a0";
  }
  if(mode==='towerclash'){                                         // a round tower, increasingly less round
    return "#9aa2ac";
  }
  if(mode==='stadiumclash'){                                       // a stadium, about to be sat on
    if(/[A-Z]/.test(ch)) return "#ffd700";
    return "#7a8a9a";
  }
  if(mode==='blanket'){                                            // the blanket that falls over everything
    return (Math.random()<0.5)?"#c05a8a":"#a04a7a";
  }
  if(mode==='busshelter'){                                         // the scientist's vantage point
    return "#8a97a4";
  }
  if(mode==='clashhouse'){                                         // where they live now
    if(ch==="^") return "#8a4a2a";
    return "#c8a458";
  }
  if(mode==='balloon'){                                            // lonely, deflating, on the horizon
    return "#e05a9a";
  }
  if(mode==='trunchbull'){                                         // the Trunchbull
    if(ch==="("||ch===")"||ch==="o"||ch===">"||ch==="<"||ch==="O") return "#e0b090";
    if(ch==="_") return "#3a2a1a";                                 // hair and scowl
    if(ch==="#") return "#4a6a2a";                                 // green smock
    return "#7a6040";                                              // breeches, arms
  }
  if(mode==='amanda'){                                             // Amanda Thripp
    if(ch==="~") return "#e08a2a";                                 // the pigtails
    if(ch==="o") return "#f0c8a0";
    if(ch==="%") return "#3a9a3a";                                 // pond weed
    return "#4a7ad0";
  }
  if(mode==='trbpigtail') return "#e08a2a";
  if(mode==='trbwind') return "#9ab0c8";
  if(mode==='trbroar') return "#ff5030";
  if(mode==='trbfence') return "#8a6a3a";
  if(mode==='trbsign') return "#e0d8b0";
  if(mode==='trbchurch'){ if(ch==="+") return "#ffd700"; if(ch==="o") return "#d0a030"; return "#b8b0a0"; }
  if(mode==='trbbell') return "#e0b030";
  if(mode==='trbbank'){ if(/[A-Z]/.test(ch)) return "#ffd700"; if(ch==="$") return "#5ac05a"; return "#d8d0b0"; }
  if(mode==='trbcash'){ const k=Math.random(); return k<0.4?"#5ac05a":(k<0.8?"#3a9a3a":"#a0e0a0"); }
  if(mode==='trbgas') return ch==="#"?"#5a6a4a":"#7a8a6a";
  if(mode==='trbcarpark') return ch==="="?"#7a7a82":"#9a9a9a";
  if(mode==='trbstore') return /[A-Z]/.test(ch)?"#ff7ab0":"#c0a0b0";
  if(mode==='trbclock') return (ch==="o"||ch===":"||/[0-9]/.test(ch))?"#f0f0e0":"#c0a060";
  if(mode==='trbtower') return ch==="~"?"#2e9bd8":"#7a8aa0";
  if(mode==='trbspark') return "#ffe060";
  if(mode==='trbdust'){ const k=Math.random(); return k<0.4?"#a09080":(k<0.8?"#7a6a5a":"#c0b0a0"); }
  if(mode==='trbreed') return "#4a8a3a";
  if(mode==='elmo'||mode==='elmomad'){                             // Elmo
    if(ch==="("||ch===")") return "#ffffff";                       // eyes
    if(ch==="O") return mode==='elmomad'?"#ff2020":"#101010";      // pupils, until the toast burns
    if(ch==="@") return "#ff8a1a";                                 // nose
    if(ch==="_"||ch==="'"||ch==="/"||ch==="\\") return "#3a0a0a";  // mouth
    return (r+c)%3?"#e8262a":"#c81a1e";                            // fur
  }
  if(mode==='gmblob') return ch==="#"?((r+c)%2?"#8a3ad0":"#9a4ae0"):(ch==="^"?"#202020":"#c890ff");   // Grimace: solid purple, dark eyes
  if(mode==='gmpurple') return "#a050e0";
  if(mode==='gmpurple2') return "#c890ff";
  if(mode==='gmplanet') return ch==="*"?"#ffb0ff":((r+c)%3?"#7a2ac0":"#8a3ad0");
  if(mode==='gmrim') return "#c890ff";
  if(mode==='gmslush') return (Math.random()<0.5)?"#b070f0":"#d0a0ff";
  if(mode==='gmshop') return /[A-Z!]/.test(ch)?"#ffd020":"#d02020";
  if(mode==='gmsmall') return "#c8a8e0";
  if(mode==='gmcup') return ch==="|"?"#ffffff":"#a050e0";
  if(mode==='gmdown') return ch==="o"?"#f0c8a0":"#9a80c0";
  if(mode==='gmphone') return "#a0d0ff";
  if(mode==='gmred') return "#d82020";
  if(mode==='gmdoor') return ch==="1"||ch==="0"?"#ffffff":"#202028";
  if(mode==='gmfount') return "#a0a8b8";
  if(mode==='gmsci') return ch==="o"?"#f0c8a0":"#ffffff";
  if(mode==='gmclip') return "#c8a070";
  if(mode==='gmfish') return "#ff9ad0";
  if(mode==='gmconf') return ["#ff70b0","#ffe040","#70c0ff","#90e070"][(r+c)%4];
  if(mode==='gmtext') return "#ffffff";
  if(mode==='bgbird'){                                             // Big Bird
    if(ch==="o"||ch==="^"&&r<streetRow-3) return "#202020";
    if(ch==="v"||ch==="\\"&&r<streetRow-4||ch==="/"&&r<streetRow-4&&ch!=="/") return "#ff8a1a";
    if(ch==="|"&&r>=streetRow-2||ch==="^") return "#ff8a1a";       // legs
    if(ch==="("||ch===")"||ch==="_") return "#ffffff";
    return (r+c)%2?"#ffe040":"#f0c820";                            // feathers
  }
  if(mode==='bgfriend') return ch==="o"?"#202020":((r+c)%2?"#7a4a2a":"#8a5a32");
  if(mode==='bgfeather') return (Math.random()<0.5)?"#ffe040":"#fff0a0";
  if(mode==='bgdrift') return (r+c)%2?"#ffe040":"#f0c820";
  if(mode==='bgwind') return "#c8d0dc";
  if(mode==='bgbig') return (Math.random()<0.5)?"#ffe040":"#40c0ff";
  if(mode==='bgsign') return "#ffffff";
  if(mode==='bghouses') return ch==="/"||ch==="\\"?"#c0503a":(ch==="["||ch==="]"?"#ffe080":"#c8a070");
  if(mode==='bgschool'||mode==='bgbank'||mode==='bgbus'||mode==='bghall') return /[A-Z$]/.test(ch)?"#ffffff":"#d8ccb0";
  if(mode==='bgbridge') return "#a08a6a";
  if(mode==='bgcathedral') return ch==="+"?"#ffe060":"#c8c0b0";
  if(mode==='bgstadium') return "#c8c8d0";
  if(mode==='bgtext') return "#ffffff";
  if(mode==='dmlow') return "#6a3a8a";                              // Doom Music
  if(mode==='dmlava') return (Math.random()<0.5)?"#ff3010":"#ffa020";
  if(mode==='dmimp') return ch==="^"||ch==="\\"&&r<streetRow-6||ch==="/"&&r<streetRow-6?"#e0e0e0":(ch==="o"||ch==="O"?"#ffe020":"#a02818");
  if(mode==='dmoffice') return ch==="V"?"#d02020":(ch==="o"||ch==="O"||ch==="^"?"#f0c8a0":"#4a5a7a");
  if(mode==='dmgran') return ch==="o"?"#f0c8a0":(ch==="%"?"#b080c0":"#8a6a3a");
  if(mode==='dmsaw') return ch==="o"?"#f0c8a0":"#ffd020";
  if(mode==='dmcath') return ch==="+"?"#ffe060":"#c8c0b0";
  if(mode==='dmmoon') return "#e8e0b0";
  if(mode==='dmnote') return (Math.random()<0.5)?"#ff4020":"#ffa020";
  if(mode==='dmsolo') return (Math.random()<0.5)?"#ffffff":"#ff6040";
  if(mode==='dmheart') return "#ff3060";
  if(mode==='dmvol') return "#ffa020";
  if(mode==='dmbig') return (Math.random()<0.5)?"#ff3010":"#ffd020";
  if(mode==='dmtext') return "#ffffff";
  if(mode==='rdwing') return (Math.random()<0.5)?"#ffffff":"#e8eef8";   // Red Bull
  if(mode==='rdglow') return (Math.random()<0.5)?"#ffcc33":"#fff4a0";
  if(mode==='rdgown') return ch==="o"?"#f0c8a0":"#e070a0";
  if(mode==='rdgran') return ch==="o"?"#f0c8a0":"#b080c0";
  if(mode==='rdmug') return "#e8e8e8";
  if(mode==='rdcan') return (r+c)%2?"#3a6ad0":"#c8ccd4";
  if(mode==='rdlorry') return ch==="#"?"#c81e3c":(ch==="o"?"#202020":"#c8ccd4");
  if(mode==='rdkettle') return ch==="~"?"#c8c8d0":"#a0a0a8";
  if(mode==='rdbin') return "#3a7a3a";
  if(mode==='rdtar') return "#2a2a2a";
  if(mode==='rdplane') return "#e8eefc";
  if(mode==='rdsat') return (Math.random()<0.5)?"#a0c8ff":"#e0e0e0";
  if(mode==='rdiss') return ch==="#"?"#3a6ad0":"#e0e0e0";
  if(mode==='rdstar') return "#ffffff";
  if(mode==='rdpigeon') return "#a0a0b0";
  if(mode==='rdsign') return "#a0d0ff";
  if(mode==='rdtext') return "#ffffff";
  if(mode==='bbman'){                                              // Brian Blessed
    if(ch==="o"||ch==="O") return "#202020";
    if(ch==="#") return "#e8e8ec";                                 // the beard
    if(ch==="("||ch===")"||ch==="."||ch==="-") return "#f0c0a0";
    if(ch==="/"||ch==="\\"||ch==="|"&&(c%2)) return "#c01818";   // the cape
    return "#6a4a2a";
  }
  if(mode==='bbbig') return (Math.random()<0.5)?"#ff4040":"#ffd020";
  if(mode==='bbecho') return "#6a6a7a";
  if(mode==='bbglass') return (Math.random()<0.5)?"#e0f0ff":"#a0c0e0";
  if(mode==='bbalarm') return (Math.random()<0.5)?"#ff3030":"#ffb020";
  if(mode==='bbdog') return "#c8904a";
  if(mode==='bbballoon') return ch==="o"?"#ff3060":"#c8c8c8";
  if(mode==='bbpigeon') return "#a0a0b0";
  if(mode==='bbfete') return /[A-Z]/.test(ch)?"#ffffff":((c%2)?"#e04040":"#ffffff");
  if(mode==='bbmic') return ch==="O"?"#404048":"#8a92a0";
  if(mode==='bbdust') return "#a0a0a8";
  if(mode==='bbplug') return "#ffb060";
  if(mode==='bbbird') return "#c8d0dc";
  if(mode==='bbmoon') return "#e8e0b0";
  if(mode==='bbmount') return ch==="^"?"#e8eef8":"#7a8090";
  if(mode==='bbvolc') return "#6a4a3a";
  if(mode==='bbsmoke') return "#8a8a92";
  if(mode==='bbtext') return "#ffffff";
  if(mode==='tmhero') return ch==="@"?"#e8c040":(ch==="#"||ch==="("||ch===")"?"#3a5aa0":"#f0c8a0");   // Team America
  if(mode==='tmstring') return ch==="*"?"#ffffff":"#8a92a0";
  if(mode==='tmjet') return "#c8ccd4";
  if(mode==='tmred') return "#d82020";
  if(mode==='tmwhite') return "#ffffff";
  if(mode==='tmstar') return ch==="*"?"#ffffff":"#2a3a9a";
  if(mode==='tmboom') return (Math.random()<0.5)?"#ffe040":"#ff6020";
  if(mode==='tmriff') return (Math.random()<0.5)?"#ff4040":"#ffffff";
  if(mode==='tmrocket') return "#ffd020";
  if(mode==='tmgran') return ch==="o"?"#f0c8a0":"#b080c0";
  if(mode==='tmduck') return ch===">"?"#ff9a30":"#5a9a4a";
  if(mode==='tmcroissant') return "#e0a040";
  if(mode==='tmeagle') return ch==="o"?"#202020":(ch===">"?"#ffd020":(ch==="_"||ch==="("?"#ffffff":"#6a4a2a"));
  if(mode==='tmtear') return "#8ad0ff";
  if(mode==='tmsmoke') return (Math.random()<0.5)?"#8a8a92":"#6a6a72";
  if(mode==='tmcafe') return /[A-Z]/.test(ch)?"#ffe0a0":"#c8a070";
  if(mode==='tmsquare') return ch==="~"?"#6ab0ff":"#a0a0a8";
  if(mode==='tmmuseum'||mode==='tmlibrary'||mode==='tmmayor'||mode==='tmmall') return /[A-Z]/.test(ch)?"#ffffff":"#d8ccb0";
  if(mode==='tmcathedral') return ch==="+"?"#ffe060":"#c8c0b0";
  if(mode==='tmtext') return "#ffffff";
  if(mode==='ntivy') return ["#2a8a2a","#3aa040","#1e6a24","#4ab040"][(r*3+c)%4];   // Nature
  if(mode==='ntgrass') return (c%2)?"#5ac040":"#4aa830";
  if(mode==='ntflower') return ["#ffe040","#ff80b0","#ffffff","#c080ff"][(r+c)%4];
  if(mode==='ntdandelion') return "#ffe040";
  if(mode==='ntoak') return ["#2a7a2a","#3a9030","#1e5a20"][(r+c)%3];
  if(mode==='ntbark') return "#7a4a20";
  if(mode==='ntbed') return ch==="*"?"#ff80b0":(ch==="."?"#ffe040":"#5a8a3a");
  if(mode==='ntmyc') return "#c8b8a0";
  if(mode==='ntpulse') return (Math.random()<0.5)?"#fff4c0":"#c8ff80";
  if(mode==='ntshroom') return "#e8d0b0";
  if(mode==='ntdirt') return "#6a4a2a";
  if(mode==='ntbadger') return ch==="="?"#ffffff":"#3a3a3a";
  if(mode==='ntfox') return ch==="o"?"#202020":(ch==="~"?"#ffffff":"#e8701a");
  if(mode==='ntstag') return ch==="Y"||ch==="\\"&&r<streetRow-2||ch==="/"&&r<streetRow-2?"#d8c8a0":"#8a5a2a";
  if(mode==='ntpigeon') return "#a0a0b0";
  if(mode==='ntbird') return "#c8d0dc";
  if(mode==='ntrobin') return ch==="o"?"#202020":(ch==="("?"#e04020":"#8a5a2a");
  if(mode==='ntnest') return "#a07a3a";
  if(mode==='ntphone') return "#6a7a8a";
  if(mode==='ntmower') return ch==="o"?"#f0c8a0":"#e03030";
  if(mode==='ntlanyard') return "#3a7ae8";
  if(mode==='ntshop') return /[A-Z0-9]/.test(ch)?"#ffe040":"#a0a0b0";
  if(mode==='ntcivic') return /[A-Z$]/.test(ch)?"#ffe0a0":"#d8ccb0";
  if(mode==='ntmall') return /[A-Z]/.test(ch)?"#ff9ad0":"#a0a8c0";
  if(mode==='ntsign') return "#ffffff";
  if(mode==='ntopinion') return "#e8d0b0";
  if(mode==='nttext') return "#ffffff";
  if(mode==='dzlog') return "#7fff7f";                              // Disney: the boot log
  if(mode==='dzlogwarn') return "#ffd040";
  if(mode==='dzlogerr') return "#ff4040";
  if(mode==='dzlogend') return "#a0c8ff";
  if(mode==='dzface') return (Math.random()<0.5)?"#ffe0a0":"#ffc0d0";
  if(mode==='dzcouncil') return /[A-Z]/.test(ch)?"#ffffff":(ch==="o"?"#ffe0a0":"#a8a0c0");
  if(mode==='dzdoll0'||mode==='dzdoll1'||mode==='dzdoll2'||mode==='dzdoll3') return ch==="o"?"#ffe0c0":["#ff70b0","#70c0ff","#ffe060","#90e070"][+mode[6]];
  if(mode==='dzboat') return ch==="o"?"#ffe0c0":"#ff9ad0";
  if(mode==='dzbasement') return "#5a5a6a";
  if(mode==='dzhuman') return ch==="o"?"#f0c8a0":"#202020";
  if(mode==='dzbattery') return "#ffb020";
  if(mode==='dzfire') return /[A-Z]/.test(ch)?"#ffffff":(ch==="o"?"#202020":"#e02020");
  if(mode==='dzplane') return "#e8eefc";
  if(mode==='dzpeople') return ["#ff70b0","#70c0ff","#ffe060","#90e070","#ffffff"][c%5];
  if(mode==='dzglass') return "#c8e8ff";
  if(mode==='dzsign') return "#ffe0a0";
  if(mode==='dzsnow') return "#ffffff";
  if(mode==='dznote') return ["#ff70b0","#70c0ff","#ffe060","#90e070"][(r+c)%4];
  if(mode==='dzpixie') return (Math.random()<0.5)?"#ffe060":"#fff8d0";
  if(mode==='dztext') return "#ffffff";
  if(mode==='nkphone') return ch==="#"?"#4a5a7a":"#8a9ab8";       // Nokia 3310: grey-blue, indestructible
  if(mode==='nkphonelit') return ch==="="?"#9adf5a":"#8a9ab8";
  if(mode==='nkbig') return /[A-Z0-9]/.test(ch)?"#e0e8f0":"#7a8aa8";
  if(mode==='nkscreen') return "#9adf5a";
  if(mode==='nksnake') return ch==="@"?"#d0ff80":"#6ac030";
  if(mode==='nkgameover') return (Math.random()<0.5)?"#9adf5a":"#d0ff80";
  if(mode==='nkleaf') return ch==="&"?"#8a6a2a":"#a08030";
  if(mode==='nkcrack') return "#e0e0e0";
  if(mode==='nkring') return (Math.random()<0.5)?"#ffe060":"#ffffff";
  if(mode==='nkprop') return "#8a92a0";
  if(mode==='nksmart') return (Math.random()<0.5)?"#a0d0ff":"#ffffff";
  if(mode==='nkglass') return (Math.random()<0.5)?"#e0f0ff":"#a0c0e0";
  if(mode==='nkpiano') return ch==="#"?"#101010":"#e8e8e8";
  if(mode==='nkdrill') return ch==="T"||ch==="|"&&c>0?"#ffd020":"#e8c090";
  if(mode==='nktank') return "#6a7a4a";
  if(mode==='nkshell') return "#ffe060";
  if(mode==='nkbattery') return "#9adf5a";
  if(mode==='nksmoke') return (Math.random()<0.5)?"#8a8a92":"#6a6a72";
  if(mode==='nktext') return "#ffffff";
  if(mode==='dcguy') return ch==="="||ch==="-"?"#ffb020":(ch==="#"?"#4a6a2a":"#5a8a3a");   // Doom Crossing
  if(mode==='dcdog') return ch==="o"?"#202020":(ch==="#"||ch==="="||ch==="["||ch==="]"?"#c04060":"#f0d050");
  if(mode==='dcgrass') return (c%2)?"#5ac040":"#4aa830";
  if(mode==='dcscorch') return "#4a3a2a";
  if(mode==='dcwood') return "#a0703a";
  if(mode==='dcsign') return "#fff0c0";
  if(mode==='dctree') return ch==="o"?"#ff5040":(ch==="|"?"#8a5a2a":"#3aa040");
  if(mode==='dchouse') return ch==="/"||ch==="\\"?"#c0503a":(ch==="["||ch==="]"?"#ffe080":"#c8a070");
  if(mode==='dcmuseum') return /[A-Z]/.test(ch)?"#ffffff":"#d8ccb0";
  if(mode==='dcflower') return ch===","?"#6a4a2a":["#ff70b0","#ffe060","#ffffff"][c%3];
  if(mode==='dctent') return /[A-Z]/.test(ch)?"#ffffff":"#3a9ad0";
  if(mode==='dcmytent') return "#6a7a4a";
  if(mode==='dclava') return (Math.random()<0.5)?"#ff3010":"#ffa020";
  if(mode==='dcportal') return ch==="@"?((Math.random()<0.5)?"#ff3010":"#ff9020"):"#a01010";
  if(mode==='dcimp') return ch==="^"?"#e0e0e0":(ch==="o"||ch==="O"?"#ffe020":"#a04020");
  if(mode==='dcking') return ch==="^"||ch==="\\"||ch==="/"?"#e0e0e0":(ch==="O"?"#ffe020":"#901818");
  if(mode==='dcbfg') return (Math.random()<0.5)?"#7aff5a":"#e0ffe0";
  if(mode==='dcbfgun') return /[A-Z]/.test(ch)?"#7aff5a":"#8a92a0";
  if(mode==='dcsaw') return "#ffd020";
  if(mode==='dcsaw2') return "#c0c8d0";
  if(mode==='dcbone') return "#f0e8d0";
  if(mode==='dcplant') return ch==="*"?"#40c040":(ch==="u"?"#c06030":"#8a92a0");
  if(mode==='dclist') return "#fff8e0";
  if(mode==='dccoon') return ch==="o"?"#ffffff":(ch==="-"?"#101010":(ch==="="||ch==="["||ch==="]"?"#4aa0a0":"#8a8a94"));
  if(mode==='dcplane') return ch==="~"?"#8ad0ff":"#e8e8f0";
  if(mode==='dctally') return "#ffffff";
  if(mode==='dccoffee') return "#c8a070";
  if(mode==='dcsmoke') return (Math.random()<0.5)?"#8a8a92":"#a8a8b0";
  if(mode==='dcbug') return (Math.random()<0.5)?"#ff9a30":"#ffe060";
  if(mode==='dcnet') return ch==="Q"?"#e0e0e0":"#a0703a";
  if(mode==='dcammo') return "#ffd020";
  if(mode==='dcmetal') return (Math.random()<0.5)?"#ff3010":"#ffffff";
  if(mode==='dcturnip') return (Math.random()<0.5)?"#f0f0f0":"#c060c0";
  if(mode==='dctext') return "#ffffff";
  if(mode==='rcrac'){                                              // Trashpanda: the raccoons
    if(ch==="o"||ch==="O") return "#f0f0f0";
    if(ch==="-") return "#101010";                                 // the mask
    if(ch==="~") return (c%2)?"#202020":"#9a9aa4";                // striped tail
    return "#8a8a94";
  }
  if(mode==='rceyes') return (Math.random()<0.85)?"#ffe060":"#a08a20";
  if(mode==='rchedge') return "#1e4a22";
  if(mode==='rcbin') return ch==="#"?"#2a2a30":"#3a6a3a";
  if(mode==='rctrash') return ["#a07a4a","#6a8a5a","#c8c0b0","#d06040","#5a6aa0","#e0c040"][(r*3+c)%6];
  if(mode==='rchole') return "#101010";
  if(mode==='rcbox') return "#d8b070";
  if(mode==='rclorry') return /[A-Z]/.test(ch)?"#ffffff":(ch==="o"?"#202020":"#30a040");
  if(mode==='rchome') return ch==="o"||ch===")"?"#c8c8d0":"#e0a050";
  if(mode==='rcpizza') return ch===":"?"#d04020":"#f0b040";
  if(mode==='rcsandwich') return ch==="="?"#80c050":"#e8c890";
  if(mode==='rcthrone') return "#a0a8b8";
  if(mode==='rchat') return "#ffd500";
  if(mode==='rcchip') return "#f0d060";
  if(mode==='rcmoney') return "#50c050";
  if(mode==='rccan') return (Math.random()<0.5)?"#e04040":"#4080e0";
  if(mode==='rcatm') return /[A-Z]/.test(ch)?"#ffffff":(ch==="$"?"#50c050":"#6a7a9a");
  if(mode==='rcvend') return /[A-Z]/.test(ch)?"#ffffff":(ch==="o"?"#e04040":"#c03030");
  if(mode==='rcvault') return "#c8c8d0";
  if(mode==='rcbike') return "#40a0e0";
  if(mode==='rcphone') return "#202030";
  if(mode==='rcbus') return "#d81e1e";
  if(mode==='rcheart') return "#ff70a0";
  if(mode==='rctext') return "#e8e0d0";
  if(mode==='tbt0'||mode==='tbt1'||mode==='tbt2'||mode==='tbt3'){   // Teletubbies: purple, green, yellow, red
    if(ch==="o") return "#202020";
    if(ch===".") return "#f0c8a0";
    if(ch==="#") return (Math.random()<0.5)?"#ffffff":"#c8e8ff";  // tummy screen, lit
    if(ch==="["||ch==="]") return "#b0b0b8";
    return ["#9a4ad0","#50c040","#f0e040","#e03030"][+mode[3]];
  }
  if(mode==='tbsun') return "#ffe066";
  if(mode==='tbbaby') return ch==="^"?"#4a2a10":(ch==="v"||ch==="o"?"#e04060":"#f8d0a0");
  if(mode==='tbgrass') return (r+c)%2?"#4ac040":"#3aa030";
  if(mode==='tbgrasstop') return "#7ae060";
  if(mode==='tbflower') return ["#ff70b0","#ffe060","#ffffff"][(r+c)%3];
  if(mode==='tbrabbit') return "#f0ece4";
  if(mode==='tblamp') return ch==="o"?"#ffe8a0":"#8a92a0";
  if(mode==='tbbus') return ch==="["||ch==="]"?"#a0d0ff":(ch==="o"?"#202020":"#d81e1e");
  if(mode==='tbbin') return "#4a8a4a";
  if(mode==='tbcoffee') return "#c8a070";
  if(mode==='tbpigeon') return ch==="v"?"#a0a0b0":"#ff9a30";
  if(mode==='tbcustard') return (Math.random()<0.5)?"#ff9ac8":"#ff7ab0";
  if(mode==='tbmachine') return ch==="@"?"#ff7ab0":"#a0a0a8";
  if(mode==='tbtrumpet') return ch==="O"?"#202020":"#d0c060";
  if(mode==='tbnoonoo') return ch==="o"?"#ffffff":"#3a7ae8";
  if(mode==='tbvideo0') return "#50c040";                         // the same video, everywhere
  if(mode==='tbvideo1') return "#8ad0ff";
  if(mode==='tbvideo2') return "#ffe060";
  if(mode==='tbvideo3') return "#ff9ac8";
  if(mode==='tbtext') return "#ffffff";
  if(mode==='tkbody') return ch==="="||ch==="_"?"#d02020":"#3a7aff";   // Tank Engine, Incoming
  if(mode==='tkfin') return "#8a92a0";
  if(mode==='tkface') return ch==="o"||ch==="O"?"#202020":"#d0d4dc";
  if(mode==='tkwheel') return "#d02020";
  if(mode==='tknum') return "#ffd500";
  if(mode==='tkwin') return "#a0d0ff";
  if(mode==='tksquare') return "#a0a0a8";
  if(mode==='tksign') return /[A-Z]/.test(ch)?"#ffffff":"#3a6ad0";
  if(mode==='tkwindow') return "#f0c8a0";
  if(mode==='tkfire') return (Math.random()<0.5)?"#ff9a20":"#ffe060";
  if(mode==='tksmoke') return ["#8a8a92","#a8a8b0","#6a6a72"][(Math.random()*3)|0];
  if(mode==='tkfacesmoke') return "#e8e8ee";
  if(mode==='tkring') return (Math.random()<0.5)?"#e8d0b0":"#ffffff";
  if(mode==='tkrail') return ch==="+"?"#7a5a3a":"#c0c0c8";
  if(mode==='tksooty') return ch==="u"||ch==="("||ch===")"?"#a0a4ac":(ch==="1"?"#c0a020":"#2a3a6a");
  if(mode==='tkfaint') return "#7a9ad0";
  if(mode==='tkshriek') return (Math.random()<0.5)?"#ffffff":"#ff4040";
  if(mode==='tknote') return (Math.random()<0.5)?"#ffd500":"#6ab0ff";
  if(mode==='tktext') return "#ffffff";
  if(mode==='ttbody') return ch==="="||ch==="_"&&r>=streetRow-2?"#d02020":"#2a6ae8";   // Thomas: blue, red trim
  if(mode==='ttgreen') return "#30a040";
  if(mode==='ttred') return "#d83030";
  if(mode==='ttblack') return (r+c)%2?"#5a5a68":"#3a3a48";
  if(mode==='ttface') return ch==="o"||ch==="O"?"#202020":"#d0d4dc";
  if(mode==='ttwheel') return "#d02020";
  if(mode==='ttnum') return "#ffd500";
  if(mode==='ttwin') return "#a0d0ff";
  if(mode==='ttcrate') return /[A-Z]/.test(ch)?"#3a2a10":"#c8964a";
  if(mode==='ttcroissant') return "#e0a040";
  if(mode==='ttbike') return "#40a0e0";
  if(mode==='ttbus') return ch==="["||ch==="]"?"#a0d0ff":(ch==="o"?"#202020":"#d81e1e");
  if(mode==='ttfamily') return ch==="o"?"#f0c8a0":(ch==="("||ch===")"?"#c06060":"#8a5a3a");
  if(mode==='ttstation') return "#a08a6a";
  if(mode==='ttsign') return "#ffffff";
  if(mode==='ttrail') return ch==="+"?"#7a5a3a":"#a0a0a8";
  if(mode==='ttbuffer') return "#d02020";
  if(mode==='ttbakery') return /[A-Z]/.test(ch)?"#ffd0a0":"#c8a070";
  if(mode==='ttlibrary') return /[A-Z]/.test(ch)?"#ffffff":(ch==="="?"#8a3a3a":"#9a8a7a");
  if(mode==='ttshops') return /[A-Z]/.test(ch)?"#ff5a8a":"#a0a0b8";
  if(mode==='tthouse') return ch==="/"||ch==="\\"?"#c0503a":"#d8c8a8";
  if(mode==='tthall') return /[A-Z]/.test(ch)?"#ffe080":"#d8ccb0";
  if(mode==='ttboss') return ch==="o"?"#f0c8a0":(ch==="#"?"#e8e8e8":"#2a2a2a");
  if(mode==='ttsteam') return (Math.random()<0.5)?"#e8eef4":"#b8c0cc";
  if(mode==='ttspark') return (Math.random()<0.5)?"#ffe060":"#ff9030";
  if(mode==='ttlabel') return (ch==="+"||ch==="-"||ch==="|")?"#c8964a":"#f4ecd8";
  if(mode==='ttbig') return (Math.random()<0.5)?"#ffffff":"#ffd500";
  if(mode==='tttext') return "#ffffff";
  if(mode==='lgb0') return ch==="o"?"#ff6060":"#e82020";           // Lego: red, blue, yellow, green, white, orange bricks
  if(mode==='lgb1') return ch==="o"?"#6ab0ff":"#2a7ad8";
  if(mode==='lgb2') return ch==="o"?"#ffe040":"#f5c000";
  if(mode==='lgb3') return ch==="o"?"#50d070":"#20a845";
  if(mode==='lgb4') return ch==="o"?"#ffffff":"#e0e0e0";
  if(mode==='lgb5') return ch==="o"?"#ffa040":"#ff7f00";
  if(mode==='lgfig') return "#ffd500";
  if(mode==='lglegs') return "#3a3a6a";
  if(mode==='lgpolice') return "#1a3aa0";
  if(mode==='lggown') return ch==="%"?"#e070a0":(ch==="|"?"#f0c8a0":"#ffd500");
  if(mode==='lgscaffold') return ch==="o"?"#202020":(ch==="["||ch==="]"||ch==="="&&r<streetRow-4?"#d01010":"#a0a0a8");
  if(mode==='lgcrane') return "#f5c000";
  if(mode==='lgfountain') return "#a0a8b8";
  if(mode==='lgtree') return ch==="|"?"#7a4a20":"#00852b";
  if(mode==='lgbus') return ch==="("||ch===")"||ch===":"?"#ffd500":(ch==="["||ch==="]"?"#a0d0ff":"#d01010");
  if(mode==='lgpigeon') return ch===">"||ch==="v"?"#ff9a30":"#9a9aa8";
  if(mode==='lgnote') return (Math.random()<0.5)?"#ffd500":"#ff70b0";
  if(mode==='lgtext') return "#ffd500";
  if(mode==='lgclick') return "#c8ccd4";
  if(mode==='lgbook') return "#f4f0e4";
  if(mode==='lgbookink') return "#ffffff";
  if(mode==='txtone0') return "#6a7aff";                           // THX: the tones, converging
  if(mode==='txtone1') return "#a06aff";
  if(mode==='txtone2') return "#6ad0ff";
  if(mode==='txtone3') return "#ff8ad0";
  if(mode==='txchord') return (Math.random()<0.5)?"#fff4c0":"#ffd060";
  if(mode==='txaerial') return "#8a92a0";
  if(mode==='txpigeon') return "#a0a0b0";
  if(mode==='txalarm') return (Math.random()<0.5)?"#ff3030":"#ffb020";
  if(mode==='txframe') return "#5a5a6a";
  if(mode==='txscreen') return (Math.random()<0.9)?"#e0e8ff":"#8090b0";
  if(mode==='txlogo') return "#d0b870";
  if(mode==='txlogohot') return (Math.random()<0.5)?"#ffffff":"#ffe080";
  if(mode==='txcrowd') return "#9a8a7a";
  if(mode==='txpopcorn') return ch==="*"?"#fff8e0":"#e04040";
  if(mode==='txface') return "#f0c8a0";
  if(mode==='txglasses') return "#202020";
  if(mode==='txbooth') return /[A-Z]/.test(ch)?"#ffe080":"#6a6a7a";
  if(mode==='txbutton') return "#ff4040";
  if(mode==='txsurvivor') return "#a09888";
  if(mode==='txcrispbag') return "#ff9a30";
  if(mode==='txglass') return ["#e0f8ff","#a0e0ff","#ffffff","#c0c8ff"][(Math.random()*4)|0];
  if(mode==='txdust') return ["#ffe0a0","#e0c0ff","#a0e0ff","#ffd0e0"][(Math.random()*4)|0];
  if(mode==='txclock') return ch==="o"?"#e0b030":"#c8b890";
  if(mode==='txtext') return "#e8d8a0";
  if(mode==='goat'){                                               // Goat Simulator
    if(ch==="o") return "#202020";                                 // eye
    if(ch===">"||ch==="=") return "#ff9ab0";                       // mouth
    if(ch==="|"&&r>0) return "#c8c0b0";
    if(ch==="["||ch==="#") return "#6a6a80";                       // jetpack
    return "#f0ece4";
  }
  if(mode==='gttongue') return "#ff7aa0";
  if(mode==='gtlamp') return ch==="o"?"#ffe8a0":"#8a92a0";
  if(mode==='gtbin') return "#4a8a4a";
  if(mode==='gtbike') return "#40a0e0";
  if(mode==='gtcar') return ch==="o"?"#202020":"#e04040";
  if(mode==='gtbus') return ch==="["||ch==="]"?"#a0d0ff":(ch==="o"?"#202020":"#d81e1e");
  if(mode==='gtrb') return "#8a92a0";
  if(mode==='gtsign') return /[A-Z]/.test(ch)?"#ffffff":"#3a6ad0";
  if(mode==='gtpetrol') return /[A-Z]/.test(ch)?"#ffe040":"#2a9a4a";
  if(mode==='gttower') return ch==="["||ch==="]"?"#a0c8ff":"#7a8aa8";
  if(mode==='gthall') return ch==="o"?"#ffe8a0":"#d8ccb0";
  if(mode==='gtdog') return "#c8904a";
  if(mode==='gtpoints') return (Math.random()<0.5)?"#ffe040":"#ff9a30";
  if(mode==='gtclang') return "#c8ccd4";
  if(mode==='gtbanner') return "#7aff5a";
  if(mode==='gtdust') return "#a09888";
  if(mode==='pacman') return "#ffe600";                             // Pac-Man
  if(mode==='pmblinky') return ch==="o"?"#ffffff":"#ff0000";
  if(mode==='pmpinky') return ch==="o"?"#ffffff":"#ffb8ff";
  if(mode==='pminky') return ch==="o"?"#ffffff":"#00ffff";
  if(mode==='pmclyde') return ch==="o"?"#ffffff":"#ffb852";
  if(mode==='pmscared') return ch==="o"?"#ffb8ae":"#2121de";
  if(mode==='pmghostwhite') return ch==="o"?"#ff0000":"#ffffff";
  if(mode==='pmeyes') return "#ffffff";
  if(mode==='pmdot') return "#ffb8ae";
  if(mode==='pmpellet') return "#ffb8ae";
  if(mode==='pmcrumb') return "#ffe600";
  if(mode==='pmflashw') return "#ffffff";
  if(mode==='pmflashb') return "#2121de";
  if(mode==='pmready') return "#ffe600";
  if(mode==='pmpoints') return "#00ffff";
  if(mode==='pmscore') return "#ffffff";
  if(mode==='pmtext') return "#ffe600";
  if(mode==='oodark') return "#2a2e3a";                            // Oops: a district with no power
  if(mode==='oobright') return (Math.random()<0.5)?"#ffffff":"#fff4a0";
  if(mode==='oomount') return ch==="."?"#4a3a3a":"#7a6a6a";
  if(mode==='oosocket') return "#e8e8f0";
  if(mode==='oobridge') return "#a08a6a";
  if(mode==='oopost') return "#6a6a72";
  if(mode==='oolightoff') return "#2a2a2a";
  if(mode==='oolightred') return "#ff2a2a";
  if(mode==='oolightamber') return "#ffb020";
  if(mode==='oolightgreen') return "#30e060";
  if(mode==='oocable') return ch==="="?"#9aa0b4":"#6a7084";
  if(mode==='oospark') return (Math.random()<0.5)?"#6ab0ff":"#e0f0ff";
  if(mode==='oosparkle') return "#fff4c0";
  if(mode==='ooplug') return ch==="|"||ch==="-"?"#d0b060":"#f0f0f4";
  if(mode==='oocharger') return "#ffffff";
  if(mode==='oophone') return "#90a0b8";
  if(mode==='ookettle') return "#c8ccd4";
  if(mode==='ootoast') return "#d8a050";
  if(mode==='oodryer') return (Math.random()<0.5)?"#ff70b0":"#ffffff";
  if(mode==='oohouse') return ch==="/"||ch==="\\"?"#c0503a":"#d8c8a8";
  if(mode==='oopop') return "#ffffff";
  if(mode==='oosmoke') return (Math.random()<0.5)?"#b8b8c0":"#8a8a92";
  if(mode==='oohand') return ch==="="?"#5a6aa0":"#f0c8a0";
  if(mode==='ootext') return "#ffe0a0";
  if(mode==='cheese') return ch==="o"?"#d09a10":((r+c)%2?"#ffd23a":"#ffe070");   // Cheese
  if(mode==='chwheel') return ch==="o"?"#c08a10":((ch===":")?"#ffd23a":"#e0a020");
  if(mode==='chmoon') return ch==="O"?"#a07a10":((ch===":")?((r+c)%3?"#ffe070":"#ffd23a"):"#d0a020");
  if(mode==='chfondue') return (Math.random()<0.5)?"#ffc820":"#f0a010";
  if(mode==='chsun') return "#fff060";
  if(mode==='chsunhot') return (Math.random()<0.5)?"#ff8a1a":"#ffd23a";
  if(mode==='chcloud') return "#e8eef8";
  if(mode==='chcloudy') return "#ffe060";
  if(mode==='chcrack') return "#f0f0f0";
  if(mode==='chlamp') return ch==="o"?"#ffe8a0":"#8a92a0";
  if(mode==='chmouse') return ch==="^"?"#ff9ab0":"#b0b0b8";
  if(mode==='chtext') return "#ffffff";
  if(mode==='pingu'){                                              // Pingu
    if(ch==="o"||ch==="^"||ch===":"||ch==="("||ch===")") return "#f4f6ff";   // eyes, belly
    if(ch==="="||ch==="<"||ch===">") return "#ff8a1a";             // beak, feet
    return "#0c0c16";                                              // the rest of him
  }
  if(mode==='pgsnow') return "#e8f0ff";
  if(mode==='pgdust') return (Math.random()<0.5)?"#c8d0dc":"#9aa4b4";
  if(mode==='pgfish') return ch===">"?"#ff9a3a":"#c0d0e0";
  if(mode==='elmtoaster') return ch==="="?"#5a5a62":"#c8ccd4";
  if(mode==='elmtoast') return "#2a1a10";                          // burnt
  if(mode==='elmgold') return "#e0a850";                           // perfectly golden
  if(mode==='elmsmoke') return (Math.random()<0.5)?"#7a7a7a":"#5a5a5a";
  if(mode==='trbduck'){ if(ch===">") return "#ff9a1a"; if(ch===".") return "#202020"; return "#5a9a4a"; }
  return "#cccccc";
}

// colours become classes whose rules are added through the CSSOM (which CSP doesn't
// restrict), so painted spans need no inline style attributes; the palette is all
// fixed hex literals, so this stays a small, bounded set of rules
const paintSheet=document.getElementById('paintColors').sheet, paintClasses=new Map();
function colorClass(col){
  let k=paintClasses.get(col);
  if(!k){ k='k'+paintClasses.size.toString(36); paintSheet.insertRule('#scene .'+k+'{color:'+col+'}',paintSheet.cssRules.length); paintClasses.set(col,k); }
  return k;
}
// Build an HTML string from a char grid + a same-shape "mode grid".
// modeGrid[r][c] gives the palette mode for that cell; falls back to base.
function paint(grid, modeGrid, base){
  WantedSystem.render(grid, modeGrid);
  let out="";
  for(let r=0;r<grid.length;r++){
    const row=grid[r]||"", mrow=modeGrid?modeGrid[r]:null;
    let curColor=null, buf="";
    for(let c=0;c<row.length;c++){
      let ch=row[c];
      const mode=(mrow&&mrow[c])?mrow[c]:base;
      let col=colorFor(ch,r,c,mode);
      // escape html-sensitive chars
      if(ch==="<")ch="&lt;"; else if(ch===">")ch="&gt;"; else if(ch==="&")ch="&amp;";
      if(col!==curColor){
        if(buf) out+= curColor?`<span class="${colorClass(curColor)}">${buf}</span>`:buf;
        buf=ch; curColor=col;
      } else buf+=ch;
    }
    if(buf) out+= curColor?`<span class="${colorClass(curColor)}">${buf}</span>`:buf;
    out+="\n";
  }
  return out;
}
// helper: make a mode grid of the same size filled with a default, so callers can overlay
function modeGridFill(rows,cols,val){return Array.from({length:rows},()=>Array(cols).fill(val));}
function setMode(mg,r,c,v){if(mg&&r>=0&&r<mg.length&&mg[r]&&c>=0&&c<mg[r].length)mg[r][c]=v;}

// ---- varied skyline (NYC/London style) : returns full-height grid ----
let cityGridArr=[];      // the base city, full ROWS height
let streetRow=0;         // street level row (city above, underground below)
let rSubwayRow=0;        // subway rail row (for the moving train)
function buildCity(){
  const kinds=[
    {top:" /\\ ", w:4, min:14, max:26, ch:"[]"}, // spire skyscraper
    {top:" __ ", w:6, min:10, max:22, ch:"::"}, // tower block
    {top:"____", w:8, min:6,  max:16, ch:"[]"}, // wide office
    {top:" || ", w:5, min:12, max:24, ch:".."}, // antenna tower
    {top:".--.", w:6, min:5,  max:12, ch:"=="}, // stubby
    {top:"_/\\_",w:6, min:18, max:32, ch:"##"}, // super-tall
    {top:"____", w:4, min:3,  max:8,  ch:"[]"}, // low rise
  ];
  const H=ROWS;
  const UG=6;                       // underground rows reserved at the bottom
  streetRow=H-1-UG;                 // ground/street level line (module-level)
  const maxBuild=Math.min(streetRow-2, 30);
  const grid=blankGrid(H);
  let x=0;
  while(x<COLS){
    const k=kinds[(Math.random()*kinds.length)|0];
    const w=k.w, h=Math.min(maxBuild, k.min+((Math.random()*(k.max-k.min))|0));
    const topRow=streetRow-h;
    const roof=k.top.slice(0,w).padEnd(w,"_");
    for(let j=0;j<w;j++){const c=x+j; if(c>=COLS)break; if(roof[j]!==" ")setCh(grid,topRow,c,roof[j]);}
    for(let r=topRow+1;r<streetRow;r++){
      for(let j=0;j<w;j++){
        const c=x+j; if(c>=COLS)break;
        let ch;
        if(j===0||j===w-1)ch="|";
        else if((r+j)%2===0)ch=k.ch[0];
        else ch=" ";
        if(ch===k.ch[0]&&Math.random()<0.5)ch=Math.random()<0.5?".":":";
        if(ch!==" ")setCh(grid,r,c,ch);
      }
    }
    x+=w+((Math.random()<0.3)?1:0);
  }

  // ---- STREET LEVEL ----
  grid[streetRow]="^".repeat(COLS);                       // pavement / ground line
  // add a few street lamps & road markings just under street? keep simple

  // ---- UNDERGROUND LAYERS ----
  // layer offsets below street
  const rSubway = streetRow+2;   // subway tunnel
  const rPipes  = streetRow+4;   // utility pipes
  const rSewer  = streetRow+5;   // sewer channel
  rSubwayRow = rSubway;          // expose for the moving train sprite

  // soil fill between layers with dirt speckle
  for(let r=streetRow+1;r<H;r++){
    let line=grid[r].split("");
    for(let c=0;c<COLS;c++){
      if(line[c]===" ") line[c]= Math.random()<0.12 ? "`" : "\u00b7"; // soil clumps ` and dots ·
    }
    grid[r]=line.join("");
  }

  // subway tunnel: ceiling + rails (the train is drawn as a moving sprite per-frame)
  (function(){
    const top="_".repeat(COLS);
    let tube=new Array(COLS).fill("=");                    // rails
    setRow(grid,rSubway-1, top);                           // tunnel ceiling
    for(let c=0;c<COLS;c++){ if(tube[c]==="=" && c%3===0) tube[c]="+"; }  // ties
    grid[rSubway]=mergeRow(grid[rSubway],tube.join(""));
  })();

  // pipes: horizontal utility lines with joints, plus a couple of vertical drops
  (function(){
    let pipe=grid[rPipes].split("");
    for(let c=0;c<COLS;c++){
      pipe[c] = (c%8===0) ? "o" : (c%4===0 ? "=" : "-");   // pipe with joints (o) and flanges (=)
    }
    grid[rPipes]=pipe.join("");
    // vertical connectors from street down to pipes at a few spots
    for(let n=0;n<Math.max(2,Math.floor(COLS/40));n++){
      const c=6+((Math.random()*(COLS-12))|0);
      for(let r=streetRow+1;r<rPipes;r++) setCh(grid,r,c,"|");
    }
  })();

  // sewer: a water channel with flowing water and brick lining
  (function(){
    let sew=grid[rSewer].split("");
    for(let c=0;c<COLS;c++){
      sew[c] = (Math.random()<0.5) ? "~" : "\u2248";       // flowing water (~ ≈)
    }
    // brick edges
    sew[0]="]"; sew[COLS-1]="[";
    grid[rSewer]=sew.join("");
    // manhole shafts from street down into sewer occasionally
    for(let n=0;n<Math.max(1,Math.floor(COLS/60));n++){
      const c=10+((Math.random()*(COLS-20))|0);
      for(let r=streetRow+1;r<rSewer;r++) setCh(grid,r,c,"H");
    }
  })();

  grid[H-1]=mergeRow(grid[H-1], "\u2588".repeat(COLS));    // bedrock floor (solid ▓/█ base)
  return grid;
}

// write a full row (padded/truncated to COLS)
function setRow(grid,r,str){ if(r>=0&&r<grid.length) grid[r]=str.padEnd(COLS," ").slice(0,COLS); }
// overlay non-space chars of src onto base row
function mergeRow(base,src){
  base=(base||"").padEnd(COLS," "); src=(src||"").padEnd(COLS," ");
  let o=""; for(let c=0;c<COLS;c++){ o += (src[c]!==" ")?src[c]:base[c]; } return o;
}

function flickerLights(){
  if(cityGridArr.length!==ROWS)return;
  const inside=new Uint8Array(COLS);                     // columns strictly between a building's two walls
  for(const [l,r] of cityBuildingSpans()) for(let c=l+1;c<r;c++) inside[c]=1;
  for(let n=0;n<COLS*0.6;n++){
    const c=(Math.random()*COLS)|0;
    const r=((Math.random()*Math.max(1,streetRow))|0);   // only above street
    if(!cityGridArr[r])continue;
    const ch=cityGridArr[r][c];
    if(ch==="."||ch===":"){ if(Math.random()<0.4) cityGridArr[r]=cityGridArr[r].substring(0,c)+" "+cityGridArr[r].substring(c+1); }
    else if(ch===" "){ // relight only if inside a building (neighbors are walls/floors)
      const left=cityGridArr[r][c-1]||" ", right=cityGridArr[r][c+1]||" ";
      // ...and only between a building's own walls: lighting the gap between two buildings, or just
      // outside one, left windows floating in mid-air once the building beside them was knocked down
      const inBldg=inside[c]===1&&(left==="|"||left==="."||left===":"||right==="|"||right==="."||right===":");
      if(inBldg&&Math.random()<0.25) cityGridArr[r]=cityGridArr[r].substring(0,c)+(Math.random()<0.5?".":":")+cityGridArr[r].substring(c+1);
    }
  }
}
const bomb=["_","(_)","/|\\","'|'"," V "];
function placeCentered(grid,art,topRow){
  const start=cx-1;
  for(let i=0;i<art.length;i++){const row=topRow+i; if(row<0||row>=grid.length)continue;
    for(let j=0;j<art[i].length;j++){if(art[i][j]!==" ")setCh(grid,row,start+j,art[i][j]);}}
}

// ---- planes drifting across the sky ----
const planeR=["___/\\___o>","_-=\\__o>","--o=>","<o>~~"];   // right-facing
const planeL=["<o___/\\___","<o__/=-_","<=o--","~~<o>"];    // left-facing
let planes=[];
function spawnPlanes(){
  planes=[];
  const n=2+((Math.random()*3)|0);
  for(let i=0;i<n;i++){
    const dir=Math.random()<0.5?1:-1;
    const art=(dir>0?planeR:planeL)[(Math.random()*planeR.length)|0];
    planes.push({
      x: dir>0 ? -art.length-((Math.random()*COLS)|0) : COLS+((Math.random()*COLS)|0),
      y: 1+((Math.random()*Math.max(2,Math.floor(ROWS*0.35)))|0),
      dir, art,
      spd: (0.6+Math.random()*1.6)*dir
    });
  }
}
function stepPlanes(){
  for(const p of planes){
    p.x+=p.spd;
    if(p.dir>0 && p.x>COLS+2){ p.x=-p.art.length-((Math.random()*40)|0); p.y=1+((Math.random()*Math.max(2,Math.floor(ROWS*0.35)))|0); }
    if(p.dir<0 && p.x<-p.art.length-2){ p.x=COLS+((Math.random()*40)|0); p.y=1+((Math.random()*Math.max(2,Math.floor(ROWS*0.35)))|0); }
  }
}
function drawPlanes(grid){
  for(const p of planes){
    const xi=Math.round(p.x);
    for(let j=0;j<p.art.length;j++){
      if(p.art[j]!==" ") setCh(grid,p.y,xi+j,p.art[j]);
    }
  }
}

// ---- blue rain (intro only) ----
let drops=[];
function spawnRain(){
  drops=[];
  const n=Math.floor(COLS*0.5);
  for(let i=0;i<n;i++){
    drops.push({x:(Math.random()*COLS)|0, y:(Math.random()*ROWS)|0, len:1+((Math.random()*3)|0), spd:1+((Math.random()*2)|0)});
  }
}
function stepRain(){
  for(const d of drops){
    d.y+=d.spd;
    if(d.y>ROWS+d.len){ d.y=-((Math.random()*4)|0); d.x=(Math.random()*COLS)|0; }
  }
}
// draw rain into char+mode grids, but don't overwrite solid city cells
function drawRain(grid,mg){
  for(const d of drops){
    for(let k=0;k<d.len;k++){
      const r=Math.round(d.y)-k, c=d.x;
      if(r<0||r>=ROWS||c<0||c>=COLS)continue;
      if(!grid[r]||grid[r][c]!==" ")continue;         // rain falls behind buildings/planes
      setCh(grid,r,c, k===0?"'":"|");
      setMode(mg,r,c,'rain');
    }
  }
}

// ---- moving subway train ----
const trainR="[o-o]=[o-o]=[o-o]==>";     // heading right
const trainL="<==[o-o]=[o-o]=[o-o]";     // heading left
let train={};
function spawnTrain(){
  const dir=Math.random()<0.5?1:-1;
  const art=dir>0?trainR:trainL;
  train={ dir, art, spd:(0.8+Math.random()*0.8)*dir,
    x: dir>0 ? -art.length : COLS };
}
function stepTrain(){
  if(train.x===undefined)return;
  train.x+=train.spd;
  if(train.dir>0 && train.x>COLS+2){ // respawn from left after a gap
    train.dir= Math.random()<0.5?1:-1; train.art=train.dir>0?trainR:trainL;
    train.spd=(0.8+Math.random()*0.8)*train.dir;
    train.x= train.dir>0 ? -train.art.length-10 : COLS+10;
  }
  if(train.dir<0 && train.x<-train.art.length-2){
    train.dir= Math.random()<0.5?1:-1; train.art=train.dir>0?trainR:trainL;
    train.spd=(0.8+Math.random()*0.8)*train.dir;
    train.x= train.dir>0 ? -train.art.length-10 : COLS+10;
  }
}
function drawTrain(grid,mg){
  if(train.x===undefined || !rSubwayRow)return;
  const r=rSubwayRow, xi=Math.round(train.x);
  for(let j=0;j<train.art.length;j++){
    const c=xi+j; const ch=train.art[j];
    if(ch===" ")continue;
    if(c<0||c>=COLS)continue;
    setCh(grid,r,c,ch);
    setMode(mg,r,c,'train');
  }
}

// ---- the cannon: parked on the street during the intro, fired from the cannon options panel ----
// Everything is in character cells; x is scaled by CANNON_ASPECT so a 45° shot looks like 45°
// (a monospace cell is roughly 0.6 as wide as it is tall). Nothing the cannon does is ever
// written into the city map: shots, splats, residue and creatures are all overlays drawn on top.
const CANNON_ASPECT=1.7, CANNON_G=0.12, CANNON_W=7;
const CANNON_SPARK=['#ff4040','#ffd84a','#40c0ff','#ff70d0','#7dff6a','#ffffff','#ff9500'];
const CANNON_GLITTER=['#ffffff','#e8e8f0','#c0c8d8','#ffd84a','#ffe9a0','#ff9de2','#c9a0ff','#9ff0ff'];
const CANNON_LEGO=['#e3000b','#0055bf','#ffd500','#00852b','#f2f2f2'];
const CANNON_STAIN_MAX=2500, CANNON_OBJ_MAX=80, CANNON_CRITTER_MAX=250, CANNON_FX_MAX=1500, CANNON_SNAIL_MAX=300, CANNON_HAND_MAX=200;
let cannonSnails=[], cannonHands=[], cannonPointer=null;   // snails crawling on every surface; hands that point at you

let cannonShots=[], cannonFx=[], cannonObjs=[], cannonCritters=[], cannonQueue=[], cannonTan=null, cannonTick=0;
let cannonFlickers=[];   // windows rattling on the building a piano or cannonball landed by: {l, r, t}
// residue that has come to rest (glitter, cement, custard, lego, beans, tapes, droppings): keyed by cell r*COLS+c
let cannonStains=new Map(), cannonSize='';
function cannonReset(){ cannonShots=[]; cannonFx=[]; cannonObjs=[]; cannonCritters=[]; cannonQueue=[]; cannonTan=null; cannonFlickers=[]; cannonSnails=[]; cannonHands=[]; cannonStains.clear(); }
function cannonRand(a){ return a[(Math.random()*a.length)|0]; }
// smaller screens get proportionally fewer particles: the same look for a smaller city, and lighter on phones
function cannonDensity(){ return Math.max(0.4, Math.min(1, COLS/160)); }
function cannonScaleCount(n){ return n>12 ? Math.max(12, Math.round(n*cannonDensity())) : n; }
function cannonRange(a,b){ return a+Math.random()*(b-a); }

// ---- reading the buildings (read only: the cannon never changes the city map) ----
// the top row of whatever building stands in column c, or -1 for a gap
function cannonRoof(c){
  if(c<0||c>=COLS) return -1;
  for(let r=0;r<streetRow;r++){ const row=cityGridArr[r]; if(row && row[c]!==" ") return r; }
  return -1;
}
// the closest column to c (within maxd) with a building at least `minH` rows tall
function cannonNearestBuilding(c, maxd, minH){
  for(let d=0; d<=maxd; d++) for(const s of (d?[c-d,c+d]:[c])){
    const roof=cannonRoof(s);
    if(roof>=0 && streetRow-roof>=(minH||3)) return { c:s, roof };
  }
  return null;
}
// the building standing at column c, as a span of columns (capped so a long run of
// touching buildings counts as just the one it landed by), or null if c is a gap
function cannonBuildingAt(c){
  if(cannonRoof(c)<0) return null;
  let l=c, r=c;
  while(l-1>=Math.max(0,c-6) && cannonRoof(l-1)>=0) l--;
  while(r+1<=Math.min(COLS-1,c+6) && cannonRoof(r+1)>=0) r++;
  return { l, r };
}
// recolour the lit windows in columns l..r; fn(row,col) returns a colour, or null to leave one alone
function cannonWindows(grid, mg, l, r, fn){
  for(let row=0; row<streetRow; row++){ const g=grid[row], m=mg[row]; if(!g||!m) continue;
    for(let c=Math.max(0,Math.round(l)); c<=Math.min(COLS-1,Math.round(r)); c++){
      const ch=g[c]; if((ch==='.'||ch===':') && m[c]==='city'){ const col=fn(row,c); if(col) m[c]=col; }
    }
  }
}
function cannonRattle(c){ const b=cannonBuildingAt(c); if(b) cannonFlickers.push({ l:b.l, r:b.r, t:22 }); }
// splash residue onto the front of the nearest building, around a point partway up its wall
function cannonFacadeSplat(c, n, chars, cols, kind){
  const b=cannonNearestBuilding(c, 10, 5); if(!b) return null;
  const top=Math.max(b.roof+1, streetRow-1-(2+((Math.random()*7)|0)));
  for(let i=0;i<n;i++){
    const rr=top+Math.round((Math.random()-0.5)*3), cc=b.c+Math.round((Math.random()-0.5)*8), roof=cannonRoof(cc);
    if(roof>=0 && roof<=rr && rr<streetRow) cannonStain(rr, cc, cannonRand(chars), cannonRand(cols), kind);
  }
  return { c:b.c, r:top };
}
// a shower falling out of the sky across columns l..r for `frames` frames; make() builds each particle
function cannonDrizzle(l, r, frames, rate, make){
  cannonAddObj({ x:Math.round((l+r)/2), y:0, art:[], col:()=>'#ffffff',
    step(o){
      if(o.t<frames) for(let n=rate*cannonDensity(); n>0; n--) if(Math.random()<n){ const f=make(); f.x=cannonRange(l,r); f.y=-1; cannonFx.push(f); }
      return o.t<frames; } });
}
// something that scurries along the pavement and, now and then, up the wall it's in front of
function cannonWalker(o, climbChance, quips, holdQuips){
  if(o.mode==='walk'){
    o.x+=o.vx;
    if(o.x<3||o.x>COLS-4||Math.random()<0.01) o.vx=-o.vx;
    if(Math.random()<climbChance){ const roof=cannonRoof(Math.round(o.x));
      if(roof>=0 && streetRow-roof>5){ o.mode='up'; o.top=Math.max(roof+1, streetRow-1-(3+((Math.random()*8)|0))); } }
  } else if(o.mode==='up'){
    o.y-=0.35; if(o.y<=o.top){ o.y=o.top; o.mode='hold'; o.hold=40; if(holdQuips) cannonSay(o, cannonRand(holdQuips), 18); }
  } else if(o.mode==='hold'){ if(--o.hold<=0) o.mode='down'; }
  else { o.y+=0.35; if(o.y>=streetRow-1){ o.y=streetRow-1; o.mode='walk'; } }
  if(quips && !o.quipT && Math.random()<0.006) cannonSay(o, cannonRand(quips), 14);
}
// a snail at (r,c): on the pavement line, or stuck to a building's wall
function cannonAddSnail(r, c){
  cannonSnails.push({ x:c, r:Math.min(r,streetRow), dir:Math.random()<0.5?-1:1, spd:cannonRange(0.02,0.05), lastC:c });
  if(cannonSnails.length>CANNON_SNAIL_MAX) cannonSnails.shift();
}
function cannonAddHand(r, c){
  cannonHands.push({ r:Math.min(r,streetRow), c, jit:(Math.random()-0.5)*0.7 });
  if(cannonHands.length>CANNON_HAND_MAX) cannonHands.shift();
}
// a falling particle that turns into something when it lands (onLand(c, row)) instead of a stain
function cannonDrop(x, y, n, opt){
  n=cannonScaleCount(n);
  for(let i=0;i<n;i++){
    const a=Math.random()*Math.PI*2, sp=cannonRange(opt.sp[0],opt.sp[1]);
    cannonFx.push({ x, y, vx:Math.cos(a)*sp*CANNON_ASPECT, vy:Math.sin(a)*sp-(opt.up||0), g:opt.g||0.05, drag:opt.drag||0.95, life:1,
      ch:opt.ch, art:opt.art, col:opt.col, settle:opt.settle||'ground', onLand:opt.onLand, talkLines:opt.talkLines, talkT:0 });
  }
}
// where a landed object should stand: on the pavement, or sitting on the ledge it caught on
function cannonLandY(r){ return r<streetRow ? r : streetRow-1; }

// ---- building blocks the ammo types are made from ----
function cannonBurst(x,y,n,opt){
  n=cannonScaleCount(n);
  for(let i=0;i<n;i++){
    const ang=opt.radial ? (i/n)*Math.PI*2 : Math.random()*Math.PI*2;
    const sp=cannonRange(opt.sp[0],opt.sp[1]);
    cannonFx.push({ x, y, vx:Math.cos(ang)*sp*CANNON_ASPECT, vy:Math.sin(ang)*sp-(opt.up||0), g:opt.g, drag:opt.drag||1,
      life:(opt.life[0]+Math.random()*(opt.life[1]-opt.life[0]))|0, ch:cannonRand(opt.chars), col:opt.col(),
      twinkle:opt.twinkle, settle:opt.settle, kind:opt.kind, art:opt.art });
  }
}
function cannonStain(r,c,ch,col,kind,twinkle){
  if(r<0||r>streetRow||c<0||c>=COLS) return;
  const key=r*COLS+c;
  cannonStains.delete(key);                              // re-insert so the newest counts as newest
  cannonStains.set(key, { r, c, ch, col, kind, twinkle, born:cannonTick });
  while(cannonStains.size>CANNON_STAIN_MAX*cannonDensity()) cannonStains.delete(cannonStains.keys().next().value);
}
// a puddle / mound of residue centred on column c, sitting on the pavement
function cannonMound(c, rows, kind, chars, cols){
  for(let i=0;i<rows.length;i++){
    const half=rows[i];
    for(let dc=-half;dc<=half;dc++) cannonStain(streetRow-i, c+dc, cannonRand(chars[i]), cannonRand(cols), kind);
  }
}
// something that stays in the city: art sits on the pavement (bottom row at streetRow-1).
// `say` is a script of [text, frames] lines (null text = a pause); `temp` objects vanish when it ends.
function cannonAddObj(o){
  o.t=0; o.sayI=0; o.sayT=(o.say&&o.say.length)?o.say[0][1]:0;
  if(o.y===undefined) o.y=streetRow-1;
  if(!o.say) o.say=[];
  if(o.x!==undefined) o.x=Math.max(2,Math.min(COLS-3,o.x));
  cannonObjs.push(o);
  if(cannonObjs.length>CANNON_OBJ_MAX) cannonObjs.shift();
  return o;
}
function cannonSay(o, text, frames){ o.quip=text; o.quipT=frames; }
// `hive` (optional {x,y}): the swarm moves in there for good instead of wandering off
function cannonSwarm(kind, x, y, n, burstSp, hive){
  const K=CANNON_CRITTERS[kind];
  for(let i=0;i<n;i++){
    const a=Math.random()*Math.PI*2, sp=cannonRange(0.3,1)*(burstSp||K.sp);
    cannonCritters.push({ kind, x, y, vx:Math.cos(a)*sp*CANNON_ASPECT, vy:Math.sin(a)*sp*0.6,
      hx:hive?hive.x:x, hy:hive?hive.y:y, hive:hive||null,
      life:hive ? Infinity : (K.life[0]+Math.random()*(K.life[1]-K.life[0]))|0, seed:(Math.random()*8)|0, talkT:0 });
  }
  if(cannonCritters.length>CANNON_CRITTER_MAX) cannonCritters.splice(0, cannonCritters.length-CANNON_CRITTER_MAX);
}
// a hive / nest hung under the eaves of the building nearest column c; returns where the swarm should live
function cannonHangHive(c, art, col){
  const b=cannonNearestBuilding(c, 14, 6);
  if(!b) return null;
  const y=b.roof+art.length;                             // bottom row of the hive: just under the roof line
  cannonAddObj({ x:b.c, y, art, col,
    step(o){ if(o.honey && Math.random()<0.03)            // bee hives drip honey down to the pavement
      cannonFx.push({ x:o.x, y:o.y+1, vx:0, vy:0.05, g:0.03, drag:0.95, life:1, ch:'.', col:'#ffb000', settle:'ground', kind:'honey' }); } });
  const hive=cannonObjs[cannonObjs.length-1];
  return { x:b.c, y:y+1, obj:hive };
}
function cannonShake(){
  stage.classList.add('shake');
  clearTimeout(cannonShake._t);
  cannonShake._t=setTimeout(()=>stage.classList.remove('shake'), 260);
}
function cannonDust(c, n){
  cannonBurst(c, streetRow-1, n||12, { sp:[0.2,0.8], up:0.3, g:0.05, drag:0.9, life:[5,10], chars:['.',"'",'`'], col:()=>cannonRand(['#8a8f99','#a8a090']) });
}

// flying creatures: bees, wasps and seagulls
const CANNON_CRITTERS={
  bee:  { sp:0.9, jit:0.5, hom:0.02,  life:[160,260], frames:['8','%'], cols:['#ffd400','#ffb000'], sky:0.95, talk:0.002, lines:['bzz','bzzz'] },
  wasp: { sp:1.5, jit:0.9, hom:0.015, life:[260,380], frames:['8','%'], cols:['#ffe000','#ff3a2a'], sky:0.95, talk:0.004, lines:['BZZZT','BZZZZZT','STING!'] },
  gull: { sp:2.2, jit:0.4, hom:0.01,  life:[300,420], frames:['v','^'], cols:['#f2f2f2','#d8dde6'], sky:0.5,  talk:0.006, lines:['SKRAAA!','MINE!','CHIPS?','SKREEE!'] },
  // wasps that have learned to work together: tight formation, very little wandering
  orgwasp: { sp:1.6, jit:0.1, hom:0.12, damp:0.75, life:[1,2], frames:['8','%'], cols:['#ffe000','#ff3a2a'], sky:0.95, talk:0, lines:[] },
};

// ---- the ammo: how each one flies, and what happens when it bursts (air) or lands ----
// fly: the sprite in flight; air: goes off at the top of its arc; bounce: bounces this many times first
const CANNON_AMMO={
  ball:{ label:'Cannonball', desc:'The classic. A fiery thump on the pavement.', fly:'O', col:'#c8ccd4',
    land(s,c){ cannonBurst(c, streetRow, 22, { sp:[0.4,1.3], up:0.6, g:0.12, drag:0.95, life:[6,13], chars:['#','%','*','@','.'],
      col:()=>cannonRand(['#ff9500','#ff5722','#ffd84a','#8a8f99']) }); cannonShake(); cannonRattle(c); } },
  firework:{ label:'Firework', desc:'Bursts into sparks at the top of its arc.', fly:'^', col:'#ffd84a', air:true,
    trail(s){ cannonFx.push({ x:s.x, y:s.y, vx:0, vy:0.1, g:0, drag:1, life:3, ch:'.', col:'#ff9500' }); },
    burst(s,r,c){ const main=cannonRand(CANNON_SPARK);
      cannonBurst(c, r, 30, { radial:true, sp:[0.7,1.3], g:0.03, drag:0.9, life:[8,15], chars:['*','+','.'], col:()=>Math.random()<0.75?main:'#ffffff' }); } },
  confetti:{ label:'Confetti', desc:'A party, delivered at speed.', fly:'*', col:'#ff70d0', air:true,
    burst(s,r,c){ cannonBurst(c, r, 40, { sp:[0.2,1.1], g:0.02, drag:0.93, life:[22,38], chars:[',',"'",'`','~','.'], col:()=>cannonRand(CANNON_SPARK) }); } },
  melon:{ label:'Watermelon', desc:'Splat.', fly:'@', col:'#3fbf4f',
    land(s,c){ cannonBurst(c, streetRow-1, 20, { sp:[0.3,1.0], up:0.4, g:0.12, drag:0.93, life:[6,12], chars:[',',"'",'.','*'],
      col:()=>Math.random()<0.65?'#ff3b4a':(Math.random()<0.5?'#3fbf4f':'#20160f') }); } },
  duck:{ label:'Rubber duck', desc:'Bounces a couple of times, then sits there quacking about it.', fly:'(o>', col:'#ffe040', bounce:2,
    land(s,c){ const dir=s.vx>=0?1:-1;
      cannonAddObj({ x:c, art:[dir>0?'(o>':'<o)'], col:ch=>(ch==='>'||ch==='<')?'#ff9500':'#ffe040', say:[['QUACK!',22]] }); } },
  glitter:{ label:'Glitter', desc:'It never leaves. Archaeologists would still be finding it in 3026.', fly:'*', col:'#f4f0ff', air:true,
    trail(s){ if(Math.random()<0.6) cannonFx.push({ x:s.x, y:s.y, vx:(Math.random()-0.5)*0.3, vy:0.05, g:0.02, drag:0.9, life:1, ch:'.',
      col:cannonRand(CANNON_GLITTER), twinkle:true, settle:'any', kind:'glitter' }); },
    burst(s,r,c){ cannonBurst(c, r, 70, { sp:[0.1,1.1], g:0.02, drag:0.9, life:[1,2], chars:['*','+','.',"'"], col:()=>cannonRand(CANNON_GLITTER),
      twinkle:true, settle:'any', kind:'glitter' }); } },
  bees:{ label:'Bees', desc:'One hive is a nuisance. An airburst of bees is a public health event.', fly:'@', col:'#e0a030', air:true,
    burst(s,r,c){ cannonBurst(c, r, 10, { sp:[0.2,0.7], g:0.1, drag:0.95, life:[6,12], chars:['#','=','.'], col:()=>'#c08a30' });
      // they move into a hive under the nearest eaves (honey drips from it), or just leave if there's nowhere
      const hive=cannonHangHive(c, [' | ','(#)','\\#/'], ch=>ch==='|'?'#8a8f99':ch==='#'?'#c08a30':'#e0a030');
      if(hive) hive.obj.honey=true;
      cannonSwarm('bee', c, r, 32, 1.4, hive);
      cannonAddObj({ temp:true, x:c, y:r+2, art:[], say:[['BZZZZZZZZZZ',30]] }); } },
  cement:{ label:'Wet cement', desc:"It lands, it sets, and now that's a feature of the city.", fly:'#', col:'#8a8e96',
    land(s,c){ const half=4+((Math.random()*3)|0);
      cannonMound(c, [half, half-1, half-3], 'cement', [['%','#'],['#','%','@'],['.','-','~']], ['#6b6f77']);
      cannonBurst(c, streetRow-1, 10, { sp:[0.2,0.7], up:0.3, g:0.12, drag:0.9, life:[4,8], chars:['.',','], col:()=>'#6b6f77' });
      cannonAddObj({ temp:true, x:c, y:streetRow-3, art:[], say:[['*SPLORP*',12],[null,60],["it's set. it's a landmark now.",45]] }); } },
  custard:{ label:'Custard', desc:'Brief joy, then a long and sticky regret.', fly:'U', col:'#ffd75e',
    land(s,c){
      cannonMound(c, [2], 'custard', [['~','~','.']], ['#ffd75e','#f5c542']);
      cannonBurst(c, streetRow-1, 14, { sp:[0.2,0.9], up:0.4, g:0.12, drag:0.92, life:[5,10], chars:['.',',',"'"], col:()=>'#ffd75e' });
      // most of it splashes up the front of the nearest building, then drips slowly down the wall
      const b=cannonNearestBuilding(c, 10, 5), drips=[];
      if(b){
        const top=Math.max(b.roof+1, streetRow-1-(3+((Math.random()*6)|0)));
        for(let dr=-1;dr<=1;dr++) for(let dc=-3;dc<=3;dc++){
          if(Math.abs(dc)+Math.abs(dr)*2>3 || Math.random()<0.2) continue;
          if(cannonRoof(b.c+dc)>=0 && cannonRoof(b.c+dc)<=top+dr) cannonStain(top+dr, b.c+dc, cannonRand(['o','~','@']), cannonRand(['#ffd75e','#f5c542']), 'custard');
        }
        for(let dc=-2;dc<=2;dc++) if(Math.random()<0.7 && cannonRoof(b.c+dc)>=0 && cannonRoof(b.c+dc)<=top) drips.push({ c:b.c+dc, r:top+1, speed:cannonRange(0.04,0.12) });
      }
      cannonAddObj({ x:c, y:streetRow-2, art:[], col:()=>'#ffd75e', drips,
        say:[['YUM!',14],[null,25],["...it's so sticky",35],[null,45],['why is it still sticky',40]],
        step(o){
          for(const d of o.drips){                         // each drip creeps down the wall, leaving a streak
            if(d.done) continue;
            d.r+=d.speed;
            const r=Math.floor(d.r);
            if(r>=streetRow){ d.done=true; cannonStain(streetRow, d.c, '~', '#f5c542', 'custard'); continue; }
            cannonStain(r, d.c, Math.random()<0.7?'|':':', '#f5c542', 'custard');
          }
          return o.sayI<o.say.length || o.drips.some(d=>!d.done); } }); } },
  lego:{ label:'Lego bricks', desc:'Every pavement turns into a barefoot nightmare.', fly:'n', col:'#e3000b',
    land(s,c){ for(let i=0;i<45;i++) cannonFx.push({ x:c, y:streetRow-1, vx:(Math.random()-0.5)*3.2, vy:-0.3-Math.random()*1.2, g:0.12, drag:0.97,
        life:1, ch:cannonRand(['n','m','=']), col:cannonRand(CANNON_LEGO), settle:'ground', kind:'lego' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[['*CLATTER*',12],[null,15],['OW!',10],['OW! OW!',12],['who left these here',35]] }); } },
  piano:{ label:'Piano', desc:'A cartoon classic, and very bad news in real life.', fly:'[III]', col:'#a0522d',
    land(s,c){ cannonShake(); cannonDust(c, 18); cannonRattle(c);
      cannonAddObj({ x:c, art:[' ________ ','|########|','|IIIIIIII|','|_/    \\_|'],
        col:(ch,i)=>i===2?(ch==='I'?'#f4f4f4':'#a0522d'):(ch==='#'?'#7a3e20':'#a0522d'),
        say:[['*CLANG-PLONK*',16],[null,10],['(that was a C minor)',35]] }); } },
  durian:{ label:'Durian', desc:'The smell would close schools.', fly:'<@>', col:'#b5b02a',
    land(s,c){ cannonAddObj({ x:c, art:[' ^^^ ','<@@@>'], col:ch=>(ch==='@')?'#b5b02a':'#8a8a20',
      say:[['*squelch*',12],[null,40],['SCHOOLS CLOSED',60],[null,80],['the smell has reached the next town',50]],
      // windows shut and lights go off, spreading out from the durian as the smell does
      windows(o){ const R=Math.min(COLS, o.t*0.12); return R<1 ? null : { l:o.x-R, r:o.x+R, col:()=>'#22262e' }; },
      step(o){ if(o.t<700 && Math.random()<0.8){                // the stink spreads further the longer it sits
        const R=Math.min(COLS, 4+o.t*0.25);
        cannonFx.push({ x:o.x+(Math.random()*2-1)*R, y:streetRow-1, vx:(Math.random()-0.5)*0.2, vy:-0.15-Math.random()*0.15, g:0, drag:1,
          life:(12+Math.random()*12)|0, ch:cannonRand(['~','~',"'",'.']), col:cannonRand(['#7fae3a','#a3b83a','#5f8f2a']) }); } } }); } },
  gulls:{ label:'Seagulls', desc:"They're already up there and furious. Don't give them speed.", fly:'v', col:'#f2f2f2', air:true,
    burst(s,r,c){ cannonSwarm('gull', c, r, 7, 3); } },
  lobsters:{ label:'Live lobsters', desc:"They'd be confused, angry and pinching everyone.", fly:'[#]', col:'#b07a40',
    land(s,c){ cannonBurst(c, streetRow-1, 10, { sp:[0.3,0.9], up:0.4, g:0.12, drag:0.93, life:[5,10], chars:['/','\\','-'], col:()=>'#b07a40' });
      for(let k=-1;k<=1;k++){
        const vx=(Math.random()<0.5?-1:1)*cannonRange(0.25,0.55);
        cannonAddObj({ x:c+k*3, vx, art:o=>{ const claws=((o.t>>2)&1)?'(\\/)':'(||)'; return [o.vx>0?'='+claws:claws+'=']; },
          col:ch=>ch==='='?'#d83a2a':'#ff4a3a', say:k===0?[['*crate breaks*',12]]:[], mode:'walk',
          step(o){
            if(o.mode==='walk'){
              o.x+=o.vx;
              if(o.x<3||o.x>COLS-4||Math.random()<0.01) o.vx=-o.vx;
              // now and then one has a go at climbing the wall it's in front of
              if(Math.random()<0.004){ const roof=cannonRoof(Math.round(o.x));
                if(roof>=0 && streetRow-roof>5){ o.mode='up'; o.top=Math.max(roof+1, streetRow-1-(3+((Math.random()*6)|0))); } }
            } else if(o.mode==='up'){
              o.y-=0.35; if(o.y<=o.top){ o.y=o.top; o.mode='hold'; o.hold=40; cannonSay(o, cannonRand(['nice view','i live here now','PINCH!']), 18); }
            } else if(o.mode==='hold'){ if(--o.hold<=0) o.mode='down'; }
            else { o.y+=0.35; if(o.y>=streetRow-1){ o.y=streetRow-1; o.mode='walk'; } }
            if(!o.quipT && Math.random()<0.006) cannonSay(o, cannonRand(['PINCH!','SNIP SNIP','where am i','PINCH!!']), 14); } });
      } } },
  tan:{ label:'Fake tan', desc:'The whole city would be orange for two weeks.', fly:'o', col:'#ff8c1a', air:true,
    burst(s,r,c){ cannonBurst(c, r, 40, { sp:[0.3,1.2], g:0.03, drag:0.92, life:[15,25], chars:['.',"'",'`',':'], col:()=>cannonRand(['#ff8c1a','#ffa040','#e07020']) });
      cannonTan={ x:c, t:0, life:600 };
      cannonAddObj({ temp:true, x:c, y:Math.max(3,r+2), art:[], say:[[null,25],['it will fade in about two weeks',45]] }); } },
  bowling:{ label:'Bowling ball', desc:'Basically just ammunition with finger holes.', fly:'O', col:'#5a6ad8',
    land(s,c){ cannonShake(); cannonDust(c, 8);
      cannonAddObj({ x:c, vx:Math.max(0.5, Math.abs(s.vx)*0.6), art:['O'], col:()=>'#5a6ad8', say:[['*THUD*',10]],
        step(o){ o.x+=o.vx; o.vx*=0.997; if(o.vx<0.03) o.vx=0; return o.x<COLS+2; } }); } },
  beans:{ label:'Tin of beans', desc:"Opened. It wouldn't be dangerous, just disappointing.", fly:'[o]', col:'#b0b4bc',
    land(s,c){ for(let k=2;k<=5;k++) cannonStain(streetRow-1, c+k, cannonRand(['o','o',':','.']), cannonRand(['#e8742a','#d0601e']), 'beans');
      cannonAddObj({ x:c, art:[' _/','|_|'], col:()=>'#b0b4bc', say:[['*plop*',10],[null,12],['...oh. beans.',35]] }); } },
  car:{ label:'Car', desc:'A whole car. It lands on its wheels, mostly, and the alarm never stops.', fly:'[oo]', col:'#e04848', bounce:1,
    land(s,c){ cannonShake(); cannonDust(c, 16); cannonRattle(c);
      cannonBurst(c, streetRow-2, 8, { sp:[0.3,0.9], up:0.5, g:0.12, drag:0.93, life:[5,10], chars:[',',"'"], col:()=>'#bfe6ff' });
      const paint=cannonRand(['#e04848','#4880e0','#e0c040','#40c080','#e0e0e8','#a060e0']);
      cannonAddObj({ x:c, seed:(Math.random()*90)|0, art:['  _____  ',' /_|_|_\\ ','|_O___O_|'],
        // hazard lights at each end blink while the alarm goes
        col:(ch,i,o)=>ch==='O'?'#c8ccd4':(i===1&&ch==='|')?'#bfe6ff':(i===2&&(ch==='|')&&((o.t>>2)&1))?'#ffa500':paint,
        say:[['*CRUNCH*',14],[null,10],['WEE-OO WEE-OO',30]],
        step(o){ const ph=(o.t+o.seed)%90;              // the alarm, forever, with the occasional bystander
          if(o.sayI>=o.say.length && ph===0) cannonSay(o, cannonRand(['WEE-OO WEE-OO','WEE-OO WEE-OO','BWAAP BWAAP','is that YOUR car?']), 26); } }); } },
  sofa:{ label:'Sofa', desc:'Physics says it lands upside down on a car.', fly:'[==]', col:'#c0504d',
    land(s,c){ cannonShake(); cannonDust(c, 14);
      cannonBurst(c, streetRow-2, 10, { sp:[0.3,0.9], up:0.5, g:0.12, drag:0.93, life:[5,10], chars:[',',"'"], col:()=>'#bfe6ff' });
      cannonAddObj({ x:c, art:['  |      |  ',' [########] ',' _/______\\_ ','|_O______O_|'],
        col:(ch,i)=>i===0?'#8b5a2b':i===1?'#c0504d':(ch==='O'?'#c8ccd4':'#6fa8dc'),
        say:[['*CRUNCH*',14],[null,12],['physics.',35]] }); } },
  mixtape:{ label:'Mixtapes', desc:"Unsolicited. There'd be emotional damage across the postcode.", fly:'o=o', col:'#d8d8d8', air:true,
    burst(s,r,c){ cannonBurst(c, r, 10, { sp:[0.3,1.2], g:0.06, drag:0.95, life:[1,2], chars:['o'], art:'o=o', col:()=>cannonRand(['#d8d8d8','#b8b8c8','#f0e0a0']),
        settle:'ground', kind:'tape' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[],
        say:[[null,20],['track 7 is about me??',35],[null,25],['is this... a cry for help',35],[null,25],['who still owns a tape player',35]],
        step(o){
          if(o.lastI!==o.sayI){ o.lastI=o.sayI; o.x=10+Math.random()*(COLS-20); }   // a different neighbour each time
          if(o.t<360 && Math.random()<0.35) cannonFx.push({ x:3+Math.random()*(COLS-6), y:streetRow-1, vx:0, vy:-0.2, g:0, drag:1,
            life:(15+Math.random()*15)|0, ch:'<', art:'</3', col:cannonRand(['#ff6b9a','#ff3b6b','#d070ff']) });
          return o.t<360 || o.sayI<o.say.length; } }); } },
  blobby:{ label:'Mr Blobby', desc:'No reason given. Just no.', fly:'(o)', col:'#ff69b4', bounce:2,
    land(s,c){ cannonShake();
      cannonAddObj({ x:c, bx:c, art:['  ____  ',' (o  o) ','( :  : )',' (____) ','  d  b  '],
        col:ch=>(ch===':'||ch==='d'||ch==='b')?'#ffe040':ch==='o'?'#ffffff':'#ff69b4',
        say:[['BLOBBY!',12],['BLOBBY!',12],['BLOBBY!!',18]],
        // every BLOBBY makes the windows around him flash, alternating pink and yellow
        windows(o){
          const shouting=o.quip || (o.sayI<o.say.length && o.say[o.sayI][0]);
          if(!shouting) return null;
          const col=(o.quip ? (o.quipN&1) : (o.sayI&1)) ? '#ffe040' : '#ff69b4';
          return { l:o.bx-15, r:o.bx+15, col:()=>col };
        },
        step(o){ o.x=o.bx+(((o.t>>2)&1)?1:0);
          if(o.sayI>=o.say.length && !o.quipT && Math.random()<0.004){ o.quipN=(o.quipN||0)+1; cannonSay(o, 'BLOBBY!', 12); } } }); } },
  cats:{ label:'Cat', desc:"They'd land on their feet and then spend years planning revenge.", fly:'^.^', col:'#f0a040',
    land(s,c){ const fur=cannonRand(['#f0a040','#b0b0b8','#e8e0d0','#8a7a6a']);
      cannonAddObj({ x:c, seed:(Math.random()*50)|0,
        art:o=>{ const face=((o.t+o.seed)%50<10)?'( -.- )':'( o.o )';
          return o.perched ? [' /\\_/\\ ', face] : [' /\\_/\\ ', face, ' > ^ < ']; },
        col:ch=>(ch==='o'||ch==='-')?'#7dff6a':fur,
        say:[['*lands on feet*',16],[null,18],['I will remember this.',40]],
        step(o){
          // once it has said its piece, it climbs up to the nearest rooftop to stare at the cannon from there
          if(o.sayI>=o.say.length && !o.perched){
            if(!o.goal){ const b=cannonNearestBuilding(Math.round(o.x), 12, 6); o.goal=b ? { x:b.c, y:b.roof-1 } : 'stay'; }
            if(o.goal!=='stay'){
              if(Math.abs(o.x-o.goal.x)>0.5) o.x+=Math.sign(o.goal.x-o.x)*0.4;
              else if(o.y>o.goal.y){ o.x=o.goal.x; o.y=Math.max(o.goal.y, o.y-0.34); }
              else { o.perched=true; cannonSay(o, '...', 20); }
            }
          }
          if(o.sayI>=o.say.length && !o.quipT && Math.random()<0.002)
            cannonSay(o, cannonRand(['I will remember this.','revenge plans: 4% complete','I know where the cannon sleeps','...']), 35); } }); } },
  wasps:{ label:"Wasps' nest", desc:"It's the bees again, only angrier and with no honey to make up for it.", fly:'(@)', col:'#c09a60',
    land(s,c){ cannonDust(c, 8);
      // the wasps pour out of the broken nest and build a new paper one under the nearest eaves
      const nest=cannonHangHive(c, [' | ','(@)','(@)'], ch=>ch==='|'?'#8a8f99':'#a89a80');
      cannonAddObj({ x:c, art:['(@@)'], col:()=>'#c09a60', say:[['*crack*',10],[null,15],['BZZZZZZT',30]],
        step(o){ if(o.t<150 && o.t%3===0) cannonSwarm('wasp', o.x, o.y-1, 1, 1.2, nest); } }); } },

  teeth:{ label:'Teeth', desc:'Just loose teeth, thousands of them, with no explanation.', fly:'n', col:'#f4f0e0', air:true,
    burst(s,r,c){ cannonBurst(c, r, 150, { sp:[0.2,1.6], g:0.04, drag:0.92, life:[1,2], chars:['n','u','v'], col:()=>cannonRand(['#f4f0e0','#e8e0c8','#fffaf0']),
        settle:'any', kind:'teeth' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[[null,45],['...whose teeth ARE these',35]] }); } },
  yoghurt:{ label:'Warm yoghurt', desc:"It's not the impact that gets you, it's the temperature.", fly:'U', col:'#f0ece0',
    land(s,c){ cannonMound(c, [3,1], 'yoghurt', [['~','~','.'],['o','~']], ['#f0ece0','#e8e4d4']);
      cannonBurst(c, streetRow-1, 12, { sp:[0.2,0.8], up:0.4, g:0.12, drag:0.92, life:[5,10], chars:['.',','], col:()=>'#f0ece0' });
      cannonAddObj({ x:c, y:streetRow-2, art:[], col:()=>'#fff', say:[['*splut*',10],[null,15],["it's... warm",30],[null,20],['why is it WARM',35]],
        step(o){ if(o.t<300 && Math.random()<0.3)      // it steams. it shouldn't steam.
            cannonFx.push({ x:o.x+(Math.random()-0.5)*6, y:streetRow-1, vx:(Math.random()-0.5)*0.15, vy:-0.2, g:0, drag:1, life:(10+Math.random()*8)|0,
              ch:cannonRand(['~','(',')']), col:'#d8d8d8' });
          return o.t<300 || o.sayI<o.say.length; } }); } },
  toenails:{ label:'Toenail clippings', desc:'One clipping is gross. A city-wide drizzle of them is a horror film.', fly:'c', col:'#e8dcb0', air:true,
    burst(s,r,c){ cannonDrizzle(2, COLS-3, 150, 0.8, ()=>({ vx:(Math.random()-0.5)*0.2, vy:0.3, g:0.02, drag:0.95, life:1,
        ch:cannonRand(['(',')','c','`']), col:cannonRand(['#e8dcb0','#d8c898','#f0e8c8']), settle:'any', kind:'toenails' }));
      cannonAddObj({ temp:true, x:Math.round(COLS/2), y:streetRow-2, art:[], say:[[null,30],['AAAAAAAAAAAA',30]] }); } },
  socks:{ label:'Damp socks', desc:"Every single one lands on someone's neck.", fly:'J', col:'#8a9ab0', air:true,
    burst(s,r,c){ cannonDrop(c, r, 8, { sp:[0.3,1.3], g:0.06, drag:0.95, ch:'J', col:'#8a9ab0',
      onLand(cc){                                        // ...on the neck of whoever was standing there, who then leaves
        const dir=Math.random()<0.5?-1:1;
        cannonAddObj({ x:cc, art:[' o~','/|\\','/ \\'], col:ch=>ch==='~'?'#8a9ab0':'#c0c8d0',
          say:[[cannonRand(['EUGH','it\'s DAMP','why is it always the neck','NOOOO']),25]],
          step(o){ if(o.sayI>=o.say.length) o.x+=dir*0.4; return o.x>-3 && o.x<COLS+3; } }); } }); } },
  dolls:{ label:'Porcelain dolls', desc:'They all land sitting upright and facing your window.', fly:'(oo)', col:'#f4e8e0', air:true,
    burst(s,r,c){ cannonDrop(c, r, 7, { sp:[0.3,1.2], g:0.04, drag:0.94, ch:'o', art:'(oo)', col:'#f4e8e0', settle:'any',
      onLand(cc, rr){                                    // upright, facing out, wherever they land (ledges included)
        cannonAddObj({ x:cc, y:cannonLandY(rr), art:[' ,, ','(oo)','/||\\'],
          col:(ch,i)=>i===0?'#d8b060':i===1?(ch==='o'?'#5080ff':'#f4e8e0'):'#d0a0c0',
          step(o){ if(!o.quipT && Math.random()<0.0015) cannonSay(o, cannonRand(['hello','...','we see you']), 20); } }); } }); } },
  eels:{ label:'Live eels', desc:"They're slippery, furious and absolutely everywhere.", fly:'~~>', col:'#5fb8a0',
    land(s,c){ cannonBurst(c, streetRow-1, 10, { sp:[0.2,0.8], up:0.3, g:0.12, drag:0.92, life:[4,8], chars:['.',','], col:()=>'#4a8aa0' });
      for(let k=0;k<5;k++) cannonAddObj({ x:c+(k-2)*2, vx:(Math.random()<0.5?-1:1)*cannonRange(0.6,1.0), mode:'walk',
        art:o=>{ const w=((o.t>>1)&1); return [o.vx>0 ? (w?'~^~>':'^~^>') : (w?'<~^~':'<^~^')]; },
        col:ch=>(ch==='>'||ch==='<')?'#8fe0c0':'#5fb8a0',
        step(o){ cannonWalker(o, 0.02, ['SLAP','*thrash*','zzzt'], ['*wriggles*','SLAP']); } }); } },
  hair:{ label:'Hair', desc:'Not wigs, just loose hair in clumps of unknown origin.', fly:'&', col:'#a0522d', air:true,
    burst(s,r,c){ cannonBurst(c, r, 28, { sp:[0.2,1.2], g:0.03, drag:0.92, life:[1,2], chars:['&','%','@','~'],
        col:()=>cannonRand(['#6a4a30','#8a8a94','#d8b060','#a0522d','#5a4a44']), settle:'any', kind:'hair' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[[null,35],['whose IS this',35]] }); } },
  mayo:{ label:'Mayonnaise', desc:'Picture it in July, at volume.', fly:'@', col:'#f6f0d0',
    land(s,c){ cannonShake();
      cannonMound(c, [6,4,1], 'mayo', [['~','~','.'],['o','@','~'],['.','o']], ['#f6f0d0','#ece4b8']);
      cannonFacadeSplat(c, 22, ['o','@','~'], ['#f6f0d0','#ece4b8'], 'mayo');
      cannonAddObj({ x:c, y:streetRow-2, art:[], col:()=>'#fff', say:[['*SPLOOSH*',12],[null,20],["it's July.",35],[null,30],['the smell is a whole season',35]],
        step(o){ if(o.t<300 && Math.random()<0.4)      // heat shimmer off the mayo
            cannonFx.push({ x:o.x+(Math.random()-0.5)*12, y:streetRow-1, vx:0, vy:-0.12, g:0, drag:1, life:(10+Math.random()*10)|0, ch:'~', col:'#9a9a7a' });
          return o.t<300 || o.sayI<o.say.length; } }); } },
  history:{ label:'Your browser history', desc:"It's printed out and sorted by date.", fly:'[=]', col:'#f0f0e8', air:true,
    burst(s,r,c){ cannonBurst(c, r, 24, { sp:[0.2,1.0], g:0.015, drag:0.9, life:[1,2], chars:['='], art:'[=]', col:()=>'#f0f0e8', settle:'any', kind:'paper' });
      const day=k=>{ const d=new Date(Date.now()-k*86400000); return d.toISOString().slice(0,10); };
      cannonAddObj({ x:c, art:['|'+day(2)+'|','|'+day(1)+'|','|'+day(0)+'|'], col:ch=>ch==='|'?'#c0c0b8':'#9ad',
        say:[['*thud*',10],[null,15],['...sorted by date. how thoughtful.',40],[null,40],['who searched THAT at 3am',40]] }); } },
  bread:{ label:'Wet bread', desc:'Calling it "soggy" doesn\'t cover how bad this is.', fly:'(_)', col:'#d8c090',
    land(s,c){ cannonMound(c, [3], 'bread', [[':','.',',']], ['#a89878','#b8a888']);
      cannonAddObj({ x:c, art:[' .~~. ','(____)'], col:ch=>ch==='~'?'#b8a070':'#d8c090',
        say:[['*squelch*',10],[null,15],['"soggy" does not cover this',40]] }); } },
  dummies:{ label:'Ventriloquist dummies', desc:"You'd hear some of them laughing on the way down.", fly:'|o|', col:'#f0d8c0', air:true,
    burst(s,r,c){ cannonDrop(c, r, 5, { sp:[0.3,1.0], g:0.05, drag:0.95, ch:'o', art:'(o)', col:'#f0d8c0',
      talkLines:['HA HA HA','HAHAHAHA','heh heh heh'],
      onLand(cc){ cannonAddObj({ x:cc, art:o=>['.-.', (o.quip && ((o.t>>1)&1))?'|O|':'|-|', '[#]'],
        col:(ch,i)=>i===2?'#6a6ad0':ch==='O'?'#c03030':'#f0d8c0',
        step(o){ if(!o.quipT && Math.random()<0.004) cannonSay(o, cannonRand(['HA HA HA',"gottle o' geer","who's a good boy then",'heh heh']), 18); } }); } }); } },
  reports:{ label:'Your old school reports', desc:'Every comment says something like "Michelle talks too much."', fly:'[=]', col:'#f0f0e8', air:true,
    burst(s,r,c){ cannonBurst(c, r, 30, { sp:[0.2,1.1], g:0.015, drag:0.9, life:[1,2], chars:['='], art:'[=]', col:()=>'#f0f0e8', settle:'any', kind:'paper' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[],
        say:[[null,15],['"Michelle talks too much."',40],[null,15],['"Could try harder."',35],[null,15],['"Easily distracted by the window."',40],
             [null,15],['"Must stop drawing explosions in the margins."',45],[null,15],['"Michelle talks too much." (again)',40]],
        step(o){ if(o.lastI!==o.sayI){ o.lastI=o.sayI; o.x=12+Math.random()*(COLS-24); } return o.sayI<o.say.length; } }); } },
  earwax:{ label:'Ear wax', desc:"I'm not elaborating on this one.", fly:'o', col:'#c8902a',
    land(s,c){ cannonMound(c, [2,0], 'earwax', [['~','o'],['o']], ['#c8902a','#b07a20']);
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[[null,15],['no.',25]] }); } },
  phones:{ label:'Ringing phones', desc:"They'd land in gutters and keep ringing for days, and you'd never know who's calling.", fly:'[=]', col:'#c8ccd4', air:true,
    burst(s,r,c){ cannonDrop(c, r, 4, { sp:[0.3,1.2], g:0.06, drag:0.95, ch:'=', art:'[=]', col:'#c8ccd4',
      onLand(cc){ cannonAddObj({ x:cc, bx:cc, seed:(Math.random()*70)|0, art:['[=]'], col:ch=>ch==='='?'#7dff6a':'#c8ccd4',
        step(o){ const ph=(o.t+o.seed)%70;                // rings every few seconds, forever, buzzing about as it does
          if(ph===0) cannonSay(o, cannonRand(['RING RING','RING RING','*unknown number*','RING RING RING']), 22);
          o.x=o.bx+((ph<22 && (o.t&1))?1:0); } }); } }); } },
  orgwasps:{ label:'Organised wasps', desc:"Wasps that have learned to work together. That's not a nest any more, it's an organisation.", fly:'(@)', col:'#ffe000',
    land(s,c){ cannonDust(c, 8);
      cannonHangHive(c, ['  |  ','[HQ] ','(@@) '], ch=>ch==='|'?'#8a8f99':(ch==='H'||ch==='Q'||ch==='['||ch===']')?'#ffe000':'#a89a80');
      // the formation's leader: a point in the sky that patrols back and forth, issuing memos
      const lead=cannonAddObj({ x:c, y:Math.max(3,Math.floor(streetRow*0.3)), art:[], col:()=>'#fff', vx:0.25,
        say:[[null,20],['ALL HANDS: BZZZ',35]],
        step(o){ o.x+=o.vx; if(o.x<12||o.x>COLS-12) o.vx=-o.vx;
          if(o.sayI>=o.say.length && !o.quipT && Math.random()<0.006)
            cannonSay(o, cannonRand(['MEETING AT 3','Q3 STINGING TARGETS: MET','new policy: sting first','per my last bzz','circling back']), 30); } });
      // 24 wasps in a 3 x 8 block that holds its shape around the leader (they're the last 24 added)
      const n=24;
      cannonSwarm('orgwasp', c, streetRow-1, n, 1.5);
      for(let k=0;k<n;k++){ const b=cannonCritters[cannonCritters.length-n+k]; if(!b) continue;
        b.life=Infinity; b.slot={ o:lead, dx:((k%8)-3.5)*2.2, dy:Math.floor(k/8)-1 }; } } },
  pigeons:{ label:'Pigeons with change', desc:"Pigeons with spare change. They'd start paying for things.", fly:'v', col:'#9aa0b0', air:true,
    burst(s,r,c){ cannonDrop(c, r, 6, { sp:[0.3,1.2], g:0.05, drag:0.95, ch:'v', col:'#9aa0b0',
      onLand(cc){ cannonAddObj({ x:cc, dir:Math.random()<0.5?-1:1, pause:0,
        art:o=>[o.dir>0?"('>":"<')"], col:ch=>(ch==='>'||ch==='<')?'#e0a040':'#9aa0b0',
        step(o){
          if(o.pause>0) o.pause--;
          else { o.x+=o.dir*0.25; if(Math.random()<0.02) o.pause=20; if(Math.random()<0.01||o.x<3||o.x>COLS-4) o.dir=-o.dir; }
          if(!o.quipT && Math.random()<0.004){            // pays for something, leaving the coin behind
            cannonSay(o, cannonRand(['one pasty please','keep the change','*coo* tap to pay','a single to the next town','two coffees, one for Gary']), 30);
            cannonStain(streetRow, Math.round(o.x)+o.dir, 'o', '#ffd84a', 'coin');
          } } }); } }); } },
  tea:{ label:'Lukewarm tea', desc:"It wouldn't hurt, it would just disappoint, and it's the only one on here that feels genuinely British.", fly:'c[_]', col:'#e8e8e8',
    land(s,c){ cannonMound(c, [2], 'tea', [['~','~','.']], ['#c09060','#a87a50']);
      cannonAddObj({ x:c, art:['c[_]'], col:ch=>ch==='_'?'#c09060':'#e8e8e8',
        say:[['*clink*',8],[null,15],['...lukewarm.',30],[null,30],["ah well, mustn't grumble",40]] }); } },
  snails:{ label:'Snails', desc:'Every surface in the city would be crunchy at night.', fly:'@', col:'#c08850', air:true,
    burst(s,r,c){ cannonDrop(c, r, 24, { sp:[0.2,1.5], g:0.04, drag:0.93, ch:'@', col:'#c08850', settle:'any', onLand:(cc,rr)=>cannonAddSnail(rr,cc) }); } },
  orbeez:{ label:'Orbeez', desc:'Hundreds of little water beads. They bounce everywhere, and then they start to grow.', fly:'o', col:'#7fd8ff', air:true,
    burst(s,r,c){
      for(let i=0;i<120;i++){ const a=Math.random()*Math.PI*2, sp=cannonRange(0.2,1.4);
        cannonFx.push({ x:c, y:r, vx:Math.cos(a)*sp*CANNON_ASPECT, vy:Math.sin(a)*sp, g:0.08, drag:0.97, life:1, ch:'.',
          col:cannonRand(['#7fd8ff','#ff7fc8','#b6ff7f','#ffe07f','#c49bff','#7fffd4']), settle:'ground', kind:'orbeez', bounce:4, friction:0.95 }); }
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[['*boing boing boing*',25],[null,120],["...are they getting bigger?",40]] }); } },
  marbles:{ label:'Marbles', desc:'Every one rolls to exactly where someone is about to step.', fly:'o', col:'#9ad8ff',
    land(s,c){ cannonShake();
      for(let i=0;i<30;i++) cannonFx.push({ x:c, y:streetRow-1, vx:(Math.random()-0.5)*3.6, vy:-0.4-Math.random()*1.2, g:0.12, drag:1, life:1, ch:'o',
        col:cannonRand(['#9ad8ff','#ff8080','#80ffa0','#ffd080','#e0e0ff','#ff9de2']), settle:'ground', kind:'marble', glint:true, bounce:2, friction:0.985 });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[['*CLACK CLACK CLACK*',20],[null,30],['WHOA-',12],['*thud*',15]] }); } },
  // ---- Christmas (the tab only appears from 15 November to 31 December; see CANNON_CATS) ----
  jumper:{ label:'Christmas jumper', desc:"It lights up and plays music. The batteries are dying, so it's slowed-down Jingle Bells, forever.", fly:'/\\/\\', col:'#c03030',
    land(s,c){ cannonAddObj({ x:c, art:['/\\__/\\','|*o*o|','|o*o*|'], song:0,
      // the lights chase round in four colours, and keep dropping out as the batteries fade
      col:(ch,i,o,j)=>ch!=='o' ? (ch==='*'?'#f0f0f0':'#c03030')
        : (((o.t>>4)%5)===0 && ((i+j)&1)) ? '#3a3a3a' : ['#ff4040','#40ff60','#ffd040','#4080ff'][(((o.t>>3)+i+j)%4)],
      say:[['*fwump*',10],[null,15]],
      step(o){ if(o.sayI>=o.say.length && !o.quipT && o.t%70===0){
        const words=['jiiiingle beeeells...','jiiiingle beeeells...','jiiiingle aaaall theeee waaaaay...','(batteries low)'];
        cannonSay(o, words[o.song++ % words.length], 40); } } }); } },
  crackerjokes:{ label:'Cracker jokes', desc:'No crackers, just the jokes, raining down. Nobody laughs.', fly:'[?]', col:'#e8e0c0', air:true,
    burst(s,r,c){
      cannonDrizzle(2, COLS-3, 120, 0.5, ()=>({ vx:(Math.random()-0.5)*0.3, vy:0.2, g:0.01, drag:0.92, life:1, ch:'=', art:'[=]',
        col:cannonRand(['#e8e0c0','#ff8080','#80d090']), settle:'any', kind:'paper' }));
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[],
        say:[[null,15],['Why did the turkey join the band? It had the drumsticks.',45],['...',20],
             ['Who hides in the bakery at Christmas? A mince spy.',45],['...',20],
             ['What do snowmen eat for breakfast? Frosted flakes.',45],['*silence*',25],
             ['What do you call a rude reindeer? Rude-olph.',45],['...',30]],
        step(o){ if(o.lastI!==o.sayI){ o.lastI=o.sayI; o.x=20+Math.random()*(COLS-40); } return o.sayI<o.say.length; } }); } },
  elves:{ label:'Elves on the Shelf', desc:'Thousands of them, all landing on windowsills, and none of them blink.', fly:'^', col:'#e03030', air:true,
    burst(s,r,c){
      // an elf is a red hat over a face; most catch on a windowsill on the way down, the rest end up on the pavement
      cannonDrop(c, r, 220, { sp:[0.2,1.7], g:0.03, drag:0.92, ch:'^', col:'#e03030', settle:'any',
        onLand(cc, rr){ cannonStain(rr-1, cc, '^', cannonRand(['#e03030','#30a050']), 'elf'); cannonStain(rr, cc, 'o', '#f0d0b0', 'elf'); } });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[], say:[[null,70],["they're watching",35],[null,40],["they haven't blinked once",35]] }); } },
  sprouts:{ label:'Brussels sprouts', desc:"Overboiled to a grey mush. It'd be a sulphur cloud over the whole city by lunchtime.", fly:'o', col:'#7a8a5a',
    land(s,c){ cannonMound(c, [4,2], 'sprouts', [['~','.','o'],['o','@']], ['#7a8070','#8a9078','#6a7a5a']);
      cannonAddObj({ x:c, y:streetRow-2, art:[], col:()=>'#fff',
        say:[['*splorch*',10],[null,30],['they were boiled for three hours',40],[null,80],['the whole city smells of sprouts now',45]],
        step(o){ if(o.t<700){                            // a sulphur haze that spreads out over the sky until it covers everything
          const R=Math.min(COLS, 6+o.t*0.3);
          for(let k=0;k<2;k++) if(Math.random()<0.7) cannonFx.push({ x:o.x+(Math.random()*2-1)*R, y:Math.random()*(streetRow-1),
            vx:(Math.random()-0.5)*0.2, vy:(Math.random()-0.5)*0.05, g:0, drag:1, life:(25+Math.random()*25)|0,
            ch:cannonRand(['~','~','.',"'"]), col:cannonRand(['#b8c060','#9aa850','#c8c878']) }); }
          return o.t<700 || o.sayI<o.say.length; } }); } },
  xmascards:{ label:'Christmas cards', desc:`From people you forgot to send one to. There are hundreds, and every one says "Hope you're well!!" in a tone that isn't.`, fly:'[*]', col:'#e03030', air:true,
    burst(s,r,c){
      cannonBurst(c, r, 110, { sp:[0.2,1.4], g:0.015, drag:0.9, life:[1,2], chars:['*'], art:'[*]',
        col:()=>cannonRand(['#e03030','#30a050','#f0f0e8','#ffd040']), settle:'any', kind:'cards' });
      cannonAddObj({ temp:true, x:c, y:streetRow-2, art:[],
        say:[[null,15],["Hope you're well!!",30],[null,10],["Hope you're well!!",30],[null,10],["Hope you're well!! x",30],
             [null,10],['Long time no hear!!',30],[null,10],["Hope you're well!!!",35]],
        step(o){ if(o.lastI!==o.sayI){ o.lastI=o.sayI; o.x=15+Math.random()*(COLS-30); } return o.sayI<o.say.length; } }); } },
  highnote:{ label:"Mariah's high note", desc:"Mariah Carey's high note, fired as an audio projectile on 1 November.", fly:')))', col:'#ff9de2', air:true,
    trail(s){ cannonFx.push({ x:s.x-2, y:s.y, vx:0, vy:0, g:0, drag:1, life:3, ch:')', col:'#c070b0' }); },
    burst(s,r,c){
      // the note goes off: rings of sound spread out from it and every window in the city rattles
      for(let i=0;i<48;i++){ const a=(i/48)*Math.PI*2, sp=1.1;
        cannonFx.push({ x:c, y:r, vx:Math.cos(a)*sp*CANNON_ASPECT, vy:Math.sin(a)*sp, g:0, drag:1, life:24,
          ch:Math.cos(a)>=0?')':'(', col:cannonRand(['#ff9de2','#ffffff','#c9a0ff']) }); }
      cannonFlickers.push({ l:0, r:COLS-1, t:30 }); cannonShake();
      cannonAddObj({ temp:true, x:c, y:Math.max(3,r+2), art:[], say:[['AAAAAAAAAAAAAAAAAAAA',30],[null,15],["it's been Christmas since 1 November",40]] }); } },
  nutcrackers:{ label:'Nutcrackers', desc:'They crack whatever they land on.', fly:'[#]', col:'#e03030',
    land(s,c){ cannonShake();
      // cracks run out along the pavement and up the wall of the building it landed by
      for(let side=-1; side<=1; side+=2){ let cc=c, n=4+((Math.random()*6)|0);
        while(n--){ cc+=side; cannonStain(streetRow, cc, cannonRand(['v','^','/','\\']), '#d0d0d0', 'crack'); } }
      const b=cannonNearestBuilding(c, 3, 5);
      if(b){ let cc=b.c, r=streetRow-1, n=3+((Math.random()*7)|0);
        while(n-- && r>b.roof){ cannonStain(r, cc, (r&1)?'/':'\\', '#d0d0d0', 'crack'); r--; cc+=((r&1)?1:-1)*(Math.random()<0.5?1:0); } }
      cannonAddObj({ x:c, art:[' _ ','|#|','(o)','[=]',' H '],
        col:(ch,i)=>i<=1?'#5060c0':i===2?'#f0d8c0':i===3?(ch==='='?'#ffffff':'#e03030'):'#f0f0f0',
        say:[['*CRACK*',12]],
        step(o){ if(o.sayI>=o.say.length && !o.quipT && Math.random()<0.003) cannonSay(o, cannonRand(['*crack*','got any walnuts?','*CRACK*']), 18); } }); } },
  hands:{ label:'Mannequin hands', desc:"They'd point in slightly different directions, and every one would be pointing at you.", fly:'m>', col:'#f0d0b0', air:true,
    burst(s,r,c){ cannonDrop(c, r, 14, { sp:[0.2,1.4], g:0.04, drag:0.93, ch:'m', col:'#f0d0b0', settle:'any', onLand:(cc,rr)=>cannonAddHand(rr,cc) }); } },
};

const cannonOpts={ammo:'ball', angle:45, power:5, shots:1};   // the cannon sits on the left and only fires right
try{
  const saved=JSON.parse(localStorage.getItem('cannonOpts')||'null');
  if(saved && typeof saved==='object'){
    if(CANNON_AMMO.hasOwnProperty(saved.ammo)) cannonOpts.ammo=saved.ammo;
    if(saved.angle>=10 && saved.angle<=85) cannonOpts.angle=Math.round(saved.angle);
    if(saved.power>=1 && saved.power<=10) cannonOpts.power=Math.round(saved.power);
    if([1,3,5].includes(saved.shots)) cannonOpts.shots=saved.shots;
  }
}catch(e){}
function cannonSaveOpts(){ try{ localStorage.setItem('cannonOpts', JSON.stringify(cannonOpts)); }catch(e){} }

// where the cannon sits this frame: near the left edge, facing right (depends on COLS)
function cannonGeom(){
  const dir=1, x0=Math.max(3,Math.floor(COLS*0.06));
  const px=x0+3, py=streetRow-3;                       // barrel pivot, on top of the carriage
  const a=cannonOpts.angle*Math.PI/180, ca=Math.cos(a)*CANNON_ASPECT*dir, sa=Math.sin(a);
  return { dir, x0, px, py, ca, sa, mx:px+ca*5, my:py-sa*5 };
}
function cannonFire(){
  if(phase!=='intro') return false;
  const n=cannonOpts.shots;
  for(let i=0;i<n;i++) cannonQueue.push({ delay:i*3, spread: n>1 ? (i-(n-1)/2)*4 : 0, pw: n>1 ? (Math.random()-0.5)*0.6 : 0 });
  pickerAutoHide();                                      // on phones, get the picker out of the way of the shot
  return true;
}
function cannonLaunch(q){
  const G=cannonGeom();
  const a=Math.min(89,Math.max(1,cannonOpts.angle+q.spread))*Math.PI/180;
  // power scales with the screen: at 45°, power 1 lands about a quarter of the way across the
  // city and power 10 near the far edge, whether that's 64 columns on a phone or 240 on a monitor
  const range=COLS*(0.15+0.085*(cannonOpts.power+q.pw));
  let s=Math.sqrt(range*CANNON_G/CANNON_ASPECT);
  // ...and the top of the arc always stays on screen, so air bursts can be seen on short screens
  const room=Math.max(4, G.my-1), vy0=Math.sin(a)*s;
  if(vy0*vy0/(2*CANNON_G)>room) s*=Math.sqrt(2*CANNON_G*room)/vy0;
  cannonShots.push({ x:G.mx, y:G.my, vx:Math.cos(a)*s*CANNON_ASPECT*G.dir, vy:-Math.sin(a)*s, ammo:cannonOpts.ammo, age:0, bounces:0 });
  // muzzle flash + smoke
  for(let i=0;i<9;i++){
    const flashy=i<4;
    cannonFx.push({ x:G.mx, y:G.my, vx:(Math.random()-0.5)*1.4+G.dir*0.5, vy:-Math.random()*0.7, g:flashy?0.05:-0.02, drag:0.85,
      life:flashy?3+((Math.random()*3)|0):6+((Math.random()*6)|0), ch:flashy?'*':cannonRand(['o','.',"'"]), col:flashy?'#ffb030':'#8a8f99' });
  }
}

function cannonStep(){
  if(cityGridArr.length!==ROWS) return;
  const size=ROWS+'x'+COLS;                               // a resize rebuilds the city, so everything left lying around no longer fits
  if(size!==cannonSize){ cannonReset(); cannonSize=size; }
  cannonTick++;
  for(let i=cannonQueue.length-1;i>=0;i--){ if(--cannonQueue[i].delay<0){ cannonLaunch(cannonQueue[i]); cannonQueue.splice(i,1); } }

  // shots in flight: they pass in front of the buildings and only ever land on the street
  for(let i=cannonShots.length-1;i>=0;i--){
    const s=cannonShots[i], A=CANNON_AMMO[s.ammo]; s.age++;
    if(A.trail) A.trail(s);
    const px=s.x, py=s.y;
    s.x+=s.vx; s.y+=s.vy; s.vy+=CANNON_G;
    const r=Math.round(s.y), c=Math.round(s.x);
    if(A.air && s.vy>=0 && s.age>3){ A.burst(s, r, c); cannonShots.splice(i,1); continue; }
    if(c<-3||c>COLS+3){ cannonShots.splice(i,1); continue; }
    if(r<streetRow) continue;
    if(A.bounce && s.bounces<A.bounce && Math.abs(s.vy)>=0.5){
      s.x=px; s.y=py; s.vy=-Math.abs(s.vy)*0.45; s.vx*=0.7; s.bounces++;
      continue;
    }
    A.land(s, Math.max(1,Math.min(COLS-2,Math.round(px))));
    cannonShots.splice(i,1);
  }

  // particles; ones with `settle` come to rest as residue instead of fading out
  for(let i=cannonFx.length-1;i>=0;i--){
    const f=cannonFx[i];
    f.vx*=f.drag; f.vy=f.vy*f.drag+f.g; f.x+=f.vx; f.y+=f.vy;
    if(f.talkLines){ if(f.talkT>0) f.talkT--; else if(Math.random()<0.05){ f.talkT=8; f.text=cannonRand(f.talkLines); } }
    if(f.settle){
      if(f.x<-0.5 || f.x>COLS-0.5){ cannonFx.splice(i,1); continue; }
      const r=Math.round(f.y), c=Math.round(f.x);
      // bouncy things (marbles, orbeez) bounce a few times, then roll along the pavement until they stop
      if(r>=streetRow && f.bounce){
        if((f.bounces||0)<f.bounce && Math.abs(f.vy)>0.3){ f.y=streetRow-0.6; f.vy=-Math.abs(f.vy)*0.55; f.vx*=0.85; f.bounces=(f.bounces||0)+1; continue; }
        if(Math.abs(f.vx)>0.06){ f.y=streetRow; f.vy=0; f.g=0; f.vx*=(f.friction||0.96); continue; }
      }
      // 'any' settlers can also catch on any rooftop, ledge, window or wall they drift in front of
      const onBuilding = f.settle==='any' && r>=0 && r<streetRow && cityGridArr[r] && cityGridArr[r][c]!==" " && Math.random()<0.07;
      if(r>=streetRow || onBuilding){
        const rr=Math.min(r,streetRow), art=f.art||f.ch;
        if(f.onLand){ f.onLand(Math.max(1,Math.min(COLS-2,c)), rr); cannonFx.splice(i,1); continue; }
        for(let j=0;j<art.length;j++){
          const ch = f.kind==='glitter' ? cannonRand(['.','.','.',',',"'",'*']) : art[j];
          cannonStain(rr, c+j, ch, f.col, f.kind, f.twinkle||f.glint);   // glint: only sparkles once it's at rest
        }
        cannonFx.splice(i,1);
      }
      continue;
    }
    if(--f.life<=0 || f.y>ROWS || f.y<-3 || f.x<-4 || f.x>COLS+2) cannonFx.splice(i,1);
  }
  if(cannonFx.length>CANNON_FX_MAX) cannonFx.splice(0, cannonFx.length-CANNON_FX_MAX);

  // things that stay in the city: run their scripts and behaviour
  for(let i=cannonObjs.length-1;i>=0;i--){
    const o=cannonObjs[i]; o.t++;
    if(o.say && o.sayI<o.say.length && --o.sayT<=0){ o.sayI++; if(o.sayI<o.say.length) o.sayT=o.say[o.sayI][1]; }
    if(o.quipT && --o.quipT<=0) o.quip=null;
    let keep = o.step ? o.step(o)!==false : true;
    if(o.temp && !o.step && o.sayI>=o.say.length) keep=false;
    if(!keep) cannonObjs.splice(i,1);
  }

  // bees, wasps and gulls: wander around a drifting home point, then leave when they've had enough
  for(let i=cannonCritters.length-1;i>=0;i--){
    const b=cannonCritters[i], K=CANNON_CRITTERS[b.kind];
    if(b.perched){                                        // a gull sitting on a roof, decorating the wall below
      if(Math.random()<0.004){
        b.streak=Math.min(6,(b.streak||0)+1);
        for(let k=0;k<b.streak;k++){ const r=b.roofRow+k; if(r<streetRow) cannonStain(r, b.x, Math.random()<0.6?':':'|', '#e8e8e8', 'droppings'); }
      }
      if(b.talkT>0) b.talkT--;
      else if(Math.random()<K.talk*0.5){ b.talkT=10; b.text=cannonRand(K.lines); }
      continue;
    }
    if(b.landing){                                        // gliding in to its rooftop
      const dx=b.landing.x-b.x, dy=b.landing.y-b.y, d=Math.hypot(dx,dy);
      if(d<1){ b.x=b.landing.x; b.y=b.landing.y; b.roofRow=b.landing.y+1; b.perched=true; b.landing=null; }
      else { b.x+=dx/d*Math.min(d,1.6); b.y+=dy/d*Math.min(d,0.8); }
      continue;
    }
    if(b.kind==='gull' && b.life<=0){                     // tired of flying: find a rooftop instead of leaving
      for(let tries=0; tries<12 && !b.landing; tries++){
        const c=3+((Math.random()*(COLS-6))|0), roof=cannonRoof(c);
        if(roof>=2 && streetRow-roof>=4) b.landing={ x:c, y:roof-1 };
      }
      if(b.landing) continue;
    }
    if(b.life-- > 0){
      if(b.slot){ b.hx=b.slot.o.x+b.slot.dx; b.hy=b.slot.o.y+b.slot.dy; }   // holding position in formation
      else if(!b.hive){                                  // hive dwellers stay put; everyone else drifts about
        b.hx=Math.max(5,Math.min(COLS-5, b.hx+(Math.random()-0.5)*1.5));
        b.hy=Math.max(2,Math.min(Math.max(3,(streetRow-3)*K.sky), b.hy+(Math.random()-0.5)*0.5));
      }
      if(K.damp){ b.vx*=K.damp; b.vy*=K.damp; }
      b.vx+= (Math.random()-0.5)*K.jit*CANNON_ASPECT + (b.hx-b.x)*K.hom;
      b.vy+= (Math.random()-0.5)*K.jit*0.5 + (b.hy-b.y)*K.hom;
      const mx=K.sp*CANNON_ASPECT, my=K.sp*0.5;
      b.vx=Math.max(-mx,Math.min(mx,b.vx)); b.vy=Math.max(-my,Math.min(my,b.vy));
      b.x+=b.vx; b.y+=b.vy;
      if(b.y<0){ b.y=0; b.vy=Math.abs(b.vy); }
      if(b.y>streetRow-1){ b.y=streetRow-1; b.vy=-Math.abs(b.vy); }
      if(b.talkT>0) b.talkT--;
      else if(Math.random()<K.talk){ b.talkT=10; b.text=cannonRand(K.lines); }
    } else {
      b.talkT=0; b.vy=-0.6; b.x+=b.vx; b.y+=b.vy;
      if(b.y<-1 || b.x<-2 || b.x>COLS+2) cannonCritters.splice(i,1);
    }
  }

  if(cannonTan && ++cannonTan.t>=cannonTan.life) cannonTan=null;
  for(let i=cannonFlickers.length-1;i>=0;i--) if(--cannonFlickers[i].t<=0) cannonFlickers.splice(i,1);

  // snails: inch along whatever they're on, turning back at the edge of a wall, leaving a silvery trail
  for(const s of cannonSnails){
    const nx=s.x+s.dir*s.spd, ahead=Math.round(nx+s.dir);
    const onWall=s.r<streetRow;
    const blocked = ahead<1 || ahead>COLS-2 || (onWall && (!cityGridArr[s.r] || cityGridArr[s.r][ahead]===" "));
    if(blocked){ s.dir=-s.dir; continue; }
    s.x=nx;
    const c=Math.round(s.x);
    if(c!==s.lastC){ cannonStain(s.r, s.lastC, '.', '#7a8a98', 'slime'); s.lastC=c; }
  }
}

function cannonPut(grid,mg,r,c,ch,col){ if(r<0||r>=ROWS||c<0||c>=COLS) return; setCh(grid,r,c,ch); setMode(mg,r,c,col); }
function cannonDraw(grid,mg){
  if(!streetRow) return;
  const G=cannonGeom();
  // windows first: rattling where a piano / cannonball landed, durian blackout, Blobby's flashing
  for(const f of cannonFlickers) cannonWindows(grid,mg,f.l,f.r,()=>{ const q=Math.random(); return q<0.4?'#22262e':q<0.6?'#ffffff':null; });
  for(const o of cannonObjs){ if(!o.windows) continue; const w=o.windows(o); if(w) cannonWindows(grid,mg,w.l,w.r,w.col); }
  // fake tan: spreads out from where it burst, then fades a few buildings at a time
  if(cannonTan){
    const T=cannonTan, R=T.t*3, left=T.life-T.t;
    for(let r=0;r<streetRow;r++){ const row=grid[r], mrow=mg[r]; if(!row||!mrow) continue;
      for(let c=Math.max(0,T.x-R); c<=Math.min(COLS-1,T.x+R); c++){
        if(row[c]===" " || mrow[c]!=='city') continue;
        if(left<120 && ((r*131+c*71)%120)>left) continue;
        mrow[c]=((r*7+c)%5===0)?'#ffb060':'#ff8c1a';
      }
    }
  }
  // residue, under everything else
  for(const s of cannonStains.values()){
    if(s.twinkle){                                        // glitter catches the light now and then
      const sparkle=Math.random();
      if(sparkle<0.04) cannonPut(grid,mg,s.r,s.c,'*','#ffffff');
      else cannonPut(grid,mg,s.r,s.c,s.ch, sparkle<0.12 ? '#ffffff' : s.col);
    } else if(s.kind==='orbeez'){                         // water beads swell as they sit there
      const age=cannonTick-s.born;
      cannonPut(grid,mg,s.r,s.c, age<80 ? '.' : age<220 ? 'o' : 'O', s.col);
    } else if(s.kind==='cement'){                         // dark and wet, then it sets pale
      const age=cannonTick-s.born;
      cannonPut(grid,mg,s.r,s.c,s.ch, age<50 ? '#6b6f77' : age<70 ? '#9a9a98' : '#c4c0b6');
    } else cannonPut(grid,mg,s.r,s.c,s.ch,s.col);
  }
  // carriage and wheels
  const carriage=[" /###\\ ","(O)=(O)"];
  for(let i=0;i<carriage.length;i++) for(let j=0;j<CANNON_W;j++){
    const ch=carriage[i][j]; if(ch===" ") continue;
    cannonPut(grid,mg,streetRow-2+i,G.x0+j,ch, (ch==='O'||ch==='('||ch===')')?'#a0703a':'#8a5a2b');
  }
  // barrel, drawn along the current aim
  const bch = cannonOpts.angle<25 ? '=' : cannonOpts.angle<65 ? (G.dir>0?'/':'\\') : '|';
  cannonPut(grid,mg,G.py,G.px,'@','#e0b050');
  for(let k=1;k<=4;k++) cannonPut(grid,mg,Math.round(G.py-G.sa*k),Math.round(G.px+G.ca*k),bch,'#d4a24a');
  // things left in the city, and what they have to say about it
  const bubbles=[];
  for(const o of cannonObjs){
    const art=typeof o.art==='function' ? o.art(o) : o.art;
    const h=art.length, w=art.reduce((m,l)=>Math.max(m,l.length),0);
    const left=Math.round(o.x)-Math.floor(w/2), top=Math.round(o.y)-h+1;
    for(let i=0;i<h;i++) for(let j=0;j<art[i].length;j++){
      const ch=art[i][j]; if(ch!==" ") cannonPut(grid,mg,top+i,left+j,ch,o.col(ch,i,o,j));
    }
    const text=o.quip || (o.say && o.sayI<o.say.length ? o.say[o.sayI][0] : null);
    if(text) bubbles.push([Math.round(o.x), top, text]);
  }
  for(const b of cannonCritters){
    const K=CANNON_CRITTERS[b.kind], f=b.perched ? 0 : ((cannonTick+b.seed)>>1)&1;   // perched gulls stop flapping
    cannonPut(grid,mg,Math.round(b.y),Math.round(b.x),K.frames[f],K.cols[f]);
    if(b.talkT>0) bubbles.push([Math.round(b.x), Math.round(b.y), b.text]);
  }
  for(const s of cannonSnails){
    const c=Math.round(s.x);
    cannonPut(grid,mg,s.r,c-s.dir,'_','#a8b098');
    cannonPut(grid,mg,s.r,c,'@','#c08850');
  }
  // mannequin hands: each points (give or take) at you, i.e. at the mouse pointer, or out at the viewer
  for(const h of cannonHands){
    const t=cannonPointer || { r:ROWS+20, c:cx };
    const a=Math.atan2(t.r-h.r, (t.c-h.c)/CANNON_ASPECT)+h.jit;
    const oct=((Math.round(a/(Math.PI/4))%8)+8)%8;
    const F=[['>',0,1],['\\',1,1],['|',1,0],['/',1,-1],['<',0,-1],['\\',-1,-1],['|',-1,0],['/',-1,1]][oct];
    cannonPut(grid,mg,h.r,h.c,'m','#f0d0b0');
    cannonPut(grid,mg,h.r+F[1],h.c+F[2],F[0],'#f0d0b0');
  }
  for(const s of cannonShots){
    const A=CANNON_AMMO[s.ammo], left=Math.round(s.x)-Math.floor(A.fly.length/2);
    for(let j=0;j<A.fly.length;j++) if(A.fly[j]!==" ") cannonPut(grid,mg,Math.round(s.y),left+j,A.fly[j],A.col);
  }
  for(const f of cannonFx){
    const r=Math.round(f.y), c=Math.round(f.x);
    if(f.twinkle){                                        // airborne glitter: flicker shape and colour
      if(Math.random()<0.15) continue;
      cannonPut(grid,mg,r,c, Math.random()<0.3?cannonRand(['*','+','.',"'"]):f.ch, Math.random()<0.25?'#ffffff':f.col);
    } else if(f.art){ for(let j=0;j<f.art.length;j++) cannonPut(grid,mg,r,c+j,f.art[j],f.col); }
    else cannonPut(grid,mg,r,c,f.ch,f.col);
    if(f.talkLines && f.talkT>0) bubbles.push([c, r, f.text]);   // e.g. dummies laughing on the way down
  }
  for(const b of bubbles) mtDrawBubble(grid,mg,b[0],b[1],b[2]);   // speech on top of everything
}

// ---- structural collapse: unsupported building chunks fall / crumble ----
// Gravity-settles each column of the *base* city so buildings that had their
// lower floors destroyed topple down instead of floating. Mutates cityGridArr.
// `rate` (0..1) controls how much settles per call (partial = a crumbling animation).
function collapseCity(rate){
  if(cityGridArr.length!==ROWS) return;
  const R = rate===undefined ? 1 : rate;
  for(let c=0;c<COLS;c++){
    // gather the solid building chars in this column (above the street), top→bottom
    const solids=[];
    for(let r=0;r<streetRow;r++){ const ch=cityGridArr[r] && cityGridArr[r][c]; if(ch && ch!==" ") solids.push(ch); }
    if(!solids.length) continue;
    // count the gaps below the topmost solid (holes blown in the structure)
    let firstSolid=-1, holes=0;
    for(let r=0;r<streetRow;r++){ const ch=cityGridArr[r] && cityGridArr[r][c];
      if(ch && ch!==" "){ if(firstSolid<0) firstSolid=r; }
      else if(firstSolid>=0 && r<streetRow) holes++;
    }
    if(holes===0) continue;                 // fully supported — nothing to do
    // only settle a fraction this frame (crumbling), and only if it's actually top-heavy
    if(Math.random() > R*0.6) continue;
    // rebuild the column: drop all solids to rest just above the street, leaving sky above
    const n=solids.length;
    for(let r=0;r<streetRow;r++){
      const ch = (r >= streetRow-n) ? solids[r-(streetRow-n)] : " ";
      if(cityGridArr[r]){ let ln=cityGridArr[r].split(""); ln[c]=ch; cityGridArr[r]=ln.join(""); }
    }
    // toppling debris: sometimes a chunk falls sideways into the neighbouring gap
    if(Math.random()<0.15){ const nc=c+(Math.random()<0.5?-1:1); if(nc>=0&&nc<COLS && cityGridArr[streetRow-1] && cityGridArr[streetRow-1][nc]===" "){ let ln=cityGridArr[streetRow-1].split(""); ln[nc]="#"; cityGridArr[streetRow-1]=ln.join(""); } }
  }
}

// ---- render city with damage radius dmg (columns from center flattened) ----
function renderCity(bombRow,dmg){
  // rebuild-safe: ensure city grid matches current ROWS/COLS
  if(cityGridArr.length!==ROWS || (cityGridArr[0]||"").length!==COLS){ cityGridArr=buildCity(); }
  const grid=cityGridArr.slice();        // copy row refs (strings immutable)
  if(dmg>0){
    for(let r=0;r<ROWS-1;r++){
      let line=(grid[r]||" ".repeat(COLS)).split("");
      for(let c=cx-dmg;c<=cx+dmg;c++){
        if(c<0||c>=COLS)continue;
        if(r<streetRow) line[c]=" ";                                  // buildings obliterated
        else if(r<=streetRow+1) line[c]=(Math.random()<0.5?".":"_");  // street cratered to rubble
        // deeper than street+1: leave subway/pipes/sewer partly intact for effect
        else if(Math.random()<0.35) line[c]=(Math.random()<0.5?"\u00b7":".");
      }
      grid[r]=line.join("");
    }
  }
  if(bombRow!==null)placeCentered(grid,bomb,bombRow);
  return grid;
}

// ---- proper mushroom cloud ----
function mushroom(t,waveR){
  const grid=blankGrid(ROWS), ground=ROWS-1;
  const cc=["#","%","@","&","O","*"];
  // reserve top rows for the cap so the whole mushroom always fits on screen
  const capReserve=Math.max(4,Math.floor(ROWS*0.42));
  const maxRise=ROWS-1-capReserve;                 // stem can't push cap off-screen
  const rise=Math.min(t,maxRise), stemTop=Math.max(capReserve,ground-rise);
  const stemHalf=Math.max(2,Math.floor(COLS*0.05));
  for(let r=ground-1;r>=stemTop+2;r--){
    const j2=Math.floor(Math.sin(r*0.6+t*0.3)*1.5);
    for(let j=-stemHalf;j<=stemHalf;j++){if(Math.abs(j)===stemHalf&&Math.random()<0.4)continue;setCh(grid,r,cx+j+j2,"|");}
  }
  const capBottom=stemTop+2;
  for(let r=capBottom;r<capBottom+2;r++){
    const w=stemHalf+(r-capBottom+1)*Math.floor(COLS*0.04);
    for(let j=-w;j<=w;j++)if(Math.random()>0.2)setCh(grid,r,cx+j,cc[(Math.random()*cc.length)|0]);
  }
  const capH=Math.min(stemTop, Math.max(3,Math.floor(rise*0.5))), capMaxW=Math.floor(COLS*0.46);
  for(let i=0;i<capH;i++){
    const r=stemTop-i; if(r<0)break;
    const frac=i/capH;
    let w=Math.floor(Math.sin((frac*0.85+0.15)*Math.PI)*capMaxW);
    if(i===0)w=Math.floor(capMaxW*0.35);
    for(let j=-w;j<=w;j++){
      if(Math.abs(j)>w-2&&Math.random()<0.5)continue;
      if(Math.random()<0.12)continue;
      setCh(grid,r,cx+j,cc[(Math.random()*cc.length)|0]);
    }
  }
  for(let c=0;c<COLS;c++)grid[ground]=grid[ground].substring(0,c)+(Math.random()<0.4?[".",",","_","~"][(Math.random()*4)|0]:"^")+grid[ground].substring(c+1);
  if(waveR!==undefined){setCh(grid,ground,cx+waveR,")");setCh(grid,ground,cx+waveR+1,">");setCh(grid,ground,cx-waveR,"(");setCh(grid,ground,cx-waveR-1,"<");}
  for(let k=0;k<COLS*0.25;k++){const c=(Math.random()*COLS)|0,r=ground-1-((Math.random()*3)|0);setCh(grid,r,c,["'",".","*"][(Math.random()*3)|0]);}
  return grid;
}

let phase,bombRow,mt,groundRow,dmg,introT,timer=null;
// the method picker's switch: 'city' (launch a destruction method) or 'cannon' (aim and fire the cannon)
let pickerMode='city';
try{ if(localStorage.getItem('pickerMode')==='cannon') pickerMode='cannon'; }catch(e){}
let waveX=0, attackMode='nuke', ft=0, waveStarted=false;   // attackMode: nuke/tsunami/asteroid
const maxDmg=()=>Math.floor(COLS/2)+2;

// ---- lazy method loading: each destruction method lives in its own file under
// js/methods/, fetched only the first time it's actually launched. ----
let WantedSystem = { render(){}, step(){}, reset(){}, getWantedLevel(){return 0;}, setWantedLevel(){}, clearWanted(){} };
const methodDefs = {};
const phaseHandlers = {};
const loadedMethodFiles = new Set();
const METHOD_FILES = {
  0: 'nuke.js',
  1: 'tsunami.js',
  2: 'asteroid.js',
  3: 'godzilla.js',
  4: 'napalm.js',
  5: 'sun.js',
  6: 'alien.js',
  7: 'zombie.js',
  8: 'locust.js',
  9: 'tornado.js',
  10: 'earthquake.js',
  11: 'volcano.js',
  12: 'riots.js',
  13: 'aircrash.js',
  14: 'toxicwaste.js',
  15: 'isscrash.js',
  16: 'sharknado.js',
  17: 'sauron.js',
  18: 'freeze.js',
  19: 'thanos.js',
  20: 'inception.js',
  21: 'dragons.js',
  22: 'aitakeover.js',
  23: 'bttf.js',
  24: 'manofsteel.js',
  25: 'jurassicpark.js',
  26: 'satan.js',
  27: 'titanic.js',
  28: 'nautiloid.js',
  29: 'emp.js',
  30: 'war.js',
  31: 'jumanji.js',
  32: 'ghostbusters.js',
  33: 'frozen.js',
  34: 'landslide.js',
  35: 'avp.js',
  36: 'mortalengines.js',
  37: 'simpsons.js',
  38: 'emuwar.js',
  39: 'neiltheseal.js',
  40: 'koolaid.js',
  41: 'graygoo.js',
  42: 'mineturtle.js',
  43: 'triffids.js',
  44: 'littletikes.js',
  45: 'ioncannon.js',
  46: 'deathstar.js',
  47: 'lgbtagenda.js',
  48: 'joker.js',
  49: 'suicidesquad.js',
  50: 'monkeys.js',
  51: 'suicidesquad2.js',
  52: 'gta.js',
  53: 'simcity.js',
  54: 'duke.js',
  55: 'dolly.js',
  56: 'timcurry.js',
  57: 'wicked.js',
  58: 'ltt.js',
  59: 'melontusk.js',
  60: 'fart.js',
  61: 'rubber.js',
  62: 'tomatoes.js',
  63: 'cocainebear.js',
  64: 'catsanddogs.js',
  65: 'lube.js',
  66: 'doctorwho.js',
  67: 'sportsdirect.js',
  68: 'ricks.js',
  69: 'minecraft.js',
  70: 'elephantstoothpaste.js',
  71: 'idiocracy.js',
  72: 'blobby.js',
  73: 'dumpsterfire.js',
  74: 'barney.js',
  75: 'blobbyvsbarney.js',
  76: 'matilda.js',
  77: 'elmo.js',
  78: 'pingu.js',
  79: 'cheese.js',
  80: 'oops.js',
  81: 'pacman.js',
  82: 'goatsim.js',
  83: 'thx.js',
  84: 'lego.js',
  85: 'thomas.js',
  86: 'tankengine.js',
  87: 'teletubbies.js',
  88: 'trashpanda.js',
  89: 'doomcrossing.js',
  90: 'nokia.js',
  91: 'disney.js',
  92: 'nature.js',
  93: 'teamamerica.js',
  94: 'brianblessed.js',
  95: 'redbull.js',
  96: 'doommusic.js',
  97: 'bigbird.js',
  98: 'grimace.js',
  99: 'jingleimpact.js',
  100: 'snowman.js',
  101: 'polarexpress.js',
  102: 'spirited.js',
  103: 'colalorry.js',
  104: 'grinch.js',
  105: 'nyeball.js',
  106: 'cracker.js',
  107: 'advent.js',
  108: 'snowinvasion.js',
  109: 'jack.js',
  110: 'violentnight.js'
};
function registerMethod(id, def){
  methodDefs[id] = def;
  for(const pname of def.phaseNames) phaseHandlers[pname] = def.loopFn;
}
const JS_ASSET_VERSION = <?= (int)$JS_ASSET_VERSION ?>;
function loadMethodScript(file, cb){
  if(loadedMethodFiles.has(file)){ cb(); return; }
  const s = document.createElement('script');
  s.src = 'js/methods/' + file + '?v=' + JS_ASSET_VERSION;
  s.onload = () => { loadedMethodFiles.add(file); cb(); };
  // a missing/failed method file would otherwise leave onload never firing and the
  // page hung forever mid-launch (picker hidden, nothing rendering, no error shown) —
  // recover back to the picker instead of freezing silently
  s.onerror = () => { console.error('sudo.me.uk: failed to load method script', file); s.remove(); reset(); };
  document.head.appendChild(s);
}

// ---- helpers shared by more than one method (kept in core so no method file
// needs another method's file loaded just to call one of these) ----
// the city's buildings as [left, right] column spans. Read from their walls at street level: a
// building's ground floor has a '|' wall at each edge and never one inside (dark windows leave gaps in
// it, so gaps can't be used), so pairing up the walls finds whole buildings. One cut off by the right
// edge of the screen runs to the edge.
function cityBuildingSpans(){
  const base=cityGridArr[streetRow-1]||"", out=[];
  for(let c=0;c<COLS;c++){
    if(base[c]!=="|") continue;
    let e=c+1; while(e<COLS && base[e]!=="|") e++;
    out.push([c, Math.min(e,COLS-1)]); c=e;
  }
  return out;
}
function titanicDemolish(bx){
  if(cityGridArr.length!==ROWS) return;
  const bxi=Math.round(bx);
  for(let r=0;r<streetRow;r++){ if(!cityGridArr[r]) continue; let ln=cityGridArr[r].split("");
    // ahead of the bow: crumple a few columns on impact
    for(let c=bxi;c<Math.min(COLS,bxi+4);c++){ if(ln[c]!==" " && Math.random()<0.7) ln[c]=" "; }
    // under & behind the ship: flattened for good
    for(let c=0;c<bxi;c++){ if(ln[c]!==" " && Math.random()<0.6) ln[c]=" "; }
    cityGridArr[r]=ln.join(""); }
  // debris / wake of rubble behind the ship
  if(cityGridArr[streetRow]){ let g=cityGridArr[streetRow].split(""); for(let c=0;c<bxi;c++){ if(Math.random()<0.3) g[c]=[".",",","_","#"][(Math.random()*4)|0]; } cityGridArr[streetRow]=g.join(""); }
}
function mtDrawBubble(grid, mg, c0, r0, text){
  const bubble="( "+text+" )";
  const br=r0-2;
  if(br<0) return;
  const bc=c0-Math.floor(bubble.length/2);
  for(let j=0;j<bubble.length;j++){ const c=bc+j; if(c>=0&&c<COLS){ setCh(grid,br,c,bubble[j]); setMode(mg,br,c,'speech'); } }
  const tr=r0-1;
  if(tr>=0&&c0>=0&&c0<COLS){ setCh(grid,tr,c0,"v"); setMode(mg,tr,c0,'speech'); }
}
function ionDemolish(tx, r){
  if(cityGridArr.length!==ROWS) return;
  for(let row=0; row<streetRow; row++){ if(!cityGridArr[row]) continue; let ln=cityGridArr[row].split("");
    for(let c=tx-r;c<=tx+r;c++){ if(c<0||c>=COLS)continue; if(ln[c]!==" " && Math.random()<0.55) ln[c]=" "; }
    cityGridArr[row]=ln.join(""); }
  if(cityGridArr[streetRow]){ let g=cityGridArr[streetRow].split("");
    for(let c=tx-r;c<=tx+r;c++){ if(c>=0&&c<COLS&&Math.random()<0.5) g[c]=["#","%","."][(Math.random()*3)|0]; }
    cityGridArr[streetRow]=g.join(""); }
}
const tankSprite=["  __   ","_|##|__=","(O)(O)(O"];   // turret + hull + barrel + treads
const heliRotorFrames=["-+-","\\+/"];
const rubberPersonSprite=[" o ","/|\\","/ \\"];

function reset(){
  clearTimeout(timer); clearInterval(cycleTimer); resize();
  try{ history.replaceState(null,'',location.pathname); }catch(e){}
  cityGridArr=buildCity(); spawnPlanes(); spawnRain(); spawnTrain(); cannonReset();
  WantedSystem.reset();
  setTimeout(syncCannonPanel, 0);                         // re-enable FIRE once phase is back to intro
  bombRow=0; mt=0; dmg=0; phase='intro'; introT=ROWS; groundRow=6;
  waveX=0; attackMode='nuke'; waveStarted=false;
  Object.values(methodDefs).forEach(d => { if(d.resetFn) d.resetFn(); });
  wantedBox.style.display='none';   // wanted HUD only shows for the GTA method
  scene.className=''; stage.className='';
  scene.style.textShadow="none";
  cmd.textContent="sudo rm -rf /*"; cmd.className="";
  methodBox.style.display="";
  sub.textContent="INCOMING..."; sub.style.color="#ff0"; sub.className="blink";
  flash.style.transition="opacity 0.05s"; flash.style.opacity=0;
  document.body.style.background="#05060d";
  startCycle();
  loop();
}


// the command line flashes RED (nuke) -> BLUE (tidal wave) -> WHITE (asteroid)
let cycleTimer=null, cmdColor=0;   // 0=red,1=blue,2=white
function paintCmd2(){
  cmd.classList.remove('flametext');   // default: solid colour unless Sun
  if(cmdColor===1){ cmd.style.color="#22aaff"; cmd.style.textShadow="0 0 18px #22aaff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — UNLEASH THE TIDAL WAVE"; sub.style.color="#22aaff"; sub.style.textShadow="0 0 8px #22aaff"; } }
  else if(cmdColor===2){ cmd.style.color="#ffffff"; cmd.style.textShadow="0 0 22px #ffffff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CALL DOWN THE ASTEROID"; sub.style.color="#ffffff"; sub.style.textShadow="0 0 8px #ffffff"; } }
  else if(cmdColor===3){ cmd.style.color="#8a5a2b"; cmd.style.textShadow="0 0 18px #b5732f";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SUMMON GODZILLA"; sub.style.color="#a86a30"; sub.style.textShadow="0 0 8px #7a4a1a"; } }
  else if(cmdColor===4){ cmd.style.color="#ff8c1a"; cmd.style.textShadow="0 0 20px #ff6a00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RAIN DOWN NAPALM"; sub.style.color="#ff8c1a"; sub.style.textShadow="0 0 8px #ff6a00"; } }
  else if(cmdColor===5){ cmd.style.color=""; cmd.style.textShadow=""; cmd.classList.add('flametext');
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BRING THE HEAT DEATH"; sub.style.color="#ffb000"; sub.style.textShadow="0 0 8px #ff5a00"; } }
  else if(cmdColor===6){ cmd.style.color="#39ff14"; cmd.style.textShadow="0 0 20px #39ff14";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — TRIGGER ALIEN INVASION"; sub.style.color="#39ff14"; sub.style.textShadow="0 0 8px #39ff14"; } }
  else if(cmdColor===7){ cmd.style.color="#7a8c2a"; cmd.style.textShadow="0 0 18px #4a5a14";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RELEASE THE HORDE"; sub.style.color="#9caf3a"; sub.style.textShadow="0 0 8px #4a5a14"; } }
  else if(cmdColor===8){ cmd.style.color="#c99a3a"; cmd.style.textShadow="0 0 18px #8a6a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SUMMON THE SWARM"; sub.style.color="#d9b45a"; sub.style.textShadow="0 0 8px #8a6a1a"; } }
  else if(cmdColor===9){ cmd.style.color="#b8c0cc"; cmd.style.textShadow="0 0 18px #7a8694";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SPIN UP THE TORNADO"; sub.style.color="#cdd6e0"; sub.style.textShadow="0 0 8px #7a8694"; } }
  else if(cmdColor===10){ cmd.style.color="#a9743a"; cmd.style.textShadow="0 0 18px #6a3a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RUPTURE THE EARTH"; sub.style.color="#c68a4a"; sub.style.textShadow="0 0 8px #6a3a10"; } }
  else if(cmdColor===11){ cmd.style.color="#ff5a1a"; cmd.style.textShadow="0 0 20px #ff2a00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ERUPT THE VOLCANO"; sub.style.color="#ff7a2a"; sub.style.textShadow="0 0 8px #ff2a00"; } }
  else if(cmdColor===12){ cmd.style.color="#ff9a3a"; cmd.style.textShadow="0 0 18px #b04010";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — INCITE THE RIOTS"; sub.style.color="#ffb05a"; sub.style.textShadow="0 0 8px #b04010"; } }
  else if(cmdColor===13){ cmd.style.color="#e0e6ee"; cmd.style.textShadow="0 0 18px #99a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CRASH THE AIRLINER"; sub.style.color="#e0e6ee"; sub.style.textShadow="0 0 8px #99a"; } }
  else if(cmdColor===14){ cmd.style.color="#7fff4a"; cmd.style.textShadow="0 0 18px #2a8a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SPILL THE TOXIC WASTE"; sub.style.color="#9dff6a"; sub.style.textShadow="0 0 8px #2a8a10"; } }
  else if(cmdColor===15){ cmd.style.color="#8ad0ff"; cmd.style.textShadow="0 0 18px #2a6a9a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DEORBIT THE ISS"; sub.style.color="#aae0ff"; sub.style.textShadow="0 0 8px #2a6a9a"; } }
  else if(cmdColor===16){ cmd.style.color="#3ad0c0"; cmd.style.textShadow="0 0 18px #1a7a6a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — UNLEASH THE SHARKNADO"; sub.style.color="#5ae0d0"; sub.style.textShadow="0 0 8px #1a7a6a"; } }
  else if(cmdColor===17){ cmd.style.color="#ff3a1a"; cmd.style.textShadow="0 0 20px #b01000";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RAISE THE EYE OF SAURON"; sub.style.color="#ff6a3a"; sub.style.textShadow="0 0 8px #b01000"; } }
  else if(cmdColor===18){ cmd.style.color="#bfe6ff"; cmd.style.textShadow="0 0 20px #6ab0e0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BOARD THE SNOWPIERCER"; sub.style.color="#dff2ff"; sub.style.textShadow="0 0 8px #6ab0e0"; } }
  else if(cmdColor===19){ cmd.style.color="#b060e0"; cmd.style.textShadow="0 0 20px #6a20a0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SNAP YOUR FINGERS"; sub.style.color="#d090ff"; sub.style.textShadow="0 0 8px #6a20a0"; } }
  else if(cmdColor===20){ cmd.style.color="#8a7ad0"; cmd.style.textShadow="0 0 20px #4a3a8a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FOLD THE CITY (INCEPTION)"; sub.style.color="#aa9aee"; sub.style.textShadow="0 0 8px #4a3a8a"; } }
  else if(cmdColor===21){ cmd.style.color="#ff9020"; cmd.style.textShadow="0 0 20px #c04000";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RELEASE THE DRAGONS"; sub.style.color="#ffb050"; sub.style.textShadow="0 0 8px #c04000"; } }
  else if(cmdColor===22){ cmd.style.color="#00ff66"; cmd.style.textShadow="0 0 20px #00aa44";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LET THE AI TAKE OVER"; sub.style.color="#33ff88"; sub.style.textShadow="0 0 8px #00aa44"; } }
  else if(cmdColor===23){ cmd.style.color="#40d0ff"; cmd.style.textShadow="0 0 20px #a040ff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — HIT 88 MPH"; sub.style.color="#80e0ff"; sub.style.textShadow="0 0 8px #a040ff"; } }
  else if(cmdColor===24){ cmd.style.color="#4a6aff"; cmd.style.textShadow="0 0 20px #c02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — START THE WORLD ENGINE"; sub.style.color="#7a9aff"; sub.style.textShadow="0 0 8px #c02020"; } }
  else if(cmdColor===25){ cmd.style.color="#8ac030"; cmd.style.textShadow="0 0 20px #3a6a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — UNLEASH THE DINOSAURS"; sub.style.color="#aae050"; sub.style.textShadow="0 0 8px #3a6a10"; } }
  else if(cmdColor===26){ cmd.style.color="#c81810"; cmd.style.textShadow="0 0 22px #ff2000";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — OPEN THE GATES OF HELL"; sub.style.color="#ff4020"; sub.style.textShadow="0 0 8px #800000"; } }
  else if(cmdColor===27){ cmd.style.color="#5aa0d0"; cmd.style.textShadow="0 0 20px #103a5a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FULL STEAM AHEAD"; sub.style.color="#8ac0e0"; sub.style.textShadow="0 0 8px #103a5a"; } }
  else if(cmdColor===28){ cmd.style.color="#9a5ad0"; cmd.style.textShadow="0 0 20px #2a8a7a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CRASH THE NAUTILOID"; sub.style.color="#c090ff"; sub.style.textShadow="0 0 8px #2a8a7a"; } }
  else if(cmdColor===29){ cmd.style.color="#a0f0ff"; cmd.style.textShadow="0 0 20px #2080c0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DETONATE THE EMP"; sub.style.color="#d0faff"; sub.style.textShadow="0 0 8px #2080c0"; } }
  else if(cmdColor===30){ cmd.style.color="#8a8a4a"; cmd.style.textShadow="0 0 18px #4a4a20";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DECLARE WAR"; sub.style.color="#b0b060"; sub.style.textShadow="0 0 8px #4a4a20"; } }
  else if(cmdColor===31){ cmd.style.color="#4aa02a"; cmd.style.textShadow="0 0 18px #6a4a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ROLL THE DICE (JUMANJI)"; sub.style.color="#7ad04a"; sub.style.textShadow="0 0 8px #6a4a10"; } }
  else if(cmdColor===32){ cmd.style.color="#f0f0e0"; cmd.style.textShadow="0 0 18px #e02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WHO YA GONNA CALL?"; sub.style.color="#fafaf0"; sub.style.textShadow="0 0 8px #e02020"; } }
  else if(cmdColor===33){ cmd.style.color="#8ad8f0"; cmd.style.textShadow="0 0 18px #4a90c0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LET IT GO"; sub.style.color="#c0f0ff"; sub.style.textShadow="0 0 8px #4a90c0"; } }
  else if(cmdColor===34){ cmd.style.color="#9a6a3a"; cmd.style.textShadow="0 0 18px #4a2a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — TRIGGER A LANDSLIDE"; sub.style.color="#c08a50"; sub.style.textShadow="0 0 8px #4a2a10"; } }
  else if(cmdColor===35){ cmd.style.color="#5ad020"; cmd.style.textShadow="0 0 18px #a02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ALIEN vs PREDATOR"; sub.style.color="#8aff40"; sub.style.textShadow="0 0 8px #a02020"; } }
  else if(cmdColor===36){ cmd.style.color="#e0b030"; cmd.style.textShadow="0 0 18px #8a6a20";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BUILD THE TRACTION CITY"; sub.style.color="#f0c860"; sub.style.textShadow="0 0 8px #8a6a20"; } }
  else if(cmdColor===37){ cmd.style.color="#ffd90f"; cmd.style.textShadow="0 0 18px #c89a00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DROP THE DOME ON SPRINGFIELD"; sub.style.color="#ffe860"; sub.style.textShadow="0 0 8px #c89a00"; } }
  else if(cmdColor===38){ cmd.style.color="#c89050"; cmd.style.textShadow="0 0 18px #6a4020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DECLARE WAR ON THE EMUS"; sub.style.color="#e0b070"; sub.style.textShadow="0 0 8px #6a4020"; } }
  else if(cmdColor===39){ cmd.style.color="#c8ccd0"; cmd.style.textShadow="0 0 18px #4a4e54";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RELEASE NEIL THE SEAL"; sub.style.color="#e0e4e8"; sub.style.textShadow="0 0 8px #4a4e54"; } }
  else if(cmdColor===40){ cmd.style.color="#ff2a40"; cmd.style.textShadow="0 0 18px #a00010";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — OH YEAH!"; sub.style.color="#ff5a70"; sub.style.textShadow="0 0 8px #a00010"; } }
  else if(cmdColor===41){ cmd.style.color="#b8c4cc"; cmd.style.textShadow="0 0 18px #5a6068";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — UNLEASH THE GRAY GOO"; sub.style.color="#e0e8ec"; sub.style.textShadow="0 0 8px #5a6068"; } }
  else if(cmdColor===42){ cmd.style.color="#6a8ad0"; cmd.style.textShadow="0 0 18px #203050";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — MINE TURTLE!"; sub.style.color="#9ab0e8"; sub.style.textShadow="0 0 8px #203050"; } }
  else if(cmdColor===43){ cmd.style.color="#7ad07a"; cmd.style.textShadow="0 0 18px #2a5a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LOOSE THE TRIFFIDS"; sub.style.color="#a0e8a0"; sub.style.textShadow="0 0 8px #2a5a2a"; } }
  else if(cmdColor===44){ cmd.style.color="#e0201a"; cmd.style.textShadow="0 0 18px #8a1010";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — MONSTER TRUUUUUUCK"; sub.style.color="#ff5a40"; sub.style.textShadow="0 0 8px #8a1010"; } }
  else if(cmdColor===45){ cmd.style.color="#7ad4ff"; cmd.style.textShadow="0 0 18px #2a5a8a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FIRE THE ION CANNON"; sub.style.color="#aae8ff"; sub.style.textShadow="0 0 8px #2a5a8a"; } }
  else if(cmdColor===46){ cmd.style.color="#7affa0"; cmd.style.textShadow="0 0 18px #1a6a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — THAT'S NO MOON"; sub.style.color="#c0ffd0"; sub.style.textShadow="0 0 8px #1a6a2a"; } }
  else if(cmdColor===47){ cmd.style.color="#ff66cc"; cmd.style.textShadow="0 0 18px #a0308a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — START THE PARADE"; sub.style.color="#ffb0e6"; sub.style.textShadow="0 0 8px #a0308a"; } }
  else if(cmdColor===48){ cmd.style.color="#8a2ab0"; cmd.style.textShadow="0 0 18px #3a1a4a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WHY SO SERIOUS?"; sub.style.color="#c090e0"; sub.style.textShadow="0 0 8px #3a1a4a"; } }
  else if(cmdColor===49){ cmd.style.color="#e0c000"; cmd.style.textShadow="0 0 18px #4a1a6a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ASSEMBLE TASK FORCE X"; sub.style.color="#ffe060"; sub.style.textShadow="0 0 8px #4a1a6a"; } }
  else if(cmdColor===50){ cmd.style.color="#8a6a3a"; cmd.style.textShadow="0 0 18px #4a2a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RELEASE THE VIRUS"; sub.style.color="#c0a060"; sub.style.textShadow="0 0 8px #4a2a10"; } }
  else if(cmdColor===51){ cmd.style.color="#4080ff"; cmd.style.textShadow="0 0 18px #1a2a6a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — UNLEASH STARRO"; sub.style.color="#80a0ff"; sub.style.textShadow="0 0 8px #1a2a6a"; } }
  else if(cmdColor===52){ cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 18px #ff3030";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — GO ON THE RUN"; sub.style.color="#ff3030"; sub.style.textShadow="0 0 8px #ff3030"; } }
  else if(cmdColor===53){ cmd.style.color="#4a9a3a"; cmd.style.textShadow="0 0 18px #2a5a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — GROW A CITY"; sub.style.color="#7aca5a"; sub.style.textShadow="0 0 8px #2a5a1a"; } }
  else if(cmdColor===54){ cmd.style.color="#ff8000"; cmd.style.textShadow="0 0 18px #ff3000";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — COME GET SOME"; sub.style.color="#ff8000"; sub.style.textShadow="0 0 8px #ff3000"; } }
  else if(cmdColor===55){ cmd.style.color="#ff8fc0"; cmd.style.textShadow="0 0 18px #a0308a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WORK 9 TO 5"; sub.style.color="#ff8fc0"; sub.style.textShadow="0 0 8px #a0308a"; } }
  else if(cmdColor===56){ cmd.style.color="#e0203a"; cmd.style.textShadow="0 0 18px #ffd700";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DO THE TIME WARP"; sub.style.color="#e0203a"; sub.style.textShadow="0 0 8px #ffd700"; } }
  else if(cmdColor===57){ cmd.style.color="#1fae5a"; cmd.style.textShadow="0 0 18px #0a5a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SEND OUT THE FLYING MONKEYS"; sub.style.color="#1fae5a"; sub.style.textShadow="0 0 8px #0a5a2a"; } }
  else if(cmdColor===58){ cmd.style.color="#ff7b00"; cmd.style.textShadow="0 0 18px #cc5c00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DROP THE GPU"; sub.style.color="#ff7b00"; sub.style.textShadow="0 0 8px #cc5c00"; } }
  else if(cmdColor===59){ cmd.style.color="#d0d4d8"; cmd.style.textShadow="0 0 18px #2a6a9a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DEORBIT THE ROADSTER"; sub.style.color="#d0d4d8"; sub.style.textShadow="0 0 8px #2a6a9a"; } }
  else if(cmdColor===60){ cmd.style.color="#a0d040"; cmd.style.textShadow="0 0 18px #5a7a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — TAKE THE STAGE"; sub.style.color="#a0d040"; sub.style.textShadow="0 0 8px #5a7a1a"; } }
  else if(cmdColor===61){ cmd.style.color="#3a3a3a"; cmd.style.textShadow="0 0 18px #8a2ab0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ROLL OUT ROBERT"; sub.style.color="#3a3a3a"; sub.style.textShadow="0 0 8px #8a2ab0"; } }
  else if(cmdColor===62){ cmd.style.color="#e0201a"; cmd.style.textShadow="0 0 18px #2a6a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RUN FROM THE TOMATOES"; sub.style.color="#e0201a"; sub.style.textShadow="0 0 8px #2a6a1a"; } }
  else if(cmdColor===63){ cmd.style.color="#6a4a2a"; cmd.style.textShadow="0 0 18px #e8d8c0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FEED THE BEAR"; sub.style.color="#6a4a2a"; sub.style.textShadow="0 0 8px #e8d8c0"; } }
  else if(cmdColor===64){ cmd.style.color="#e0a458"; cmd.style.textShadow="0 0 18px #8a5a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LET IT RAIN CATS AND DOGS"; sub.style.color="#e0a458"; sub.style.textShadow="0 0 8px #8a5a2a"; } }
  else if(cmdColor===65){ cmd.style.color="#7fe0e8"; cmd.style.textShadow="0 0 18px #1a6a70";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SLICK EVERYTHING UP"; sub.style.color="#7fe0e8"; sub.style.textShadow="0 0 8px #1a6a70"; } }
  else if(cmdColor===66){ cmd.style.color="#3a9ad0"; cmd.style.textShadow="0 0 18px #1a5a8a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — EXTERMINATE!"; sub.style.color="#3a9ad0"; sub.style.textShadow="0 0 8px #1a5a8a"; } }
  else if(cmdColor===67){ cmd.style.color="#c89050"; cmd.style.textShadow="0 0 18px #6a3a18";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — KNOCK OVER THE MUG"; sub.style.color="#c89050"; sub.style.textShadow="0 0 8px #6a3a18"; } }
  else if(cmdColor===68){ cmd.style.color="#4dff8a"; cmd.style.textShadow="0 0 18px #0d5c2e";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BUILD THE CITADEL OF RICKS"; sub.style.color="#4dff8a"; sub.style.textShadow="0 0 8px #0d5c2e"; } }
  else if(cmdColor===69){ cmd.style.color="#7ed321"; cmd.style.textShadow="0 0 18px #2a5a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LIGHT THE TNT"; sub.style.color="#7ed321"; sub.style.textShadow="0 0 8px #2a5a10"; } }
  else if(cmdColor===70){ cmd.style.color="#ff2fb0"; cmd.style.textShadow="0 0 18px #7a0a4a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — MIX THE CATALYST"; sub.style.color="#ff2fb0"; sub.style.textShadow="0 0 8px #7a0a4a"; } }
  else if(cmdColor===71){ cmd.style.color="#c0e030"; cmd.style.textShadow="0 0 18px #4a6a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SLEEP FOR 500 YEARS"; sub.style.color="#c0e030"; sub.style.textShadow="0 0 8px #4a6a10"; } }
  else if(cmdColor===72){ cmd.style.color="#ff5ac0"; cmd.style.textShadow="0 0 18px #a01a70";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — RELEASE BLOBBY"; sub.style.color="#ff5ac0"; sub.style.textShadow="0 0 8px #a01a70"; } }
  else if(cmdColor===73){ cmd.style.color="#4a9a5a"; cmd.style.textShadow="0 0 18px #ff6a00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LIGHT THE DUMPSTER"; sub.style.color="#ff8c1a"; sub.style.textShadow="0 0 8px #ff6a00"; } }
  else if(cmdColor===74){ cmd.style.color="#a0308a"; cmd.style.textShadow="0 0 18px #3aa050";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WISH ON THE PLUSH"; sub.style.color="#c060b0"; sub.style.textShadow="0 0 8px #3aa050"; } }
  else if(cmdColor===75){ cmd.style.color="#ff5ac0"; cmd.style.textShadow="0 0 18px #a0308a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CLASH OF THE WOBBLY TITANS"; sub.style.color="#ff5ac0"; sub.style.textShadow="0 0 8px #a0308a"; } }
  else if(cmdColor===76){ cmd.style.color="#8ab04a"; cmd.style.textShadow="0 0 18px #4a6a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SWING HER BY THE PIGTAILS"; sub.style.color="#8ab04a"; sub.style.textShadow="0 0 8px #4a6a2a"; } }
  else if(cmdColor===77){ cmd.style.color="#e8262a"; cmd.style.textShadow="0 0 18px #ff8a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — MAKE ELMO SOME TOAST"; sub.style.color="#ff5a5a"; sub.style.textShadow="0 0 8px #ff8a1a"; } }
  else if(cmdColor===78){ cmd.style.color="#e8f0ff"; cmd.style.textShadow="0 0 18px #ff8a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FEED PINGU A FISH"; sub.style.color="#e8f0ff"; sub.style.textShadow="0 0 8px #ff8a1a"; } }
  else if(cmdColor===79){ cmd.style.color="#ffd23a"; cmd.style.textShadow="0 0 18px #c08a10";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SAY CHEESE"; sub.style.color="#ffd23a"; sub.style.textShadow="0 0 8px #c08a10"; } }
  else if(cmdColor===80){ cmd.style.color="#ffd890"; cmd.style.textShadow="0 0 18px #3a7aff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CHARGE YOUR PHONE"; sub.style.color="#ffd890"; sub.style.textShadow="0 0 8px #3a7aff"; } }
  else if(cmdColor===81){ cmd.style.color="#ffe600"; cmd.style.textShadow="0 0 18px #2121de";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — INSERT COIN"; sub.style.color="#ffe600"; sub.style.textShadow="0 0 8px #2121de"; } }
  else if(cmdColor===82){ cmd.style.color="#f0ece4"; cmd.style.textShadow="0 0 18px #3a9a3a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LICK SOMETHING"; sub.style.color="#f0ece4"; sub.style.textShadow="0 0 8px #3a9a3a"; } }
  else if(cmdColor===83){ cmd.style.color="#e8d8a0"; cmd.style.textShadow="0 0 18px #806020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — THE AUDIENCE IS LISTENING"; sub.style.color="#e8d8a0"; sub.style.textShadow="0 0 8px #806020"; } }
  else if(cmdColor===84){ cmd.style.color="#ffd500"; cmd.style.textShadow="0 0 18px #d01010";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SOME ASSEMBLY REQUIRED"; sub.style.color="#ffd500"; sub.style.textShadow="0 0 8px #d01010"; } }
  else if(cmdColor===85){ cmd.style.color="#3a7aff"; cmd.style.textShadow="0 0 18px #d02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — PEEP PEEP"; sub.style.color="#6ab0ff"; sub.style.textShadow="0 0 8px #d02020"; } }
  else if(cmdColor===86){ cmd.style.color="#6ab0ff"; cmd.style.textShadow="0 0 18px #ff8a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LOOK UP"; sub.style.color="#6ab0ff"; sub.style.textShadow="0 0 8px #ff8a1a"; } }
  else if(cmdColor===87){ cmd.style.color="#ffe066"; cmd.style.textShadow="0 0 18px #9a4ad0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — EH-OH!"; sub.style.color="#ffe066"; sub.style.textShadow="0 0 8px #9a4ad0"; } }
  else if(cmdColor===88){ cmd.style.color="#c8c0b0"; cmd.style.textShadow="0 0 18px #5a5a6a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — PUT THE BINS OUT"; sub.style.color="#c8c0b0"; sub.style.textShadow="0 0 8px #5a5a6a"; } }
  else if(cmdColor===89){ cmd.style.color="#8ad040"; cmd.style.textShadow="0 0 18px #ff3010";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WELCOME TO THE ISLAND"; sub.style.color="#8ad040"; sub.style.textShadow="0 0 8px #ff3010"; } }
  else if(cmdColor===90){ cmd.style.color="#9adf5a"; cmd.style.textShadow="0 0 18px #4a6a9a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ANSWER THE PHONE"; sub.style.color="#9adf5a"; sub.style.textShadow="0 0 8px #4a6a9a"; } }
  else if(cmdColor===91){ cmd.style.color="#7fff7f"; cmd.style.textShadow="0 0 18px #3a6aff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BOARD THE BOAT"; sub.style.color="#7fff7f"; sub.style.textShadow="0 0 8px #3a6aff"; } }
  else if(cmdColor===92){ cmd.style.color="#a8e080"; cmd.style.textShadow="0 0 18px #2a7a2a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — LET IT GROW"; sub.style.color="#a8e080"; sub.style.textShadow="0 0 8px #2a7a2a"; } }
  else if(cmdColor===93){ cmd.style.color="#ffffff"; cmd.style.textShadow="0 0 18px #c02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FREEDOM IS COMING"; sub.style.color="#ffffff"; sub.style.textShadow="0 0 8px #c02020"; } }
  else if(cmdColor===94){ cmd.style.color="#ff4040"; cmd.style.textShadow="0 0 18px #ffd020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — SAY HELLO"; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffd020"; } }
  else if(cmdColor===95){ cmd.style.color="#ffcc33"; cmd.style.textShadow="0 0 18px #c81e3c";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — TAKE A SIP"; sub.style.color="#ffcc33"; sub.style.textShadow="0 0 8px #c81e3c"; } }
  else if(cmdColor===96){ cmd.style.color="#ff4020"; cmd.style.textShadow="0 0 18px #ffa020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DROP THE RIFF"; sub.style.color="#ff4020"; sub.style.textShadow="0 0 8px #ffa020"; } }
  else if(cmdColor===97){ cmd.style.color="#ffe040"; cmd.style.textShadow="0 0 18px #ff8a1a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — CAN YOU TELL ME HOW TO GET..."; sub.style.color="#ffe040"; sub.style.textShadow="0 0 8px #ff8a1a"; } }
  else if(cmdColor===98){ cmd.style.color="#a050e0"; cmd.style.textShadow="0 0 18px #ff70d0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — TRY THE NEW SHAKE"; sub.style.color="#c890ff"; sub.style.textShadow="0 0 8px #ff70d0"; } }
  else if(cmdColor===99){ cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 18px #30c050";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — HO HO HOLD ON"; sub.style.color="#ff8080"; sub.style.textShadow="0 0 8px #30a050"; } }
  else if(cmdColor===100){ cmd.style.color="#e8f6ff"; cmd.style.textShadow="0 0 18px #40a0ff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — BUILD A SNOWMAN"; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #40a0ff"; } }
  else if(cmdColor===101){ cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 18px #b03a3a";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — ALL ABOARD"; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #b03a3a"; } }
  else if(cmdColor===102){ cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 18px #c03030";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — GOOD AFTERNOON"; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c03030"; } }
  else if(cmdColor===103){ cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 18px #ffffff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — PARP PARP"; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff"; } }
  else if(cmdColor===104){ cmd.style.color="#5cbf2a"; cmd.style.textShadow="0 0 18px #e02020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — HMPH"; sub.style.color="#7ddf4a"; sub.style.textShadow="0 0 8px #e02020"; } }
  else if(cmdColor===105){ cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 18px #c9a0ff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — 10, 9, 8..."; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c9a0ff"; } }
  else if(cmdColor===106){ cmd.style.color="#ff4040"; cmd.style.textShadow="0 0 18px #ffd040";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — PULL!"; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #e02020"; } }
  else if(cmdColor===107){ cmd.style.color="#e8e0c8"; cmd.style.textShadow="0 0 18px #c03030";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — OPEN A DOOR"; sub.style.color="#e8e0c8"; sub.style.textShadow="0 0 8px #c03030"; } }
  else if(cmdColor===108){ cmd.style.color="#e8f6ff"; cmd.style.textShadow="0 0 18px #ff2020";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — THEY'RE WATCHING"; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #ff2020"; } }
  else if(cmdColor===109){ cmd.style.color="#ff8020"; cmd.style.textShadow="0 0 18px #a050e0";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — WHAT'S THIS?"; sub.style.color="#ff8020"; sub.style.textShadow="0 0 8px #a050e0"; } }
  else if(cmdColor===110){ cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 18px #ffffff";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — HO. HO. HO."; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff"; } }
  else{ cmd.style.color="#f00"; cmd.style.textShadow="0 0 18px #f00";
    if(phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — DROP THE BOMB"; sub.style.color="#ff5030"; sub.style.textShadow="0 0 8px #f00"; } }
  // with the picker switched to Cannon, a click or keypress fires the cannon instead, so say so
  if(pickerMode==='cannon' && phase==='intro'){ sub.textContent="CLICK / PRESS ANY KEY — FIRE THE CANNON"; sub.style.color="#ff9050"; sub.style.textShadow="0 0 8px #ff5020"; }
}
function startCycle(){
  cmdColor=0; paintCmd2();
  cycleTimer=setInterval(()=>{ if(phase!=='intro')return; do{ cmdColor=(cmdColor+1)%111; } while(SEASONAL_OFF.has(String(cmdColor))); paintCmd2(); }, 2500);
}

// build a mode grid for a city-based scene, tagging planes + optional bomb + rain
function cityModes(g,{withRain,bombRow}={}){
  const mg=modeGridFill(ROWS,COLS,'city');
  // tag planes (find them by scanning is hard; re-tag by redrawing positions)
  for(const p of planes){
    const xi=Math.round(p.x);
    for(let j=0;j<p.art.length;j++) if(p.art[j]!==" ") setMode(mg,p.y,xi+j,'plane');
  }
  if(typeof bombRow==='number'){
    for(let i=0;i<bomb.length;i++)for(let j=0;j<bomb[i].length;j++)
      if(bomb[i][j]!==" ") setMode(mg,bombRow+i,cx-1+j,'bomb');
  }
  return mg;
}

function loop(){
  WantedSystem.step();
  if(phase==='intro'){
    scene.style.textShadow="0 0 6px #38f";
    flickerLights();
    cannonStep();                           // move the cannon's shots and effects (drawn over the city, never changing it)
    const g=renderCity(null,0);
    stepRain();
    const mg=modeGridFill(ROWS,COLS,'city');
    drawRain(g,mg);                         // rain behind, tagged blue
    stepTrain(); drawTrain(g,mg);           // moving subway train
    stepPlanes(); drawPlanes(g);
    for(const p of planes){const xi=Math.round(p.x);for(let j=0;j<p.art.length;j++)if(p.art[j]!==" ")setMode(mg,p.y,xi+j,'plane');}
    cannonDraw(g,mg);                       // the cannon, its shots and their aftermath
    scene.innerHTML=paint(g,mg,'city');
    // subtitle prompt is set by paintCmd2() to match the flashing colour
    timer=setTimeout(loop,110);
    return;
  }
  if(phaseHandlers[phase]){ phaseHandlers[phase](); return; }
}


function armDrop(e){
  // in Cannon mode a keypress fires the cannon, unless it was meant for one of the picker's own controls
  if(e && e.type==='keydown' && pickerMode==='cannon'){
    if(phase==='intro' && !e.repeat && !(e.target && e.target.closest && e.target.closest('#methodBox'))) cannonFire();
    return;
  }
  if(phase!=='intro')return;
  cannonHover(false);
  pickerAutoHide();                // on phones, the picker comes back minimised after RESET
  clearInterval(cycleTimer);
  clearTimeout(timer);            // cancel the pending intro frame; we restart the chain cleanly
  recordDestruction(cmdColor);
  // deliberately leave the address bar alone here — any in-page launch (tile click,
  // tap-anywhere, keypress, RANDOM) is not "arriving at a link," so refreshing
  // afterward should land back on the picker, same as a fresh visit. The Share
  // button still builds a real ?m=<id> link on demand, from cmdColor, not from this.
  methodBox.style.display="none";
  const file = METHOD_FILES[cmdColor];
  loadMethodScript(file, () => { methodDefs[cmdColor].start(); loop(); });
}

window.addEventListener('keydown',armDrop);
// filter pills: narrow the method grid down to one category at a time
function applyPopularFilter(){
  const counts=stats.methods||{};
  const ranked=Object.keys(methodNames)
    .map(id=>({id, count:(counts[id])||0}))
    .filter(e=>e.count>0)
    .sort((a,b)=> b.count-a.count)
    .slice(0,POPULAR_COUNT)
    .map(e=>e.id);
  // no usage data yet (fresh deploy) — fall back to showing everything rather than an empty grid
  if(ranked.length===0){
    methodBox.querySelectorAll('.pick').forEach(el=>el.classList.remove('mHidden'));
    return;
  }
  const popularSet=new Set(ranked);
  methodBox.querySelectorAll('.pick').forEach(el=>{
    el.classList.toggle('mHidden', !popularSet.has(el.getAttribute('data-method')));
  });
}
methodBox.querySelectorAll('.filterBtn').forEach(btn=>{
  btn.addEventListener('click', (e)=>{
    e.stopPropagation();
    const cat=btn.getAttribute('data-cat');
    methodBox.querySelectorAll('.filterBtn').forEach(b=>b.classList.toggle('active', b===btn));
    if(cat==='popular'){
      // refresh with the latest server counts, then apply — falls back to whatever's cached meanwhile
      applyPopularFilter();
      fetchStats().then(()=>{ if(btn.classList.contains('active')) applyPopularFilter(); });
      return;
    }
    methodBox.querySelectorAll('.pick').forEach(el=>{
      const show = (cat==='all') || (el.getAttribute('data-cat')===cat);
      el.classList.toggle('mHidden', !show);
    });
  });
});
// clicking / tapping a method name selects that attack and fires it
methodBox.querySelectorAll('.pick').forEach(el=>{
  const fire=(e)=>{
    e.stopPropagation(); e.preventDefault();
    if(phase!=='intro')return;
    cmdColor=parseInt(el.getAttribute('data-method'),10);
    paintCmd2();
    armDrop();
  };
  el.addEventListener('click', fire);
});
// tapping / clicking anywhere else fires whatever colour is currently showing
function stageTap(e){
  if(e.target && e.target.closest && e.target.closest('#topBar'))return;     // reset button / version badge
  if(e.target && e.target.closest && e.target.closest('#topBarLeft'))return; // stats button
  if(e.target && e.target.closest && e.target.closest('#methodBox'))return;   // handled above
  if(e.target && e.target.closest && e.target.closest('#statsOverlay'))return; // stats panel
  if(e.target && e.target.closest && e.target.closest('#shareBox'))return;   // share button/menu
  // clicking / tapping the cannon itself switches the picker to its controls
  const pt=(e.changedTouches && e.changedTouches[0]) || e;
  if(pickerMode!=='cannon' && pt && typeof pt.clientX==='number' && overCannon(pt.clientX, pt.clientY)){ cannonHover(false); setPickerMode('cannon'); return; }
  // in Cannon mode, a tap anywhere on the city fires the cannon rather than launching a method
  if(pickerMode==='cannon'){ if(phase==='intro') cannonFire(); return; }
  armDrop();
}
document.body.addEventListener('click', stageTap);
// prevent double-tap-zoom / scroll on the scene, keep taps responsive
scene.addEventListener('touchend', (e)=>{ e.preventDefault(); stageTap(e); }, {passive:false});
const rb=document.getElementById('resetBtn');
rb.addEventListener('click', reset);
const randomBtn=document.getElementById('randomBtn');
randomBtn.addEventListener('click', (e)=>{
  e.stopPropagation();
  reset();
  const ids=Object.keys(methodNames).filter(id=>!SEASONAL_OFF.has(id));
  cmdColor=parseInt(ids[(Math.random()*ids.length)|0],10);
  paintCmd2();
  armDrop();
});

// ---- share button: share the currently-shown/running method, or the bare site ----
const shareBtn=document.getElementById('shareBtn'), shareMenu=document.getElementById('shareMenu'),
      shareCurrentBtn=document.getElementById('shareCurrentBtn'), shareSiteBtn=document.getElementById('shareSiteBtn'),
      shareToast=document.getElementById('shareToast');
function showShareToast(msg, ms){
  shareToast.textContent=msg; shareToast.classList.add('show');
  clearTimeout(showShareToast._t);
  showShareToast._t=setTimeout(()=>shareToast.classList.remove('show'), ms||1800);
}
function doShare(url, title){
  if(navigator.share){
    navigator.share({title, url}).catch(()=>{});
  } else if(navigator.clipboard && navigator.clipboard.writeText){
    navigator.clipboard.writeText(url).then(()=>showShareToast('Link copied!')).catch(()=>{ window.prompt('Copy this link:', url); });
  } else {
    window.prompt('Copy this link:', url);
  }
}
shareBtn.addEventListener('click', (e)=>{ e.stopPropagation(); shareMenu.classList.toggle('hidden'); });
shareCurrentBtn.addEventListener('click', (e)=>{
  e.stopPropagation(); shareMenu.classList.add('hidden');
  const name=methodNames[cmdColor]||'this destruction';
  doShare(getShareableURL(cmdColor), 'sudo.me.uk — '+name);
});
shareSiteBtn.addEventListener('click', (e)=>{
  e.stopPropagation(); shareMenu.classList.add('hidden');
  doShare(getShareableURL(), 'sudo.me.uk');
});
document.body.addEventListener('click', ()=>{ shareMenu.classList.add('hidden'); });

// ---- the cannon's controls: shown in the method picker when it's switched to Cannon ----
const cannonPanel=document.getElementById('mbCannon'), mbCity=document.getElementById('mbCity'),
      cannonModeBtn=methodBox.querySelector('.modeBtn[data-mode="cannon"]'),
      cannonMsg=document.getElementById('cannonMsg'), cannonFireBtn=document.getElementById('cannonFireBtn'),
      cannonAngle=document.getElementById('cannonAngle'), cannonPower=document.getElementById('cannonPower'),
      cannonAngleVal=document.getElementById('cannonAngleVal'), cannonPowerVal=document.getElementById('cannonPowerVal');
const CANNON_HINT='Pick your ammo, set the angle and power, then FIRE (or click anywhere on the city).';
// ammo grouped into categories: a row of tabs, and the buttons for the chosen category below it
const CANNON_CATS=[
  { id:'classic',  label:'Classic',      ammo:['ball','bowling','firework','piano','sofa','car'] },
  { id:'food',     label:'Food & drink', ammo:['melon','custard','durian','beans','mayo','bread','yoghurt','tea'] },
  { id:'animals',  label:'Animals',      ammo:['bees','wasps','orgwasps','gulls','pigeons','lobsters','eels','cats','snails'] },
  { id:'mess',     label:'Mess',         ammo:['glitter','confetti','cement','tan','lego','orbeez','marbles','duck'] },
  { id:'gross',    label:'Gross',        ammo:['teeth','toenails','hair','earwax','socks'] },
  { id:'creepy',   label:'Creepy',       ammo:['dolls','dummies','hands','blobby'] },
  { id:'personal', label:'Personal',     ammo:['history','reports','mixtape','phones'] },
  // seasonal: only offered from 15 November to 31 December (the viewer's local date)
  { id:'christmas', label:'Christmas',   ammo:['jumper','crackerjokes','elves','sprouts','xmascards','highnote','nutcrackers'],
    season: christmasSeason },
];
// anything added to CANNON_AMMO without a category still shows up, under "Other";
// out-of-season categories are dropped, and a saved ammo choice from one falls back to the cannonball
(function(){
  const listed=new Set(CANNON_CATS.flatMap(c=>c.ammo));
  const rest=Object.keys(CANNON_AMMO).filter(id=>!listed.has(id));
  if(rest.length) CANNON_CATS.push({ id:'other', label:'Other', ammo:rest });
  for(let i=CANNON_CATS.length-1;i>=0;i--) if(CANNON_CATS[i].season && !CANNON_CATS[i].season()) CANNON_CATS.splice(i,1);
  CANNON_CATS.forEach(c=>{ c.ammo=c.ammo.filter(id=>CANNON_AMMO.hasOwnProperty(id)); });
  if(!CANNON_CATS.some(c=>c.ammo.includes(cannonOpts.ammo))) cannonOpts.ammo='ball';
})();
function cannonCatOf(ammo){ const c=CANNON_CATS.find(c=>c.ammo.includes(ammo)); return c ? c.id : CANNON_CATS[0].id; }
let cannonCat=cannonCatOf(cannonOpts.ammo);
(function(){
  const tabs=cannonPanel.querySelector('.cTabs'), box=cannonPanel.querySelector('.cChoices[data-opt="ammo"]');
  for(const cat of CANNON_CATS){
    const t=document.createElement('button'); t.setAttribute('data-cat', cat.id); t.textContent=cat.label;
    t.addEventListener('click', ()=>{ cannonCat=cat.id; syncCannonPanel(); });
    tabs.appendChild(t);
    for(const id of cat.ammo){
      const b=document.createElement('button'); b.setAttribute('data-val', id); b.setAttribute('data-cat', cat.id);
      b.textContent=CANNON_AMMO[id].label; box.appendChild(b);
    }
  }
})();
function syncCannonPanel(){
  cannonPanel.querySelectorAll('.cTabs button').forEach(t=>t.setAttribute('aria-pressed', String(t.getAttribute('data-cat')===cannonCat)));
  cannonPanel.querySelectorAll('.cChoices[data-opt="ammo"] button').forEach(b=>b.classList.toggle('cHide', b.getAttribute('data-cat')!==cannonCat));
  document.getElementById('cannonDesc').textContent=CANNON_AMMO[cannonOpts.ammo].desc;
  cannonPanel.querySelectorAll('.cChoices').forEach(group=>{
    const opt=group.getAttribute('data-opt');
    group.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed', String(b.getAttribute('data-val')===String(cannonOpts[opt]))));
  });
  cannonAngle.value=cannonOpts.angle; cannonAngleVal.textContent=cannonOpts.angle+'°';
  cannonPower.value=cannonOpts.power; cannonPowerVal.textContent=cannonOpts.power+' / 10';
  const ready=phase==='intro';
  cannonFireBtn.disabled=!ready;
  cannonMsg.textContent=ready ? CANNON_HINT : 'The city is busy being destroyed. Press RESET to bring the cannon back.';
  cannonMsg.classList.toggle('warn', !ready);
}
// the picker's switch: City Wide (pick a destruction method) or Cannon (the cannon's controls).
// In Cannon mode, tapping the city or pressing a key fires the cannon instead of launching a method.
// minimising the picker (remembered per browser). On phones and touch screens it minimises itself when
// you fire the cannon or launch a city-wide method, so the city gets the whole screen.
const pickerCompact=window.matchMedia('(max-width: 720px), (hover: none)');
const mbMinBtn=methodBox.querySelector('.mbMin'), mbMiniMode=methodBox.querySelector('.mbMiniMode');
let pickerMini=false;
try{ pickerMini=localStorage.getItem('pickerMini')==='1'; }catch(e){}
function setPickerMini(on){
  pickerMini=!!on;
  methodBox.classList.toggle('mini', pickerMini);
  mbMinBtn.innerHTML=pickerMini ? '+' : '&#8211;';
  mbMinBtn.setAttribute('aria-label', pickerMini ? 'Open the picker' : 'Minimise the picker');
  mbMinBtn.setAttribute('title', pickerMini ? 'Open' : 'Minimise');
  mbMinBtn.setAttribute('aria-expanded', String(!pickerMini));
  mbMiniMode.textContent=' · '+(pickerMode==='cannon' ? 'CANNON' : 'CITY WIDE');
  try{ localStorage.setItem('pickerMini', pickerMini?'1':'0'); }catch(e){}
}
function pickerAutoHide(){ if(pickerCompact.matches && !pickerMini) setPickerMini(true); }
mbMinBtn.addEventListener('click', (e)=>{ e.stopPropagation(); setPickerMini(!pickerMini); });
// when minimised, tapping anywhere on the title line opens it again
methodBox.addEventListener('click', (e)=>{ if(pickerMini){ e.stopPropagation(); setPickerMini(false); } });
function setPickerMode(mode){
  pickerMode = mode==='cannon' ? 'cannon' : 'city';
  methodBox.querySelectorAll('.modeBtn').forEach(b=>b.setAttribute('aria-checked', String(b.getAttribute('data-mode')===pickerMode)));
  mbCity.hidden = pickerMode!=='city';
  cannonPanel.hidden = pickerMode!=='cannon';
  mbMiniMode.textContent=' · '+(pickerMode==='cannon' ? 'CANNON' : 'CITY WIDE');   // shown when minimised
  try{ localStorage.setItem('pickerMode', pickerMode); }catch(e){}
  if(pickerMode==='cannon') syncCannonPanel();
  paintCmd2();                                            // swaps the "click to..." prompt under the command line
}
methodBox.querySelectorAll('.modeBtn').forEach(b=>b.addEventListener('click', (e)=>{ e.stopPropagation(); setPickerMode(b.getAttribute('data-mode')); }));
cannonPanel.querySelectorAll('.cChoices').forEach(group=>{
  const opt=group.getAttribute('data-opt');
  group.querySelectorAll('button').forEach(b=>b.addEventListener('click', ()=>{
    const v=b.getAttribute('data-val');
    cannonOpts[opt]= opt==='shots' ? parseInt(v,10) : v;
    cannonSaveOpts(); syncCannonPanel();
  }));
});
cannonAngle.addEventListener('input', ()=>{ cannonOpts.angle=parseInt(cannonAngle.value,10); cannonSaveOpts(); syncCannonPanel(); });
cannonPower.addEventListener('input', ()=>{ cannonOpts.power=parseInt(cannonPower.value,10); cannonSaveOpts(); syncCannonPanel(); });
cannonFireBtn.addEventListener('click', (e)=>{ e.stopPropagation(); cannonFire(); });

// ---- hovering the cannon: work out which character cell the pointer is over ----
const cannonTip=document.getElementById('cannonTip');
let cannonCharW=0, cannonMeasuredFs=0;
function sceneCellAt(x, y){
  const rect=scene.getBoundingClientRect(), fs=parseFloat(getComputedStyle(scene).fontSize)||12;
  if(fs!==cannonMeasuredFs){                           // measure the real monospace advance once per font size
    const probe=document.createElement('span'); probe.textContent='M'.repeat(40);
    scene.appendChild(probe); cannonCharW=probe.getBoundingClientRect().width/40; probe.remove();
    cannonMeasuredFs=fs;
  }
  if(!cannonCharW) return null;
  const left=rect.left+(rect.width-COLS*cannonCharW)/2;  // each line is COLS wide and centred
  return { c:Math.floor((x-left)/cannonCharW), r:Math.floor((y-rect.top)/fs) };
}
function overCannon(x, y){
  if(phase!=='intro' || !streetRow) return false;
  const cell=sceneCellAt(x, y); if(!cell) return false;
  const G=cannonGeom();
  return cell.r>=G.py-5 && cell.r<=streetRow-1 && cell.c>=G.x0-1 && cell.c<=G.px+7;
}
function cannonHover(on, x, y){
  cannonTip.classList.toggle('show', on);
  scene.classList.toggle('overCannon', on);
  cannonModeBtn.classList.toggle('hint', on && pickerMode!=='cannon');
  if(!on) return;
  const w=cannonTip.offsetWidth, h=cannonTip.offsetHeight;
  cannonTip.style.left=Math.max(10, Math.min(x+14, window.innerWidth-w-10))+'px';
  cannonTip.style.top=Math.max(10, y-h-12)+'px';
}
// the hover tooltip is for real mice only: touch browsers fake a mousemove on every tap
const cannonCanHover=window.matchMedia('(hover: hover) and (pointer: fine)');
scene.addEventListener('mousemove', (e)=>{
  const cell=sceneCellAt(e.clientX, e.clientY); if(cell) cannonPointer=cell;   // the mannequin hands point here
  if(cannonCanHover.matches) cannonHover(overCannon(e.clientX, e.clientY), e.clientX, e.clientY);
});
// on touch screens, the hands point at wherever you last touched
scene.addEventListener('touchstart', (e)=>{
  const t=e.touches && e.touches[0]; if(!t) return;
  const cell=sceneCellAt(t.clientX, t.clientY); if(cell) cannonPointer=cell;
}, {passive:true});
scene.addEventListener('mouseleave', ()=>cannonHover(false));

setPickerMode(pickerMode);   // restore whichever side of the switch this visitor used last
setPickerMini(pickerMini);   // ...and whether they had the picker minimised
reset();
if(pendingLaunchMethod!==null){
  cmdColor=pendingLaunchMethod;
  paintCmd2();
  armDrop();
}
</script>
</body>
</html>
