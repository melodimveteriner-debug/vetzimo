-- Mükerrer kayıt engeli: hasta sahibi telefonu (son 10 hane), T.C. kimlik no ve hasta pasaport numarası için bayi içi arama dizinleri
ALTER TABLE clinic_record
  ADD COLUMN IF NOT EXISTS phone_key varchar(10) AS (CASE WHEN collection='clients' THEN RIGHT(REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(record_data,'$.phone')),'[^0-9]',''),10) END) VIRTUAL,
  ADD COLUMN IF NOT EXISTS nid_key varchar(11) AS (CASE WHEN collection='clients' THEN LEFT(REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(record_data,'$.nationalId')),'[^0-9]',''),11) END) VIRTUAL,
  ADD COLUMN IF NOT EXISTS passport_key varchar(40) AS (CASE WHEN collection='patients' THEN LEFT(UPPER(REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(record_data,'$.passport')),'[[:space:].-]','')),40) END) VIRTUAL;
ALTER TABLE clinic_record ADD INDEX IF NOT EXISTS clinic_record_phone (set_id,phone_key);
ALTER TABLE clinic_record ADD INDEX IF NOT EXISTS clinic_record_nid (set_id,nid_key);
ALTER TABLE clinic_record ADD INDEX IF NOT EXISTS clinic_record_passport (set_id,passport_key);
