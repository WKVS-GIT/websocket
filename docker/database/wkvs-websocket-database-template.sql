SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET GLOBAL event_scheduler = ON;
START TRANSACTION;
SET time_zone = "+00:00";

-- --------------------------------------------------------
-- Tabellenstruktur für Tabelle `external_servers`
-- --------------------------------------------------------

CREATE TABLE `external_servers` (
  `id` int(8) NOT NULL PRIMARY KEY,
  `name` varchar(256) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `edited_by` varchar(20) NOT NULL DEFAULT '0',
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------
-- Tabellenstruktur für Tabelle `users`
-- --------------------------------------------------------

CREATE TABLE `users` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` varchar(191) DEFAULT NULL,
  `password_hash` varchar(512) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `server_id` int(8) NOT NULL,
  `is_admin` int(1) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `edited_by` varchar(20) NOT NULL DEFAULT '0',
  `login_active` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username_unique` (`username`) USING BTREE,
  CONSTRAINT `fk_users_server_id`
    FOREIGN KEY (`server_id`)
    REFERENCES `external_servers` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Tabellenstruktur für Tabelle `einmal_links`
-- --------------------------------------------------------

CREATE TABLE `einmal_links` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `url` varchar(255) DEFAULT NULL,
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0,
  `type` enum('login','pwreset','create_profile','') NOT NULL,
  `timestamp` timestamp NOT NULL DEFAULT current_timestamp(),
  `expires_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `url` (`url`),
  CONSTRAINT `fk_einmal_links_user_id`
    FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

DELIMITER $$
CREATE TRIGGER `before_insert_login_tokens`
BEFORE INSERT ON `einmal_links`
FOR EACH ROW
BEGIN
    IF NEW.url IS NULL THEN
        SET NEW.url = HEX(RANDOM_BYTES(32));
    END IF;
END$$
DELIMITER ;

DELIMITER $$
CREATE EVENT IF NOT EXISTS `cleanup_expired_einmal_links`
ON SCHEDULE EVERY 1 HOUR
STARTS CURRENT_TIMESTAMP
ON COMPLETION PRESERVE
ENABLE
DO
BEGIN
    DELETE FROM `einmal_links`
    WHERE `expires_at` IS NOT NULL
      AND `expires_at` < (UTC_TIMESTAMP() - INTERVAL 1 DAY);
END$$
DELIMITER ;

-- --------------------------------------------------------
-- Tabellenstruktur für Tabelle `variables`
-- --------------------------------------------------------

CREATE TABLE `variables` (
  `name` varchar(255) NOT NULL DEFAULT 'NaN',
  `value` varchar(255) DEFAULT NULL,
  UNIQUE KEY `uniqueIndex` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------
-- Tabellenstruktur für Tabelle `hmac_keys`
-- --------------------------------------------------------

CREATE TABLE `hmac_keys` (
  `server_id` int(8) PRIMARY KEY,
  `hmac_key` varchar(256) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `edited_by` varchar(20) NOT NULL DEFAULT '0',
  CONSTRAINT `fk_hmac_keys_server_id`
    FOREIGN KEY (`server_id`)
    REFERENCES `external_servers` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------
-- Füge Psedo-Server für Admin-Zugang hinzu
-- --------------------------------------------------------

INSERT INTO `external_servers` (`id`, `name`) VALUES (0, 'self');

COMMIT;
