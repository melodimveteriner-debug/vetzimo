"""Satış sitesi ekleri (market-features.py tarafından kullanılır):
 - Son eklenen özelliklerin vitrin kartları, hareketli çizimleri ve tanıtım sayfaları,
 - Özellikler sayfasındaki "Neden bizi tercih etmelisiniz?" karşılaştırması ve kapanış yazısı.
Karşılaştırma verisi, Türkiye'de satılan 10 veteriner hasta takip programının herkese açık tanıtım sayfalarında
belirttiği özelliklerden derlenmiştir; program adları bilerek yazılmaz (yalnız Program A, B … olarak gösterilir).
Tanıtımında belirtilmeyen özellik "—" (belirtilmemiş) gösterilir, "yok" denmez."""
import html
import os
import subprocess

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

# Aralık 2026 yenilikleri: en yeni özellikler vitrinde en başta görünür.
ART_CV = {
 'yearreview': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Kliniğin yılı sesli ve hareketli bir hikâyeyle özetleniyor">
  <rect x="18" y="16" width="284" height="148" rx="16" fill="#1f2a44"/>
  <g class="ms-float"><text x="160" y="58" text-anchor="middle" font-size="30" font-weight="800" fill="#fff">2026</text></g>
  <g><rect class="ms-fill ms-a" x="44" y="74" width="232" height="6" rx="3"/></g>
  <g class="ms-slide"><rect x="40" y="92" width="72" height="50" rx="10" class="ms-b"/><text x="76" y="116" text-anchor="middle" font-size="16" font-weight="800" fill="#fff">4.812</text><text x="76" y="132" text-anchor="middle" font-size="8" fill="#fff">muayene</text></g>
  <g class="ms-slide" style="animation-delay:.5s"><rect x="124" y="92" width="72" height="50" rx="10" class="ms-c"/><text x="160" y="116" text-anchor="middle" font-size="16" font-weight="800" fill="#fff">1.296</text><text x="160" y="132" text-anchor="middle" font-size="8" fill="#fff">yeni dost</text></g>
  <g class="ms-slide" style="animation-delay:1s"><rect x="208" y="92" width="72" height="50" rx="10" class="ms-g"/><text x="244" y="116" text-anchor="middle" font-size="16" font-weight="800" fill="#fff">%18</text><text x="244" y="132" text-anchor="middle" font-size="8" fill="#fff">büyüme</text></g>
  <g class="ms-pulse"><circle cx="276" cy="36" r="11" class="ms-a"/><path d="M272 30v12l9-6z" fill="#fff"/></g>
  <g transform="translate(40 30)"><rect class="ms-bar ms-d" x="0" y="0" width="3" height="12" rx="1.5"/><rect class="ms-bar ms-d" x="6" y="0" width="3" height="12" rx="1.5" style="animation-delay:.2s"/><rect class="ms-bar ms-d" x="12" y="0" width="3" height="12" rx="1.5" style="animation-delay:.4s"/></g>
 </svg>''',
 'festive': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Klinik Nabzı ekranı özel güne göre kendiliğinden temalanıyor">
  <rect x="18" y="18" width="284" height="144" rx="16" class="ms-soft"/>
  <rect x="18" y="18" width="284" height="40" rx="16" class="ms-a"/>
  <g class="ms-float"><path d="M58 30l3 7 7 1-5 5 1 7-6-4-6 4 1-7-5-5 7-1z" fill="#ffd166"/></g>
  <text x="80" y="44" font-size="12" font-weight="700" fill="#fff">Dünya Hayvanları Koruma Günü</text>
  <g class="ms-blink"><circle cx="270" cy="38" r="4" fill="#ffd166"/><circle cx="284" cy="30" r="3" fill="#fff"/><circle cx="256" cy="28" r="2.5" fill="#fff"/></g>
  <g><rect class="ms-row ms-b" x="34" y="74" width="78" height="72" rx="12" opacity=".85"/><rect class="ms-row ms-c" x="122" y="74" width="78" height="72" rx="12" opacity=".85" style="animation-delay:.4s"/><rect class="ms-row ms-g" x="210" y="74" width="78" height="72" rx="12" opacity=".85" style="animation-delay:.8s"/></g>
  <g fill="#fff" font-size="9" font-weight="700" text-anchor="middle"><text x="73" y="138">Randevu</text><text x="161" y="138">Aşı</text><text x="249" y="138">Ciro</text></g>
  <g class="ms-pulse"><path d="M73 96c-6-8-18-2-12 8l12 10 12-10c6-10-6-16-12-8z" fill="#fff"/></g>
  <g class="ms-stamp"><circle cx="161" cy="104" r="14" fill="#fff" opacity=".9"/><path class="ms-tick" d="M154 104l5 5 9-10"/></g>
  <g class="ms-float"><text x="249" y="112" text-anchor="middle" font-size="18" font-weight="800" fill="#fff">₺</text></g>
 </svg>''',
 'synch': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Senkronizasyon protokolünün günleri takvime ve hatırlatmalara dönüşüyor">
  <rect x="16" y="18" width="288" height="144" rx="16" class="ms-soft"/>
  <text x="30" y="42" font-size="12" font-weight="700" fill="#1f2a44">Ovsynch protokolü · Sarıkız</text>
  <path d="M40 92h240" stroke="#cbd5e1" stroke-width="4" stroke-linecap="round"/><path class="ms-fill" d="M40 92h170" stroke="#1baf7a" stroke-width="4" stroke-linecap="round"/>
  <g font-size="9" font-weight="700" fill="#1f2a44" text-anchor="middle"><text x="48" y="120">0. gün</text><text x="118" y="120">7. gün</text><text x="188" y="120">9. gün</text><text x="262" y="120">10. gün</text></g>
  <g fill="#64748b" font-size="8" text-anchor="middle"><text x="48" y="134">GnRH</text><text x="118" y="134">PGF2α</text><text x="188" y="134">GnRH</text><text x="262" y="134">Tohumlama</text></g>
  <circle cx="48" cy="92" r="9" class="ms-g"/><circle cx="118" cy="92" r="9" class="ms-g"/><g class="ms-pulse"><circle cx="188" cy="92" r="10" class="ms-c"/></g><circle cx="262" cy="92" r="9" fill="#cbd5e1"/>
  <g class="ms-slide"><rect x="196" y="50" width="96" height="26" rx="13" class="ms-a"/><text x="244" y="67" text-anchor="middle" font-size="9" font-weight="700" fill="#fff">Yarın 08:00 hatırlat</text></g>
  <rect x="28" y="142" width="60" height="12" rx="6" fill="#e0f2fe"/><text x="58" y="151" text-anchor="middle" font-size="7.5" font-weight="700" fill="#0369a1">Kulak implantı</text>
 </svg>''',
 'farmroute': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Hekim, işletmeleri gerçek yol rotasıyla sırayla ziyaret ediyor">
  <rect x="14" y="14" width="292" height="152" rx="16" fill="#e8f3ea"/>
  <path d="M14 120q60-30 120-6t172-24" stroke="#fff" stroke-width="12" fill="none"/><path d="M90 14v152" stroke="#fff" stroke-width="10"/><path d="M210 14q-10 80 30 152" stroke="#fff" stroke-width="10" fill="none"/>
  <path class="ms-route" d="M54 140q30-10 36-40t40-6 80 -8 40-48"/>
  <g class="ms-float"><circle cx="54" cy="140" r="11" class="ms-a"/><text x="54" y="144" text-anchor="middle" font-size="10" font-weight="800" fill="#fff">H</text></g>
  <g><circle cx="90" cy="100" r="9" class="ms-g"/><text x="90" y="104" text-anchor="middle" font-size="9" font-weight="800" fill="#fff">1</text></g>
  <g><circle cx="210" cy="86" r="9" class="ms-g"/><text x="210" y="90" text-anchor="middle" font-size="9" font-weight="800" fill="#fff">2</text></g>
  <g class="ms-pulse"><circle cx="250" cy="38" r="10" class="ms-c"/><text x="250" y="42" text-anchor="middle" font-size="9" font-weight="800" fill="#fff">3</text></g>
  <g class="ms-slide"><rect x="168" y="124" width="126" height="32" rx="10" fill="#fff"/><text x="178" y="138" font-size="9" font-weight="700" fill="#1f2a44">42 km · 1 sa 05 dk</text><text x="178" y="150" font-size="8" fill="#0f7a50">Gerçek yol rotası</text></g>
  <g class="ms-stamp"><rect x="24" y="24" width="98" height="24" rx="12" class="ms-c"/><text x="73" y="40" text-anchor="middle" font-size="9" font-weight="700" fill="#fff">Hekim Çağır</text></g>
 </svg>''',
 'queue': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Bekleme salonu ekranında sıradaki hasta çağrılıyor">
  <rect x="20" y="18" width="190" height="120" rx="12" fill="#1f2a44"/><rect x="104" y="138" width="22" height="16" fill="#1f2a44"/><rect x="82" y="152" width="66" height="8" rx="4" fill="#1f2a44"/>
  <text x="36" y="44" font-size="10" fill="#cbd5e1">ŞİMDİ ÇAĞRILIYOR</text>
  <g class="ms-pulse"><text x="36" y="86" font-size="38" font-weight="800" fill="#ffd166">A-17</text></g>
  <text x="36" y="108" font-size="11" fill="#fff">Muayene odası 2</text>
  <g font-size="9" fill="#94a3b8"><text x="150" y="70">A-18</text><text x="150" y="86">A-19</text><text x="150" y="102">B-04</text></g>
  <g class="ms-wave"><path d="M232 70q10 20 0 40"/></g><g class="ms-wave" style="animation-delay:.6s"><path d="M244 60q16 30 0 60"/></g>
  <rect x="258" y="40" width="46" height="86" rx="10" class="ms-soft"/><g class="ms-stamp"><rect x="266" y="92" width="30" height="22" rx="7" class="ms-a"/><text x="281" y="107" text-anchor="middle" font-size="8" font-weight="700" fill="#fff">Çağır</text></g>
  <g><rect class="ms-row ms-b" x="266" y="52" width="30" height="8" rx="4"/><rect class="ms-row ms-g" x="266" y="66" width="22" height="8" rx="4" style="animation-delay:.5s"/></g>
 </svg>''',
 'vpack': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Peşin satılan aşı paketinde her uygulamada bir doz düşüyor">
  <rect x="18" y="20" width="160" height="140" rx="16" class="ms-soft"/>
  <text x="32" y="44" font-size="12" font-weight="700" fill="#1f2a44">Yavru aşı paketi</text><text x="32" y="60" font-size="9" fill="#64748b">Peşin ödendi · 5 doz</text>
  <g><circle cx="44" cy="90" r="11" class="ms-g"/><circle cx="72" cy="90" r="11" class="ms-g"/><g class="ms-stamp"><circle cx="100" cy="90" r="11" class="ms-g"/></g><circle cx="128" cy="90" r="11" fill="#e2e8f0"/><circle cx="156" cy="90" r="11" fill="#e2e8f0"/></g>
  <g><path class="ms-tick" d="M39 90l4 4 7-8" stroke="#fff"/><path class="ms-tick" d="M67 90l4 4 7-8" stroke="#fff"/><path class="ms-tick" d="M95 90l4 4 7-8" stroke="#fff"/></g>
  <rect x="32" y="116" width="132" height="30" rx="10" fill="#e3f6ec"/><text x="98" y="135" text-anchor="middle" font-size="11" font-weight="700" fill="#0f7a50">Kalan 2 doz</text>
  <g class="ms-float" transform="translate(210 40)"><rect x="0" y="30" width="70" height="18" rx="9" class="ms-b"/><rect x="66" y="35" width="26" height="8" rx="3" fill="#94a3b8"/><rect x="-14" y="34" width="16" height="10" rx="3" class="ms-a"/><path d="M92 39h14" stroke="#94a3b8" stroke-width="3" stroke-linecap="round"/><rect class="ms-fill ms-d" x="6" y="34" width="40" height="10" rx="5" opacity=".7"/></g>
  <text x="246" y="120" text-anchor="middle" font-size="10" font-weight="700" fill="#1f2a44">3/5 uygulandı</text>
 </svg>''',
 'cashbox': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Kasalar arası aktarım ve gün sonu sayımı">
  <g><rect x="20" y="30" width="90" height="62" rx="12" class="ms-a"/><text x="32" y="52" font-size="10" font-weight="700" fill="#fff">Ana kasa</text><text x="32" y="78" font-size="15" font-weight="800" fill="#fff">₺18.420</text></g>
  <g><rect x="210" y="30" width="90" height="62" rx="12" class="ms-b"/><text x="222" y="52" font-size="10" font-weight="700" fill="#fff">POS</text><text x="222" y="78" font-size="15" font-weight="800" fill="#fff">₺9.760</text></g>
  <path d="M118 60h84" stroke="#cbd5e1" stroke-width="3" stroke-dasharray="6 6"/><g class="ms-move" style="--dx:70px"><circle cx="126" cy="60" r="9" fill="#ffd166"/><text x="126" y="64" text-anchor="middle" font-size="10" font-weight="800" fill="#1f2a44">₺</text></g>
  <rect x="20" y="104" width="280" height="58" rx="12" class="ms-soft"/><text x="32" y="124" font-size="11" font-weight="700" fill="#1f2a44">Gün sonu sayımı</text>
  <g font-size="9" fill="#64748b"><text x="32" y="142">Beklenen ₺18.420</text><text x="140" y="142">Sayılan ₺18.420</text></g>
  <g class="ms-stamp"><rect x="232" y="114" width="58" height="36" rx="10" fill="#e3f6ec"/><path class="ms-tick" d="M246 132l6 6 12-12"/></g>
 </svg>''',
 'hr': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Vardiya planı, izin talebi ve onayı">
  <rect x="16" y="18" width="190" height="144" rx="14" class="ms-soft"/>
  <g font-size="8" font-weight="700" fill="#64748b" text-anchor="middle"><text x="70" y="36">Pzt</text><text x="102" y="36">Sal</text><text x="134" y="36">Çar</text><text x="166" y="36">Per</text></g>
  <g font-size="9" font-weight="700" fill="#1f2a44"><text x="24" y="60">Ayşe</text><text x="24" y="90">Mert</text><text x="24" y="120">Elif</text><text x="24" y="150">Can</text></g>
  <g><rect class="ms-row ms-a" x="56" y="50" width="60" height="14" rx="7"/><rect class="ms-row ms-b" x="120" y="50" width="60" height="14" rx="7" style="animation-delay:.3s"/><rect class="ms-row ms-g" x="56" y="80" width="124" height="14" rx="7" style="animation-delay:.6s"/><rect class="ms-row ms-c" x="88" y="110" width="60" height="14" rx="7" style="animation-delay:.9s"/><rect class="ms-row ms-e" x="56" y="140" width="92" height="14" rx="7" style="animation-delay:1.2s"/></g>
  <g class="ms-slide"><rect x="218" y="36" width="88" height="108" rx="14" fill="#1f2a44"/><text x="230" y="58" font-size="10" font-weight="700" fill="#fff">İzin talebi</text><text x="230" y="76" font-size="8.5" fill="#cbd5e1">Elif · 2 gün</text><text x="230" y="90" font-size="8.5" fill="#cbd5e1">23–24 Ara</text>
  <g class="ms-stamp"><rect x="230" y="104" width="64" height="24" rx="12" class="ms-g"/><text x="262" y="120" text-anchor="middle" font-size="9" font-weight="700" fill="#fff">Onaylandı</text></g></g>
 </svg>''',
 'boss': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Patron ekranında günün özeti ve şube karşılaştırması">
  <rect x="16" y="16" width="288" height="148" rx="16" class="ms-soft"/>
  <g><rect x="28" y="28" width="82" height="48" rx="10" class="ms-a"/><text x="38" y="46" font-size="8" fill="#fff">Bugün tahsilat</text><text x="38" y="66" font-size="14" font-weight="800" fill="#fff">₺24.380</text></g>
  <g><rect x="119" y="28" width="82" height="48" rx="10" class="ms-b"/><text x="129" y="46" font-size="8" fill="#fff">Muayene</text><text x="129" y="66" font-size="14" font-weight="800" fill="#fff">38</text></g>
  <g><rect x="210" y="28" width="82" height="48" rx="10" class="ms-c"/><text x="220" y="46" font-size="8" fill="#fff">Vadesi gelen</text><text x="220" y="66" font-size="14" font-weight="800" fill="#fff">₺6.150</text></g>
  <g transform="translate(36 150)"><rect class="ms-bar ms-a" x="0" y="-50" width="14" height="50" rx="4"/><rect class="ms-bar ms-a" x="22" y="-34" width="14" height="34" rx="4" style="animation-delay:.15s"/><rect class="ms-bar ms-a" x="44" y="-58" width="14" height="58" rx="4" style="animation-delay:.3s"/><rect class="ms-bar ms-b" x="66" y="-40" width="14" height="40" rx="4" style="animation-delay:.45s"/><rect class="ms-bar ms-b" x="88" y="-62" width="14" height="62" rx="4" style="animation-delay:.6s"/><rect class="ms-bar ms-b" x="110" y="-46" width="14" height="46" rx="4" style="animation-delay:.75s"/></g>
  <g class="ms-send"><rect x="196" y="96" width="96" height="56" rx="10" fill="#1f2a44"/><path d="M204 106l40 22 40-22" stroke="#fff" stroke-width="2.5" fill="none"/><text x="244" y="146" text-anchor="middle" font-size="8.5" font-weight="700" fill="#ffd166">Her akşam 20:00</text></g>
 </svg>''',
 'iys': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="İletişim onayları İleti Yönetim Sistemi ile eşitleniyor">
  <rect x="18" y="26" width="118" height="128" rx="14" class="ms-soft"/><text x="30" y="48" font-size="11" font-weight="700" fill="#1f2a44">Onaylar</text>
  <g font-size="9" fill="#1f2a44"><text x="30" y="74">SMS</text><text x="30" y="102">Arama</text><text x="30" y="130">E-posta</text></g>
  <g><rect x="92" y="64" width="30" height="14" rx="7" class="ms-g"/><circle cx="115" cy="71" r="5" fill="#fff"/><rect x="92" y="92" width="30" height="14" rx="7" class="ms-g"/><circle cx="115" cy="99" r="5" fill="#fff"/><rect x="92" y="120" width="30" height="14" rx="7" fill="#cbd5e1"/><circle cx="99" cy="127" r="5" fill="#fff"/></g>
  <path d="M146 90h60" stroke="#cbd5e1" stroke-width="3" stroke-dasharray="6 6"/>
  <g class="ms-move" style="--dx:48px"><rect x="146" y="82" width="16" height="16" rx="4" class="ms-a"/></g>
  <g class="ms-spin" style="transform-origin:258px 90px"><circle cx="258" cy="90" r="44" fill="none" stroke="#1aa6b7" stroke-width="5" stroke-dasharray="40 20"/></g>
  <circle cx="258" cy="90" r="32" class="ms-a"/><text x="258" y="96" text-anchor="middle" font-size="16" font-weight="800" fill="#fff">İYS</text>
 </svg>''',
 'api': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Açık API ile veriler okunuyor, webhook ile olaylar anında iletiliyor">
  <rect x="16" y="20" width="150" height="140" rx="14" fill="#1f2a44"/>
  <g font-family="ui-monospace,monospace" font-size="9"><text x="28" y="42" fill="#7dd3fc">GET /v1/appointments</text><text x="28" y="60" fill="#cbd5e1">{</text><text x="40" y="76" fill="#fde68a">"patient": "Pamuk",</text><text x="40" y="92" fill="#fde68a">"time": "10:30",</text><text x="40" y="108" fill="#86efac">"status": "ok"</text><text x="28" y="124" fill="#cbd5e1">}</text></g>
  <g class="ms-blink"><rect x="28" y="134" width="6" height="12" fill="#86efac"/></g>
  <path d="M176 60h50M176 120h50" stroke="#cbd5e1" stroke-width="3" stroke-dasharray="5 5"/>
  <g class="ms-move" style="--dx:40px"><circle cx="180" cy="60" r="6" class="ms-b"/></g><g class="ms-move" style="--dx:40px;animation-delay:1.3s"><circle cx="180" cy="120" r="6" class="ms-c"/></g>
  <rect x="234" y="38" width="70" height="44" rx="10" class="ms-soft"/><text x="269" y="64" text-anchor="middle" font-size="10" font-weight="700" fill="#1f2a44">Muhasebe</text>
  <rect x="234" y="98" width="70" height="44" rx="10" class="ms-soft"/><text x="269" y="118" text-anchor="middle" font-size="10" font-weight="700" fill="#1f2a44">Webhook</text><text x="269" y="132" text-anchor="middle" font-size="8" fill="#0f7a50">imzalı</text>
 </svg>''',
 'dues': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Senet, çek ve gider vadeleri takvimde izleniyor">
  <rect x="16" y="18" width="170" height="144" rx="14" class="ms-soft"/>
  <rect x="16" y="18" width="170" height="30" rx="14" class="ms-a"/><text x="30" y="38" font-size="11" font-weight="700" fill="#fff">Aralık · vadeler</text>
  <g fill="#e2e8f0"><rect x="28" y="58" width="26" height="20" rx="5"/><rect x="60" y="58" width="26" height="20" rx="5"/><rect x="92" y="58" width="26" height="20" rx="5"/><rect x="124" y="58" width="26" height="20" rx="5"/><rect x="28" y="84" width="26" height="20" rx="5"/><rect x="92" y="84" width="26" height="20" rx="5"/><rect x="124" y="84" width="26" height="20" rx="5"/><rect x="28" y="110" width="26" height="20" rx="5"/><rect x="60" y="110" width="26" height="20" rx="5"/><rect x="92" y="110" width="26" height="20" rx="5"/><rect x="28" y="136" width="26" height="20" rx="5"/><rect x="60" y="136" width="26" height="20" rx="5"/><rect x="92" y="136" width="26" height="20" rx="5"/><rect x="124" y="136" width="26" height="20" rx="5"/></g>
  <g class="ms-pulse"><rect x="60" y="84" width="26" height="20" rx="5" class="ms-c"/></g><rect x="124" y="110" width="26" height="20" rx="5" class="ms-g"/>
  <g class="ms-slide"><rect x="198" y="30" width="108" height="50" rx="12" fill="#fff"/><text x="210" y="50" font-size="9" font-weight="700" fill="#1f2a44">Senet · 3/6</text><text x="210" y="68" font-size="11" font-weight="800" fill="#eb6834">₺4.500 yarın</text></g>
  <g class="ms-slide" style="animation-delay:.8s"><rect x="198" y="96" width="108" height="50" rx="12" fill="#fff"/><text x="210" y="116" font-size="9" font-weight="700" fill="#1f2a44">Tedarikçi faturası</text><text x="210" y="134" font-size="11" font-weight="800" fill="#0f7a50">₺12.800 ödendi</text></g>
 </svg>''',
 'domain': '''<svg class="ms-art" viewBox="0 0 320 180" role="img" aria-label="Kliniğin web sitesi kendi alan adında güvenli bağlantıyla yayında">
  <rect x="20" y="18" width="280" height="144" rx="14" class="ms-soft"/>
  <rect x="20" y="18" width="280" height="30" rx="14" fill="#1f2a44"/><circle cx="36" cy="33" r="4" fill="#eb6834"/><circle cx="50" cy="33" r="4" fill="#ffd166"/><circle cx="64" cy="33" r="4" fill="#1baf7a"/>
  <rect x="80" y="25" width="200" height="16" rx="8" fill="#fff"/><path d="M90 31a3 3 0 0 1 6 0v2h-6z" fill="none" stroke="#1baf7a" stroke-width="1.6"/><rect x="88" y="33" width="10" height="6" rx="1.5" class="ms-g"/>
  <g class="ms-type"><text x="104" y="37" font-size="9" font-weight="700" fill="#1f2a44">www.patiklinik.com</text></g>
  <rect x="36" y="62" width="130" height="14" rx="7" class="ms-a"/><rect x="36" y="84" width="104" height="8" rx="4" fill="#cbd5e1"/><rect x="36" y="98" width="116" height="8" rx="4" fill="#cbd5e1"/>
  <g class="ms-stamp"><rect x="36" y="118" width="90" height="26" rx="13" class="ms-c"/><text x="81" y="135" text-anchor="middle" font-size="9" font-weight="700" fill="#fff">Randevu al</text></g>
  <g class="ms-float"><circle cx="238" cy="104" r="40" class="ms-b" opacity=".9"/><path d="M216 112c6-10 16-12 22-8 6-4 16-2 22 8-6 8-38 8-44 0z" fill="#fff"/><circle cx="224" cy="92" r="5" fill="#fff"/><circle cx="252" cy="92" r="5" fill="#fff"/><circle cx="232" cy="82" r="4.5" fill="#fff"/><circle cx="244" cy="82" r="4.5" fill="#fff"/></g>
 </svg>''',
}

FEATURES_CV = [
 ('/platform/ozellikler/yil-ozeti', 'yearreview', 'Klinik', 'Yıl Özeti',
  'Kliniğinizin yılı muayene, aşı, yeni hasta ve ciro rakamlarıyla sesli, görselli, tam ekran bir hikâyeye dönüşür; her yıl kendi verinizle yenilenir.',
  'Bir yılın emeği tek bir hikâyede', ['Yalnız kendi kliniğinizin verisiyle hazırlanır; şubeler ve kedi-köpek ile büyükbaş bölümleri ayrı ayrı gösterilir.', 'Anlaşılır bir kadın sesiyle sesli ya da sessiz izlenir; başta ve sonda logo, yılın öne çıkan anları ve yenilikler yer alır.', 'Sondaki “Yenilikler hakkında bilgi al” düğmesiyle talebiniz bize ulaşır; ekibimiz sizi arayarak bilgi verir.']),
 ('/platform/ozellikler/ozel-gun-temalari', 'festive', 'Klinik', 'Özel gün ve hafta temaları',
  'Klinik Nabzı ekranı yılbaşı, bayramlar, Dünya Hayvanları Koruma Günü ve Veteriner Hekimler Günü gibi özel günlerde kendiliğinden temalanır.',
  'Ekranınız takvimle birlikte değişir', ['Takvim, kullandığınız dile göre ilgili ülkenin resmî ve dinî bayramlarını, özel gün ve haftalarını izler.', 'Aynı gün birden çok özel gün varsa yalnız biri gösterilir; temalar birbirine karışmaz ve gün bitince kendiliğinden kalkar.', 'Kedi-köpek, büyükbaş ve iki bölümü birlikte kullanan paketlerin hepsinde, tüm şubelerde aynı şekilde çalışır.']),
 ('/platform/ozellikler/ureme-protokolleri', 'synch', 'Büyükbaş', 'Senkronizasyon ve üreme protokolleri',
  'Ovsynch, Presynch, CIDR ve kulak implantı protokollerini hayvana ya da gruba başlatın; her uygulama günü takvime ve hatırlatmalara kendiliğinden düşer.',
  'Doğru gün, doğru uygulama', ['Hazır protokoller ve kendi protokolünüz: her adımın günü, ilacı ve saati bir kez tanımlanır, sonra tek dokunuşla uygulanır.', 'Kulak implantının takılma ve çıkarılma günleri izlenir; çıkarılmayan implant için uyarı verilir.', 'Uygulamalar hayvan kartına, iş listesine ve tohumlama kaydına bağlanır; gebelik kontrol günü de kendiliğinden planlanır.']),
 ('/platform/ozellikler/guzergah-hekim-cagir', 'farmroute', 'Büyükbaş', 'Güzergah takvimi, Hekim Çağır ve gerçek yol rotası',
  'Günün işletme ziyaretleri gerçek yol mesafesine göre sıralanır; çiftçi “Hekim Çağır” ile talep açar, hekim yola çıkınca ve yaklaşınca bildirim alır.',
  'Sahada daha az yol, daha çok hasta', ['Rota kuş uçuşu değil, gerçek karayolu mesafe ve süresiyle hesaplanır; sıra tek dokunuşla en kısa yola göre düzenlenir.', 'Güzergah takviminde gün gün işletme ziyaretleri, acil çağrılar ve tekrarlayan ziyaretler birlikte görünür.', 'Hekim yola çıktığında ve işletmeye yaklaştığında çiftçiye bildirim gider; ziyaret sonunda fiş ve kayıtlar aynı karttan girilir.']),
 ('/platform/ozellikler/siramatik', 'queue', 'Klinik', 'Sıramatik',
  'Bekleme salonundaki hastalar sıra numarası alır; hekim tek dokunuşla çağırır, numara ve oda televizyon ekranında sesli duyurulur.',
  'Kalabalık salon, düzenli sıra', ['Gelen hasta randevulu veya randevusuz olarak sıraya eklenir; bekleme süresi canlı izlenir.', 'Salondaki herhangi bir televizyon veya tablet, bir bağlantıyla çağrı ekranına dönüşür; ek cihaz gerekmez.', 'Her şubenin sırası ayrıdır; günün ortalama bekleme süresi ekranda izlenir.']),
 ('/platform/ozellikler/asi-paketleri', 'vpack', 'Klinik', 'Aşı paketleri',
  'Yavru aşı serisi veya yıllık aşı paketini peşin satın; her uygulamada paketten bir doz düşer, kalan doz hasta kartında görünür.',
  'Peşin satış, şeffaf takip', ['Paket içeriği, doz sayısı ve fiyatı bir kez tanımlanır; satış formunda tek seçimle satılır.', 'Aşı yapıldığında doz paketten düşer, ikinci kez ücret alınmaz; kalan doz ve sonraki aşı tarihi hasta kartında görünür.', 'Satılan paketler ve kalan dozlar paket ekranında ve patron ekranında ayrı izlenir.']),
 ('/platform/ozellikler/coklu-kasa', 'cashbox', 'İşletme', 'Çoklu kasa ve gün sonu',
  'Nakit, POS ve banka kasalarını ayrı tutun; kasalar arası aktarım yapın, günü sayım farkıyla birlikte kapatın.',
  'Her kuruş yerli yerinde', ['Her şubenin kasaları ayrıdır; tahsilat ve giderler seçilen kasaya kendiliğinden işlenir.', 'Gün sonu sayımında beklenen ve sayılan tutar karşılaştırılır; fark açıklamasıyla kayıt altına alınır.', 'Kasa raporu gün, hafta ve ay olarak, kasaya ve tahsilat yöntemine göre ayrıntılı görünür.']),
 ('/platform/ozellikler/insan-kaynaklari', 'hr', 'Ekip', 'İnsan kaynakları: izin, vardiya, mesai',
  'Personel izin talebini uygulamadan gönderir; yönetici onaylar veya reddeder. Vardiya planı ve fazla mesai aynı ekranda.',
  'Ekip planı tek bakışta', ['İzin talebi gelince bayi yöneticisine ve şube yöneticisine zil ve telefon bildirimi gider; karar personele bildirilir.', 'Haftalık vardiya planı şube şube hazırlanır; çakışan izin ve vardiya uyarı verir.', 'Kalan izin günleri ve fazla mesai personel bazında izlenir.']),
 ('/platform/ozellikler/patron-ekrani', 'boss', 'İşletme', 'Patron ekranı ve günlük rapor e-postası',
  'Tahsilat, muayene, aşı, alacak, gider ve stok uyarıları tek ekranda; her akşam günün özeti şube şube e-postanıza gelir.',
  'Kliniğe uğramadan kliniği bilin', ['Bugün, bu hafta ve bu ay; tüm şubeler toplu ya da seçilen şube ayrı görünür.', 'Günlük rapor e-postasının saati ve açık-kapalı durumu sizin elinizde; önemli uyarılar her zaman iletilir.', 'Ciro ve kâr tüm raporlarla aynı hesap tanımına dayanır; rakamlar birbirini tutar.']),
 ('/platform/ozellikler/iys-onaylari', 'iys', 'İletişim', 'İYS onay yönetimi',
  'Hasta sahiplerinin SMS, arama ve e-posta izinleri İleti Yönetim Sistemi ile eşitlenir; izni olmayan kişiye ticari ileti gönderilmez.',
  'Yasal uyum kendiliğinden', ['Onay formu, KVKK metni ve imza ile alınan izinler İYS bildirimine hazır hâle gelir.', 'İYS’de geri çekilen izin VetZimo’ya da yansır; kampanya gönderiminde bu kişiler kendiliğinden atlanır.', 'Bilgilendirme mesajları (randevu, aşı hatırlatması) ticari iletiden ayrı tutulur.']),
 ('/platform/ozellikler/acik-api-webhook', 'api', 'Entegrasyon', 'Açık API ve webhook',
  'Randevu, hasta, satış ve stok verilerini kendi yazılımlarınıza salt okunur API ile aktarın; yeni kayıtlar webhook ile anında bildirilsin.',
  'Verileriniz sizin sisteminizle konuşsun', ['Her anahtar yalnız seçilen kapsamları okur; istek sınırı ve son kullanım tarihi tanımlanır.', 'Webhook iletileri imzalıdır; teslim edilemeyen ileti yeniden denenir ve kayıt defterinde görünür.', 'Anahtar oluşturma yalnız bayi yöneticisindedir; erişim kayıtları tarih ve IP ile izlenir.']),
 ('/platform/ozellikler/alacak-gider-vadeleri', 'dues', 'İşletme', 'Alacaklar ve gider vadeleri',
  'Senet, çek ve ileri tarihli ödemeleri satış formunda tanımlayın; tedarikçi faturaları ve giderlerin vadeleriyle birlikte tek yerden izleyin.',
  'Vadesi kaçan ödeme kalmaz', ['Taksitli senet planı tek adımda oluşur; tahsil edilen taksit kasaya ve müşteri bakiyesine işlenir.', 'Vadesi yaklaşan alacak ve giderler için 24 saat önce bildirim ve e-posta gönderilir.', 'Kedi-köpek ve büyükbaş satışlarında aynı şekilde çalışır; alacak yaşlandırma raporu hazırdır.']),
 ('/platform/ozellikler/ozel-alan-adi', 'domain', 'Web', 'Kendi alan adınızla web sitesi',
  'VetZimo ile hazırladığınız klinik web sitesini kendi alan adınızda yayınlayın; güvenli bağlantı ve yönlendirmeler hazır gelir.',
  'Kliniğiniz kendi adresinde', ['Alan adı talebi panelden gönderilir; yayına alındığında eski VetZimo adresi yeni adrese kalıcı olarak yönlenir.', 'Online randevu, iletişim formu, ilanlar ve ekip sayfası yeni adreste aynen çalışır.', 'Eski adres kalıcı olarak yönlendiği için arama motorlarındaki görünürlüğünüz korunur.']),
]

ART_NEW.update(ART_CV)
FEATURES_NEW[:0] = FEATURES_CV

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
  ('Yıl Özeti: sesli ve görselli klinik yıl hikâyesi', set()),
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
  ('Saha güzergahı, gerçek yol rotası ve Hekim Çağır', set()),
 ]),
 ('Altyapı', [
  ('Bulut tabanlı, kurulumsuz kullanım', {'p1', 'p2', 'p6'}),
  ('iOS, Android ve masaüstü uygulamaları', {'p1', 'p3'}),
  ('14 dilde arayüz', set()),
  ('Uygulama içi eğitim rehberi', {'p2', 'p3'}),
  ('Ücretsiz deneme veya demo sürümü', ALL),
 ]),
]

TEXT = {
 'eyebrow': 'KARŞILAŞTIRMA',
 'title': 'Neden bizi tercih etmelisiniz?',
 'lead': 'VetZimo’yu Türkiye’de satılan 10 veteriner hasta takip programıyla özellik özellik karşılaştırdık. İlk sütun VetZimo; diğer programlar en çok özelliği olandan en aza doğru sıralandı.',
 'score': 'Karşılaştırılan özellikler',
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


def system_total():
    # Sistemdeki toplam özellik sayısı tek kaynaktan gelir: paket karşılaştırmasındaki "61/61 özellik" ile aynı (Commerce::featureScore).
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    out = subprocess.run(['php', '-r', 'require "src/autoload.php"; echo \\VetNet\\Cpanel\\Commerce::featureScore([])["total"];'],
                         cwd=root, capture_output=True, text=True, check=True).stdout.strip()
    return int(out)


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
            f'<div class="vc-stats"><div><b>{system_total()}</b><span>{t["stat1"]} · {t["stat1l"]}</span></div><div><b>{only}</b><span>{t["stat2l"]}</span></div><div><b>{t["stat3"]}</b><span>{t["stat3l"]}</span></div></div>'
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
