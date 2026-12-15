CREATE TABLE IF NOT EXISTS `pre_bepusdt_account` (
 `id` int unsigned NOT NULL, `uid` int unsigned NOT NULL,
 `endpoint` varchar(250) NOT NULL, `secret` text NOT NULL,
 `gateway_mode` varchar(16) NOT NULL DEFAULT 'self', `revision` int unsigned NOT NULL DEFAULT 1,
 `active_address_key` varchar(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
 `address` varchar(128) NOT NULL DEFAULT '', `timeout` int NOT NULL DEFAULT 1200,
 `verified_at` datetime DEFAULT NULL, `tested_at` datetime DEFAULT NULL,
 `last_callback` datetime DEFAULT NULL, `last_error` varchar(200) DEFAULT NULL,
 `created_at` datetime NOT NULL, `deleted_at` datetime DEFAULT NULL,
 PRIMARY KEY (`id`), KEY (`uid`), UNIQUE KEY `uniq_bepusdt_active_addr` (`active_address_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_route` (
 `uid` int unsigned NOT NULL, `type` int unsigned NOT NULL, `account_id` int unsigned NOT NULL,
 PRIMARY KEY (`uid`,`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_order` (
 `trade_no` varchar(32) NOT NULL, `uid` int unsigned NOT NULL, `account_id` int unsigned NOT NULL DEFAULT 0,
 `channel_id` int unsigned NOT NULL, `config_snapshot` text NOT NULL,
 `money` decimal(10,2) NOT NULL, `network` varchar(32) NOT NULL,
 `provider_id` varchar(64) DEFAULT NULL, `address` varchar(128) DEFAULT NULL,
 `coin_amount` varchar(40) DEFAULT NULL, `payment_url` varchar(1000) DEFAULT NULL,
 `expires_at` datetime DEFAULT NULL, `state` varchar(20) NOT NULL,
 `txid` varchar(128) DEFAULT NULL, `receipt_key` char(64) DEFAULT NULL,
 `last_error` varchar(200) DEFAULT NULL, `created_at` datetime NOT NULL, `paid_at` datetime DEFAULT NULL,
 PRIMARY KEY (`trade_no`), UNIQUE KEY (`receipt_key`), KEY (`uid`,`created_at`), KEY (`account_id`,`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_audit` (
 `id` bigint unsigned NOT NULL AUTO_INCREMENT, `uid` int unsigned NOT NULL, `account_id` int unsigned NOT NULL,
 `action` varchar(40) NOT NULL, `detail` varchar(300) NOT NULL DEFAULT '', `created_at` datetime NOT NULL,
 PRIMARY KEY (`id`), KEY (`uid`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_subscription_purchase` (
 `trade_no` varchar(32) NOT NULL, `uid` int unsigned NOT NULL, `gid` int unsigned NOT NULL,
 `request_key` char(64) NOT NULL, `created_at` datetime NOT NULL,
 PRIMARY KEY (`trade_no`), UNIQUE KEY (`request_key`), KEY (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_subscription_event` (
 `trade_no` varchar(32) NOT NULL, `uid` int unsigned NOT NULL, `gid` int unsigned NOT NULL,
 `months` int unsigned NOT NULL, `money` decimal(10,2) NOT NULL,
 `old_endtime` datetime DEFAULT NULL, `new_endtime` datetime DEFAULT NULL,
 `state` varchar(20) NOT NULL, `created_at` datetime NOT NULL,
 PRIMARY KEY (`trade_no`), KEY (`uid`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_platform` (
 `id` tinyint unsigned NOT NULL, `enabled` tinyint unsigned NOT NULL DEFAULT 0,
 `free_accounts` tinyint unsigned NOT NULL DEFAULT 0,
 `endpoint` varchar(250) NOT NULL DEFAULT '', `secret` text NOT NULL, `networks` text NOT NULL,
 `revision` int unsigned NOT NULL DEFAULT 1, `verified_at` datetime DEFAULT NULL,
 `last_error` varchar(200) DEFAULT NULL, `updated_at` datetime NOT NULL,
 PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_platform_audit` (
 `id` bigint unsigned NOT NULL AUTO_INCREMENT, `actor` varchar(100) NOT NULL,
 `action` varchar(40) NOT NULL, `detail` varchar(300) NOT NULL DEFAULT '', `created_at` datetime NOT NULL,
 PRIMARY KEY (`id`), KEY (`action`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `pre_bepusdt_address` (
 `family` varchar(16) NOT NULL, `address` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 `uid` int unsigned NOT NULL, `created_at` datetime NOT NULL,
 PRIMARY KEY (`family`,`address`), KEY (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
