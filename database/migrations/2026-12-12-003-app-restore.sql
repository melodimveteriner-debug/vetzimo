-- Uygulama oturumu geri yükleme anahtarı (iOS/Android çerezi kaybederse şifre sormadan yenileme, uygulama yoksa ilk istekte kendisi ekler).
ALTER TABLE identity_session ADD COLUMN IF NOT EXISTS restore_hash char(44) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD UNIQUE KEY IF NOT EXISTS identity_session_restore (restore_hash);
