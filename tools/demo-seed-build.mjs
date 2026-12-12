// Demo örnek veri şablonu üretici: uygulamanın kendi kayıt modeliyle (public/model.js → propose) sentetik bir klinik
// oluşturur; stok, bakiye, tahsilat ve otomatik takipler uygulamadaki gibi hesaplanır. Çıktı src/data/demo-seed.json:
// tarihler BASE gününe göredir; sunucu (src/DemoSeed.php) her demoya eklerken tüm tarihleri bugüne kaydırır.
// Tüm kişi, telefon ve hayvan bilgileri kurgusaldır. Telefonlar 0500 000 0xxx (tahsis edilmemiş blok; sunucu bu numaralara mesajı kuyruğa almaz). Çalıştırma: node tools/demo-seed-build.mjs
import {empty, propose, addDays} from '../public/model.js';
import {writeFile, mkdir} from 'node:fs/promises';

const BASE = '2026-01-15';
const d = n => addDays(BASE, n);
const iso = (n, hm = '09:00') => d(n) + 'T' + hm + ':00.000Z';
const H1 = 'Vet. Hek. Elif Aydın', H2 = 'Vet. Hek. Can Öztürk', H3 = 'Vet. Hek. Zeynep Kara', T1 = 'Vet. Tekn. Burak Şahin';
let state = empty();
let n = 0;
const add = (type, row, prior = null) => {
  row = {branch: 'merkez', createdAt: iso(0, String(8 + (n++ % 9)).padStart(2, '0') + ':' + String((n * 7) % 60).padStart(2, '0')), ...row};
  if (prior) row = {...prior, ...row};
  state = propose(state, type, row, prior, BASE);
  return row.id;
};
const find = (type, id) => state[type].find(r => r.id === id);

// Personel adları (takvim / hekim seçimi)
[[H1, 'Veteriner Hekim'], [H2, 'Veteriner Hekim'], [H3, 'Veteriner Hekim'], [T1, 'Resepsiyon']].forEach(([name, role], i) =>
  add('users', {id: 'demo-u' + (i + 1), name, email: 'personel' + (i + 1) + '@ornek-klinik.invalid', role}));

// Hasta sahipleri (kurgusal)
const owners = [
  ['Ayşe Yıldırım', 'Odunpazarı'], ['Mehmet Demirtaş', 'Tepebaşı'], ['Selin Aksoy', 'Odunpazarı'], ['Burak Çelik', 'Tepebaşı'], ['Gamze Koç', 'Odunpazarı'],
  ['Emre Polat', 'Tepebaşı'], ['Derya Kurt', 'Odunpazarı'], ['Kaan Erdem', 'Tepebaşı'], ['Nazlı Şen', 'Odunpazarı'], ['Onur Tekin', 'Tepebaşı'],
];
owners.forEach(([name, district], i) => add('clients', {
  id: 'demo-c' + String(i + 1).padStart(2, '0'), name, phone: '05000000' + String(101 + i).padStart(3, '0'), email: 'sahip' + (i + 1) + '@ornek.invalid',
  city: 'Eskişehir', district, kind: 'Klinik müşterisi', group: i < 3 ? 'Düzenli' : 'Yeni', source: ['Tavsiye', 'Google', 'Instagram', 'Web sitesi'][i % 4],
  sms: 'Var', whatsapp: 'Var', emailPermission: i % 2 ? 'Var' : 'Yok', notifications: 'Var', registered: d(-120 + i * 9),
  ...(i === 5 ? {warning: 'Ödemelerde gecikme olabiliyor; tahsilatı kontrol edin.'} : {}),
}));

// Hastalar: kronik hastalıklı, alerjili, gebe kedi ve köpek, egzotik
const P = [
  ['p01', 'Pamuk', 'Kedi', 'British Shorthair', 'Dişi', '2019-04-10', '5.4', 'c01', {neutered: 'Evet', chronic: 'Diyabet (insülin bağımlı)', color: 'Gri'}],
  ['p02', 'Duman', 'Kedi', 'Tekir', 'Erkek', '2014-06-02', '3.9', 'c02', {neutered: 'Evet', chronic: 'Kronik böbrek hastalığı (IRIS evre 2)', warning: 'Taşıma çantasında çok stresli; havlu ile tutun.', color: 'Tekir'}],
  ['p03', 'Tarçın', 'Köpek', 'Golden Retriever', 'Erkek', '2018-09-15', '31.5', 'c03', {neutered: 'Hayır', allergies: 'Penisilin', color: 'Altın sarısı'}],
  ['p04', 'Lokum', 'Kedi', 'Scottish Fold', 'Dişi', '2022-03-20', '3.6', 'c04', {neutered: 'Hayır', notes: 'Gebe; doğum takibi açık.', color: 'Krem'}],
  ['p05', 'Bella', 'Köpek', 'Labrador Retriever', 'Dişi', '2021-07-08', '27.0', 'c05', {neutered: 'Hayır', notes: 'Gebe; doğum takibi açık.', color: 'Siyah'}],
  ['p06', 'Karabaş', 'Köpek', 'Kangal', 'Erkek', '2016-01-30', '52.0', 'c06', {neutered: 'Hayır', chronic: 'Dilate kardiyomiyopati', warning: 'Isırabilir; muayenede ağızlık gerekli.', temperament: 'Saldırgan'}],
  ['p07', 'Mia', 'Kedi', 'Van', 'Dişi', '2020-11-11', '3.1', 'c07', {neutered: 'Evet', notes: 'Pnömoni nedeniyle yoğun bakımda.', color: 'Beyaz'}],
  ['p08', 'Boncuk', 'Köpek', 'Pomeranian', 'Erkek', '2017-05-05', '3.8', 'c08', {neutered: 'Evet', color: 'Turuncu'}],
  ['p09', 'Zeytin', 'Tavşan', 'Hollanda Lop', 'Dişi', '2023-02-14', '1.9', 'c09', {neutered: 'Hayır'}],
  ['p10', 'Limon', 'Kuş', 'Muhabbet kuşu', 'Erkek', '2024-04-01', '0.035', 'c10', {}],
  ['p11', 'Fındık', 'Köpek', 'Beagle', 'Erkek', '2019-12-24', '14.2', 'c01', {neutered: 'Evet', allergies: 'Tavuk proteini', chronic: 'Atopik dermatit'}],
  ['p12', 'Şeker', 'Kedi', 'Ankara', 'Dişi', '2025-03-01', '3.0', 'c03', {neutered: 'Hayır', color: 'Beyaz'}],
];
P.forEach(([id, name, species, breed, sex, birth, weight, owner, extra], i) => add('patients', {
  id: 'demo-' + id, name, species, breed, sex, birth, birthAccuracy: 'Kesin', weight, owner: 'demo-' + owner,
  chip: species === 'Kedi' || species === 'Köpek' ? '9000000001' + String(10000 + i * 211).slice(-5) : '', status: 'Aktif', registered: d(-118 + i * 8), ...extra,
}));

// Ürünler ve hizmetler
const products = [
  ['pr01', 'Karma aşı (kedi)', 'Aşı', 650, 420, 24, 5, 210], ['pr02', 'Karma aşı (köpek)', 'Aşı', 750, 480, 7, 5, 180], ['pr03', 'Kuduz aşısı', 'Aşı', 450, 260, 30, 6, 300],
  ['pr04', 'Amoksisilin-klavulanat 250 mg (10 tb)', 'İlaç', 180, 95, 40, 8, 400], ['pr05', 'Meloksikam 1,5 mg/ml süspansiyon', 'İlaç', 320, 190, 12, 4, 20],
  ['pr06', 'Maropitant enjeksiyon 10 mg/ml', 'İlaç', 540, 330, 6, 2, 260], ['pr07', 'İnsülin glarjin kalem', 'İlaç', 1450, 1000, 6, 2, 150],
  ['pr08', 'Böbrek diyeti kedi maması 2 kg', 'Mama', 1250, 850, 12, 3, 330], ['pr09', 'Steril gazlı bez (100 adet)', 'Sarf', 90, 45, 12, 10, 700],
  ['pr10', 'İç-dış parazit damlası', 'Ürün', 480, 290, 20, 5, 365],
];
products.forEach(([id, name, category, price, , stock, min, exp], i) => add('products', {
  id: 'demo-' + id, name, category, sku: 'DMO-' + String(i + 1).padStart(3, '0'), barcode: '869000000' + String(1000 + i), price: String(price), vat: '20', taxMode: 'KDV Dahil',
  unit: 'Adet', track: 'Evet', stock: String(stock), min: String(min), brand: 'Örnek', expiry: d(exp),
}));
const services = [
  ['sv01', 'Genel muayene', 600], ['sv02', 'Check-up paketi', 2400], ['sv03', 'Tıraş ve bakım', 900], ['sv04', 'MR çekimi', 6500], ['sv05', 'EKO (ekokardiyografi)', 2200],
  ['sv06', 'Röntgen', 900], ['sv07', 'Hemogram', 450], ['sv08', 'Biyokimya paneli', 950], ['sv09', 'Kısırlaştırma operasyonu', 5500], ['sv10', 'Diş taşı temizliği', 2800],
];
services.forEach(([id, name, price], i) => add('products', {
  id: 'demo-' + id, name, category: 'Hizmet', sku: 'HZM-D' + String(i + 1).padStart(2, '0'), price: String(price), vat: '20', taxMode: 'KDV Dahil', unit: 'Seans', track: 'Hayır', stock: '0', min: '0',
}));

// Tedarikçiler, alışlar, ödemeler
[['su1', 'Anadolu Veteriner Ecza Deposu'], ['su2', 'Örnek Mama Dağıtım'], ['su3', 'Medikal Sarf Tedarik']].forEach(([id, name], i) =>
  add('suppliers', {id: 'demo-' + id, name, phone: '0222000000' + i, email: 'tedarik' + (i + 1) + '@ornek.invalid'}));
const buys = [['pu01', 'su1', 'pr01', 10, -40], ['pu02', 'su1', 'pr02', 6, -38], ['pu03', 'su1', 'pr03', 12, -35], ['pu04', 'su1', 'pr04', 20, -30], ['pu05', 'su1', 'pr05', 6, -25],
  ['pu06', 'su1', 'pr06', 4, -20], ['pu07', 'su1', 'pr07', 3, -18], ['pu08', 'su2', 'pr08', 8, -14], ['pu09', 'su3', 'pr09', 10, -10], ['pu10', 'su1', 'pr10', 10, -6]];
buys.forEach(([id, su, pr, qty, day], i) => {
  const cost = products.find(p => p[0] === pr)[4];
  add('purchases', {id: 'demo-' + id, supplier: 'demo-' + su, product: 'demo-' + pr, date: d(day), quantity: String(qty), amount: String(cost * qty), invoice: 'ALS-2026-' + String(101 + i), clinician: T1, expiry: d(200 + i * 10), serial: 'LOT' + (4401 + i)});
});
[['pay01', 'pu01', -38, 'Havale', 1], ['pay02', 'pu02', -35, 'Havale', 1], ['pay03', 'pu03', -30, 'Havale', 1], ['pay04', 'pu04', -24, 'Nakit', 1], ['pay05', 'pu05', -22, 'Havale', 1],
  ['pay06', 'pu06', -18, 'Kart', 1], ['pay07', 'pu07', -15, 'Havale', .5], ['pay08', 'pu08', -12, 'Kart', 1], ['pay09', 'pu09', -8, 'Nakit', 1], ['pay10', 'pu10', -4, 'Havale', .5]].forEach(([id, pu, day, method, part]) =>
  add('payments', {id: 'demo-' + id, purchase: 'demo-' + pu, date: d(day), amount: String(Math.round(Number(find('purchases', 'demo-' + pu).amount) * part)), method}));

// Satışlar (hizmet + ürün), kısmi ödemeli satışlar borç bırakır
const line = (id, quantity = 1) => { const p = find('products', 'demo-' + id); return {product: p.id, name: p.name, quantity: String(quantity), price: p.price, vat: '20', taxMode: 'KDV Dahil'}; };
const sales = [
  ['sa01', 'c02', 'p02', -28, [['sv01'], ['sv08'], ['pr08', 2]], 'all', 'Kart', H1, 'Böbrek kontrolü'],
  ['sa02', 'c01', 'p01', -25, [['sv02'], ['pr07', 1]], 'all', 'Kart', H1, 'Diyabet check-up'],
  ['sa03', 'c03', 'p03', -20, [['sv01'], ['sv06'], ['pr04', 1]], 1500, 'Nakit', H1, 'Topallık muayenesi'],
  ['sa04', 'c08', 'p08', -16, [['sv03']], 'all', 'Nakit', T1, 'Tıraş'],
  ['sa05', 'c06', 'p06', -14, [['sv05'], ['sv01']], 1000, 'Kart', H3, 'Kardiyoloji kontrolü'],
  ['sa06', 'c07', 'p07', -2, [['sv01'], ['sv06'], ['sv07'], ['pr06', 1]], 2000, 'Kart', H1, 'Solunum güçlüğü · yatış'],
  ['sa07', 'c04', 'p04', -9, [['sv01'], ['pr01', 1]], 'all', 'Havale', H1, 'Gebelik kontrolü'],
  ['sa08', 'c11'.replace('c11', 'c01'), 'p11', -6, [['sv01'], ['pr10', 1], ['pr05', 1]], 'all', 'Kart', H1, 'Kaşıntı · dermatit'],
  ['sa09', 'c03', 'p03', -4, [['sv04']], 3500, 'Kart', H3, 'Lomber MR'],
  ['sa10', 'c09', 'p09', -1, [['sv01'], ['pr03', 1]], 'all', 'Nakit', H1, 'Genel muayene'],
];
sales.forEach(([id, c, p, day, items, paid, method, clinician, detail]) => {
  const rows = items.map(([pid, q]) => line(pid, q || 1));
  const total = rows.reduce((s, r) => s + Number(r.price) * Number(r.quantity), 0);
  add('sales', {id: 'demo-' + id, client: 'demo-' + c, patient: 'demo-' + p, date: d(day), items: JSON.stringify(rows), paid: String(paid === 'all' ? Math.round(total * 0.6) : paid), method, clinician, detail, invoice: ''});
});
// 10 tahsilat: açık bakiyelerin bir kısmı kapanır, bir kısmı borç olarak kalır (borç hatırlatma ve alacak raporu için)
[['co01', 'sa01', -20, 'Nakit', 1], ['co02', 'sa02', -18, 'Kart', 1], ['co03', 'sa03', -12, 'Nakit', .5], ['co04', 'sa04', -10, 'Kart', 1], ['co05', 'sa05', -7, 'Kart', .5],
  ['co06', 'sa07', -5, 'Havale', 1], ['co07', 'sa08', -3, 'Kart', .5], ['co08', 'sa09', -1, 'Havale', .4], ['co09', 'sa10', 0, 'Nakit', 1], ['co10', 'sa06', 0, 'Kart', .3]].forEach(([id, sale, day, method, part]) => {
  const s = find('sales', 'demo-' + sale), paidSoFar = state.collections.filter(c => c.sale === s.id).reduce((a, c) => a + Number(c.amount), 0);
  const open = Number(s.amount) - Number(s.paid || 0) - paidSoFar;
  add('collections', {id: 'demo-' + id, sale: s.id, date: d(day), amount: String(Math.max(1, Math.round(open * part))), method, notes: part < 1 ? 'Kısmi ödeme' : 'Kalan bakiye'});
});
[['ex1', -30, 'Gider', 'Kira (Ocak)', 18000, 'Havale'], ['ex2', -28, 'Gider', 'Elektrik faturası', 2450, 'Havale'], ['ex3', -21, 'Gider', 'Su ve doğalgaz', 1680, 'Havale'],
  ['ex4', -15, 'Gider', 'Temizlik malzemesi', 740, 'Nakit'], ['ex5', -10, 'Gider', 'Personel yemek', 3200, 'Kart'], ['ex6', -5, 'Gelir', 'Pet otel konaklama (nakit)', 1800, 'Nakit'],
  ['ex7', -3, 'Gider', 'Kargo ve kurye', 380, 'Nakit'], ['ex8', -1, 'Gelir', 'Eğitim semineri katılımı', 1200, 'Havale'],
  ['ex9', -2, 'Gider', 'Muhasebe hizmeti', 2500, 'Havale'], ['ex10', 0, 'Gider', 'Kırtasiye', 260, 'Nakit']].forEach(([id, day, type, detail, amount, method]) =>
  add('expenses', {id: 'demo-' + id, date: d(day), type, detail, amount: String(amount), method}));

// Randevular: birkaç hekim; muayene, check-up, tıraş, MR, EKO, ameliyat, aşı
const appts = [
  ['ap01', 0, '09:30', '10:00', 'c02', 'p02', 'Kontrol muayenesi (böbrek)', H1, 'Tamamlandı'],
  ['ap02', 0, '10:30', '11:30', 'c03', 'p03', 'Check-up paketi', H1, 'Muayenede'],
  ['ap03', 0, '11:30', '12:30', 'c08', 'p08', 'Tıraş ve bakım', T1, 'Onaylandı'],
  ['ap04', 0, '13:00', '13:45', 'c06', 'p06', 'EKO (ekokardiyografi)', H3, 'Planlandı'],
  ['ap05', 0, '14:00', '15:00', 'c01', 'p11', 'MR çekimi', H3, 'Planlandı'],
  ['ap06', 0, '15:30', '17:00', 'c03', 'p12', 'Ameliyat · kısırlaştırma', H2, 'Planlandı'],
  ['ap07', 0, '16:30', '16:50', 'c01', 'p01', 'Aşı uygulaması', H1, 'Bekliyor'],
  ['ap08', 1, '10:00', '10:30', 'c04', 'p04', 'Gebelik kontrolü (ultrason)', H3, 'Onaylandı'],
  ['ap09', 1, '11:00', '12:30', 'c08', 'p08', 'Diş taşı temizliği', H2, 'Planlandı'],
  ['ap10', 1, '14:00', '14:45', 'c09', 'p09', 'Check-up paketi', H1, 'Planlandı'],
  ['ap11', 2, '09:30', '10:30', 'c06', 'p06', 'MR çekimi', H3, 'Planlandı'],
  ['ap12', 2, '12:00', '13:00', 'c01', 'p11', 'Tıraş ve bakım', T1, 'Planlandı'],
  ['ap13', 3, '15:00', '15:30', 'c05', 'p05', 'Gebelik kontrolü (röntgen)', H3, 'Planlandı'],
  ['ap14', -3, '11:00', '11:30', 'c07', 'p07', 'Genel muayene', H1, 'Gelmedi'],
  ['ap15', -7, '10:00', '10:30', 'c02', 'p02', 'Kontrol muayenesi', H1, 'Tamamlandı'],
];
appts.forEach(([id, day, time, endTime, c, p, service, clinician, status]) => add('appointments', {id: 'demo-' + id, date: d(day), time, endTime, client: 'demo-' + c, patient: 'demo-' + p, service, clinician, status}));

// Muayeneler (SOAP)
const exams = [
  ['e01', 'p02', -28, 'Böbrek kontrolü', H1, '3.9', '38.3', 'Poliüri, polidipsi, iştahta azalma', 'Hafif dehidrasyon, böbrekler küçük ve düzensiz', 'Kronik böbrek hastalığı IRIS evre 2', '5/9 İdeal', 'Normal', '2', 'Kronik böbrek hastalığı\nHipertansiyon riski', 'Kronik böbrek hastalığı\nHipertiroidi\nDiyabet', 'Böbrek diyeti, sıvı desteği, 30 gün sonra kreatinin/SDMA'],
  ['e02', 'p01', -25, 'Diyabet check-up', H1, '5.4', '38.6', 'Su tüketimi arttı', 'Genel durum iyi, kas kaybı hafif', 'Diyabet · insülin dozu ayarlanacak', '7/9 Kilolu', 'Hafif kas kaybı', '1', 'Diabetes mellitus\nObezite', 'Diabetes mellitus\nAkromegali', 'İnsülin 2 IU 2x1, glukoz eğrisi 1 hafta sonra'],
  ['e03', 'p03', -20, 'Sol arka bacak topallık', H1, '31.5', '38.7', 'Sol arka bacakta topallık, merdiven çıkamıyor', 'Sol diz çekmece testi şüpheli', 'Kranial çapraz bağ yırtığı şüphesi', '6/9 Kilolu', 'Normal', '5', 'Topallık\nKilo fazlası', 'Çapraz bağ yırtığı\nKalça displazisi\nPatella lüksasyonu', 'Röntgen, NSAİİ (penisilin alerjisi var), 10 gün kafes istirahati'],
  ['e04', 'p06', -14, 'Kardiyoloji kontrolü', H3, '52.0', '38.5', 'Egzersiz intoleransı, öksürük', 'Sistolik üfürüm 3/6, aritmi', 'Dilate kardiyomiyopati, kompanse', '5/9 İdeal', 'Normal', '2', 'Dilate kardiyomiyopati', 'DKM\nMitral yetmezlik', 'Pimobendan, 3 ay sonra EKO kontrolü'],
  ['e05', 'p07', -2, 'Solunum güçlüğü', H1, '3.1', '40.1', 'Hızlı solunum, iştahsızlık 2 gündür', 'Akciğerde krepitasyon, mukozalar soluk', 'Bronkopnömoni', '4/9 İdeal', 'Normal', '6', 'Bronkopnömoni\nDehidrasyon', 'Bronkopnömoni\nAstım\nPlevral efüzyon', 'Yatış, oksijen, IV sıvı, antibiyotik, yoğun bakım takibi'],
  ['e06', 'p04', -9, 'Gebelik kontrolü', H1, '3.6', '38.4', 'Kilo artışı, iştah artmış', 'Abdomen gergin, meme bezleri belirgin', 'Gebelik ~4. hafta', '5/9 İdeal', 'Normal', '0', 'Gebelik', '', 'Ultrason kontrolü, gebelik maması'],
  ['e07', 'p11', -6, 'Kaşıntı ve kızarıklık', H1, '14.2', '38.6', 'Patilerde yalama, kulaklarda kaşıntı', 'Interdigital eritem, otitis eksterna', 'Atopik dermatit alevlenmesi', '5/9 İdeal', 'Normal', '3', 'Atopik dermatit\nOtitis eksterna', 'Atopi\nGıda alerjisi\nPire alerjisi', 'Tavuksuz diyet, parazit damlası, kulak temizliği'],
  ['e08', 'p08', -16, 'Ağız kokusu', H2, '3.8', '38.5', 'Ağız kokusu, sert mama yiyemiyor', 'Yaygın diş taşı, 104 kırık', 'Periodontitis evre 2', '5/9 İdeal', 'Normal', '3', 'Periodontal hastalık', 'Periodontitis\nOral kitle', 'Diş taşı temizliği ve 104 çekimi planlandı'],
  ['e09', 'p09', -1, 'Genel muayene', H1, '1.9', '39.0', 'Kontrol', 'Dişler normal, dışkı normal', 'Sağlıklı', '5/9 İdeal', 'Normal', '0', '', '', 'Kuduz aşısı yapıldı, yıllık kontrol'],
  ['e10', 'p12', -3, 'Operasyon öncesi değerlendirme', H2, '3.0', '38.6', 'Kısırlaştırma için geldi', 'Genel durum iyi', 'ASA I, operasyona uygun', '5/9 İdeal', 'Normal', '0', '', '', 'Kan tahlilleri normal; 12 saat açlık sonrası operasyon'],
];
exams.forEach(([id, p, day, title, clinician, weight, temperature, complaint, findings, assessment, bcs, mcs, pain, problems, differentials, plan]) =>
  add('exams', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), title, clinician, weight, temperature, pulse: '120', respiratory: '28', mucous: 'Pembe', crt: '1.5', hydration: 'Yok (<%5)',
    bcs, mcs, pain, status: 'Tamamlandı', complaint, findings, assessment, problems, differentials, plan, createdAt: iso(day, '11:00')}));

// Tetkikler: hemogram, biyokimya, kan gazı, idrar, röntgen, MR, tomografi (sonuç satırı: ad|değer|birim|alt|üst)
const L = (id, p, day, title, kind, values, result, status = 'Tamamlandı') => add('labs', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), title, kind, status, values, result, createdAt: iso(day, '12:00')});
const biochem = (crea, bun, sdma, phos) => `Kreatinin|${crea}|mg/dL|0.8|2.0\nBUN|${bun}|mg/dL|16|36\nSDMA|${sdma}|µg/dL|0|14\nFosfor|${phos}|mg/dL|3.1|7.5\nALT|48|U/L|12|130\nGlukoz|112|mg/dL|71|159\nTotal protein|7.4|g/dL|5.7|8.9`;
L('l01', 'p02', -60, 'Biyokimya paneli', 'Biyokimya', biochem('2.1', '38', '16', '5.1'), 'Kreatinin ve SDMA sınırda yüksek.');
L('l02', 'p02', -28, 'Biyokimya paneli', 'Biyokimya', biochem('2.4', '42', '19', '6.2'), 'Böbrek değerleri yükseliyor; IRIS evre 2 ile uyumlu.');
L('l03', 'p02', -2, 'Biyokimya paneli', 'Biyokimya', biochem('2.6', '45', '21', '6.9'), 'Kreatinin artış eğiliminde; diyet uyumu sorgulandı.');
L('l04', 'p02', -28, 'İdrar tahlili', 'İdrar tahlili', 'Dansite (USG)|1.014|—|1.035|1.060\nProtein|1+|—|||\nUPC|0.45|—|0|0.2\npH|6.5|—|6|7.5', 'İzostenüri ve proteinüri.');
L('l05', 'p07', -2, 'Hemogram', 'Hemogram', 'WBC|24.5|10^9/L|5.5|19.5\nNEU|19.8|10^9/L|2.5|12.5\nLYM|2.1|10^9/L|1.5|7\nRBC|6.2|10^12/L|5|10\nHGB|9.8|g/dL|8|15\nHCT|29|%|24|45\nPLT|95|10^9/L|150|600', 'Lökositoz ve trombositopeni; enfeksiyon lehine.');
L('l06', 'p07', -1, 'Kan gazı', 'Kan gazı', 'pH|7.29|—|7.35|7.45\npCO2|48|mmHg|33|44\nHCO3|19|mmol/L|17|24\nLaktat|3.4|mmol/L|0.5|2.5\nPotasyum|3.1|mmol/L|3.5|5.1', 'Hafif respiratuvar asidoz, hipokalemi.');
L('l07', 'p07', -2, 'Toraks röntgeni', 'Röntgen', '', 'Kaudoventral akciğer loblarında alveolar patern; bronkopnömoni ile uyumlu. Plevral sıvı yok.');
L('l08', 'p01', -25, 'Biyokimya paneli', 'Biyokimya', 'Glukoz|342|mg/dL|71|159\nFruktozamin|468|µmol/L|175|400\nALT|86|U/L|12|130\nKolesterol|245|mg/dL|65|225', 'Hiperglisemi ve fruktozamin yüksekliği; diyabet kontrolsüz.');
L('l09', 'p03', -20, 'Sol diz röntgeni', 'Röntgen', '', 'Sol dizde eklem efüzyonu; tibial tüberkülde öne kayma şüphesi. Kemik kırığı yok.');
L('l10', 'p03', -4, 'Lomber MR', 'MR', '', 'L6-L7 seviyesinde hafif disk protrüzyonu; spinal kanal basısı yok.');
L('l11', 'p06', -14, 'Toraks tomografisi', 'Tomografi', '', 'Kardiyomegali; akciğer parankiminde nodül izlenmedi.');
L('l12', 'p11', -6, 'Hemogram', 'Hemogram', 'WBC|13.2|10^9/L|5.5|16.9\nEOS|1.9|10^9/L|0.1|1.2\nHCT|46|%|37|55\nPLT|280|10^9/L|175|500', 'Eozinofili; alerjik süreç ile uyumlu.');
L('l13', 'p06', 2, 'Kraniyal MR', 'MR', '', 'Randevu planlandı.', 'Planlandı');

// Tedavi işlemleri, reçeteler
[['t01', 'p07', -2, 'IV sıvı tedavisi (Ringer laktat 10 ml/saat)', H1], ['t02', 'p07', -1, 'Oksijen kafesi', H1], ['t03', 'p02', -28, 'Subkutan sıvı 150 ml', H1],
  ['t04', 'p11', -6, 'Kulak temizliği', T1], ['t05', 'p03', -20, 'Bandaj uygulaması', H1], ['t06', 'p08', -16, 'Diş kontrolü ve fotoğraf', H2],
  ['t07', 'p01', -25, 'Glukoz eğrisi (8 saat)', H1], ['t08', 'p06', -14, 'EKG çekimi', H3], ['t09', 'p05', -5, 'Gebelik ultrasonu', H3], ['t10', 'p10', -30, 'Gaga ve tırnak kesimi', T1]].forEach(([id, p, day, title, clinician]) =>
  add('treatments', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), title, clinician, status: 'Tamamlandı', plan: 'Uygulandı, komplikasyon gözlenmedi.'}));
[['rx1', 'p07', -2, 'Bronkopnömoni', 'Amoksisilin-klavulanat', '12.5 mg/kg', 'PO', '2x1', '10 gün', H1], ['rx2', 'p01', -25, 'Diyabet', 'İnsülin glarjin', '2 IU', 'SC', '2x1', 'Sürekli', H1],
  ['rx3', 'p02', -28, 'Kronik böbrek hastalığı', 'Benazepril', '0.5 mg/kg', 'PO', '1x1', 'Sürekli', H1], ['rx4', 'p06', -14, 'Dilate kardiyomiyopati', 'Pimobendan', '0.25 mg/kg', 'PO', '2x1', 'Sürekli', H3],
  ['rx5', 'p11', -6, 'Atopik dermatit', 'Oklasitinib', '0.4 mg/kg', 'PO', '2x1', '14 gün', H1], ['rx6', 'p03', -20, 'Topallık (penisilin alerjisi)', 'Meloksikam', '0.1 mg/kg', 'PO', '1x1', '7 gün', H1],
  ['rx7', 'p08', -16, 'Periodontitis', 'Klindamisin', '11 mg/kg', 'PO', '1x1', '7 gün', H2], ['rx8', 'p07', -1, 'Bulantı', 'Maropitant', '1 mg/kg', 'SC', '1x1', '3 gün', H1],
  ['rx9', 'p02', -2, 'Hiperfosfatemi', 'Alüminyum hidroksit', '30 mg/kg', 'PO', '2x1', '30 gün', H1], ['rx10', 'p09', -1, 'Bağırsak florası', 'Probiyotik macun', '1 g', 'PO', '1x1', '5 gün', H1]].forEach(([id, p, day, diagnosis, drug, dose, route, frequency, duration, clinician]) =>
  add('prescriptions', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), kind: 'Ayaktan tedavi', diagnosis, drug, dose, route, frequency, duration, clinician, stockMode: 'Hayır', notes: 'Yemekle birlikte verin.'}));

// Ameliyatlar
[['s01', 'p12', 0, '15:30', 'Ovariohisterektomi (kısırlaştırma)', 'Planlandı', 'ASA I', 'Alındı', ''],
  ['s02', 'p08', 1, '11:00', 'Diş taşı temizliği + 104 diş çekimi', 'Planlandı', 'ASA II', 'Alındı', ''],
  ['s03', 'p03', -10, '10:00', 'Deri altı kitle eksizyonu (sol göğüs)', 'Tamamlandı', 'ASA II', 'Alındı', '2x3 cm lipom görünümlü kitle çıkarıldı, histopatolojiye gönderildi.'],
  ['s04', 'p06', -40, '09:00', 'Kulak hematomu drenajı', 'Tamamlandı', 'ASA III', 'Alındı', 'Drenaj yapıldı, dikişli bandaj uygulandı.']].forEach(([id, p, day, time, procedure, status, asa, consent, findings]) =>
  add('surgeries', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), time, procedure, surgeon: H2, anesthetist: H1, status, asa, fasting: 'Doğrulandı', preopLabs: 'Yapıldı', consent, consentBy: 'Hasta sahibi',
    premed: 'Medetomidin 10 µg/kg IM + butorfanol 0,2 mg/kg', anesthesia: 'Propofol indüksiyon, izofluran idame; SpO₂ ve EtCO₂ izlendi.', findings, complications: '', postop: status === 'Tamamlandı' ? 'Meloksikam 3 gün, yara kontrolü' : '', next: d(day + 10)}));

// Yatış ve yoğun bakım: talimatlar (biri gecikmiş), vital bulgular, infüzyon
const stamp = (day, hm) => d(day) + 'T' + hm;
add('stays', {id: 'demo-st1', patient: 'demo-p07', kind: 'Hospitalizasyon', room: 'YB-1', status: 'Yatışta', start: stamp(-2, '15:20'), clinician: H1, reason: 'Bronkopnömoni, oksijen ihtiyacı',
  food: 'Recovery maması (şırınga ile)', medications: 'Amoksisilin-klavulanat, maropitant', allergies: '—', notes: 'Yoğun bakım takibi',
  careOrders: JSON.stringify([
    {id: 'o1', due: stamp(-1, '08:00'), text: 'Amoksisilin-klavulanat 12,5 mg/kg IV', status: 'done', closedBy: H1, doneAt: stamp(-1, '08:05')},
    {id: 'o6', due: stamp(-1, '12:00'), text: 'KCl ilaveli sıvı (potasyum desteği) — 1. torba', status: 'done', closedBy: H1, verifiedBy: H2, doneAt: stamp(-1, '12:15')},
    {id: 'o2', due: stamp(-1, '20:00'), text: 'Amoksisilin-klavulanat 12,5 mg/kg IV', status: 'done', closedBy: H1, doneAt: stamp(-1, '20:10')},
    {id: 'o3', due: stamp(0, '08:00'), text: 'Amoksisilin-klavulanat 12,5 mg/kg IV', status: 'pending'},
    {id: 'o4', due: stamp(0, '12:00'), text: 'KCl ilaveli sıvı (potasyum desteği) başlat', status: 'pending'},
    {id: 'o5', due: stamp(0, '18:00'), text: 'Nebülizasyon 10 dk', status: 'pending'},
  ]),
  icuVitals: JSON.stringify([
    {id: 'v1', at: stamp(-2, '16:00'), temp: 40.1, hr: 210, rr: 52, spo2: 91, pain: 5, by: H1},
    {id: 'v2', at: stamp(-1, '08:00'), temp: 39.6, hr: 198, rr: 46, spo2: 93, pain: 4, by: H1},
    {id: 'v3', at: stamp(-1, '20:00'), temp: 39.1, hr: 186, rr: 40, spo2: 95, pain: 3, by: H1},
  ]),
  icuInfusions: JSON.stringify([{id: 'i1', start: stamp(-2, '15:40'), drug: 'Ringer laktat', rate: '10 ml/saat'}]),
});
add('stays', {id: 'demo-st2', patient: 'demo-p02', kind: 'Pansiyon', room: 'P-3', status: 'Yatışta', start: stamp(-1, '18:00'), end: '', clinician: T1, reason: 'Sahibi seyahatte · böbrek diyeti devam',
  food: 'Böbrek diyeti', belongings: 'Battaniye, mama kabı', medications: 'Benazepril 1x1', allergies: '—'});
add('stays', {id: 'demo-st3', patient: 'demo-p06', kind: 'Hospitalizasyon', room: 'K-2', status: 'Taburcu', start: stamp(-40, '09:00'), end: stamp(-38, '17:00'), clinician: H2, reason: 'Kulak hematomu operasyonu sonrası', notes: 'Taburcu edildi'});

// Aşı ve takipler: yapılmış, gecikmiş, bugün, yaklaşan
const F = (id, p, day, title, kind, status, done) => add('followups', {id: 'demo-' + id, patient: 'demo-' + p, date: d(day), kind, title, status, ...(done ? {done: d(day), clinician: H1, batch: 'LOT' + (7700 + Number(id.slice(1)))} : {})});
F('f01', 'p01', -360, 'Karma aşı', 'Aşı', 'Tamamlandı', true); F('f02', 'p01', 0, 'Karma aşı (yıllık)', 'Aşı', 'Planlandı');
F('f03', 'p03', -12, 'Kuduz aşısı', 'Aşı', 'Planlandı'); F('f04', 'p03', -380, 'Kuduz aşısı', 'Aşı', 'Tamamlandı', true);
F('f05', 'p06', -20, 'Karma aşı (köpek)', 'Aşı', 'Planlandı'); F('f06', 'p08', 5, 'Karma aşı (köpek)', 'Aşı', 'Planlandı');
F('f07', 'p09', -1, 'Kuduz aşısı', 'Aşı', 'Tamamlandı', true); F('f08', 'p11', 9, 'İç-dış parazit uygulaması', 'Parazit', 'Planlandı');
F('f09', 'p12', -60, 'Karma aşı (yavru 1. doz)', 'Aşı', 'Tamamlandı', true); F('f10', 'p12', -30, 'Karma aşı (yavru 2. doz)', 'Aşı', 'Tamamlandı', true);
F('f11', 'p12', 14, 'Kuduz aşısı', 'Aşı', 'Planlandı'); F('f12', 'p05', -45, 'Karma aşı (köpek)', 'Aşı', 'Tamamlandı', true);
F('f13', 'p02', 2, 'Böbrek kontrolü', 'Kontrol', 'Planlandı'); F('f14', 'p04', 21, 'İç parazit uygulaması (doğum sonrası)', 'Parazit', 'Planlandı');

// Kilo geçmişi (Duman'da kilo kaybı → radar uyarısı)
[['w1', 'p02', -90, '4.4'], ['w2', 'p02', -28, '3.9'], ['w3', 'p01', -90, '5.8'], ['w4', 'p01', -25, '5.4'], ['w5', 'p03', -120, '29.8'], ['w6', 'p03', -20, '31.5'],
  ['w7', 'p04', -40, '3.3'], ['w8', 'p04', -9, '3.6'], ['w9', 'p05', -45, '25.4'], ['w10', 'p05', -5, '27.0']].forEach(([id, p, day, weight]) =>
  state.weights.push({id: 'demo-' + id, patient: 'demo-' + p, branch: 'merkez', date: d(day), weight}));

// Mesaj şablonları
[['tm1', 'Randevu hatırlatma', 'SMS', 'Sayın {sahip}, {hasta} için {tarih} {saat} randevunuzu hatırlatırız. {klinik}'],
  ['tm2', 'Aşı hatırlatma', 'WhatsApp', 'Sayın {sahip}, {hasta} için aşı zamanı geldi. Randevu için bize yazabilirsiniz. {klinik}']].forEach(([id, name, channel, message]) =>
  add('templates', {id: 'demo-' + id, name, channel, message}));

// ---- Genişletilmiş örnek klinik: daha çok kedi-köpek, bir haftalık dolu takvim, satış/tahsilat, muayene, aşı ve kilo geçmişi ----
let seed = 7;
const rnd = () => (seed = (seed * 9301 + 49297) % 233280) / 233280;
const pick = list => list[Math.floor(rnd() * list.length)];
const owners2 = ['Hakan Uçar', 'Elif Güneş', 'Serkan Avcı', 'Pınar Toprak', 'Tolga Er', 'Ece Arslan', 'Murat Kılıç', 'Buse Yalçın', 'Cem Doğan', 'İrem Aslan',
  'Oğuz Özkan', 'Melis Çakır', 'Barış Yurt', 'Seda Korkmaz', 'Yusuf Bulut', 'Gizem Tan', 'Ali Rıza Bal', 'Ceren Ateş', 'Volkan Işık', 'Duygu Sarı'];
owners2.forEach((name, i) => add('clients', {
  id: 'demo-c' + String(11 + i).padStart(2, '0'), name, phone: '05000000' + String(111 + i).padStart(3, '0'), email: 'sahip' + (11 + i) + '@ornek.invalid',
  city: 'Eskişehir', district: i % 2 ? 'Tepebaşı' : 'Odunpazarı', kind: 'Klinik müşterisi', group: i % 3 ? 'Yeni' : 'Düzenli', source: ['Tavsiye', 'Google', 'Instagram', 'Web sitesi'][i % 4],
  sms: 'Var', whatsapp: i % 4 ? 'Var' : 'Yok', emailPermission: i % 2 ? 'Var' : 'Yok', notifications: 'Var', registered: d(-200 + i * 9),
}));
const cats = [['Tekir', 'Tekir'], ['British Shorthair', 'Gri'], ['Scottish Fold', 'Krem'], ['Van', 'Beyaz'], ['Ankara', 'Beyaz'], ['İran (Persian)', 'Krem'], ['Sfenks', 'Pembe'], ['Bengal', 'Benekli']];
const dogs = [['Golden Retriever', 'Altın sarısı'], ['Labrador Retriever', 'Kahverengi'], ['Beagle', 'Üç renk'], ['Kangal', 'Bej'], ['Pomeranian', 'Turuncu'], ['Alman Çoban Köpeği', 'Siyah-kahve'], ['Maltese Terrier', 'Beyaz'], ['Cavalier King Charles', 'Kahve-beyaz'], ['Husky', 'Gri-beyaz']];
const catNames = ['Minnoş', 'Paşa', 'Zeus', 'Luna', 'Fıstık', 'Kömür', 'Prenses', 'Leo', 'Nala', 'Simba', 'Cookie', 'Kaju', 'Badem', 'Mırmır'];
const dogNames = ['Max', 'Rocky', 'Çomar', 'Daisy', 'Odin', 'Lucky', 'Coco', 'Bobi', 'Toprak', 'Maya', 'Asil', 'Rex', 'Gofret', 'Loki'];
const chronic = ['', '', '', '', 'Hipotiroidi', 'Epilepsi (fenobarbital)', 'Osteoartrit', 'Kronik enteropati', 'Hipertiroidi', 'Astım'];
const pets2 = [];
for (let i = 0; i < 28; i++) {
  const cat = i % 2 === 0, [breed, color] = pick(cat ? cats : dogs), id = 'p' + String(13 + i).padStart(2, '0');
  const weight = cat ? (2.8 + rnd() * 3.4).toFixed(1) : (4 + rnd() * 34).toFixed(1);
  const owner = 'c' + String(11 + (i % 20)).padStart(2, '0');
  const c = pick(chronic);
  add('patients', {id: 'demo-' + id, name: (cat ? catNames : dogNames)[Math.floor(i / 2) % 14], species: cat ? 'Kedi' : 'Köpek', breed, sex: i % 3 ? 'Dişi' : 'Erkek',
    birth: d(-365 * (1 + Math.floor(rnd() * 12)) - Math.floor(rnd() * 300)), birthAccuracy: 'Kesin', weight, owner: 'demo-' + owner, color,
    chip: '9000000002' + String(10000 + i * 173).slice(-5), status: 'Aktif', registered: d(-190 + i * 6), neutered: i % 4 ? 'Evet' : 'Hayır', ...(c ? {chronic: c} : {})});
  pets2.push([id, owner, cat, weight]);
}
const extraProducts = [['pr11', 'Tırnak makası', 'Ürün', 220, 120, 15, 3, 900], ['pr12', 'Yavru köpek maması 3 kg', 'Mama', 980, 640, 18, 4, 280], ['pr13', 'Kedi kumu 10 L', 'Ürün', 260, 150, 30, 6, 720],
  ['pr14', 'Göz damlası (antibiyotikli)', 'İlaç', 210, 120, 14, 4, 240], ['pr15', 'Kulak temizleme solüsyonu', 'Ürün', 260, 150, 16, 4, 500]];
extraProducts.forEach(([id, name, category, price, , stock, min, exp], i) => add('products', {
  id: 'demo-' + id, name, category, sku: 'DMO-' + String(11 + i).padStart(3, '0'), barcode: '869000001' + String(1000 + i), price: String(price), vat: '20', taxMode: 'KDV Dahil',
  unit: 'Adet', track: 'Evet', stock: String(stock), min: String(min), brand: 'Örnek', expiry: d(exp)}));
// Bir haftalık takvim: her gün 5-7 randevu, 3 hekim + teknisyen
const svcNames = ['Genel muayene', 'Aşı uygulaması', 'Kontrol muayenesi', 'Check-up paketi', 'Tıraş ve bakım', 'Röntgen', 'Diş taşı temizliği', 'Pansuman', 'Mikroçip uygulaması'];
let ap = 16;
for (let day = -6; day <= 7; day++) {
  if (day === 0) continue;
  const count = 3 + Math.floor(rnd() * 3);
  for (let k = 0; k < count; k++) {
    const [pid, owner] = pick(pets2), h = 9 + k * 2 + (k % 2), svc = pick(svcNames);
    add('appointments', {id: 'demo-ap' + ap++, date: d(day), time: String(h).padStart(2, '0') + ':' + (k % 2 ? '30' : '00'), endTime: String(h).padStart(2, '0') + ':' + (k % 2 ? '59' : '30'),
      client: 'demo-' + owner, patient: 'demo-' + pid, service: svc, clinician: svc === 'Tıraş ve bakım' ? T1 : pick([H1, H2, H3]),
      status: day < 0 ? (rnd() < .12 ? 'Gelmedi' : 'Tamamlandı') : pick(['Planlandı', 'Onaylandı', 'Planlandı'])});
  }
}
// Satışlar ve tahsilatlar (son 60 gün): rapor grafikleri dolu görünsün
const saleMix = [[['sv01'], ['pr01', 1]], [['sv01'], ['pr02', 1]], [['sv01'], ['pr03', 1]], [['sv02']], [['sv03'], ['pr11', 1]], [['sv06'], ['sv01']], [['sv07'], ['sv08']], [['pr12', 2]], [['pr13', 3], ['pr10', 1]],
  [['sv10'], ['pr04', 1]], [['sv01'], ['pr14', 1]], [['sv01'], ['pr15', 1], ['pr05', 1]]];
for (let i = 0; i < 40; i++) {
  const [pid, owner] = pick(pets2), rows = pick(saleMix).map(([x, q]) => line(x, q || 1)), total = rows.reduce((s, r) => s + Number(r.price) * Number(r.quantity), 0);
  const day = -58 + Math.floor(i * 1.45), full = rnd() < .8, id = 'demo-sb' + String(i + 1).padStart(2, '0');
  add('sales', {id, client: 'demo-' + owner, patient: 'demo-' + pid, date: d(day), items: JSON.stringify(rows), paid: String(full ? total : Math.round(total * .5)),
    method: pick(['Kart', 'Kart', 'Nakit', 'Havale']), clinician: pick([H1, H2, H3]), detail: rows[0].name, invoice: ''});
  if (!full && rnd() < .5) add('collections', {id: 'demo-cb' + String(i + 1).padStart(2, '0'), sale: id, date: d(Math.min(0, day + 5)), amount: String(Math.round(total * .25)), method: 'Nakit', notes: 'Kısmi ödeme'});
}
// Muayeneler (SOAP) — sık görülen kedi-köpek vakaları
const cases = [['Kusma ve ishal', 'Akut gastroenterit', 'Gastroenterit\nYabancı cisim\nPankreatit', 'Sıvı tedavisi, 24 saat diyet, probiyotik'],
  ['Kaşıntı', 'Pire alerjisi dermatiti', 'Pire alerjisi\nAtopi\nGıda alerjisi', 'Dış parazit uygulaması, 2 hafta kontrol'],
  ['Göz akıntısı', 'Konjunktivit', 'Konjunktivit\nKeratit\nKuru göz', 'Antibiyotikli göz damlası 7 gün'],
  ['Topallık', 'Yumuşak doku zedelenmesi', 'Burkulma\nÇapraz bağ\nKırık', 'NSAİİ 5 gün, kısıtlı hareket'],
  ['Kulak kaşıntısı', 'Otitis eksterna', 'Otitis eksterna\nKulak uyuzu', 'Kulak temizliği, damla 10 gün'],
  ['Yıllık kontrol', 'Sağlıklı', '', 'Aşılar güncellendi, 1 yıl sonra kontrol'],
  ['İştahsızlık', 'Diş eti iltihabı', 'Gingivit\nStomatit', 'Diş taşı temizliği planlandı']];
for (let i = 0; i < 24; i++) {
  const [pid, , cat, weight] = pets2[i % pets2.length], [title, assessment, differentials, plan] = cases[i % cases.length], day = -55 + i * 2;
  add('exams', {id: 'demo-eb' + String(i + 1).padStart(2, '0'), patient: 'demo-' + pid, date: d(day), title, clinician: pick([H1, H2, H3]), weight, temperature: (38.2 + rnd() * 1.3).toFixed(1),
    pulse: cat ? '180' : '110', respiratory: cat ? '30' : '24', mucous: 'Pembe', crt: '1.5', hydration: 'Yok (<%5)', bcs: '5/9 İdeal', mcs: 'Normal', pain: String(Math.floor(rnd() * 4)),
    status: 'Tamamlandı', complaint: title, findings: 'Genel durum iyi; sistemik muayene ' + (i % 3 ? 'normal.' : 'hafif bulgular dışında normal.'), assessment, problems: title, differentials, plan, createdAt: iso(day, '11:30')});
}
// Aşı takvimi ve kilo geçmişi
let fn = 15;
pets2.forEach(([pid, , cat, weight], i) => {
  const vac = cat ? 'Karma aşı (kedi)' : 'Karma aşı (köpek)';
  F('f' + fn++, pid, -340 + i * 5, vac, 'Aşı', 'Tamamlandı', true);
  F('f' + fn++, pid, -15 + i * 2, i % 3 ? vac + ' (yıllık)' : 'Kuduz aşısı', 'Aşı', 'Planlandı');
  if (i % 2) F('f' + fn++, pid, 3 + i, 'İç-dış parazit uygulaması', 'Parazit', 'Planlandı');
  state.weights.push({id: 'demo-wb' + (i * 2 + 1), patient: 'demo-' + pid, branch: 'merkez', date: d(-150 + i), weight: (Number(weight) * .93).toFixed(1)});
  state.weights.push({id: 'demo-wb' + (i * 2 + 2), patient: 'demo-' + pid, branch: 'merkez', date: d(-20 + (i % 10)), weight});
});
// Giderler (önceki ay)
[['ex11', -60, 'Kira (Aralık)', 18000, 'Havale'], ['ex12', -57, 'Elektrik faturası', 2300, 'Havale'], ['ex13', -45, 'Laboratuvar kiti', 4600, 'Kart'], ['ex14', -40, 'Personel yemek', 3100, 'Kart'],
  ['ex15', -33, 'İnternet ve telefon', 890, 'Havale']].forEach(([id, day, detail, amount, method]) => add('expenses', {id: 'demo-' + id, date: d(day), type: 'Gider', detail, amount: String(amount), method}));

// Tüm kayıtlar demo işaretlidir (geçişte yalnız bunlar ve bunlara bağlı kayıtlar silinir)
const out = {};
for (const [k, rows] of Object.entries(state)) {
  if (!Array.isArray(rows) || k === 'branches' || !rows.length) continue;
  out[k] = rows.map(r => ({...Object.fromEntries(Object.entries(r).map(([a, b]) => [a, b === null || b === undefined ? '' : typeof b === 'object' ? JSON.stringify(b) : String(b)])), demoSeed: '1'}));
}
const extra = {
  pregnancies: [
    {patient: 'demo-p04', species: 'Kedi', mating: d(-35), petName: 'Lokum', expected: 4, checks: {us: {date: d(-9), count: 4, heart: 'heard', fluid: 'Normal', note: '4 canlı yavru, kalp atımları izlendi.', by: H3}}},
    {patient: 'demo-p05', species: 'Köpek', mating: d(-45), petName: 'Bella', expected: 7, checks: {us: {date: d(-12), count: 7, heart: 'heard', fluid: 'Normal', note: '7 yavru, gelişim normal.', by: H3}}},
  ],
  consents: [
    {patient: 'demo-p12', owner: 'demo-c03', type: 'surgery', record: 'demo-s01', title: 'Kısırlaştırma operasyonu ve anestezi onamı', status: 'signed', signer: 'Selin Aksoy', channel: 'tablet', day: -1},
    {patient: 'demo-p07', owner: 'demo-c07', type: 'stay', record: 'demo-st1', title: 'Yatış ve yoğun bakım onamı', status: 'signed', signer: 'Derya Kurt', channel: 'sms', day: -2},
    {patient: 'demo-p08', owner: 'demo-c08', type: 'surgery', record: 'demo-s02', title: 'Diş taşı temizliği ve diş çekimi onamı', status: 'pending', signer: '', channel: '', day: 0},
  ],
};
await mkdir(new URL('../src/data/', import.meta.url), {recursive: true});
await writeFile(new URL('../src/data/demo-seed.json', import.meta.url), JSON.stringify({base: BASE, state: out, extra}));
console.log(Object.entries(out).map(([k, v]) => k + ':' + v.length).join(' '));
