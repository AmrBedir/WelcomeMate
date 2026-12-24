<?php
declare(strict_types=1);

/** Web address that receives commands and buttons from Discord. Used together with tick.php. */

require __DIR__ . '/src/light.php';

$body = (string) file_get_contents('php://input');
$signature = (string) ($_SERVER['HTTP_X_SIGNATURE_ED25519'] ?? '');
$timestamp = (string) ($_SERVER['HTTP_X_SIGNATURE_TIMESTAMP'] ?? '');
$key = trim((string) @file_get_contents(__DIR__ . '/storage/public-key'));

if (!loadSodium(__DIR__) || !signedByDiscord($body, $signature, $timestamp, $key, time())) {
    http_response_code(401);
    exit('invalid request signature');
}

['bot' => $bot, 'api' => $api, 'log' => $log, 'now' => $now] = lightBot(__DIR__);
try {
    [$first, $work] = $bot->answer($body, $now);
} catch (Throwable $e) {
    $log('ERROR', 'Request failed: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

ignore_user_abort(true);
$answer = json_encode($first, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
header('Content-Type: application/json');
header('Content-Length: ' . strlen($answer));
echo $answer;
if ($work === null) {
    exit;
}

// Send the first answer now, then finish the work and fill in the final message.
if (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} elseif (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}
$message = $work();
$request = json_decode($body, true);
$path = "/webhooks/{$request['application_id']}/{$request['token']}/messages/@original";
for ($try = 1; $try <= 3; $try++) {
    try {
        $api('PATCH', $path, $message);
        break;
    } catch (Throwable $e) {
        if ($try === 3) {
            $log('ERROR', 'Reply failed: ' . preg_replace('/[\w-]{40,}/', '...', $e->getMessage()));
        }
        usleep(400000); // the first answer may not have reached Discord yet
    }
}
