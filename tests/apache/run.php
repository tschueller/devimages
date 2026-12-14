<?php
declare(strict_types=1);

/**
 * Optional Apache check: starts a SEPARATE Apache instance with its own minimal config on a free port (an existing
 * Apache configuration is not touched) and verifies .htaccess rewrites, access protection, headers and parallel
 * requests. Usually started with `composer test:apache` (both modes); see docs/development.md.
 *
 *   php tests/apache/run.php [public|root|fallback] [serve]
 *
 * public   = document root is public/ (recommended setup)
 * root     = project root is the document root (wrongly or not configurable)
 * fallback = project root is the document root and mod_rewrite is missing: the site does not work then, but no
 *            internal file may be readable
 * root and fallback check a copy of the project that looks like a git clone with operator data.
 * serve  = keep the instance running for browser tests until the file <tempdir>/stop is created. It uses the real
 *          library and the configuration of DEVIMG_CONFIG (default: config/config.php) if that is set.
 *
 * Settings (environment variables):
 *   DEVIMG_HTTPD          Apache executable, e.g. C:/xampp/apache/bin/httpd.exe or /usr/sbin/httpd (required)
 *   DEVIMG_HTTPD_ROOT     Apache ServerRoot (default: the directory above the executable's bin/ directory)
 *   DEVIMG_HTTPD_MODULES  Directory with mod_rewrite.so etc. (default: <ServerRoot>/modules)
 *   DEVIMG_HTTPD_MIME     mime.types file (default: <ServerRoot>/conf/mime.types)
 *   DEVIMG_PHP_MODULE     mod_php file (default on Windows: php8apache2_4.dll next to the running php.exe;
 *                         elsewhere required, e.g. /usr/lib/apache2/modules/libphp8.4.so)
 *   DEVIMG_HTTPD_EXTRA    Additional config lines, e.g. an MPM module on Linux:
 *                         "LoadModule mpm_prefork_module /usr/lib/apache2/modules/mod_mpm_prefork.so"
 *   DEVIMG_HTTPD_THREADS  ThreadsPerChild (default 16); the load test raises it to allow many parallel requests
 *   DEVIMG_HTTPS          "1" serves HTTPS with HTTP/2 (mod_ssl, mod_http2) and a throwaway self-signed certificate,
 *                         created with the openssl program next to Apache or from PATH
 * Verified with XAMPP (Apache 2.4, mod_php 8.4) on Windows; Linux builds may need DEVIMG_HTTPD_EXTRA.
 */
require dirname(__DIR__) . '/bootstrap.php';

use Tschueller\DevImages\Tests\Support\TestEnv;

/** Marks the content of every file that was added to the copy and must never be delivered. */
const SECRET = 'SECRET-MARKER';

/**
 * Copies the project to $target as a git clone plus operator data would look on a server.
 *
 * @return string The target directory.
 */
function clonedInstallation(string $root, string $target): string
{
    $entries = ['.htaccess', '.gitignore', '.gitattributes', '.github', 'public', 'src', 'config', 'library', 'resources', 'bin', 'docs', 'dev',
        'tests', 'composer.json', 'composer.lock', 'phpunit.xml', 'AGENTS.md', 'CLAUDE.md', 'README.md', 'CHANGELOG.md', 'CONTRIBUTING.md',
        'TODO.md', 'SECURITY.md', 'THIRD_PARTY_NOTICES.md', 'LICENSE', 'storage/.htaccess', 'storage/.gitkeep'];
    $copy = static function (string $path) use (&$copy, $root, $target): void {
        if (preg_match('#^tests/(\.tmp|browser/(node_modules|output.*))$|^library/own$#', $path) === 1) {
            return;
        }
        if (is_dir("$root/$path")) {
            foreach (array_diff(scandir("$root/$path"), ['.', '..']) as $name) {
                $copy("$path/$name");
            }
        } elseif (is_file("$root/$path")) {
            @mkdir(dirname("$target/$path"), 0775, true);
            copy("$root/$path", "$target/$path");
        }
    };
    array_map($copy, $entries);
    $added = ['.git/config', '.git/HEAD', '.git/refs/heads/main', 'library/own/private.json', 'library/own/categories.json',
        'storage/logs/devimg.log', 'storage/state/library-index.php', 'dist/package.txt', 'vendor/autoload.php', 'config/config.php',
        '.user.ini', 'public/.user.ini'];
    foreach ($added as $path) {
        @mkdir(dirname("$target/$path"), 0775, true);
        file_put_contents("$target/$path", str_ends_with($path, '.php') ? '<?php return []; // ' . SECRET : SECRET);
    }
    // An operator's own page, made from the shipped template.
    @mkdir("$target/public/own", 0775, true);
    copy("$root/resources/page.example.html", "$target/public/own/privacy.html");
    return $target;
}

$setting = static fn (string $name): string => rtrim(str_replace('\\', '/', (string) getenv($name)), '/');
$httpd = $setting('DEVIMG_HTTPD');
if ($httpd === '' || !is_file($httpd)) {
    fwrite(STDERR, "Apache check: set DEVIMG_HTTPD to the Apache executable (httpd or httpd.exe), see docs/development.md.\n");
    exit(2);
}
$serverRoot = $setting('DEVIMG_HTTPD_ROOT') ?: dirname($httpd, 2);
$modules = $setting('DEVIMG_HTTPD_MODULES') ?: $serverRoot . '/modules';
$mime = $setting('DEVIMG_HTTPD_MIME') ?: $serverRoot . '/conf/mime.types';
$phpModule = $setting('DEVIMG_PHP_MODULE');
$phpDir = str_replace('\\', '/', dirname(PHP_BINARY));
if ($phpModule === '' && PHP_OS_FAMILY === 'Windows') {
    $phpModule = $phpDir . '/php8apache2_4.dll';
}
if ($phpModule === '' || !is_file($phpModule)) {
    fwrite(STDERR, "Apache check: mod_php not found; set DEVIMG_PHP_MODULE (see the header of tests/apache/run.php).\n");
    exit(2);
}
// mod_php on Windows needs the PHP runtime DLL loaded first and the php.ini directory.
$phpLoad = PHP_OS_FAMILY === 'Windows'
    ? "LoadFile \"" . dirname($phpModule) . "/php8ts.dll\"\nLoadModule php_module \"$phpModule\"\nPHPINIDir \"" . dirname($phpModule) . "\""
    : "LoadModule php_module \"$phpModule\"";
$extra = (string) getenv('DEVIMG_HTTPD_EXTRA');

$mode = $argv[1] ?? 'public';
$root = TestEnv::root();
$env = TestEnv::create([], true);
$dir = $env['dir'];

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1];
fclose($sock);

$serve = ($argv[2] ?? '') === 'serve';
// The project root as document root: check a copy that looks like a git clone with the operator's data in it.
$site = $mode === 'public' || $serve ? $root : clonedInstallation($root, $dir . '/site');
$docroot = str_replace('\\', '/', $mode === 'public' ? $root . '/public' : $site);
$rewrite = $mode === 'fallback' ? '' : "LoadModule rewrite_module \"$modules/mod_rewrite.so\"";
$threads = (int) (getenv('DEVIMG_HTTPD_THREADS') ?: 16);
$https = getenv('DEVIMG_HTTPS') === '1';
$tls = '';
if ($https) {
    $openssl = is_file("$serverRoot/bin/openssl.exe") ? "$serverRoot/bin/openssl.exe" : 'openssl';
    // XAMPP's openssl needs to be told where its configuration is.
    $command = [$openssl, 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=127.0.0.1', '-keyout', "$dir/tls.key", '-out', "$dir/tls.crt"];
    if (is_file("$serverRoot/conf/openssl.cnf")) {
        array_push($command, '-config', "$serverRoot/conf/openssl.cnf");
    }
    $p = proc_open($command, [1 => ['file', $dir . '/openssl.log', 'a'], 2 => ['file', $dir . '/openssl.log', 'a']], $pipes);
    if (!is_resource($p) || proc_close($p) !== 0) {
        fwrite(STDERR, "Apache check: could not create a test certificate:\n" . @file_get_contents($dir . '/openssl.log'));
        exit(2);
    }
    $tls = "LoadModule socache_shmcb_module \"$modules/mod_socache_shmcb.so\"\n"
        . "LoadModule ssl_module \"$modules/mod_ssl.so\"\n"
        . "LoadModule http2_module \"$modules/mod_http2.so\"\n"
        . "Protocols h2 http/1.1\nSSLEngine on\nSSLCertificateFile \"$dir/tls.crt\"\nSSLCertificateKeyFile \"$dir/tls.key\"";
}
$conf = <<<CONF
ServerRoot "$serverRoot"
Listen 127.0.0.1:$port
ServerName 127.0.0.1:$port
PidFile "$dir/httpd.pid"
ErrorLog "$dir/error.log"
LogLevel warn
$extra
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule alias_module "$modules/mod_alias.so"
LoadModule dir_module "$modules/mod_dir.so"
LoadModule headers_module "$modules/mod_headers.so"
LoadModule mime_module "$modules/mod_mime.so"
$rewrite
$phpLoad
$tls
TypesConfig "$mime"
AddType application/x-httpd-php .php
DocumentRoot "$docroot"
ThreadsPerChild $threads
<Directory />
    AllowOverride None
    Require all denied
</Directory>
<Directory "$docroot">
    AllowOverride All
    Require all granted
</Directory>
CONF;
file_put_contents($dir . '/httpd.conf', str_replace("\r", '', $conf));

$proc = proc_open(
    [$httpd, '-f', $dir . '/httpd.conf'],
    [1 => ['file', $dir . '/out.log', 'a'], 2 => ['file', $dir . '/out.log', 'a']],
    $pipes,
    null,
    $serve ? getenv() : array_merge(getenv(), ['DEVIMG_CONFIG' => $env['config']]), // serve mode uses the real library
);
$base = ($https ? 'https' : 'http') . "://127.0.0.1:$port";
$up = false;
for ($i = 0; $i < 100; $i++) {
    if (@fsockopen('127.0.0.1', $port, $e, $s, 0.1)) {
        $up = true;
        break;
    }
    usleep(100000);
}
if (!$up) {
    echo "Apache did not start. See $dir/out.log and error.log\n";
    echo @file_get_contents($dir . '/out.log'), @file_get_contents($dir . '/error.log');
    exit(2);
}

$fail = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$fail): void {
    echo ($ok ? 'PASS' : 'FAIL') . "  $name" . ($ok ? '' : "  -> $detail") . "\n";
    $fail += $ok ? 0 : 1;
};
$get = function (string $path, array $h = []) use ($base): array {
    $ch = curl_init($base . $path);
    $hdr = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdr) {
            if (str_contains($l, ':')) {
                [$k, $v] = explode(':', $l, 2);
                $hdr[strtolower(trim($k))] = trim($v);
            }
            return strlen($l);
        }]);
    $body = (string) curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return ['status' => $st, 'headers' => $hdr, 'body' => $body];
};

if ($serve) {
    // Keep the instance running (for browser tests) until the file <dir>/stop appears.
    echo "SERVING $base (stop by creating $dir/stop)\n";
    while (!is_file($dir . '/stop')) {
        sleep(1);
    }
    if (PHP_OS_FAMILY === 'Windows') {
        // Apache runs a child process on Windows: end exactly the process tree started above.
        exec('taskkill /T /F /PID ' . (int) proc_get_status($proc)['pid'] . ' 2>NUL');
    }
    proc_terminate($proc);
    proc_close($proc);
    sleep(1);
    TestEnv::removeDir($dir);
    exit(0);
}

preg_match('/Apache\/[\d.]+/', (string) shell_exec(escapeshellarg($httpd) . ' -v'), $version);
echo "Apache mode: $mode, port $port, " . ($version[0] ?? 'unknown version') . "\n";

// Internal files: never readable, whatever the document root is.
$internal = ['/.git/config', '/.GIT/config', '/.git/HEAD', '/.git/refs/heads/main', '/.github/workflows/tests.yml', '/.gitignore', '/.htaccess',
    '/.user.ini', '/public/.user.ini',
    '/AGENTS.md', '/CLAUDE.md', '/README.md', '/CHANGELOG.md', '/TODO.md', '/composer.json', '/composer.lock', '/phpunit.xml', '/LICENSE',
    '/config/config.php', '/config/config.defaults.php', '/library/own/private.json', '/library/own/categories.json',
    '/library/images/earthrise.json', '/src/App.php', '/storage/logs/devimg.log', '/storage/state/library-index.php',
    '/docs/installation.md', '/bin/devimg', '/dev/router.php', '/tests/bootstrap.php',
    '/tests/browser/load.mjs', '/resources/fonts/NotoSans-Bold.ttf', '/resources/page.example.html', '/vendor/autoload.php', '/dist/package.txt'];
if (is_dir($root . '/docs/project')) { // internal documents; the public repository does not have them
    array_push($internal, '/docs/project/project-plan.md', '/docs/project/acceptance-1.0.0-rc.1/load-results-2026-12-12-17-00-47.json');
}
foreach ($internal as $path) {
    $r = $get($path);
    $leaks = str_contains($r['body'], SECRET) || str_contains($r['body'], '<?php') || str_contains($r['body'], 'license_url') || str_contains($r['body'], '"require"');
    // A missing file proves nothing: in the copy every one of them exists (on Windows also under another letter case).
    $exists = $mode === 'public' || is_file($site . $path);
    $check("internal path blocked: $path", $exists && in_array($r['status'], [403, 404], true) && !$leaks, "status {$r['status']}" . ($exists ? '' : ', file missing'));
}

if ($mode === 'fallback') {
    // Without mod_rewrite there are no image URLs; the static start page still shows that Apache serves the folder.
    $check('static file is served', $get('/public/assets/favicon.svg')['status'] === 200);
    finish();
}

$r = $get('/');
$check('GET / serves the generator', $r['status'] === 200 && str_contains($r['body'], 'Images for developers'), (string) $r['status']);
$check('HTML carries a CSP header (mod_headers)', isset($r['headers']['content-security-policy']) && str_contains($r['headers']['content-security-policy'], "default-src 'self'"), json_encode($r['headers']));
$r = $get('/docs/');
$check('/docs/ works', $r['status'] === 200 && str_contains($r['body'], 'Documentation'));
$check('page headers come with the PHP pages', str_contains($r['headers']['content-security-policy'] ?? '', "default-src 'self'") && ($r['headers']['cache-control'] ?? '') === 'no-cache' && ($r['headers']['referrer-policy'] ?? '') === 'no-referrer', json_encode($r['headers']));
if ($mode === 'root') { // the copy holds an operator's page; the real project is not written to
    $r = $get('/own/privacy.html');
    $check("operator's own page with security headers", $r['status'] === 200 && str_contains($r['body'], 'site-header') && str_contains($r['headers']['content-security-policy'] ?? '', "default-src 'self'"), $r['status'] . ' ' . json_encode($r['headers']));
}
$r = $get('/docs');
$check('/docs redirects to /docs/', in_array($r['status'], [301, 302], true), (string) $r['status']);
$check('static asset served with cache header', ($a = $get('/assets/app.js'))['status'] === 200 && str_contains($a['headers']['cache-control'] ?? '', 'max-age'));

$p = $get('/placeholder/600x400.png');
$check('placeholder PNG via rewrite', $p['status'] === 200 && $p['headers']['content-type'] === 'image/png' && getimagesizefromstring($p['body'])[0] === 600, (string) $p['status']);
$check('second request is a cache HIT', $get('/placeholder/600x400.png')['headers']['x-devimg-cache'] === 'HIT');
$check('conditional request gives 304', $get('/placeholder/600x400.png', ['If-None-Match: ' . $p['headers']['etag']])['status'] === 304);
$check('random photo redirects', ($x = $get('/photo/100x100.jpg'))['status'] === 302 && str_contains($x['headers']['location'], '?id='));
$check('API meta works', json_decode($get('/api/meta')['body'], true)['limits']['step'] === 10);
$check('invalid size is JSON 400', ($e = $get('/placeholder/605x400.png'))['status'] === 400 && str_contains($e['body'], 'invalid_size'));

// Parallel identical requests: exactly one generation
$urls = array_fill(0, 24, $base . '/placeholder/1230x770.png?text=parallel-' . bin2hex(random_bytes(3)));
$same = $urls[0];
$mh = curl_multi_init();
$hs = [];
foreach (array_fill(0, 24, $same) as $u) {
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    curl_multi_add_handle($mh, $ch);
    $hs[] = $ch;
}
do {
    curl_multi_exec($mh, $active);
    curl_multi_select($mh, 0.1);
} while ($active);
$miss = 0;
$valid = 0;
$sizes = [];
foreach ($hs as $ch) {
    $raw = curl_multi_getcontent($ch);
    $hsz = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $body = substr($raw, $hsz);
    $miss += str_contains($raw, 'X-DevImg-Cache: MISS') ? 1 : 0;
    $img = @imagecreatefromstring($body);
    $valid += $img !== false ? 1 : 0;
    $sizes[md5($body)] = true; // hash of the payload, not just its length
    curl_multi_remove_handle($mh, $ch);
}
$check('24 parallel identical requests: all valid images', $valid === 24, "valid $valid");
$check('24 parallel identical requests: exactly one generation (one MISS)', $miss === 1, "misses $miss");
$check('24 parallel identical requests: byte-identical payloads (md5)', count($sizes) === 1, json_encode(array_keys($sizes)));

// Parallel distinct requests respect the slot limit and still deliver
$mh = curl_multi_init();
$hs = [];
for ($i = 0; $i < 20; $i++) {
    $ch = curl_init($base . "/photo/" . (800 + $i * 10) . "x700.jpg?id=forest-a");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
    curl_multi_add_handle($mh, $ch);
    $hs[] = $ch;
}
do {
    curl_multi_exec($mh, $active);
    curl_multi_select($mh, 0.1);
} while ($active);
$ok = 0;
foreach ($hs as $i => $ch) {
    $body = (string) curl_multi_getcontent($ch);
    $info = @getimagesizefromstring($body);
    $expectedWidth = 800 + $i * 10;
    $ok += curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && $info !== false && $info[0] === $expectedWidth && $info[1] === 700 && @imagecreatefromstring($body) !== false ? 1 : 0;
}
curl_multi_close($mh);
$check('20 parallel distinct photo renderings: all decode with the requested size', $ok === 20, "ok $ok");

finish();

/** Stops Apache, reports PHP errors from its log, removes the temporary files and ends the script. */
function finish(): never
{
    global $proc, $dir, $check, $fail;
    proc_terminate($proc);
    proc_close($proc);
    sleep(1);
    $errlog = (string) @file_get_contents($dir . '/error.log');
    $check('Apache error log has no PHP errors', !preg_match('/PHP (Fatal|Warning|Parse|Notice)/', $errlog), substr($errlog, -400));
    if (PHP_OS_FAMILY === 'Windows') {
        // httpd may linger briefly on Windows: kill leftovers belonging to this temp dir
        @exec('wmic process where "commandline like \'%' . str_replace('/', '\\\\', $dir) . '%\'" call terminate 2>NUL');
    }
    TestEnv::removeDir($dir);
    echo $fail === 0 ? "\nAll Apache checks passed.\n" : "\n$fail Apache check(s) failed.\n";
    exit($fail === 0 ? 0 : 1);
}
