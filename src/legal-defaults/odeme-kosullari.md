# Ödeme, İade ve Sorumluluk Koşulları
> Bu koşullar, {marka} üzerinden kartla (Sanal POS) ve Havale/EFT ile yapılan ödemelerde Vetzimo ({unvan}), abone işletmeler (bayi/klinik), bunların kullanıcıları ve kliniğe ödeme yapan hasta sahiplerinin hak, yükümlülük ve sorumluluklarını ilgili kanun maddeleriyle birlikte düzenler. Ödeme altyapısını etkinleştiren, ödeme başlatan veya ödeme onaylayan her taraf, ödeme ekranındaki onay kutusunu işaretleyerek bu koşulları okuduğunu, anladığını ve kendi rolü çerçevesindeki sorumluluğu kabul ettiğini beyan eder.

## 1. Taraflar ve tanımlar
- **Vetzimo:** {unvan} ({marka}), yazılım ve barındırma hizmeti sağlayıcısı.
- **Adres:** {adres}
- **MERSİS numarası:** {mersis}
- **KEP adresi:** {kep}
- **Destek ve KVKK başvuru:** {destek_eposta} · {kvkk_eposta}
- **Abone (bayi/klinik):** {marka} yazılımını abonelik veya deneme kapsamında kullanan veteriner kliniği, hastane, poliklinik ya da işletme.
- **Kullanıcı:** Abone adına yazılımı kullanan bayi yöneticisi, şube yöneticisi, veteriner hekim ve diğer personel.
- **Hasta sahibi:** Kliniğe hizmet bedelini, borcunu veya ödeme talebini kartla ya da Havale/EFT ile ödeyen gerçek veya tüzel kişi.
- **Banka:** Türkiye Ekonomi Bankası A.Ş. ("TEB") ve TEB Sanal POS (3D Pay Hosting) hizmeti; kart hamilinin kartını çıkaran banka ise "kart çıkaran banka" olarak anılır.
- **Ödeme kuruluşu:** 6493 sayılı Ödeme ve Menkul Kıymet Mutabakat Sistemleri, Ödeme Hizmetleri ve Elektronik Para Kuruluşları Hakkında Kanun uyarınca faaliyet izni bulunan PayTR Ödeme ve Elektronik Para Kuruluşu A.Ş. ("PayTR") ve benzeri kuruluşlar.
- **Ödeme kaydı:** Her ödeme denemesi için oluşturulan, tekil sipariş numarası, tutar, ödeme yolu, durum, zaman damgası, onay zamanı ve banka referansını içeren elektronik kayıt.

## 2. Ödeme yolları ve paranın akışı
### 2.1 Abonelik, paket ve ek paket ödemeleri
- Abonelik ve ek paket bedelleri, Vetzimo'nun Türkiye Ekonomi Bankası A.Ş. (TEB) nezdindeki üye işyeri hesabına **TEB Sanal POS 3D Pay Hosting** ile kartla veya Vetzimo'nun ödeme ekranında gösterilen banka hesabına **Havale/EFT** ile ödenir.
- Kart numarası, son kullanma tarihi ve güvenlik kodu (CVV) yalnızca TEB'in güvenli ödeme sayfasında girilir; bu bilgiler Vetzimo sunucularına ulaşmaz, işlenmez ve saklanmaz. 3D Secure doğrulaması kart çıkaran banka tarafından yapılır.
- Paket ancak ödeme bankanın imzalı sonucu ve ayrıca bankanın sorgu servisiyle doğrulandıktan, havalede ise tutar Vetzimo hesabına ulaşıp yönetici tarafından onaylandıktan sonra tanımlanır.

### 2.2 Hasta sahibinden kliniğe yapılan ödemeler
- Abone, hasta sahibinden kartla tahsilat için **kendi adına** Türkiye Ekonomi Bankası A.Ş. (TEB) ile üye işyeri (Sanal POS) sözleşmesi ve/veya PayTR ile mağaza sözleşmesi yapar ve bu sözleşmelerden aldığı bilgileri (TEB için Client ID, API kullanıcı adı, Store Key ve API şifresi; PayTR için mağaza numarası, mağaza anahtarı ve gizli anahtar) yazılımdaki ödeme ayarlarına kendisi girer. İki altyapı birlikte açık tutulabilir; Abone birincil altyapıyı seçer, birincisi o an açılamazsa ödeme diğer altyapıyla sürdürülür.
- Kartla yapılan ödemede tutar **doğrudan Abone'nin TEB veya PayTR hesabına** geçer. Havale/EFT'de hasta sahibi tutarı doğrudan Abone'nin ödeme ekranında gösterilen IBAN'ına gönderir.
- Vetzimo bu ödemelerde fon toplamaz, tutmaz, aktarmaz ve ödeme aracılığı yapmaz; yalnızca ödeme talebini oluşturan, bankanın ve ödeme kuruluşunun güvenli sayfasına yönlendiren ve sonucu kliniğin kayıtlarına işleyen yazılım altyapısını sağlar. Vetzimo, 6493 sayılı Kanun kapsamında ödeme hizmeti sağlayıcısı veya elektronik para kuruluşu değildir.
- Abone ile TEB veya PayTR arasındaki komisyon, blokaj, valör, taksit, harcama itirazı (chargeback) ve hesap kesim koşulları yalnızca Abone'nin bu kuruluşlarla yaptığı sözleşmeye tabidir.

## 3. Çift ödeme ve ödemesiz tahsis engeli
Yazılım aşağıdaki teknik güvenceleri uygular:
- Her ödeme denemesine tekil sipariş numarası verilir; aynı sipariş numarasıyla ikinci tahsilat yapılamaz.
- Bankadan dönen sonuç imza (hash) ile doğrulanır, ardından bankanın sorgu servisinden ayrıca teyit edilir. Tarayıcı kapansa veya bağlantı kesilse bile otomatik mutabakat sonucu banka kayıtlarıyla eşitler.
- Aynı ödeme kaydı aynı anda yalnızca bir işlemle sonuçlandırılabilir (kilitli işlem); eşzamanlı bildirimlerde tahsilat bir kez işlenir.
- Bankanın onayladığı tutar ödeme kaydındaki tutardan farklıysa kayıt otomatik işlenmez, incelemeye alınır.
- Borç başka bir yolla (ör. havale) önceden kapanmışsa sonradan gelen kart tahsilatı aynı gün iptal (void) edilmeye çalışılır; iptal mümkün olmazsa kayıt "iade bekliyor" durumuna alınır ve yetkili kişi tarafından iade edilir.
- Havale/EFT bildirimleri, tutar hesaba ulaştıktan sonra yetkili kişinin onayıyla işlenir; aynı bildirim iki kez onaylanamaz.

## 4. İptal, iade ve itirazlar
- **Abonelik bedelleri:** İade ve mahsup, VetZimo Kullanım Sözleşmesi ve Kullanım Şartları'ndaki hükümlere tabidir. Abonelik ticari ve mesleki amaçla kurulduğundan kural olarak 6502 sayılı Tüketicinin Korunması Hakkında Kanun kapsamında değildir; Abone'nin tüketici sayıldığı istisnai hâllerde, elektronik ortamda anında ifa edilen hizmetlerde cayma hakkı Mesafeli Sözleşmeler Yönetmeliği m.15/1-ğ uyarınca kullanılamaz.
- **Hasta sahibi ödemeleri:** Ödemenin dayanağı olan veteriner hizmeti, ücreti, iadesi ve bu hizmete ilişkin itirazlar Abone (klinik) ile hasta sahibi arasındadır. İade, Abone tarafından yazılımdaki "İade et" işlemiyle ya da kendi TEB/PayTR panelinden yapılır. İadenin karta yansıma süresi kart çıkaran bankanın uygulamasına bağlıdır.
- **Yetkisiz veya hatalı kart işlemleri:** Kart hamili, 5464 sayılı Banka Kartları ve Kredi Kartları Kanunu ve ilgili mevzuat uyarınca kart çıkaran bankasına harcama itirazında bulunabilir. İtiraz sürecinde banka, işlem belgelerini Abone'den veya Vetzimo'dan isteyebilir; taraflar bu belgeleri gecikmeksizin sağlar.
- **Havale/EFT hataları:** Yanlış IBAN'a, yanlış tutarla veya mükerrer gönderilen paranın iadesi için gönderici öncelikle kendi bankasına ve alıcıya başvurur. Haklı bir sebep olmaksızın kendisine para geçen taraf, 6098 sayılı Türk Borçlar Kanunu m.77 ve devamındaki sebepsiz zenginleşme hükümleri uyarınca bu tutarı iade etmekle yükümlüdür.
- **Tüketici başvuruları:** Tüketici sıfatına sahip hasta sahibi, 6502 sayılı Kanun m.68 uyarınca parasal sınırlar içinde tüketici hakem heyetine, bu sınırları aşan uyuşmazlıklarda m.73 uyarınca tüketici mahkemesine başvurabilir. Bu başvurular hizmeti sunan Abone'ye karşı yapılır.

## 5. Kişisel verilerin korunması
- **Veri sorumlusu:** Abonelik ödemelerinde Vetzimo; hasta sahibinden kliniğe yapılan ödemelerde ilgili Abone (klinik) veri sorumlusudur. Vetzimo, hasta sahibi ödemelerinde 6698 sayılı Kişisel Verilerin Korunması Kanunu ("KVKK") m.3/1-ğ anlamında veri işleyendir ve verileri yalnızca Abone'nin talimatı ve hizmetin sunulması amacıyla işler.
- **İşlenen veriler:** Ad soyad, telefon, e-posta, ödeme tutarı ve açıklaması, sipariş numarası, ödeme yolu, banka onay/referans numarası, ödeme durumu, ödeme koşullarının onay zamanı, onaylanan sürüm ve IP adresi; havalede gönderen adı ve dekont bilgisi. Kart numarasının tamamı, son kullanma tarihi ve CVV hiçbir zaman işlenmez.
- **Hukuki sebepler:** Sözleşmenin kurulması ve ifası (KVKK m.5/2-c), veri sorumlusunun hukuki yükümlülüğü (KVKK m.5/2-ç; vergi, ticaret ve suç gelirlerinin aklanmasının önlenmesi mevzuatı), bir hakkın tesisi, kullanılması veya korunması (KVKK m.5/2-e; itiraz ve uyuşmazlıklar) ve çift ödemenin, dolandırıcılığın ve yetkisiz işlemlerin önlenmesine yönelik meşru menfaat (KVKK m.5/2-f).
- **Aktarım:** Ödemenin gerçekleştirilmesi için gerekli veriler, KVKK m.8/2 uyarınca m.5/2'deki hukuki sebeplere dayanılarak Türkiye Ekonomi Bankası A.Ş. (TEB), PayTR ve kart çıkaran bankalara; kanuni yükümlülük hâlinde Mali Suçları Araştırma Kurulu, vergi idaresi, yargı mercileri ve diğer yetkili kamu kurumlarına aktarılır. Ödeme verileri yurt dışına aktarılmaz.
- **Aydınlatma:** Abone, hasta sahibini KVKK m.10 uyarınca kendi aydınlatma metniyle bilgilendirmekle yükümlüdür; yazılım bu amaçla klinik yasal metinlerini ödeme ekranında bağlantı olarak sunar.
- **Saklama:** Ödeme ve muhasebe kayıtları 6102 sayılı Türk Ticaret Kanunu m.82 uyarınca 10 yıl, vergi kayıtları 213 sayılı Vergi Usul Kanunu m.253 uyarınca 5 yıl ve 5549 sayılı Suç Gelirlerinin Aklanmasının Önlenmesi Hakkında Kanun ile ilgili mevzuatta öngörülen süreler boyunca saklanır; süre sonunda silinir, yok edilir veya anonim hâle getirilir.
- **Güvenlik:** KVKK m.12 uyarınca bağlantılar TLS ile şifrelenir; Abone'nin TEB ve PayTR anahtarları veritabanında şifreli saklanır ve arayüzde hiçbir zaman gösterilmez; ödeme kayıtlarına yalnız yetkili kullanıcılar erişir. Bir veri ihlali öğrenildiğinde KVKK m.12/5 uyarınca ilgili kişilere ve Kişisel Verileri Koruma Kurulu'na en kısa sürede bildirim yapılır.
- **Haklar:** İlgili kişiler KVKK m.11'deki haklarını veri sorumlusuna başvurarak kullanır; başvurular KVKK m.13 uyarınca en geç 30 gün içinde ücretsiz sonuçlandırılır. Hasta sahibinin ödeme verilerine ilişkin başvurusu ilgili kliniğe, Abone'nin başvurusu {kvkk_eposta} adresine yapılır.

## 6. Elektronik ticaret, fatura ve bilgilendirme
- Abone, ödeme sayfasında ve hasta sahibiyle iletişimde 6563 sayılı Elektronik Ticaretin Düzenlenmesi Hakkında Kanun m.3 uyarınca unvan, adres ve iletişim bilgilerini erişilebilir tutmakla yükümlüdür; yazılım bu bilgileri klinik yasal metinlerinden ödeme sayfasına taşır.
- Ödeme bildirimleri ve ödeme bağlantısı içeren işlem mesajları ticari elektronik ileti değildir; ancak kampanya içerikli iletiler 6563 sayılı Kanun m.6 uyarınca önceden onay gerektirir.
- Tahsil edilen bedel için fatura veya serbest meslek makbuzunun 213 sayılı Vergi Usul Kanunu m.229 ve devamı uyarınca düzenlenmesi, hizmeti sunan ve bedeli tahsil eden tarafın (abonelikte Vetzimo'nun, hasta sahibi ödemelerinde Abone'nin) yükümlülüğündedir.

## 7. Tarafların sorumluluğu ve kabul beyanı
Her taraf, aşağıda kendi rolü için sayılan yükümlülükleri ve bu yükümlülüklerin ihlalinden doğan sorumluluğu kabul ettiğini beyan eder. Hiçbir hüküm, bir tarafın kendi kastı veya ağır ihmalinden doğan sorumluluğunu kaldırmaz (6098 sayılı Türk Borçlar Kanunu m.115).

### 7.1 Vetzimo ({unvan})
- Ödeme yazılımının güvenli, kesintisiz olmaya özen gösterilerek ve doğru çalışması; banka sonucunun imza ve sorgu servisiyle doğrulanması; çift ödeme ve ödemesiz tahsis engellerinin işletilmesi; yazılımdan kaynaklanan hatalı kayıtların fark edildiğinde düzeltilmesi; veri güvenliği tedbirlerinin alınmasından sorumludur.
- Türkiye Ekonomi Bankası A.Ş. (TEB), PayTR ve kart çıkaran bankaların onay/ret kararlarından, bu kuruluşların sistemlerindeki kesinti ve gecikmelerden, komisyon, blokaj ve valör uygulamalarından, harcama itirazı sonuçlarından, Abone'nin hatalı veya yetkisiz girdiği anahtar ve IBAN bilgilerinden, hasta sahibi ile klinik arasındaki hizmet uyuşmazlıklarından sorumlu değildir; bu durumlarda kayıtları ve belgeleri sağlayarak taraflara destek olur.
- Vetzimo'nun kusuruyla doğan zararlardaki sorumluluğu VetZimo Kullanım Sözleşmesi'ndeki sınırlar içindedir; kast ve ağır ihmal ile kanunun emredici hükümleri saklıdır.

### 7.2 Abone (bayi/klinik)
- TEB ve PayTR ile kendi adına yaptığı sözleşmelerin tarafıdır; bu sözleşmelerden doğan bilgileri doğru girmek, gizli tutmak, sızdığından şüphelendiğinde derhâl değiştirmek ve bankaya bildirmekle yükümlüdür.
- Hasta sahibinden talep ettiği tutarın doğruluğundan, hizmetin ifasından, fatura/makbuz düzenlenmesinden, iade ve itirazların süresinde yanıtlanmasından, hasta sahibinin aydınlatılmasından ve ödeme kayıtlarına erişen personelin yetkilendirilmesinden sorumludur.
- İade bekleyen veya incelemedeki ödeme kayıtlarını takip etmek ve sonuçlandırmak Abone'nin yükümlülüğüdür.

### 7.3 Kullanıcı (personel)
- Yalnızca kendisine verilen yetki dahilinde ödeme talebi oluşturur, havale onaylar veya iade yapar; giriş bilgilerini kimseyle paylaşmaz.
- Yetkisiz erişim, verileri değiştirme veya kart bilgilerini kötüye kullanma; 5237 sayılı Türk Ceza Kanunu m.243 (bilişim sistemine girme), m.244 (sistemi engelleme, bozma, verileri yok etme veya değiştirme) ve m.245 (banka veya kredi kartlarının kötüye kullanılması) kapsamında suç oluşturabilir. Kullanıcının kusurlu işlemlerinden Abone, Kullanıcı ile birlikte sorumludur.

### 7.4 Hasta sahibi
- Yalnızca kendisine ait veya kullanma yetkisi bulunduğu kartla ödeme yapar; 3D Secure doğrulama kodunu kimseyle paylaşmaz.
- Havale/EFT'de doğru IBAN'ı, tutarı ve açıklamayı kullanır, dekontu saklar. Ödemeye ilişkin itirazını önce kliniğe, gerekirse kart çıkaran bankasına yöneltir.
- Hizmetin kendisine ilişkin talepleri için muhatabı kliniktir.

### 7.5 Banka ve ödeme kuruluşu
Türkiye Ekonomi Bankası A.Ş. (TEB) ve PayTR bu koşulların tarafı değildir; ödeme hizmetleri kendi sözleşmelerine, 5411 sayılı Bankacılık Kanunu, 6493 sayılı Kanun ve Bankacılık Düzenleme ve Denetleme Kurumu ile Türkiye Cumhuriyet Merkez Bankası düzenlemelerine tabidir. Bu metinde TEB'in adının ve logosunun anılması, yalnızca ödeme altyapısını tanımlamak içindir; bankanın bu koşulları onayladığı ya da Vetzimo'nun bankayı temsil ettiği anlamına gelmez.

## 8. Genel işlem koşulları ve onay
- Bu koşullar 6098 sayılı Türk Borçlar Kanunu m.20 anlamında genel işlem koşuludur. Koşullar her ödeme ve ödeme ayarı ekranında bağlantıyla okunabilir biçimde sunulur ve onay kutusu işaretlenmeden ödeme başlatılamaz (TBK m.21).
- Açık olmayan veya birden çok anlama gelen hükümler düzenleyen aleyhine yorumlanır (TBK m.23). Tüketiciye karşı 6502 sayılı Kanun m.5 anlamında haksız şart niteliğindeki hükümler kesin hükümsüzdür ve uygulanmaz; bu durum diğer hükümlerin geçerliliğini etkilemez.
- Onayın zamanı, onaylanan sürüm ve IP adresi ödeme kaydıyla birlikte saklanır.

## 9. Delil sözleşmesi
Taraflar, ödeme kayıtlarının, banka ve ödeme kuruluşu bildirimlerinin, sistem günlüklerinin ve onay kayıtlarının 6100 sayılı Hukuk Muhakemeleri Kanunu m.193 uyarınca kesin delil niteliğinde olduğunu kabul eder; karşı delil sunma hakkı saklıdır. Tüketici olan hasta sahibine karşı bu hüküm, emredici tüketici mevzuatına aykırı olmadığı ölçüde uygulanır.

## 10. Uyuşmazlıklar, değişiklik ve yürürlük
- Vetzimo ile Abone arasındaki uyuşmazlıklarda VetZimo Kullanım Sözleşmesi'ndeki yetki hükmü uygulanır. Hasta sahibi ile klinik arasındaki uyuşmazlıklarda 6502 sayılı Kanun'un tüketici hakem heyeti ve tüketici mahkemesine ilişkin emredici hükümleri saklıdır.
- Bu koşullar VetZimo Kullanım Sözleşmesi ve Kullanım Şartları'nın ayrılmaz parçasıdır. Değişiklikler yayımlandığı tarihten sonra başlatılan ödemelere uygulanır; önceki ödemeler, onaylandıkları sürüme tabidir.
- Sorularınız için {destek_eposta}, kişisel verilerle ilgili başvurularınız için {kvkk_eposta} adresine yazabilirsiniz.
