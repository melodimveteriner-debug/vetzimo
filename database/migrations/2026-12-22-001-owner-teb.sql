-- Hasta sahibi kart ödemeleri: bayinin kendi TEB Sanal POS'u (PayTR ile birlikte), ödeme koşulları onay kaydı ve banka referansı.
ALTER TABLE owner_payment
  ADD COLUMN IF NOT EXISTS gateway varchar(8) COLLATE ascii_bin NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS terms_at bigint DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS terms_version smallint unsigned NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS terms_ip varchar(64) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS bank_ref varchar(80) NOT NULL DEFAULT '';
