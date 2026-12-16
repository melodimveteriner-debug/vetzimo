// Sahte e-Fatura (GİB görünümü) — tamamen uydurma firma ve ürünler. Testlerde PDF'e çevrilip okunur.
export const LINES = [
  {code: "710-100201", name: "Örnek Kedi Maması Tavuklu Yetişkin 1,5KG", barcode: "8690000000017", q: 8, p: 1203.01, d: 14, v: 20},
  {code: "710-100202", name: "Deneme Köpek Ödülü Kuzulu Çiğneme Çubuğu", barcode: "8690000000024", q: 4, p: 1331.1, d: 14, v: 20},
  {code: "710-100203", name: "Test Kedi Kumu Bentonit 10 LT", barcode: "8690000000031", q: 6, p: 204.53, d: 0, v: 20},
  {code: "710-100204", name: "Örnek Pire Damlası 4-10 KG", barcode: "8690000000048", q: 12, p: 155.5, d: 5, v: 10},
];
const tl = n => n.toLocaleString("tr-TR", {minimumFractionDigits: 2, maximumFractionDigits: 2}) + " TL";
const r2 = n => Math.round(n * 100) / 100;
export function totals(lines = LINES) {
  let goods = 0, disc = 0, vat = 0;
  for (const l of lines) { const g = r2(l.q * l.p), da = r2(g * l.d / 100); goods += g; disc += da; vat += r2((g - da) * l.v / 100); }
  return {goods: r2(goods), disc: r2(disc), base: r2(goods - disc), vat: r2(vat), payable: r2(goods - disc + vat)};
}
export function html(lines = LINES) {
  const t = totals(lines);
  const rows = lines.map((l, i) => { const g = r2(l.q * l.p), da = r2(g * l.d / 100), va = r2((g - da) * l.v / 100);
    return `<tr><td>${i + 1}</td><td></td><td>${l.code.replace("-", "-<br>")}</td><td class=n>${l.name}</td><td>${l.barcode}</td><td class=r>${l.q.toFixed(1).replace(".", ",")}<br>Adet</td><td class=r>${tl(l.p)}</td><td class=r>%${l.d.toFixed(2).replace(".", ",")}</td><td class=r>${tl(da)}</td><td class=r>%${l.v.toFixed(2).replace(".", ",")}</td><td class=r>${tl(va)}</td><td></td><td class=r>${tl(g)}</td></tr>`; }).join("");
  return `<!doctype html><meta charset=utf-8><style>body{font:11px Arial,sans-serif;margin:30px}table{border-collapse:collapse;width:100%}td,th{border:1px solid #333;padding:2px 3px;vertical-align:middle}th{font-size:10.5px}.r{text-align:right}.n{width:120px}.tot{width:50%;margin-left:auto;margin-top:12px}.tot td:first-child{text-align:right;font-weight:bold}</style>
<div>Örnek Evcil Ürünleri San. ve Tic. A.Ş.<br>Deneme Mah. Test Sok. No:1 34000 İSTANBUL<br>Tel: 0212 000 00 00<br>Vergi Dairesi: Test Vergi Dairesi<br>VKN: 1234567890</div>
<p style="text-align:center"><b>e-FATURA</b></p>
<div>SAYIN<br>DENEME VETERİNER KLİNİĞİ<br>Örnek Cad. No:2 ANKARA<br>TCKN: 11111111110</div>
<table style="width:45%;margin:10px 0 10px auto"><tr><td><b>Fatura No:</b></td><td>TST2026000000123</td></tr><tr><td><b>Fatura Tarihi:</b></td><td>12-08-2026</td></tr><tr><td><b>Irsaliye No:</b></td><td>TSI2026000000456</td></tr></table>
<div><b>ETTN:</b> 0a1b2c3d-1111-4222-8333-944455566677</div>
<table><tr><th>Sira No</th><th>Alıcı Mal Hizmet Kodu</th><th>Satıcı Mal Hizmet Kodu</th><th>Mal Hizmet</th><th>Barkod No</th><th>Miktar</th><th>Birim Fiyat</th><th>Iskonto Orani</th><th>Iskonto Tutari</th><th>KDV Orani</th><th>KDV Tutari</th><th>Diger Vergiler</th><th>Mal Hizmet Tutari</th></tr>${rows}</table>
<table class=tot><tr><td>Mal Hizmet Toplam Tutari</td><td class=r>${tl(t.goods)}</td></tr><tr><td>Toplam Iskonto</td><td class=r>${tl(t.disc)}</td></tr><tr><td>KDV Matrahı</td><td class=r>${tl(t.base)}</td></tr><tr><td>Hesaplanan KDV</td><td class=r>${tl(t.vat)}</td></tr><tr><td>Vergiler Dahil Toplam Tutar</td><td class=r>${tl(t.payable)}</td></tr><tr><td>Ödenecek Tutar</td><td class=r>${tl(t.payable)}</td></tr></table>
<p>Ödeme Notu: Vade Tarihi: 11.09.2026</p>`;
}
