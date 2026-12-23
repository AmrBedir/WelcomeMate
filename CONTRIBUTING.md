# Contributing

Bug fixes and small features are welcome. For anything large, open an issue first.

1. Fork, then run `composer install`.
2. Make the change. Keep it plain PHP, with no framework and no build step.
3. Add a check to `tests/run.php` for new logic, then run `composer test`.
4. Open a pull request that says how you tested it.

`src/` holds logic that can be tested without Discord. `bot.php` connects it to the live gateway.
Never commit `.env` or anything from `storage/`.
