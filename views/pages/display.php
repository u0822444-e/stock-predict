<?php
/**
 * views/pages/display.php – waiting-area display (a TV or monitor facing consumers)
 *
 * Opened with a secret key in the address, because a TV cannot sign in:
 *   index.php?page=display&key=...            English announcements
 *   index.php?page=display&key=...&lang=fil   Filipino
 *   index.php?page=display&key=...&lang=both  English, then Filipino
 * The key is created and replaced in Settings. The screen only ever shows queue
 * numbers and line names: no coupon numbers, no staff names, no stock figures.
 *
 * ?json=1 returns the same data for the page to poll every few seconds.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/ReservationService.php';
require_once __DIR__ . '/../../app/services/QueueService.php';

$pdo    = db();
$stored = $pdo ? setting($pdo, 'display_key', '') : '';
$given  = (string) ($_GET['key'] ?? '');

/* Wrong, missing or not-yet-created key: say nothing about why. */
if ($stored === '' || !hash_equals($stored, $given)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not available.';
    return;
}

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$windowCount = min(20, max(1, (int) setting($pdo, 'window_count', '2')));
$hours = [
    'open'  => setting($pdo, 'window_open', '08:00'),
    'close' => setting($pdo, 'window_close', '17:00'),
];

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        echo json_encode(QueueService::snapshot($pdo, $windowCount, $hours));
    } catch (Throwable $ex) {
        error_log('[display] ' . $ex->getMessage());
        http_response_code(503);
        echo json_encode(['error' => 'unavailable']);
    }
    return;
}

$lang = in_array($_GET['lang'] ?? 'en', ['en', 'fil', 'both'], true) ? (string) ($_GET['lang'] ?? 'en') : 'en';
try {
    $initial = QueueService::snapshot($pdo, $windowCount, $hours);
} catch (Throwable $ex) {
    error_log('[display] ' . $ex->getMessage());
    $initial = null;
}
$feed = app_base() . '/index.php?' . http_build_query(['page' => 'display', 'key' => $given, 'json' => 1]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Now serving | NFA</title>
    <link rel="icon" type="image/png" href="<?= e(app_base()) ?>/assets/img/nfa-logo.png">
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/display.css">
</head>
<body class="display" data-feed="<?= e($feed) ?>" data-lang="<?= e($lang) ?>" data-tz="<?= e(date_default_timezone_get()) ?>">

<div id="start-overlay" class="overlay">
    <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="96" height="96">
    <h1>Waiting-area display</h1>
    <button type="button" id="start-btn">Tap here to start</button>
    <p>This turns on the sound and fills the screen. Browsers need one tap before they allow a screen to speak.</p>
</div>

<header class="d-head">
    <div class="d-brand">
        <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="64" height="64">
        <div class="d-title">National Food Authority<span>Rice window</span></div>
    </div>
    <div class="d-clock">
        <div id="clock">--:--</div>
        <div id="date"><?= $initial ? e($initial['date']) : '' ?></div>
    </div>
</header>

<main class="d-main">
    <section id="windows" class="d-windows" aria-live="polite" aria-label="Windows and the numbers they are serving"></section>

    <aside class="d-side">
        <h2>Next in line</h2>
        <ol id="next" class="d-next"></ol>
        <div id="waiting" class="d-waiting"></div>
        <p class="d-note">Please have your coupon and your queue slip ready.</p>
    </aside>
</main>

<footer class="d-foot">
    <span id="state"></span>
    <span id="conn" class="d-conn" hidden>Reconnecting...</span>
    <button type="button" id="mute-btn" class="d-mute" aria-pressed="false">Sound on</button>
</footer>

<script type="application/json" id="initial"><?= json_encode($initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(app_base()) ?>/assets/js/display.js"></script>
</body>
</html>