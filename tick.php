<?php
declare(strict_types=1);

/**
 * WelcomeMate without a process that stays open. Cron runs this every minute for a second or two:
 *     php tick.php                   welcome new members, say goodbye, greet birthdays
 *     php tick.php --setup URL       register the commands and send them to URL (interactions.php)
 *     php tick.php --stop            go back to bot.php: commands use its open connection again
 *     php tick.php --check           test the settings and exit
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/src/light.php';
['env' => $env, 'token' => $token, 'storage' => $storage, 'api' => $api, 'log' => $log, 'words' => $words,
    'settings' => $settings, 'now' => $now, 'bot' => $bot] = lightBot(__DIR__);

$option = $argv[1] ?? '';
if ($option !== '') {
    try {
        if ($option === '--setup' && str_starts_with($argv[2] ?? '', 'https://')) {
            $app = $api('GET', '/applications/@me');
            file_put_contents($storage . '/public-key', $app['verify_key']);
            $api('PUT', "/applications/{$app['id']}/commands", [welcomeCommand(), birthdayCommand($words), pickCommand($words)]);
            $api('PATCH', '/applications/@me', ['interactions_endpoint_url' => $argv[2]]); // Discord tests the address first
            echo "Commands registered. Discord now sends them to {$argv[2]}\n";
        } elseif ($option === '--stop') {
            $api('PATCH', '/applications/@me', ['interactions_endpoint_url' => null]);
            echo "Done. Start bot.php to answer commands.\n";
        } elseif ($option === '--check') {
            foreach ($api('GET', '/users/@me/guilds') as $guild) {
                $row = $settings->get($guild['id']);
                if ($row && !array_key_exists('birthday_channel_id', $row)) {
                    throw new RuntimeException('The database is from an older version. Import upgrade-1.2.sql.');
                }
                $api('GET', "/guilds/{$guild['id']}/members?limit=1");
                echo "Server OK: {$guild['name']}\n";
            }
            echo 'Picture OK: ', strlen(drawCard('test', 'Test', 1, null)), " bytes\n";
            echo loadSodium(__DIR__) ? "Signatures OK\n" : throw new RuntimeException('Turn on the PHP sodium extension, or run composer install --no-dev.');
            echo 'Commands go to: ', $api('GET', '/applications/@me')['interactions_endpoint_url'] ?? 'bot.php', "\n";
        } else {
            exit("Unknown option. See the top of tick.php.\n");
        }
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

// The same lock as bot.php, so the two can never run together.
$lock = fopen($storage . '/bot.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$state = new State($storage . '/state.json');
$outage = new Outage($storage . '/outage');
$alert = function (string $text) use ($env, $api): bool {
    $user = pick($env, ['ALERT_USER_ID']);
    if ($user === '') {
        return false;
    }
    try {
        $dm = $api('POST', '/users/@me/channels', ['recipient_id' => $user]);
        $api('POST', "/channels/{$dm['id']}/messages", ['content' => $text]);
        return true;
    } catch (Throwable) {
        return false;
    }
};

try {
    // Only matters on the first run: after a long break, nobody gets a late welcome.
    $since = time() - $state->lastAlive() <= 7200 ? $state->lastAlive() : 0;
    $bot->tick($now, (int) pick($env, ['BIRTHDAY_HOUR'], '10'), $since);
    $state->stopped(time());
    if (($minutes = $outage->ended(time())) !== null) {
        $alert("✅ WelcomeMate is working again after about {$minutes} minutes.");
    }
} catch (Throwable $e) {
    $log('ERROR', 'Run failed: ' . $e->getMessage());
    $minutes = $outage->due($state->lastAlive(), time());
    if ($minutes !== null && $alert("⚠️ WelcomeMate has been failing for {$minutes} minutes. It keeps retrying. The reason is in storage/bot-DATE.log.")) {
        $outage->reported($state->lastAlive());
    }
    exit(1);
}
