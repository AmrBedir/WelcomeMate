![WelcomeMate, a Discord welcome bot in plain PHP](docs/banner.png)

# WelcomeMate

[![Tests](https://github.com/AmrBedir/WelcomeMate/actions/workflows/tests.yml/badge.svg)](https://github.com/AmrBedir/WelcomeMate/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-FFB454)](LICENSE)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4)

A Discord bot you host yourself. It greets new members with a picture, gives them a role, posts your rules with an accept button, and lets people pick their own roles. It is plain PHP and MySQL, and it is built to run on cheap shared hosting, without a process that stays open.

[اقرأ بالعربية](README.ar.md)

## What it does

![Examples of the welcome, rules, role and goodbye messages](docs/messages.png)

*Illustration of the bot's messages. The welcome picture is real output.*

- **Welcome message** with a picture showing the member's avatar, name and number. The squares spell the member number in binary. Arabic names are drawn joined and right to left.
- **Automatic role** for every new member.
- **Rules** with an accept button that gives a role.
- **Role buttons**, up to 10, that members press to add or remove a role.
- **Private message** to new members, and a **goodbye** message.
- **Birthdays**: members save their day and get a greeting with a picture.
- **Random picks**: who pays, or what to watch.
- **Many servers** from one copy, each with its own settings.

## Install

You need PHP 8.2 or newer (curl, gd, mbstring, pdo_mysql), Composer, and MySQL or MariaDB.

### 1. Create the bot in Discord

1. Open the [Discord Developer Portal](https://discord.com/developers/applications) and create an application.
2. Under **Bot**, copy the token and turn on **Server Members Intent**.
3. Under **OAuth2 > URL Generator**, choose the scopes `bot` and `applications.commands`, and the permissions **View Channels**, **Send Messages**, **Embed Links**, **Attach Files** and **Manage Roles**.
4. Open the generated link and add the bot to your server.

### 2. Get the code

Put it outside your public web folder if you can.

```bash
git clone https://github.com/AmrBedir/WelcomeMate.git
cd WelcomeMate
composer install --no-dev
cp .env.example .env
```

Fill in `.env`, then import `schema.sql` into your database.

### 3. Choose how it runs

| | Light mode | Always on |
|---|---|---|
| Files | `tick.php` and `interactions.php` | `bot.php` |
| Processes | One, for a second or two each minute | One that stays open |
| Welcome arrives | Within a minute | At once |
| Bot shows as | Offline, but commands work | Online |
| Needs | Cron and an HTTPS site | Cron, or a VPS |

Pick light mode on shared hosting that limits processes. Do not run both.

#### Light mode

It needs the PHP sodium extension, or `composer install --no-dev` when the host does not have it.

1. Test the settings: `php tick.php --check`
2. In a public web folder, create a file, for example `discord.php`, that loads the real one:

   ```php
   <?php require '/path/to/WelcomeMate/interactions.php';
   ```

3. Register the commands. Discord tests the address before it accepts it.

   ```bash
   php tick.php --setup https://example.com/discord.php
   ```

4. Add a cron job:

   ```cron
   * * * * * /usr/bin/php /path/to/WelcomeMate/tick.php
   ```

The first run only learns who is already in the server. Run step 3 again after you change `LANGUAGE` or update the bot. To go back to always on, run `php tick.php --stop`.

#### Always on

Test the settings with `php bot.php --check`.

**Shared hosting:** add a cron job that runs every minute.

```cron
* * * * * /usr/bin/php /path/to/WelcomeMate/bot.php
```

If the bot is already running, the extra start exits at once. Many hosts kill cron jobs after 30 minutes, so the bot leaves cleanly after 29m45s and cron starts it again within a minute. Anyone who joined in between is welcomed when it returns, and the same happens after a lost connection. Change the time with `RUN_SECONDS` in `.env`.

**VPS:** set `RUN_SECONDS=0` and use a systemd service.

```ini
[Service]
ExecStart=/usr/bin/php /path/to/WelcomeMate/bot.php --now
Restart=always
RestartSec=30
User=welcomemate

[Install]
WantedBy=multi-user.target
```

### 4. Get told when it is down (optional)

Put your own Discord user ID in `ALERT_USER_ID`, then try it:

```bash
php bot.php --alert
```

The bot sends you a private message after 3 minutes offline, and another when it is back. In always-on mode the alert comes from the next cron start, so it needs the every-minute cron job and a host that lets a second copy start. It cannot reach you if the host, cron or Discord itself is down, or if the token stops working.

## Commands

Everything is under `/welcome`. By default only members with **Manage Server** can use it.

| Command | What it does |
|---|---|
| `/welcome setup` or `status` | Show the current settings |
| `/welcome channel` | Choose the welcome channel and turn welcomes on |
| `/welcome message` | Change the welcome text |
| `/welcome card` | Turn the picture on or off |
| `/welcome test` | Send a sample to the welcome channel |
| `/welcome enable` or `disable` | Turn welcomes on or off |
| `/welcome autorole` | Role for new members. Leave empty to turn off |
| `/welcome rules` | Post the rules with an accept button |
| `/welcome roles` | Post role buttons |
| `/welcome dm` | Private message for new members. Leave empty to turn off |
| `/welcome goodbye` | Message when someone leaves. Leave empty to turn off |
| `/welcome birthdays` | Channel for birthday greetings. Leave empty to turn off |

Everyone can use these. With `LANGUAGE=ar` they have Arabic names and replies.

| Command | Arabic | What it does |
|---|---|---|
| `/birthday set`, `remove`, `list` | `/عيد-ميلاد` `سجل` `امسح` `القائمة` | Save, forget or list birthdays |
| `/pick` | `/اختار` | Pick from choices you type, or a member. In a voice channel it picks from the people there |

Set `TIMEZONE` and `BIRTHDAY_HOUR` in `.env` to choose when greetings go out.

Texts can use `{user}`, `{username}`, `{server}` and `{count}`. Type `\n` for a new line.

## Updating

```bash
git pull && composer install --no-dev
```

If you installed a version before 1.2.0, also import `upgrade-1.2.sql` once.

## Safety

- The bot refuses to hand out roles with moderator or admin permissions, and checks again each time.
- An admin can only set up roles they could already give by hand.
- Its messages never ping `@everyone`, `@here` or a role.
- Command replies are visible only to the person who ran the command.
- The included `.htaccess` blocks web access on Apache and LiteSpeed. On nginx, keep the folder outside the web root.

## What it stores

The database holds each server's ID, name and settings, and the day and month of birthdays that members choose to save. `/birthday remove` deletes one, and it is deleted if its owner has left when the day comes. `storage/` holds a week of logs and hashed records of the last 200 joins, so nobody is welcomed twice. Light mode also keeps the current member list there: ID, username, join time. Avatars are downloaded to draw the picture and are not saved. Logs can contain Discord IDs inside error messages.

## Troubleshooting

| Problem | Fix |
|---|---|
| Bot is offline | Normal in light mode. Otherwise run `php bot.php --check`, then read `storage/bot-DATE.log` |
| It connects but nobody is welcomed | Turn on **Server Members Intent**, then run `/welcome status` |
| "I need the Manage Roles permission" | Give it to the bot's role in **Server Settings > Roles** |
| "Move my role above ..." | Drag the bot's role above the roles it gives |
| It will not restart after a crash | It waits 5 minutes from the last start. Use `php bot.php --now` to skip that |
| The picture shows the username, not the display name | The fonts cover Latin and Arabic. Names in other scripts fall back to the username |

## Development

```bash
composer install
composer test
```

`src/` holds the logic and is tested without Discord. `bot.php` connects it to the live gateway. See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[MIT](LICENSE), made by [Amr Bedir](https://github.com/AmrBedir). Built on [DiscordPHP](https://github.com/discord-php/DiscordPHP). The IBM Plex Sans fonts are under the [SIL Open Font License](fonts/OFL.txt). Not affiliated with Discord.
