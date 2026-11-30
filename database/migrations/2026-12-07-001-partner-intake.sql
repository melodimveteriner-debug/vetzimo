-- Ortak web sitelerinden imzalı başvuru kabulü (src/PartnerIntake.php). Uygulama bu tabloları ilk istekte kendisi de oluşturur;
-- elle içe aktarmak zorunlu değildir.
CREATE TABLE IF NOT EXISTS `partner_intake_nonce` (
  `key_id` varchar(40) CHARACTER SET ascii NOT NULL,
  `nonce` char(32) CHARACTER SET ascii NOT NULL,
  `created` int(10) unsigned NOT NULL,
  PRIMARY KEY (`key_id`,`nonce`),
  KEY `created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `partner_intake_log` (
  `key_id` varchar(40) CHARACTER SET ascii NOT NULL,
  `idem` char(64) CHARACTER SET ascii NOT NULL,
  `kind` varchar(20) CHARACTER SET ascii NOT NULL,
  `status` smallint(6) NOT NULL DEFAULT 0,
  `response` text NOT NULL,
  `created` int(10) unsigned NOT NULL,
  PRIMARY KEY (`key_id`,`idem`),
  KEY `created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
