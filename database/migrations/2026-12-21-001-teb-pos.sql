-- TEB Sanal POS kart ödeme denemeleri (her deneme bankada ayrı sipariş numarasıdır). Kart bilgisi tutulmaz.
-- Uygulama tabloyu ilk kullanımda kendisi de oluşturur, bu dosya canlı veritabanını önceden hazırlamak içindir (tekrar çalıştırılabilir).
CREATE TABLE IF NOT EXISTS saas_card_attempt (
    oid VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    order_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    partner_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    gateway VARCHAR(8) NOT NULL DEFAULT 'teb',
    amount INT UNSIGNED NOT NULL,
    token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',
    launches TINYINT UNSIGNED NOT NULL DEFAULT 0,
    test TINYINT(1) NOT NULL DEFAULT 0,
    proc_code VARCHAR(8) NOT NULL DEFAULT '',
    md_status VARCHAR(4) NOT NULL DEFAULT '',
    auth_code VARCHAR(16) NOT NULL DEFAULT '',
    trans_id VARCHAR(64) NOT NULL DEFAULT '',
    note VARCHAR(255) NOT NULL DEFAULT '',
    ip VARCHAR(64) NOT NULL DEFAULT '',
    checks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at INT UNSIGNED NOT NULL,
    launched_at INT UNSIGNED NOT NULL DEFAULT 0,
    checked_at INT UNSIGNED NOT NULL DEFAULT 0,
    finished_at INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY saas_card_attempt_token (token),
    KEY saas_card_attempt_order (order_id, created_at),
    KEY saas_card_attempt_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
