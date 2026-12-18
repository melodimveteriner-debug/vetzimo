-- Yıl Özeti › "Yenilikler hakkında bilgi almak için tıklayın": bayi kullanıcılarının talepleri (merkez paneli › Bilgi Talepleri).
-- Uygulama tabloyu ilk kullanımda kendisi de oluşturur, bu dosya canlı veritabanını önceden hazırlamak içindir (tekrar çalıştırılabilir).
CREATE TABLE IF NOT EXISTS year_info_request (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    partner_id CHAR(32) NOT NULL, account_id VARCHAR(64) NOT NULL DEFAULT '', day INT UNSIGNED NOT NULL,
    year SMALLINT UNSIGNED NOT NULL, segment VARCHAR(8) NOT NULL DEFAULT 'pet',
    dealer_name VARCHAR(160) NOT NULL DEFAULT '', user_name VARCHAR(160) NOT NULL DEFAULT '', username VARCHAR(160) NOT NULL DEFAULT '',
    role VARCHAR(12) NOT NULL DEFAULT '', dealer_phone VARCHAR(40) NOT NULL DEFAULT '', ip VARCHAR(64) NOT NULL DEFAULT '',
    status VARCHAR(10) NOT NULL DEFAULT 'new', note VARCHAR(500) NOT NULL DEFAULT '',
    created_at INT UNSIGNED NOT NULL, called_at INT UNSIGNED NOT NULL DEFAULT 0, called_by VARCHAR(120) NOT NULL DEFAULT '',
    UNIQUE KEY one_a_day (partner_id, account_id, day), KEY by_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
