-- For databases created before 1.2.0. New installs only need schema.sql.
ALTER TABLE `guild_settings` ADD COLUMN `birthday_channel_id` VARCHAR(32) NULL;

CREATE TABLE IF NOT EXISTS `birthdays` (
    `guild_id` VARCHAR(32) NOT NULL,
    `user_id` VARCHAR(32) NOT NULL,
    `day` TINYINT UNSIGNED NOT NULL,
    `month` TINYINT UNSIGNED NOT NULL,
    `last_year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`guild_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
