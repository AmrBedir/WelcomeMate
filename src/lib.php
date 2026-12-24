<?php
declare(strict_types=1);

/** Helpers for WelcomeMate. Nothing in this file talks to Discord or runs on load. */

function loadEnvFile(string $file): array
{
    $values = [];
    foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (preg_match('/^(["\'])(.*)\1$/', $value, $m)) {
            $value = $m[2];
        }
        $values[$key] = $value;
    }
    return $values;
}

/** First non-empty value among several key names. */
function pick(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (($env[$key] ?? '') !== '') {
            return $env[$key];
        }
    }
    return $default;
}

/**
 * Settings storage. Shared hosts often close idle MySQL connections within seconds,
 * so every call opens its own short connection instead of keeping one alive.
 */
class Settings
{
    public const DEFAULT_MESSAGE = '👋 Welcome {user} to **{server}**!';
    public const DEFAULT_GOODBYE = '**{username}** left the server.';
    private const FIELDS = [
        'welcome_enabled', 'welcome_channel_id', 'welcome_message', 'card_enabled',
        'auto_role_id', 'goodbye_channel_id', 'goodbye_message', 'dm_message',
        'birthday_channel_id',
    ];

    /** @param Closure(): PDO $connect */
    public function __construct(private Closure $connect)
    {
    }

    public static function mysql(string $host, string $port, string $name, string $user, string $pass): self
    {
        return new self(fn (): PDO => new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]
        ));
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $stmt = ($this->connect)()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function get(string $guildId): ?array
    {
        return $this->run('SELECT * FROM guild_settings WHERE guild_id = ?', [$guildId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Create the row if it is missing and keep the server name current. */
    public function sync(string $guildId, string $guildName): void
    {
        $row = $this->get($guildId);
        if ($row === null) {
            $this->run(
                'INSERT INTO guild_settings (guild_id, guild_name, welcome_enabled, welcome_message) VALUES (?, ?, 0, ?)',
                [$guildId, $guildName, self::DEFAULT_MESSAGE]
            );
        } elseif ($row['guild_name'] !== $guildName) {
            $this->run('UPDATE guild_settings SET guild_name = ? WHERE guild_id = ?', [$guildName, $guildId]);
        }
    }

    public function set(string $guildId, string $field, ?string $value): void
    {
        if (!in_array($field, self::FIELDS, true)) {
            throw new InvalidArgumentException('Invalid setting field.');
        }
        $this->run("UPDATE guild_settings SET {$field} = ? WHERE guild_id = ?", [$value, $guildId]);
    }

    /** All birthdays saved in one server. */
    public function birthdays(string $guildId): array
    {
        return $this->run('SELECT * FROM birthdays WHERE guild_id = ?', [$guildId])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Changing the date keeps last_year, so nobody gets two greetings in one year. */
    public function saveBirthday(string $guildId, string $userId, int $day, int $month): void
    {
        $known = array_column($this->birthdays($guildId), null, 'user_id');
        if (isset($known[$userId])) {
            $this->run('UPDATE birthdays SET day = ?, month = ? WHERE guild_id = ? AND user_id = ?', [$day, $month, $guildId, $userId]);
        } else {
            $this->run('INSERT INTO birthdays (guild_id, user_id, day, month, last_year) VALUES (?, ?, ?, ?, 0)', [$guildId, $userId, $day, $month]);
        }
    }

    public function removeBirthday(string $guildId, string $userId): void
    {
        $this->run('DELETE FROM birthdays WHERE guild_id = ? AND user_id = ?', [$guildId, $userId]);
    }

    public function birthdayAnnounced(string $guildId, string $userId, int $year): void
    {
        $this->run('UPDATE birthdays SET last_year = ? WHERE guild_id = ? AND user_id = ?', [$year, $guildId, $userId]);
    }
}

/** Remembers when the bot was last alive and who was already welcomed, across restarts. */
class State
{
    private array $data = ['started' => 0, 'alive' => 0, 'clean' => true, 'welcomed' => []];

    public function __construct(private string $file)
    {
        $saved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($saved)) {
            $this->data = array_merge($this->data, $saved);
        }
    }

    public function lastAlive(): int
    {
        return (int) $this->data['alive'];
    }

    /** After a crash, wait 5 minutes from the last start: Discord limits logins per day. */
    public function mustWait(int $now): bool
    {
        return !$this->data['clean'] && $now - (int) $this->data['started'] < 300;
    }

    public function started(int $now): void
    {
        $this->data['started'] = $now;
        $this->data['clean'] = false;
        $this->save();
    }

    public function alive(int $now): void
    {
        $this->data['alive'] = $now;
        $this->save();
    }

    public function stopped(int $now): void
    {
        $this->data['clean'] = true;
        $this->alive($now);
    }

    /** True the first time this join is seen, false for a repeat. */
    public function claim(string $guildId, string $userId, int $joinedAt): bool
    {
        // Hashed, so the file holds no readable member IDs.
        $key = substr(hash('sha256', "{$guildId}:{$userId}@{$joinedAt}"), 0, 20);
        if (in_array($key, $this->data['welcomed'], true)) {
            return false;
        }
        $this->data['welcomed'][] = $key;
        $this->data['welcomed'] = array_slice($this->data['welcomed'], -200);
        $this->save();
        return true;
    }

    private function save(): void
    {
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, json_encode($this->data));
        rename($tmp, $this->file);
    }
}

/** Tracks the live connection, so joins missed while it was down can be found afterwards. */
class Connection
{
    private int $seen;
    private ?int $gapStart = null;

    public function __construct(int $now)
    {
        $this->seen = $now;
    }

    /** Discord answered a heartbeat, which happens about every 41 seconds. */
    public function seen(int $now): void
    {
        if ($now - $this->seen > 90) {
            $this->gapStart ??= $this->seen;
        }
        $this->seen = $now;
    }

    public function lastSeen(): int
    {
        return $this->gapStart ?? $this->seen;
    }

    /** Back online: the time to look for missed joins from. Overlap is fine, repeats are filtered. */
    public function restored(int $now): int
    {
        $from = $this->lastSeen() - 120;
        $this->gapStart = null;
        $this->seen = $now;
        return $from;
    }

    public function isLost(int $now): bool
    {
        return $now - $this->seen > 300;
    }
}

/** Decides when to report an outage: once when it starts, once when it ends. */
class Outage
{
    public const AFTER_SECONDS = 180;

    public function __construct(private string $file)
    {
    }

    /** Minutes offline when a report is due, else null. */
    public function due(int $lastAlive, int $now): ?int
    {
        return $lastAlive > 0 && $now - $lastAlive > self::AFTER_SECONDS && !is_file($this->file)
            ? intdiv($now - $lastAlive, 60)
            : null;
    }

    public function reported(int $lastAlive): void
    {
        file_put_contents($this->file, (string) $lastAlive);
    }

    /** Minutes the reported outage lasted, or null when none was reported. */
    public function ended(int $now): ?int
    {
        if (!is_file($this->file)) {
            return null;
        }
        $minutes = intdiv($now - (int) file_get_contents($this->file), 60);
        unlink($this->file);
        return $minutes;
    }
}

function fillPlaceholders(string $message, string $userId, string $username, string $serverName, int $count): string
{
    return strtr($message, [
        '{user}' => "<@{$userId}>",
        '{username}' => (string) preg_replace('/([\\\\*_~`|>#])/', '\\\\$1', $username),
        '{server}' => $serverName,
        '{count}' => (string) $count,
    ]);
}

/** Slash commands have no line breaks, so a typed \n becomes one. */
function typedText(mixed $text): string
{
    return trim(str_replace('\\n', "\n", (string) $text));
}

/** Discord's own avatar address, or null when the member has none. */
function avatarUrl(string $userId, ?string $hash): ?string
{
    return ctype_digit($userId) && preg_match('/^(a_)?[0-9a-f]{32}$/', (string) $hash)
        ? "https://cdn.discordapp.com/avatars/{$userId}/{$hash}.png?size=256"
        : null;
}

function fetchAvatar(?string $url): ?string
{
    if ($url === null) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 2]);
    $bytes = curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && is_string($bytes) ? $bytes : null;
}

/** Only the given user can be pinged: never @everyone, @here or a role. */
function onlyMention(string ...$userIds): array
{
    return ['parse' => [], 'users' => $userIds];
}

/** Members from Discord's REST list who joined after $since, oldest first. */
function joinedSince(array $members, int $since): array
{
    $found = [];
    foreach ($members as $member) {
        $joined = strtotime((string) ($member['joined_at'] ?? ''));
        if ($joined !== false && $joined > $since && isset($member['user']['id'])) {
            $found[] = [
                'id' => (string) $member['user']['id'],
                'username' => (string) ($member['user']['username'] ?? 'there'),
                'name' => $member['user']['global_name'] ?? null,
                'avatar' => $member['user']['avatar'] ?? null,
                'bot' => (bool) ($member['user']['bot'] ?? false),
                'joined' => $joined,
            ];
        }
    }
    usort($found, fn (array $a, array $b): int => $a['joined'] <=> $b['joined']);
    return $found;
}

/** Turn "/welcome channel channel:#x" into ['subcommand' => 'channel', 'channel' => 'x']. */
function readOptions(iterable $options): array
{
    foreach ($options as $sub) {
        $result = ['subcommand' => (string) $sub->name];
        foreach ($sub->options ?? [] as $option) {
            $result[(string) $option->name] = $option->value ?? null;
        }
        return $result;
    }
    return ['subcommand' => 'setup'];
}

function welcomeCommand(): array
{
    $sub = fn (string $name, string $description, array $options = []): array =>
        ['name' => $name, 'description' => $description, 'type' => 1, 'options' => $options];

    return [
        'name' => 'welcome',
        'description' => 'Configure WelcomeMate welcome messages',
        'type' => 1,
        'default_member_permissions' => '32', // Manage Server
        'contexts' => [0], // servers only, not private messages
        'integration_types' => [0],
        'options' => [
            $sub('setup', 'Show WelcomeMate setup and current settings'),
            $sub('enable', 'Enable automatic welcome messages'),
            $sub('disable', 'Disable automatic welcome messages'),
            $sub('channel', 'Choose the welcome channel', [[
                'name' => 'channel',
                'description' => 'Channel where welcome messages are sent',
                'type' => 7,
                'channel_types' => [0, 5], // text and announcement
                'required' => true,
            ]]),
            $sub('message', 'Change the welcome message', [[
                'name' => 'text',
                'description' => 'Use {user}, {username}, {server}, {count}, and \\n for a new line',
                'type' => 3,
                'max_length' => 1000,
                'required' => true,
            ]]),
            $sub('card', 'Turn the welcome picture on or off', [
                ['name' => 'on', 'description' => 'Show the picture', 'type' => 5, 'required' => true],
            ]),
            $sub('autorole', 'Give new members a role. Leave empty to turn off', [
                ['name' => 'role', 'description' => 'Role for new members', 'type' => 8],
            ]),
            $sub('dm', 'Private message for new members. Leave empty to turn off', [
                ['name' => 'text', 'description' => 'Use {username}, {server}, {count}, and \\n for a new line', 'type' => 3, 'max_length' => 1000],
            ]),
            $sub('birthdays', 'Channel for birthday greetings. Leave empty to turn off', [
                ['name' => 'channel', 'description' => 'Where to send them', 'type' => 7, 'channel_types' => [0, 5]],
            ]),
            $sub('goodbye', 'Message when a member leaves. Leave empty to turn off', [
                ['name' => 'channel', 'description' => 'Where to send it', 'type' => 7, 'channel_types' => [0, 5]],
                ['name' => 'text', 'description' => 'Use {username}, {server}, {count}', 'type' => 3, 'max_length' => 1000],
            ]),
            $sub('rules', 'Post the rules with an Accept button that gives a role', [
                ['name' => 'channel', 'description' => 'Where to post', 'type' => 7, 'channel_types' => [0, 5], 'required' => true],
                ['name' => 'role', 'description' => 'Role given on Accept', 'type' => 8, 'required' => true],
                ['name' => 'text', 'description' => 'The rules, with \\n for a new line', 'type' => 3, 'max_length' => 3000, 'required' => true],
            ]),
            $sub('roles', 'Post buttons members use to pick their own roles', array_merge([
                ['name' => 'channel', 'description' => 'Where to post', 'type' => 7, 'channel_types' => [0, 5], 'required' => true],
                ['name' => 'role1', 'description' => 'First role', 'type' => 8, 'required' => true],
            ], array_map(fn (int $i): array => ['name' => "role{$i}", 'description' => 'Another role', 'type' => 8], range(2, 10)), [
                ['name' => 'text', 'description' => 'Text above the buttons', 'type' => 3, 'max_length' => 1000],
            ])),
            $sub('test', 'Send a test welcome message'),
            $sub('status', 'Show current welcome settings'),
        ],
    ];
}

function discordApi(string $method, string $path, string $token, ?array $payload = null, int $tries = 1): array
{
    $ch = curl_init('https://discord.com/api/v10' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bot ' . $token,
            'Content-Type: application/json',
            'User-Agent: DiscordBot (https://github.com/AmrBedir/WelcomeMate, 1.3)',
        ],
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false) {
        throw new RuntimeException('Discord request failed: ' . curl_error($ch));
    }
    $decoded = json_decode($body, true);
    if ($status === 429 && $tries < 3 && ($wait = (float) ($decoded['retry_after'] ?? 99)) <= 5) {
        usleep((int) ($wait * 1_000_000) + 50_000); // Discord says how long to wait
        return discordApi($method, $path, $token, $payload, $tries + 1);
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("Discord HTTP {$status}: " . ($decoded['message'] ?? 'unknown error'));
    }
    return is_array($decoded) ? $decoded : [];
}
