-- Telefon ajanı 1.5.0 kopma kayıtları (neden + süre). Uygulama sütun yoksa ilk istekte kendisi ekler, elle içe aktarmak zorunlu değildir.
ALTER TABLE phone_device ADD COLUMN IF NOT EXISTS diag varchar(1000) DEFAULT NULL;
