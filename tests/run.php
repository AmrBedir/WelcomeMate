<?php
declare(strict_types=1);
require __DIR__ . '/../src/lib.php';
require __DIR__ . '/../src/commands.php';
require __DIR__ . '/../src/card.php';
require __DIR__ . '/../src/extras.php';
require __DIR__ . '/../src/light.php';
$fail = 0;
function ok(string $n, bool $v): void { global $fail; echo $v ? "ok   " : "FAIL ", $n, "\n"; $fail += $v ? 0 : 1; }
$t = tempnam(sys_get_temp_dir(), 'wm');
file_put_contents($t, "# c\nA=1\nB=\"x=y\"\nC='z'\nD=\n");
$e = loadEnvFile($t);
ok('env parsing', $e === ['A' => '1', 'B' => 'x=y', 'C' => 'z', 'D' => '']);
ok('env fallback', pick($e, ['D', 'C']) === 'z' && pick($e, ['Q'], 'def') === 'def');
ok('placeholders', fillPlaceholders('{user} {username} {server} {count}', '5', '_a_{server}', 'S', 7) === '<@5> \_a\_{server} S 7');
ok('mentions json', json_encode(onlyMention('5')) === '{"parse":[],"users":["5"]}' && json_encode(onlyMention()) === '{"parse":[],"users":[]}');
unlink($t);
$s = new State($t); ok('first start allowed', !$s->mustWait(1000));
$s->started(1000);
$s = new State($t); ok('crash waits', $s->mustWait(1100) && !$s->mustWait(1300));
ok('claim once', $s->claim('1', '5', 9) && !$s->claim('1', '5', 9) && $s->claim('1', '5', 10));
$s->stopped(1050);
$s = new State($t); ok('clean stop restarts at once', !$s->mustWait(1060) && $s->lastAlive() === 1050);
ok('claim survives restart', !$s->claim('1', '5', 9)); unlink($t);
$m = fn ($id, $at) => ['user' => ['id' => $id, 'username' => "u$id"], 'joined_at' => $at];
$j = joinedSince([$m('3', '2026-01-01T00:00:30+00:00'), $m('1', '2026-01-01T00:00:10.123000+00:00'), $m('2', '2025-01-01T00:00:00+00:00')], strtotime('2026-01-01T00:00:00Z'));
ok('catch-up filter and order', array_column($j, 'id') === ['1', '3']);
$o = (object) ['name' => 'channel', 'options' => [(object) ['name' => 'channel', 'value' => '99']]];
ok('options', readOptions([$o]) === ['subcommand' => 'channel', 'channel' => '99'] && readOptions([(object) ['name' => 'test']]) === ['subcommand' => 'test'] && readOptions([]) === ['subcommand' => 'setup']);
ok('command needs Manage Server', welcomeCommand()['default_member_permissions'] === '32');
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("create table guild_settings(guild_id text, guild_name text, welcome_enabled int, welcome_channel_id text, welcome_message text)");
    $x = new Settings(fn () => $db); $x->sync('1', 'A'); $x->sync('1', 'B'); $x->set('1', 'welcome_enabled', '1');
    $r = $x->get('1'); ok('settings', $r['guild_name'] === 'B' && (int) $r['welcome_enabled'] === 1 && $r['welcome_message'] === Settings::DEFAULT_MESSAGE);
    try { $x->set('1', 'guild_id', '2'); ok('field guard', false); } catch (InvalidArgumentException) { ok('field guard', true); }
} else { echo "skip settings (no sqlite)\n"; }
ok('new lines', typedText(' a\nb ') === "a\nb");
$h = str_repeat('a', 32);
ok('avatar url', avatarUrl('5', $h) === "https://cdn.discordapp.com/avatars/5/$h.png?size=256" && avatarUrl('5', null) === null && avatarUrl('5', '../x') === null);
ok('picture', getimagesizefromstring(drawCard('سارة', '🎉', 300, 'not an image'))[0] === 1000);
$c = welcomeCommand();
$bad = [];
$walk = function (array $o) use (&$walk, &$bad): void {
    if (!preg_match('/^[a-z0-9]{1,32}$/', $o['name']) || mb_strlen($o['description']) > 100 || count($o['options'] ?? []) > 25) $bad[] = $o['name'];
    $optional = false;
    foreach ($o['options'] ?? [] as $x) { if ($x['type'] > 2) { if (empty($x['required'])) $optional = true; elseif ($optional) $bad[] = "order {$x['name']}"; } $walk($x); }
};
$walk($c); ok('command shape is valid for Discord', $bad === []);

// Roles: 1 everyone, 10 bot, 11 plain, 12 admin, 13 above bot, 14 staff (manage roles), 15 integration
$role = fn (string $id, int $pos, int $p = 0, bool $man = false) => ['id' => $id, 'name' => "r$id", 'position' => $pos, 'permissions' => (string) $p, 'managed' => $man];
$roles = [$role('1', 0), $role('10', 5, PERM_MANAGE_ROLES, true), $role('11', 2), $role('12', 3, PERM_ADMIN), $role('13', 9), $role('14', 4, PERM_MANAGE_ROLES), $role('15', 1, 0, true), $role('16', 1)];
$p = fn (string $id, array $mine = ['10']) => roleProblem($roles, $id, $mine, '1');
ok('plain role allowed', $p('11') === null);
ok('unsafe roles refused', $p('12') && $p('13') && $p('14') && $p('15') && $p('1') && $p('99'));
ok('needs Manage Roles', str_contains((string) $p('11', ['16']), 'Manage Roles'));

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('create table guild_settings(guild_id text, guild_name text, welcome_enabled int, welcome_channel_id text, welcome_message text, card_enabled int default 1, auto_role_id text, goodbye_channel_id text, goodbye_message text, dm_message text, birthday_channel_id text)');
$db->exec('create table birthdays(guild_id text, user_id text, day int, month int, last_year int)');
$set = new Settings(fn () => $db);
$sent = [];
$memberRoles = ['10' => ['10'], '7' => ['14'], '8' => ['16']];
$api = function (string $m, string $path, ?array $body = null) use (&$sent, $roles, $memberRoles): array {
    if ($m === 'POST') { $sent[] = [$path, $body]; return []; }
    return str_ends_with($path, '/roles') ? $roles : ['roles' => $memberRoles[basename($path)]];
};
$cmd = new Commands($set, $api);
$run = fn (array $o, string $u = '7') => $cmd->handle(['id' => '1', 'name' => 'S', 'owner' => '6', 'bot' => '10', 'count' => 8], $u, 'sam', $o);
$get = fn (string $k) => $set->get('1')[$k];
ok('new server is set up on first use', str_contains($run(['subcommand' => 'status']), 'WelcomeMate') && $get('guild_name') === 'S');
$run(['subcommand' => 'channel', 'channel' => '50']); ok('channel', $get('welcome_channel_id') === '50' && (int) $get('welcome_enabled') === 1);
$run(['subcommand' => 'disable']); ok('disable', (int) $get('welcome_enabled') === 0);
ok('message preview', str_contains($run(['subcommand' => 'message', 'text' => 'yo {username} #{count}']), 'yo sam #8'));
$run(['subcommand' => 'card', 'on' => false]); ok('card off', (int) $get('card_enabled') === 0);
$run(['subcommand' => 'autorole', 'role' => '11']); ok('autorole on', $get('auto_role_id') === '11');
$run(['subcommand' => 'autorole', 'role' => '12']); ok('autorole refuses admin', $get('auto_role_id') === '11');
$run(['subcommand' => 'autorole']); ok('autorole off', $get('auto_role_id') === null);
$run(['subcommand' => 'autorole', 'role' => '11'], '8'); ok('user without Manage Roles refused', $get('auto_role_id') === null);
$run(['subcommand' => 'autorole', 'role' => '11'], '6'); ok('owner allowed', $get('auto_role_id') === '11');
$run(['subcommand' => 'dm', 'text' => 'hey']); $a = $get('dm_message'); $run(['subcommand' => 'dm']); ok('dm on and off', $a === 'hey' && $get('dm_message') === null);
ok('goodbye needs a channel', str_starts_with($run(['subcommand' => 'goodbye', 'text' => 'x']), '❌'));
$run(['subcommand' => 'goodbye', 'channel' => '51', 'text' => 'bye']); $a = $get('goodbye_channel_id'); $run(['subcommand' => 'goodbye']); ok('goodbye on and off', $a === '51' && $get('goodbye_channel_id') === null);
$run(['subcommand' => 'rules', 'channel' => '52', 'role' => '11', 'text' => 'a\nb']);
ok('rules post', $sent[0][0] === '/channels/52/messages' && $sent[0][1]['embeds'][0]['description'] === "a\nb" && $sent[0][1]['components'][0]['components'][0]['custom_id'] === 'wm:accept:11');
$run(['subcommand' => 'roles', 'channel' => '52', 'role1' => '11', 'role2' => '16', 'role3' => '11']);
ok('role buttons, no repeats', array_column($sent[1][1]['components'][0]['components'], 'label') === ['r11', 'r16']);
$run(['subcommand' => 'roles', 'channel' => '52', 'role1' => '11', 'role2' => '12']); ok('role buttons refuse admin', count($sent) === 2);

$hex = fn (string $t): string => implode(' ', array_map(fn (string $c): string => dechex(mb_ord($c)), mb_str_split($t)));
ok('arabic letters join and flip', $hex(drawable('سارة')) === 'fe93 fead fe8e feb3');
ok('arabic lam-alef', $hex(drawable('سلام')) === 'fee1 fefc feb3');
ok('arabic with latin and digits', drawable('علي VIP 12') === 'VIP 12 ' . drawable('علي'));
ok('latin line with arabic name', drawable('Welcome to بايت') === 'Welcome to ' . drawable('بايت'));
ok('arabic date', drawable('24 يناير') === drawable('يناير') . ' 24');
ok('latin untouched', drawable('Sara (1)') === 'Sara (1)');
ok('display name', cardName('سارة 🎉', 'sara') === 'سارة' && cardName('日本', 'x') === 'x' && cardName(null, 'x') === 'x' && cardName('🎉', 'x') === 'x');
ok('arabic picture', getimagesizefromstring(drawCard('سارة', 'مجتمع بايت', 9, null))[0] === 1000);

$l = new Connection(1000); $l->seen(1041);
ok('steady connection', $l->lastSeen() === 1041 && !$l->isLost(1200) && $l->isLost(1342));
$l->seen(1400); ok('gap remembered until restored', $l->lastSeen() === 1041 && $l->restored(1401) === 921 && $l->lastSeen() === 1401);
$o = new Outage($t . '.outage');
ok('outage reported once', $o->due(1000, 1100) === null && $o->due(0, 9999) === null && $o->due(1000, 1300) === 5);
$o->reported(1000); ok('outage ends once', $o->due(1000, 1400) === null && $o->ended(1600) === 10 && $o->ended(1600) === null);
$run(['subcommand' => 'birthdays', 'channel' => '60']); $a = $get('birthday_channel_id'); $run(['subcommand' => 'birthdays']);
ok('birthday channel on and off', $a === '60' && $get('birthday_channel_id') === null);
foreach (['en', 'ar'] as $lang) {
    $w = words($lang);
    $names = [];
    foreach ([birthdayCommand($w), pickCommand($w)] as $c) {
        array_walk_recursive($c, function ($v, $k) use (&$names) { if ($k === 'name') $names[] = $v; });
    }
    $commandNames = array_diff($names, $w['months']);
    ok("$lang command names are valid", $commandNames === array_filter($commandNames, fn ($x) => preg_match("/^[-_'\p{L}\p{N}]{1,32}$/u", $x)) && count(array_unique($names)) === count($names));
}
$at = fn (string $s) => new DateTimeImmutable($s, new DateTimeZone('Africa/Cairo'));
$say = fn (array $o, string $u = '7') => handleBirthday($set, $w, '1', $u, $o, $at('2026-12-24 12:00'));
ok('birthday bad date', $say(['subcommand' => 'سجل', 'اليوم' => 31, 'الشهر' => 4]) === $w['bad date'] && $set->birthdays('1') === []);
$say(['subcommand' => 'سجل', 'اليوم' => 29, 'الشهر' => 2]); $say(['subcommand' => 'سجل', 'اليوم' => 24, 'الشهر' => 12], '8'); $say(['subcommand' => 'سجل', 'اليوم' => 1, 'الشهر' => 12], '9');
preg_match_all('/@(\d)/', $say(['subcommand' => 'القائمة']), $order); ok('birthdays in order', $order[1] === ['8', '7', '9']);
$due = fn (string $s) => array_column(birthdaysDue($set->birthdays('1'), $at($s), 10), 'user_id');
ok('birthday due only after the hour', $due('2026-12-24 09:59') === [] && $due('2026-12-24 10:00') === ['8'] && $due('2026-12-25 10:00') === []);
ok('29 February', $due('2027-02-28 10:00') === ['7'] && $due('2028-02-28 10:00') === [] && $due('2028-02-29 10:00') === ['7']);
$set->birthdayAnnounced('1', '8', 2026); $say(['subcommand' => 'سجل', 'اليوم' => 24, 'الشهر' => 12], '8');
ok('one greeting a year', $due('2026-12-24 11:00') === [] && $due('2027-12-24 11:00') === ['8']);
$say(['subcommand' => 'امسح'], '8'); ok('birthday removed', count($set->birthdays('1')) === 2);
ok('choices', splitChoices(' بيتزا، برجر ,, كشري, برجر') === ['بيتزا', 'برجر', 'كشري']);
// Light mode, with a stand-in for Discord
$db->exec('delete from guild_settings');
$db->exec('delete from birthdays');
$dir = sys_get_temp_dir() . '/wm' . bin2hex(random_bytes(4));
mkdir($dir);
$person = fn (string $id, string $joined, bool $bot = false) => ['user' => ['id' => $id, 'username' => "u$id", 'avatar' => null, 'bot' => $bot], 'joined_at' => $joined, 'roles' => []];
$people = [$person('7', '2026-01-01T00:00:00Z'), $person('8', '2026-01-02T00:00:00Z'), $person('10', '2026-01-01T00:00:00Z', true)];
$calls = [];
$fail429 = false;
$fake = function (string $m, string $path, ?array $body = null) use (&$calls, &$people, &$fail429, $roles): array {
    if ($m !== 'GET') { $calls[] = [$m, $path, $body]; return ['id' => '900']; }
    if ($fail429) throw new RuntimeException('Discord HTTP 500: down');
    return match (true) {
        $path === '/users/@me/guilds' => [['id' => '1', 'name' => 'S']],
        str_contains($path, '/members?') => $people,
        str_ends_with($path, '/roles') => [...$roles, ['id' => '222222222222222222', 'name' => 'Web', 'position' => 1, 'permissions' => '0'], ['id' => '333333333333333333', 'name' => 'Boss', 'position' => 1, 'permissions' => '8']],
        str_contains($path, '/voice-states/') => throw new RuntimeException('Discord HTTP 404: Unknown Voice State'),
        default => ['id' => '1', 'name' => 'S', 'owner_id' => '7', 'approximate_member_count' => 3],
    };
};
$logs = [];
$light = new LightBot($set, $fake, function (string $p, array $m, string $png) use (&$calls) { $calls[] = ['UPLOAD', $p, $m]; }, function (string $l, string $t) use (&$logs) { $logs[] = $t; }, $w, '10', $dir);
$noon = $at('2026-12-24 12:00');
$tick = function (string $time = '2026-12-24 12:00') use ($light, $at, &$calls): array { $calls = []; $light->tick($at($time), 10, 0); return array_map(fn ($c) => "$c[0] $c[1]", $calls); };
ok('first run greets nobody', $tick() === [] && count($light->known('1')) === 3);
foreach (['welcome_enabled' => '1', 'welcome_channel_id' => '50', 'welcome_message' => 'hi {user} {count}', 'auto_role_id' => '11', 'goodbye_channel_id' => '51', 'dm_message' => 'yo'] as $k => $v) $set->set('1', $k, $v);
ok('nothing new, nothing sent', $tick() === []);
$people[] = $person('9', '2026-12-24T09:59:00Z');
ok('new member gets welcome, role and private message', $tick() === ['UPLOAD /channels/50/messages', 'PUT /guilds/1/members/9/roles/11', 'POST /users/@me/channels', 'POST /channels/900/messages'] && $calls[0][2]['embeds'][0]['description'] === 'hi <@9> 4');
ok('welcomed once', $tick() === []);
$people[3]['joined_at'] = '2026-12-24T10:00:30Z'; ok('leaving and rejoining counts as new', count($tick()) === 4);
$people[] = $person('12', '2026-12-24T10:01:00Z', true); ok('bots get no role or private message', $tick() === ['UPLOAD /channels/50/messages']);
$set->set('1', 'auto_role_id', '12'); $people[] = $person('13', '2026-12-24T10:02:00Z'); ok('admin role is never given', !array_filter($tick(), fn ($c) => str_contains($c, '/roles/')));
array_pop($people); ok('goodbye', $tick() === ['POST /channels/51/messages'] && str_contains($calls[0][2]['embeds'][0]['description'], 'u13'));
$fail429 = true; try { $tick(); ok('outage stops the run', false); } catch (RuntimeException) { ok('outage stops the run', $calls === [] && count($light->known('1')) === 5); } $fail429 = false;
$set->set('1', 'birthday_channel_id', '60'); $set->saveBirthday('1', '8', 24, 12); $set->saveBirthday('1', '99', 24, 12);
ok('birthday greeting once, and left members forgotten', $tick() === ['UPLOAD /channels/60/messages'] && $tick() === [] && count($set->birthdays('1')) === 1);

$ask = function (array $body) use ($light, $noon): array { [$first, $work] = $light->answer(json_encode($body + ['guild_id' => '1', 'member' => ['user' => ['id' => '7', 'username' => 'u7'], 'roles' => ['222222222222222222']]]), $noon); return [$first, $work ? $work() : null]; };
$command = fn (string $name, array $options = []) => $ask(['type' => 2, 'data' => ['name' => $name, 'options' => $options]]);
$opt = fn (string $n, mixed $v) => ['name' => $n, 'type' => 3, 'value' => $v];
$press = fn (string $id) => $ask(['type' => 3, 'data' => ['custom_id' => $id]]);
ok('ping', $light->answer('{"type":1}', $noon) === [['type' => 1], null]);
[$a, $b] = $command('welcome', [['name' => 'status', 'type' => 1]]); ok('status is private', $a['type'] === 5 && $a['data']['flags'] === 64 && str_contains($b['content'], 'WelcomeMate'));
$calls = []; [, $b] = $command('welcome', [['name' => 'test', 'type' => 1]]); ok('test sends the welcome', $calls[0][1] === '/channels/50/messages' && str_starts_with($b['content'], '✅'));
[$a] = $command($w['pick'], [$opt($w['choices'], 'a, b')]); ok('pick from choices', $a['type'] === 4 && preg_match('/\*\*[ab]\*\*/', $a['data']['content']) === 1);
[$a, $b] = $command($w['pick']); ok('pick a person, never a bot', !isset($a['data']->flags) && preg_match('/<@[789]>/', $b['content']) === 1);
[$a, $b] = $command($w['birthday'], [['name' => $w['set'], 'type' => 1, 'options' => [$opt($w['day'], 3), $opt($w['month'], 5)]]]); ok('birthday saved', str_contains($b['content'], '3 مايو'));
$calls = []; [, $b] = $press('wm:toggle:222222222222222222'); ok('role button removes', $calls[0][0] === 'DELETE' && str_contains($b['content'], 'Web'));
$calls = []; [, $b] = $press('wm:accept:333333333333333333'); ok('role button refuses admin', $calls === [] && str_starts_with($b['content'], '❌'));
[$a] = $light->answer('{"type":2,"data":{"name":"welcome"}}', $noon); ok('private messages refused', $a['type'] === 4);
writeLog($dir, 'INFO', 'x'); ok('log', str_contains(file_get_contents(glob("$dir/bot-*.log")[0]), 'INFO: x'));
loadSodium(dirname(__DIR__));
$pair = sodium_crypto_sign_keypair(); $key = bin2hex(sodium_crypto_sign_publickey($pair));
$sig = bin2hex(sodium_crypto_sign_detached('1000{"type":1}', sodium_crypto_sign_secretkey($pair)));
ok('signature accepted', signedByDiscord('{"type":1}', $sig, '1000', $key, 1100));
ok('bad signatures refused', !signedByDiscord('{"type":2}', $sig, '1000', $key, 1100) && !signedByDiscord('{"type":1}', $sig, '1000', $key, 1400)
    && !signedByDiscord('{"type":1}', '', '', $key, 1100) && !signedByDiscord('{"type":1}', $sig, '1000', '', 1100) && !signedByDiscord('{"type":1}', strrev($sig), '1000', $key, 1100));
ok('bot id', botId(rtrim(base64_encode('123456789012345678'), '=') . '.a.b') === '123456789012345678');
array_map('unlink', glob("$dir/*")); rmdir($dir);
exit($fail ? 1 : 0);
