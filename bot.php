<?php
declare(strict_types=1);

/**
 * WelcomeMate. Command line only, started every minute by cron:
 *     php bot.php           run (exits at once if another copy is running)
 *     php bot.php --now     run without the wait that follows a crash
 *     php bot.php --check   test the settings and exit, without going online
 *     php bot.php --alert   send a test alert to ALERT_USER_ID and exit
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/src/lib.php';
require __DIR__ . '/src/commands.php';
require __DIR__ . '/src/card.php';
require __DIR__ . '/src/extras.php';

use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Interactions\Interaction;
use Discord\WebSockets\Event;
use Discord\WebSockets\Intents;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;

// Longest offline gap for which missed members are still welcomed on return.
const CATCH_UP_SECONDS = 7200;

$storage = __DIR__ . '/storage';
if (!is_dir($storage)) {
    mkdir($storage, 0700, true);
}
ini_set('error_log', $storage . '/php-error.log');

$env = loadEnvFile(__DIR__ . '/.env');
$token = pick($env, ['DISCORD_TOKEN', 'BOT_TOKEN']);
$appId = pick($env, ['DISCORD_APPLICATION_ID', 'APPLICATION_ID']);
$dbName = pick($env, ['DB_DATABASE', 'DB_NAME']);
$dbUser = pick($env, ['DB_USERNAME', 'DB_USER']);

if (in_array('', [$token, $appId, $dbName, $dbUser], true)) {
    fwrite(STDERR, "Discord or database settings are missing from .env\n");
    exit(1);
}

$settings = Settings::mysql(
    pick($env, ['DB_HOST'], 'localhost'),
    pick($env, ['DB_PORT'], '3306'),
    $dbName,
    $dbUser,
    pick($env, ['DB_PASSWORD'])
);

if (in_array('--check', $argv, true)) {
    try {
        echo 'Bot OK: ', discordApi('GET', '/users/@me', $token)['username'], "\n";
        foreach (discordApi('GET', '/users/@me/guilds', $token) as $g) {
            $row = $settings->get($g['id']);
            if ($row && !array_key_exists('birthday_channel_id', $row)) {
                throw new RuntimeException('The database is from an older version. Import upgrade-1.2.sql.');
            }
            discordApi('GET', "/guilds/{$g['id']}/members?limit=1", $token);
            echo "Server OK: {$g['name']}, welcome ", ($row['welcome_enabled'] ?? 0) ? 'on' : 'off',
                ', Manage Roles ', (int) $g['permissions'] & (PERM_ADMIN | PERM_MANAGE_ROLES) ? 'yes' : 'NO', "\n";
        }
        echo 'Picture OK: ', strlen(drawCard('test', 'Test', 1, null)), " bytes\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

$words = words(pick($env, ['LANGUAGE'], 'en'));
$timezone = new DateTimeZone(pick($env, ['TIMEZONE'], 'UTC'));
$birthdayHour = (int) pick($env, ['BIRTHDAY_HOUR'], '10');
$now = fn (): DateTimeImmutable => new DateTimeImmutable('now', $timezone);

// Outage alerts go out as a private message. Extra cron starts send them, so they work while the bot itself is down.
$alertUser = pick($env, ['ALERT_USER_ID']);
$alert = function (string $text) use ($alertUser, $token): bool {
    if ($alertUser === '') {
        return false;
    }
    try {
        $dm = discordApi('POST', '/users/@me/channels', $token, ['recipient_id' => $alertUser]);
        discordApi('POST', "/channels/{$dm['id']}/messages", $token, ['content' => $text]);
        return true;
    } catch (Throwable $e) {
        error_log('Alert not sent: ' . $e->getMessage());
        return false;
    }
};
if (in_array('--alert', $argv, true)) {
    $sent = $alert('✅ WelcomeMate alerts are working. You will get a message here if the bot goes offline.');
    echo $sent ? "Alert sent\n" : "Not sent. Set ALERT_USER_ID to someone who shares a server with the bot and accepts its messages.\n";
    exit($sent ? 0 : 1);
}
$outage = new Outage($storage . '/outage');
$reportOutage = function (State $state) use ($outage, $alert): void {
    $minutes = $outage->due($state->lastAlive(), time());
    if ($minutes !== null && $alert("⚠️ WelcomeMate has been offline for {$minutes} minutes. It keeps retrying by itself. The reason should be in storage/bot-DATE.log.")) {
        $outage->reported($state->lastAlive());
    }
};

// Only one copy at a time. The system releases the lock when the process ends, however it ends.
$lock = fopen($storage . '/bot.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $reportOutage(new State($storage . '/state.json')); // running, but maybe not connected
    exit(0);
}

$state = new State($storage . '/state.json');
if ($state->mustWait(time()) && !in_array('--now', $argv, true)) {
    $reportOutage($state);
    exit(0);
}
$previousAlive = $state->lastAlive();
$state->started(time());

$logger = new Logger('WelcomeMate', [new RotatingFileHandler($storage . '/bot.log', 7, Level::Info)]);

$discord = new Discord([
    'token' => $token,
    'intents' => Intents::getDefaultIntents() | Intents::GUILD_MEMBERS,
    'loadAllMembers' => false,
    'logger' => $logger,
]);

$connection = new Connection(time());
$discord->on('heartbeat-ack', fn () => $connection->seen(time()));

$stop = function (string $why) use ($discord, $state, $logger, $connection): void {
    $logger->info("Stopping: {$why}");
    $state->stopped($connection->lastSeen());
    $discord->close();
};

$loop = $discord->getLoop();
$loop->addPeriodicTimer(30, function () use ($connection, $discord, $logger): void {
    if ($connection->isLost(time())) {
        $logger->error('No answer from Discord for 5 minutes. Leaving, so cron can start a fresh copy.');
        $discord->close();
    }
});
// Many shared hosts kill cron jobs after 30 minutes. Leave cleanly just before that; cron starts the next run.
$runSeconds = (int) pick($env, ['RUN_SECONDS'], '1785');
if ($runSeconds > 0) {
    $loop->addTimer($runSeconds, fn () => $stop('scheduled restart'));
}
if (extension_loaded('pcntl')) {
    $loop->addSignal(SIGTERM, fn () => $stop('asked to stop'));
    $loop->addSignal(SIGINT, fn () => $stop('asked to stop'));
}

$api = fn (string $method, string $path, ?array $payload = null): array => discordApi($method, $path, $token, $payload);
$commands = new Commands($settings, $api);

/** Private reply: only the person who used the command or button sees it, and it pings nobody. */
$reply = fn (Interaction $interaction, string $text) => $interaction->respondWithMessage(
    MessageBuilder::new()->setContent($text)->setAllowedMentions(onlyMention()),
    true
);

/** The welcome message: a ping, then an embed with the text and picture. */
$welcomeMessage = function (Discord $discord, array $row, $guild, array $m) use ($logger): MessageBuilder {
    $name = (string) $guild->name;
    $count = (int) $guild->member_count;
    $template = (string) $row['welcome_message'];
    $embed = (new Embed($discord))
        ->setColor(0xFFB454)
        ->setDescription(fillPlaceholders($template, $m['id'], $m['username'], $name, $count));
    $message = MessageBuilder::new()->setAllowedMentions(onlyMention($m['id']));
    if (str_contains($template, '{user}')) {
        $message->setContent("<@{$m['id']}>"); // a mention inside an embed does not notify
    }
    if ((int) $row['card_enabled'] === 1) {
        try {
            $avatar = fetchAvatar(avatarUrl($m['id'], $m['avatar']));
            $message->addFileFromContent('welcome.png', drawCard(cardName($m['name'], $m['username']), $name, $count, $avatar));
            $embed->setImage('attachment://welcome.png');
        } catch (Throwable $e) {
            $logger->error('Picture failed, sending text only: ' . $e->getMessage());
        }
    }
    return $message->addEmbed($embed);
};

$discord->on('init', function (Discord $discord) use (
    $settings, $state, $logger, $commands, $api, $reply, $welcomeMessage, $appId, $previousAlive, $loop, $connection, $outage, $alert, $words, $now, $birthdayHour
): void {
    $http = $discord->getHttpClient();
    $failed = fn (string $what) => fn (Throwable $e) => $logger->warning("{$what}: " . $e->getMessage());

    $welcome = function ($guild, array $m) use ($discord, $http, $settings, $state, $logger, $welcomeMessage, $failed): void {
        try {
            $row = $settings->get((string) $guild->id);
            if (!$row || !$state->claim((string) $guild->id, $m['id'], $m['joined'])) {
                return;
            }
            if ((int) $row['welcome_enabled'] === 1 && !empty($row['welcome_channel_id'])) {
                $channel = $guild->channels->get('id', (string) $row['welcome_channel_id']);
                if ($channel) {
                    $channel->sendMessage($welcomeMessage($discord, $row, $guild, $m))->then(
                        fn () => $logger->info('Welcomed a member.'),
                        $failed('Welcome failed')
                    );
                } else {
                    $logger->warning('The welcome channel is missing or not accessible.');
                }
            }
            if ($m['bot']) {
                return;
            }
            if (!empty($row['auto_role_id'])) {
                $role = $guild->roles->get('id', (string) $row['auto_role_id']);
                if ($role && !((int) $role->getRawAttributes()['permissions'] & DANGEROUS_PERMS)) {
                    $http->put("guilds/{$guild->id}/members/{$m['id']}/roles/{$role->id}")->then(null, $failed('Automatic role failed'));
                } else {
                    $logger->warning('The automatic role is gone or now has moderator permissions, so it was not given.');
                }
            }
            if (!empty($row['dm_message'])) {
                $text = fillPlaceholders($row['dm_message'], $m['id'], $m['username'], (string) $guild->name, (int) $guild->member_count);
                $http->post('users/@me/channels', ['recipient_id' => $m['id']])
                    ->then(fn ($dm) => $http->post("channels/{$dm->id}/messages", ['content' => $text, 'allowed_mentions' => onlyMention()]))
                    ->then(null, $failed('Private message not delivered'));
            }
        } catch (Throwable $e) {
            $logger->error('Welcome failed: ' . $e->getMessage());
        }
    };

    $discord->on(Event::GUILD_MEMBER_ADD, function ($member) use ($discord, $welcome): void {
        $guild = $discord->guilds->get('id', (string) $member->guild_id);
        if ($guild) {
            $welcome($guild, [
                'id' => (string) $member->id,
                'username' => (string) ($member->user->username ?? 'there'),
                'name' => $member->user->global_name ?? null,
                'avatar' => $member->user->avatar_hash ?? null,
                'bot' => (bool) ($member->user->bot ?? false),
                'joined' => $member->joined_at?->getTimestamp() ?? time(),
            ]);
        }
    });

    $discord->on(Event::GUILD_MEMBER_REMOVE, function ($member) use ($discord, $settings, $http, $logger, $failed): void {
        try {
            $guild = $discord->guilds->get('id', (string) $member->guild_id);
            $row = $guild ? $settings->get((string) $guild->id) : null;
            if (empty($row['goodbye_channel_id'])) {
                return;
            }
            $text = fillPlaceholders(
                $row['goodbye_message'] ?: Settings::DEFAULT_GOODBYE,
                (string) $member->id,
                (string) ($member->user->username ?? 'A member'),
                (string) $guild->name,
                (int) $guild->member_count
            );
            $http->post("channels/{$row['goodbye_channel_id']}/messages", [
                'embeds' => [['description' => $text, 'color' => 0x9AA3B5]],
                'allowed_mentions' => onlyMention(),
            ])->then(null, $failed('Goodbye failed'));
        } catch (Throwable $e) {
            $logger->error('Goodbye failed: ' . $e->getMessage());
        }
    });

    // A server that adds the bot later gets its settings row at once.
    $discord->on(Event::GUILD_CREATE, function ($guild) use ($settings, $logger): void {
        try {
            if (isset($guild->id, $guild->name)) {
                $settings->sync((string) $guild->id, (string) $guild->name);
            }
        } catch (Throwable $e) {
            $logger->error('Server setup failed: ' . $e->getMessage());
        }
    });

    $discord->listenCommand('welcome', function (Interaction $interaction) use ($discord, $settings, $commands, $logger, $reply, $welcomeMessage) {
        try {
            $guild = $discord->guilds->get('id', (string) $interaction->guild_id);
            if (!$guild) {
                return $reply($interaction, '❌ Use this command inside a server.');
            }
            $options = readOptions($interaction->data->options ?? []);
            $user = $interaction->user;

            if ($options['subcommand'] === 'test') {
                $row = $settings->get((string) $guild->id);
                $channel = empty($row['welcome_channel_id']) ? null : $guild->channels->get('id', (string) $row['welcome_channel_id']);
                if (!$channel) {
                    return $reply($interaction, '❌ Choose a channel I can access first, with `/welcome channel`.');
                }
                // Answer first: Discord allows 3 seconds, and the picture may need more.
                $edit = fn (string $text) => $interaction->updateOriginalResponse(MessageBuilder::new()->setContent($text));
                return $interaction->acknowledgeWithResponse(true)
                    ->then(fn () => $channel->sendMessage($welcomeMessage($discord, $row, $guild, [
                        'id' => (string) $user->id,
                        'username' => (string) $user->username,
                        'name' => $user->global_name,
                        'avatar' => $user->avatar_hash,
                    ])))
                    ->then(
                        fn () => $edit("✅ Test message sent to <#{$channel->id}>."
                            . ((int) $row['welcome_enabled'] === 1 ? '' : ' Welcome messages are still **disabled** for new members.')),
                        function (Throwable $e) use ($edit, $logger) {
                            $logger->error('Test message failed: ' . $e->getMessage());
                            return $edit('❌ I could not send there. I need View Channel, Send Messages, Embed Links and Attach Files in that channel.');
                        }
                    );
            }

            return $reply($interaction, $commands->handle([
                'id' => (string) $guild->id,
                'name' => (string) $guild->name,
                'owner' => (string) $guild->owner_id,
                'bot' => (string) $discord->id,
                'count' => (int) $guild->member_count,
            ], (string) $user->id, (string) $user->username, $options));
        } catch (Throwable $e) {
            $logger->error('Command failed: ' . $e->getMessage());
            return $reply($interaction, str_contains($e->getMessage(), 'HTTP 403')
                ? '❌ Discord refused. Check that I can view that channel and send messages with embeds there.'
                : '❌ Something went wrong. The details are in the bot log.');
        }
    });

    $discord->listenCommand($words['birthday'], function (Interaction $interaction) use ($settings, $words, $now, $reply, $logger) {
        try {
            $options = readOptions($interaction->data->options ?? []);
            return $reply($interaction, handleBirthday(
                $settings, $words, (string) $interaction->guild_id, (string) $interaction->user->id, $options, $now()
            ));
        } catch (Throwable $e) {
            $logger->error('Birthday command failed: ' . $e->getMessage());
            return $reply($interaction, '❌');
        }
    });

    $discord->listenCommand($words['pick'], function (Interaction $interaction) use ($discord, $api, $words, $reply, $logger) {
        try {
            $given = [];
            foreach ($interaction->data->options ?? [] as $option) {
                $given[(string) $option->name] = (string) $option->value;
            }
            $guild = $discord->guilds->get('id', (string) $interaction->guild_id);
            $choices = splitChoices($given[$words['choices']] ?? '');
            $people = $choices === [];
            if ($people) {
                // Whoever is in the same voice channel, or else the whole server. Bots are left out.
                $humans = [];
                foreach ($api('GET', "/guilds/{$guild->id}/members?limit=1000") as $m) {
                    if (!($m['user']['bot'] ?? false)) {
                        $humans[] = (string) $m['user']['id'];
                    }
                }
                $voice = [];
                foreach ($guild->voice_states as $state) {
                    $voice[(string) $state->user_id] = (string) $state->channel_id;
                }
                $room = $voice[(string) $interaction->user->id] ?? '';
                $together = $room === '' ? [] : array_values(array_filter($humans, fn (string $id): bool => ($voice[$id] ?? '') === $room));
                $choices = count($together) > 1 ? $together : $humans;
            }
            if (count($choices) < 2) {
                return $reply($interaction, $words['too few']);
            }
            $winner = $choices[random_int(0, count($choices) - 1)];
            $question = trim($given[$words['question']] ?? '');
            return $interaction->respondWithMessage(MessageBuilder::new()
                ->setContent('🎲 ' . ($question === '' ? '' : "{$question}\n") . '👉 ' . ($people ? "<@{$winner}>" : "**{$winner}**"))
                ->setAllowedMentions($people ? onlyMention($winner) : onlyMention()));
        } catch (Throwable $e) {
            $logger->error('Pick failed: ' . $e->getMessage());
            return $reply($interaction, '❌');
        }
    });

    // Birthday greetings, checked every minute.
    $greet = function () use ($discord, $settings, $words, $now, $birthdayHour, $api, $logger): void {
        foreach ($discord->guilds as $guild) {
            $guildId = (string) $guild->id;
            try {
                $row = $settings->get($guildId);
                if (empty($row['birthday_channel_id'])) {
                    continue;
                }
                foreach (birthdaysDue($settings->birthdays($guildId), $now(), $birthdayHour) as $b) {
                    $year = (int) $now()->format('Y');
                    try {
                        $member = $api('GET', "/guilds/{$guildId}/members/{$b['user_id']}");
                    } catch (Throwable $e) {
                        if (str_contains($e->getMessage(), 'HTTP 404')) { // left the server
                            $settings->removeBirthday($guildId, $b['user_id']);
                            continue;
                        }
                        throw $e;
                    }
                    $channel = $guild->channels->get('id', (string) $row['birthday_channel_id']);
                    if (!$channel) {
                        $logger->warning('The birthday channel is missing or not accessible.');
                        break;
                    }
                    $user = $member['user'];
                    $picture = drawPicture(
                        $words['card'],
                        cardName($member['nick'] ?? $user['global_name'] ?? null, $user['username']),
                        dayAndMonth($words, (int) $b['day'], (int) $b['month']),
                        (int) $b['day'],
                        fetchAvatar(avatarUrl($b['user_id'], $user['avatar'] ?? null))
                    );
                    $embed = (new Embed($discord))->setColor(0xFFB454)
                        ->setDescription(str_replace('{user}', "<@{$b['user_id']}>", $words['greeting']))
                        ->setImage('attachment://birthday.png');
                    // Marked first, so a restart cannot send it twice. Undone if sending fails.
                    $settings->birthdayAnnounced($guildId, $b['user_id'], $year);
                    $channel->sendMessage(MessageBuilder::new()->setContent("<@{$b['user_id']}>")
                        ->setAllowedMentions(onlyMention($b['user_id']))
                        ->addFileFromContent('birthday.png', $picture)->addEmbed($embed))->then(
                            fn () => $logger->info('Sent a birthday greeting.'),
                            function (Throwable $e) use ($settings, $logger, $guildId, $b): void {
                                $logger->error('Birthday greeting failed: ' . $e->getMessage());
                                $settings->birthdayAnnounced($guildId, $b['user_id'], (int) $b['last_year']);
                            }
                        );
                }
            } catch (Throwable $e) {
                $logger->error('Birthday check failed: ' . $e->getMessage());
            }
        }
    };
    $loop->addTimer(5, $greet);
    $loop->addPeriodicTimer(60, $greet);

    // Buttons under the rules and role messages. Only this bot's own messages can carry these IDs.
    $discord->on(Event::INTERACTION_CREATE, function (Interaction $interaction) use ($discord, $http, $reply, $logger): void {
        if ((int) $interaction->type !== Interaction::TYPE_MESSAGE_COMPONENT
            || !preg_match('/^wm:(accept|toggle):(\d{15,25})$/', (string) $interaction->data->custom_id, $match)) {
            return;
        }
        try {
            [, $action, $roleId] = $match;
            $guild = $discord->guilds->get('id', (string) $interaction->guild_id);
            $role = $guild?->roles->get('id', $roleId);
            if (!$role || (int) $role->getRawAttributes()['permissions'] & DANGEROUS_PERMS) {
                $reply($interaction, '❌ That role is no longer available.');
                return;
            }
            $has = in_array($roleId, array_map('strval', (array) ($interaction->member->getRawAttributes()['roles'] ?? [])), true);
            if ($has && $action === 'accept') {
                $reply($interaction, '✅ You already accepted the rules.');
                return;
            }
            $path = "guilds/{$guild->id}/members/{$interaction->user->id}/roles/{$roleId}";
            ($has ? $http->delete($path) : $http->put($path))->then(
                fn () => $reply($interaction, match (true) {
                    $action === 'accept' => '✅ Thanks, you are in!',
                    $has => "➖ Removed **{$role->name}**.",
                    default => "➕ Added **{$role->name}**.",
                }),
                function (Throwable $e) use ($reply, $interaction, $logger) {
                    $logger->error('Role button failed: ' . $e->getMessage());
                    return $reply($interaction, '❌ I could not change that role. Please tell an admin.');
                }
            );
        } catch (Throwable $e) {
            $logger->error('Button failed: ' . $e->getMessage());
        }
    });

    try {
        foreach ($discord->guilds as $guild) {
            $settings->sync((string) $guild->id, (string) $guild->name);
        }
        $api('PUT', "/applications/{$appId}/commands", [welcomeCommand(), birthdayCommand($words), pickCommand($words)]);
        $logger->info('Online in ' . count($discord->guilds) . ' server(s), /welcome is registered.');
    } catch (Throwable $e) {
        $logger->error('Setup failed: ' . $e->getMessage());
    }

    // Welcome anyone who joined while the bot was away. Members already welcomed are skipped.
    $catchUp = function (int $since) use ($discord, $api, $welcome, $logger): void {
        foreach ($discord->guilds as $guild) {
            try {
                $after = '0';
                do {
                    $page = $api('GET', "/guilds/{$guild->id}/members?limit=1000&after={$after}");
                    foreach (joinedSince($page, $since) as $m) {
                        $welcome($guild, $m);
                    }
                    $after = (string) (end($page)['user']['id'] ?? '0');
                } while (count($page) === 1000);
            } catch (Throwable $e) {
                $logger->error('Catch-up failed: ' . $e->getMessage());
            }
        }
    };
    if ($previousAlive > 0 && time() - $previousAlive <= CATCH_UP_SECONDS) {
        $catchUp($previousAlive);
    }
    $discord->on('reconnected', function () use ($connection, $catchUp, $logger): void {
        $logger->info('Reconnected, looking for missed members.');
        $catchUp($connection->restored(time()));
    });

    if (($minutes = $outage->ended(time())) !== null) {
        $alert("✅ WelcomeMate is back online after about {$minutes} minutes.");
    }

    $state->alive($connection->lastSeen());
    $loop->addPeriodicTimer(15, fn () => $state->alive($connection->lastSeen()));
});

$discord->run();
