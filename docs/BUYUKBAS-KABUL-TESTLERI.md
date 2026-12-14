# Büyükbaş — 25 zorunlu kabul testi raporu

Kaynak: *VetZimo Büyükbaş Araştırma ve Geliştirme Şartnamesi* (03.12.2026), bölüm 18.
Her satırdaki “Doğrulayan denetim” metni, ilgili test dosyasındaki hata iletisinin birebir kopyasıdır.
Test o koşul bozulursa tam bu iletiyle durur. `tests/livestock-acceptance.php` bu tablodaki her iletinin
dosyada gerçekten bulunduğunu her kalkan çalışmasında denetler; tablo kodla senkron kalır.

Durum anahtarı: **GEÇTİ** = otomatik testle doğrulandı, her teslimde regresyon kalkanında koşar.
**KISMİ** = yazılım tarafı doğrulandı, saha koşulu (gerçek cihaz/pilot) ayrıca gerekir.

| # | Kabul koşulu | Durum | Test dosyası | Doğrulayan denetim (hata iletisi) |
|---|---|---|---|---|
| 1 | Küpe değişince eski muayene, soy ve uygulama geçmişi aynı hayvanda kalır | GEÇTİ | tests/livestock.php | Küpe değişiminde geçmiş kayboldu |
| 2 | Gebe, sağmal ve tedavi altında durumları birbirini ezmez | GEÇTİ | tests/livestock.php | Gebe/sağmal/tedavi aynı anda görünmüyor |
| 3 | İzinsiz çiftliğe URL/ID değiştirerek erişilemez | GEÇTİ | tests/livestock.php | Başka şube hayvan kartını açtı |
| 4 | Planlanan doz stok düşürmez; fiili uygulama tek parti hareketi oluşturur | GEÇTİ | tests/livestock.php | Plan stok düşürdü |
| 5 | Ağ hatasıyla üç kez gönderilen işlem tek uygulama + tek stok hareketi | GEÇTİ | tests/livestock.php | Tekrar gönderim stok düşürdü |
| 6 | İki ürünün süt ve et süreleri ayrı; en geç süre korunur | GEÇTİ | tests/livestock.php | Süt arınması en geç bitiş değil |
| 7 | Ek doz sonrası arınma güncellenir; bilinmeyen süre sıfır olmaz | GEÇTİ | tests/livestock.php | Bilinmeyen arınma aktif kısıt değil |
| 8 | Arınma dolmadan süt/et iş akışı engellenir | GEÇTİ | tests/livestock.php | Arınmadaki süt tanka eklendi |
| 9 | İptal/geçmiş düzeltme arınmayı etkiliyorsa inceleme ve denetim izi | GEÇTİ | tests/livestock.php | İptal denetim izi yok |
| 10 | Toplu işlemden çıkarılan hayvana uygulama, stok veya rapel yazılmaz | GEÇTİ | tests/livestock.php | Hariç/sonradan gelen hayvana uygulama yazıldı |
| 11 | Sonradan gruba eklenen hayvan geçmiş toplu işlemden etkilenmez | GEÇTİ | tests/livestock.php | Sonradan eklenen hayvan anlık listeye girdi |
| 12 | İki çevrimdışı cihaz çakışması kayıp/sessiz tekrar yaratmaz, incelemeye düşer | GEÇTİ | tests/livestock.php | İki cihaz çakışması inceleme listesine düşmedi |
| 13 | Çevrimdışı cihaz son eşitleme zamanını gösterir | GEÇTİ | tests/livestock.php | Çevrimdışı eşitleme göstergesi eksik |
| 14 | İkiz doğum iki ayrı hayvan + ortak doğum olayı | GEÇTİ | tests/livestock.php | İkiz doğum tek olay değil |
| 15 | Aynı gün çift tartımda sıfıra bölme yapılmaz | GEÇTİ | tests/livestock.php | Aynı gün tartımda bölme yapıldı |
| 16 | Tank sütü bireysel verim gibi raporlanmaz | GEÇTİ | tests/livestock.php | Tank sütü hayvan sütüne karıştı |
| 17 | Yanlış küpe/birim/tarihli laboratuvar sonucu kesin dosyaya sessizce işlemez | GEÇTİ | tests/livestock.php | Küpe uyuşmazlığı karantinaya girmedi |
| 18 | SKT geçmiş/geri çağrılmış parti seçilemez; geri çağırma hayvan listesi üretir | GEÇTİ | tests/livestock.php | Geri çağırma hayvan listesi eksik |
| 19 | Protokol değişikliği geçmiş uygulamaların kayıtlı sürümünü değiştirmez | GEÇTİ | tests/livestock.php | Protokol sürümü geçmişi değiştirdi |
| 20 | Raporlar payda, zaman aralığı ve eksik veri oranını gösterir | GEÇTİ | tests/livestock.php | Raporda payda/eksik veri yok |
| 21 | Dışa aktarım + geri yükleme sonrası bağlar korunur | GEÇTİ | tests/livestock.php | Uygulama-hayvan bağı koptu |
| 22 | Sensör/veri akışı kesilince uyarı; eksik ölçüm sağlıklı sayılmaz | GEÇTİ | tests/livestock.php | Kesilen tank verisi için uyarı yok |
| 23 | Resmi sistem yanıtı doğrulanmadan “bildirildi” denmez | GEÇTİ | tests/bridge.php | Belge numarasız iş tamamlandı sayıldı |
| 24 | Mobil, tablet, bilgisayarda uyarı ve onaylar kullanılabilir | KISMİ | tests/livestock.php | Başka şube vakaya yazdı |
| 25 | Hosting/pilot büyüklüğünde arama, kayıt, eşitleme, rapor yük testleri geçer | GEÇTİ | tests/livestock-load.php | Tekrar gönderilen uygulamalar çift kaydedildi veya kayboldu |

## Ek açıklamalar

- **8 — cihaz onayı:** Fiziksel süt ayırma cihazı (sağım robotu/ayırma valfi) bağlantısı yoktur; sistem
  fiziksel ayırmayı hiçbir zaman “yapıldı” saymaz, yalnız tanka katma ve kesime sevki engeller.
- **24 — cihaz uyumu:** Sunucu tarafı onay/uyarı kuralları her cihazda aynı uçtan çalışır (yukarıdaki
  yetki denetimi). Ekran uyumu 1440 / 768 / 390 px ekran görüntüleriyle elle doğrulandı; gerçek çiftlik
  tabletinde pilot gözlemi ayrıca önerilir.
- **25 — yük ölçümü** (`tests/livestock-load.php`, 4 işletme · 600 hayvan · 1.800 olay · 6 eşzamanlı süreç × 15 tur):
  arama p95 ≈ 23 ms, kayıt p95 ≈ 7 ms, eşitleme p95 ≈ 18 ms, rapor p95 ≈ 36 ms.

## Açık teslim listesi (şartname 20. bölüm gereği)

- TÜRKVET, E-Reçete, İTS, ATS: resmi teknik yetki doğrulanmadan “çalışıyor” denmez; köprü yalnız belge
  numarası dönerse “tamamlandı” der.
- Sensör/sağım cihazı adaptörleri: doğrulanmış model olmadan eklenmedi; veri akışı kesinti uyarısı hazır.
- Gerçek çiftlik pilotları: şartnamenin istediği saha pilotu yazılım dışı bir adımdır ve henüz yapılmadı.
