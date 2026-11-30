# Ortak web sitesi entegrasyonu (Melodim Veteriner → VetZimo bayisi)

Melodim web sitesinden alınan **randevular** ve **evde hizmet başvuruları**, bu kurulumdaki bir bayinin ("Melodim Veteriner Merkez")
kayıtlarına otomatik düşer. İki site aynı sunucuda, **ayrı veritabanlarında** durur; aralarında veritabanı paylaşımı yoktur.
Melodim, VetZimo'nun kendi randevu ve evde hizmet kurallarını çalıştıran imzalı bir uç noktayı çağırır; böylece boş saatler,
çifte rezervasyon, hizmet bölgesi ve adres doğrulamaları VetZimo'daki gerçek kurallarla yapılır.

## 1. VetZimo tarafı (bu depo)

1. ZIP içindeki dosyaları VetZimo kurulumunun üzerine yükleyin (mevcut `config.php` korunur, ona dokunmayın).
2. Bayinin **Web Sitem** sayfasında sitenin **yayında** olduğundan, **Randevu** bölümünün açık (şube, saatler, aydınlatma metni) olduğundan emin olun.
3. Bayinin **Evde Hizmet** ayarlarında: *Etkin*, *Web sitesinde başvuru aç*, aydınlatma metni ve en az bir hizmet açık olmalı.
4. `config.php` içine, `partnerIntake` anahtarını ekleyin:

```php
'partnerIntake' => [
    'melodim' => [
        'secret' => 'EN_AZ_32_KARAKTERLIK_RASTGELE_METIN',   // örn. terminalde: php -r "echo bin2hex(random_bytes(24));"
        'site'   => 'BAYI_WEB_SITESI_ADRESI',                 // Web Sitem'deki adres (slug), örn. melodim-veteriner-merkez
        'label'  => 'Melodim Web Sitesi',                     // VetZimo kayıtlarında "Kaynak" olarak görünür
        // 'ips' => ['SUNUCU_IP_ADRESI'],                     // isteğe bağlı: yalnız bu IP'lerden kabul et
    ],
],
```

5. Veritabanı tabloları (`partner_intake_nonce`, `partner_intake_log`) ilk istekte kendiliğinden oluşur. İsterseniz
   `database/migrations/2026-12-07-001-partner-intake.sql` dosyasını phpMyAdmin'den de içe aktarabilirsiniz.
6. `partnerIntake` tanımı yoksa uç nokta tamamen kapalıdır (404).

## 2. Melodim tarafı

Melodim paneli → **Botlar → VetZimo bağlantısı** (ya da Ayarlar):

| Alan | Değer |
|---|---|
| VetZimo adresi | VetZimo'nun **ana adresi** (`config.php` içindeki `origin`, ör. `https://vetzimo.com`). Başka bir alan adı ya da IP girilirse VetZimo isteği reddeder. |
| Anahtar kimliği | `melodim` (yukarıdaki anahtarın adı) |
| Ortak gizli anahtar | VetZimo `config.php` içindeki `secret` ile **birebir aynı** |
| Randevular / Evde hizmet | İkisi de varsayılan olarak açık; ayrı ayrı kapatılabilir |

Daha güvenlisi: gizli anahtarı panele değil Melodim `config.php` dosyasına yazın (`'vetzimo' => ['secret' => '…']`); o zaman veritabanında tutulmaz.

Sonra **Botlar → VetZimo durumu → Bağlantıyı sına**. Sonuç başarılıysa bayi adı, şubeler ve açık özellikler görünür. Olası hatalar:

- *Kimlik doğrulanamadı* → gizli anahtarlar farklı ya da iki sunucunun saati 5 dakikadan fazla farklı.
- *Bu anahtar tanımlı değil* → `partnerIntake` tanımı eksik ya da anahtar kimliği farklı.
- *IP izin listesinde yok* → `ips` kullandıysanız Melodim'in çıkış IP'sini ekleyin.
- *Bayi web sitesi yayında değil* → 1. bölümün 2. adımı.

## 3. Nasıl çalışır

- **Randevu:** Melodim formunda tarih seçilince VetZimo'nun gerçek boş saatleri gösterilir; saat seçilip gönderildiğinde VetZimo'da anında rezerve edilir
  ("Onay Bekliyor" ya da bayi otomatik onay açtıysa "Onaylandı"). Aynı saati iki kişi alamaz.
- **Evde hizmet:** hizmet listesi ve il/ilçe/mahalle VetZimo'dan gelir; başvuru bayinin *Evde Hizmet* başvuru listesine düşer, müşteriye takip e-postası VetZimo'dan gider.
- **Kesinti:** VetZimo kapalıyken gelen başvuru Melodim'de saklanır ve 5 dakikada bir yeniden denenir (2 dk → 6 saat arası bekleme). Aynı başvuru iki kez gitmez (Idempotency-Key).
  Kuyrukta bekleyen saat bu arada başkasına verildiyse başvuru "İletilemedi" olur ve Melodim ekibine bildirim gider.

## 4. Güvenlik

- Her istek **HMAC-SHA256 ile imzalıdır** (yöntem, adres, zaman, tek kullanımlık nonce, gövde özeti). Sır yalnızca iki sunucuda bulunur, ağa çıkmaz.
- ±5 dakikalık zaman penceresi ve **tekrar oynatma koruması** (aynı imzalı istek ikinci kez işlenmez).
- Hatalı imzalar IP başına sınırlanır (10 hata / 15 dk → 429); anahtar başına dakikada en çok 60 istek; gövde en çok 32 KB, yalnız JSON; yalnız izin verilen alanlar işlenir.
- Çerez/oturum yoktur, tarayıcıdan çağrılamaz (CORS yok). Uç nokta yanıtları `no-store` ve `noindex`.
- Melodim tarafı: tarayıcı → Melodim → VetZimo; ziyaretçi VetZimo'ya doğrudan ulaşmaz. Boş saat ve konum sorguları önbelleklenir, dakikada en çok 40 dış çağrı yapılır,
  VetZimo yanıt vermezse 60 sn devre kesici ile sitenin yavaşlaması önlenir.

## 5. Test

```bash
VETNET_TEST_DSN='mysql:host=127.0.0.1;dbname=BOS_TEST_VERITABANI;charset=utf8mb4' php tests/partner-intake.php
```

Test boş bir veritabanı ister; imza, tekrar oynatma, zaman penceresi, IP izin listesi, hız sınırı, idempotency, çifte rezervasyon ve alan doğrulamalarını denetler.
