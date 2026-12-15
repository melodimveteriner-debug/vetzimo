-- SMS uyumu: mesaj başına İYS türü (11 = ticari bireysel, 12 = ticari tacir, boş = bilgilendirme). Uygulama yoksa kendisi ekler.
ALTER TABLE phone_outbox ADD COLUMN IF NOT EXISTS iys varchar(4) NOT NULL DEFAULT '';
