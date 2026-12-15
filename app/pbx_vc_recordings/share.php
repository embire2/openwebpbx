<?php
/** An expiring bearer link. The recording directory itself is outside the web root. */

try {
    $no_session = true;
    require dirname(__DIR__, 2) . '/resources/require.php';
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header("Content-Security-Policy: default-src 'none'; media-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $token = $_GET['token'] ?? '';
    $recording = in_array($method, ['GET', 'HEAD'], true) && is_string($token) && pbx_vc_recordings::ready($database->db)
        ? pbx_vc_recordings::shared($database->db, $token) : null;
    if (!$recording) {
        http_response_code(404);
        echo 'This recording is unavailable or has expired.';
        return;
    }
    if (($_GET['audio'] ?? '') === '1') {
        pbx_vc_recordings::stream(...$recording);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
} catch (Throwable) {
    http_response_code(404);
    echo 'This recording is unavailable or has expired.';
    return;
}
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Voice &amp; Chat recording</title>
<style>
body { font: 1rem system-ui, sans-serif; margin: 4rem auto; max-width: 32rem; padding: 0 1.5rem; }
audio { width: 100%; }
</style>
<h1>Voice &amp; Chat recording</h1>
<audio controls preload="metadata" src="?token=<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>&amp;audio=1"></audio>
</html>
