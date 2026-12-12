-- Merkez SMS detaylı incelemesi: gönderim yolu + tarih aralığı sorguları indeksle okunur (uygulama yoksa kendisi ekler).
ALTER TABLE phone_outbox ADD KEY IF NOT EXISTS via_time (via,created_at);
