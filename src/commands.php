<?php
declare(strict_types=1);

/** Role rules and the /welcome command. Discord is reached only through the $api function passed in. */

const PERM_ADMIN = 1 << 3;
const PERM_MANAGE_ROLES = 1 << 28;
// Kick, ban, admin, manage channels/server, view audit log, manage messages, mention everyone,
// mute/deafen/move, manage nicknames/roles/webhooks/expressions/events/threads, timeout members.
const DANGEROUS_PERMS = (1 << 1) | (1 << 2) | PERM_ADMIN | (1 << 4) | (1 << 5) | (1 << 7) | (1 << 13) | (1 << 17)
    | (1 << 22) | (1 << 23) | (1 << 24) | (1 << 27) | PERM_MANAGE_ROLES | (1 << 29) | (1 << 30) | (1 << 33) | (1 << 34) | (1 << 40);

/** Permissions and highest role position of someone holding these role IDs. */
function standing(array $roles, array $roleIds, string $guildId): array
{
    [$perms, $top] = [0, 0];
    foreach ($roles as $role) {
        if ($role['id'] === $guildId || in_array($role['id'], $roleIds, true)) {
            $perms |= (int) $role['permissions'];
            $top = max($top, (int) $role['position']);
        }
    }
    return [$perms, $top];
}

/** Why the bot must not hand out this role, or null when it is fine. */
function roleProblem(array $roles, string $roleId, array $botRoleIds, string $guildId): ?string
{
    $role = array_column($roles, null, 'id')[$roleId] ?? null;
    if ($role === null || $roleId === $guildId) {
        return 'That role cannot be used.';
    }
    if ($role['managed'] ?? false) {
        return "**{$role['name']}** belongs to a bot or integration.";
    }
    if ((int) $role['permissions'] & DANGEROUS_PERMS) {
        return "**{$role['name']}** has moderator or admin permissions, so I will not hand it out automatically.";
    }
    [$perms, $top] = standing($roles, $botRoleIds, $guildId);
    if (!($perms & (PERM_ADMIN | PERM_MANAGE_ROLES))) {
        return 'I need the **Manage Roles** permission first (Server Settings, Roles, WelcomeMate).';
    }
    if ((int) $role['position'] >= $top) {
        return "Move my role above **{$role['name']}** in Server Settings, Roles.";
    }
    return null;
}

/** Rows of up to five buttons, as Discord expects them. */
function buttonRows(array $buttons): array
{
    return array_map(fn (array $row): array => ['type' => 1, 'components' => $row], array_chunk($buttons, 5));
}

class Commands
{
    /** @param Closure(string, string, ?array=): array $api */
    public function __construct(private Settings $settings, private Closure $api)
    {
    }

    /** Stop someone from handing out a role they could not give by hand. */
    private function checkRoles(array $guild, string $userId, array $roleIds): ?string
    {
        $roles = ($this->api)('GET', "/guilds/{$guild['id']}/roles");
        $bot = ($this->api)('GET', "/guilds/{$guild['id']}/members/{$guild['bot']}");
        foreach ($roleIds as $id) {
            if ($problem = roleProblem($roles, $id, $bot['roles'], $guild['id'])) {
                return $problem;
            }
        }
        if ($userId !== $guild['owner']) {
            $user = ($this->api)('GET', "/guilds/{$guild['id']}/members/{$userId}");
            [$perms, $top] = standing($roles, $user['roles'], $guild['id']);
            $positions = array_column($roles, 'position', 'id');
            $tooHigh = array_filter($roleIds, fn (string $id): bool => $positions[$id] >= $top);
            if (!($perms & (PERM_ADMIN | PERM_MANAGE_ROLES)) || $tooHigh) {
                return 'You can only set up roles that you are allowed to give yourself.';
            }
        }
        return null;
    }

    /** @param array{id:string,name:string,owner:string,bot:string,count:int} $guild */
    public function handle(array $guild, string $userId, string $username, array $o): string
    {
        $gid = $guild['id'];
        $row = $this->settings->get($gid);
        if (!$row) {
            $this->settings->sync($gid, $guild['name']);
            $row = $this->settings->get($gid);
        }
        $set = fn (string $field, ?string $value) => $this->settings->set($gid, $field, $value);
        $fill = fn (string $text): string => fillPlaceholders($text, $userId, $username, $guild['name'], $guild['count']);

        switch ($o['subcommand']) {
            case 'enable':
                $set('welcome_enabled', '1');
                return empty($row['welcome_channel_id'])
                    ? '✅ Enabled. Now choose a channel with `/welcome channel`.'
                    : '✅ Welcome messages are now **enabled**.';

            case 'disable':
                $set('welcome_enabled', '0');
                return '🛑 Welcome messages are now **disabled**.';

            case 'channel':
                $set('welcome_channel_id', (string) $o['channel']);
                $set('welcome_enabled', '1');
                return "✅ Welcome channel set to <#{$o['channel']}>, and welcome messages are **enabled**.\nRun `/welcome test` to try it.";

            case 'message':
                $text = typedText($o['text'] ?? '');
                if ($text === '') {
                    return '❌ The welcome message cannot be empty.';
                }
                $set('welcome_message', $text);
                return "✅ Welcome message updated.\n\n**Preview:**\n" . mb_substr($fill($text), 0, 1800);

            case 'card':
                $set('card_enabled', $o['on'] ? '1' : '0');
                return $o['on'] ? '✅ The welcome picture is **on**.' : '✅ The welcome picture is **off**.';

            case 'autorole':
                $role = (string) ($o['role'] ?? '');
                if ($role === '') {
                    $set('auto_role_id', null);
                    return '✅ Automatic role is **off**.';
                }
                if ($problem = $this->checkRoles($guild, $userId, [$role])) {
                    return "❌ {$problem}";
                }
                $set('auto_role_id', $role);
                return "✅ New members will get <@&{$role}>.";

            case 'dm':
                $text = typedText($o['text'] ?? '');
                $set('dm_message', $text === '' ? null : $text);
                return $text === '' ? '✅ Private message is **off**.'
                    : "✅ New members will get this privately:\n\n" . mb_substr($fill($text), 0, 1800);

            case 'birthdays':
                $channel = (string) ($o['channel'] ?? '');
                $set('birthday_channel_id', $channel === '' ? null : $channel);
                return $channel === '' ? '✅ Birthday greetings are **off**.' : "✅ Birthday greetings will go to <#{$channel}>.";

            case 'goodbye':
                $channel = (string) ($o['channel'] ?? '');
                $text = typedText($o['text'] ?? '');
                if ($channel === '' && $text === '') {
                    $set('goodbye_channel_id', null);
                    return '✅ Goodbye messages are **off**.';
                }
                if ($channel === '' && empty($row['goodbye_channel_id'])) {
                    return '❌ Choose a channel for goodbye messages too.';
                }
                if ($text !== '') {
                    $set('goodbye_message', $text);
                }
                if ($channel !== '') {
                    $set('goodbye_channel_id', $channel);
                }
                return '✅ Goodbye messages are **on** in <#' . ($channel ?: $row['goodbye_channel_id']) . '>.';

            case 'rules':
                $role = (string) $o['role'];
                if ($problem = $this->checkRoles($guild, $userId, [$role])) {
                    return "❌ {$problem}";
                }
                ($this->api)('POST', "/channels/{$o['channel']}/messages", [
                    'embeds' => [['title' => 'Server rules', 'description' => typedText($o['text']), 'color' => 0xFFB454]],
                    'components' => buttonRows([['type' => 2, 'style' => 3, 'label' => 'I accept the rules', 'custom_id' => "wm:accept:{$role}"]]),
                    'allowed_mentions' => onlyMention(),
                ]);
                return "✅ Rules posted in <#{$o['channel']}>. Accepting gives <@&{$role}>.\n"
                    . 'To hide the other channels until then, remove View Channel from @everyone on them and allow it for that role.';

            case 'roles':
                $ids = [];
                for ($i = 1; $i <= 10; $i++) {
                    if (!empty($o["role{$i}"])) {
                        $ids[] = (string) $o["role{$i}"];
                    }
                }
                $ids = array_values(array_unique($ids));
                if ($problem = $this->checkRoles($guild, $userId, $ids)) {
                    return "❌ {$problem}";
                }
                $names = array_column(($this->api)('GET', "/guilds/{$gid}/roles"), 'name', 'id');
                ($this->api)('POST', "/channels/{$o['channel']}/messages", [
                    'embeds' => [[
                        'title' => 'Pick your roles',
                        'description' => typedText($o['text'] ?? '') ?: 'Press a button to add a role. Press it again to remove it.',
                        'color' => 0xFFB454,
                    ]],
                    'components' => buttonRows(array_map(fn (string $id): array => [
                        'type' => 2, 'style' => 2, 'label' => mb_substr($names[$id], 0, 80), 'custom_id' => "wm:toggle:{$id}",
                    ], $ids)),
                    'allowed_mentions' => onlyMention(),
                ]);
                return "✅ Role buttons posted in <#{$o['channel']}>.";

            default:
                $on = fn (bool $v): string => $v ? 'On' : 'Off';
                $channel = fn (?string $id): string => $id ? "<#{$id}>" : 'Not chosen';
                return "👋 **WelcomeMate**\n\n"
                    . '**Welcome:** ' . $on((int) $row['welcome_enabled'] === 1) . ', ' . $channel($row['welcome_channel_id']) . "\n"
                    . '**Picture:** ' . $on((int) $row['card_enabled'] === 1) . "\n"
                    . '**Automatic role:** ' . ($row['auto_role_id'] ? "<@&{$row['auto_role_id']}>" : 'Off') . "\n"
                    . '**Private message:** ' . $on(!empty($row['dm_message'])) . "\n"
                    . '**Goodbye:** ' . ($row['goodbye_channel_id'] ? $channel($row['goodbye_channel_id']) : 'Off') . "\n"
                    . '**Birthdays:** ' . ($row['birthday_channel_id'] ? $channel($row['birthday_channel_id']) : 'Off') . "\n"
                    . '**Message:** ' . mb_substr((string) $row['welcome_message'], 0, 1000) . "\n\n"
                    . "`/welcome channel` `message` `card` `test` `enable` `disable`\n"
                    . "`/welcome autorole` `rules` `roles` `dm` `goodbye` `birthdays`\n"
                    . '**Placeholders:** `{user}` `{username}` `{server}` `{count}`';
        }
    }
}
