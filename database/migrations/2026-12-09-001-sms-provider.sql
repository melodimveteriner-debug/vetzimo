-- VetZimo SMS (Netgsm) ve merkez WhatsApp Business: kuyruk kaydında gönderim yolu, sağlayıcı iş numarası, kredi birimi,
-- iletim raporu ve kredi referansı. Uygulama sütunlar yoksa ilk kullanımda kendisi ekler, elle içe aktarmak zorunlu değildir.
ALTER TABLE phone_outbox ADD COLUMN IF NOT EXISTS via varchar(8) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS ext_id varchar(64) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS units smallint unsigned NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS dlr varchar(16) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS charge varchar(190) NOT NULL DEFAULT '';
ALTER TABLE phone_outbox ADD KEY IF NOT EXISTS via_pick (via,status,priority,id);
