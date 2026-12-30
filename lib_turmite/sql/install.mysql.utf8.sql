CREATE TABLE IF NOT EXISTS `#__turmite_invoices` (
	`invoice_id` VARCHAR(20) NOT NULL,
	`shop` VARCHAR(16) NOT NULL,
	`order_id` INT UNSIGNED NOT NULL,
	`invoice_url` VARCHAR(1024) NOT NULL,
	`amount` VARCHAR(32) NOT NULL,
	`currency` CHAR(3) NOT NULL,
	`expires` INT UNSIGNED NOT NULL,
	`created` DATETIME NOT NULL,
	PRIMARY KEY (`shop`, `invoice_id`),
	KEY `order` (`shop`, `order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__turmite_events` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`shop` VARCHAR(16) NOT NULL,
	`order_id` INT UNSIGNED NOT NULL,
	`payment_id` VARCHAR(20) NOT NULL,
	`status` VARCHAR(32) NOT NULL,
	`received` VARCHAR(80) NOT NULL,
	`pay_amount` VARCHAR(80) NOT NULL,
	`pay_currency` VARCHAR(32) NOT NULL,
	`network` VARCHAR(32) NOT NULL,
	`transaction_hash` VARCHAR(128) NOT NULL,
	`payment_updated` VARCHAR(32) NOT NULL,
	`action` VARCHAR(16) NOT NULL,
	`note` VARCHAR(16) NOT NULL,
	`mismatch` VARCHAR(64) NOT NULL,
	`applied` TINYINT UNSIGNED NOT NULL DEFAULT 0,
	`created` DATETIME NOT NULL,
	PRIMARY KEY (`id`),
	UNIQUE KEY `event` (`shop`, `order_id`, `payment_id`, `status`, `received`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
