"""Satış sitesi ekleri (market-features.py tarafından kullanılır):
 - Son eklenen özelliklerin vitrin kartları, hareketli çizimleri ve tanıtım sayfaları,
 - Özellikler sayfasındaki "Neden bizi tercih etmelisiniz?" karşılaştırması ve kapanış yazısı.
Karşılaştırma verisi, Türkiye'de satılan 10 veteriner hasta takip programının herkese açık tanıtım sayfalarında
belirttiği özelliklerden derlenmiştir; program adları bilerek yazılmaz (yalnız Program A, B … olarak gösterilir).
Tanıtımında belirtilmeyen özellik "—" (belirtilmemiş) gösterilir, "yok" denmez."""
import html

e = html.escape

ART_NEW = {
 'exam': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Muayene konuşması dinlenip SOAP notuna dönüşüyor">
  <g class="ms-pulse"><circle cx="58" cy="90" r="30" class="ms-a"/><rect x="51" y="72" width="14" height="25" rx="7" class="ms-d"/><path d="M45 92a13 13 0 0 0 26 0M58 105v7" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round"/></g>
  <g transform="translate(100 74)"><rect class="ms-bar ms-b" x="0" y="0" width="6" height="32" rx="3"/><rect class="ms-bar ms-b" x="10" y="0" width="6" height="32" rx="3"/><rect class="ms-bar ms-b" x="20" y="0" width="6" height="32" rx="3"/><rect class="ms-bar ms-b" x="30" y="0" width="6" height="32" rx="3"/></g>
  <rect x="150" y="18" width="152" height="144" rx="14" class="ms-soft"/>
  <g font-size="12" font-weight="700" fill="#1f2a44"><text x="162" y="44">S</text><text x="162" y="76">O</text><text x="162" y="108">A</text><text x="162" y="140">P</text></g>
  <g><rect class="ms-type ms-a" x="180" y="34" width="108" height="12" rx="6" opacity=".55"/><rect class="ms-type ms-b" x="180" y="66" width="92" height="12" rx="6" opacity=".7"/><rect class="ms-type ms-c" x="180" y="98" width="100" height="12" rx="6" opacity=".7"/><rect class="ms-type ms-g" x="180" y="130" width="84" height="12" rx="6" opacity=".75"/></g>
 </svg>''',
 'breath': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Telefon kamerası uyuyan kedinin dakikadaki solunumunu sayıyor">
  <ellipse cx="96" cy="120" rx="66" ry="30" fill="#f2c79a"/><g class="ms-float"><ellipse cx="96" cy="108" rx="58" ry="26" fill="#e9a96b"/></g><circle cx="44" cy="104" r="18" fill="#e9a96b"/><path d="M32 90l4-12 8 10M50 88l6-10 4 12" fill="#e9a96b"/>
  <path d="M38 104q4 3 8 0" stroke="#1f2a44" stroke-width="2" fill="none" stroke-linecap="round"/>
  <rect x="196" y="20" width="96" height="144" rx="16" fill="#1f2a44"/><rect x="204" y="34" width="80" height="112" rx="8" class="ms-d"/>
  <path class="ms-route" d="M210 90q8-22 16 0t16 0 16 0 16 0" style="stroke:#1aa6b7"/>
  <text x="244" y="62" text-anchor="middle" font-size="22" font-weight="700" fill="#1f2a44">22</text><text x="244" y="76" text-anchor="middle" font-size="9" fill="#64748b">nefes/dk</text>
  <g class="ms-slide"><rect x="212" y="112" width="64" height="22" rx="11" fill="#e3f6ec"/><text x="244" y="127" text-anchor="middle" font-size="10" font-weight="700" fill="#0f7a50">Normal</text></g>
 </svg>''',
 'gait': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Yürüyüş videosundan inek için lokomosyon skoru çıkarılıyor">
  <rect x="14" y="16" width="200" height="148" rx="14" class="ms-soft"/><path d="M14 140h200" stroke="#9aa3b2" stroke-width="2"/>
  <g class="ms-move" style="--dx:70px"><rect x="40" y="78" width="74" height="40" rx="16" fill="#1f2a44"/><circle cx="58" cy="92" r="8" class="ms-d"/><circle cx="92" cy="104" r="7" class="ms-d"/><rect x="108" y="70" width="22" height="20" rx="8" fill="#1f2a44"/>
  <rect x="48" y="114" width="7" height="26" rx="3" fill="#1f2a44"/><rect x="62" y="114" width="7" height="26" rx="3" fill="#1f2a44"/><rect x="92" y="114" width="7" height="26" rx="3" fill="#1f2a44"/><rect x="104" y="114" width="7" height="26" rx="3" fill="#1f2a44"/></g>
  <path d="M30 60q30-14 60 0t60 0 50 0" fill="none" stroke="#eb6834" stroke-width="3" stroke-dasharray="6 5"/>
  <rect x="228" y="30" width="78" height="120" rx="14" fill="#fff" stroke="#e5e7eb"/><text x="267" y="54" text-anchor="middle" font-size="10" fill="#64748b">Skor</text>
  <g class="ms-stamp"><text x="267" y="98" text-anchor="middle" font-size="36" font-weight="800" fill="#d97706">3</text></g>
  <g><rect class="ms-fill" x="240" y="116" width="54" height="8" rx="4" fill="#d97706"/><rect x="240" y="130" width="54" height="8" rx="4" fill="#e5e7eb"/></g>
 </svg>''',
 'barcode': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Barkod ve ilaç karekodu okutulunca ürün satışa ekleniyor">
  <rect x="22" y="30" width="120" height="120" rx="14" class="ms-soft"/>
  <g fill="#1f2a44"><rect x="38" y="52" width="4" height="56"/><rect x="46" y="52" width="2" height="56"/><rect x="52" y="52" width="6" height="56"/><rect x="62" y="52" width="2" height="56"/><rect x="68" y="52" width="4" height="56"/><rect x="76" y="52" width="2" height="56"/><rect x="82" y="52" width="6" height="56"/><rect x="92" y="52" width="2" height="56"/><rect x="98" y="52" width="4" height="56"/><rect x="106" y="52" width="2" height="56"/><rect x="112" y="52" width="6" height="56"/></g>
  <rect class="ms-move" style="--dx:0px" x="32" y="78" width="96" height="3" fill="#dc2626"/><g class="ms-pulse"><rect x="32" y="77" width="96" height="5" fill="#dc2626" opacity=".35"/></g>
  <text x="82" y="128" text-anchor="middle" font-size="10" fill="#64748b">8 699 456 012 345</text>
  <g><rect class="ms-move ms-a" style="--dx:40px" x="150" y="84" width="22" height="12" rx="6"/></g>
  <rect x="204" y="30" width="100" height="120" rx="14" fill="#fff" stroke="#e5e7eb"/>
  <g><rect class="ms-row ms-b" x="216" y="46" width="76" height="16" rx="6" opacity=".5"/><rect class="ms-row ms-g" x="216" y="70" width="64" height="16" rx="6" opacity=".55"/><rect class="ms-row ms-c" x="216" y="94" width="70" height="16" rx="6" opacity=".55"/></g>
  <rect x="216" y="122" width="76" height="16" rx="8" class="ms-a"/>
 </svg>''',
 'hearts': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Sahiplendirme, kayıp ve eş arama ilan kartları kalp çerçevelerle">
  <defs><linearGradient id="mxb" x1="0" x2="1"><stop offset="0" stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient><linearGradient id="mxp" x1="0" x2="1"><stop offset="0" stop-color="#f9a8d4"/><stop offset="1" stop-color="#db2777"/></linearGradient></defs>
  <g class="ms-float"><path d="M80 140C40 112 24 92 24 70a26 26 0 0 1 56-12 26 26 0 0 1 56 12c0 22-16 42-56 70z" fill="url(#mxb)"/><circle cx="80" cy="82" r="20" class="ms-d"/><text x="80" y="89" text-anchor="middle" font-size="20">🐶</text></g>
  <g class="ms-float" style="animation-delay:.9s"><path d="M184 140c-40-28-56-48-56-70a26 26 0 0 1 56-12 26 26 0 0 1 56 12c0 22-16 42-56 70z" fill="url(#mxp)"/><circle cx="184" cy="82" r="20" class="ms-d"/><text x="184" y="89" text-anchor="middle" font-size="20">🐱</text></g>
  <g><g class="ms-slide"><rect x="248" y="34" width="64" height="22" rx="11" fill="#e3f6ec"/><text x="280" y="49" text-anchor="middle" font-size="9" font-weight="700" fill="#0f7a50">Yuva arıyor</text></g>
  <g class="ms-slide"><rect x="248" y="68" width="64" height="22" rx="11" fill="#fde2e2"/><text x="280" y="83" text-anchor="middle" font-size="9" font-weight="700" fill="#b91c1c">Kayıp</text></g>
  <g class="ms-slide"><rect x="248" y="102" width="64" height="22" rx="11" fill="#fce7f3"/><text x="280" y="117" text-anchor="middle" font-size="9" font-weight="700" fill="#be185d">Eş arıyor</text></g></g>
 </svg>''',
 'team': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Ekip sıralaması, puanlar ve prim tutarları">
  <g><rect class="ms-fill" x="40" y="96" width="56" height="64" rx="8" fill="#c0c7d4"/><rect class="ms-fill" x="104" y="64" width="56" height="96" rx="8" fill="#f5b301"/><rect class="ms-fill" x="168" y="112" width="56" height="48" rx="8" fill="#d97706"/></g>
  <circle cx="68" cy="80" r="13" class="ms-b"/><circle cx="132" cy="48" r="13" class="ms-a"/><circle cx="196" cy="96" r="13" class="ms-c"/>
  <g class="ms-pulse"><text x="132" y="30" text-anchor="middle" font-size="18">🏆</text></g>
  <g font-size="14" font-weight="800" fill="#fff" text-anchor="middle"><text x="68" y="134">2</text><text x="132" y="120">1</text><text x="196" y="144">3</text></g>
  <rect x="238" y="40" width="70" height="100" rx="12" fill="#fff" stroke="#e5e7eb"/><text x="273" y="62" text-anchor="middle" font-size="10" fill="#64748b">Prim</text>
  <g class="ms-slide"><text x="273" y="88" text-anchor="middle" font-size="13" font-weight="700" fill="#0f7a50">₺4.250</text></g><g class="ms-slide"><text x="273" y="112" text-anchor="middle" font-size="12" font-weight="700" fill="#1f2a44">★ 96 puan</text></g>
 </svg>''',
 'ocr': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Tahlil fişinin fotoğrafından değerler okunup tabloya yazılıyor">
  <g transform="rotate(-6 80 90)"><rect x="30" y="22" width="100" height="140" rx="6" fill="#fff" stroke="#c7cbd6"/>
  <path d="M42 42h60M42 58h76M42 74h52M42 90h70M42 106h60M42 122h72M42 138h56" stroke="#9aa3b2" stroke-width="4" stroke-linecap="round"/></g>
  <rect class="ms-move" style="--dx:0px" x="26" y="20" width="112" height="4" fill="#1aa6b7" opacity=".8"/>
  <g class="ms-pulse"><rect x="22" y="16" width="120" height="152" rx="10" fill="none" stroke="#1aa6b7" stroke-width="3" stroke-dasharray="14 8"/></g>
  <rect x="168" y="24" width="136" height="132" rx="12" fill="#fff" stroke="#e5e7eb"/>
  <g font-size="10" fill="#1f2a44"><text x="180" y="48">WBC</text><text x="180" y="74">HGB</text><text x="180" y="100">PLT</text><text x="180" y="126">ALT</text></g>
  <g font-size="10" font-weight="700"><g class="ms-slide"><text x="236" y="48" fill="#1f2a44">14,2</text></g><g class="ms-slide"><text x="236" y="74" fill="#1f2a44">12,8</text></g><g class="ms-slide"><text x="236" y="100" fill="#b91c1c">512 ↑</text></g></g>
  <g><path class="ms-tick" d="M276 42l5 5 10-10"/><path class="ms-tick" d="M276 68l5 5 10-10"/><path class="ms-tick" d="M276 94l5 5 10-10"/></g>
 </svg>''',
 'photos': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Hasta sahibinin aile fotoğrafları iskambil kartı gibi diziliyor">
  <g transform="rotate(-10 110 96)"><rect x="70" y="40" width="80" height="108" rx="10" fill="#fff" stroke="#e5e7eb"/><rect x="78" y="48" width="64" height="64" rx="6" fill="#fde68a"/><text x="110" y="90" text-anchor="middle" font-size="26">🐕</text></g>
  <g class="ms-float"><rect x="120" y="30" width="80" height="108" rx="10" fill="#fff" stroke="#e5e7eb"/><rect x="128" y="38" width="64" height="64" rx="6" fill="#bae6fd"/><text x="160" y="80" text-anchor="middle" font-size="26">👨‍👩‍👧</text><rect x="134" y="112" width="52" height="8" rx="4" class="ms-a" opacity=".5"/></g>
  <g transform="rotate(10 210 96)"><rect x="170" y="40" width="80" height="108" rx="10" fill="#fff" stroke="#e5e7eb"/><rect x="178" y="48" width="64" height="64" rx="6" fill="#fbcfe8"/><text x="210" y="90" text-anchor="middle" font-size="26">🐈</text></g>
  <g class="ms-stamp"><rect x="236" y="138" width="70" height="22" rx="11" fill="#e3f6ec"/><text x="271" y="153" text-anchor="middle" font-size="9" font-weight="700" fill="#0f7a50">Sitede yayında</text></g>
 </svg>''',
 'gift': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Pakete hediye SMS kredisi yükleniyor">
  <g class="ms-float"><rect x="34" y="78" width="104" height="78" rx="10" class="ms-a"/><rect x="26" y="60" width="120" height="26" rx="8" class="ms-b"/><rect x="78" y="60" width="16" height="96" fill="#ffd36b"/><path d="M86 60c-14-22-38-18-34-4 3 9 22 6 34 4zm0 0c14-22 38-18 34-4-3 9-22 6-34 4z" fill="#ffd36b"/></g>
  <g class="ms-slide"><rect x="170" y="26" width="128" height="36" rx="12" class="ms-soft"/><text x="234" y="49" text-anchor="middle" font-size="13" font-weight="700" fill="#1f2a44">+500 SMS</text></g>
  <g class="ms-pulse"><rect x="170" y="76" width="128" height="30" rx="10" fill="#e3f6ec"/><text x="234" y="96" text-anchor="middle" font-size="11" font-weight="700" fill="#14804a">Paket hediyesi</text></g>
  <rect x="170" y="120" width="128" height="36" rx="12" class="ms-soft"/><rect class="ms-bar ms-b" x="182" y="134" width="70" height="8" rx="4"/><text x="286" y="142" text-anchor="end" font-size="10" font-weight="700" fill="#1f2a44">SMS</text>
 </svg>''',
 'farmapp': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Çiftlik ekibinin telefondan girdiği kayıtlar klinikte rasyon ve karma çizelgesine dönüşüyor">
  <rect x="22" y="16" width="78" height="148" rx="16" fill="#1f2a44"/><rect x="29" y="30" width="64" height="118" rx="7" class="ms-d"/><circle cx="61" cy="156" r="3" class="ms-d"/>
  <g><rect class="ms-row ms-g" x="35" y="38" width="52" height="20" rx="6" opacity=".85"/><rect class="ms-row ms-b" x="35" y="64" width="52" height="20" rx="6" opacity=".7"/><rect class="ms-row ms-c" x="35" y="90" width="52" height="20" rx="6" opacity=".7"/><rect class="ms-row ms-e" x="35" y="116" width="52" height="20" rx="6" opacity=".7"/></g>
  <text x="41" y="52" font-size="9" font-weight="700" fill="#fff">Süt 28 L</text><text x="41" y="78" font-size="9" font-weight="700" fill="#fff">Tartım</text>
  <g><rect class="ms-move ms-g" style="--dx:70px" x="104" y="52" width="22" height="12" rx="6"/><rect class="ms-move ms-b" style="--dx:70px;animation-delay:.9s" x="104" y="84" width="22" height="12" rx="6"/><rect class="ms-move ms-c" style="--dx:70px;animation-delay:1.8s" x="104" y="116" width="22" height="12" rx="6"/></g>
  <rect x="190" y="16" width="112" height="148" rx="14" class="ms-soft"/><text x="202" y="38" font-size="11" font-weight="700" fill="#1f2a44">Rasyon</text>
  <g><rect class="ms-fill" x="202" y="48" width="84" height="9" rx="4" fill="#3fae6a"/><rect class="ms-fill" x="202" y="64" width="62" height="9" rx="4" fill="#d97706"/><rect class="ms-fill" x="202" y="80" width="74" height="9" rx="4" fill="#2a78d6"/></g>
  <text x="202" y="110" font-size="10" fill="#64748b">Karma sırası</text>
  <g><path class="ms-tick" d="M204 124l5 5 10-10"/><path class="ms-tick" d="M204 144l5 5 10-10"/></g><path d="M226 126h56M226 146h44" class="ms-line" stroke-width="3" opacity=".35"/>
 </svg>''',
}

FEATURES_NEW = [
 ('/platform/ozellikler/muayene-asistani', 'exam', 'Yapay zekâ', 'Muayene Asistanı',
  'Muayene boyunca hekim ile hasta sahibinin konuşmasını dinler; bitince SOAP notunu, satış kalemlerini, kontrol tarihini ve hasta sahibine sade özeti hazırlar.',
  'Yazmadan muayene notu', ['Konuşma cihazda yazıya dökülür ve çözümlenir; ses hiçbir yerde saklanmaz, ek ücret veya dış servis gerekmez.', 'Şikâyet, bulgu, tanı ve plan ayrı alanlara düşer; konuşulan ilaç ve hizmetler satış kalemi olarak önerilir.', 'Hekim kontrol edip “Forma aktar” demeden hiçbir şey kaydedilmez; hasta sahibine sade dilde özet gönderilebilir.']),
 ('/platform/ozellikler/tahlil-fotograf-okuma', 'ocr', 'Klinik', 'Tahlil fotoğrafından değer okuma',
  'Hemogram, biyokimya ve kan gazı fişinin fotoğrafını çekin; değerler okunur, doğru parametreye eşlenir ve sınır dışı olanlar işaretlenir.',
  'Elle değer girişine son', ['Kâğıt arka plandan ayrılır, eğimi düzeltilir ve satır satır okunur; fotoğraf sunucuya veya dış servise gönderilmez.', 'Okunan her değer referans aralığıyla karşılaştırılır; kaydetmeden önce tek ekranda kontrol edilir.', 'Sonuçlar laboratuvar trend grafiklerine eklenir; önceki tahlillerle karşılaştırma hemen görünür.']),
 ('/platform/ozellikler/uyku-solunum-sayimi', 'breath', 'Evden takip', 'Uykuda solunum sayımı',
  'Hasta sahibi, uyuyan kedi veya köpeğinin dakikadaki solunum sayısını telefonuyla ölçer; sonuç evden takip ve kronik takip kayıtlarına düşer.',
  'Kalp hastalarında erken uyarı', ['Kamera göğüs hareketini 30 saniye izleyip otomatik sayar; istenirse her nefeste ekrana dokunarak da sayılır.', 'Görüntü cihazdan çıkmaz ve kaydedilmez; yalnız ölçülen sayı forma yazılır.', 'Eşik aşılınca hasta sahibi ve klinik uyarılır; ölçümler grafikte izlenir.']),
 ('/platform/ozellikler/videodan-topallik', 'gait', 'Büyükbaş', 'Videodan topallık skoru',
  'İneğin yandan çekilmiş kısa yürüyüş videosundan 1–5 lokomosyon skoru önerilir; hekim onaylayınca hayvanın ayak sağlığı kaydına işlenir.',
  'Sürüde topallık erken yakalanır', ['Video telefonda çekilir ya da seçilir; kareler yalnız cihazda işlenir, video yüklenmez ve saklanmaz.', 'Sırt eğriliği, adım düzeni ve baş hareketi ölçülür; öneri ölçülen göstergelerle birlikte gösterilir.', 'Skor geçmişi hayvan kartında izlenir; yüksek skorlu hayvanlar tırnak bakımı listesine düşer.']),
 ('/platform/ozellikler/barkodlu-satis', 'barcode', 'İşletme', 'Barkodlu satış ve ilaç karekodu',
  'USB ya da Bluetooth barkod okuyucuyla veya telefon ve tablet kamerasıyla ürün okutun; ilaç karekodundan ürün, parti ve son kullanma tarihi alınır.',
  'Kasada saniyeler içinde satış', ['Okuyucu takıldığı anda algılanır; ayrı ayar gerekmez. Okutulan ürün satış listesine eklenir.', 'Kamera ile okuma iPhone, iPad ve Android cihazlarda çalışır; görüntü dışarı gönderilmez.', 'Pet ve büyükbaş satış ekranlarında aynı şekilde çalışır; stok kendiliğinden düşer.']),
 ('/platform/ozellikler/ilanlar', 'hearts', 'Topluluk', 'Sahiplendirme, kayıp ve eş ilanları',
  'Klinik ve hasta sahipleri sahiplendirme, kayıp, bulundu ve eş arama ilanı verir; izin verilen ilanlar kliniğin web sitesinde kendiliğinden yayınlanır.',
  'Kliniğiniz mahallenin buluşma noktası olur', ['İlan hasta kartından tek dokunuşla, bilgileri hazır doldurulmuş olarak açılır; sahipsiz hayvanlar için elle de eklenir.', 'Eş arama ilanlarında erkekler mavi, dişiler pembe renk geçişli kalp çerçeveyle gösterilir.', '“Web sitemizde yayınlansın” kutusu kaldırılırsa ilan yalnız uygulama içinde kalır.']),
 ('/platform/ozellikler/ekip-odul-prim', 'team', 'Ekip', 'Ekip profilleri, ödüller ve prim',
  'Ekip profilleri, aylık sıralama, puan ve hediye kuralları ile personel prim raporu tek sayfada; sayfayı yalnız bayi yöneticisi görür.',
  'Başarı görünür, emek ödüllendirilir', ['Kimlerin puan ve ödüllere dahil olacağını yönetici seçer; satış ve hizmet cirosuna göre prim kendiliğinden hesaplanır.', 'Her ekip üyesi profilini sağ üst menüden düzenler; doğum günleri yöneticiye hatırlatılır.', 'İzin verilen profiller kliniğin web sitesinde “Ekibimiz” bölümünde yayınlanır.']),
 ('/platform/ozellikler/aile-fotograflari', 'photos', 'Hasta sahibi', 'Aile ve anı fotoğrafları',
  'Hasta sahipleri ve ekip, aile ve anı fotoğraflarını ekler; onaylanan ve yayın izni verilen fotoğraflar kliniğin web sitesinde kart dizilimiyle gösterilir.',
  'Mutlu aileler vitrininiz olur', ['Her aile üç fotoğrafa kadar ekler; soyadı ve yayın izni fotoğrafla birlikte saklanır.', 'Klinik onaylamadan hiçbir fotoğraf yayınlanmaz; izin geri alınırsa sitede hemen gizlenir.', 'Gebelik takibindeki ultrason ve doğum anı fotoğrafları da izinle aynı vitrine eklenebilir.']),
 ('/platform/ozellikler/hediye-sms', 'gift', 'Paketler', 'Pakete hediye SMS',
  'Hediye SMS kampanyası açıkken, seçtiğiniz paketin hediye SMS kredisi abonelik başladığında hesabınıza bir kez yüklenir; hatırlatmalara ilk günden başlarsınız.',
  'İlk günden mesaj gönderin', ['Hediye miktarı paketler sayfasında her paketin altında yazar; satın alma veya paket ataması tamamlanınca kendiliğinden yüklenir.', 'Yüklenen hediye kredisi bakiyenizde kalır ve kullanılmaya devam eder; ek SMS paketleriyle birlikte tek bakiyede izlenir.', 'Kredi hareketleri “Paket hediyesi” açıklamasıyla kayıt defterinde görünür; aynı dönem için iki kez yüklenmez.']),
 ('/platform/ozellikler/ciftlik-uygulamasi', 'farmapp', 'Büyükbaş', 'Çiftlik ekibi uygulaması ve rasyon',
  'Çiftçi, çoban ve sağımcı kendi telefonundan süt, tartım, hastalık ve doğum kaydı girer; hekim kayıtları klinikte görür, rasyonu hazırlar ve karma çizelgesini ekibe gönderir.',
  'Sahadaki herkes aynı sürüde', ['Ekip üyesi SMS ile gelen davet ve PIN ile girer; herkes yalnız yetkili olduğu kaydı görür, yem fiyatı ve maliyet yalnız işletme sahibine açıktır.', 'Rasyon hazırlayıcı kuru madde, enerji, protein, lif, kalsiyum ve fosfor dengesini hesaplar; karma çizelgesi baş sayısına göre yükleme sırasıyla çıkar, son karar hekim veya zooteknistindir.', 'Resmî bildirim listesi, ağıl sayımı, RFID okuyucu, Excel ile hayvan aktarımı, karekodla doğrulanan satış belgesi, mera planı ve sürü risk uyarıları aynı bölümde.']),
]

# ───────────────────────── Karşılaştırma ─────────────────────────
# Program anahtarları yalnız bu dosyada iç kullanımdır; sayfada hiçbir yerde ad geçmez.
PROGRAMS = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p9', 'p10']
ALL = set(PROGRAMS)
ROWS = [
 ('Klinik', [
  ('Hasta ve hasta sahibi kartı, muayene kaydı', ALL),
  ('Randevu takvimi ve hekim bazlı planlama', {'p1', 'p2', 'p3', 'p4', 'p6'}),
  ('Aşı takvimi ve otomatik aşı planı', {'p1', 'p2', 'p3', 'p7', 'p8'}),
  ('Gelişmiş SOAP muayene ve görsel diş şeması', set()),
  ('Laboratuvar ve tür bazlı referans aralıkları', {'p1', 'p2', 'p3', 'p4', 'p7', 'p8'}),
  ('Laboratuvar ve görüntüleme cihazı entegrasyonu', {'p2', 'p3', 'p4'}),
  ('Tahlil fotoğrafından değer okuma', {'p1'}),
  ('DICOM / PACS görüntüleyici', {'p4'}),
  ('Röntgen görüntüsüne yapay zekâ yorumu', {'p1'}),
  ('Ameliyat ve anestezi kaydı', {'p4', 'p8'}),
  ('Yatış, yoğun bakım panosu ve bölme planı', {'p1', 'p3', 'p4'}),
  ('Dijital onam formu ve uzaktan imza', {'p1'}),
  ('İlaç güvenliği: tür, alerji ve etkileşim uyarısı', set()),
  ('Bakanlık ilaç kataloğu, kiloya göre doz ve arınma süresi', set()),
  ('Gebelik ve doğum takip cetveli', set()),
  ('Kronik hastalık takibi ve bakım koçu', set()),
  ('Klinik hesaplayıcılar: doz, infüzyon ve sıvı', set()),
 ]),
 ('Yapay zekâ', [
  ('Yapay zekâ klinik asistanı', {'p1', 'p2', 'p4'}),
  ('Muayene konuşmasından otomatik SOAP notu', set()),
  ('Sesli komut ve dikte', {'p4'}),
  ('Gelmeme riski ve akıllı uyarı etiketleri', set()),
  ('Telefon kamerasıyla uykuda solunum sayımı', set()),
  ('Videodan topallık skoru', set()),
 ]),
 ('İletişim', [
  ('SMS hatırlatmaları', {'p1', 'p2', 'p3', 'p4', 'p6'}),
  ('WhatsApp mesajları', {'p1', 'p2', 'p3'}),
  ('Çok kanallı gelen kutusu: WhatsApp, Instagram, Facebook, e-posta', {'p2'}),
  ('Kliniğin kendi hattından aracısız SMS ve WhatsApp', set()),
  ('KVKK onay formu ve iletişim izinleri', {'p1', 'p3'}),
 ]),
 ('Hasta sahibi ve web', [
  ('Hasta sahibi portalı ve mobil uygulaması', {'p1', 'p2', 'p3', 'p7'}),
  ('Online randevu', {'p2'}),
  ('Hazır klinik web sitesi oluşturucu', set()),
  ('Evden takip, evde hizmet ve canlı rota', set()),
  ('Sahiplendirme, kayıp ve eş arama ilanları', set()),
  ('Aile ve anı fotoğrafları', set()),
 ]),
 ('İşletme', [
  ('Stok ve ürün takibi', {'p1', 'p2', 'p3', 'p4', 'p5', 'p8'}),
  ('Kamerayla barkod ve ilaç karekodu okuma', set()),
  ('e-Fatura ve e-Arşiv', {'p1', 'p2', 'p4', 'p5'}),
  ('e-Reçete, ATS ve İTS', {'p1', 'p2', 'p5'}),
  ('Yazarkasa POS entegrasyonu', {'p1', 'p4', 'p5'}),
  ('Muhasebe, cari hesap ve gelişmiş raporlar', {'p1', 'p2', 'p3', 'p4'}),
  ('Çok şubeli yönetim', set()),
  ('Personel rolleri, yetkiler ve iki adımlı doğrulama', {'p1', 'p2'}),
  ('İş takibi panosu', {'p1'}),
  ('Ekip profilleri, prim raporu ve ödüller', set()),
  ('Büyükbaş, koyun ve keçi hekimliği', {'p3', 'p5', 'p9'}),
 ]),
 ('Altyapı', [
  ('Bulut tabanlı, kurulumsuz kullanım', {'p1', 'p2', 'p6'}),
  ('iOS, Android ve masaüstü uygulamaları', {'p1', 'p3'}),
  ('14 dilde arayüz', set()),
  ('Uygulama içi eğitim rehberi', {'p2', 'p3'}),
  ('Ücretsiz başlangıç paketi', {'p7'}),
 ]),
]

TEXT = {
 'eyebrow': 'KARŞILAŞTIRMA',
 'title': 'Neden bizi tercih etmelisiniz?',
 'lead': 'VetZimo’yu Türkiye’de satılan 10 veteriner hasta takip programıyla özellik özellik karşılaştırdık. İlk sütun VetZimo; diğer programlar en çok özelliği olandan en aza doğru sıralandı.',
 'score': 'Toplam özellik',
 'feature': 'Özellik',
 'total': 'Toplam',
 'yes': 'Var',
 'no': 'Belirtilmemiş',
 'only': 'Yalnız VetZimo’da',
 'legend_yes': 'Özellik var',
 'legend_no': 'Tanıtımında belirtilmemiş',
 'legend_only': 'Karşılaştırılan programlarda yok',
 'scroll': 'Tabloyu yana kaydırarak tüm programları görün.',
 'note': 'Karşılaştırma, Türkiye’de satılan 10 veteriner hasta takip programının Aralık 2026 itibarıyla herkese açık tanıtım sayfalarında belirttiği özelliklere göre hazırlanmıştır. Program adları verilmemiştir; tanıtımda belirtilmeyen özellikler “—” ile gösterilir.',
 'm_eyebrow': 'HER ZAMAN ON ADIM ÖNDE',
 'm_title': 'Sektörün ilklerini biz getiriyoruz',
 'm_p1': 'Tablodaki özelliklerin büyük bölümünü veteriner hekimliğine ilk kez VetZimo getirdi: muayene konuşmasını cihazda SOAP notuna çeviren asistan, telefon kamerasıyla uykuda solunum sayımı, videodan topallık skoru, kliniğin kendi hattından aracısız SMS ve WhatsApp, hazır klinik web sitesi, sahiplendirme ilanları ve tek pakette büyükbaş hekimliği.',
 'm_p2': 'Bunlar bir defalık yenilikler değil, çalışma biçimimiz. Sahadaki hekimleri dinliyor, yeni özellikleri ek ücret istemeden mevcut paketlere ekliyoruz. Hedefimiz bir adım önde olmak değil; yenilikçi yaklaşımımızla her zaman on adım önde olmak.',
 'm_p3': 'Bugün dünyada hasta takibini, ekip yönetimini, klinik web sitesini, hasta sahibi uygulamasını, büyükbaş hekimliğini, cihazda çalışan yapay zekâyı ve 14 dili tek sistemde bu derinlikte birleştiren başka bir platform yok. VetZimo, dünyanın en kapsamlı ve en profesyonel veteriner klinik sistemi olmak için tasarlandı.',
 'm_cta': 'Farkı kendi kliniğinizde görün',
 'm_btn': 'Demo talep edin',
 'stat1': 'özellik',
 'stat1l': 'tek sistemde',
 'stat2l': 'yalnız VetZimo’da',
 'stat3': '14',
 'stat3l': 'dilde arayüz',
}

LETTERS = 'ABCDEFGHIJ'


def compare_html():
    rows = [r for _, group in ROWS for r in group]
    total = len(rows)
    counts = {p: sum(1 for _, s in rows if p in s) for p in PROGRAMS}
    order = sorted(PROGRAMS, key=lambda p: (-counts[p], PROGRAMS.index(p)))
    only = sum(1 for _, s in rows if not s)
    names = {p: f'Program {LETTERS[i]}' for i, p in enumerate(order)}
    t = {k: e(v) for k, v in TEXT.items()}
    yes = f'<span class="vc-y" role="img" aria-label="{t["yes"]}">✓</span>'
    no = f'<span class="vc-n" role="img" aria-label="{t["no"]}">—</span>'
    # Puan çubukları
    bars = [('VetZimo', total, True)] + [(names[p], counts[p], False) for p in order]
    score = ''.join(
        f'<li class="{"vc-us" if us else ""}"><span class="vc-bn">{e(n)}</span><span class="vc-bt"><i style="--w:{round(c * 100 / total)}%"></i></span><b>{c}/{total}</b></li>'
        for n, c, us in bars)
    head = f'<th scope="col">{t["feature"]}</th><th scope="col" class="vc-us">VetZimo</th>' + ''.join(f'<th scope="col">{e(names[p])}</th>' for p in order)
    body = ''
    for group, items in ROWS:
        body += f'<tr class="vc-group"><th scope="rowgroup" colspan="{len(order) + 2}">{e(group)}</th></tr>'
        for label, have in items:
            mark = f' <small class="vc-only">{t["only"]}</small>' if not have else ''
            body += f'<tr><th scope="row">{e(label)}{mark}</th><td class="vc-us">{yes}</td>' + ''.join(f'<td>{yes if p in have else no}</td>' for p in order) + '</tr>'
    foot = f'<tr><th scope="row">{t["total"]}</th><td class="vc-us">{total}</td>' + ''.join(f'<td>{counts[p]}</td>' for p in order) + '</tr>'
    return (f'<section class="vc-compare" data-ms-compare data-edit-area="Karşılaştırma">'
            f'<header class="vc-head"><span class="eyebrow">{t["eyebrow"]}</span><h2>{t["title"]}</h2><p>{t["lead"]}</p></header>'
            f'<div class="vc-stats"><div><b>{total}</b><span>{t["stat1"]} · {t["stat1l"]}</span></div><div><b>{only}</b><span>{t["stat2l"]}</span></div><div><b>{t["stat3"]}</b><span>{t["stat3l"]}</span></div></div>'
            f'<div class="vc-score-box"><h3>{t["score"]}</h3><ol class="vc-score">{score}</ol></div>'
            f'<p class="vc-legend"><span>{yes} {t["legend_yes"]}</span><span>{no} {t["legend_no"]}</span><span><small class="vc-only">{t["only"]}</small> {t["legend_only"]}</span></p>'
            f'<p class="vc-hint">{t["scroll"]}</p>'
            f'<div class="vc-wrap" role="region" aria-label="{t["title"]}" tabindex="0"><table class="vc-table"><thead><tr>{head}</tr></thead><tbody>{body}</tbody><tfoot>{foot}</tfoot></table></div>'
            f'<p class="vc-note">{t["note"]}</p>'
            f'<article class="vc-manifesto"><div class="lp-mesh" aria-hidden="true"><i></i><i></i><i></i></div><span class="eyebrow">{t["m_eyebrow"]}</span><h2>{t["m_title"]}</h2>'
            f'<p>{t["m_p1"]}</p><p>{t["m_p2"]}</p><p class="vc-world">{t["m_p3"]}</p>'
            f'<div class="vc-cta"><strong>{t["m_cta"]}</strong><a href="/platform/demo" class="button primary">{t["m_btn"]}</a></div></article></section>')


def strings():
    """Çeviri kataloğuna girmesi gereken tüm Türkçe metinler (test ve çeviri betiği kullanır)."""
    out = set(TEXT.values()) | {g for g, _ in ROWS} | {label for _, items in ROWS for label, _ in items}
    for path, art, eyebrow, title, lead, h2, bullets in FEATURES_NEW:
        out |= {eyebrow, title, lead, h2, *bullets, 'YENİ · ' + eyebrow}
    import re
    for svg in ART_NEW.values():
        out |= set(re.findall(r'aria-label="([^"]+)"', svg))
        out |= {x for x in re.findall(r'>([^<>]*\w[^<>]*)</text>', svg) if re.search(r'[A-Za-zÇĞİÖŞÜçğıöşü]{3,}', x)}
    return sorted(out)
