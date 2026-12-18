<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

/**
 * Satış sitesi arama motoru katmanı: sayfa başına anahtar kelimeli başlık ve açıklama, canonical, Open Graph / Twitter,
 * yapısal veri (Organization, WebSite, SoftwareApplication, BreadcrumbList), robots.txt ve sitemap.xml.
 * Sayfa dosyalarına dokunmaz; yönetim panelinden girilen başlık/açıklama varsa onlar korunur.
 */
final class MarketSeo
{
    /** Yol => [başlık (≤ 60 karakter), açıklama (≤ 160 karakter), içerik haritası adı] */
    public const PAGES = [
        '/platform' => ['Veteriner Hasta Takip Programı ve Yazılımı | VetZimo', 'VetZimo veteriner hasta takip programı ve bulut veteriner yazılımı: aşı hatırlatma, randevu, reçete, stok, kasa ve muhasebe tek yerde. Ücretsiz demo isteyin.', 'Ana sayfa'],
        '/platform/ozellikler' => ['Veteriner Programı Özellikleri: Tüm Modüller | VetZimo', 'Hasta ve aşı takibi, randevu, muayene, laboratuvar, röntgen, reçete, stok, satış, muhasebe ve hasta sahibi uygulaması. Veteriner yazılımının tüm modülleri.', 'Özellikler'],
        '/platform/ozellikler/hasta-yonetimi' => ['Veteriner Hasta Kayıt ve Dosya Takibi | VetZimo', 'Hasta kartı, mikroçip, alerji, kronik hastalık, kilo geçmişi ve tüm klinik kayıtlar tek ekranda. Veteriner hasta takip programı ile hiçbir bilgi kaybolmaz.', 'Hasta yönetimi'],
        '/platform/ozellikler/hasta-sahibi-yonetimi' => ['Hasta Sahibi ve Müşteri Takibi | VetZimo', 'Hasta sahibi kartı, borç-alacak, iletişim izinleri, ortak sahip ve bakım veren yönetimi. Veteriner kliniği için müşteri takip programı.', 'Hasta sahibi yönetimi'],
        '/platform/ozellikler/randevu' => ['Veteriner Randevu Sistemi ve Takvimi | VetZimo', 'Sürükle-bırak randevu takvimi, hekime göre görünüm, web sitesinden online randevu ve SMS/WhatsApp hatırlatma. Veteriner randevu programı.', 'Randevu sistemi'],
        '/platform/ozellikler/web-site-tasarlayici' => ['Veteriner Kliniği Web Sitesi Oluşturucu | VetZimo', 'Kodsuz veteriner kliniği web sitesi: hazır temalar, online randevu, iletişim formu ve Google yorumları. Dakikalar içinde yayında.', 'Web sitesi oluşturucu'],
        '/platform/ozellikler/evden-takip' => ['Evden Hasta Takibi ve Bakım Günlüğü | VetZimo', 'Ameliyat sonrası ve kronik hastalarda hasta sahibi evden fotoğraf ve ölçüm gönderir; acil durum kliniğe anında düşer. Evden veteriner takibi.', 'Evden takip'],
        '/platform/ozellikler/asi' => ['Veteriner Aşı Takip Programı ve Hatırlatma | VetZimo', 'Kedi, köpek ve egzotik hayvanlar için aşı takvimi, aşı sihirbazı, otomatik SMS/WhatsApp hatırlatma ve ATS kaydı. Veteriner aşı takip programı.', 'Aşı takvimi'],
        '/platform/ozellikler/muayene-tedavi' => ['Veteriner Muayene ve Tedavi Kaydı | VetZimo', 'SOAP muayene, ağrı ve vücut kondisyon skoru, ayırıcı tanı, tedavi planı ve imzalı kayıt. Sesli dikte ile hızlı veteriner muayene programı.', 'Muayene ve tedavi'],
        '/platform/ozellikler/ameliyat' => ['Veteriner Ameliyat ve Anestezi Takibi | VetZimo', 'Ameliyat planı, cerrah ve anestezi ekibi, anestezi izlem, onam formu ve ameliyat sonrası takip. Veteriner kliniği ameliyat yönetimi.', 'Ameliyat yönetimi'],
        '/platform/ozellikler/hospitalizasyon' => ['Yatan Hasta ve Yoğun Bakım Takibi | VetZimo', 'Yatış, yoğun bakım panosu, saatlik talimatlar, vital bulgular, infüzyon ve yüksek riskli ilaçta çift kontrol. Veteriner hospitalizasyon programı.', 'Hospitalizasyon'],
        '/platform/ozellikler/laboratuvar' => ['Veteriner Laboratuvar Sonuçları ve Trend | VetZimo', 'Hemogram ve biyokimya sonuçları, fotoğraftan sonuç okuma, referans aralığı, trend grafikleri ve sade dilde hasta sahibi açıklaması.', 'Laboratuvar'],
        '/platform/ozellikler/radyoloji' => ['Veteriner Röntgen ve DICOM Görüntüleyici | VetZimo', 'Röntgen, ultrason ve DICOM görüntülerini tarayıcıda açın, ölçün, hasta dosyasına ekleyin. Yapay zekâ destekli röntgen yorumu dahil.', 'Radyoloji ve DICOM'],
        '/platform/ozellikler/recete' => ['Veteriner Reçete Programı ve İTS | VetZimo', 'Tür ve kiloya göre doz, alerji ve etkileşim uyarısı, reçete çıktısı ve İTS ilaç bildirimi. Güvenli veteriner reçete yönetimi.', 'Reçete yönetimi'],
        '/platform/ozellikler/stok' => ['Veteriner İlaç ve Stok Takip Programı | VetZimo', 'İlaç stok takibi, son kullanma tarihi (FEFO), kritik stok uyarısı, sayım, depolar arası transfer ve faturadan stok girişi.', 'İlaç ve stok takibi'],
        '/platform/ozellikler/satis' => ['Veteriner Satış, Tahsilat ve Kasa Programı | VetZimo', 'Satış, tahsilat, bölünmüş ödeme, borç takibi, POS mutabakatı ve çift tahsilat engeli. Veteriner kliniği kasa ve ön muhasebe.', 'Satış ve tahsilat'],
        '/platform/ozellikler/muhasebe' => ['Veteriner Kliniği Muhasebe Programı | VetZimo', 'Gelir-gider, kasa, cari hesap, alacak takibi, kâr-zarar raporu ve e-Fatura/e-Arşiv entegrasyonu. Veteriner ön muhasebe programı.', 'Muhasebe'],
        '/platform/ozellikler/raporlama' => ['Veteriner Klinik Raporları ve Analiz | VetZimo', 'Ciro, kâr-zarar, hekim performansı, ürün ve hizmet satışları, şube karşılaştırması ve kalite göstergeleri. Grafikli veteriner raporları.', 'Raporlama'],
        '/platform/ozellikler/personel' => ['Veteriner Kliniği Personel ve Yetki Yönetimi | VetZimo', 'Rol bazlı yetkiler, görev şablonları, prim raporu, iş takibi ve iki adımlı doğrulama. Klinik ekibinizi güvenle yönetin.', 'Personel yönetimi'],
        '/platform/ozellikler/cok-subeli' => ['Çok Şubeli Veteriner Kliniği Yönetimi | VetZimo', 'Şubeleri tek panelden yönetin: şube bazlı stok, kasa, rapor, personel transferi ve merkezi görünüm. Zincir klinikler için veteriner yazılımı.', 'Çok şubeli yönetim'],
        '/platform/ozellikler/hasta-sahibi-portali' => ['Hasta Sahibi Uygulaması ve Portalı | VetZimo', 'Hasta sahipleri aşı karnesini, randevuları, tahlil sonuçlarını ve borcunu telefondan görür; online ödeme yapar. Pet sahibi uygulaması.', 'Hasta sahibi portalı'],
        '/platform/ozellikler/okc' => ['Yazar Kasa POS (ÖKC) Entegrasyonu | VetZimo', 'Satışları yazar kasa POS cihazına gönderin, fiş ve ödeme bilgisini otomatik eşleyin. Veteriner kliniği için ÖKC entegrasyonu.', 'Yazar kasa POS'],
        '/platform/ozellikler/sms' => ['Veteriner SMS Hatırlatma, Kendi Hattınızdan | VetZimo', 'Aşı, randevu ve borç hatırlatmaları kliniğinizin kendi telefon hattından SMS olarak gider; ek SMS paketi gerekmez.', 'SMS hatırlatma'],
        '/platform/ozellikler/whatsapp' => ['Veteriner WhatsApp Hatırlatma ve Mesajlaşma | VetZimo', 'Aşı ve randevu hatırlatmaları kliniğinizin kendi WhatsApp numarasından gider; hasta sahibi yanıtları gelen kutusunda toplanır.', 'WhatsApp'],
        '/platform/ozellikler/e-donusum' => ['Veteriner e-Fatura, e-Arşiv ve e-SMM | VetZimo', 'Satışlardan tek tıkla e-Arşiv, e-Fatura ve serbest meslek makbuzu. Kendi GİB veya entegratör hesabınızla, ek sözleşme gerekmeden.', 'e-Dönüşüm'],
        '/platform/ozellikler/hizmetler' => ['Veteriner Hizmet ve Fiyat Listesi | VetZimo', 'Muayene, aşı, cerrahi ve görüntüleme hizmetlerini fiyatlarıyla katalogda düzenleyin, toplu fiyat güncelleyin, satışa tek tıkla ekleyin.', 'Hizmet kataloğu'],
        '/platform/ozellikler/gelen-kutusu' => ['WhatsApp, Instagram ve SMS Tek Gelen Kutusu | VetZimo', 'WhatsApp, Instagram, Facebook, Telegram, SMS, e-posta ve web formu mesajları tek gelen kutusunda; hasta kartıyla eşleşir.', 'Gelen kutusu'],
        '/platform/ozellikler/kvkk-onay-formu' => ['KVKK Onay Formu ve Tablette İmza | VetZimo', 'Hasta sahibine kısa bağlantıyla KVKK ve ileti izni formu gönderin ya da tablette imzalatın; onaylar kayıt altında saklanır.', 'KVKK onay formu'],
        '/platform/ozellikler/bakanlik-koprusu' => ['ATS ve İTS Bildirimi: Bakanlık Kayıtları | VetZimo', 'Aşılar Aşı Takip Sistemine (ATS), reçeteli ilaçlar İlaç Takip Sistemine (İTS) klinik kaydından aktarılır; çift giriş yapmazsınız.', 'ATS ve İTS'],
        '/platform/ozellikler/sesli-komut' => ['Sesli Komut ve Dikte ile Muayene Kaydı | VetZimo', 'Bas Konuş: “Pamuk için muayene aç, ateş 39,5” deyin; muayene, kilo ve bulgular kendiliğinden dolsun. Eller serbest veteriner kaydı.', 'Sesli komut'],
        '/platform/ozellikler/akilli-bildirimler' => ['Klinik Bildirimleri ve Uyarılar | VetZimo', 'Yeni mesaj, KVKK onayı, sınır dışı tahlil, geciken aşı ve stok uyarıları web, mobil ve masaüstünde anında bildirim olarak gelir.', 'Akıllı bildirimler'],
        '/platform/ozellikler/vebot-asistan' => ['VeBot: Veteriner Hekim Asistanı | VetZimo', 'İlaç dozu, aşı takvimi, normal değerler, zehirlenmeler ve ayırıcı tanı için kliniğinizin kayıtlarıyla çalışan veteriner asistanı.', 'VeBot asistan'],
        '/platform/ozellikler/cihaz-entegrasyonu' => ['Hemogram ve Biyokimya Cihaz Entegrasyonu | VetZimo', 'Hemogram, biyokimya, kan gazı, idrar, röntgen ve ultrason cihazlarından sonuçlar otomatik olarak doğru hastanın dosyasına düşer.', 'Cihaz entegrasyonu'],
        '/platform/ozellikler/evde-hizmet-canli-rota' => ['Evde Veteriner Hizmeti ve Canlı Rota | VetZimo', 'Ev ziyaretlerini planlayın, yola çıkınca hasta sahibine tahmini varış bildirimi gitsin, ziyaret sonrası Google yorumu isteyin.', 'Evde hizmet'],
        '/platform/ozellikler/mobil-uygulamalar' => ['Veteriner Programı Android, iOS ve Masaüstü | VetZimo', 'VetZimo telefon, tablet, Windows, macOS ve Linux’ta uygulama olarak çalışır; bildirimler ve kayıtlar tüm cihazlarda eşzamanlıdır.', 'Mobil uygulamalar'],
        '/platform/ozellikler/ayarlar-merkezi' => ['Klinik Ayarları Tek Yerde | VetZimo', 'Klinik bilgileri, ekip, bildirimler, cihazlar, tema, iletişim kanalları ve entegrasyonlar tek ayar ekranında, sekmeler halinde.', 'Ayarlar merkezi'],
        '/platform/ozellikler/ilac-guvenligi' => ['Veteriner İlaç Güvenliği ve Etkileşim Uyarısı | VetZimo', 'Tür kontrendikasyonu, alerji ve ilaç etkileşimi uyarısı; yoğun bakımda yüksek riskli ilaçlarda ikinci personel onayı.', 'İlaç güvenliği'],
        '/platform/ozellikler/soap-dis-semasi' => ['SOAP Muayene ve Veteriner Diş Şeması | VetZimo', 'Vücut ve kas kondisyonu, ağrı skoru, problem listesi, imzalı muayene ve Triadan numaralı kedi-köpek diş şeması.', 'SOAP ve diş şeması'],
        '/platform/ozellikler/bakim-ekibi-sevk' => ['Sevk, İkinci Görüş ve Vaka Özeti | VetZimo', 'Ortak sahip ve bakım veren ekleyin; sevk ettiğiniz meslektaşa otomatik vaka özetini güvenli bağlantıyla gönderin.', 'Bakım ekibi ve sevk'],
        '/platform/ozellikler/kronik-takip' => ['Kronik Hastalık Takibi: Diyabet, Böbrek | VetZimo', 'Diyabet, kronik böbrek hastalığı ve kalp yetmezliği için ölçüm planı; hasta sahibi evden değer girer, sınır dışı değer kliniğe uyarı olur.', 'Kronik takip'],
        '/platform/ozellikler/fiyat-teklifi' => ['Veteriner Fiyat Teklifi ve POS Mutabakatı | VetZimo', 'Tedavi seçeneklerini fiyatıyla gönderin, hasta sahibi bağlantıdan onaylasın; bölünmüş ödeme ve şube bazlı POS gün sonu mutabakatı.', 'Fiyat teklifi'],
        '/platform/ozellikler/klinik-radar-kalite' => ['Klinik Radar ve Kalite Raporları | VetZimo', 'Gecikmiş aşı, sınır dışı tetkik, kilo kaybı ve geciken talimatlar tek listede; kayıt kalitesi ve tahsilat göstergeleri.', 'Klinik radar'],
        '/platform/ozellikler/buyukbas-koyun-keci' => ['Büyükbaş, Koyun ve Keçi Veteriner Programı | VetZimo', 'Sığır, manda, koyun ve keçi için vaka, tedavi, süt ve et arınma, toplu uygulama, üreme, sünger ve CIDR, meme sağlığı ve süt kaydı.', 'Büyükbaş'],
        '/platform/ozellikler/acil-qr-kart' => ['Evcil Hayvan Acil Durum QR Kartı | VetZimo', 'Alerji, kronik hastalık, son ilaçlar ve iletişim bilgisi tek QR kodla açılır; kayıp evcil hayvanı bulan kişi kliniği ya da sahibini arar.', 'Acil QR kart'],
        '/platform/ozellikler/yatis-bolme-plani' => ['Veteriner Pansiyon ve Yatış Bölme Planı | VetZimo', 'Pansiyon, hospitalizasyon ve yoğun bakım bölmeleri kafes görünümünde: dolu, boş ve rezerve yerler, doluluk yüzdesi, sürükle-bırak yerleştirme, şubeye özel plan.', 'Bölme planı'],
        '/platform/ozellikler/hbs-tarbil-esitleme' => ['HBS ve TARBİL Aşı, Reçete ve Stok Eşitleme | VetZimo', 'Bakanlığa bildirilecek aşı ve reçeteleri Bekliyor ve Gönderildi durumlarıyla takip edin; HBS stok miktarlarını VetZimo stoğuyla karşılaştırıp sayıma aktarın.', 'HBS ve TARBİL'],
        '/platform/ozellikler/akilli-etiketler' => ['Randevuya Gelmeme Riski ve Akıllı Etiketler | VetZimo', 'Hasta sahibinin geçmiş randevularından hesaplanan gelmeme riski rozeti; her öneride kural tabanlı veya yapay zekâ etiketi, karar hekimde.', 'Gelmeme riski'],
        '/platform/ozellikler/suru-zekasi' => ['Sürü Zekâsı: Büyükbaş Üreme ve Sürü Göstergeleri | VetZimo', 'Gebelik oranı, boş gün, buzağılama aralığı, günlük iş listesi, protokoller, meme ve tırnak sağlığı, antibiyotik karnesi ve üretici paneli tek ekranda.', 'Sürü zekâsı'],
        '/platform/ozellikler/ilac-katalogu' => ['Veteriner İlaç Kataloğu: Doz ve Arınma Süresi | VetZimo', 'Ruhsatlı 1.751 veteriner ürünü formda doğrudan seçin; uygulama yolu, kilogram başına doz, mL hesabı, süt ve et arınma süreleri ile uyarılar hazır gelir.', 'İlaç kataloğu'],
        '/platform/ozellikler/klinik-rehberi' => ['Klinik Rehberi: VetZimo Uygulama İçi Eğitim | VetZimo', 'Aşı, randevu, kayıt, ticari işlemler, iletişim ve entegrasyon konularında adım adım anlatımlar, kısa videolar ve gerçek ekran görüntüleri.', 'Klinik Rehberi'],
        '/platform/ozellikler/muayene-asistani' => ['Veteriner Muayene Asistanı: Konuşmadan SOAP Notu | VetZimo', 'Muayene boyunca hekim ile hasta sahibinin konuşmasını dinler; bitince SOAP notunu, satış kalemlerini, kontrol tarihini ve hasta sahibine sade özeti hazırlar.', 'Muayene Asistanı'],
        '/platform/ozellikler/tahlil-fotograf-okuma' => ['Hemogram ve Biyokimya Sonucunu Fotoğraftan Okuma | VetZimo', 'Hemogram, biyokimya ve kan gazı fişinin fotoğrafını çekin; değerler okunur, doğru parametreye eşlenir ve sınır dışı olanlar işaretlenir.', 'Tahlil fotoğrafından değer okuma'],
        '/platform/ozellikler/uyku-solunum-sayimi' => ['Kedi ve Köpekte Uykuda Solunum Sayımı | VetZimo', 'Hasta sahibi, uyuyan kedi veya köpeğinin dakikadaki solunum sayısını telefonuyla ölçer; sonuç evden takip ve kronik takip kayıtlarına düşer.', 'Uykuda solunum sayımı'],
        '/platform/ozellikler/videodan-topallik' => ['Videodan İnek Topallık ve Lokomosyon Skoru | VetZimo', 'İneğin yandan çekilmiş kısa yürüyüş videosundan 1–5 lokomosyon skoru önerilir; hekim onaylayınca hayvanın ayak sağlığı kaydına işlenir.', 'Videodan topallık skoru'],
        '/platform/ozellikler/barkodlu-satis' => ['Veteriner Barkodlu Satış ve İlaç Karekodu | VetZimo', 'USB ya da Bluetooth barkod okuyucuyla veya telefon ve tablet kamerasıyla ürün okutun; ilaç karekodundan ürün, parti ve son kullanma tarihi alınır.', 'Barkodlu satış ve ilaç karekodu'],
        '/platform/ozellikler/ilanlar' => ['Sahiplendirme, Kayıp ve Eş Arama İlanları | VetZimo', 'Klinik ve hasta sahipleri sahiplendirme, kayıp, bulundu ve eş arama ilanı verir; izin verilen ilanlar kliniğin web sitesinde kendiliğinden yayınlanır.', 'Sahiplendirme, kayıp ve eş ilanları'],
        '/platform/ozellikler/ekip-odul-prim' => ['Veteriner Ekip Profilleri, Ödül ve Prim Raporu | VetZimo', 'Ekip profilleri, aylık sıralama, puan ve hediye kuralları ile personel prim raporu tek sayfada; sayfayı yalnız bayi yöneticisi görür.', 'Ekip profilleri, ödüller ve prim'],
        '/platform/ozellikler/aile-fotograflari' => ['Hasta Sahibi Aile ve Anı Fotoğrafları | VetZimo', 'Hasta sahipleri ve ekip, aile ve anı fotoğraflarını ekler; onaylanan ve yayın izni verilen fotoğraflar kliniğin web sitesinde kart dizilimiyle gösterilir.', 'Aile ve anı fotoğrafları'],
        '/platform/ozellikler/yil-ozeti' => ['Klinik Yıl Özeti: Sesli ve Görselli Hikâye | VetZimo', 'Kliniğinizin yılı muayene, aşı, yeni hasta ve ciro rakamlarıyla sesli, görselli, tam ekran bir hikâyeye dönüşür; her yıl kendi verinizle yenilenir.', 'Yıl Özeti'],
        '/platform/ozellikler/ozel-gun-temalari' => ['Klinik Nabzı Özel Gün ve Hafta Temaları | VetZimo', 'Klinik Nabzı ekranı yılbaşı, bayramlar, Dünya Hayvanları Koruma Günü ve Veteriner Hekimler Günü gibi özel günlerde kendiliğinden temalanır.', 'Özel gün ve hafta temaları'],
        '/platform/ozellikler/ureme-protokolleri' => ['Senkronizasyon Protokolü ve Kulak İmplantı | VetZimo', 'Ovsynch, Presynch, CIDR ve kulak implantı protokollerini hayvana ya da gruba başlatın; her uygulama günü takvime ve hatırlatmalara kendiliğinden düşer.', 'Senkronizasyon ve üreme protokolleri'],
        '/platform/ozellikler/guzergah-hekim-cagir' => ['Saha Güzergahı, Gerçek Yol Rotası, Hekim Çağır | VetZimo', 'Günün işletme ziyaretleri gerçek yol mesafesine göre sıralanır; çiftçi “Hekim Çağır” ile talep açar, hekim yola çıkınca ve yaklaşınca bildirim alır.', 'Güzergah takvimi, Hekim Çağır ve gerçek yol rotası'],
        '/platform/ozellikler/siramatik' => ['Veteriner Sıramatik ve Bekleme Salonu Ekranı | VetZimo', 'Bekleme salonundaki hastalar sıra numarası alır; hekim tek dokunuşla çağırır, numara ve oda televizyon ekranında sesli duyurulur.', 'Sıramatik'],
        '/platform/ozellikler/asi-paketleri' => ['Peşin Satılan Aşı Paketleri ve Kalan Doz Takibi | VetZimo', 'Yavru aşı serisi veya yıllık aşı paketini peşin satın; her uygulamada paketten bir doz düşer, kalan doz hasta kartında görünür.', 'Aşı paketleri'],
        '/platform/ozellikler/coklu-kasa' => ['Veteriner Kliniği Çoklu Kasa ve Gün Sonu Sayımı | VetZimo', 'Nakit, POS ve banka kasalarını ayrı tutun; kasalar arası aktarım yapın, günü sayım farkıyla birlikte kapatın.', 'Çoklu kasa ve gün sonu'],
        '/platform/ozellikler/insan-kaynaklari' => ['Veteriner Kliniği İzin, Vardiya ve Mesai Yönetimi | VetZimo', 'Personel izin talebini uygulamadan gönderir; yönetici onaylar veya reddeder. Vardiya planı ve fazla mesai aynı ekranda.', 'İnsan kaynakları: izin, vardiya, mesai'],
        '/platform/ozellikler/patron-ekrani' => ['Klinik Patron Ekranı ve Günlük Rapor E-postası | VetZimo', 'Tahsilat, muayene, aşı, alacak, gider ve stok uyarıları tek ekranda; her akşam günün özeti şube şube e-postanıza gelir.', 'Patron ekranı ve günlük rapor e-postası'],
        '/platform/ozellikler/iys-onaylari' => ['Veteriner Kliniği İYS Onay Yönetimi | VetZimo', 'Hasta sahiplerinin SMS, arama ve e-posta izinleri İleti Yönetim Sistemi ile eşitlenir; izni olmayan kişiye ticari ileti gönderilmez.', 'İYS onay yönetimi'],
        '/platform/ozellikler/acik-api-webhook' => ['Veteriner Yazılımı Açık API ve Webhook | VetZimo', 'Randevu, hasta, satış ve stok verilerini kendi yazılımlarınıza salt okunur API ile aktarın; yeni kayıtlar webhook ile anında bildirilsin.', 'Açık API ve webhook'],
        '/platform/ozellikler/alacak-gider-vadeleri' => ['Senet, Çek ve Gider Vadesi Takibi | VetZimo', 'Senet, çek ve ileri tarihli ödemeleri satış formunda tanımlayın; tedarikçi faturaları ve giderlerin vadeleriyle birlikte tek yerden izleyin.', 'Alacaklar ve gider vadeleri'],
        '/platform/ozellikler/ozel-alan-adi' => ['Klinik Web Sitesi İçin Kendi Alan Adınız | VetZimo', 'VetZimo ile hazırladığınız klinik web sitesini kendi alan adınızda yayınlayın; güvenli bağlantı ve yönlendirmeler hazır gelir.', 'Kendi alan adınızla web sitesi'],
        '/platform/ozellikler/ciftlik-uygulamasi' => ['Çiftlik Ekibi Uygulaması ve Rasyon Hazırlayıcı | VetZimo', 'Çiftçi, çoban ve sağımcı telefondan süt, tartım ve hastalık kaydı girer; hekim klinikte rasyonu, karma çizelgesini ve resmî bildirim listesini yönetir.', 'Çiftlik ekibi uygulaması ve rasyon'],
        '/platform/ozellikler/hediye-sms' => ['Veteriner Programı Paketlerinde Hediye SMS | VetZimo', 'Hediye SMS kampanyası açıkken, seçtiğiniz paketin hediye SMS kredisi abonelik başladığında hesabınıza bir kez yüklenir; hatırlatmalara ilk günden başlarsınız.', 'Pakete hediye SMS'],
        '/platform/ozellikler/onam-formlari' => ['Veteriner Dijital Onam Formu ve E-İmza | VetZimo', 'Ameliyat, anestezi, yatış ve sahipsiz hayvan onamlarını tablette, yüz yüze ya da SMS, WhatsApp ve e-posta bağlantısıyla imzalatın.', 'Onam formları'],
        '/platform/ozellikler/is-takibi' => ['Veteriner Kliniği İş Takibi Panosu | VetZimo', 'Ekip görevlerini Yapılacak, Devam ediyor, Bekliyor ve Tamamlandı sütunlarında sürükle-bırak yönetin; atanan kişiye sesli ve yazılı bildirim.', 'İş takibi'],
        '/platform/ozellikler/hesaplayicilar' => ['Veteriner Doz, İnfüzyon ve Sıvı Hesaplayıcıları | VetZimo', 'İlaç dozu, CRI, sıvı tedavisi, enerji ihtiyacı, transfüzyon, çikolata ve ksilitol zehirlenmesi ve birim dönüşümleri tek ekranda.', 'Hesaplayıcılar'],
        '/platform/ozellikler/yogun-bakim-panosu' => ['Veteriner Yoğun Bakım Panosu | VetZimo', 'Yatan hastaların talimatları, vital bulguları ve infüzyonları kart ve saatlik çizelge görünümünde; yoğun bakım bölmelerinin doluluğu tek ekranda.', 'Yoğun bakım'],
        '/platform/ozellikler/gebelik-dogum-takibi' => ['Kedi ve Köpek Gebelik ve Doğum Takibi | VetZimo', 'Çiftleşmeden doğuma gün gün gelişim cetveli, ultrason ve röntgen kontrolleri, tahmini yavru sayısı ve anı fotoğrafları.', 'Gebelik takibi'],
        '/platform/cozumler' => ['Her Ölçekte Veteriner Kliniği İçin Çözümler | VetZimo', 'Muayenehane, klinik, poliklinik, hayvan hastanesi, çok şubeli işletme, pet otel ve büyük hayvan pratiği için veteriner yazılımı.', 'Çözümler'],
        '/platform/cozumler/muayenehane' => ['Veteriner Muayenehane Programı | VetZimo', 'Tek hekimli muayenehaneler için sade veteriner programı: hasta, aşı, randevu, reçete ve kasa. Kurulum gerektirmez, hemen başlayın.', 'Muayenehane'],
        '/platform/cozumler/klinik' => ['Veteriner Kliniği Yönetim Programı | VetZimo', 'Birden fazla hekimin çalıştığı veteriner klinikleri için randevu, muayene, laboratuvar, stok, kasa ve personel yönetimi.', 'Klinik'],
        '/platform/cozumler/poliklinik' => ['Veteriner Poliklinik Yazılımı | VetZimo', 'Poliklinikler için hekim bazlı takvim, uzmanlık alanları, sevk, laboratuvar ve görüntüleme entegrasyonu tek veteriner yazılımında.', 'Poliklinik'],
        '/platform/cozumler/hastane' => ['Hayvan Hastanesi Otomasyon Programı | VetZimo', 'Hayvan hastaneleri için yatış ve yoğun bakım, ameliyathane, laboratuvar cihazları, nöbet ve kalite raporları. Veteriner hastane otomasyonu.', 'Hayvan hastanesi'],
        '/platform/cozumler/cok-subeli' => ['Zincir ve Çok Şubeli Veteriner Klinikleri | VetZimo', 'Çok şubeli veteriner işletmeleri için merkezi raporlama, şube bazlı stok ve kasa, ortak hasta kaydı ve personel transferi.', 'Çok şubeli işletmeler'],
        '/platform/cozumler/pet-otel' => ['Pet Otel ve Pansiyon Takip Programı | VetZimo', 'Pet otel ve pansiyon için konaklama takvimi, oda planı, bakım notları, aşı kontrolü ve sahibine fotoğraflı bilgilendirme.', 'Pet otel'],
        '/platform/cozumler/buyuk-hayvan' => ['Çiftlik ve Büyük Hayvan Veteriner Programı | VetZimo', 'Sığır, manda, koyun ve keçi için sürü sağlığı, süt ve et arınma, üreme, sünger ve süt takibi; kedi-köpek kliniğiyle aynı sistemde.', 'Büyük hayvan'],
        '/platform/paketler' => ['Veteriner Programı Fiyatları ve Paketler | VetZimo', 'VetZimo veteriner programı paketlerini ve fiyatlarını karşılaştırın; özellik ve sınırları görün, online satın alın veya demo isteyin.', 'Paketler ve fiyatlar'],
        '/platform/uygulama-indir' => ['VetZimo Uygulamasını İndir: Android, iOS | VetZimo', 'VetZimo veteriner programını Android, iPhone, iPad, Windows, macOS ve Linux cihazlarınıza indirin ve kurun.', 'Uygulama indir'],
        '/platform/entegrasyonlar' => ['Veteriner Yazılımı Entegrasyonları | VetZimo', 'Laboratuvar cihazları, DICOM, ATS ve İTS, e-Fatura, yazar kasa POS, PayTR, SMS ve WhatsApp entegrasyonları tek veteriner programında.', 'Entegrasyonlar'],
        '/platform/sss' => ['Veteriner Programı Sık Sorulan Sorular | VetZimo', 'VetZimo hakkında en çok sorulan sorular: ücretsiz demo, paketler, veri aktarımı, güvenlik, KVKK, mobil uygulama ve destek.', 'Sık sorulan sorular'],
        '/platform/hakkimizda' => ['Hakkımızda: Yerli Veteriner Yazılımı | VetZimo', 'VetZimo, Türkiye’de veteriner hekimlerle birlikte geliştirilen bulut tabanlı klinik yönetim yazılımıdır. Ekibimizi ve yaklaşımımızı tanıyın.', 'Hakkımızda'],
        '/platform/gizlilik' => ['Başvuru Bilgilendirmesi | VetZimo', 'VetZimo demo ve iletişim başvurularında hangi bilgilerin neden işlendiğine dair bilgilendirme ve kişisel veri haklarınız.', 'Başvuru bilgilendirmesi'],
        '/platform/demo' => ['Ücretsiz Veteriner Programı Demosu | VetZimo', 'VetZimo veteriner klinik programını kendi kliniğinizde ücretsiz deneyin. Telefonla doğrulanan başvurularda demo hesabı hemen açılır.', 'Ücretsiz demo'],
        '/platform/iletisim' => ['İletişim ve Satış Danışmanlığı | VetZimo', 'VetZimo ekibine ulaşın: satış, kurulum, veri aktarımı ve destek soruları için formu doldurun, size dönelim.', 'İletişim'],
    ];
    /** Aynı içeriğin ikinci adresleri: canonical hedefe yönlenir, haritaya girmez. */
    public const ALIASES = ['/platform/deneme' => '/platform/demo'];
    private const BOTS = '~bot\b|crawler|spider|slurp|googlebot|bingbot|yandex|duckduck|baiduspider|applebot|facebookexternalhit|twitterbot|linkedinbot|whatsapp|telegrambot|semrush|ahrefs~i';

    public static function isBot(string $agent): bool
    {
        return $agent !== '' && preg_match(self::BOTS, $agent) === 1;
    }

    private static function canonicalPath(string $path): string
    {
        $path = self::ALIASES[$path] ?? $path;
        return $path === '/platform' ? '/' : $path;
    }

    /** Ekmek kırıntısı: Ana sayfa › bölüm › sayfa */
    private static function crumbs(string $path): array
    {
        $out = [['Ana sayfa', '/']];
        $parts = explode('/', trim($path, '/'));
        $acc = '';
        foreach ($parts as $i => $seg) {
            $acc .= '/'.$seg;
            if ($acc === '/platform') continue;
            $name = self::PAGES[$acc][2] ?? (str_starts_with($acc, '/platform/yasal') ? ($i === count($parts) - 1 ? '' : 'Yasal metinler') : '');
            if ($name !== '') $out[] = [$name, $acc];
        }
        return $out;
    }

    /**
     * @param bool $keepAdmin Yönetim panelinde başlık/açıklama girilmişse true: metinlere dokunulmaz.
     * @param array $company SiteLegal::company()
     */
    /** Stüdyonun boş SEO alanına koyduğu yer tutucu mu? (başlık = menü adı, açıklama = "VetZimo · menü adı") */
    public static function placeholder(string $path, string $title, string $description): bool
    {
        $title = trim($title); $description = trim($description);
        if ($title === '') return true;
        $label = self::PAGES[self::ALIASES[$path] ?? $path][2] ?? null;
        return $description === '' || $description === 'VetZimo · '.$title || ($label !== null && $title === $label);
    }

    public static function apply(string $html, string $path, string $origin, bool $keepAdmin, array $company, ?string $pageTitle = null, string $lang = 'tr', array $map = []): string
    {
        $tr = static fn(string $v): string => $lang === 'tr' ? $v : (MarketI18n::lookup($v, $map) ?? $v);
        $origin = rtrim($origin, '/');
        $e = static fn(string $v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $seo = self::PAGES[self::ALIASES[$path] ?? $path] ?? null;
        if ($seo && !$keepAdmin) {
            $html = preg_replace_callback('~<title>.*?</title>~s', static fn() => '<title>'.$e($tr($seo[0])).'</title>', $html, 1) ?? $html;
            $html = preg_replace_callback('~<meta name="description" content="[^"]*">~', static fn() => '<meta name="description" content="'.$e($tr($seo[1])).'">', $html, 1) ?? $html;
        }
        preg_match('~<title>(.*?)</title>~s', $html, $t);
        preg_match('~<meta name="description" content="([^"]*)">~', $html, $d);
        $title = $tr(html_entity_decode(trim($t[1] ?? 'VetZimo'), ENT_QUOTES, 'UTF-8'));
        $desc = $tr(html_entity_decode($d[1] ?? '', ENT_QUOTES, 'UTF-8'));
        $inLang = $lang === 'tr' ? 'tr-TR' : MarketI18n::HREFLANG[$lang];
        if ($desc === '' ) { $desc = $title.' · VetZimo veteriner hasta takip programı.'; $html = str_replace('</title>', '</title><meta name="description" content="'.$e($desc).'">', $html); }
        $canonical = self::ALIASES[$path] ?? $path;
        $url = $origin.($lang === 'tr' ? self::canonicalPath($path) : MarketI18n::url($lang, $canonical));
        $image = $origin.'/market-shots/og-vetzimo.png';
        $brand = (string)($company['marka'] ?? 'VetZimo') ?: 'VetZimo';
        $org = ['@type' => 'Organization', '@id' => $origin.'/#org', 'name' => 'VetZimo', 'url' => $origin.'/', 'logo' => $origin.'/vetzimo-logo.webp',
            'legalName' => (string)($company['unvan'] ?? ''), 'email' => (string)($company['destek_eposta'] ?? '')];
        if (($company['telefon'] ?? '') !== '') $org['telephone'] = (string)$company['telefon'];
        if (($company['adres'] ?? '') !== '') $org['address'] = ['@type' => 'PostalAddress', 'streetAddress' => (string)$company['adres'], 'addressCountry' => 'TR'];
        $org = array_filter($org, static fn($v) => $v !== '');
        $graph = [$org, ['@type' => 'WebSite', '@id' => $origin.'/#site', 'url' => $origin.'/', 'name' => 'VetZimo', 'inLanguage' => $inLang, 'publisher' => ['@id' => $origin.'/#org']],
            ['@type' => 'WebPage', '@id' => $url.'#page', 'url' => $url, 'name' => $title, 'description' => $desc, 'inLanguage' => $inLang, 'isPartOf' => ['@id' => $origin.'/#site']]];
        if (in_array($path, ['/platform', '/platform/ozellikler', '/platform/paketler'], true)) {
            $graph[] = ['@type' => 'SoftwareApplication', '@id' => $origin.'/#app', 'name' => 'VetZimo', 'applicationCategory' => 'BusinessApplication', 'applicationSubCategory' => $tr('Veteriner hasta takip programı'),
                'operatingSystem' => 'Web, Android, iOS, Windows, macOS, Linux', 'url' => $origin.'/', 'description' => $tr(self::PAGES['/platform'][1]), 'inLanguage' => $inLang,
                'publisher' => ['@id' => $origin.'/#org'], 'image' => $image];
        }
        $crumbs = self::crumbs(self::ALIASES[$path] ?? $path);
        if (count($crumbs) > 1) {
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(static fn($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $tr($c[0]), 'item' => $origin.($lang === 'tr' ? self::canonicalPath($c[1]) : MarketI18n::url($lang, $c[1]))], $crumbs, array_keys($crumbs))];
        }
        $ld = json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        $head = '<link rel="canonical" href="'.$e($url).'">'
            .'<meta name="robots" content="'.(isset(self::ALIASES[$path]) ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1').'">'
            .'<meta property="og:type" content="website"><meta property="og:site_name" content="VetZimo"><meta property="og:locale" content="'.MarketI18n::OG[$lang].'">'
            .implode('', array_map(static fn($l) => '<meta property="og:locale:alternate" content="'.MarketI18n::OG[$l].'">', array_diff(array_merge(['tr'], MarketI18n::LANGS), [$lang])))
            .(isset(self::ALIASES[$path]) ? '' : MarketI18n::alternates($origin, $canonical))
            .'<meta property="og:title" content="'.$e($title).'"><meta property="og:description" content="'.$e($desc).'"><meta property="og:url" content="'.$e($url).'">'
            .'<meta property="og:image" content="'.$e($image).'"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="'.$e($tr('VetZimo veteriner hasta takip programı ve yazılımı')).'">'
            .'<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="'.$e($title).'"><meta name="twitter:description" content="'.$e($desc).'"><meta name="twitter:image" content="'.$e($image).'">'
            .'<meta name="application-name" content="VetZimo"><meta name="theme-color" content="#5b3fd6">'
            .'<script type="application/ld+json">'.$ld.'</script>';
        // İç bağlantılar canonical adreslere: ana sayfa "/" ve tek demo adresi
        $html = str_replace(['href="/platform"', 'href="/platform/deneme"'], ['href="/"', 'href="/platform/demo"'], $html);
        // Eski/eksik etiketleri çıkar, tek set ekle
        $html = preg_replace('~<link rel="canonical"[^>]*>|<meta (?:name="robots"|property="og:[^"]+"|name="twitter:[^"]+")[^>]*>~', '', $html) ?? $html;
        return preg_replace('~</head>~', $head.'</head>', $html, 1) ?? $html;
    }

    public static function robots(string $origin): string
    {
        $origin = rtrim($origin, '/');
        return "# VetZimo satış sitesi\nUser-agent: *\nAllow: /\nAllow: /platform/\n"
            ."Disallow: /api/\nDisallow: /app\nDisallow: /clinic\nDisallow: /hasta-sahibi\nDisallow: /yonetim\nDisallow: /merkez\nDisallow: /giris\n"
            ."Disallow: /o/\nDisallow: /acil/\nDisallow: /vaka/\nDisallow: /teklif/\nDisallow: /odeme/\nDisallow: /*?lang=\n\n"
            ."Sitemap: {$origin}/sitemap.xml\n";
    }

    /** @param array<int,array{0:string,1:string}> $pages cpanel-market-pages.json */
    public static function sitemap(string $origin, array $pages, string $marketDir, array $legalSlugs): string
    {
        $origin = rtrim($origin, '/');
        $rows = [];
        foreach ($pages as $p) {
            $path = (string)($p[0] ?? '');
            if ($path === '' || isset(self::ALIASES[$path])) continue;
            $file = rtrim($marketDir, '/').'/'.hash('sha256', $path).'.html';
            if (!is_file($file)) continue;
            $prio = $path === '/platform' ? '1.0' : (in_array($path, ['/platform/ozellikler', '/platform/paketler', '/platform/demo'], true) ? '0.9' : (str_starts_with($path, '/platform/ozellikler/') || str_starts_with($path, '/platform/cozumler/') ? '0.8' : '0.6'));
            $rows[] = [self::canonicalPath($path), gmdate('Y-m-d', (int)filemtime($file)), $prio];
            // Her dilin kendi adresi ayrı sayfa olarak listelenir (dil bağlantıları sayfadaki hreflang etiketlerindedir).
            if (MarketI18n::translatable($path)) foreach (MarketI18n::LANGS as $lang) $rows[] = [MarketI18n::url($lang, $path), gmdate('Y-m-d', (int)filemtime($file)), number_format(max(0.1, (float)$prio - 0.1), 1, '.', '')];
        }
        foreach ($legalSlugs as $slug) $rows[] = ['/platform/yasal/'.$slug, gmdate('Y-m-d'), '0.3'];
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($rows as [$loc, $mod, $prio]) $xml .= '  <url><loc>'.htmlspecialchars($origin.$loc, ENT_XML1, 'UTF-8').'</loc><lastmod>'.$mod.'</lastmod><priority>'.$prio.'</priority></url>'."\n";
        return $xml.'</urlset>'."\n";
    }
}
