CREATE TABLE IF NOT EXISTS `guild_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `guild_id` VARCHAR(32) NOT NULL,
    `guild_name` VARCHAR(255) NULL,
    `welcome_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `welcome_channel_id` VARCHAR(32) NULL,
    `welcome_message` TEXT NOT NULL,
    `card_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `auto_role_id` VARCHAR(32) NULL,
    `goodbye_channel_id` VARCHAR(32) NULL,
    `goodbye_message` TEXT NULL,
    `dm_message` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_guild_settings_guild_id` (`guild_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
