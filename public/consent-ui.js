// Klinik: Onam Formları sayfası. Şablondan onam hazırlar, hasta sahibine gönderir veya klinikte imzalatır,
// imzalı formları görüntüler ve yazdırır. Veriler /api/consents üzerinden okunur ve yazılır.
import {openSignDialog, openConsentViewer, consentStatus} from "./consent-sign.js?v=5";

const METHODS = [["sms", "SMS ile imza bağlantısı gönder (kliniğin hattından)"], ["whatsapp", "WhatsApp ile imza bağlantısı gönder"], ["email", "E-posta ile imza bağlantısı gönder"], ["clinic", "Klinikte bu cihazda imzalat"], ["in-person", "Yüz yüze imza (kimliği doğrulayarak)"], ["portal", "Hasta sahibi portalına gönder"]];

// ── Ortak maddeler: her şablonun sonuna, türüne göre eklenir. Metin oluşturulunca mühürlenir; gönderilmeden önce düzenlenebilir.
// Yer tutucular: {klinik} {hasta} {tur} {irk} {sahip} {telefon} {tarih} {islem} {hekim} {sure} {cikis} {aclik} {tutar} {odeme}
const CLAUSE = {
  beyan: `BEYAN: Hayvanımın geçmiş hastalıkları, aşı ve parazit uygulamaları, kullandığı ilaçlar, alerjileri, gebelik durumu, son 14 gün içinde ısırma olayı olup olmadığı ve aç/tok durumu hakkında verdiğim bilgilerin doğru ve eksiksiz olduğunu; yanlış veya eksik beyandan doğabilecek sonuçlardan kendimin sorumlu olduğunu beyan ederim.`,
  acil: `ACİL DURUM VE İLETİŞİM: Durumda önemli bir değişiklik olduğunda {telefon} numaralı telefondan bana ulaşılmasını kabul ederim. Bana ulaşılamayan ve beklemenin hayvanımın hayatını tehlikeye sokacağı durumlarda, hekimin hayatı korumaya yönelik zorunlu acil girişimleri (resüsitasyon, sıvı/kan desteği, acil cerrahi müdahale vb.) yapmasına onay veriyorum. Telefon numaramın değişmesi hâlinde kliniğe bildirmek benim sorumluluğumdadır.`,
  sonuc: `SONUÇ GARANTİSİ YOKTUR: Veteriner hekimlik hizmetinin bir sonuç taahhüdü değil, özen yükümlülüğü olduğunu; tüm özene rağmen tedavinin beklenen sonucu vermeyebileceğini, komplikasyon gelişebileceğini veya hayvanımın kaybedilebileceğini; bu durumların ücret yükümlülüğümü ortadan kaldırmadığını kabul ederim.`,
  ucret: `ÜCRET VE ÖDEME: Formda belirtilen işlemlerin tahmini toplam bedeli {tutar} olup ödeme şekli {odeme} olarak belirlenmiştir. Tedavi sırasında gerekli görülen ek tetkik, ilaç, sarf malzemesi, işlem veya yatış günleri ayrıca ücretlendirilir; önemli ek masraflar için önceden bilgilendirileceğim. Toplam bedeli en geç taburculuk / teslim anında ödemeyi kabul ederim. Ödenmeyen bedel için kliniğin yasal yollara başvurabileceğini; bu durumda yasal faiz, icra ve yargılama giderleri ile avukatlık ücretinin tarafıma ait olacağını kabul ederim.`,
  teslim: `TESLİM ALMA, TERK VE FERAGAT: Hayvanımı, hekimin bildireceği taburcu / çıkış zamanında ({cikis}) teslim almayı taahhüt ederim. Çıkış zamanından itibaren 3 (üç) gün içinde hayvanımı teslim almaz, ek süre için kliniğe yazılı olarak başvurmaz ve kliniğin bu süre içinde telefon, SMS veya WhatsApp ile yaptığı bildirimlere dönüş yapmazsam;
 a) hayvanım üzerindeki mülkiyet, zilyetlik ve her türlü haktan kendi isteğimle FERAGAT ETMİŞ sayılacağımı,
 b) kliniğin hayvanı 5199 sayılı Hayvanları Koruma Kanunu ve ilgili mevzuata uygun şekilde yerel yönetimin hayvan bakımevine teslim etme, bakımını sürdürme veya uygun bir aileye sahiplendirme hakkına sahip olduğunu,
 c) teslim alınmayan günler için günlük bakım / barınma / yatış ücretinin işlemeye devam edeceğini ve o güne kadar oluşan muayene, tedavi, ilaç, bakım, barınma ve nakil bedellerinin tamamını ödeme yükümlülüğümün feragatle sona ermeyeceğini,
 d) 5199 sayılı Kanun uyarınca hayvanların terk edilmesinin yasak olduğunu; terk nedeniyle uygulanabilecek idari para cezası ile doğabilecek her türlü hukuki ve cezai sorumluluğun tamamen bana ait olduğunu, bu nedenle kliniğe ve çalışanlarına hiçbir sorumluluk yüklenemeyeceğini
kabul ve beyan ederim.`,
  kvkk: `KİŞİSEL VERİLER: Kimlik ve iletişim bilgilerim ile hayvanıma ait sağlık kayıtlarının 6698 sayılı Kişisel Verilerin Korunması Kanunu kapsamında; hizmetin sunulması, kayıt tutma ve yasal yükümlülüklerin yerine getirilmesi, gerektiğinde resmî kurumlara bildirim ve olası uyuşmazlıklarda delil olarak kullanılması amacıyla {klinik} tarafından işlenip saklanacağı konusunda bilgilendirildim. Aydınlatma metnine klinikten ulaşabilirim.`,
  gorsel: `GÖRÜNTÜ KAYDI: Tıbbi kayıt, takip ve gerektiğinde ikinci görüş amacıyla hayvanımın fotoğraf, video, röntgen ve ultrason görüntülerinin alınıp saklanmasına onay veriyorum. Bu görüntüler, açık iznim olmadan tanıtım amacıyla kullanılmaz.`,
  esya: `EŞYA VE KAÇMA RİSKİ: Teslim ettiğim eşyalar (tasma, mama, battaniye, ilaç vb.) kayıt altına alınmıştır; kayıtta yer almayan eşyalardan klinik sorumlu tutulamaz. Tüm önlemlere rağmen hayvanın kafes / bölmede kendine zarar verme (dikiş koparma, kateter çekme vb.) riski bulunduğunu, bunun için gerekirse koruyucu yaka veya sedasyon uygulanabileceğini kabul ederim.`,
  uyusmazlik: `UYUŞMAZLIK: Bu formdan doğabilecek uyuşmazlıklarda, yürürlükteki parasal sınırlar dâhilinde Tüketici Hakem Heyetleri, bu sınırları aşan durumlarda Tüketici Mahkemeleri yetkilidir.`,
  eimza: `ELEKTRONİK ONAY: Bu formu okuyup anladığımı, sorularımın yanıtlandığını ve formu baskı altında kalmadan kendi özgür irademle onayladığımı; el yazısı imzamın görüntüsüyle elektronik ortamda onaylanan bu belgenin mühürlendiğini (SHA-256), sonradan değiştirilemeyeceğini ve ıslak imzalı belge yerine geçtiğini kabul ederim. Bir örneği tarafıma verilebilir.`,
};
const clauses = (...keys) => "\n\n" + keys.map(k => CLAUSE[k]).join("\n\n");
const FULL = ["beyan", "acil", "sonuc", "ucret", "teslim", "esya", "kvkk", "gorsel", "uyusmazlik", "eimza"];
const NO_STAY = ["beyan", "acil", "sonuc", "ucret", "kvkk", "gorsel", "uyusmazlik", "eimza"];

export const CONSENT_TEMPLATES = [
  {key: "surgery", type: "surgery", title: "Ameliyat ve anestezi onam formu", body:
`{klinik} bünyesinde, sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana {tarih} tarihinde "{islem}" işleminin uygulanmasına onay veriyorum.

1. BİLGİLENDİRME: Hekim tarafından hayvanın mevcut durumu, tanı, planlanan işlem, beklenen faydalar, işlemin yapılmaması hâlinde olası sonuçlar ve alternatif tedavi seçenekleri bana anlaşılır şekilde açıklandı; sorularım yanıtlandı.
2. ANESTEZİ RİSKİ: Genel anestezi ve sedasyonun, önceden yapılan muayene ve tetkikler normal olsa bile, nadir de olsa alerjik reaksiyon, solunum depresyonu, kalp ritim bozukluğu, kalp-solunum durması ve ölüm gibi ciddi komplikasyonlara yol açabileceği konusunda bilgilendirildim. Yaş, ırk (özellikle basık burunlu ırklar), obezite, kalp-böbrek-karaciğer hastalıkları bu riski artırır.
3. ÖN TETKİKLER: Anestezi öncesi kan tahlili, röntgen, EKG gibi tetkikler önerildi. Önerilen tetkikleri yaptırmayı reddettiysem, bunun anestezi riskini artırabileceğini kabul ederim.
4. AÇLIK: Açlık durumu: {aclik}. Hayvanın son 8-12 saattir yemek yemediğini (su hariç) beyan ederim; tok olması hâlinde kusma ve aspirasyon (akciğere kaçma) riskinin arttığı, işlemin ertelenebileceği bana açıklandı.
5. EK GİRİŞİM: Ameliyat sırasında beklenmedik bir bulguyla (tümör, iç kanama, yabancı cisim, organ hasarı vb.) karşılaşılması hâlinde, hayvanın sağlığı için zorunlu ek girişimlerin yapılmasına; mümkünse önce bana telefonla ulaşılmasına onay veriyorum.
6. AMELİYAT SONRASI: Kanama, enfeksiyon, dikiş açılması, seroma, ağrı, iyileşmenin gecikmesi, anestezi sonrası geç uyanma gibi komplikasyonlar olabileceği; taburculukta verilecek ilaç, yara bakımı, koruyucu yaka (elizabet yakalık), hareket kısıtlaması ve kontrol randevusu talimatlarına uyulmamasından doğacak sorunlardan kliniğin sorumlu tutulamayacağı bana anlatıldı.
7. DOKU VE NUMUNE: Çıkarılan doku veya organların gerektiğinde patolojik incelemeye gönderilebileceğini, bunun ayrıca ücretlendirileceğini; aksi belirtilmedikçe tıbbi atık olarak imha edileceğini kabul ederim.
8. YATIŞ: Planlanan kalış süresi {sure} olup tahmini çıkış {cikis} olarak bildirildi.

Sorumlu hekim: {hekim}` + clauses(...FULL)},
  {key: "anesthesia", type: "general", title: "Sedasyon / anestezi onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana {tarih} tarihinde "{islem}" için sedasyon veya genel anestezi uygulanmasına onay veriyorum.

1. Anestezi öncesi muayene ve gerekli görülen tetkikler (kan tahlili, röntgen, EKG vb.) hakkında bilgilendirildim.
2. Sağlıklı görünen hayvanlarda bile anestezinin nadir de olsa alerjik reaksiyon, solunum ve dolaşım bozukluğu, kalp-solunum durması ve ölüm dâhil ciddi yan etkileri olabileceğini anladım.
3. Açlık durumu: {aclik}. Bildiğim tüm sağlık sorunlarını ve kullandığı ilaçları hekime bildirdiğimi beyan ederim.
4. Uyanma sürecinde hayvanın gözetim altında tutulacağı; eve dönüşte sendeleme, uyuşukluk ve iştahsızlığın 24 saate kadar sürebileceği, bu sürede düşme ve boğulma riskine karşı gözetim altında tutmam gerektiği konusunda bilgilendirildim.

Sorumlu hekim: {hekim}` + clauses(...NO_STAY)},
  {key: "stay", type: "stay", title: "Yatarak tedavi (hospitalizasyon) onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvanın {tarih} tarihinden itibaren {klinik} bünyesinde yatarak tedavi görmesine onay veriyorum.

1. Hayvanın tanısı, planlanan tedavi, tahmini yatış süresi ({sure}; tahmini çıkış {cikis}) ve tahmini maliyeti hakkında bilgilendirildim.
2. Yatış süresince hekimin gerekli gördüğü ilaç, serum (sıvı) tedavisi, kan alma, tetkik, beslenme sondası ve tıbbi girişimlerin uygulanmasına onay veriyorum; anestezi veya cerrahi gerektiren büyük girişimler için ayrıca bilgilendirileceğim.
3. Klinikte gece boyunca sürekli personel bulunmayabileceği; izlemin hekimin belirlediği aralıklarla yapılacağı konusunda bilgilendirildim. 7/24 yoğun bakım gerekirse sevk seçeneği bana sunuldu.
4. Tüm özene rağmen tedavi sürecinde hayvanın durumunun kötüleşebileceğini veya kaybedilebileceğini anladım. Hayvanın kaybedilmesi hâlinde cenaze / kremasyon işlemleri için benimle iletişime geçilecektir; 3 gün içinde tercih bildirmezsem kliniğin yasal mevzuata uygun şekilde imha işlemini yapabileceğini kabul ederim.
5. Ziyaret saatlerine ve klinik kurallarına uyacağımı; enfeksiyon kontrolü nedeniyle bazı bölümlerin ziyarete kapalı olabileceğini kabul ederim.
6. Bulaşıcı hastalık şüphesinde hayvanın izolasyon bölümünde tutulacağını ve izolasyon ücretinin farklı olabileceğini kabul ederim.

Sorumlu hekim: {hekim}` + clauses(...FULL)},
  {key: "boarding", type: "stay", title: "Pansiyon (konaklama) sözleşmesi", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvanı {tarih} tarihinden itibaren {klinik} pansiyonunda konaklaması için teslim ediyorum. Konaklama süresi: {sure}; teslim alma: {cikis}.

1. AŞI VE PARAZİT: Hayvanın karma (ve kedilerde üçlü) aşıları, kuduz aşısı ile iç-dış parazit uygulamalarının güncel olduğunu beyan ederim. Aşıları eksikse kliniğin aşı / parazit uygulaması yapmasına veya hayvanı kabul etmemesine onay veriyorum.
2. SAĞLIK DURUMU: Konaklama süresince hastalık belirtisi görülürse hekimin muayene, tetkik ve gerekli tedaviyi yapmasına onay veriyorum; ücreti tarafıma aittir. Ortam değişikliğine bağlı stres ishali, iştahsızlık ve kilo kaybı görülebileceği bana açıklandı.
3. BULAŞICI HASTALIK: Tüm önlemlere rağmen kalabalık ortamda bulaşıcı hastalık (kennel öksürüğü vb.) riski bulunduğunu kabul ederim.
4. BAKIM TALİMATLARI: Beslenme, ilaç ve özel bakım talimatlarımı eksiksiz bildirdim. Kendi mamasını getirmediysem kliniğin uygun mamayı vermesini kabul ederim.
5. SÜRE UZATMA: Teslim tarihini değiştirmek istersem en az 1 gün önceden kliniğe bildireceğim. Belirtilen tarihte teslim almazsam ek günlerin günlük konaklama ücreti üzerinden ücretlendirileceğini kabul ederim.
6. DAVRANIŞ: Hayvanın saldırganlık, kaçma, kafes kemirme gibi davranışlarını bildirdim; bildirilmeyen davranışlardan doğacak zararlardan sorumluyum.` + clauses("beyan", "acil", "ucret", "teslim", "esya", "kvkk", "gorsel", "uyusmazlik", "eimza")},
  {key: "treatment", type: "general", title: "Tedavi ve masraf onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana {tarih} tarihinde önerilen "{islem}" tedavisinin uygulanmasına onay veriyorum.

1. Tanı, tedavi seçenekleri, olası yan etkiler (alerjik reaksiyon, kusma, ishal, enjeksiyon yerinde şişlik vb.) ve beklenen sonuçlar hakkında bilgilendirildim.
2. Tahmini maliyet bana bildirildi; tedavi sürecinde değişiklik gerekirse önceden bilgilendirileceğim.
3. Hekim tarafından verilen ilaç ve bakım talimatlarına, kontrol randevularına uyacağımı; talimatlara uyulmamasından doğacak sonuçlardan kliniğin sorumlu tutulamayacağını kabul ederim.
4. Ayaktan tedavi edilen hayvanın klinikte kalması gerekirse, planlanan kalış süresi {sure} olup tahmini çıkış {cikis} olarak bildirildi.

Sorumlu hekim: {hekim}` + clauses(...FULL)},
  {key: "neuter", type: "surgery", title: "Kısırlaştırma (ovariohisterektomi / kastrasyon) onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvanın {tarih} tarihinde kısırlaştırılmasına ("{islem}") onay veriyorum.

1. İşlemin kalıcı olduğu, hayvanın bir daha üreyemeyeceği; dişilerde yumurtalık ve rahmin, erkeklerde testislerin çıkarıldığı bana açıklandı.
2. Kısırlaştırmanın kilo alma eğilimi, nadiren idrar kaçırma ve tüy yapısında değişiklik gibi uzun dönem etkileri olabileceği, beslenmenin buna göre düzenlenmesi gerektiği konusunda bilgilendirildim.
3. Hayvanın kızgınlık döneminde veya gebe olması hâlinde riskin ve ücretin artabileceğini; gebelik saptanırsa işleme devam edilmesi kararının benimle görüşüleceğini kabul ederim.
4. Açlık durumu: {aclik}. Anestezi riskleri, ameliyat sonrası yara bakımı, 10-14 gün koruyucu yaka kullanımı, yalama ve dikiş açılması riski bana anlatıldı.
5. Kalış süresi: {sure}; tahmini çıkış: {cikis}.

Sorumlu hekim: {hekim}` + clauses(...FULL)},
  {key: "dental", type: "surgery", title: "Diş taşı temizliği ve ağız içi işlemler onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana {tarih} tarihinde genel anestezi altında diş taşı temizliği ve gerekli ağız içi işlemlerin ("{islem}") yapılmasına onay veriyorum.

1. Ağız içinin ancak anestezi altında tam değerlendirilebileceği; muayenede görülmeyen hasarlı, sallanan veya enfekte dişlerin çekilmesinin gerekebileceği ve çekilecek diş sayısına göre ücretin değişebileceği bana açıklandı.
2. İşlem sonrası birkaç gün ağrı, hafif kanama, iştahsızlık ve ağız kokusunda geçici değişiklik görülebileceğini; yumuşak mama ve ağız bakımı talimatlarına uymam gerektiğini kabul ederim.
3. Açlık durumu: {aclik}. Anestezi riskleri hakkında bilgilendirildim.

Sorumlu hekim: {hekim}` + clauses(...NO_STAY)},
  {key: "transfusion", type: "general", title: "Kan transfüzyonu onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana, hekimin gerekli gördüğü durumda kan veya kan ürünü transfüzyonu yapılmasına onay veriyorum.

1. Transfüzyon öncesi kan grubu / çapraz uyum testlerinin yapılacağı konusunda bilgilendirildim.
2. Testlere rağmen ateş, kaşıntı, kusma, alerjik reaksiyon, hemoliz, sıvı yüklenmesi ve nadiren hayatı tehdit eden reaksiyonlar görülebileceğini anladım.
3. Uygun donör veya kan ürünü bulunmasının zaman alabileceğini; donör kan ücretinin ayrıca yansıtılacağını kabul ederim.
4. Transfüzyon süresince ve sonrasında hayvanın yakından izleneceğini biliyorum.

Sorumlu hekim: {hekim}` + clauses(...FULL)},
  {key: "diagnostic", type: "general", title: "Tetkik ve görüntüleme (kan alma, röntgen, ultrason, biyopsi) onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvana {tarih} tarihinde "{islem}" tetkiklerinin yapılmasına onay veriyorum.

1. Kan alma ve damar yolu açma sırasında morarma, hafif kanama ve geçici ağrı olabileceğini anladım.
2. Röntgen / ultrason çekimi için hayvanın hareketsiz kalması gerektiğinde sedasyon uygulanabileceğini; sedasyon risklerinin ayrıca açıklandığını kabul ederim.
3. Biyopsi / ince iğne aspirasyonu gibi girişimlerde kanama ve enfeksiyon riski bulunduğunu; örneklerin dış laboratuvara gönderilebileceğini ve sonuç süresinin laboratuvara bağlı olduğunu kabul ederim.
4. Tetkik sonuçlarının kesin tanı koymayabileceği, ek tetkik gerekebileceği bana açıklandı.

Sorumlu hekim: {hekim}` + clauses(...NO_STAY)},
  {key: "stray", type: "general", title: "Sahipsiz hayvan teslim, tedavi ve sorumluluk formu", body:
`{tarih} tarihinde, sahibi bilinmeyen ve formun başında tarif edilen hayvanı ({tur}{irk}) {klinik} kliniğine kendi isteğimle getirdim ve tedavisi için teslim ediyorum.

1. GETİRİLME: Hayvanın bulunduğu yer, bulunma şekli ve getirilme nedeni formun başındaki bilgilerde doğru olarak yazılmıştır. Hayvanın sahibini tanımadığımı, başkasına ait olduğunu bildiğim bir hayvanı sahibinin rızası dışında getirmediğimi beyan ederim.
2. SAHİP ARAMA: Kliniğin hayvanda mikroçip okuması yapacağını; çip veya kimlik bulunursa kayıtlı sahibe ve gerekirse belediyeye / il-ilçe tarım ve orman müdürlüğüne bildirim yapacağını kabul ederim. Asıl sahip ortaya çıkarsa hayvanın ona teslim edileceğini bilirim.
3. TEDAVİ: Hayvanın geçmişi bilinmediği için aşı, hastalık ve davranış durumunun bilinmediğini; hekimin gerekli gördüğü muayene, tetkik, ilaç, yatış ve acil cerrahi girişimleri yapmasına, ağır ve tedavisi mümkün olmayan acı çeken hayvanlarda hekimin değerlendirmesiyle ötanazi kararı verilebileceğine onay veriyorum.
4. ISIRMA / ZOONOZ: Sahipsiz hayvanların kuduz dâhil hayvandan insana geçebilen hastalıklar taşıyabileceği konusunda bilgilendirildim. Hayvan beni veya bir başkasını ısırdı / tırmaladıysa bunu kliniğe bildirdim; en yakın sağlık kuruluşuna başvurmanın benim sorumluluğumda olduğunu biliyorum.
5. MASRAF: Tedavi masraflarını kimin karşılayacağı formun başında belirtilmiştir. Masrafları ben üstlendiysem, belirtilen tutar ve ödeme şeklini kabul ederim.
6. TEDAVİ SONRASI: Tedavi sonunda hayvanı teslim alacaksam, bakımını üstleneceğimi veya 5199 sayılı Hayvanları Koruma Kanunu'na uygun şekilde yerel yönetime / hayvan bakımevine teslim edileceğini kabul ederim. Hayvanı alıp sokağa veya başka bir yere bırakmanın (terk) yasak olduğunu biliyorum.
7. Kalış süresi: {sure}; tahmini çıkış: {cikis}.

Sorumlu hekim: {hekim}` + clauses("beyan", "acil", "sonuc", "ucret", "teslim", "kvkk", "gorsel", "uyusmazlik", "eimza")},
  {key: "euthanasia", type: "general", title: "Ötanazi onam formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvanın, hekimin değerlendirmesi ve bilgilendirmesi sonucunda, acısını sonlandırmak amacıyla ötanazi ile uyutulmasına kendi özgür irademle onay veriyorum.

1. Hayvanın son 14 gün içinde kimseyi ısırmadığını ve bildiğim kadarıyla kuduz şüphesi taşımadığını beyan ederim. Isırma öyküsü varsa yasal gözlem sürecinin uygulanacağını kabul ederim.
2. Bu hayvanın yasal sahibi olduğumu ya da sahibi adına karar vermeye yetkili olduğumu; başka hak sahipleri tarafından ileri sürülebilecek taleplerden kendimin sorumlu olduğunu beyan ederim.
3. İşlemin geri dönüşü olmadığını, işlem öncesi sakinleştirici uygulanacağını ve işlem sırasında istemsiz kas hareketleri, son nefes benzeri refleksler görülebileceğini anladım.
4. Cenaze tercihim (eve teslim / toplu yakma / bireysel kremasyon / belediye) hekim ile görüşülmüştür; 3 gün içinde teslim alınmayan cenazenin mevzuata uygun şekilde imha edileceğini kabul ederim.

Sorumlu hekim: {hekim}` + clauses("beyan", "ucret", "kvkk", "uyusmazlik", "eimza")},
  {key: "refusal", type: "general", title: "Tedaviyi reddetme / hekim tavsiyesine rağmen taburculuk formu", body:
`Sorumluluğunu üstlendiğim {hasta} ({tur}{irk}) isimli hayvan için hekim tarafından önerilen "{islem}" tedavisini / yatışını {tarih} tarihinde kendi isteğimle REDDEDİYORUM ve hayvanı hekim tavsiyesine rağmen teslim alıyorum.

1. Hekim, önerilen tedavinin / yatışın yapılmaması hâlinde hayvanın durumunun kötüleşebileceğini, kalıcı hasar oluşabileceğini veya hayvanın kaybedilebileceğini bana açıkça anlattı.
2. Bu kararımdan doğacak tüm sonuçların sorumluluğunun bana ait olduğunu; kliniğin ve hekimin bu nedenle sorumlu tutulamayacağını kabul ederim.
3. Bu tarihe kadar yapılan muayene, tetkik ve tedavilerin bedelini ödeyeceğimi kabul ederim.
4. Fikrimi değiştirirsem kliniğe yeniden başvurabileceğim bana söylendi.

Sorumlu hekim: {hekim}` + clauses("beyan", "ucret", "kvkk", "uyusmazlik", "eimza")},
];

const SPECIES = ["Köpek", "Kedi", "Kuş", "Tavşan", "Kemirgen", "Sürüngen", "Diğer"];
const REASONS = ["Trafik kazası / travma", "Yaralı bulundu", "Hasta / halsiz bulundu", "Zehirlenme şüphesi", "Doğum / yavru", "Kısırlaştırma (sokak hayvanı)", "Belediye / barınak sevki", "Diğer"];
const PAYERS = ["Getiren kişi", "Belediye", "Hayvan hakları derneği / gönüllü", "Klinik (ücretsiz)", "Belirlenecek"];
const FASTING = [["", "Belirtilmedi"], ["Aç (son 8-12 saattir yemek yemedi, su serbest)", "Aç (8-12 saat)"], ["Tok", "Tok"], ["Kısmen aç (son yemek 8 saatten az önce)", "Kısmen aç (8 saatten az)"], ["Bilinmiyor", "Bilinmiyor"]];
const PAYMENTS = [["Nakit", "Nakit"], ["Kredi / banka kartı", "Kart"], ["Havale / EFT", "Havale / EFT"]];
const WHEN = ["Taburculukta / teslimde", "İşlem öncesi peşin", "Ön ödeme + kalanı taburculukta"];

/** T.C. kimlik numarası denetimi (11 hane, algoritma). */
export function validTc(value) {
  const d = String(value || "").replace(/\D/g, "");
  if (!/^[1-9]\d{10}$/.test(d)) return false;
  const n = [...d].map(Number);
  const tenth = ((n[0] + n[2] + n[4] + n[6] + n[8]) * 7 - (n[1] + n[3] + n[5] + n[7])) % 10;
  return (tenth + 10) % 10 === n[9] && n.slice(0, 10).reduce((a, b) => a + b, 0) % 10 === n[10];
}
const money = v => new Intl.NumberFormat("tr-TR", {style: "currency", currency: "TRY"}).format(Number(v) || 0);
const num = v => { const x = Number(String(v ?? "").replace(/\s/g, "").replace(",", ".")); return Number.isFinite(x) && x >= 0 ? x : 0; };

/** Ücret hesabı: ara toplam, indirim (₺ veya %), ödenecek. */
export function priceSummary(info) {
  const subtotal = (info.items || []).reduce((s, it) => s + num(it.price) * Math.max(1, num(it.qty) || 1), 0);
  const raw = num(info.discount);
  const discount = Math.min(subtotal, info.discountType === "%" ? subtotal * Math.min(100, raw) / 100 : raw);
  return {subtotal, discount, total: Math.max(0, subtotal - discount), deposit: Math.min(num(info.deposit), Math.max(0, subtotal - discount))};
}

/** Tahmini çıkış: başlangıç + kalış süresi (saat/gün). */
export function exitTime(start, amount, unit) {
  const n = num(amount);
  if (!n || n > (unit === "saat" ? 87600 : 3650)) return null;
  const base = start ? new Date(start) : new Date();
  if (Number.isNaN(base.getTime())) return null;
  const out = new Date(base.getTime() + n * (unit === "saat" ? 3600e3 : 86400e3));
  return Number.isNaN(out.getTime()) ? null : out;
}

/** Formun başına eklenen bilgi bloğu (imzalanan metnin parçasıdır). */
export function infoBlock(info, data = {}) {
  const L = [];
  const line = (label, value) => { if (value) L.push(label + ": " + value); };
  L.push("FORM BİLGİLERİ");
  line("Klinik", data.klinik);
  line("Tarih", data.tarihSaat || data.tarih);
  if (info.stray) {
    line("Hayvan", ["SAHİPSİZ", info.species, data.hastaAdi].filter(Boolean).join(" · "));
    line("Tanımı", info.markings);
    line("Bulunduğu yer", info.foundAt);
    line("Getirilme nedeni", [info.reason, info.reasonNote].filter(Boolean).join(" — "));
    line("Masrafları karşılayan", info.payer);
  } else {
    line("Hasta", [data.hastaAdi, data.tur, data.irkAdi].filter(Boolean).join(" · "));
  }
  L.push("");
  L.push(info.stray ? "HAYVANI GETİREN / SORUMLULUĞU ÜSTLENEN KİŞİ" : "HASTA SAHİBİ");
  line("Ad soyad", info.name);
  line("T.C. kimlik no", info.tc);
  line("Telefon", info.phone);
  line("Adres", info.address);
  L.push("");
  L.push("İŞLEM BİLGİLERİ");
  line("Açlık durumu", info.fasting);
  const stay = num(info.stayAmount) ? num(info.stayAmount) + " " + (info.stayUnit === "saat" ? "saat" : "gün") : "";
  line("Toplam kalış süresi", stay && (stay + (data.cikis && data.cikis !== "hekimin bildireceği taburcu zamanı" ? " (tahmini çıkış: " + data.cikis + ")" : "")));
  const items = (info.items || []).filter(it => it.name);
  if (items.length) {
    L.push("Yapılacak işlemler:");
    for (const it of items) L.push("  - " + it.name + (num(it.qty) > 1 ? " × " + num(it.qty) : "") + (num(it.price) ? " ........ " + money(num(it.price) * Math.max(1, num(it.qty) || 1)) : ""));
    const p = priceSummary(info);
    if (p.subtotal) {
      L.push("Ara toplam: " + money(p.subtotal) + (p.discount ? " · İndirim: " + money(p.discount) + (info.discountType === "%" ? " (%" + num(info.discount) + ")" : "") : "") + " · ÖDENECEK TOPLAM: " + money(p.total));
    }
  }
  line("Ödeme şekli", [info.payment, info.paymentWhen, num(info.deposit) ? "ön ödeme " + money(priceSummary(info).deposit) : ""].filter(Boolean).join(" · "));
  return L.join("\n");
}

function el(tag, text = "", props = {}) {
  const node = document.createElement(tag);
  if (text) node.textContent = text;
  Object.assign(node, props);
  return node;
}
function preserve(node) { node.setAttribute("data-ui-preserve", ""); node.dir = "auto"; return node; }

export function fillTemplate(template, data) {
  return template.replace(/\{(\w+)\}/g, (_, key) => data[key] ?? "");
}

export function mountConsents(root, api) {
  const {tr} = api;
  const ui = {filter: "pending", items: [], loading: true, draft: null, error: ""};
  const patientId = api.patientId || "";
  const fmt = t => { if (!t) return ""; const x = new Date(t * 1000); if (Number.isNaN(x.getTime())) return ""; try { return new Intl.DateTimeFormat(document.documentElement.lang || "tr", {dateStyle: "medium", timeStyle: "short"}).format(x); } catch { return x.toLocaleString("tr-TR"); } };

  async function request(url, body) {
    const response = await api.fetch(url, body ? {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)} : {});
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw Object.assign(new Error(data.error || tr("Sunucu isteği tamamlayamadı.")), {status: response.status});
    return data;
  }
  async function load() {
    ui.loading = true; render();
    try {
      const q = new URLSearchParams();
      if (patientId) q.set("patient", patientId);
      ui.items = (await request("/api/consents?" + q)).items || [];
      ui.error = "";
    } catch (e) { ui.error = e.message; }
    ui.loading = false; render();
  }
  function meta(item) {
    const p = api.patient(item.patient);
    return {patient: p ? [p.name, p.species].filter(Boolean).join(" · ") : item.stray ? tr("Sahipsiz hayvan") : item.patient, owner: item.contact?.name || item.contact || p?.ownerName || "", clinic: api.clinicName()};
  }

  const blankInfo = () => ({stray: false, name: "", tc: "", phone: "", email: "", address: "", species: "", markings: "", foundAt: "", reason: "", reasonNote: "", payer: "",
    fasting: "", stayAmount: "", stayUnit: "gün", items: [], discount: "", discountType: "₺", payment: "", paymentWhen: "", deposit: ""});

  function draftForm() {
    const d = ui.draft;
    d.info ||= blankInfo();
    const info = d.info;
    const p = d.patient ? api.patient(d.patient) : null;
    const form = el("form", "", {className: "consent-new"});
    form.dataset.patient = String(d.patient && p ? d.patient : "") + (info.stray ? ":stray" : "");
    form.append(el("h2", tr("Yeni onam formu")));
    const error = el("p", "", {className: "form-error", role: "alert"});

    // ── Sahipsiz hayvan seçeneği (tüm şablonlarda)
    const strayLabel = el("label", "", {className: "consent-stray-toggle"});
    const strayBox = el("input", "", {type: "checkbox", checked: info.stray});
    strayLabel.append(strayBox, el("span", tr("Sahipsiz hayvan (sahibi kayıtlı değil; formu hayvanı getiren kişi imzalar)")));
    strayBox.addEventListener("change", () => {
      info.stray = strayBox.checked;
      if (info.stray) { d.template = "stray"; d.body = ""; Object.assign(info, {name: "", tc: "", phone: "", address: "", email: ""}); }
      else if (d.template === "stray") { d.template = "treatment"; d.body = ""; }
      render();
    });
    form.append(strayLabel);

    // ── Hasta seçimi (sahipsizde isteğe bağlı)
    if (!p) {
      const label = el("label", "", {className: "consent-field"});
      const input = el("input", "", {type: "search", placeholder: tr("Hasta adı, sahibi veya telefon"), autocomplete: "off"});
      const list = el("div", "", {className: "consent-search"});
      label.append(el("span", tr(info.stray ? "Hasta kaydı (isteğe bağlı)" : "Hasta")), input);
      let timer;
      input.addEventListener("input", () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
          list.replaceChildren(...api.search(input.value).map(row => {
            const b = el("button", "", {type: "button"});
            b.append(preserve(el("strong", row.name)), preserve(el("small", [row.species, row.ownerName].filter(Boolean).join(" · "))));
            b.addEventListener("click", () => { d.patient = row.id; d.body = ""; if (!info.stray) prefillOwner(api.patient(row.id)); render(); });
            return b;
          }));
        }, 180);
      });
      form.append(label, list);
      if (!info.stray) return form;
    }
    const head = el("div", "", {className: "consent-patient"});
    if (p) {
      head.append(preserve(el("strong", p.name)), preserve(el("span", [p.species, p.breed, info.stray ? "" : p.ownerName, info.stray ? "" : p.ownerPhone].filter(Boolean).join(" · "))));
      if (!api.patientId) { const change = el("button", tr("Değiştir"), {type: "button", className: "button small"}); change.addEventListener("click", () => { d.patient = ""; d.body = ""; render(); }); head.append(change); }
      if (!p.owner && !info.stray) head.append(el("p", tr("Bu hastanın sahibi kayıtlı değil. Önce sahip ekleyin ya da \"Sahipsiz hayvan\" seçeneğini işaretleyin."), {className: "form-error"}));
    }

    // ── Şablon ve ilgili kayıt
    const templateLabel = el("label", "", {className: "consent-field"});
    const select = el("select");
    for (const t of CONSENT_TEMPLATES) select.append(el("option", tr(t.title), {value: t.key, selected: t.key === d.template}));
    select.append(el("option", tr("Boş form"), {value: "", selected: d.template === ""}));
    templateLabel.append(el("span", tr("Şablon")), select);
    const records = p ? api.records(p.id) : [];
    const recordLabel = el("label", "", {className: "consent-field"});
    const record = el("select");
    record.append(el("option", tr("Bağlı kayıt yok"), {value: ""}));
    for (const r of records) record.append(el("option", r.label, {value: r.type + ":" + r.id, selected: d.record === r.type + ":" + r.id}));
    recordLabel.append(el("span", tr("İlgili kayıt")), record);
    const recordBox = el("div", "", {className: "consent-field consent-record"});
    recordBox.append(recordLabel);
    if (p) {
      recordBox.append(el("small", tr(records.length ? "Liste, hastanın Ameliyat ve Yatış/Konaklama kayıtlarından gelir." : "Bu hastanın ameliyat veya yatış kaydı yok. Liste, Ameliyat ve Yatış/Konaklama kayıtlarından gelir."), {className: "consent-record-note"}));
      if (!records.length && api.addRecord) {
        const links = el("div", "", {className: "consent-record-add"});
        for (const [coll, label] of [["surgeries", "Ameliyat ekle"], ["stays", "Yatış ekle"]]) {
          if (!api.addRecord(coll)) continue;
          const b = el("button", "+ " + tr(label), {type: "button", className: "button small"});
          b.dataset.edit = coll; b.dataset.patient = p.id;
          links.append(b);
        }
        if (links.childNodes.length) recordBox.append(links);
      }
    } else recordLabel.hidden = true;

    // ── Kişi bilgileri (sahip ya da getiren)
    const fields = el("fieldset", "", {className: "consent-info"});
    fields.append(el("legend", tr(info.stray ? "Hayvanı getiren / sorumluluğu üstlenen kişi" : "Hasta sahibi bilgileri")));
    const input = (key, label, props = {}) => {
      const wrap = el("label", "", {className: "consent-field" + (props.wide ? " wide" : "")});
      const control = props.multiline ? el("textarea", "", {rows: 2, maxLength: props.max || 300, value: info[key] || ""}) : el("input", "", {type: props.type || "text", maxLength: props.max || 160, value: info[key] || "", inputMode: props.mode || "", autocomplete: "off"});
      if (props.required) control.required = true;
      control.addEventListener("input", () => { info[key] = control.value; changed(); });
      wrap.append(el("span", tr(label)), control);
      return wrap;
    };
    const choice = (key, label, options, props = {}) => {
      const wrap = el("label", "", {className: "consent-field" + (props.wide ? " wide" : "")});
      const control = el("select");
      for (const o of options) { const [value, text] = Array.isArray(o) ? o : [o, o]; control.append(el("option", tr(text), {value, selected: info[key] === value})); }
      control.addEventListener("change", () => { info[key] = control.value; changed(); if (props.rerender) render(); });
      wrap.append(el("span", tr(label)), control);
      return wrap;
    };
    const tcWrap = input("tc", "T.C. kimlik no", {max: 11, mode: "numeric"});
    const tcInput = tcWrap.querySelector("input");
    tcInput.addEventListener("blur", () => { tcInput.setCustomValidity(info.tc && !validTc(info.tc) ? tr("T.C. kimlik numarası geçersiz.") : ""); tcInput.reportValidity(); });
    fields.append(input("name", "Ad soyad", {required: info.stray}), tcWrap, input("phone", "Cep telefonu", {type: "tel", max: 20, required: info.stray}), input("address", "Adres", {multiline: true, wide: true}));
    const strayFields = el("fieldset", "", {className: "consent-info"});
    if (info.stray) {
      strayFields.append(el("legend", tr("Sahipsiz hayvan bilgileri")));
      strayFields.append(choice("species", "Hayvan türü", [["", "Seçin"], ...SPECIES]), input("markings", "Tanımı (renk, cinsiyet, tahmini yaş, belirgin işaret, çip no)", {wide: true, max: 300}),
        input("foundAt", "Bulunduğu yer", {max: 200}), choice("reason", "Getirilme nedeni", [["", "Seçin"], ...REASONS]), input("reasonNote", "Neden açıklaması", {wide: true, max: 300}),
        choice("payer", "Masrafları karşılayan", [["", "Seçin"], ...PAYERS]));
    }

    // ── İşlem, süre, ücret ve ödeme
    const work = el("fieldset", "", {className: "consent-info"});
    work.append(el("legend", tr("İşlem, kalış süresi ve ücret")));
    const stayWrap = el("div", "", {className: "consent-field"});
    const stayRow = el("div", "", {className: "consent-inline"});
    const stayNum = el("input", "", {type: "number", min: 0, max: 3650, step: 1, value: info.stayAmount, inputMode: "numeric"});
    const stayUnit = el("select");
    for (const u of ["saat", "gün"]) stayUnit.append(el("option", tr(u), {value: u, selected: info.stayUnit === u}));
    stayNum.addEventListener("input", () => { info.stayAmount = stayNum.value; changed(); });
    stayUnit.addEventListener("change", () => { info.stayUnit = stayUnit.value; changed(); });
    stayRow.append(stayNum, stayUnit);
    stayWrap.append(el("span", tr("Toplam kalış süresi")), stayRow);
    work.append(choice("fasting", "Aç / tok durumu", FASTING), stayWrap);
    // Yapılacak işlemler: Hizmet listesinden seçilir ya da elle yazılır; fiyat düzenlenebilir.
    const services = api.services ? api.services() : [];
    const listId = "vz-consent-services";
    const dl = el("datalist", "", {id: listId});
    for (const sv of services) dl.append(el("option", "", {value: sv.name, label: sv.price ? money(sv.price) : ""}));
    const pick = el("div", "", {className: "consent-field wide"});
    const pickRow = el("div", "", {className: "consent-inline"});
    const pickInput = el("input", "", {type: "search", placeholder: tr("İşlem / hizmet ara veya yazın"), autocomplete: "off"});
    pickInput.setAttribute("list", listId);
    const pickBtn = el("button", "+ " + tr("Ekle"), {type: "button", className: "button small"});
    const add = () => {
      const name = pickInput.value.trim();
      if (!name) return;
      const sv = services.find(x => x.name.toLocaleLowerCase("tr") === name.toLocaleLowerCase("tr"));
      info.items.push({name: sv?.name || name, price: sv ? String(sv.price ?? "") : "", qty: "1"});
      pickInput.value = ""; changed(); drawItems(); pickInput.focus();
    };
    pickBtn.addEventListener("click", add);
    pickInput.addEventListener("keydown", e => { if (e.key === "Enter") { e.preventDefault(); add(); } });
    pickInput.addEventListener("change", () => { if (services.some(x => x.name === pickInput.value)) add(); });
    pickRow.append(pickInput, pickBtn);
    pick.append(el("span", tr("Yapılacak işlemler")), pickRow, dl);
    const itemsBox = el("div", "", {className: "consent-items wide"});
    const totals = el("div", "", {className: "consent-totals wide", role: "status"});
    function drawItems() {
      itemsBox.replaceChildren(...info.items.map((it, i) => {
        const row = el("div", "", {className: "consent-item-row"});
        const nameI = el("input", "", {value: it.name, maxLength: 160}); nameI.setAttribute("aria-label", tr("İşlem"));
        const qtyI = el("input", "", {type: "number", min: 1, step: 1, value: it.qty || "1"}); qtyI.setAttribute("aria-label", tr("Adet"));
        const priceI = el("input", "", {type: "number", min: 0, step: "0.01", value: it.price, placeholder: "₺"}); priceI.setAttribute("aria-label", tr("Birim fiyat (₺)"));
        const del = el("button", "×", {type: "button", className: "button small ghost", title: tr("Kaldır")});
        nameI.addEventListener("input", () => { it.name = nameI.value; changed(); });
        qtyI.addEventListener("input", () => { it.qty = qtyI.value; changed(); });
        priceI.addEventListener("input", () => { it.price = priceI.value; changed(); });
        del.addEventListener("click", () => { info.items.splice(i, 1); changed(); drawItems(); });
        row.append(nameI, qtyI, priceI, del);
        return row;
      }));
      showTotals();
    }
    const discWrap = el("div", "", {className: "consent-field"});
    const discRow = el("div", "", {className: "consent-inline"});
    const discI = el("input", "", {type: "number", min: 0, step: "0.01", value: info.discount});
    const discT = el("select");
    for (const u of ["₺", "%"]) discT.append(el("option", u, {value: u, selected: info.discountType === u}));
    discI.addEventListener("input", () => { info.discount = discI.value; changed(); });
    discT.addEventListener("change", () => { info.discountType = discT.value; changed(); });
    discRow.append(discI, discT);
    discWrap.append(el("span", tr("İndirim")), discRow);
    const payWrap = el("div", "", {className: "consent-field"});
    const payRow = el("div", "", {className: "consent-pay", role: "radiogroup"});
    for (const [value, label] of PAYMENTS) {
      const l = el("label");
      const r = el("input", "", {type: "radio", name: "consent-pay", value, checked: info.payment === value});
      r.addEventListener("change", () => { info.payment = value; changed(); });
      l.append(r, el("span", tr(label)));
      payRow.append(l);
    }
    payWrap.append(el("span", tr("Ödeme şekli")), payRow);
    const depositWrap = input("deposit", "Alınan ön ödeme (₺)", {type: "number", max: 12});
    work.append(pick, itemsBox, discWrap, payWrap, choice("paymentWhen", "Ödeme zamanı", [["", "Seçin"], ...WHEN]), depositWrap, totals);
    function showTotals() {
      const t = priceSummary(info);
      totals.replaceChildren();
      if (!t.subtotal) { totals.append(el("small", tr("İşlem ekleyip fiyat yazınca toplam burada hesaplanır."))); return; }
      totals.append(el("span", tr("Ara toplam") + ": " + money(t.subtotal)), el("span", tr("İndirim") + ": " + money(t.discount)), el("strong", tr("Ödenecek toplam") + ": " + money(t.total)));
    }

    // ── Metin
    const titleLabel = el("label", "", {className: "consent-field wide"});
    const title = el("input", "", {maxLength: 200, required: true, value: d.title});
    titleLabel.append(el("span", tr("Başlık")), title);
    const preview = el("pre", "", {className: "consent-info-preview"});
    preserve(preview);
    const previewWrap = el("div", "", {className: "consent-field wide"});
    previewWrap.append(el("span", tr("Formun başına eklenecek bilgiler (otomatik)")), preview);
    const bodyLabel = el("label", "", {className: "consent-field wide"});
    const body = el("textarea", "", {rows: 16, maxLength: 18000, required: true, value: d.body});
    bodyLabel.append(el("span", tr("Onam metni")), body);
    const reapply = el("button", tr("Şablonu bilgilerle yeniden uygula"), {type: "button", className: "button small", hidden: !d.bodyEdited});
    const currentRecord = () => { const [type, id] = (record.value || ":").split(":"); return records.find(x => x.type === type && x.id === id); };
    const data = () => {
      const r = currentRecord();
      let base; try { base = api.fillData(p || {}, r); } catch { base = api.fillData(p || {}, undefined); }
      const start = r?.row?.start || r?.row?.date || "";
      const exit = exitTime(start && start.length > 10 ? start : start ? start + "T09:00" : "", info.stayAmount, info.stayUnit);
      const fmtD = x => { try { return new Intl.DateTimeFormat("tr-TR", {dateStyle: "long", timeStyle: info.stayUnit === "saat" ? "short" : undefined}).format(x); } catch { return ""; } };
      const t = priceSummary(info);
      const items = info.items.filter(it => it.name).map(it => it.name);
      const species = info.stray ? (info.species || p?.species || "hayvan") : base.tur;
      return {...base,
        hasta: p ? base.hasta : tr("Sahipsiz hayvan"),
        hastaAdi: p?.name || "", tur: species, irkAdi: p?.breed || "", irk: info.stray && !p ? (info.markings ? ", " + info.markings : "") : base.irk,
        sahip: info.name || base.sahip, telefon: info.phone || base.telefon,
        islem: items.length ? items.join(", ") : base.islem,
        sure: num(info.stayAmount) ? num(info.stayAmount) + " " + (info.stayUnit === "saat" ? "saat" : "gün") : "hekimin belirleyeceği süre",
        cikis: (exit && fmtD(exit)) || "hekimin bildireceği taburcu zamanı",
        aclik: info.fasting || "belirtilmedi",
        tutar: t.subtotal ? money(t.total) + (t.discount ? " (" + money(t.discount) + " indirim uygulanmış)" : "") : "hekimin bildirdiği tahmini tutar",
        odeme: [info.payment, info.paymentWhen].filter(Boolean).join(", ") || "taburculukta belirlenecek",
        tarihSaat: new Intl.DateTimeFormat("tr-TR", {dateStyle: "long", timeStyle: "short"}).format(new Date())};
    };
    const fill = () => {
      const t = CONSENT_TEMPLATES.find(x => x.key === select.value);
      d.template = select.value; d.record = record.value;
      if (t) { d.title = title.value = tr(t.title); d.body = body.value = fillTemplate(t.body, data()); d.bodyEdited = false; reapply.hidden = true; }
    };
    function changed() {
      try {
        preview.textContent = infoBlock(info, data());
        showTotals();
        if (!d.bodyEdited && d.template) { d.body = body.value = fillTemplate(CONSENT_TEMPLATES.find(x => x.key === d.template)?.body || body.value, data()); }
      } catch (e) { console.error("consent", e); try { showTotals(); } catch {} }
    }
    select.addEventListener("change", fill);
    record.addEventListener("change", () => {
      d.record = record.value;
      const [type] = record.value.split(":");
      const match = CONSENT_TEMPLATES.find(t => t.type === type);
      if (match && select.value !== match.key && (type === "surgery" || !select.value)) select.value = match.key;
      const r = currentRecord();
      if (r?.row?.procedure && !info.items.length) { info.items.push({name: r.row.procedure, price: "", qty: "1"}); drawItems(); }
      fill(); changed();
    });
    reapply.addEventListener("click", fill);
    title.addEventListener("input", () => { d.title = title.value; });
    body.addEventListener("input", () => { d.body = body.value; d.bodyEdited = true; reapply.hidden = false; });
    if (!d.body && d.template) fill();
    drawItems();
    preview.textContent = infoBlock(info, data());

    const grid = el("div", "", {className: "consent-grid"});
    grid.append(templateLabel, recordBox);
    const textGrid = el("div", "", {className: "consent-grid"});
    textGrid.append(titleLabel, previewWrap, bodyLabel, reapply);
    const hint = el("p", tr("Bilgi alanları değiştikçe metin kendiliğinden güncellenir. Metni elle düzenlerseniz güncelleme durur. Gönderildikten sonra metin mühürlenir ve değiştirilemez. Şablonlar genel niteliktedir; kliniğinizin hukuk danışmanına kontrol ettirmeniz önerilir."), {className: "consent-hint"});
    // İmza yöntemi
    const methods = info.stray ? METHODS.filter(([v]) => v !== "portal") : METHODS;
    const methodLabel = el("label", "", {className: "consent-method"});
    const methodSelect = el("select", "", {name: "method"});
    for (const [value, label] of methods) methodSelect.append(el("option", tr(info.stray ? label.replace("Hasta sahibinin", "Getiren kişinin") : label), {value}));
    methodSelect.value = methods.some(([v]) => v === d.method) ? d.method : info.stray ? "clinic" : "sms";
    methodLabel.append(el("span", tr("İmza nasıl alınacak?")), methodSelect);
    const emailLabel = el("label", "", {className: "consent-method"});
    const emailInput = el("input", "", {type: "email", maxLength: 160, value: d.email || (info.stray ? "" : p?.ownerEmail) || "", autocomplete: "off"});
    emailLabel.append(el("span", tr(info.stray ? "Getiren kişinin e-postası" : "Hasta sahibinin e-postası")), emailInput);
    const actions = el("div", "", {className: "consent-actions"});
    const send = el("button", "", {type: "submit", className: "button primary"});
    const cancel = el("button", tr("Vazgeç"), {type: "button", className: "button ghost"});
    const syncMethod = () => {
      d.method = methodSelect.value;
      emailLabel.hidden = methodSelect.value !== "email";
      send.textContent = tr({sms: "Oluştur ve SMS gönder", whatsapp: "Oluştur ve WhatsApp ile gönder", email: "Oluştur ve e-posta gönder", clinic: "Oluştur ve bu cihazda imzalat", "in-person": "Oluştur ve yüz yüze imzalat", portal: "Hasta sahibi portalına gönder"}[methodSelect.value]);
    };
    methodSelect.addEventListener("change", syncMethod);
    emailInput.addEventListener("input", () => { d.email = emailInput.value; });
    syncMethod();
    actions.append(send, cancel);
    cancel.addEventListener("click", () => { ui.draft = null; render(); });
    const create = async () => {
      error.textContent = "";
      if (!info.stray && !p?.owner) { error.textContent = tr("Bu hastanın sahibi kayıtlı değil. Önce sahip ekleyin ya da \"Sahipsiz hayvan\" seçeneğini işaretleyin."); return null; }
      if (info.stray && info.name.trim().length < 3) { error.textContent = tr("Hayvanı getiren kişinin adını ve soyadını yazın."); return null; }
      if (info.stray && String(info.phone).replace(/\D/g, "").length < 10) { error.textContent = tr("Hayvanı getiren kişinin cep telefonunu yazın."); return null; }
      if (info.tc && !validTc(info.tc)) { error.textContent = tr("T.C. kimlik numarası geçersiz."); return null; }
      if (info.stray && !info.species && !p) { error.textContent = tr("Hayvan türünü seçin."); return null; }
      if (!title.value.trim() || !body.value.trim()) { error.textContent = tr("Başlık ve onam metni gerekli."); return null; }
      const fullBody = (infoBlock(info, data()) + "\n\n" + body.value.trim()).slice(0, 20000);
      const [type, id] = (record.value || ":").split(":");
      send.disabled = true;
      try {
        return await request("/api/consents", {action: "create", patient: p?.id || "", recordType: type || "general", recordId: id || "", title: title.value.trim(), body: fullBody,
          method: methodSelect.value, email: emailInput.value.trim(), stray: info.stray, contact: info.stray ? {name: info.name.trim(), phone: info.phone.trim(), email: emailInput.value.trim()} : undefined});
      } catch (e) { error.textContent = e.message; return null; }
      finally { send.disabled = false; }
    };
    // Enter yalnız bulunduğu satırı onaylar; formu (ve imza mesajını) yalnız gönder düğmesi gönderir.
    form.addEventListener("keydown", e => {
      const t = e.target;
      if (e.key === "Enter" && !e.isComposing && t.tagName === "INPUT" && !/^(submit|button|checkbox|radio)$/.test(t.type)) { e.preventDefault(); if (t !== pickInput) t.blur?.(); }
    });
    form.addEventListener("submit", async e => {
      e.preventDefault();
      if (e.submitter && e.submitter !== send) return;
      if (methodSelect.value === "email" && !emailInput.value.trim()) { error.textContent = tr("E-posta adresini yazın."); emailInput.focus(); return; }
      const created = await create();
      if (!created) return;
      const method = methodSelect.value;
      ui.draft = null; ui.filter = "pending";
      if (method === "clinic" || method === "in-person") { await signHere(created, method === "in-person"); await load(); return; }
      if (created.delivery) deliveryNotice(created.delivery);
      else api.toast(tr("Onam formu hasta sahibinin portalına gönderildi."));
      await load();
    });
    form.append(...(p ? [head] : []), grid, fields, ...(info.stray ? [strayFields] : []), work, textGrid, methodLabel, emailLabel, hint, error, actions);
    return form;
  }

  function prefillOwner(pt) {
    const info = ui.draft?.info;
    if (!info || !pt) return;
    Object.assign(info, {name: pt.ownerName || "", phone: pt.ownerPhone || "", tc: pt.ownerTc || "", address: pt.ownerAddress || ""});
  }

  // Gönderim sonucu: kuyruğa alındıysa bilgi; hat yoksa bağlantı + WhatsApp ile paylaşma/kopyalama.
  function deliveryNotice(d) {
    const ok = {queued: "İmza bağlantısı kliniğin telefon hattından gönderiliyor (72 saat geçerli).", assist: "WhatsApp mesajı telefonda gönderime hazır; telefondaki bildirime dokunun.", email_sent: "İmza bağlantısı e-postayla gönderildi (72 saat geçerli)."}[d.status];
    if (ok) { api.toast(tr(ok)); return; }
    ui.delivery = d; render();
  }

  async function sendLink(item, method) {
    try {
      const body = {action: "send", id: item.id, method};
      if (method === "email") {
        const email = (ui.sendEmail || "").trim();
        if (!email && !api.patient(item.patient)?.ownerEmail) { ui.askEmail = item.id; render(); return; }
        if (email) body.email = email;
      }
      ui.askEmail = null;
      deliveryNotice(await request("/api/consents", body));
    } catch (e) { api.toast(e.message); }
  }

  async function signHere(item, inPerson = false) {
    const full = item.body ? item : await request("/api/consents?id=" + encodeURIComponent(item.id));
    const p = api.patient(full.patient);
    const done = await openSignDialog({consent: full, tr, defaultName: full.contact?.name || (full.stray ? "" : p?.ownerName) || "", verifyLabel: inPerson ? tr("Hasta sahibinin kimliğini yüz yüze gördüm ve doğruladım.") : "",
      subtitle: [p?.name, full.contact?.name || p?.ownerName].filter(Boolean).join(" · ") + " — " + tr(inPerson ? "Kimliği kontrol edin, cihazı imzalayacak kişiye verin." : "Cihazı imzalayacak kişiye verin."),
      submit: payload => request("/api/consents", {action: "decide", id: full.id, ...payload})});
    if (done) { ui.filter = done.status; api.toast(tr(done.status === "signed" ? "Onam formu imzalandı." : "Onam formu reddedildi.")); }
  }

  async function view(item) {
    try {
      const full = await request("/api/consents?id=" + encodeURIComponent(item.id));
      const actions = [];
      if (full.status === "pending" && api.canWrite) {
        actions.push({label: tr("Klinikte imzalat"), run: async () => { await signHere(full); await load(); }});
        actions.push({label: tr("İptal et"), tone: "danger", run: () => cancelItem(full)});
      }
      openConsentViewer({consent: full, tr, meta: meta(full), actions});
    } catch (e) { api.toast(e.message); }
  }

  let confirmCancel = null;
  async function cancelItem(item) {
    if (confirmCancel !== item.id) { confirmCancel = item.id; api.toast(tr("İptal etmek için tekrar 'İptal et' seçin.")); render(); setTimeout(() => { confirmCancel = null; render(); }, 5000); return; }
    confirmCancel = null;
    try { await request("/api/consents", {action: "cancel", id: item.id}); api.toast(tr("Onam formu iptal edildi.")); await load(); }
    catch (e) { api.toast(e.message); }
  }

  function card(item) {
    const p = api.patient(item.patient);
    const li = el("li", "", {className: "consent-item"});
    li.dataset.status = item.status;
    const main = el("div", "", {className: "consent-main"});
    main.append(preserve(el("strong", item.title)), preserve(el("span", [p?.name || (item.stray ? tr("Sahipsiz hayvan") : item.patient), item.stray ? item.contact : p?.ownerName].filter(Boolean).join(" · "))));
    const info = el("small", [tr(consentStatus[item.status] || item.status), item.decidedAt ? (item.signerName + " · " + fmt(item.decidedAt)) : (item.createdBy + " · " + fmt(item.createdAt))].filter(Boolean).join(" · "));
    main.append(info);
    const badge = el("span", tr(consentStatus[item.status] || item.status), {className: "consent-badge"});
    badge.dataset.status = item.status;
    const actions = el("div", "", {className: "consent-row-actions"});
    const open = el("button", tr("Görüntüle"), {type: "button", className: "button small"});
    open.addEventListener("click", () => view(item));
    actions.append(open);
    if (item.status === "pending" && api.canWrite) {
      const sign = el("button", tr("Klinikte imzalat"), {type: "button", className: "button small primary"});
      sign.addEventListener("click", async () => { await signHere(item); await load(); });
      const face = el("button", tr("Yüz yüze imzalat"), {type: "button", className: "button small"});
      face.addEventListener("click", async () => { await signHere(item, true); await load(); });
      const sendBtns = [["sms", "SMS gönder"], ["whatsapp", "WhatsApp"], ["email", "E-posta"]].map(([m, label]) => {
        const b = el("button", tr(label), {type: "button", className: "button small ghost"});
        b.addEventListener("click", () => sendLink(item, m));
        return b;
      });
      const cancel = el("button", tr(confirmCancel === item.id ? "İptali onayla" : "İptal et"), {type: "button", className: "button small " + (confirmCancel === item.id ? "danger" : "ghost")});
      cancel.addEventListener("click", () => cancelItem(item));
      actions.append(sign, face, ...sendBtns, cancel);
      if (ui.askEmail === item.id) {
        const box = el("form", "", {className: "consent-email-ask"});
        const input = el("input", "", {type: "email", required: true, maxLength: 160, placeholder: tr("ornek@eposta.com")});
        box.append(input, el("button", tr("Gönder"), {type: "submit", className: "button small primary"}));
        box.addEventListener("submit", e => { e.preventDefault(); ui.sendEmail = input.value; sendLink(item, "email"); });
        actions.append(box);
        setTimeout(() => input.focus(), 0);
      }
    }
    li.append(badge, main, actions);
    return li;
  }

  function render() {
    if (!root.isConnected) return;
    const p = patientId ? api.patient(patientId) : null;
    const head = el("div", "", {className: "consent-head"});
    const titles = el("div");
    titles.append(el("h1", tr("Onam Formları")), el("p", p ? "" : tr("Ameliyat, anestezi, yatış ve diğer işlemler için dijital onam ve e-imza.")));
    if (p) titles.lastChild.append(preserve(el("span", [p.name, p.ownerName].filter(Boolean).join(" · "))));
    const tools = el("div", "", {className: "consent-tools"});
    if (p) tools.append(el("a", tr("Hasta dosyası"), {href: "#patient/" + encodeURIComponent(p.id), className: "button small"}));
    if (api.canWrite && !ui.draft) {
      const add = el("button", tr("Yeni onam"), {type: "button", className: "button primary"});
      add.addEventListener("click", () => { ui.draft = {patient: patientId, template: api.preset?.template || "surgery", record: api.preset?.record || "", title: "", body: ""}; startDraft(); render(); });
      tools.append(add);
    }
    head.append(titles, tools);
    const counts = {pending: 0, signed: 0, declined: 0, cancelled: 0};
    for (const item of ui.items) counts[item.status] = (counts[item.status] || 0) + 1;
    const filters = el("div", "", {className: "consent-filters", role: "group"});
    for (const [key, label] of [["pending", "İmza bekliyor"], ["signed", "İmzalandı"], ["declined", "Reddedildi"], ["all", "Tümü"]]) {
      const b = el("button", tr(label) + " (" + (key === "all" ? ui.items.length : counts[key] || 0) + ")", {type: "button"});
      b.setAttribute("aria-pressed", String(ui.filter === key));
      b.addEventListener("click", () => { ui.filter = key; render(); });
      filters.append(b);
    }
    const shown = ui.items.filter(i => ui.filter === "all" || i.status === ui.filter);
    const list = el("ul", "", {className: "consent-list"});
    list.append(...shown.map(card));
    const children = [head];
    if (ui.delivery) {
      // Hat kapalı / e-posta gitmedi: bağlantıyı elle iletme seçenekleri.
      const d = ui.delivery, box = el("div", "", {className: "consent-delivery", role: "status"});
      box.append(el("p", tr(d.status === "email_failed" ? "E-posta gönderilemedi (Bildirim e-postası ayarını kontrol edin). Bağlantıyı elle iletin:" : "Telefon Bağlantısı'nda bu kanal açık olmadığı için mesaj otomatik gönderilemedi. Bağlantıyı WhatsApp ile ya da kopyalayıp iletin:")));
      const row = el("div", "", {className: "consent-actions"});
      if (d.whatsappLink) { const wa = el("a", tr("WhatsApp ile gönder"), {href: d.whatsappLink, target: "_blank", rel: "noopener", className: "button small primary"}); row.append(wa); }
      const copy = el("button", tr("Bağlantıyı kopyala"), {type: "button", className: "button small"});
      copy.addEventListener("click", async () => { try { await navigator.clipboard.writeText(d.share || d.url); api.toast(tr("Bağlantı kopyalandı.")); } catch { api.toast(d.url); } });
      const close = el("button", tr("Kapat"), {type: "button", className: "button small ghost"});
      close.addEventListener("click", () => { ui.delivery = null; render(); });
      row.append(copy, close);
      box.append(preserve(el("code", d.url)), row);
      children.push(box);
    }
    if (ui.draft) children.push(draftForm());
    children.push(filters);
    if (ui.error) children.push(el("p", ui.error, {className: "form-error", role: "alert"}));
    children.push(ui.loading ? el("p", tr("Yükleniyor…"), {className: "consent-empty"}) : shown.length ? list : el("p", tr("Bu bölümde onam formu yok."), {className: "consent-empty"}));
    // Form yazılırken (aynı hasta için açık form) yalnız liste yenilenir; hasta seçimi, gönderim veya vazgeçme ekranı yeniden çizer.
    const open = root.querySelector(".consent-new");
    const focused = ui.draft && open && open.dataset.patient === String(ui.draft.patient || "") + (ui.draft.info?.stray ? ":stray" : "") && document.activeElement && root.contains(document.activeElement) && document.activeElement.closest(".consent-new");
    if (focused) { // Form yazılırken listeyi güncelle, formu bozma.
      root.querySelector(".consent-list, .consent-empty")?.replaceWith(children.at(-1));
      return;
    }
    root.replaceChildren(...children);
  }

  function startDraft() { ui.draft.info = blankInfo(); if (ui.draft.patient) prefillOwner(api.patient(ui.draft.patient)); }
  if (api.preset?.open && api.canWrite) { ui.draft = {patient: patientId, template: api.preset.template || "surgery", record: api.preset.record || "", title: "", body: ""}; startDraft(); }
  load();
}
