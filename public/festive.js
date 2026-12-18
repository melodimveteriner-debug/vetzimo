// Klinik Nabzı özel gün ve hafta temaları.
// Arayüz dili hangi ülkenin/kültürün diliyse o takvimin özel günleri gösterilir; aynı anda yalnız TEK tema açılır
// (öncelik + en kısa dönem kuralı, çakışma olmaz). Hicri, Çin, Kore ve İran takvimleri tarayıcının Intl takvimleriyle
// her yıl kendiliğinden hesaplanır; Paskalya Gauss/Julian hesaplarıyla bulunur. Görseller özgün vektör çizimdir;
// /festive/manifest.json içinde bir tema için görsel tanımlanırsa (ör. {"tr-newyear":"tr-newyear.webp"}) o kullanılır.

const pad = n => String(n).padStart(2, '0');
const iso = (y, m, d) => { const t = new Date(Date.UTC(y, m - 1, d)); return `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`; };
const addDays = (s, n) => { const [y, m, d] = s.split('-').map(Number); return iso(y, m, d + n); };
const diffDays = (a, b) => Math.round((Date.parse(b + 'T00:00:00Z') - Date.parse(a + 'T00:00:00Z')) / 864e5);
const dow = s => new Date(s + 'T00:00:00Z').getUTCDay();
// Ayın n. haftanın günü (n<0: sondan)
function nthDow(y, m, wd, n) {
  if (n > 0) { const f = iso(y, m, 1); return addDays(f, (wd - dow(f) + 7) % 7 + (n - 1) * 7); }
  const l = iso(y, m + 1, 0); return addDays(l, -((dow(l) - wd + 7) % 7));
}
function easter(y) { // Batı (Gregoryen)
  const a = y % 19, b = Math.floor(y / 100), c = y % 100, d = Math.floor(b / 4), e = b % 4, f = Math.floor((b + 8) / 25),
    g = Math.floor((b - f + 1) / 3), h = (19 * a + b - d - g + 15) % 30, i = Math.floor(c / 4), k = c % 4,
    l = (32 + 2 * e + 2 * i - h - k) % 7, m = Math.floor((a + 11 * h + 22 * l) / 451), mo = Math.floor((h + l - 7 * m + 114) / 31);
  return iso(y, mo, ((h + l - 7 * m + 114) % 31) + 1);
}
function orthodoxEaster(y) { // Julian hesap + 13 gün (1900–2099)
  const a = y % 4, b = y % 7, c = y % 19, d = (19 * c + 15) % 30, e = (2 * a + 4 * b - d + 34) % 7,
    mo = Math.floor((d + e + 114) / 31), da = ((d + e + 114) % 31) + 1;
  return addDays(iso(y, mo, da), 13);
}
const calFmt = {};
function calParts(s, cal) {
  try {
    const f = calFmt[cal] || (calFmt[cal] = new Intl.DateTimeFormat('en-u-ca-' + cal, { year: 'numeric', month: 'numeric', day: 'numeric', timeZone: 'UTC' }));
    const o = {}; for (const p of f.formatToParts(new Date(s + 'T00:00:00Z'))) o[p.type] = p.value;
    const mm = String(o.month || ''); return { m: parseInt(mm, 10), d: parseInt(o.day, 10), leap: /\D/.test(mm), y: parseInt(o.year || o.relatedYear, 10) };
  } catch { return null; }
}
const calCache = {};
// Gregoryen y yılında, [from, from+span] aralığında takvim cal'da m/d olan ilk gün
function findCal(y, cal, m, d, from = '01-01', span = 366) {
  const k = [y, cal, m, d, from, span].join('|'); if (k in calCache) return calCache[k];
  let s = `${y}-${from}`, r = null;
  for (let i = 0; i <= span; i++) { const p = calParts(s, cal); if (!p) break; if (!p.leap && p.m === m && p.d === d) { r = s; break; } s = addDays(s, 1); }
  return calCache[k] = r;
}
// Bir yılda birden fazla kez düşebilen hicri günler (yaklaşık 33 yılda bir) için tüm eşleşmeler
function hijriAll(y, m, d) { const k = ['h', y, m, d].join('|'); if (k in calCache) return calCache[k]; const out = calCache[k] = []; let s = `${y - 1}-12-01`; for (let i = 0; i < 400; i++) { const p = calParts(s, 'islamic-umalqura'); if (!p) break; if (p.m === m && p.d === d) out.push(s); s = addDays(s, 1); } return out; }
const fixed = (m, d, len = 1, before = 0) => y => { const s = iso(y, m, d); return [addDays(s, -before), addDays(s, len - 1)]; };

// ===== Metin yardımcıları =====
const CLOSE = { tr: 'Küçült', en: 'Minimize', de: 'Minimieren', fr: 'Réduire', es: 'Minimizar', it: 'Riduci', pt: 'Minimizar', nl: 'Minimaliseren', ru: 'Свернуть', ja: '最小化', ko: '최소화', zh: '最小化', id: 'Perkecil', fa: 'کوچک کن' };
const OPEN = { tr: 'Temayı aç', en: 'Show theme', de: 'Thema anzeigen', fr: 'Afficher le thème', es: 'Mostrar tema', it: 'Mostra tema', pt: 'Mostrar tema', nl: 'Thema tonen', ru: 'Показать тему', ja: 'テーマを表示', ko: '테마 보기', zh: '显示主题', id: 'Tampilkan tema', fa: 'نمایش تم' };
const ordTR = n => `${n}.`;

// ===== Kurallar =====
// pri: büyük olan kazanır. Eşitlikte kısa dönem kazanır. kind: joy | solemn | calm
// art: sahne çizimi, fx: hareket katmanı. tag(ctx): küçük bilgi satırı (gün sayacı vb.)
const R = [];
const add = (langs, id, pri, when, o) => R.push({ langs, id, pri, when, ...o });

// --- Türkiye ---
add(['tr'], 'tr-newyear', 60, y => [iso(y, 12, 15), iso(y + 1, 1, 2)], {
  art: 'newyear', fx: 'snow', fx2: c => (c.md === '12-31' || c.md === '01-01') ? 'fireworks' : '',
  t: 'Mutlu Yıllar!', m: 'Yeni yılın kliniğinize sağlık, huzur ve bereket; tüm can dostlarına mutlu ve sağlıklı günler getirmesini dileriz.',
  tag: c => { const ny = c.md >= '12-15' ? c.y + 1 : c.y; const left = diffDays(c.today, `${ny}-01-01`); return left > 1 ? `${ny} yılına ${left} gün kaldı` : left === 1 ? `Yeni yıla son gün! ${ny} geliyor` : `Hoş geldin ${ny}!`; },
});
const eidTR = (id, m, d, days, o) => add(['tr'], id, 90, y => { const r = []; for (const s of hijriAll(y, m, d)) r.push([addDays(s, -1), addDays(s, days - 1)]); return r; }, o);
eidTR('tr-ramazan-bayrami', 10, 1, 3, {
  art: 'eidFitr', fx: 'stars', fx2: () => 'candy', t: 'Ramazan Bayramınız Mübarek Olsun',
  m: 'Tatlı, huzurlu ve sağlıklı bir bayram dileriz. Sevdiklerinizle ve can dostlarınızla nice güzel bayramlara.',
  tag: c => c.dayIdx === 0 ? 'Arife günü' : `Bayramın ${ordTR(c.dayIdx)} günü · Şeker Bayramı`,
});
eidTR('tr-kurban-bayrami', 12, 10, 4, {
  art: 'eidAdha', fx: 'stars', t: 'Kurban Bayramınız Mübarek Olsun',
  m: 'Bereketli, huzurlu ve sağlıklı bir bayram dileriz. Paylaşmanın ve dayanışmanın güzelliği evinize sağlık getirsin.',
  tag: c => c.dayIdx === 0 ? 'Arife günü' : `Bayramın ${ordTR(c.dayIdx)} günü`,
});
add(['tr'], 'tr-ramazan', 40, y => { const r = []; for (const s of hijriAll(y, 9, 1)) { const e = findCal(+s.slice(0, 4), 'islamic-umalqura', 10, 1, s.slice(5), 40); if (e) r.push([s, addDays(e, -2)]); } return r; }, {
  art: 'ramadan', fx: 'stars', kind: 'calm', t: 'Hayırlı Ramazanlar',
  m: 'Ramazan ayının kliniğinize ve tüm sevdiklerinize huzur, sağlık ve bereket getirmesini dileriz.',
  tag: c => `Ramazan'ın ${ordTR(c.dayIdx + 1)} günü`,
});
const trFlag = (id, m, d, pri, o) => add(['tr'], id, pri, fixed(m, d, o.len || 1, o.before || 0), o);
trFlag('tr-23-nisan', 4, 23, 80, { art: 'flagTR', variant: 'balloons', fx: 'confetti', t: '23 Nisan Ulusal Egemenlik ve Çocuk Bayramı Kutlu Olsun', m: 'Geleceğimiz çocuklarımızın ve onların can dostlarının bayramı kutlu olsun.', tag: c => `TBMM'nin açılışının ${c.y - 1920}. yıl dönümü` });
trFlag('tr-19-mayis', 5, 19, 80, { art: 'flagTR', fx: 'confetti', t: '19 Mayıs Atatürk\'ü Anma, Gençlik ve Spor Bayramı Kutlu Olsun', m: 'Gençliğimizin enerjisi, sağlığı ve umudu hep yanımızda olsun.', tag: c => `Samsun'a çıkışın ${c.y - 1919}. yıl dönümü` });
trFlag('tr-30-agustos', 8, 30, 80, { art: 'flagTR', fx: 'confetti', t: '30 Ağustos Zafer Bayramımız Kutlu Olsun', m: 'Bağımsızlığımızı borçlu olduğumuz tüm kahramanlarımızı saygı ve minnetle anıyoruz.', tag: c => `Büyük Zafer'in ${c.y - 1922}. yıl dönümü` });
trFlag('tr-29-ekim', 10, 29, 85, { before: 1, art: 'flagTR', variant: 'double', fx: 'fireworks', fx2: () => 'confetti', t: '29 Ekim Cumhuriyet Bayramımız Kutlu Olsun', m: 'Cumhuriyetimizin yeni yaşında kliniğinize sağlık ve başarı dileriz. Nice yıllara!', tag: c => `Cumhuriyetimizin ${c.y - 1923}. yılı` });
trFlag('tr-10-kasim', 11, 10, 95, { art: 'flagTR', variant: 'halfmast', kind: 'solemn', t: 'Saygı, Sevgi ve Özlemle Anıyoruz', m: 'Cumhuriyetimizin kurucusu Gazi Mustafa Kemal Atatürk\'ü ebediyete intikalinin yıl dönümünde rahmet ve minnetle anıyoruz.', tag: c => `10 Kasım · ${c.y - 1938}. yıl dönümü · 09.05` });
trFlag('tr-15-temmuz', 7, 15, 95, { art: 'flagTR', variant: 'carnation', kind: 'solemn', t: '15 Temmuz Demokrasi ve Millî Birlik Günü', m: 'Demokrasimiz için canlarını feda eden şehitlerimizi rahmetle, gazilerimizi minnetle anıyoruz.', tag: () => 'Şehitlerimizi rahmetle anıyoruz' });
trFlag('tr-18-mart', 3, 18, 95, { art: 'flagTR', variant: 'carnation', kind: 'solemn', t: '18 Mart Çanakkale Zaferi ve Şehitleri Anma Günü', m: 'Çanakkale Zaferi\'nin yıl dönümünde aziz şehitlerimizi rahmet ve minnetle anıyoruz.', tag: c => `Zaferin ${c.y - 1915}. yıl dönümü` });
add(['tr'], 'tr-sevgililer', 45, fixed(2, 14), { art: 'love', fx: 'hearts', t: 'Sevgililer Gününüz Kutlu Olsun', m: 'Sevginin en saf hâlini bize her gün can dostları hatırlatıyor. Tüm sevdiklerinizle mutlu bir gün dileriz.' });
add(['tr'], 'tr-8-mart', 50, fixed(3, 8), { art: 'flowers', variant: 'tulip', fx: 'petals', t: '8 Mart Dünya Kadınlar Günü Kutlu Olsun', m: 'Emeğiyle, şefkatiyle ve bilgisiyle kliniğimize değer katan tüm kadınların günü kutlu olsun.' });
add(['tr'], 'tr-tip-bayrami', 50, fixed(3, 14), { art: 'health', fx: 'stars', t: '14 Mart Tıp Bayramı Kutlu Olsun', m: 'İnsan ve hayvan sağlığına emek veren tüm sağlık çalışanlarının bayramı kutlu olsun.' });
add(['tr'], 'tr-anneler', 55, y => { const s = nthDow(y, 5, 0, 2); return [s, s]; }, { art: 'flowers', variant: 'heart', fx: 'petals', t: 'Anneler Gününüz Kutlu Olsun', m: 'İki ayaklı, dört ayaklı tüm yavrularına sevgiyle bakan annelerin günü kutlu olsun.' });
add(['tr'], 'tr-babalar', 55, y => { const s = nthDow(y, 6, 0, 3); return [s, s]; }, { art: 'father', fx: 'stars', t: 'Babalar Gününüz Kutlu Olsun', m: 'Sevgisiyle, sabrıyla ve emeğiyle yanımızda olan tüm babaların günü kutlu olsun.' });
add(['tr'], 'tr-ogretmenler', 50, fixed(11, 24), { art: 'teacher', fx: 'stars', t: '24 Kasım Öğretmenler Günü Kutlu Olsun', m: 'Bize bilgiyi, sevgiyi ve hayvanlara şefkati öğreten tüm öğretmenlerimizin günü kutlu olsun.' });

// --- Ortak veteriner günleri (tüm diller) ---
const ALL = ['tr', 'en', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'ru', 'ja', 'ko', 'zh', 'id', 'fa'];
const VET = {
  animal: {
    tr: ['4 Ekim Dünya Hayvanları Koruma Günü', 'Can dostlarımıza her gün özen gösteren tüm ekibimize teşekkürler. Her canlı korunmayı hak eder.'],
    en: ['World Animal Day', 'Thank you to the whole team caring for animals every single day. Every life deserves protection.'],
    de: ['Welttierschutztag', 'Danke an das ganze Team, das sich jeden Tag um unsere Tiere kümmert. Jedes Leben verdient Schutz.'],
    fr: ['Journée mondiale des animaux', 'Merci à toute l’équipe qui prend soin des animaux chaque jour. Chaque vie mérite d’être protégée.'],
    es: ['Día Mundial de los Animales', 'Gracias a todo el equipo que cuida de los animales cada día. Toda vida merece protección.'],
    it: ['Giornata mondiale degli animali', 'Grazie a tutto il team che si prende cura degli animali ogni giorno. Ogni vita merita protezione.'],
    pt: ['Dia Mundial dos Animais', 'Obrigado a toda a equipa que cuida dos animais todos os dias. Cada vida merece proteção.'],
    nl: ['Werelddierendag', 'Dank aan het hele team dat elke dag voor dieren zorgt. Elk leven verdient bescherming.'],
    ru: ['Всемирный день защиты животных', 'Спасибо всей команде, которая каждый день заботится о животных. Каждая жизнь заслуживает защиты.'],
    ja: ['世界動物の日', '毎日動物たちに寄り添うチームの皆さんに感謝します。すべての命は守られるべきものです。'],
    ko: ['세계 동물의 날', '매일 동물을 돌보는 모든 팀원께 감사드립니다. 모든 생명은 보호받아야 합니다.'],
    zh: ['世界动物日', '感谢每天悉心照护动物的整个团队。每一个生命都值得守护。'],
    id: ['Hari Hewan Sedunia', 'Terima kasih kepada seluruh tim yang merawat hewan setiap hari. Setiap kehidupan layak dilindungi.'],
    fa: ['روز جهانی حیوانات', 'سپاس از همه همکارانی که هر روز از حیوانات مراقبت می‌کنند. هر جانی سزاوار محافظت است.'],
  },
  cat: {
    tr: ['Dünya Kedi Günü', 'Kliniğimizin mırıltılı dostlarının günü kutlu olsun! Düzenli kontroller, uzun ve mutlu bir ömür demek.'],
    en: ['International Cat Day', 'Happy Cat Day to all our purring patients! Regular check-ups mean long, happy lives.'],
    de: ['Weltkatzentag', 'Alles Gute zum Weltkatzentag an alle schnurrenden Patienten! Regelmäßige Checks für ein langes, glückliches Leben.'],
    fr: ['Journée internationale du chat', 'Bonne fête à tous nos patients ronronneurs ! Des bilans réguliers pour une longue vie heureuse.'],
    es: ['Día Internacional del Gato', '¡Feliz día a todos nuestros pacientes ronroneadores! Las revisiones regulares dan vidas largas y felices.'],
    it: ['Giornata internazionale del gatto', 'Buona festa a tutti i nostri pazienti che fanno le fusa! Controlli regolari per una vita lunga e felice.'],
    pt: ['Dia Internacional do Gato', 'Feliz dia a todos os nossos pacientes ronronantes! Consultas regulares significam vidas longas e felizes.'],
    nl: ['Internationale Kattendag', 'Fijne Kattendag aan al onze spinnende patiënten! Regelmatige controles zorgen voor een lang, gelukkig leven.'],
    ru: ['Международный день кошек', 'С праздником всех наших мурлыкающих пациентов! Регулярные осмотры — залог долгой и счастливой жизни.'],
    ja: ['世界猫の日', 'ゴロゴロ言う患者さんたち、おめでとう！定期健診が長く幸せな暮らしにつながります。'],
    ko: ['세계 고양이의 날', '골골송을 부르는 모든 환자들을 축하합니다! 정기 검진이 길고 행복한 삶을 만듭니다.'],
    zh: ['国际猫咪日', '祝所有呼噜呼噜的小患者节日快乐！定期体检，健康长寿。'],
    id: ['Hari Kucing Internasional', 'Selamat untuk semua pasien kucing kami! Pemeriksaan rutin berarti hidup yang panjang dan bahagia.'],
    fa: ['روز جهانی گربه', 'روز همه بیماران خرخرکن ما مبارک! معاینه منظم یعنی زندگی طولانی و شاد.'],
  },
  dog: {
    tr: ['Dünya Köpek Günü', 'Sadık dostlarımızın günü kutlu olsun! Aşıları, parazit uygulamaları ve yıllık kontrolleri unutmayalım.'],
    en: ['International Dog Day', 'Happy Dog Day to our loyal friends! Keep vaccines, parasite care and annual check-ups up to date.'],
    de: ['Welthundetag', 'Alles Gute an unsere treuen Freunde! Impfungen, Parasitenschutz und Jahrescheck nicht vergessen.'],
    fr: ['Journée internationale du chien', 'Bonne fête à nos fidèles amis ! Pensez aux vaccins, aux antiparasitaires et au bilan annuel.'],
    es: ['Día Internacional del Perro', '¡Feliz día a nuestros fieles amigos! Mantén al día vacunas, antiparasitarios y revisión anual.'],
    it: ['Giornata internazionale del cane', 'Buona festa ai nostri amici fedeli! Vaccini, antiparassitari e controllo annuale sempre in regola.'],
    pt: ['Dia Internacional do Cão', 'Feliz dia aos nossos amigos leais! Vacinas, desparasitação e consulta anual em dia.'],
    nl: ['Internationale Hondendag', 'Fijne dag aan onze trouwe vrienden! Houd vaccinaties, ontworming en jaarlijkse controle bij.'],
    ru: ['Международный день собак', 'С праздником наших верных друзей! Не забывайте о прививках, обработке от паразитов и ежегодном осмотре.'],
    ja: ['国際犬の日', '忠実な友だちにおめでとう！ワクチン、寄生虫予防、年1回の健診を忘れずに。'],
    ko: ['세계 개의 날', '충직한 친구들을 축하합니다! 예방접종, 기생충 예방, 연례 검진을 챙기세요.'],
    zh: ['国际狗狗日', '祝忠诚的狗狗朋友们节日快乐！记得按时疫苗、驱虫和年度体检。'],
    id: ['Hari Anjing Internasional', 'Selamat untuk sahabat setia kami! Jaga vaksin, obat cacing, dan pemeriksaan tahunan.'],
    fa: ['روز جهانی سگ', 'روز دوستان وفادار ما مبارک! واکسن، ضدانگل و معاینه سالانه را فراموش نکنید.'],
  },
  rabies: {
    tr: ['28 Eylül Dünya Kuduz Günü', 'Kuduz aşıyla önlenebilir. Can dostlarınızın aşılarının güncel olduğundan emin olun.'],
    en: ['World Rabies Day', 'Rabies is preventable by vaccination. Make sure every pet’s vaccine is up to date.'],
    de: ['Welttollwuttag', 'Tollwut ist durch Impfung vermeidbar. Achten Sie auf aktuelle Impfungen aller Tiere.'],
    fr: ['Journée mondiale contre la rage', 'La rage se prévient par la vaccination. Vérifiez que chaque animal est à jour.'],
    es: ['Día Mundial contra la Rabia', 'La rabia se previene con la vacuna. Asegúrate de que cada mascota esté al día.'],
    it: ['Giornata mondiale contro la rabbia', 'La rabbia si previene con il vaccino. Verifica che ogni animale sia in regola.'],
    pt: ['Dia Mundial contra a Raiva', 'A raiva previne-se com vacinação. Confirme que cada animal tem a vacina em dia.'],
    nl: ['Wereld Rabiësdag', 'Hondsdolheid is te voorkomen met vaccinatie. Zorg dat elk dier zijn vaccin op tijd krijgt.'],
    ru: ['Всемирный день борьбы с бешенством', 'Бешенство предотвращается вакцинацией. Проверьте, что прививки всех питомцев актуальны.'],
    ja: ['世界狂犬病デー', '狂犬病はワクチンで防げます。すべての子の予防接種が最新か確認しましょう。'],
    ko: ['세계 광견병의 날', '광견병은 예방접종으로 막을 수 있습니다. 모든 반려동물의 접종을 확인하세요.'],
    zh: ['世界狂犬病日', '狂犬病可以通过疫苗预防。请确认每只宠物的疫苗都已按时接种。'],
    id: ['Hari Rabies Sedunia', 'Rabies dapat dicegah dengan vaksinasi. Pastikan vaksin setiap hewan selalu terbaru.'],
    fa: ['روز جهانی هاری', 'هاری با واکسن قابل پیشگیری است. مطمئن شوید واکسن همه حیوانات به‌روز است.'],
  },
  vet: {
    tr: ['Dünya Veteriner Hekimliği Günü', 'Hayvan sağlığı, insan sağlığı ve gıda güvenliği için çalışan tüm veteriner hekimlerimizin günü kutlu olsun.'],
    en: ['World Veterinary Day', 'Happy World Veterinary Day to everyone protecting animal health, public health and food safety.'],
    de: ['Welttierärztetag', 'Alles Gute allen, die sich für Tiergesundheit, öffentliche Gesundheit und Lebensmittelsicherheit einsetzen.'],
    fr: ['Journée mondiale vétérinaire', 'Bonne fête à tous ceux qui protègent la santé animale, la santé publique et la sécurité alimentaire.'],
    es: ['Día Mundial de la Veterinaria', 'Feliz día a quienes protegen la salud animal, la salud pública y la seguridad alimentaria.'],
    it: ['Giornata mondiale della veterinaria', 'Buona festa a chi protegge la salute animale, la salute pubblica e la sicurezza alimentare.'],
    pt: ['Dia Mundial da Veterinária', 'Feliz dia a quem protege a saúde animal, a saúde pública e a segurança alimentar.'],
    nl: ['Wereld Veterinaire Dag', 'Fijne dag aan iedereen die zich inzet voor diergezondheid, volksgezondheid en voedselveiligheid.'],
    ru: ['Всемирный день ветеринарии', 'С праздником всех, кто защищает здоровье животных, людей и безопасность пищи.'],
    ja: ['世界獣医の日', '動物の健康、公衆衛生、食の安全を守るすべての皆さんに感謝を。'],
    ko: ['세계 수의사의 날', '동물 건강, 공중 보건, 식품 안전을 지키는 모든 분들을 축하합니다.'],
    zh: ['世界兽医日', '向所有守护动物健康、公共卫生和食品安全的兽医致敬。'],
    id: ['Hari Veteriner Sedunia', 'Selamat untuk semua yang menjaga kesehatan hewan, kesehatan masyarakat, dan keamanan pangan.'],
    fa: ['روز جهانی دامپزشکی', 'روز همه پاسداران سلامت دام، سلامت عمومی و ایمنی غذا مبارک.'],
  },
};
const vetDay = (key, when, art, fx) => add(ALL, 'vet-' + key, 50, when, { art, fx, text: VET[key] });
vetDay('animal', fixed(10, 4), 'pets', 'paws');
vetDay('cat', fixed(8, 8), 'cat', 'paws');
vetDay('dog', fixed(8, 26), 'dog', 'paws');
vetDay('rabies', fixed(9, 28), 'shield', 'stars');
vetDay('vet', y => { const s = nthDow(y, 4, 6, -1); return [s, s]; }, 'health', 'stars');

// --- Hristiyan takvimli diller: Noel ve yılbaşı ---
const XMAS = {
  en: ['Merry Christmas', 'Warm wishes to your team, your clients and every furry patient this festive season.', 'Happy New Year!', 'May the new year bring health, calm and good days to your clinic and every patient.'],
  fr: ['Joyeux Noël', 'Nos meilleurs vœux à votre équipe, vos clients et tous vos patients à poils et à plumes.', 'Bonne année !', 'Que la nouvelle année apporte santé, sérénité et belles journées à votre clinique.'],
  es: ['¡Feliz Navidad!', 'Nuestros mejores deseos para tu equipo, tus clientes y todos los peludos pacientes.', '¡Feliz Año Nuevo!', 'Que el nuevo año traiga salud, calma y buenos días a tu clínica y a cada paciente.'],
  it: ['Buon Natale', 'Auguri sinceri al tuo team, ai clienti e a tutti i pazienti a quattro zampe.', 'Buon anno!', 'Che il nuovo anno porti salute, serenità e giorni sereni alla tua clinica.'],
  pt: ['Feliz Natal', 'Votos calorosos para a sua equipa, os seus clientes e todos os pacientes de quatro patas.', 'Feliz Ano Novo!', 'Que o novo ano traga saúde, calma e bons dias à sua clínica e a cada paciente.'],
  nl: ['Vrolijk kerstfeest', 'Hartelijke groeten aan je team, je klanten en alle harige patiënten in deze feestperiode.', 'Gelukkig nieuwjaar!', 'Moge het nieuwe jaar gezondheid, rust en mooie dagen brengen voor je praktijk.'],
  de: ['Frohe Weihnachten', 'Herzliche Grüße an Ihr Team, Ihre Kunden und alle tierischen Patienten.', 'Frohes neues Jahr!', 'Möge das neue Jahr Ihrer Praxis Gesundheit, Ruhe und gute Tage bringen.'],
  id: ['Selamat Hari Natal', 'Salam hangat untuk tim, klien, dan semua pasien berbulu Anda di musim perayaan ini.', 'Selamat Tahun Baru!', 'Semoga tahun baru membawa kesehatan, ketenangan, dan hari-hari baik bagi klinik Anda.'],
};
for (const [lang, [t1, m1, t2, m2]] of Object.entries(XMAS)) {
  const xFrom = lang === 'de' ? 24 : 15;
  if (lang === 'id') add([lang], lang + '-xmas', 60, fixed(12, 24, 3), { art: 'newyear', fx: 'snow', t: t1, m: m1 });
  else add([lang], lang + '-xmas', 60, y => [iso(y, 12, xFrom), iso(y, 12, 26)], { art: 'newyear', fx: 'snow', t: t1, m: m1 });
  add([lang], lang + '-newyear', 60, y => [iso(y, 12, lang === 'id' ? 30 : 27), iso(y + 1, 1, lang === 'es' || lang === 'it' ? 4 : 2)], {
    art: 'newyear', fx: 'snow', fx2: c => (c.md === '12-31' || c.md === '01-01') ? 'fireworks' : '', t: t2, m: m2, tag: c => String(c.md >= '12-27' ? c.y + 1 : c.y),
  });
}
add(['de'], 'de-advent', 55, y => { const x = iso(y, 12, 25), first = addDays(x, -((dow(x) || 7)) - 21); return [first, iso(y, 12, 23)]; }, {
  art: 'advent', fx: 'snow', t: 'Schöne Adventszeit', m: 'Eine besinnliche Adventszeit für Ihr Team und alle tierischen Patienten.',
  tag: c => { const x = `${c.y}-12-25`, first = addDays(x, -((dow(x) || 7)) - 21); const n = Math.min(4, Math.floor(diffDays(first, c.today) / 7) + 1); return `${n}. Advent`; },
  candles: c => { const x = `${c.y}-12-25`, first = addDays(x, -((dow(x) || 7)) - 21); return Math.min(4, Math.floor(diffDays(first, c.today) / 7) + 1); },
});
add(['es'], 'es-reyes', 70, fixed(1, 6, 1, 1), { art: 'kings', fx: 'stars', t: '¡Feliz Día de Reyes!', m: 'Que los Reyes Magos traigan salud y alegría a tu clínica y a todos tus pacientes.' });
add(['it'], 'it-befana', 70, fixed(1, 6), { art: 'befana', fx: 'stars', t: 'Buona Epifania!', m: 'Che la Befana porti dolcezza e salute a tutto il team e ai pazienti.' });
add(['ru'], 'ru-newyear', 60, y => [iso(y, 12, 20), iso(y + 1, 1, 6)], {
  art: 'newyear', fx: 'snow', fx2: c => (c.md === '12-31' || c.md === '01-01') ? 'fireworks' : '', t: 'С Новым годом!',
  m: 'Пусть новый год принесёт вашей клинике здоровье, спокойствие и добрые дни, а всем пациентам — заботу и тепло.', tag: c => String(c.md >= '12-20' ? c.y + 1 : c.y),
});
add(['ru'], 'ru-rozhdestvo', 70, fixed(1, 7), { art: 'newyear', fx: 'snow', t: 'С Рождеством Христовым!', m: 'Светлого Рождества вашей команде, клиентам и всем хвостатым пациентам.' });

// --- Paskalya ---
const EAST = { en: 'Happy Easter', de: 'Frohe Ostern', fr: 'Joyeuses Pâques', es: '¡Felices Pascuas!', it: 'Buona Pasqua', pt: 'Feliz Páscoa', nl: 'Vrolijk Pasen' };
const EASTM = {
  en: 'Wishing your team and patients a bright and peaceful Easter.', de: 'Ein fröhliches Osterfest für Ihr Team und alle Patienten.',
  fr: 'De joyeuses fêtes de Pâques à toute l’équipe et à vos patients.', es: 'Felices Pascuas a todo el equipo y a tus pacientes.',
  it: 'Una Pasqua serena a tutto il team e ai pazienti.', pt: 'Uma Páscoa feliz e tranquila para a equipa e os pacientes.', nl: 'Fijne Paasdagen voor je team en alle patiënten.',
};
for (const l of Object.keys(EAST)) add([l], l + '-easter', 65, y => { const e = easter(y); return [addDays(e, -2), addDays(e, 1)]; }, { art: 'easter', fx: 'petals', t: EAST[l], m: EASTM[l] });
add(['ru'], 'ru-paskha', 65, y => { const e = orthodoxEaster(y); return [addDays(e, -1), addDays(e, 1)]; }, { art: 'easter', fx: 'petals', t: 'Светлой Пасхи!', m: 'Мира, добра и здоровья вашей команде и всем пациентам.' });
add(['ru'], 'ru-maslenitsa', 50, y => { const e = orthodoxEaster(y); return [addDays(e, -55), addDays(e, -49)]; }, { art: 'maslenitsa', fx: 'snow', t: 'Широкой Масленицы!', m: 'Тёплых блинов, весеннего солнца и здоровья всей команде и пациентам.' });
add(['ru'], 'ru-8-marta', 55, fixed(3, 8), { art: 'flowers', variant: 'tulip', fx: 'petals', t: 'С 8 Марта!', m: 'С праздником всех женщин, которые заботятся о животных с любовью и профессионализмом.' });
add(['pt'], 'pt-carnaval', 50, y => { const e = easter(y); return [addDays(e, -49), addDays(e, -46)]; }, { art: 'carnival', fx: 'confetti', t: 'Bom Carnaval!', m: 'Alegria, cor e saúde para toda a equipa e os pacientes.' });
const VAL = { en: 'Happy Valentine’s Day', de: 'Alles Liebe zum Valentinstag', fr: 'Joyeuse Saint-Valentin', es: '¡Feliz San Valentín!', it: 'Buon San Valentino', nl: 'Fijne Valentijnsdag' };
for (const l of Object.keys(VAL)) add([l], l + '-valentine', 45, fixed(2, 14), { art: 'love', fx: 'hearts', t: VAL[l], m: { en: 'Pets remind us every day what unconditional love looks like.', de: 'Tiere zeigen uns jeden Tag, was bedingungslose Liebe ist.', fr: 'Nos animaux nous rappellent chaque jour ce qu’est l’amour inconditionnel.', es: 'Las mascotas nos recuerdan cada día qué es el amor incondicional.', it: 'Gli animali ci ricordano ogni giorno cos’è l’amore incondizionato.', nl: 'Dieren laten ons elke dag zien wat onvoorwaardelijke liefde is.' }[l] });
add(['en'], 'en-halloween', 50, fixed(10, 31, 1, 1), { art: 'halloween', fx: 'stars', t: 'Happy Halloween', m: 'Keep treats pet-safe: chocolate, xylitol and raisins are toxic to dogs and cats.' });
add(['de'], 'de-einheit', 80, fixed(10, 3), { art: 'flagStripes', flag: ['h', '#000', '#dd0000', '#ffce00'], fx: 'confetti', t: 'Tag der Deutschen Einheit', m: 'Einen schönen Feiertag für Ihr Team und alle Patienten.' });
add(['fr'], 'fr-14-juillet', 80, fixed(7, 14), { art: 'flagStripes', flag: ['v', '#002654', '#ffffff', '#ed2939'], fx: 'fireworks', t: 'Bonne fête nationale !', m: 'Un joyeux 14 juillet à toute l’équipe et à vos patients.' });
add(['it'], 'it-repubblica', 80, fixed(6, 2), { art: 'flagStripes', flag: ['v', '#009246', '#ffffff', '#ce2b37'], fx: 'confetti', t: 'Festa della Repubblica', m: 'Buona Festa della Repubblica a tutto il team e ai pazienti.' });
add(['nl'], 'nl-koningsdag', 80, y => { let s = iso(y, 4, 27); if (dow(s) === 0) s = iso(y, 4, 26); return [s, s]; }, { art: 'flagStripes', flag: ['h', '#ae1c28', '#ffffff', '#21468b'], variant: 'orange', fx: 'confetti', t: 'Fijne Koningsdag!', m: 'Een oranje feestdag voor het hele team en alle patiënten.' });

// --- Doğu Asya ---
const lunar = (cal, m, d, before, after, from, span) => y => { const s = findCal(y, cal, m, d, from, span); return s ? [addDays(s, -before), addDays(s, after)] : null; };
const ZH_STEM = '甲乙丙丁戊己庚辛壬癸', ZH_BR = '子丑寅卯辰巳午未申酉戌亥', ZH_AN = '鼠牛虎兔龙蛇马羊猴鸡狗猪';
add(['zh'], 'zh-chunjie', 90, lunar('chinese', 1, 1, 1, 7, '01-15', 45), { art: 'lunarNY', fx: 'fireworks', fx2: () => 'confetti', t: '春节快乐 · 恭喜发财', m: '新春佳节，祝诊所团队和所有毛孩子平安健康、万事如意。', tag: c => { const y = c.dayIdx === 0 ? c.y : c.y; return `${ZH_STEM[(y - 4) % 10]}${ZH_BR[(y - 4) % 12]}${ZH_AN[(y - 4) % 12]}年`; } });
add(['zh'], 'zh-yuanxiao', 80, lunar('chinese', 1, 15, 0, 0, '02-01', 45), { art: 'lunarNY', fx: 'stars', t: '元宵节快乐', m: '花好月圆，祝团队和毛孩子们团团圆圆、健康平安。' });
add(['zh'], 'zh-duanwu', 80, lunar('chinese', 5, 5, 0, 0, '05-20', 40), { art: 'dragonBoat', fx: 'stars', t: '端午安康', m: '粽叶飘香，祝诊所团队和所有毛孩子端午安康。' });
add(['zh'], 'zh-zhongqiu', 85, lunar('chinese', 8, 15, 1, 0, '09-01', 45), { art: 'moon', variant: 'mooncake', fx: 'stars', t: '中秋节快乐', m: '月圆人团圆，祝团队与毛孩子们阖家安康、幸福美满。' });
add(['zh'], 'zh-guoqing', 75, fixed(10, 1, 7), { art: 'lantern', fx: 'fireworks', t: '国庆节快乐', m: '祝诊所团队假期愉快，毛孩子们健康平安。' });
add(['zh'], 'zh-yuandan', 70, fixed(1, 1, 1, 1), { art: 'newyear', fx: 'snow', fx2: () => 'fireworks', t: '元旦快乐', m: '新年新气象，祝诊所生意兴隆，毛孩子们健康快乐。' });
add(['ko'], 'ko-seollal', 90, lunar('dangi', 1, 1, 1, 1, '01-15', 45), { art: 'seollal', fx: 'stars', t: '새해 복 많이 받으세요', m: '설날을 맞아 병원 식구들과 모든 반려동물이 건강하고 행복하시길 바랍니다.' });
add(['ko'], 'ko-chuseok', 90, lunar('dangi', 8, 15, 1, 1, '09-01', 45), { art: 'moon', variant: 'songpyeon', fx: 'stars', t: '풍성한 한가위 보내세요', m: '보름달처럼 넉넉하고 따뜻한 추석 되시길 바랍니다. 반려동물과 함께 건강한 명절 보내세요.' });
add(['ko'], 'ko-xmas', 60, fixed(12, 24, 2), { art: 'newyear', fx: 'snow', t: '메리 크리스마스', m: '병원 식구들과 보호자, 모든 반려동물에게 따뜻한 성탄을 전합니다.' });
add(['ko'], 'ko-sinjeong', 60, y => [iso(y, 12, 30), iso(y + 1, 1, 1)], { art: 'newyear', fx: 'snow', fx2: () => 'fireworks', t: '새해 복 많이 받으세요', m: '새해에도 병원과 모든 반려동물에게 건강과 행복이 가득하길 바랍니다.' });
add(['ko'], 'ko-eorini', 70, fixed(5, 5), { art: 'balloons', fx: 'confetti', t: '어린이날을 축하합니다', m: '아이들과 반려동물의 웃음이 가득한 하루 되세요.' });
add(['ja'], 'ja-xmas', 55, fixed(12, 23, 3), { art: 'newyear', fx: 'snow', t: 'メリークリスマス', m: 'スタッフの皆さん、飼い主さん、すべての動物たちに温かいクリスマスを。' });
add(['ja'], 'ja-nenmatsu', 60, fixed(12, 26, 6), { art: 'shogatsu', fx: 'snow', t: '良いお年をお迎えください', m: '今年も一年ありがとうございました。来年も動物たちの健康を一緒に守りましょう。' });
add(['ja'], 'ja-shogatsu', 70, fixed(1, 1, 3), { art: 'shogatsu', fx: 'stars', t: 'あけましておめでとうございます', m: '本年もよろしくお願いいたします。皆さまと動物たちにとって健やかな一年になりますように。', tag: c => `${c.y}年` });
add(['ja'], 'ja-sakura', 30, fixed(3, 25, 14), { art: 'sakura', fx: 'petals', t: 'お花見シーズン', m: '桜の季節です。お散歩の時は、花粉やマダニにもご注意ください。' });
add(['ja'], 'ja-kodomo', 70, fixed(5, 5, 1, 1), { art: 'koinobori', fx: 'stars', t: 'こどもの日', m: '子どもたちと動物たちの健やかな成長を願って。' });
add(['ja'], 'ja-tanabata', 60, fixed(7, 7), { art: 'tanabata', fx: 'stars', t: '七夕', m: '短冊に願いを込めて。動物たちがいつまでも元気でいられますように。' });
add(['ja'], 'ja-obon', 55, fixed(8, 13, 4), { art: 'lantern', variant: 'chochin', fx: 'stars', t: 'お盆', m: 'ご先祖さまと、大切な家族だった動物たちを想うひとときを。暑さ対策もお忘れなく。' });

// --- Endonezya ---
const eidID = (id, m, d, days, o) => add(['id'], id, 90, y => hijriAll(y, m, d).map(s => [addDays(s, -1), addDays(s, days - 1)]), o);
eidID('id-idulfitri', 10, 1, 3, { art: 'eidFitr', variant: 'ketupat', fx: 'stars', t: 'Selamat Hari Raya Idul Fitri', m: 'Mohon maaf lahir dan batin. Semoga hari kemenangan membawa kebahagiaan dan kesehatan bagi tim dan semua hewan kesayangan.' });
eidID('id-iduladha', 12, 10, 2, { art: 'eidAdha', fx: 'stars', t: 'Selamat Hari Raya Idul Adha', m: 'Semoga semangat berbagi membawa berkah dan kesehatan bagi klinik dan keluarga Anda.' });
add(['id'], 'id-ramadhan', 40, y => { const r = []; for (const s of hijriAll(y, 9, 1)) { const e = findCal(+s.slice(0, 4), 'islamic-umalqura', 10, 1, s.slice(5), 40); if (e) r.push([s, addDays(e, -2)]); } return r; }, { art: 'ramadan', fx: 'stars', kind: 'calm', t: 'Marhaban ya Ramadhan', m: 'Selamat menunaikan ibadah puasa. Semoga Ramadhan membawa ketenangan dan berkah.' });
add(['id'], 'id-kemerdekaan', 85, fixed(8, 17), { art: 'flagStripes', flag: ['h', '#ce1126', '#ffffff'], fx: 'confetti', t: 'Dirgahayu Republik Indonesia', m: 'Merdeka! Selamat Hari Kemerdekaan untuk seluruh tim dan keluarga.', tag: c => `ke-${c.y - 1945}` });
add(['id'], 'id-imlek', 70, lunar('chinese', 1, 1, 0, 1, '01-15', 45), { art: 'lunarNY', fx: 'confetti', t: 'Selamat Tahun Baru Imlek', m: 'Gong Xi Fa Cai! Semoga tahun baru membawa kesehatan dan keberuntungan.' });

// --- İran (Farsça) ---
add(['fa'], 'fa-nowruz', 90, y => { const s = findCal(y, 'persian', 1, 1, '03-18', 6); return s ? [addDays(s, -1), addDays(s, 11)] : null; }, { art: 'nowruz', fx: 'petals', t: 'نوروز مبارک', m: 'سال نو بر شما، همکاران و همه حیوانات عزیز مبارک باد؛ سالی سرشار از سلامتی و شادی.', tag: c => { const p = calParts(c.today, 'persian'); return p ? `سال ${p.y}` : ''; } });
add(['fa'], 'fa-sizdah', 90, y => { const s = findCal(y, 'persian', 1, 13, '03-30', 6); return s ? [s, s] : null; }, { art: 'nowruz', fx: 'petals', t: 'سیزده‌بدر', m: 'روزی خوش در دامان طبیعت؛ مراقب حیوانات همراه خود در گردش باشید.' });
add(['fa'], 'fa-yalda', 70, y => { const s = findCal(y, 'persian', 9, 30, '12-18', 6); return s ? [addDays(s, -1), s] : null; }, { art: 'yalda', fx: 'stars', t: 'شب یلدا مبارک', m: 'بلندترین شب سال را در کنار عزیزان و حیوانات دوست‌داشتنی‌تان به شادی بگذرانید.' });
const eidFA = (id, m, d, days, o) => add(['fa'], id, 85, y => hijriAll(y, m, d).map(s => [s, addDays(s, days - 1)]), o);
eidFA('fa-fitr', 10, 1, 2, { art: 'eidFitr', fx: 'stars', t: 'عید سعید فطر مبارک', m: 'عید فطر بر شما و همه همکاران مبارک؛ روزهایی سرشار از آرامش و سلامتی.' });
eidFA('fa-qurban', 12, 10, 1, { art: 'eidAdha', fx: 'stars', t: 'عید سعید قربان مبارک', m: 'عید قربان بر شما مبارک؛ سرشار از برکت و مهربانی.' });
add(['fa'], 'fa-ramazan', 40, y => { const r = []; for (const s of hijriAll(y, 9, 1)) { const e = findCal(+s.slice(0, 4), 'islamic-umalqura', 10, 1, s.slice(5), 40); if (e) r.push([s, addDays(e, -1)]); } return r; }, { art: 'ramadan', fx: 'stars', kind: 'calm', t: 'حلول ماه مبارک رمضان', m: 'ماه رمضان بر شما و همکاران مبارک باد.' });

// ===== Seçim =====
export function langOf() {
  const l = (document.documentElement.lang || 'tr').toLowerCase().slice(0, 2);
  return ALL.includes(l) ? l : 'en';
}
function windowsOf(rule, y) { let w; try { w = rule.when(y); } catch { return []; } if (!w) return []; return Array.isArray(w[0]) ? w : [w]; }
// Bugün için tek tema döndürür (yoksa null). Aynı gün birden fazla aday varsa: önce öncelik, sonra kısa dönem, sonra kimlik sırası.
export function pickTheme(today, lang) {
  const y = +today.slice(0, 4), c = [];
  for (const r of R) {
    if (!r.langs.includes(lang)) continue;
    for (const yy of [y - 1, y, y + 1]) for (const [s, e] of windowsOf(r, yy)) if (s && e && s <= today && today <= e) c.push({ r, s, e, len: diffDays(s, e) });
  }
  if (!c.length) return null;
  c.sort((a, b) => b.r.pri - a.r.pri || a.len - b.len || (a.r.id < b.r.id ? -1 : 1));
  const { r, s, e } = c[0], ctx = { today, y, md: today.slice(5), start: s, end: e, dayIdx: diffDays(s, today), lang };
  const tx = r.text ? (r.text[lang] || r.text.en) : [r.t, r.m];
  return { id: r.id, rule: r, ctx, title: tx[0], msg: tx[1], tag: r.tag ? r.tag(ctx) : '', kind: r.kind || 'joy', art: r.art, fx: [r.fx, r.fx2 ? r.fx2(ctx) : ''].filter(Boolean) };
}
// Test ve yönetim için: verilen yıl ve dilde tüm tema dönemleri (sıralı)
export function yearPlan(y, lang) {
  const out = [];
  for (const r of R) if (r.langs.includes(lang)) for (const [s, e] of windowsOf(r, y)) if (s && e && s.slice(0, 4) <= String(y) && e.slice(0, 4) >= String(y)) out.push({ id: r.id, s, e, pri: r.pri });
  return out.sort((a, b) => a.s.localeCompare(b.s));
}
export const _test = { easter, orthodoxEaster, nthDow, findCal, hijriAll, rules: R, get art() { return ART; }, fxHTML: k => fxHTML(k) };

// ===== Çizim =====
let seed = 1; const rnd = () => (seed = (seed * 16807) % 2147483647) / 2147483647;
const GOLD = '<linearGradient id="hfGold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fef3c7"/><stop offset=".45" stop-color="#fcd34d"/><stop offset="1" stop-color="#d97706"/></linearGradient>';
const GLOW = '<filter id="hfGlow" x="-60%" y="-60%" width="220%" height="220%"><feGaussianBlur stdDeviation="2.4" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter>';
const SOFT = '<filter id="hfSoft" x="-80%" y="-80%" width="260%" height="260%"><feGaussianBlur stdDeviation="6"/></filter>';
const star5 = (cx, cy, r, ri = r * .42) => { let d = ''; for (let i = 0; i < 10; i++) { const a = -Math.PI / 2 + i * Math.PI / 5, rr = i % 2 ? ri : r; d += (i ? 'L' : 'M') + (cx + rr * Math.cos(a)).toFixed(2) + ' ' + (cy + rr * Math.sin(a)).toFixed(2); } return d + 'Z'; };

const REINDEER = '<path d="M6 13C12 11 19 12 24 12C26 11 28 9 29 7L31 4.5C33 3.5 35 3.6 36.5 4.6L39.2 6.2C39.5 7.2 38.6 7.8 37.4 7.6L34 8.6C33 10.5 31.6 12.6 30.6 14.6C30.4 15.8 30.9 16.4 32 17.4L36.4 21C37 21.6 36.6 22.6 35.6 22.2L30.2 18.6C28.2 18 26 18.2 24 18.6C20 19 16 19 13.6 18.6L8.6 22.6L5 25.4C4.2 26 3.4 25.2 4 24.4L7.6 20.4C6 19.6 4.8 18 4.6 16.2L2.6 15C2.4 14 3.4 13.4 4.4 13.6Z"/><path d="M32 4.6C31 2.6 30 1.6 28.4 1M30.8 2.8C30.2 1.4 30.6 .6 31.2 0M34.2 4C34.6 2.2 35.6 1.2 37.2 .8M35.2 2.4C35.6 1.2 36.6 .6 37.4 .4M29.6 17.6L32.8 23.4M14.6 18.8L10.8 24.6" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/>';
const SLEIGH = '<path d="M2 25H36C41 25 44 22 43 18.5C42.4 16.8 40.6 16.6 40 18M10 25V20M28 25V20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><path d="M4 20C3 15 4 10 6 7L12 7C12.6 10 13.6 12.4 16 13.4L30 13.4C33.6 13.4 36 11 37.2 7.6L40.4 8.2C39.6 14.6 35.4 20 28.4 20Z"/><path d="M14.6 13.2C14 8.6 15.4 5.6 19.4 5.4C23.4 5.2 25 8.4 24.6 13.2Z"/><circle cx="19.8" cy="3.6" r="2.3"/><path d="M17.4 2.6C18.4-.2 21.6-.8 23.6.8L26.2 2.8C24.8 2.4 23.2 2.3 22 2.7Z"/><path d="M6.4 7.4C4.4 3 7.4-.4 10.6.6C13.6 1.6 13.4 5.4 12.4 7.4Z"/><path d="M23.6 8L30 6.6" stroke="currentColor" stroke-width="1.2" stroke-linecap="round"/>';

function treeSVG(cx, base, s = 1) {
  const g = (d) => `<path d="${d}" fill="url(#hfTree)"/>`, T = (x, y) => `${(cx + x * s).toFixed(1)} ${(base + y * s).toFixed(1)}`;
  let o = `<rect x="${cx - 6 * s}" y="${base - 10 * s}" width="${12 * s}" height="${10 * s}" rx="2" fill="#78350f"/>`;
  o += g(`M${T(0, -60)} L${T(40, -12)} Q${T(0, -4)} ${T(-40, -12)}Z`) + g(`M${T(0, -78)} L${T(31, -38)} Q${T(0, -31)} ${T(-31, -38)}Z`) + g(`M${T(0, -96)} L${T(21, -60)} Q${T(0, -54)} ${T(-21, -60)}Z`);
  o += `<path d="M${T(-36, -16)} Q${T(0, -6)} ${T(34, -22)}M${T(-27, -42)} Q${T(0, -33)} ${T(26, -47)}M${T(-17, -63)} Q${T(0, -57)} ${T(16, -67)}" fill="none" stroke="#fde68a" stroke-width="${1.6 * s}" stroke-linecap="round" opacity=".9"/>`;
  o += `<path d="M${T(-40, -12)} Q${T(-30, -16)} ${T(-22, -11)} Q${T(-10, -15)} ${T(0, -7)} Q${T(12, -13)} ${T(24, -9)} Q${T(32, -14)} ${T(40, -12)}" fill="none" stroke="#fff" stroke-width="${2.2 * s}" stroke-linecap="round" opacity=".85"/>`;
  const orn = [[-24, -18, '#ef4444'], [8, -14, '#60a5fa'], [26, -24, '#f472b6'], [-10, -30, '#fbbf24'], [-20, -44, '#a78bfa'], [14, -40, '#ef4444'], [0, -52, '#34d399'], [-9, -64, '#60a5fa'], [10, -70, '#fbbf24'], [30, -16, '#fbbf24'], [-32, -20, '#60a5fa'], [-3, -82, '#f472b6']];
  orn.forEach(([x, y, c], i) => { o += `<circle cx="${cx + x * s}" cy="${base + y * s}" r="${3.1 * s}" fill="${c}" class="hf-tw" style="animation-delay:-${(i * .53 % 2.6).toFixed(2)}s"/><circle cx="${cx + (x - 1) * s}" cy="${base + (y - 1) * s}" r="${.9 * s}" fill="#fff" opacity=".8"/>`; });
  o += `<path d="${star5(cx, base - 100 * s, 8 * s)}" fill="#fde047" filter="url(#hfGlow)" class="hf-pulse"/>`;
  return o;
}
function gift(x, y, w, h, c1, c2, rib) {
  return `<g><rect x="${x}" y="${y}" width="${w}" height="${h}" rx="2" fill="${c1}"/><rect x="${x}" y="${y}" width="${w}" height="${h * .28}" rx="2" fill="${c2}"/><rect x="${x + w / 2 - 2}" y="${y}" width="4" height="${h}" fill="${rib}"/><rect x="${x - 1}" y="${y + h * .18}" width="${w + 2}" height="3.4" fill="${rib}"/><path d="M${x + w / 2} ${y} C${x + w / 2 - 9} ${y - 9} ${x + w / 2 - 12} ${y - 1} ${x + w / 2} ${y} C${x + w / 2 + 9} ${y - 9} ${x + w / 2 + 12} ${y - 1} ${x + w / 2} ${y}Z" fill="${rib}" stroke="${rib}" stroke-width="2" stroke-linejoin="round"/></g>`;
}
const pine = (x, base, s, c) => `<path d="M${x} ${base - 34 * s}L${x + 12 * s} ${base - 14 * s}H${x + 7 * s}L${x + 16 * s} ${base}H${x - 16 * s}L${x - 7 * s} ${base - 14 * s}H${x - 12 * s}Z" fill="${c}"/>`;
function crescent(cx, cy, r, fill = 'url(#hfGold)', id = 'hfCr') {
  return `<mask id="${id}"><rect x="${cx - r - 2}" y="${cy - r - 2}" width="${2 * r + 4}" height="${2 * r + 4}" fill="#fff"/><circle cx="${cx + r * .42}" cy="${cy - r * .16}" r="${r * .84}" fill="#000"/></mask><circle cx="${cx}" cy="${cy}" r="${r}" fill="${fill}" mask="url(#${id})" filter="url(#hfGlow)"/>`;
}
function lanternFanus(x, top, len, s, i) {
  const y = top + len;
  return `<g class="hf-swing" style="transform-origin:${x}px ${top}px;animation-delay:-${i * 1.1}s"><line x1="${x}" y1="${top}" x2="${x}" y2="${y}" stroke="#fcd34d" stroke-width="1" opacity=".8"/>
  <circle cx="${x}" cy="${y + 2 * s}" r="${2.2 * s}" fill="none" stroke="url(#hfGold)" stroke-width="1.2"/>
  <path d="M${x - 6 * s} ${y + 8 * s}C${x - 6 * s} ${y + 4 * s} ${x + 6 * s} ${y + 4 * s} ${x + 6 * s} ${y + 8 * s}Z" fill="url(#hfGold)"/>
  <ellipse cx="${x}" cy="${y + 20 * s}" rx="${12 * s}" ry="${12 * s}" fill="#fbbf24" opacity=".35" filter="url(#hfSoft)" class="hf-flick" style="animation-delay:-${i * .7}s"/>
  <path d="M${x - 8 * s} ${y + 8 * s}L${x + 8 * s} ${y + 8 * s}L${x + 10 * s} ${y + 20 * s}L${x + 6 * s} ${y + 31 * s}L${x - 6 * s} ${y + 31 * s}L${x - 10 * s} ${y + 20 * s}Z" fill="url(#hfLamp)" stroke="url(#hfGold)" stroke-width="1.3"/>
  <path d="M${x} ${y + 8 * s}V${y + 31 * s}M${x - 10 * s} ${y + 20 * s}H${x + 10 * s}M${x - 5 * s} ${y + 8 * s}L${x - 4 * s} ${y + 31 * s}M${x + 5 * s} ${y + 8 * s}L${x + 4 * s} ${y + 31 * s}" stroke="#b45309" stroke-width=".8" opacity=".7"/>
  <path d="M${x - 6 * s} ${y + 31 * s}H${x + 6 * s}L${x + 3 * s} ${y + 35 * s}H${x - 3 * s}Z" fill="url(#hfGold)"/><path d="M${x} ${y + 35 * s}V${y + 41 * s}" stroke="url(#hfGold)" stroke-width="1.6" stroke-linecap="round"/></g>`;
}
const LAMP = '<radialGradient id="hfLamp" cx=".5" cy=".55" r=".6"><stop offset="0" stop-color="#fffbeb"/><stop offset=".45" stop-color="#fcd34d"/><stop offset="1" stop-color="#c2410c"/></radialGradient>';
function candy(x, y, r, c, rot) {
  return `<g transform="translate(${x} ${y}) rotate(${rot})"><path d="M${-r - 7} ${-5}L${-r + 1} 0L${-r - 7} 5Z" fill="${c}" opacity=".85"/><path d="M${r + 7} -5L${r - 1} 0L${r + 7} 5Z" fill="${c}" opacity=".85"/><ellipse rx="${r}" ry="${r * .72}" fill="${c}"/><path d="M${-r * .5} ${-r * .62}Q0 0 ${-r * .5} ${r * .62}M${r * .1} ${-r * .7}Q${r * .6} 0 ${r * .1} ${r * .7}" stroke="#fff" stroke-width="1.6" fill="none" opacity=".75"/><ellipse cx="${-r * .3}" cy="${-r * .3}" rx="${r * .3}" ry="${r * .16}" fill="#fff" opacity=".5"/></g>`;
}
const lokum = (x, y, c) => `<rect x="${x}" y="${y}" width="11" height="10" rx="2.5" fill="${c}"/><rect x="${x}" y="${y}" width="11" height="10" rx="2.5" fill="url(#hfPowder)"/>`;
function mosque(x, base, s, fill) {
  const P = (px, py) => `${(x + px * s).toFixed(1)} ${(base + py * s).toFixed(1)}`;
  return `<g fill="${fill}"><path d="M${P(60, 0)}V${P(60, -24).split(' ')[1]}C${P(60, -44)} ${P(76, -56)} ${P(100, -58)}C${P(124, -56)} ${P(140, -44)} ${P(140, -24)}V${P(140, 0).split(' ')[1]}Z"/>
  <path d="M${P(36, 0)}V${P(36, -16).split(' ')[1]}C${P(36, -26)} ${P(46, -32)} ${P(58, -32)}V${P(58, 0).split(' ')[1]}Z"/><path d="M${P(142, -32)}C${P(154, -32)} ${P(164, -26)} ${P(164, -16)}V${P(164, 0).split(' ')[1]}H${P(142, 0).split(' ')[0]}Z"/>
  <path d="M${P(16, 0)}V${P(16, -50).split(' ')[1]}L${P(20, -64)}L${P(24, -50)}V${P(24, 0).split(' ')[1]}Z"/><path d="M${P(176, 0)}V${P(176, -50).split(' ')[1]}L${P(180, -64)}L${P(184, -50)}V${P(184, 0).split(' ')[1]}Z"/>
  <rect x="${x + 14 * s}" y="${base - 40 * s}" width="${12 * s}" height="${2.4 * s}"/><rect x="${x + 174 * s}" y="${base - 40 * s}" width="${12 * s}" height="${2.4 * s}"/>
  <rect x="${x + 10 * s}" y="${base - 6 * s}" width="${180 * s}" height="${6 * s}"/><path d="M${P(100, -58)}V${P(100, -68).split(' ')[1]}" stroke="${fill}" stroke-width="${1.4 * s}"/><circle cx="${x + 100 * s}" cy="${base - 70 * s}" r="${2.2 * s}"/></g>`;
}
const TRFLAG = '<rect width="90000" height="60000" y="-30000" fill="#e30a17"/><path fill="#fff" d="m41750 0 13568-4408-8386 11541V-7133l8386 11541zm925 8021a15000 15000 0 1 1 0-16042 12000 12000 0 1 0 0 16042z"/>';
function wavingFlag(x, y, w, h, inner, viewBox, id, still) {
  const W = w, H = h, A = `M0 2C${W * .25} -3 ${W * .5} 7 ${W * .75} 2C${W * .87} 0 ${W * .95} 1 ${W} 3V${H + 2}C${W * .95} ${H} ${W * .87} ${H - 1} ${W * .75} ${H + 1}C${W * .5} ${H + 6} ${W * .25} ${H - 4} 0 ${H + 1}Z`,
    B = `M0 2C${W * .25} 7 ${W * .5} -3 ${W * .75} 3C${W * .87} 6 ${W * .95} 4 ${W} 1V${H}C${W * .95} ${H + 3} ${W * .87} ${H + 5} ${W * .75} ${H + 2}C${W * .5} ${H - 4} ${W * .25} ${H + 6} 0 ${H + 1}Z`;
  return `<clipPath id="${id}"><path d="${A}">${still ? '' : `<animate attributeName="d" dur="3.2s" repeatCount="indefinite" values="${A};${B};${A}" calcMode="spline" keySplines=".45 0 .55 1;.45 0 .55 1"/>`}</path></clipPath>
  <g transform="translate(${x} ${y})" clip-path="url(#${id})"><svg width="${W}" height="${H + 4}" viewBox="${viewBox}" preserveAspectRatio="none">${inner}</svg>
  <rect width="${W * 2}" height="${H + 4}" x="${-W}" fill="url(#hfShade)">${still ? '' : `<animateTransform attributeName="transform" type="translate" dur="3.2s" repeatCount="indefinite" values="0 0;${W} 0;0 0"/>`}</rect></g>`;
}
const SHADE = '<linearGradient id="hfShade" x1="0" x2="1"><stop offset="0" stop-color="#000" stop-opacity="0"/><stop offset=".2" stop-color="#fff" stop-opacity=".22"/><stop offset=".35" stop-color="#000" stop-opacity=".14"/><stop offset=".5" stop-color="#000" stop-opacity="0"/><stop offset=".7" stop-color="#fff" stop-opacity=".18"/><stop offset=".85" stop-color="#000" stop-opacity=".12"/><stop offset="1" stop-color="#000" stop-opacity="0"/></linearGradient>';
const pole = (x, top, base) => `<rect x="${x - 2}" y="${top}" width="4" height="${base - top}" rx="2" fill="url(#hfGold)"/><circle cx="${x}" cy="${top - 3}" r="4" fill="url(#hfGold)"/>`;
function balloon(x, y, r, c, i) {
  return `<g class="hf-bob" style="animation-delay:-${i * .8}s"><path d="M${x} ${y + r * 1.25}C${x - 4} ${y + r * 2} ${x + 4} ${y + r * 2.6} ${x} ${y + r * 3.4}" stroke="#e5e7eb" stroke-width=".8" fill="none" opacity=".8"/><ellipse cx="${x}" cy="${y}" rx="${r}" ry="${r * 1.2}" fill="${c}"/><path d="M${x - 2.4} ${y + r * 1.18}L${x + 2.4} ${y + r * 1.18}L${x} ${y + r * 1.36}Z" fill="${c}"/><ellipse cx="${x - r * .35}" cy="${y - r * .45}" rx="${r * .22}" ry="${r * .34}" fill="#fff" opacity=".45"/></g>`;
}
function carnation(x, y, s) {
  let o = `<path d="M${x} ${y}C${x + 2} ${y + 22 * s} ${x - 4} ${y + 40 * s} ${x + 2} ${y + 58 * s}" stroke="#15803d" stroke-width="${2.2 * s}" fill="none" stroke-linecap="round"/><path d="M${x + 1} ${y + 30 * s}C${x + 12 * s} ${y + 22 * s} ${x + 18 * s} ${y + 24 * s} ${x + 22 * s} ${y + 20 * s}C${x + 14 * s} ${y + 30 * s} ${x + 8 * s} ${y + 32 * s} ${x + 1} ${y + 32 * s}Z" fill="#16a34a"/>`;
  o += `<path d="M${x - 6 * s} ${y + 2 * s}L${x} ${y + 10 * s}L${x + 6 * s} ${y + 2 * s}Z" fill="#15803d"/>`;
  for (let i = 0; i < 9; i++) { const a = -Math.PI + i * Math.PI / 8, px = x + Math.cos(a) * 9 * s, py = y - 4 * s + Math.sin(a) * 9 * s; o += `<path d="M${x} ${y + 1}L${px - 4 * s} ${py}L${px - 2 * s} ${py - 3 * s}L${px} ${py - 1 * s}L${px + 2 * s} ${py - 3 * s}L${px + 4 * s} ${py}Z" fill="${i % 2 ? '#dc2626' : '#ef4444'}" transform="rotate(${(i - 4) * 4} ${x} ${y})"/>`; }
  return o;
}
const CAT = '<path d="M12 50C6 50 4 44 6 36C7 30 9 26 10 22C8 20 7 16 8 12L7 3L13 8C15 7 18 7 20 8L26 3L24 12C25 16 24 20 22 22C24 28 28 34 28 42C28 47 25 50 20 50Z"/><path d="M26 46C34 46 38 40 35 33" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>';
const DOG = '<path d="M14 56C10 56 8 52 9 46C10 38 12 32 12 26C8 24 6 20 7 15C8 10 12 7 17 7H22C26 7 29 9 30 12L36 14C38 15 38 18 36 19L30 20C29 23 27 25 25 26C27 32 30 38 32 44L33 52C33 55 31 56 29 56Z"/><path d="M14 8C10 10 8 16 9 21C12 18 14 13 16 9Z" opacity=".75"/><path d="M10 50C4 50 1 46 2 41" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>';
const heart = (x, y, s, c, cls = '') => `<path class="${cls}" d="M${x} ${y + 8 * s}C${x - 14 * s} ${y - 2 * s} ${x - 8 * s} ${y - 14 * s} ${x} ${y - 6 * s}C${x + 8 * s} ${y - 14 * s} ${x + 14 * s} ${y - 2 * s} ${x} ${y + 8 * s}Z" fill="${c}"/>`;
const paw = (x, y, s, c, rot = 0) => `<g transform="translate(${x} ${y}) rotate(${rot}) scale(${s})" fill="${c}"><ellipse cx="0" cy="4" rx="6" ry="5"/><ellipse cx="-7" cy="-3" rx="2.4" ry="3.2"/><ellipse cx="-2.6" cy="-7" rx="2.4" ry="3.2"/><ellipse cx="2.6" cy="-7" rx="2.4" ry="3.2"/><ellipse cx="7" cy="-3" rx="2.4" ry="3.2"/></g>`;
function flowerBouquet(x, base, variant) {
  let o = '';
  const stems = [[-22, -62], [-10, -74], [2, -80], [14, -72], [26, -60], [-4, -56], [10, -58]];
  const cols = variant === 'tulip' ? ['#f43f5e', '#fb7185', '#e11d48', '#f472b6', '#fda4af', '#be123c', '#fb923c'] : ['#f472b6', '#fda4af', '#f43f5e', '#fde68a', '#c084fc', '#fb7185', '#fcd34d'];
  stems.forEach(([dx, dy], i) => { o += `<path d="M${x} ${base - 18}Q${x + dx * .4} ${base + dy * .5} ${x + dx} ${base + dy}" stroke="#16a34a" stroke-width="2" fill="none"/>`; });
  stems.forEach(([dx, dy], i) => {
    const fx = x + dx, fy = base + dy;
    o += variant === 'tulip' ? `<path d="M${fx - 6} ${fy}C${fx - 7} ${fy - 9} ${fx - 3} ${fy - 13} ${fx - 2} ${fy - 11}L${fx} ${fy - 14}L${fx + 2} ${fy - 11}C${fx + 3} ${fy - 13} ${fx + 7} ${fy - 9} ${fx + 6} ${fy}C${fx + 5} ${fy + 4} ${fx - 5} ${fy + 4} ${fx - 6} ${fy}Z" fill="${cols[i]}"/>`
      : `<g fill="${cols[i]}">${[0, 72, 144, 216, 288].map(a => `<ellipse cx="${fx}" cy="${fy - 5}" rx="3.4" ry="5.6" transform="rotate(${a} ${fx} ${fy})"/>`).join('')}</g><circle cx="${fx}" cy="${fy}" r="2.4" fill="#fde047"/>`;
  });
  o += `<path d="M${x - 24} ${base - 30}L${x + 24} ${base - 30}L${x + 10} ${base}H${x - 10}Z" fill="#fef3c7" opacity=".95"/><path d="M${x - 24} ${base - 30}L${x + 24} ${base - 30}L${x + 10} ${base}H${x - 10}Z" fill="none" stroke="#fbbf24" stroke-width="1"/><path d="M${x - 14} ${base - 14}H${x + 14}" stroke="#e11d48" stroke-width="3"/><path d="M${x} ${base - 14}C${x - 10} ${base - 22} ${x - 12} ${base - 8} ${x} ${base - 14}C${x + 10} ${base - 22} ${x + 12} ${base - 8} ${x} ${base - 14}Z" fill="#e11d48"/>`;
  return o;
}
function egg(x, y, s, c1, c2, i) {
  return `<g transform="rotate(${(i % 3 - 1) * 10} ${x} ${y})"><ellipse cx="${x}" cy="${y}" rx="${10 * s}" ry="${13 * s}" fill="${c1}"/><path d="M${x - 10 * s} ${y - 2 * s}Q${x - 5 * s} ${y - 7 * s} ${x} ${y - 2 * s}T${x + 10 * s} ${y - 2 * s}" stroke="${c2}" stroke-width="${2.4 * s}" fill="none"/><path d="M${x - 9 * s} ${y + 5 * s}H${x + 9 * s}" stroke="#fff" stroke-width="${1.6 * s}" stroke-dasharray="2 2.4" opacity=".85"/><ellipse cx="${x - 3.5 * s}" cy="${y - 6 * s}" rx="${2.4 * s}" ry="${3.6 * s}" fill="#fff" opacity=".4"/></g>`;
}
function chineseLantern(x, top, len, s, i) {
  const y = top + len;
  return `<g class="hf-swing" style="transform-origin:${x}px ${top}px;animation-delay:-${i * .9}s"><line x1="${x}" y1="${top}" x2="${x}" y2="${y}" stroke="#fcd34d" stroke-width="1"/>
  <rect x="${x - 7 * s}" y="${y}" width="${14 * s}" height="${4 * s}" rx="1" fill="url(#hfGold)"/>
  <ellipse cx="${x}" cy="${y + 17 * s}" rx="${17 * s}" ry="${14 * s}" fill="#dc2626"/><ellipse cx="${x}" cy="${y + 17 * s}" rx="${17 * s}" ry="${14 * s}" fill="url(#hfRedL)"/>
  <path d="M${x} ${y + 3 * s}V${y + 31 * s}M${x - 9 * s} ${y + 5 * s}Q${x - 15 * s} ${y + 17 * s} ${x - 9 * s} ${y + 29 * s}M${x + 9 * s} ${y + 5 * s}Q${x + 15 * s} ${y + 17 * s} ${x + 9 * s} ${y + 29 * s}" stroke="#991b1b" stroke-width="1" fill="none" opacity=".7"/>
  <rect x="${x - 7 * s}" y="${y + 30 * s}" width="${14 * s}" height="${4 * s}" rx="1" fill="url(#hfGold)"/><path d="M${x - 3 * s} ${y + 34 * s}V${y + 46 * s}M${x} ${y + 34 * s}V${y + 48 * s}M${x + 3 * s} ${y + 34 * s}V${y + 46 * s}" stroke="#fbbf24" stroke-width="1.2"/></g>`;
}
const REDL = '<radialGradient id="hfRedL" cx=".4" cy=".4" r=".7"><stop offset="0" stop-color="#fca5a5" stop-opacity=".7"/><stop offset=".5" stop-color="#ef4444" stop-opacity="0"/><stop offset="1" stop-color="#7f1d1d" stop-opacity=".5"/></radialGradient>';
function blossom(x, y, s, c = '#fbcfe8') { return `<g>${[0, 72, 144, 216, 288].map(a => `<ellipse cx="${x}" cy="${y - 4.6 * s}" rx="${3.2 * s}" ry="${4.6 * s}" fill="${c}" transform="rotate(${a} ${x} ${y})"/>`).join('')}<circle cx="${x}" cy="${y}" r="${1.8 * s}" fill="#f472b6"/></g>`; }

const edgeFade = (id, c, o) => `<linearGradient id="${id}" x1="0" x2="1"><stop offset="0" stop-color="${c}" stop-opacity="0"/><stop offset=".14" stop-color="${c}" stop-opacity="${o}"/><stop offset=".93" stop-color="${c}" stop-opacity="${o}"/><stop offset="1" stop-color="${c}" stop-opacity="0"/></linearGradient>`;
const MOON = '<radialGradient id="hfMoon" cx=".38" cy=".35" r=".7"><stop offset="0" stop-color="#fffbeb"/><stop offset=".7" stop-color="#fde68a"/><stop offset="1" stop-color="#f59e0b"/></radialGradient>';
const TREE = '<linearGradient id="hfTree" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#4ade80"/><stop offset="1" stop-color="#065f46"/></linearGradient>';

const ART = {
  newyear: () => `<defs>${GOLD}${GLOW}${MOON}${TREE}${SOFT}${edgeFade('hfSnowB', '#e0e7ff', .55)}${edgeFade('hfSnowW', '#f8fafc', 1)}</defs>
    <circle cx="44" cy="42" r="40" fill="#fef3c7" opacity=".14" filter="url(#hfSoft)"/><circle cx="44" cy="42" r="28" fill="url(#hfMoon)"/><circle cx="36" cy="36" r="4" fill="#f59e0b" opacity=".18"/><circle cx="52" cy="50" r="6" fill="#f59e0b" opacity=".15"/><circle cx="50" cy="30" r="2.6" fill="#f59e0b" opacity=".2"/>
    <g class="hf-fly-in" color="#fde68a" fill="#fde68a" filter="url(#hfGlow)"><g transform="rotate(-9 150 40)">
      ${[0, 1, 2, 3, 4, 5].map(i => `<circle cx="${82 - i * 7}" cy="${66 + i * 2.4}" r="${1.6 - i * .2}" class="hf-tw" style="animation-delay:-${i * .3}s"/>`).join('')}
      <g transform="translate(86 44) scale(1.12)">${SLEIGH}</g><path d="M119 51.5L148 44.6L186 33" stroke="#fde68a" stroke-width="1" fill="none"/>
      <g transform="translate(146 30)">${REINDEER}</g><g transform="translate(184 18)">${REINDEER}</g></g></g>
    <path d="M0 104C70 94 140 108 220 100S360 92 440 100V120H0Z" fill="url(#hfSnowB)"/><path d="M0 108C80 100 150 112 240 106S380 100 440 106V120H0Z" fill="url(#hfSnowW)"/>
    ${pine(250, 106, .8, '#0f766e')}${pine(428, 104, .7, '#0f766e')}${pine(232, 108, .55, '#115e59')}
    ${treeSVG(352, 108, .98)}
    ${gift(294, 88, 24, 20, '#dc2626', '#b91c1c', '#fde68a')}${gift(318, 94, 16, 14, '#2563eb', '#1d4ed8', '#f8fafc')}${gift(386, 90, 20, 18, '#7c3aed', '#6d28d9', '#fbbf24')}${gift(404, 96, 14, 12, '#059669', '#047857', '#fecaca')}`,
  advent: c => { const n = c.rule.candles ? c.rule.candles(c.ctx) : 1; const xs = [170, 210, 250, 290];
    return `<defs>${GOLD}${GLOW}${TREE}${SOFT}</defs><ellipse cx="230" cy="96" rx="112" ry="20" fill="url(#hfTree)"/>${Array.from({ length: 26 }, (_, i) => { const a = i / 26 * Math.PI * 2; return `<ellipse cx="${230 + Math.cos(a) * 104}" cy="${96 + Math.sin(a) * 17}" rx="12" ry="5" fill="${i % 2 ? '#166534' : '#15803d'}" transform="rotate(${a * 57.3 + 90} ${230 + Math.cos(a) * 104} ${96 + Math.sin(a) * 17})"/>`; }).join('')}
    ${[[150, 104], [200, 112], [262, 112], [312, 104], [176, 82], [290, 82]].map(([x, y], i) => `<circle cx="${x}" cy="${y}" r="4.6" fill="${['#dc2626', '#fbbf24', '#dc2626', '#fbbf24', '#b91c1c', '#dc2626'][i]}"/>`).join('')}
    ${xs.map((x, i) => `<rect x="${x - 8}" y="44" width="16" height="48" rx="3" fill="#b91c1c"/><rect x="${x - 8}" y="44" width="5" height="48" rx="2" fill="#fff" opacity=".18"/><path d="M${x} 44V39" stroke="#1f2937" stroke-width="1.4"/>${i < n ? `<ellipse cx="${x}" cy="30" rx="9" ry="14" fill="#fbbf24" opacity=".35" filter="url(#hfSoft)"/><path d="M${x} 22C${x + 6} 30 ${x + 4} 38 ${x} 39C${x - 4} 38 ${x - 6} 30 ${x} 22Z" fill="#fde047" class="hf-flame" style="animation-delay:-${i * .4}s"/><path d="M${x} 30C${x + 2} 34 ${x + 1.5} 37 ${x} 38C${x - 1.5} 37 ${x - 2} 34 ${x} 30Z" fill="#fff7ed"/>` : ''}`).join('')}`; },
  eidFitr: c => c.rule.variant === 'ketupat' ? ART.ketupat(c) : `<defs>${GOLD}${GLOW}${LAMP}${SOFT}<linearGradient id="hfBowl" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#fcd34d"/><stop offset=".5" stop-color="#d97706"/><stop offset="1" stop-color="#78350f"/></linearGradient><linearGradient id="hfPowder" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".75"/><stop offset="1" stop-color="#fff" stop-opacity=".1"/></linearGradient></defs>
    ${crescent(56, 50, 30)}<path d="${star5(92, 40, 8)}" fill="url(#hfGold)" filter="url(#hfGlow)" class="hf-pulse"/>
    ${lanternFanus(140, 0, 10, 1, 0)}${lanternFanus(188, 0, 26, 1.2, 1)}${lanternFanus(236, 0, 6, .9, 2)}
    <ellipse cx="364" cy="74" rx="62" ry="9" fill="#fbbf24" opacity=".25" filter="url(#hfSoft)"/>
    ${candy(330, 66, 9, '#ef4444', -18)}${candy(352, 60, 9, '#22c55e', 12)}${candy(376, 62, 9, '#3b82f6', -6)}${candy(398, 68, 9, '#ec4899', 20)}${candy(342, 72, 8.4, '#f59e0b', 30)}${candy(366, 70, 9, '#a855f7', -24)}${candy(388, 74, 8.4, '#14b8a6', 8)}
    ${lokum(318, 70, '#fbcfe8')}${lokum(404, 72, '#fef9c3')}
    <path d="M302 76H426C424 98 402 112 364 112C326 112 304 98 302 76Z" fill="url(#hfBowl)"/><ellipse cx="364" cy="76" rx="62" ry="5" fill="#fde68a"/><path d="M314 86C330 92 398 92 414 86" stroke="#fff" stroke-width="1.4" opacity=".35" fill="none"/><path d="M346 112H382L386 118H342Z" fill="#92400e"/>`,
  ketupat: () => `<defs>${GOLD}${GLOW}${SOFT}<linearGradient id="hfKet" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#bef264"/><stop offset="1" stop-color="#4d7c0f"/></linearGradient></defs>
    ${crescent(56, 50, 30)}<path d="${star5(92, 40, 8)}" fill="url(#hfGold)" filter="url(#hfGlow)" class="hf-pulse"/>
    ${[[200, 30, 1, 0], [262, 46, .85, 1], [330, 26, 1.1, 2], [392, 44, .9, 3]].map(([x, y, s, i]) => `<g class="hf-swing" style="transform-origin:${x}px 0px;animation-delay:-${i}s"><line x1="${x}" y1="0" x2="${x}" y2="${y - 22 * s}" stroke="#fcd34d" stroke-width="1"/><path d="M${x} ${y - 22 * s}L${x + 22 * s} ${y}L${x} ${y + 22 * s}L${x - 22 * s} ${y}Z" fill="url(#hfKet)"/><path d="M${x - 11 * s} ${y - 11 * s}L${x + 11 * s} ${y + 11 * s}M${x + 11 * s} ${y - 11 * s}L${x - 11 * s} ${y + 11 * s}M${x} ${y - 22 * s}L${x + 22 * s} ${y}M${x - 22 * s} ${y}L${x} ${y + 22 * s}" stroke="#365314" stroke-width="${1.4 * s}" opacity=".55"/><path d="M${x} ${y + 22 * s}C${x - 4} ${y + 30 * s} ${x + 4} ${y + 34 * s} ${x} ${y + 40 * s}M${x} ${y + 22 * s}C${x + 5} ${y + 28 * s} ${x + 8} ${y + 30 * s} ${x + 6} ${y + 38 * s}" stroke="#65a30d" stroke-width="${2.4 * s}" fill="none" stroke-linecap="round"/></g>`).join('')}`,
  eidAdha: () => `<defs>${GOLD}${GLOW}${LAMP}${SOFT}</defs>${crescent(56, 46, 28)}<path d="${star5(90, 36, 7.5)}" fill="url(#hfGold)" filter="url(#hfGlow)" class="hf-pulse"/>
    ${lanternFanus(146, 0, 8, .95, 0)}${lanternFanus(420, 0, 14, .9, 1)}
    <ellipse cx="300" cy="104" rx="140" ry="14" fill="#fbbf24" opacity=".22" filter="url(#hfSoft)"/>${mosque(186, 112, 1.14, 'url(#hfGold)')}`,
  ramadan: () => `<defs>${GOLD}${GLOW}${LAMP}${SOFT}</defs>${crescent(50, 40, 24)}<path d="${star5(80, 32, 6)}" fill="url(#hfGold)" filter="url(#hfGlow)" class="hf-pulse"/>
    ${[120, 162, 204, 246, 288, 330, 372, 414].map((x, i) => lanternFanus(x, 0, [6, 22, 12, 28, 8, 20, 4, 16][i], .72, i)).join('')}
    <g opacity=".5">${mosque(150, 118, .7, 'url(#hfGold)')}</g>`,
  flagTR: c => {
    const v = c.rule.variant, inner = TRFLAG, vb = '0 -30000 90000 60000';
    if (v === 'halfmast') return `<defs>${GOLD}${SHADE}</defs>${pole(300, 6, 116)}${wavingFlag(302, 50, 96, 64, inner, vb, 'hfF1', true)}<path d="M300 12L289 40L295 37L298 44ZM300 12L311 40L305 37L302 44Z" fill="#111827"/><circle cx="300" cy="13" r="3.4" fill="#111827"/>`;
    let o = `<defs>${GOLD}${SHADE}${GLOW}</defs>`;
    if (v === 'double') o += `${pole(250, 14, 116)}${wavingFlag(252, 18, 84, 56, inner, vb, 'hfF2')}`;
    o += `${pole(332, 4, 116)}${wavingFlag(334, 8, 96, 64, inner, vb, 'hfF1')}`;
    if (v === 'balloons') o += [[60, 50, 13, '#ef4444'], [92, 34, 12, '#f8fafc'], [124, 54, 14, '#e30a17'], [158, 38, 12, '#fbbf24'], [190, 56, 13, '#38bdf8'], [222, 40, 12, '#f8fafc'], [44, 30, 10, '#a3e635']].map(([x, y, r, cc], i) => balloon(x, y, r, cc, i)).join('');
    if (v === 'carnation') o += `<g transform="translate(150 22)">${carnation(40, 20, 1.15)}${carnation(66, 30, 1)}</g>`;
    if (!v || v === 'double') o += `<path d="M0 10Q110 40 220 10" stroke="#fde68a" stroke-width="1" fill="none" opacity=".7"/>${Array.from({ length: 11 }, (_, i) => { const t = (i + .5) / 11, x = t * 220, y = 10 + 30 * 2 * t * (1 - t) * 1; return `<path d="M${x - 7} ${y}L${x + 7} ${y}L${x} ${y + 14}Z" fill="${i % 2 ? '#fff' : '#e30a17'}"/>`; }).join('')}`;
    return o;
  },
  flagStripes: c => {
    const [dir, ...cols] = c.rule.flag, n = cols.length;
    const inner = cols.map((cc, i) => dir === 'h' ? `<rect y="${i * 60 / n}" width="90" height="${60 / n + .5}" fill="${cc}"/>` : `<rect x="${i * 90 / n}" width="${90 / n + .5}" height="60" fill="${cc}"/>`).join('');
    let o = `<defs>${GOLD}${SHADE}</defs>${pole(332, 4, 116)}${wavingFlag(334, 8, 96, 64, inner, '0 0 90 60', 'hfF1')}`;
    const bunt = c.rule.variant === 'orange' ? ['#f97316', '#fb923c'] : cols.slice(0, 2).map(x => x === '#ffffff' ? '#f8fafc' : x);
    o += `<path d="M0 10Q140 44 280 10" stroke="#fde68a" stroke-width="1" fill="none" opacity=".7"/>${Array.from({ length: 13 }, (_, i) => { const t = (i + .5) / 13, x = t * 280, y = 10 + 34 * 2 * t * (1 - t); return `<path d="M${x - 8} ${y}L${x + 8} ${y}L${x} ${y + 16}Z" fill="${bunt[i % 2]}"/>`; }).join('')}`;
    return o;
  },
  love: () => `<defs>${GLOW}${SOFT}</defs>${heart(220, 34, 1.6, '#f43f5e', 'hf-pulse')}${heart(186, 50, .9, '#fb7185', 'hf-tw')}${heart(256, 52, .8, '#fda4af', 'hf-tw')}
    <g color="#fce7f3" fill="#fce7f3" transform="translate(150 60) scale(1)">${CAT}</g><g color="#fce7f3" fill="#fce7f3" transform="translate(300 54) scale(-1 1)">${DOG}</g>
    <path d="M0 116C120 108 320 108 440 116V120H0Z" fill="#fce7f3" opacity=".3"/>`,
  pets: () => `<defs>${GLOW}</defs><g color="#f0fdfa" fill="#f0fdfa"><g transform="translate(190 60)">${CAT}</g><g transform="translate(296 54) scale(-1 1)">${DOG}</g></g>${heart(244, 40, 1.2, '#f472b6', 'hf-pulse')}
    ${[[40, 96, -20], [74, 80, -10], [108, 92, 0], [380, 70, 10], [410, 88, 20]].map(([x, y, r]) => paw(x, y, .9, '#a7f3d0', r)).join('')}`,
  cat: () => `<defs>${GLOW}</defs><g color="#ede9fe" fill="#ede9fe" transform="translate(230 50) scale(1.25)">${CAT}</g>
    <circle cx="330" cy="96" r="16" fill="#f472b6"/><path d="M316 90Q330 82 344 92M316 100Q330 108 344 98M322 84Q334 96 324 110" stroke="#be185d" stroke-width="1.4" fill="none"/><path d="M344 100C370 104 380 90 410 98" stroke="#f472b6" stroke-width="1.4" fill="none"/>
    ${[[60, 90, -15], [100, 76, 5], [140, 94, -5]].map(([x, y, r]) => paw(x, y, .9, '#c4b5fd', r)).join('')}`,
  dog: () => `<defs>${GLOW}</defs><g color="#ecfeff" fill="#ecfeff" transform="translate(300 46) scale(-1.2 1.2)">${DOG}</g>
    <g transform="translate(320 98) rotate(-12)"><rect x="-16" y="-4" width="32" height="8" rx="4" fill="#fef3c7"/><circle cx="-16" cy="-4" r="5" fill="#fef3c7"/><circle cx="-16" cy="4" r="5" fill="#fef3c7"/><circle cx="16" cy="-4" r="5" fill="#fef3c7"/><circle cx="16" cy="4" r="5" fill="#fef3c7"/></g>
    ${[[60, 90, -15], [100, 76, 5], [140, 94, -5]].map(([x, y, r]) => paw(x, y, .9, '#a5f3fc', r)).join('')}`,
  shield: () => `<defs>${GOLD}${GLOW}<linearGradient id="hfSh" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5eead4"/><stop offset="1" stop-color="#0f766e"/></linearGradient></defs>
    <path d="M300 14L346 30V62C346 88 326 106 300 114C274 106 254 88 254 62V30Z" fill="url(#hfSh)"/><path d="M300 14L346 30V62C346 88 326 106 300 114" fill="#fff" opacity=".08"/>${paw(300, 66, 1.6, '#f0fdfa')}
    <g transform="translate(170 64) rotate(-35)"><rect x="-34" y="-6" width="46" height="12" rx="3" fill="#e0f2fe"/><rect x="-30" y="-4" width="26" height="8" rx="2" fill="#38bdf8"/><rect x="12" y="-8" width="5" height="16" rx="1.5" fill="#94a3b8"/><rect x="17" y="-2" width="14" height="4" fill="#cbd5e1"/><path d="M-34 0H-50" stroke="#cbd5e1" stroke-width="1.6"/></g>`,
  health: () => `<defs>${GOLD}${GLOW}</defs><path d="M220 24C220 70 250 92 280 92C310 92 336 70 336 40" stroke="#e2e8f0" stroke-width="4" fill="none" stroke-linecap="round"/><path d="M196 24C196 70 226 92 256 92" stroke="#e2e8f0" stroke-width="4" fill="none" stroke-linecap="round" opacity=".6"/>
    <circle cx="220" cy="20" r="5" fill="#94a3b8"/><circle cx="196" cy="20" r="5" fill="#94a3b8"/><circle cx="336" cy="48" r="16" fill="#cbd5e1"/><circle cx="336" cy="48" r="10" fill="#64748b"/>${heart(300, 50, 1.3, '#f43f5e', 'hf-pulse')}
    ${paw(120, 70, 1.4, '#99f6e4', -12)}<path d="M20 100H90L100 86L112 114L124 92L132 100H180" stroke="#5eead4" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round" class="hf-ecg"/>`,
  father: () => `<defs>${GLOW}</defs><path d="M300 20L316 28L310 36L320 100L300 116L280 100L290 36L284 28Z" fill="#2563eb"/><path d="M290 36L310 36L300 46Z" fill="#1e40af"/><path d="M296 52L308 60M292 70L310 80M290 88L306 96" stroke="#93c5fd" stroke-width="3" opacity=".6"/>${heart(200, 56, 1.6, '#f43f5e', 'hf-pulse')}${paw(120, 80, 1.1, '#bfdbfe', -15)}`,
  teacher: () => `<defs>${GLOW}</defs><rect x="250" y="84" width="120" height="14" rx="2" fill="#2563eb"/><rect x="256" y="70" width="108" height="14" rx="2" fill="#16a34a"/><rect x="262" y="56" width="96" height="14" rx="2" fill="#dc2626"/><path d="M252 88H368M258 74H362M264 60H356" stroke="#fff" stroke-width="1" opacity=".5"/>
    <path d="M314 56C300 40 300 24 314 22C320 22 322 26 324 26C326 26 328 22 334 22C348 24 348 40 334 56C328 60 320 60 314 56Z" fill="#ef4444"/><path d="M324 26C324 18 328 14 332 12" stroke="#78350f" stroke-width="2"/><path d="M326 18C334 12 342 14 344 18C336 22 330 20 326 18Z" fill="#22c55e"/>
    <g transform="translate(150 94) rotate(-24)"><rect x="0" y="-5" width="80" height="10" fill="#fbbf24"/><path d="M80 -5L94 0L80 5Z" fill="#fde68a"/><path d="M90 -1.5L94 0L90 1.5Z" fill="#1f2937"/><rect x="-8" y="-5" width="8" height="10" fill="#f472b6"/></g>`,
  flowers: c => `<defs>${GLOW}</defs>${flowerBouquet(330, 116, c.rule.variant)}${c.rule.variant === 'heart' ? heart(200, 50, 1.6, '#f472b6', 'hf-pulse') : ''}${[[120, 70], [170, 92], [230, 66]].map(([x, y]) => blossom(x, y, 1.2, '#fbcfe8')).join('')}`,
  easter: () => `<defs>${GLOW}</defs><path d="M0 108C90 98 190 110 300 102S420 98 440 104V120H0Z" fill="#86efac" opacity=".7"/>
    ${Array.from({ length: 40 }, (_, i) => { const x = i * 11 + 4; return `<path d="M${x} 112L${x + 3} ${96 - (i * 7 % 10)}L${x + 6} 112Z" fill="#4ade80" opacity=".8"/>`; }).join('')}
    ${egg(250, 96, 1, '#f9a8d4', '#be185d', 0)}${egg(280, 100, .9, '#93c5fd', '#1d4ed8', 1)}${egg(306, 94, 1.1, '#fde68a', '#d97706', 2)}${egg(336, 100, .9, '#c4b5fd', '#6d28d9', 3)}
    <g fill="#f5f5f4" transform="translate(372 46)"><ellipse cx="20" cy="46" rx="20" ry="17"/><circle cx="36" cy="26" r="11"/><ellipse cx="32" cy="8" rx="4" ry="12" transform="rotate(-12 32 8)"/><ellipse cx="41" cy="9" rx="4" ry="12" transform="rotate(14 41 9)"/><circle cx="2" cy="44" r="6"/></g><circle cx="412" cy="70" r="1.4" fill="#1f2937"/>
    ${[[60, 70], [110, 84], [160, 66]].map(([x, y]) => blossom(x, y, 1.2, '#fef9c3')).join('')}`,
  halloween: () => `<defs>${GLOW}${MOON}<radialGradient id="hfPump" cx=".4" cy=".35" r=".7"><stop offset="0" stop-color="#fdba74"/><stop offset="1" stop-color="#c2410c"/></radialGradient></defs>
    <circle cx="70" cy="44" r="30" fill="url(#hfMoon)"/><g fill="#1e1b4b" transform="translate(52 52) scale(.7)">${CAT}</g>
    ${[[160, 30, 1], [200, 18, .8], [236, 36, .9]].map(([x, y, s], i) => `<path class="hf-bob" style="animation-delay:-${i * .6}s" d="M${x} ${y}C${x - 6 * s} ${y - 6 * s} ${x - 12 * s} ${y - 4 * s} ${x - 16 * s} ${y + 2 * s}C${x - 12 * s} ${y} ${x - 10 * s} ${y + 2 * s} ${x - 8 * s} ${y + 4 * s}C${x - 6 * s} ${y + 1 * s} ${x - 3 * s} ${y + 2 * s} ${x} ${y + 4 * s}C${x + 3 * s} ${y + 2 * s} ${x + 6 * s} ${y + 1 * s} ${x + 8 * s} ${y + 4 * s}C${x + 10 * s} ${y + 2 * s} ${x + 12 * s} ${y} ${x + 16 * s} ${y + 2 * s}C${x + 12 * s} ${y - 4 * s} ${x + 6 * s} ${y - 6 * s} ${x} ${y}Z" fill="#111827"/>`).join('')}
    ${[[320, 94, 1.1], [372, 100, .85], [410, 104, .6]].map(([x, y, s]) => `<ellipse cx="${x}" cy="${y}" rx="${26 * s}" ry="${20 * s}" fill="url(#hfPump)"/><path d="M${x - 9 * s} ${y - 19 * s}C${x - 12 * s} ${y} ${x - 12 * s} ${y + 10 * s} ${x - 8 * s} ${y + 19 * s}M${x + 9 * s} ${y - 19 * s}C${x + 12 * s} ${y} ${x + 12 * s} ${y + 10 * s} ${x + 8 * s} ${y + 19 * s}" stroke="#9a3412" stroke-width="1.2" fill="none" opacity=".6"/><path d="M${x} ${y - 19 * s}C${x - 1} ${y - 26 * s} ${x + 4 * s} ${y - 28 * s} ${x + 6 * s} ${y - 27 * s}" stroke="#4d7c0f" stroke-width="${3 * s}" fill="none" stroke-linecap="round"/><path d="M${x - 12 * s} ${y - 4 * s}L${x - 6 * s} ${y - 10 * s}L${x - 2 * s} ${y - 4 * s}ZM${x + 2 * s} ${y - 4 * s}L${x + 6 * s} ${y - 10 * s}L${x + 12 * s} ${y - 4 * s}ZM${x - 12 * s} ${y + 4 * s}Q${x} ${y + 14 * s} ${x + 12 * s} ${y + 4 * s}Q${x} ${y + 9 * s} ${x - 12 * s} ${y + 4 * s}Z" fill="#fde047" class="hf-flick"/>`).join('')}`,
  lunarNY: () => `<defs>${GOLD}${GLOW}${REDL}${SOFT}</defs>${chineseLantern(60, 0, 8, 1.1, 0)}${chineseLantern(124, 0, 22, .9, 1)}${chineseLantern(380, 0, 12, 1.05, 2)}
    <g transform="translate(250 40) rotate(8)"><rect x="-20" y="-26" width="40" height="56" rx="4" fill="#dc2626"/><path d="M-20 -22L0 -6L20 -22" stroke="#fbbf24" stroke-width="2" fill="none"/><circle cy="10" r="10" fill="url(#hfGold)"/><text y="15" text-anchor="middle" font-size="13" font-weight="700" fill="#b91c1c">福</text></g>
    ${[[190, 98], [208, 104], [300, 100], [318, 106]].map(([x, y]) => `<circle cx="${x}" cy="${y}" r="8" fill="url(#hfGold)"/><rect x="${x - 2.6}" y="${y - 2.6}" width="5.2" height="5.2" fill="#b45309"/>`).join('')}
    <path d="M430 0V70" stroke="#b91c1c" stroke-width="1.4"/>${Array.from({ length: 8 }, (_, i) => `<rect x="${i % 2 ? 422 : 430}" y="${8 + i * 8}" width="9" height="5" rx="2" fill="#ef4444" transform="rotate(${i % 2 ? -20 : 20} ${430} ${10 + i * 8})"/>`).join('')}`,
  seollal: () => `<defs>${GOLD}${GLOW}</defs>${[[200, 74, '#ec4899'], [262, 80, '#3b82f6'], [324, 74, '#f59e0b']].map(([x, y, cc], i) => `<g class="hf-bob" style="animation-delay:-${i * .7}s"><path d="M${x - 22} ${y - 6}C${x - 28} ${y + 24} ${x + 28} ${y + 24} ${x + 22} ${y - 6}Z" fill="${cc}"/><path d="M${x - 22} ${y - 6}C${x - 10} ${y - 14} ${x + 10} ${y - 14} ${x + 22} ${y - 6}C${x + 8} ${y - 2} ${x - 8} ${y - 2} ${x - 22} ${y - 6}Z" fill="${cc}" opacity=".7"/><path d="M${x - 14} ${y - 8}Q${x} ${y} ${x + 14} ${y - 8}" stroke="#fde68a" stroke-width="2.4" fill="none"/><circle cx="${x}" cy="${y + 8}" r="6" fill="url(#hfGold)"/></g>`).join('')}
    <g class="hf-bob" transform="translate(70 18)"><rect width="46" height="56" rx="2" fill="#f8fafc"/><circle cx="23" cy="26" r="9" fill="#1e1b4b" opacity=".85"/><path d="M0 0L46 56M46 0L0 56" stroke="#dc2626" stroke-width="1.2"/><rect width="46" height="10" fill="#3b82f6"/><path d="M23 56C20 70 30 80 26 100" stroke="#e5e7eb" stroke-width="1" fill="none"/></g>`,
  moon: c => `<defs>${GOLD}${GLOW}${MOON}${SOFT}</defs><circle cx="330" cy="50" r="58" fill="#fef3c7" opacity=".16" filter="url(#hfSoft)"/><circle cx="330" cy="50" r="42" fill="url(#hfMoon)"/>
    <g fill="#f59e0b" opacity=".35" transform="translate(312 38)"><ellipse cx="14" cy="22" rx="12" ry="9"/><circle cx="25" cy="12" r="6"/><ellipse cx="22" cy="2" rx="2.4" ry="7" transform="rotate(-15 22 2)"/><ellipse cx="28" cy="2" rx="2.4" ry="7" transform="rotate(12 28 2)"/></g>
    ${c.rule.variant === 'songpyeon' ? [[140, 98, '#f9a8d4'], [170, 102, '#bef264'], [200, 98, '#fde68a'], [155, 88, '#f8fafc'], [185, 88, '#c4b5fd']].map(([x, y, cc]) => `<path d="M${x - 14} ${y}C${x - 14} ${y - 14} ${x + 14} ${y - 14} ${x + 14} ${y}Z" fill="${cc}"/><path d="M${x - 14} ${y}H${x + 14}" stroke="#000" stroke-opacity=".1"/>`).join('')
      : [[150, 96, 1], [196, 100, .85]].map(([x, y, s]) => `<circle cx="${x}" cy="${y}" r="${20 * s}" fill="#d97706"/><circle cx="${x}" cy="${y}" r="${15 * s}" fill="#f59e0b"/>${Array.from({ length: 12 }, (_, i) => { const a = i / 12 * Math.PI * 2; return `<circle cx="${x + Math.cos(a) * 18 * s}" cy="${y + Math.sin(a) * 18 * s}" r="${3 * s}" fill="#d97706"/>`; }).join('')}<path d="${star5(x, y, 7 * s)}" fill="#fcd34d" opacity=".8"/>`).join('')}
    ${c.rule.variant === 'songpyeon' ? '' : `<defs>${REDL}</defs>${chineseLantern(60, 0, 12, .9, 0)}`}`,
  dragonBoat: () => `<defs>${GOLD}</defs><path d="M0 100Q30 92 60 100T120 100T180 100T240 100T300 100T360 100T440 100V120H0Z" fill="#38bdf8" opacity=".5" class="hf-wave"/>
    <path d="M150 92H330L320 102H162Z" fill="#dc2626"/><path d="M330 92C344 84 350 74 344 66C356 70 358 84 346 96Z" fill="#fbbf24"/><path d="M150 92C140 86 138 80 144 76C142 84 148 88 156 92Z" fill="#fbbf24"/>${[175, 200, 225, 250, 275, 300].map(x => `<path d="M${x} 92L${x - 10} 104" stroke="#fde68a" stroke-width="2"/>`).join('')}
    ${[[70, 60], [102, 70], [390, 62]].map(([x, y]) => `<path d="M${x} ${y - 16}L${x + 16} ${y + 10}H${x - 16}Z" fill="#16a34a"/><path d="M${x - 8} ${y - 3}L${x + 8} ${y - 3}M${x - 12} ${y + 4}H${x + 12}" stroke="#fef3c7" stroke-width="1.6"/>`).join('')}`,
  lantern: c => c.rule.variant === 'chochin'
    ? `<defs>${GLOW}${SOFT}</defs>${[100, 170, 240, 310, 380].map((x, i) => `<g class="hf-swing" style="transform-origin:${x}px 0px;animation-delay:-${i * .8}s"><line x1="${x}" y1="0" x2="${x}" y2="${12 + i % 2 * 12}" stroke="#e5e7eb"/><ellipse cx="${x}" cy="${36 + i % 2 * 12}" rx="22" ry="20" fill="#fbbf24" opacity=".3" filter="url(#hfSoft)" class="hf-flick"/><rect x="${x - 15}" y="${14 + i % 2 * 12}" width="30" height="40" rx="12" fill="${i % 2 ? '#fef2f2' : '#f8fafc'}"/>${[0, 1, 2, 3].map(k => `<path d="M${x - 15} ${22 + k * 8 + i % 2 * 12}H${x + 15}" stroke="#d6d3d1" stroke-width=".8"/>`).join('')}<rect x="${x - 9}" y="${12 + i % 2 * 12}" width="18" height="4" fill="#1f2937"/><rect x="${x - 9}" y="${52 + i % 2 * 12}" width="18" height="4" fill="#1f2937"/><rect x="${x - 5}" y="${26 + i % 2 * 12}" width="10" height="14" fill="#dc2626" opacity=".7"/></g>`).join('')}`
    : `<defs>${GOLD}${GLOW}${REDL}</defs>${chineseLantern(90, 0, 10, 1, 0)}${chineseLantern(170, 0, 26, .9, 1)}${chineseLantern(300, 0, 6, 1.05, 2)}${chineseLantern(380, 0, 22, .9, 3)}`,
  sakura: () => `<defs>${GLOW}</defs><path d="M440 0C400 20 360 24 320 40C290 52 270 66 240 70M360 26C350 44 352 60 344 76M300 48C296 62 286 74 276 82" stroke="#57534e" stroke-width="4" fill="none" stroke-linecap="round"/>
    ${[[420, 10], [396, 24], [372, 22], [350, 32], [326, 40], [300, 52], [272, 62], [248, 70], [356, 46], [348, 64], [342, 78], [292, 64], [282, 78], [410, 30], [384, 12]].map(([x, y], i) => blossom(x, y, 1.15 + (i % 3) * .15, i % 4 ? '#fbcfe8' : '#f9a8d4')).join('')}`,
  koinobori: () => `<defs>${GOLD}</defs>${pole(360, 6, 118)}<circle cx="360" cy="10" r="6" fill="url(#hfGold)"/>
    ${[['#1e3a8a', 20, 1.1], ['#dc2626', 48, .95], ['#f472b6', 74, .8]].map(([cc, y, s], i) => { const A = `M362 ${y}C${330} ${y - 4} ${290} ${y + 2} ${270 - 20 * s} ${y + 4}L${258 - 20 * s} ${y - 4}L${262 - 20 * s} ${y + 10 * s}L${258 - 20 * s} ${y + 22 * s}L${270 - 20 * s} ${y + 16 * s}C${290} ${y + 20 * s} ${330} ${y + 24 * s} 362 ${y + 20 * s}Z`; return `<path d="${A}" fill="${cc}" class="hf-wave" style="animation-delay:-${i * .5}s"/><circle cx="346" cy="${y + 8 * s}" r="${5 * s}" fill="#fff"/><circle cx="346" cy="${y + 8 * s}" r="${2.6 * s}" fill="#111827"/>${[0, 1, 2, 3].map(k => `<path d="M${330 - k * 16} ${y + 2}q-6 ${8 * s} 0 ${16 * s}" stroke="#fff" stroke-width="1.2" fill="none" opacity=".6"/>`).join('')}`; }).join('')}`,
  tanabata: () => `<defs>${GLOW}</defs><path d="M320 120C318 80 324 40 340 0" stroke="#16a34a" stroke-width="5" fill="none"/>${[[326, 92, -40], [330, 64, 30], [334, 40, -30], [338, 18, 40]].map(([x, y, r]) => `<ellipse cx="${x + 20}" cy="${y}" rx="24" ry="6" fill="#22c55e" transform="rotate(${r} ${x} ${y})"/>`).join('')}
    ${[[300, 70, '#f472b6'], [352, 56, '#fde047'], [310, 30, '#60a5fa'], [360, 92, '#a78bfa'], [294, 96, '#34d399']].map(([x, y, cc], i) => `<g class="hf-swing" style="transform-origin:${x}px ${y}px;animation-delay:-${i * .6}s"><line x1="${x}" y1="${y}" x2="${x}" y2="${y + 6}" stroke="#e5e7eb"/><rect x="${x - 5}" y="${y + 6}" width="10" height="28" fill="${cc}"/></g>`).join('')}
    <path d="M0 40C80 20 160 60 260 30" stroke="#e0e7ff" stroke-width="16" opacity=".12" fill="none" filter="url(#hfGlow)"/>`,
  shogatsu: () => `<defs>${GOLD}${GLOW}${SOFT}</defs><circle cx="90" cy="110" r="44" fill="#fb923c" opacity=".35" filter="url(#hfSoft)"/><circle cx="90" cy="110" r="30" fill="#f97316"/>
    ${[[296, 30], [314, 22], [332, 36]].map(([x, top]) => `<path d="M${x - 7} 112V${top + 6}L${x + 7} ${top}V112Z" fill="#16a34a"/><path d="M${x - 7} ${top + 6}L${x + 7} ${top}" stroke="#bbf7d0" stroke-width="1.4"/><path d="M${x - 7} 80H${x + 7}" stroke="#14532d" stroke-width="1.2"/>`).join('')}
    <path d="M280 90C296 80 330 80 348 90" stroke="#14532d" stroke-width="10" fill="none" opacity=".9"/><rect x="282" y="94" width="64" height="20" rx="3" fill="#a16207"/><path d="M282 100H346M282 108H346" stroke="#713f12" stroke-width="1.6"/>
    <ellipse cx="400" cy="104" rx="26" ry="10" fill="#f8fafc"/><ellipse cx="400" cy="92" rx="20" ry="9" fill="#f8fafc"/><circle cx="400" cy="78" r="8" fill="#f97316"/><path d="M400 70L406 66" stroke="#16a34a" stroke-width="3"/><rect x="372" y="106" width="56" height="10" fill="#dc2626"/>`,
  balloons: () => `<defs>${GLOW}</defs>${[[220, 50, 15, '#f43f5e'], [256, 36, 14, '#3b82f6'], [292, 54, 16, '#fbbf24'], [326, 40, 14, '#22c55e'], [360, 56, 15, '#a855f7'], [394, 38, 13, '#f97316']].map(([x, y, r, cc], i) => balloon(x, y, r, cc, i)).join('')}`,
  kings: () => `<defs>${GOLD}${GLOW}</defs><path d="${star5(80, 34, 16, 6)}" fill="#fde047" filter="url(#hfGlow)" class="hf-pulse"/><path d="M80 50C120 60 170 70 220 70" stroke="#fde68a" stroke-width="2" opacity=".5" stroke-dasharray="2 6" fill="none"/>
    ${[[250, 82, '#dc2626'], [310, 74, '#2563eb'], [370, 82, '#16a34a']].map(([x, y, cc]) => `<path d="M${x - 24} ${y + 20}V${y - 4}L${x - 12} ${y + 6}L${x} ${y - 14}L${x + 12} ${y + 6}L${x + 24} ${y - 4}V${y + 20}Z" fill="url(#hfGold)"/><rect x="${x - 24}" y="${y + 14}" width="48" height="8" fill="#b45309"/><circle cx="${x}" cy="${y + 8}" r="4" fill="${cc}"/><circle cx="${x - 14}" cy="${y + 10}" r="2.6" fill="${cc}"/><circle cx="${x + 14}" cy="${y + 10}" r="2.6" fill="${cc}"/>`).join('')}`,
  befana: () => `<defs>${GOLD}${GLOW}</defs><path d="${star5(90, 36, 14, 6)}" fill="#fde047" filter="url(#hfGlow)" class="hf-pulse"/>
    ${[[280, 20, '#dc2626'], [340, 26, '#16a34a']].map(([x, y, cc]) => `<path d="M${x} ${y}H${x + 30}V${y + 50}C${x + 30} ${y + 70} ${x + 10} ${y + 78} ${x - 14} ${y + 72}C${x - 26} ${y + 68} ${x - 20} ${y + 54} ${x - 6} ${y + 54}H${x}Z" fill="${cc}"/><rect x="${x - 4}" y="${y - 6}" width="38" height="12" rx="3" fill="#f8fafc"/><path d="M${x + 6} ${y - 6}C${x + 4} ${y - 18} ${x + 18} ${y - 20} ${x + 22} ${y - 8}" fill="#fbbf24"/>`).join('')}`,
  carnival: () => `<defs>${GOLD}${GLOW}</defs><path d="M250 50C270 34 300 40 314 52C328 40 358 34 378 50C384 70 370 86 346 84C332 82 322 74 314 66C306 74 296 82 282 84C258 86 244 70 250 50Z" fill="#a855f7"/><path d="M250 50C270 34 300 40 314 52C328 40 358 34 378 50" stroke="url(#hfGold)" stroke-width="3" fill="none"/>
    <ellipse cx="282" cy="60" rx="12" ry="7" fill="#1e1b4b"/><ellipse cx="346" cy="60" rx="12" ry="7" fill="#1e1b4b"/><path d="M378 50C392 30 400 14 420 8M384 46C404 36 414 26 434 24" stroke="#f472b6" stroke-width="3" fill="none"/>${[[150, 30, '#22c55e'], [180, 60, '#f43f5e'], [120, 80, '#3b82f6']].map(([x, y, cc]) => `<path d="M${x} ${y}c10 -10 20 10 30 0s20 10 30 0" stroke="${cc}" stroke-width="2.4" fill="none"/>`).join('')}`,
  maslenitsa: () => `<defs>${GOLD}${GLOW}${SOFT}</defs><circle cx="90" cy="46" r="40" fill="#fde047" opacity=".25" filter="url(#hfSoft)"/><circle cx="90" cy="46" r="26" fill="url(#hfGold)" class="hf-pulse"/>${Array.from({ length: 12 }, (_, i) => { const a = i / 12 * Math.PI * 2; return `<path d="M${90 + Math.cos(a) * 32} ${46 + Math.sin(a) * 32}L${90 + Math.cos(a) * 42} ${46 + Math.sin(a) * 42}" stroke="#fcd34d" stroke-width="3" stroke-linecap="round"/>`; }).join('')}
    ${Array.from({ length: 7 }, (_, i) => `<ellipse cx="320" cy="${104 - i * 6}" rx="${46 - i}" ry="8" fill="${i % 2 ? '#f59e0b' : '#fbbf24'}"/><ellipse cx="320" cy="${102 - i * 6}" rx="${40 - i}" ry="5" fill="#fde68a" opacity=".5"/>`).join('')}<path d="M300 60C310 50 330 50 340 60L336 66H304Z" fill="#f8fafc"/><path d="M296 112H344" stroke="#e2e8f0" stroke-width="4"/>`,
  nowruz: () => `<defs>${GLOW}${SOFT}</defs><ellipse cx="200" cy="110" rx="34" ry="8" fill="#e2e8f0"/><path d="M168 108C170 96 180 90 200 90C220 90 230 96 232 108Z" fill="#a16207"/>${Array.from({ length: 30 }, (_, i) => `<path d="M${172 + i * 2} 92L${170 + i * 2 + (i % 3)} ${56 + (i * 13 % 22)}" stroke="${i % 2 ? '#22c55e' : '#4ade80'}" stroke-width="1.6"/>`).join('')}<path d="M176 76Q200 86 224 76" stroke="#dc2626" stroke-width="3" fill="none"/>
    <ellipse cx="296" cy="88" rx="30" ry="26" fill="#bae6fd" opacity=".55"/><ellipse cx="296" cy="66" rx="22" ry="5" fill="#e0f2fe" opacity=".8"/><g class="hf-bob"><path d="M290 90C296 82 306 84 308 90C306 96 296 98 290 90L282 84L284 90L282 96Z" fill="#f97316"/></g>
    ${egg(358, 104, .8, '#fde68a', '#dc2626', 0)}${egg(378, 106, .7, '#bbf7d0', '#2563eb', 1)}${egg(396, 104, .8, '#fbcfe8', '#7c3aed', 2)}
    <path d="M120 112V60" stroke="#16a34a" stroke-width="3"/>${Array.from({ length: 10 }, (_, i) => `<circle cx="${116 + (i % 3) * 4}" cy="${62 + i * 4}" r="4" fill="#a78bfa"/>`).join('')}${[[60, 50], [90, 30], [40, 80]].map(([x, y]) => blossom(x, y, 1.2, '#fbcfe8')).join('')}`,
  yalda: () => `<defs>${GLOW}${MOON}${SOFT}</defs><circle cx="70" cy="40" r="24" fill="url(#hfMoon)"/><ellipse cx="270" cy="112" rx="160" ry="8" fill="#7f1d1d" opacity=".5"/>
    <path d="M200 112C176 112 166 96 170 80C174 66 188 58 204 60C210 54 222 54 226 60C242 60 252 74 250 88C248 104 232 112 210 112Z" fill="#b91c1c"/><path d="M204 60L208 50L212 58L216 48L220 60" fill="#7f1d1d"/><path d="M180 92C188 100 206 100 214 92" stroke="#fca5a5" stroke-width="1.2" fill="none" opacity=".6"/>
    <path d="M290 112A46 46 0 0 1 382 112Z" fill="#16a34a"/><path d="M296 112A40 40 0 0 1 376 112Z" fill="#f8fafc"/><path d="M300 112A36 36 0 0 1 372 112Z" fill="#ef4444"/>${Array.from({ length: 9 }, (_, i) => `<ellipse cx="${314 + i * 5.4}" cy="${102 - Math.sin(i / 8 * Math.PI) * 14}" rx="1.4" ry="2.4" fill="#111827"/>`).join('')}
    <rect x="404" y="70" width="12" height="42" rx="2" fill="#fef3c7"/><ellipse cx="410" cy="56" rx="10" ry="14" fill="#fbbf24" opacity=".35" filter="url(#hfSoft)"/><path d="M410 52C414 58 413 66 410 68C407 66 406 58 410 52Z" fill="#fde047" class="hf-flame"/>`,
};

// ===== Hareket katmanı =====
function fxHTML(kinds) {
  let o = '';
  for (const k of kinds) {
    if (k === 'snow') for (let i = 0; i < 46; i++) { const s = 2 + rnd() * 4.2; o += `<i class="hf-snow" style="left:${(rnd() * 100).toFixed(1)}%;width:${s.toFixed(1)}px;height:${s.toFixed(1)}px;opacity:${(.45 + rnd() * .5).toFixed(2)};animation-duration:${(8 + rnd() * 9).toFixed(1)}s,${(3 + rnd() * 3).toFixed(1)}s;animation-delay:-${(rnd() * 16).toFixed(1)}s,-${(rnd() * 4).toFixed(1)}s"></i>`; }
    if (k === 'stars') for (let i = 0; i < 26; i++) o += `<i class="hf-star" style="left:${(rnd() * 100).toFixed(1)}%;top:${(rnd() * 80).toFixed(1)}%;animation-delay:-${(rnd() * 4).toFixed(1)}s;transform:scale(${(.5 + rnd() * .9).toFixed(2)})"></i>`;
    if (k === 'confetti') { const C = ['#f43f5e', '#fbbf24', '#22c55e', '#38bdf8', '#a78bfa', '#fb923c', '#f8fafc']; for (let i = 0; i < 36; i++) o += `<i class="hf-conf" style="left:${(rnd() * 100).toFixed(1)}%;background:${C[i % C.length]};animation-duration:${(6 + rnd() * 6).toFixed(1)}s;animation-delay:-${(rnd() * 12).toFixed(1)}s;--r:${Math.round(rnd() * 720 - 360)}deg"></i>`; }
    if (k === 'petals') for (let i = 0; i < 24; i++) o += `<i class="hf-petal" style="left:${(rnd() * 100).toFixed(1)}%;animation-duration:${(9 + rnd() * 8).toFixed(1)}s,${(2.6 + rnd() * 2).toFixed(1)}s;animation-delay:-${(rnd() * 16).toFixed(1)}s,-${(rnd() * 3).toFixed(1)}s"></i>`;
    if (k === 'hearts') for (let i = 0; i < 16; i++) o += `<i class="hf-heart" style="left:${(rnd() * 100).toFixed(1)}%;width:${(10 + rnd() * 10).toFixed(0)}px;animation-duration:${(7 + rnd() * 6).toFixed(1)}s;animation-delay:-${(rnd() * 12).toFixed(1)}s"><svg viewBox="-12 -12 24 24">${heart(0, 0, .8, ['#fb7185', '#f472b6', '#fda4af'][i % 3])}</svg></i>`;
    if (k === 'paws') for (let i = 0; i < 9; i++) o += `<i class="hf-paw" style="left:${(4 + i * 11 + rnd() * 4).toFixed(1)}%;top:${(18 + (i % 3) * 24 + rnd() * 6).toFixed(1)}%;animation-delay:${(i * .45).toFixed(2)}s"><svg viewBox="-12 -12 24 24">${paw(0, 0, 1, '#fff', 90 + Math.round(rnd() * 40 - 20))}</svg></i>`;
    if (k === 'candy') { const C = ['#ef4444', '#22c55e', '#3b82f6', '#ec4899', '#f59e0b', '#a855f7']; for (let i = 0; i < 12; i++) o += `<i class="hf-candy" style="left:${(rnd() * 100).toFixed(1)}%;animation-duration:${(9 + rnd() * 7).toFixed(1)}s;animation-delay:-${(rnd() * 14).toFixed(1)}s;--r:${Math.round(rnd() * 540 - 270)}deg"><svg viewBox="-20 -10 40 20">${candy(0, 0, 8, C[i % C.length], 0)}</svg></i>`; }
    if (k === 'fireworks') { const C = ['#fde047', '#f472b6', '#38bdf8', '#4ade80', '#fb923c', '#f8fafc']; for (let b = 0; b < 5; b++) { const c = C[b % C.length]; o += `<span class="hf-fw" style="left:${(12 + b * 19 + rnd() * 6).toFixed(1)}%;top:${(14 + rnd() * 30).toFixed(1)}%;animation-delay:-${(b * .9).toFixed(1)}s;color:${c}">${Array.from({ length: 14 }, (_, i) => `<i style="--a:${i * 360 / 14}deg"></i>`).join('')}</span>`; } }
  }
  return o;
}

// ===== Yerleştirme =====
let manifest = null;
async function art(theme) {
  try { if (manifest === null) { const r = await fetch('/festive/manifest.json?v=1', { credentials: 'same-origin' }); manifest = r.ok ? await r.json() : {}; } } catch { manifest = {}; }
  const f = manifest && manifest[theme.id];
  if (f && /^[\w.-]+\.(webp|png|svg|jpg)$/i.test(f)) return `<img src="/festive/${f}" alt="" width="440" height="120" decoding="async">`;
  seed = 7;
  const fn = ART[theme.art]; return fn ? `<svg viewBox="0 0 440 120" preserveAspectRatio="xMidYMax meet" aria-hidden="true" focusable="false">${fn({ rule: theme.rule, ctx: theme.ctx })}</svg>` : '';
}
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const hideKey = (scope, t) => `vz-fest-hide:${scope}:${t.id}:${t.ctx.start}`;

// hero: .hn-hero; opts: {today, scope, lang?}
export async function mountFestive(hero, opts = {}) {
  if (!hero || hero.querySelector('.hn-fest')) return null;
  const today = (window.__vzFestDate || opts.today || new Date().toISOString().slice(0, 10)).slice(0, 10), lang = opts.lang || langOf();
  const t = pickTheme(today, lang); if (!t) return null;
  let off = false; try { off = !!localStorage.getItem(hideKey(opts.scope || '', t)); } catch { }
  if (off) { miniFestive(hero, t, lang, opts); return t; }
  hero.querySelector('.hf-mini')?.remove();
  const svg = await art(t); if (!hero.isConnected || hero.querySelector('.hn-fest')) return null;
  seed = 11 + today.length; const fx = fxHTML(t.fx);
  const rtl = lang === 'fa';
  hero.classList.add('hf-on', 'hf-' + t.kind); hero.dataset.festId = t.id;
  hero.insertAdjacentHTML('afterbegin', `<div class="hf-fx" aria-hidden="true">${fx}${t.art === 'newyear' ? `<span class="hf-fly"><svg viewBox="0 0 120 40" fill="#fde68a" color="#fde68a"><g transform="translate(0 12)">${SLEIGH}</g><g transform="translate(44 4)">${REINDEER}</g><g transform="translate(80 0)">${REINDEER}</g></svg></span>` : ''}</div>`);
  hero.insertAdjacentHTML('beforeend', `<section class="hn-fest" data-fest="${esc(t.id)}" data-ui-preserve lang="${lang}"${rtl ? ' dir="rtl"' : ''} aria-label="${esc(t.title)}">
    <div class="hf-msg"><strong class="hf-title">${esc(t.title)}</strong><p>${esc(t.msg)}</p>${t.tag ? `<span class="hf-tag">${esc(t.tag)}</span>` : ''}</div>
    <div class="hf-art">${svg}</div><button type="button" class="hf-x" data-hf-hide title="${esc(CLOSE[lang] || CLOSE.en)}" aria-label="${esc(CLOSE[lang] || CLOSE.en)}">−</button></section>`);
  hero.querySelector('[data-hf-hide]')?.addEventListener('click', () => {
    try { localStorage.setItem(hideKey(opts.scope || '', t), '1'); } catch { }
    hero.querySelector('.hn-fest')?.remove(); hero.querySelector('.hf-fx')?.remove(); hero.classList.remove('hf-on', 'hf-' + t.kind);
    miniFestive(hero, t, lang, opts)?.querySelector('button')?.focus({ preventScroll: true });
  });
  return t;
}

// Küçültülen tema: Klinik Nabzı içinde küçük "+ tema adı" düğmesi; tıklanınca tema yeniden açılır.
function miniFestive(hero, t, lang, opts) {
  if (!hero.isConnected) return null;
  if (hero.querySelector('.hf-mini')) return hero.querySelector('.hf-mini');
  const rtl = lang === 'fa', label = OPEN[lang] || OPEN.en;
  hero.insertAdjacentHTML('beforeend', `<div class="hf-mini" data-ui-preserve lang="${lang}"${rtl ? ' dir="rtl"' : ''}><button type="button" data-hf-show title="${esc(label)}" aria-label="${esc(label)}: ${esc(t.title)}"><span aria-hidden="true">+</span>${esc(t.title)}</button></div>`);
  const box = hero.querySelector('.hf-mini');
  box.querySelector('[data-hf-show]').addEventListener('click', async () => {
    try { localStorage.removeItem(hideKey(opts.scope || '', t)); } catch { }
    box.remove();
    await mountFestive(hero, opts);
    hero.querySelector('[data-hf-hide]')?.focus({ preventScroll: true });
  });
  return box;
}
