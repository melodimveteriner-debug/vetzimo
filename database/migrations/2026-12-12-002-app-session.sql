-- Uygulama (telefon, tablet, masaüstü) oturumları cihazda kalıcıdır: her kullanımda 1 yıl uzar (uygulama yoksa ilk istekte kendisi ekler).
ALTER TABLE identity_session ADD COLUMN IF NOT EXISTS app tinyint(1) NOT NULL DEFAULT 0;
