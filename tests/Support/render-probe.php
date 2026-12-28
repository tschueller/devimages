<?php
declare(strict_types=1);

/**
 * Test helper, run in a separate PHP process against any copy of the application (checkout, CRLF copy, unpacked
 * release package): php render-probe.php <app root> <request URI>
 * Prints the real response as JSON: status, content type and the text arrangement of the delivered image.
 * It deliberately uses nothing from the test suite, so it also runs inside an unpacked package.
 */

use Tschueller\DevImages\App;
use Tschueller\DevImages\Http\Request;

[$script, $root, $uri] = $argv + [null, null, null];
require $root . '/src/autoload.php';

$path = (string) parse_url($uri, PHP_URL_PATH);
parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
$response = App::create($root)->handle(new Request('GET', $path, $query, $uri, [], '127.0.0.1', 'localhost'));

$body = $response->body;
if ($body === null && is_resource($response->stream)) {
    $body = stream_get_contents($response->stream);
    $response->close();
}
$out = ['status' => $response->status, 'type' => $response->headers['Content-Type'] ?? ''];

if (str_starts_with($out['type'], 'image/svg')) {
    // One <text> element per visible line; the y values are the baselines.
    preg_match_all('/<text [^>]*y="([\d.]+)"[^>]*>([^<]*)<\/text>/', (string) $body, $m);
    $out['lines'] = $m[2];
    $out['baselines'] = array_map('floatval', $m[1]);
    $out['paths'] = substr_count((string) $body, '<path ');
} elseif (str_starts_with($out['type'], 'image/')) {
    // Number of separate horizontal bands of text pixels (rows that differ from the background colour).
    $img = imagecreatefromstring((string) $body);
    $bg = imagecolorat($img, 1, 1);
    $bands = 0;
    $inBand = false;
    for ($y = 0, $h = imagesy($img); $y < $h; $y++) {
        $ink = false;
        for ($x = 0, $w = imagesx($img); $x < $w; $x++) {
            if (imagecolorat($img, $x, $y) !== $bg) {
                $ink = true;
                break;
            }
        }
        if ($ink && !$inBand) {
            $bands++;
        }
        $inBand = $ink;
    }
    $out['bands'] = $bands;
}
echo json_encode($out);
