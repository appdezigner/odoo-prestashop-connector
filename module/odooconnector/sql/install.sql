CREATE TABLE IF NOT EXISTS `PREFIX_odooconn_mapping` (
    `id_mapping` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity` VARCHAR(32) NOT NULL,
    `ps_id` INT UNSIGNED NOT NULL,
    `odoo_id` INT UNSIGNED NOT NULL,
    `odoo_model` VARCHAR(64) NOT NULL,
    `hash` CHAR(64) NOT NULL DEFAULT '',
    `synced_at` DATETIME NOT NULL,
    PRIMARY KEY (`id_mapping`),
    UNIQUE KEY `entity_ps` (`entity`, `ps_id`),
    UNIQUE KEY `entity_odoo` (`entity`, `odoo_id`)
) ENGINE=ENGINE_TYPE DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `PREFIX_odooconn_job` (
    `id_job` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `type` VARCHAR(64) NOT NULL,
    `payload` TEXT NOT NULL,
    `status` ENUM('pending', 'running', 'done', 'failed') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `next_run_at` DATETIME NOT NULL,
    `last_error` TEXT NULL,
    `idempotency_key` VARCHAR(128) NOT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id_job`),
    UNIQUE KEY `idempotency_key` (`idempotency_key`),
    KEY `due` (`status`, `next_run_at`)
) ENGINE=ENGINE_TYPE DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `PREFIX_odooconn_state` (
    `key` VARCHAR(64) NOT NULL,
    `value` MEDIUMTEXT NOT NULL,
    PRIMARY KEY (`key`)
) ENGINE=ENGINE_TYPE DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `PREFIX_odooconn_log` (
    `id_log` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `level` VARCHAR(16) NOT NULL,
    `channel` VARCHAR(32) NOT NULL,
    `message` TEXT NOT NULL,
    `context` TEXT NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id_log`),
    KEY `created_at` (`created_at`)
) ENGINE=ENGINE_TYPE DEFAULT CHARSET=utf8mb4;
