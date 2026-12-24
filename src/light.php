<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/commands.php';
require_once __DIR__ . '/card.php';
require_once __DIR__ . '/extras.php';

/** Send a message with one PNG. The embed shows it as attachment://picture.png */
function discordUpload(string $path, string $token, array $payload, string $png): void
{
    $ch = curl_init('https://discord.com/api/v10' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bot ' . $token, 'User-Agent: DiscordBot (https://github.com/AmrBedir/WelcomeMate, 1.3)'],
        CURLOPT_POSTFIELDS => [
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'files[0]' => new CURLStringFile($png, 'picture.png', 'image/png'),
        ],
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("Discord HTTP {$status}: " . (json_decode((string) $body, true)['message'] ?? curl_error($ch)));
    }
}

/** One log file a day, kept for a week. */
function writeLog(string $folder, string $level, string $text): void
{
    $file = $folder . '/bot-' . gmdate('Y-m-d') . '.log';
    if (!is_file($file)) {
        foreach (glob($folder . '/bot-*.log') ?: [] as $old) {
            if (filemtime($old) < time() - 7 * 86400) {
                unlink($old);
            }
        }
    }
    file_put_contents($file, '[' . gmdate('Y-m-d H:i:s') . "] {$level}: {$text}\n", FILE_APPEND | LOCK_EX);
}

/** Use the sodium extension, or the Composer package that does the same in plain PHP. */
function loadSodium(string $root): bool
{
    if (!function_exists('sodium_crypto_sign_verify_detached') && is_file($root . '/vendor/autoload.php')) {
        require_once $root . '/vendor/autoload.php';
    }
    return function_exists('sodium_crypto_sign_verify_detached');
}

/** Only Discord can sign a request with the private key that matches $key. Old requests are refused too. */
function signedByDiscord(string $body, string $signature, string $timestamp, string $key, int $now): bool
{
    if (!preg_match('/^[0-9a-f]{128}$/iD', $signature) || !preg_match('/^[0-9a-f]{64}$/iD', $key)
        || !ctype_digit($timestamp) || abs($now - (int) $timestamp) > 300) {
        return false;
    }
    try {
        return sodium_crypto_sign_verify_detached((string) hex2bin($signature), $timestamp . $body, (string) hex2bin($key));
    } catch (SodiumException) {
        return false; // the plain PHP version throws on some forged signatures
    }
}

/** The bot's own user ID is the first part of its token. */
function botId(string $token): string
{
    return (string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/'));
}

/**
 * WelcomeMate without a connection that stays open. tick() runs for a moment every minute
 * and compares the member list with the last one. answer() handles commands and buttons,
 * which Discord sends to a web address.
 */
class LightBot
{
    /**
     * @param Closure(string, string, ?array=): array $api
     * @param Closure(string, array, string): void $upload path, message, PNG
     * @param Closure(string, string): void $log level, text
     */
    public function __construct(
        private Settings $settings,
        private Closure $api,
        private Closure $upload,
        private Closure $log,
        private array $words,
        private string $botId,
        private string $folder,
    ) {
    }

    private function try(string $what, Closure $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            ($this->log)('ERROR', "{$what}: " . $e->getMessage());
        }
    }

    private function file(string $guildId): string
    {
        return "{$this->folder}/members-{$guildId}.json";
    }

    /** Members seen by the last tick: ID => name, join time and whether it is a bot. Null before the first one. */
    public function known(string $guildId): ?array
    {
        $file = $this->file($guildId);
        $saved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($saved) ? $saved : null;
    }

    private function remember(string $guildId, array $members): void
    {
        $file = $this->file($guildId);
        file_put_contents("{$file}.tmp", json_encode($members, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        rename("{$file}.tmp", $file);
    }

    private function members(string $guildId): array
    {
        $all = [];
        $after = '0';
        do {
            $page = ($this->api)('GET', "/guilds/{$guildId}/members?limit=1000&after={$after}");
            array_push($all, ...$page);
            $after = (string) (end($page)['user']['id'] ?? '0');
        } while (count($page) === 1000);
        if ($all === []) {
            throw new RuntimeException('Discord returned an empty member list.');
        }
        return $all;
    }

    /** @param int $since on the very first tick, only members who joined after this are welcomed */
    public function tick(DateTimeImmutable $now, int $birthdayHour, int $since): void
    {
        foreach (($this->api)('GET', '/users/@me/guilds') as $guild) {
            $guildId = (string) $guild['id'];
            $members = $this->members($guildId);
            $this->settings->sync($guildId, (string) $guild['name']);
            $row = $this->settings->get($guildId);

            $current = [];
            foreach ($members as $m) {
                $current[(string) $m['user']['id']] = [
                    'name' => (string) $m['user']['username'],
                    'joined' => (int) strtotime((string) $m['joined_at']),
                    'bot' => (bool) ($m['user']['bot'] ?? false),
                ];
            }
            $before = $this->known($guildId);
            // Saved before anything is sent, so a crash cannot welcome someone twice.
            if ($before !== $current) {
                $this->remember($guildId, $current);
            }

            $count = count($current);
            foreach (joinedSince($members, 0) as $m) {
                $new = $before === null
                    ? $since > 0 && $m['joined'] > $since
                    : ($before[$m['id']]['joined'] ?? null) !== $m['joined'];
                if ($new) {
                    $this->welcome($row, $guildId, (string) $guild['name'], $count, $m);
                }
            }
            foreach (array_diff_key($before ?? [], $current) as $id => $gone) {
                $this->goodbye($row, (string) $guild['name'], $count, (string) $id, $gone['name']);
            }
            $this->try('Birthday check failed', fn () => $this->greetBirthdays($row, $guildId, $members, $now, $birthdayHour));
        }
    }

    /** Send the welcome message to its channel. Falls back to text when the picture fails. */
    public function sendWelcome(array $row, string $guildName, int $count, array $m): void
    {
        $template = (string) $row['welcome_message'];
        $message = [
            'embeds' => [['color' => 0xFFB454, 'description' => fillPlaceholders($template, $m['id'], $m['username'], $guildName, $count)]],
            'allowed_mentions' => onlyMention($m['id']),
        ];
        if (str_contains($template, '{user}')) {
            $message['content'] = "<@{$m['id']}>"; // a mention inside an embed does not notify
        }
        $png = null;
        if ((int) $row['card_enabled'] === 1) {
            $this->try('Picture failed, sending text only', function () use (&$png, $m, $guildName, $count): void {
                $png = drawCard(cardName($m['name'], $m['username']), $guildName, $count, fetchAvatar(avatarUrl($m['id'], $m['avatar'])));
            });
        }
        $this->send((string) $row['welcome_channel_id'], $message, $png);
    }

    private function send(string $channelId, array $message, ?string $png): void
    {
        if ($png === null) {
            ($this->api)('POST', "/channels/{$channelId}/messages", $message);
            return;
        }
        $message['embeds'][0]['image'] = ['url' => 'attachment://picture.png'];
        ($this->upload)("/channels/{$channelId}/messages", $message, $png);
    }

    private function welcome(array $row, string $guildId, string $guildName, int $count, array $m): void
    {
        if ((int) $row['welcome_enabled'] === 1 && !empty($row['welcome_channel_id'])) {
            $this->try('Welcome failed', function () use ($row, $guildName, $count, $m): void {
                $this->sendWelcome($row, $guildName, $count, $m);
                ($this->log)('INFO', 'Welcomed a member.');
            });
        }
        if ($m['bot']) {
            return;
        }
        if (!empty($row['auto_role_id'])) {
            $this->try('Automatic role failed', function () use ($row, $guildId, $m): void {
                if ($this->safeRole($guildId, (string) $row['auto_role_id']) === null) {
                    throw new RuntimeException('The role is gone or now has moderator permissions.');
                }
                ($this->api)('PUT', "/guilds/{$guildId}/members/{$m['id']}/roles/{$row['auto_role_id']}");
            });
        }
        if (!empty($row['dm_message'])) {
            $this->try('Private message not delivered', function () use ($row, $guildName, $count, $m): void {
                $dm = ($this->api)('POST', '/users/@me/channels', ['recipient_id' => $m['id']]);
                $this->send((string) $dm['id'], [
                    'content' => fillPlaceholders($row['dm_message'], $m['id'], $m['username'], $guildName, $count),
                    'allowed_mentions' => onlyMention(),
                ], null);
            });
        }
    }

    private function goodbye(array $row, string $guildName, int $count, string $userId, string $username): void
    {
        if (empty($row['goodbye_channel_id'])) {
            return;
        }
        $this->try('Goodbye failed', fn () => $this->send((string) $row['goodbye_channel_id'], [
            'embeds' => [[
                'color' => 0x9AA3B5,
                'description' => fillPlaceholders($row['goodbye_message'] ?: Settings::DEFAULT_GOODBYE, $userId, $username, $guildName, $count),
            ]],
            'allowed_mentions' => onlyMention(),
        ], null));
    }

    private function greetBirthdays(array $row, string $guildId, array $members, DateTimeImmutable $now, int $hour): void
    {
        if (empty($row['birthday_channel_id'])) {
            return;
        }
        $byId = [];
        foreach ($members as $m) {
            $byId[(string) $m['user']['id']] = $m;
        }
        foreach (birthdaysDue($this->settings->birthdays($guildId), $now, $hour) as $b) {
            $id = (string) $b['user_id'];
            if (!isset($byId[$id])) { // left the server
                $this->settings->removeBirthday($guildId, $id);
                continue;
            }
            $user = $byId[$id]['user'];
            $png = drawPicture(
                $this->words['card'],
                cardName($byId[$id]['nick'] ?? $user['global_name'] ?? null, (string) $user['username']),
                dayAndMonth($this->words, (int) $b['day'], (int) $b['month']),
                (int) $b['day'],
                fetchAvatar(avatarUrl($id, $user['avatar'] ?? null))
            );
            // Marked first, so a crash cannot send it twice. Undone if sending fails.
            $this->settings->birthdayAnnounced($guildId, $id, (int) $now->format('Y'));
            try {
                $this->send((string) $row['birthday_channel_id'], [
                    'content' => "<@{$id}>",
                    'embeds' => [['color' => 0xFFB454, 'description' => str_replace('{user}', "<@{$id}>", $this->words['greeting'])]],
                    'allowed_mentions' => onlyMention($id),
                ], $png);
                ($this->log)('INFO', 'Sent a birthday greeting.');
            } catch (Throwable $e) {
                $this->settings->birthdayAnnounced($guildId, $id, (int) $b['last_year']);
                throw $e;
            }
        }
    }

    /** The role, or null when it is gone or too powerful to hand out. */
    private function safeRole(string $guildId, string $roleId): ?array
    {
        $role = array_column(($this->api)('GET', "/guilds/{$guildId}/roles"), null, 'id')[$roleId] ?? null;
        return $role === null || (int) $role['permissions'] & DANGEROUS_PERMS ? null : $role;
    }

    /**
     * Answer one command or button press. Discord allows 3 seconds, so slow work is returned
     * as a function to run after the first answer has been sent.
     *
     * @return array{0: array, 1: ?Closure(): array} first answer, then the work that makes the final message
     */
    public function answer(string $json, DateTimeImmutable $now): array
    {
        $body = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $private = fn (string $text): array => ['content' => $text, 'flags' => 64, 'allowed_mentions' => onlyMention()];
        $guildId = (string) ($body['guild_id'] ?? '');
        $user = $body['member']['user'] ?? null;
        if (($body['type'] ?? 0) === 1) {
            return [['type' => 1], null];
        }
        if ($guildId === '' || $user === null) {
            return [['type' => 4, 'data' => $private('❌ Use this inside a server.')], null];
        }
        $later = fn (Closure $work, bool $public = false): array => [
            ['type' => 5, 'data' => $public ? new stdClass() : ['flags' => 64]],
            function () use ($work): array {
                try {
                    return $work();
                } catch (Throwable $e) {
                    ($this->log)('ERROR', 'Command failed: ' . $e->getMessage());
                    return ['content' => str_contains($e->getMessage(), 'HTTP 403')
                        ? '❌ Discord refused. Check my permissions in that channel, and that my role is above the roles I give.'
                        : '❌ Something went wrong. The details are in the bot log.'];
                }
            },
        ];
        $text = fn (string $t): array => ['content' => $t, 'allowed_mentions' => onlyMention()];

        if ($body['type'] === 3) {
            return $later(fn (): array => $text($this->button($guildId, $body)));
        }

        $name = $body['data']['name'];
        $rawOptions = json_decode($json)->data->options ?? [];
        if ($name === 'welcome') {
            return $later(fn (): array => $text($this->welcomeCommand($guildId, $user, readOptions($rawOptions))));
        }
        if ($name === $this->words['birthday']) {
            return $later(fn (): array => $text(
                handleBirthday($this->settings, $this->words, $guildId, (string) $user['id'], readOptions($rawOptions), $now)
            ));
        }
        if ($name === $this->words['pick']) {
            $given = array_column($body['data']['options'] ?? [], 'value', 'name');
            $question = trim((string) ($given[$this->words['question']] ?? ''));
            $choices = splitChoices((string) ($given[$this->words['choices']] ?? ''));
            $line = fn (string $winner): string => '🎲 ' . ($question === '' ? '' : "{$question}\n") . "👉 {$winner}";
            if ($choices !== []) {
                return [['type' => 4, 'data' => count($choices) < 2
                    ? $private($this->words['too few'])
                    : $text($line('**' . $choices[random_int(0, count($choices) - 1)] . '**'))], null];
            }
            return $later(function () use ($guildId, $user, $line, $text): array {
                $people = $this->peopleToPick($guildId, (string) $user['id']);
                if (count($people) < 2) {
                    return $text($this->words['too few']);
                }
                $winner = $people[random_int(0, count($people) - 1)];
                return ['content' => $line("<@{$winner}>"), 'allowed_mentions' => onlyMention($winner)];
            }, true);
        }
        return [['type' => 4, 'data' => $private('❌')], null];
    }

    /** People in the same voice channel, or else everyone. Bots are left out. */
    private function peopleToPick(string $guildId, string $userId): array
    {
        $members = $this->known($guildId) ?? [];
        $people = array_map('strval', array_keys(array_filter($members, fn (array $m): bool => !$m['bot'])));
        $room = function (string $id) use ($guildId): ?string {
            try {
                return ($this->api)('GET', "/guilds/{$guildId}/voice-states/{$id}")['channel_id'] ?? null;
            } catch (Throwable) {
                return null; // not in a voice channel
            }
        };
        // One request per member, so only small servers get the voice check.
        $mine = count($people) <= 25 ? $room($userId) : null;
        if ($mine !== null) {
            $together = array_values(array_filter($people, fn (string $id): bool => $id === $userId || $room($id) === $mine));
            if (count($together) > 1) {
                return $together;
            }
        }
        return $people;
    }

    private function welcomeCommand(string $guildId, array $user, array $options): string
    {
        $guild = ($this->api)('GET', "/guilds/{$guildId}?with_counts=true");
        $count = count($this->known($guildId) ?? []) ?: (int) $guild['approximate_member_count'];
        if ($options['subcommand'] === 'test') {
            $row = $this->settings->get($guildId);
            if (empty($row['welcome_channel_id'])) {
                return '❌ Choose a channel first, with `/welcome channel`.';
            }
            $this->sendWelcome($row, (string) $guild['name'], $count, [
                'id' => (string) $user['id'],
                'username' => (string) $user['username'],
                'name' => $user['global_name'] ?? null,
                'avatar' => $user['avatar'] ?? null,
            ]);
            return "✅ Test message sent to <#{$row['welcome_channel_id']}>."
                . ((int) $row['welcome_enabled'] === 1 ? '' : ' Welcome messages are still **disabled** for new members.');
        }
        return (new Commands($this->settings, $this->api))->handle([
            'id' => $guildId,
            'name' => (string) $guild['name'],
            'owner' => (string) $guild['owner_id'],
            'bot' => $this->botId,
            'count' => $count,
        ], (string) $user['id'], (string) $user['username'], $options);
    }

    private function button(string $guildId, array $body): string
    {
        if (!preg_match('/^wm:(accept|toggle):(\d{15,25})$/', (string) $body['data']['custom_id'], $match)) {
            return '❌';
        }
        [, $action, $roleId] = $match;
        $role = $this->safeRole($guildId, $roleId);
        if ($role === null) {
            return '❌ That role is no longer available.';
        }
        $has = in_array($roleId, $body['member']['roles'] ?? [], true);
        if ($has && $action === 'accept') {
            return '✅ You already accepted the rules.';
        }
        ($this->api)($has ? 'DELETE' : 'PUT', "/guilds/{$guildId}/members/{$body['member']['user']['id']}/roles/{$roleId}");
        return match (true) {
            $action === 'accept' => '✅ Thanks, you are in!',
            $has => "➖ Removed **{$role['name']}**.",
            default => "➕ Added **{$role['name']}**.",
        };
    }
}

/** Everything tick.php and interactions.php share. */
function lightBot(string $root): array
{
    $storage = $root . '/storage';
    if (!is_dir($storage)) {
        mkdir($storage, 0700, true);
    }
    ini_set('error_log', $storage . '/php-error.log');
    $env = loadEnvFile($root . '/.env');
    $token = pick($env, ['DISCORD_TOKEN', 'BOT_TOKEN']);
    $settings = Settings::mysql(
        pick($env, ['DB_HOST'], 'localhost'),
        pick($env, ['DB_PORT'], '3306'),
        pick($env, ['DB_DATABASE', 'DB_NAME']),
        pick($env, ['DB_USERNAME', 'DB_USER']),
        pick($env, ['DB_PASSWORD'])
    );
    $api = fn (string $method, string $path, ?array $payload = null): array => discordApi($method, $path, $token, $payload);
    $log = fn (string $level, string $text) => writeLog($storage, $level, $text);
    $words = words(pick($env, ['LANGUAGE'], 'en'));
    return [
        'env' => $env,
        'token' => $token,
        'storage' => $storage,
        'api' => $api,
        'log' => $log,
        'words' => $words,
        'settings' => $settings,
        'now' => new DateTimeImmutable('now', new DateTimeZone(pick($env, ['TIMEZONE'], 'UTC'))),
        'bot' => new LightBot(
            $settings,
            $api,
            fn (string $path, array $message, string $png) => discordUpload($path, $token, $message, $png),
            $log,
            $words,
            botId($token),
            $storage
        ),
    ];
}
