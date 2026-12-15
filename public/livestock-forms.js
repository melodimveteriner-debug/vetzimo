// Büyükbaş / küçükbaş çıktı şablonları: resmî kayıt belgeleri, sürü takip çizelgeleri ve veteriner klinik formları.
// Veriler sunucudan (/api/livestock?view=forms) bayi + şube yetkisiyle süzülerek gelir; bu modül yalnız A4 yerleşimi,
// önizleme, yazdırma / PDF ve CSV üretir. Her form "boş" da basılabilir: sahada elle doldurulur, sonra sisteme girilir.

const CSS_HREF = "/livestock-forms.css?v=1";
const KEY = "vz-lvf";
const ss = (k, v) => { try { if (v === undefined) return JSON.parse(sessionStorage.getItem(k) || "{}"); sessionStorage.setItem(k, JSON.stringify(v)); } catch {} return {}; };

/* Şablon tanımları. need: farm | animal; range: tarih aralığı sorulur; wide: yatay A4. */
const GROUPS = [
  ["resmi", "Resmî kayıt belgeleri", "check", "İşletme kayıt defteri, arınma, hareket, doğum ve çıkış listeleri: il / ilçe müdürlüğü denetimi ve TÜRKVET girişleri için hazır."],
  ["suru", "Sürü takip çizelgeleri", "chart", "Ahır panosuna asılan, sahada kalemle doldurulan çizelgeler; mevcut kayıtlarla önceden doldurulur."],
  ["klinik", "Veteriner klinik formları", "case", "Muayene, reçete, tedavi takip, meme-tırnak, numune, sevk, nekropsi ve saha ziyaret formları."]];
const FORMS = {
  "ilac-defteri": {g: "resmi", t: "İşletme ilaç kullanım kayıt defteri", d: "Dönemdeki tüm ilaç uygulamaları: ürün, seri no, doz, yol, süt / et arınma bitişi ve uygulayan.", icon: "syringe", need: "farm", range: true, wide: true},
  "arinma": {g: "resmi", t: "Arınma (yasal bekleme) süresi bildirimi", d: "Sütü ya da eti kullanılamayacak hayvanlar ve serbest kalma tarihleri; süt toplayıcı ve işletmeye verilir.", icon: "drop", need: "farm"},
  "sevk": {g: "resmi", t: "Hayvan hareket / sevk ön listesi", d: "Küpe, RFID, ırk, cinsiyet, doğum, arınma ve son aşılar: veteriner sağlık raporu ve sevk öncesi kontrol için.", icon: "pin", need: "farm", wide: true},
  "dogum-bildirim": {g: "resmi", t: "Doğum ve küpeleme bildirim listesi", d: "Dönemde doğan yavrular, ana küpesi ve küpe durumu; küpelenmemiş yavrular işaretlenir.", icon: "heart", need: "farm", range: true, wide: true},
  "cikis-bildirim": {g: "resmi", t: "Ölüm, kesim ve satış (çıkış) bildirim listesi", d: "Dönemde işletmeden çıkan hayvanlar ve nedenleri.", icon: "alert", need: "farm", range: true},
  "asi-tutanak": {g: "resmi", t: "Aşılama / toplu uygulama tutanağı", d: "Seçilen toplu uygulamanın ya da dönemdeki aşıların hayvan listesi, seri no ve imza alanları.", icon: "syringe", need: "farm", range: true, wide: true},
  "ihbar": {g: "resmi", t: "İhbarı mecburi hastalık ön bildirim formu", d: "Şüpheli hastalık için mevcut, belirti, hasta / ölü sayısı ve alınan önlemler; hızlı bildirim taslağı.", icon: "alert", need: "farm"},
  "kimlik-karti": {g: "resmi", t: "Hayvan kimlik ve sağlık kartı", d: "Tek hayvanın kimliği, aşı, tedavi, üreme ve laboratuvar geçmişi.", icon: "tag", need: "animal"},
  "ureme": {g: "suru", t: "Üreme takip çizelgesi", d: "Dişi başına son doğum, laktasyon günü, tohumlama, gebelik muayenesi, beklenen kızgınlık ve doğum.", icon: "heart", need: "farm", wide: true},
  "dogum-takvim": {g: "suru", t: "Beklenen doğum ve kuruya ayırma takvimi", d: "Gebe hayvanlar doğum tarihine göre sıralı; kuruya ayırma günü ve doğum hazırlık kutuları.", icon: "clock", need: "farm", wide: true},
  "asi-takvim": {g: "suru", t: "Yıllık aşı ve parazit programı", d: "Türe göre önerilen program, ay ay işaretlenecek kutular ve kayıtlardaki son uygulamalar.", icon: "check", need: "farm", wide: true},
  "sut-meme": {g: "suru", t: "Süt verimi ve meme sağlığı çizelgesi", d: "Sağmal hayvanlar: ortalama süt, somatik hücre, son mastitis ve 4 lob CMT kutuları.", icon: "drop", need: "farm", wide: true},
  "tartim": {g: "suru", t: "Tartım ve besi takip çizelgesi", d: "Son ve önceki tartım, günlük canlı ağırlık artışı, BCS ve yeni tartım sütunları.", icon: "chart", need: "farm", wide: true},
  "buzagi": {g: "suru", t: "Buzağı / kuzu büyütme çizelgesi", d: "Son 12 ayda doğanlar: ana, ağız sütü (kolostrum), doğum ve son ağırlık, sütten kesim ve aşılar.", icon: "tag", need: "farm", wide: true},
  "sayim": {g: "suru", t: "Ağıl sayım ve küpe kontrol listesi", d: "Aktif hayvanların küpe, RFID ve grup listesi; sayımda işaretlenecek kutular.", icon: "herd", need: "farm"},
  "kucukbas": {g: "suru", t: "Koyun-keçi FAMACHA, kırkım ve koç katımı çizelgesi", d: "FAMACHA, dışkıda yumurta (EPG), BCS, ağırlık, kırkım ve koç / teke katımı.", icon: "herd", need: "farm", wide: true},
  "muayene": {g: "klinik", t: "Büyükbaş klinik muayene formu", d: "Anamnez, vital bulgular, sistem muayenesi, ön / kesin tanı, tedavi ve arınma bildirimi.", icon: "case", need: "animal"},
  "recete": {g: "klinik", t: "Reçete ve tedavi talimatı", d: "Onaylı tedavi planları: ürün, doz, yol, süre ve süt / et arınma talimatı; işletme sahibine verilir.", icon: "syringe", need: "animal"},
  "tedavi-takip": {g: "klinik", t: "Tedavi uygulama takip kartı", d: "Gün gün doz kutuları: uygulayan paraf, saat ve gözlem; hayvanın yanına asılır.", icon: "clock", need: "animal", wide: true},
  "meme-tirnak": {g: "klinik", t: "Meme ve tırnak muayene formu", d: "4 lob CMT / süt görünümü / derece ve dört ayak için bölge, lezyon, tedavi ve kontrol tarihi.", icon: "drop", need: "animal"},
  "numune": {g: "klinik", t: "Laboratuvar numune gönderme formu", d: "Bekleyen numuneler, numune türü, test, alınma zamanı, soğuk zincir ve teslim imzaları.", icon: "flask", need: "farm"},
  "sevk-konsultasyon": {g: "klinik", t: "Sevk ve konsültasyon formu", d: "Vaka özeti, son muayeneler, uygulanan tedaviler ve sevk nedeni; ikinci hekime gönderilir.", icon: "info", need: "animal"},
  "nekropsi": {g: "klinik", t: "Nekropsi (otopsi) formu", d: "Ölüm öyküsü, dış muayene, sistem bulguları, alınan numuneler ve ön tanı.", icon: "alert", need: "animal"},
  "saha-ziyaret": {g: "klinik", t: "Saha ziyaret ve sürü sağlığı formu", d: "Açık vakalar, 14 gün içindeki işler, arınmadaki hayvanlar, mevcut ve hekim önerileri.", icon: "pin", need: "farm"}};

const SEX = {D: "Dişi", E: "Erkek"};
const STATUS = {satildi: "Satıldı", oldu: "Öldü", kesim: "Kesim"};
const NOTIFIABLE = ["Şap", "Küçük ruminant vebası (PPR)", "Koyun ve keçi çiçeği", "Nodüler ekzantem (LSD)", "Mavi dil", "Şarbon", "Bruselloz", "Sığır tüberkülozu",
  "Sığırların süngerimsi beyin hastalığı (BSE)", "Scrapie", "Kuduz", "Enzootik sığır lökozu", "Sığırların bulaşıcı plöropnömonisi", "Keçilerin bulaşıcı plöropnömonisi",
  "Rift Vadisi humması", "Veziküler stomatit", "Sığır vebası", "Diğer / şüpheli"];
const MONTHS = ["Oca", "Şub", "Mar", "Nis", "May", "Haz", "Tem", "Ağu", "Eyl", "Eki", "Kas", "Ara"];
// Öneri niteliğinde; il hayvan sağlığı programı ve hekim kararı esastır. [ad, tür, sıklık, arama anahtarları]
const PROGRAM = [
  ["Şap", "buyuk", "6 ayda bir (bölge programı)", ["şap", "sap", "fmd"]], ["Nodüler ekzantem (LSD)", "buyuk", "Yılda bir", ["lsd", "nodüler", "nodu", "ekzantem"]],
  ["Bruselloz (S19) dişi buzağı", "buyuk", "3-6 aylık, tek doz", ["s19", "brusel"]], ["Şarbon", "hepsi", "Yılda bir (riskli bölge)", ["şarbon", "sarbon", "antraks"]],
  ["IBR / BVD / solunum karma", "buyuk", "Üretici programına göre", ["ibr", "bvd", "pi3", "brsv", "solunum"]], ["Clostridial / enterotoksemi", "hepsi", "Yılda bir-iki", ["clost", "enterotok", "yanıkara", "yanikara"]],
  ["Buzağı ishali (gebe ineğe)", "buyuk", "Doğumdan 6-3 hafta önce", ["ishal", "rota", "corona", "e. coli", "scour"]], ["Mastitis aşısı", "buyuk", "Kuruya ayırma / doğum öncesi", ["mastit"]],
  ["Küçük ruminant vebası (PPR)", "kucuk", "Bölge programına göre", ["ppr", "veba"]], ["Koyun-keçi çiçeği", "kucuk", "Yılda bir", ["çiçek", "cicek", "pox"]],
  ["Bruselloz (Rev-1) kuzu-oğlak", "kucuk", "3-6 aylık, tek doz", ["rev"]], ["Mavi dil", "hepsi", "Bölgeye göre", ["mavi dil", "bluetongue"]],
  ["İç parazit", "hepsi", "İlkbahar ve sonbahar (EPG'ye göre)", ["iç parazit", "ic parazit", "albendazol", "ivermek", "fenbendazol", "levamizol"]], ["Dış parazit", "hepsi", "Mevsime göre", ["dış parazit", "dis parazit", "deltametrin", "permetrin", "kene"]]];

function css() {
  if (document.querySelector(`link[data-lvf]`)) return;
  const l = Object.assign(document.createElement("link"), {rel: "stylesheet", href: CSS_HREF}); l.dataset.lvf = "1"; document.head.append(l);
}

export async function formsView(h) {
  const {T, esc, body, get, toast, icon} = h;
  css();
  const st = ss(KEY);
  const pick = FORMS[h.id] ? h.id : (FORMS[st.form] ? st.form : "");
  let cat;
  try { cat = await get({view: "forms"}); } catch (e) { body.innerHTML = `<div class="lv-empty"><b>${T("Bu bölüm açılamadı.")}</b><p>${esc(e.message)}</p></div>`; return; }
  const farms = cat.farms || [];
  const counts = Object.fromEntries(GROUPS.map(([g]) => [g, Object.values(FORMS).filter(f => f.g === g).length]));
  body.innerHTML = `<section class="lvf" aria-label="${T("Formlar ve çıktılar")}">
    <header class="lvf-intro"><div><span class="lv-kicker">${T("Çıktı şablonları")}</span><h2>${T("Formlar ve çıktılar")}</h2>
      <p>${T("Kayıtlardan otomatik doldurulan resmî belgeler, sürü çizelgeleri ve klinik formları. Antet ve logo İşletme bilgileri ayarından gelir; her form boş olarak da basılabilir.")}</p></div>
      <div class="lvf-stats">${GROUPS.map(([g, l, ic]) => `<span>${icon(ic, 16)}<b>${counts[g]}</b>${T(l)}</span>`).join("")}</div></header>
    <div class="lvf-grid">
      <nav class="lvf-gallery" aria-label="${T("Form listesi")}">
        <label class="lvf-search"><span class="sr-only">${T("Form ara")}</span><input type="search" data-q placeholder="${T("Form ara")}…" autocomplete="off"></label>
        ${GROUPS.map(([g, l, ic, d]) => `<section class="lvf-group" data-group="${g}"><h3>${icon(ic, 18)}<span>${T(l)}</span></h3><p>${T(d)}</p>
          <ul>${Object.entries(FORMS).filter(([, f]) => f.g === g).map(([k, f]) => `<li><button type="button" class="lvf-card${k === pick ? " is-on" : ""}" data-form="${k}" ${k === pick ? 'aria-current="true"' : ""}>
            ${icon(f.icon, 18)}<span><b>${T(f.t)}</b><small>${T(f.d)}</small></span><em>${T(f.need === "animal" ? "Hayvan" : "İşletme")}${f.wide ? " · " + T("Yatay") : ""}</em></button></li>`).join("")}</ul></section>`).join("")}
        <p class="lvf-none" data-none hidden>${T("Aramaya uyan form yok.")}</p>
      </nav>
      <div class="lvf-work" data-work></div>
    </div></section>`;
  const work = body.querySelector("[data-work]");
  const q = body.querySelector("[data-q]");
  q.addEventListener("input", () => {
    const s = q.value.trim().toLocaleLowerCase("tr");
    let any = 0;
    body.querySelectorAll(".lvf-card").forEach(b => { const on = !s || b.textContent.toLocaleLowerCase("tr").includes(s); b.parentElement.hidden = !on; any += on; });
    body.querySelectorAll(".lvf-group").forEach(g => { g.hidden = !g.querySelector("li:not([hidden])"); });
    body.querySelector("[data-none]").hidden = !!any;
  });
  body.querySelector(".lvf-gallery").addEventListener("click", e => {
    const b = e.target.closest("[data-form]"); if (!b) return;
    body.querySelectorAll(".lvf-card").forEach(x => { x.classList.toggle("is-on", x === b); x.toggleAttribute("aria-current", x === b); });
    open(b.dataset.form, true);
  });

  function open(form, scroll) {
    const f = FORMS[form]; const s = ss(KEY); s.form = form; ss(KEY, s);
    const farm = farms.some(x => x.id === s.farm) ? s.farm : (farms[0]?.id || "");
    const today = new Date().toISOString().slice(0, 10);
    const yearAgo = new Date(Date.now() - 365 * 864e5).toISOString().slice(0, 10);
    work.innerHTML = `<div class="lvf-opts hz-noprint">
        <header><span>${icon(f.icon, 20)}</span><div><h3>${T(f.t)}</h3><p>${T(f.d)}</p></div></header>
        <div class="lvf-fields">
          <label><span>${T("İşletme")}</span><select data-farm>${farms.length ? farms.map(x => `<option value="${esc(x.id)}" ${x.id === farm ? "selected" : ""}>${esc(x.name)} (${x.animals})</option>`).join("") : `<option value="">${T("İşletme yok")}</option>`}</select></label>
          ${f.need === "animal" ? `<label class="lvf-animal"><span>${T("Hayvan (küpe, RFID ya da ad)")}</span><input type="search" data-aq placeholder="${T("Küpe no yazın")}" autocomplete="off" value="${esc(s.animalTag || "")}"><input type="hidden" data-aid value="${esc(s.animal || "")}"><div class="lvf-hits" data-hits role="listbox" hidden></div></label>` : ""}
          ${f.range ? `<label><span>${T("Başlangıç")}</span><input type="date" data-from value="${esc(s.from || yearAgo)}" max="${today}"></label><label><span>${T("Bitiş")}</span><input type="date" data-to value="${esc(s.to || today)}" max="${today}"></label>` : ""}
          ${form === "asi-tutanak" ? `<label><span>${T("Toplu uygulama")}</span><select data-batch><option value="">${T("Dönemdeki aşı kayıtları")}</option></select></label>` : ""}
          <label><span>${T("Boş satır")}</span><select data-extra>${[0, 3, 5, 10, 20].map(n => `<option value="${n}" ${n === (s.extra ?? 5) ? "selected" : ""}>${n}</option>`).join("")}</select></label>
        </div>
        <div class="lvf-actions">
          <button type="button" class="button primary" data-fill>${icon("check", 16)} ${T("Kayıtlarla doldur")}</button>
          <button type="button" class="button" data-blank>${T("Boş form")}</button>
          <button type="button" class="button" data-print disabled>${T("Yazdır / PDF")}</button>
          <button type="button" class="button" data-csv disabled>${T("CSV indir")}</button>
        </div>
        <p class="lvf-tip">${T("İpucu: Yazdırma penceresinde hedef olarak \"PDF olarak kaydet\" seçerek belgeyi dosya olarak saklayabilir ya da WhatsApp / e-posta ile gönderebilirsiniz.")}</p>
      </div>
      <div class="lvf-preview" data-out><div class="lvf-placeholder">${icon(f.icon, 34)}<p>${T("Seçimleri yapıp \"Kayıtlarla doldur\" ya da \"Boş form\" düğmesine basın.")}</p></div></div>`;
    if (scroll && matchMedia("(max-width: 960px)").matches) work.scrollIntoView({behavior: "smooth", block: "start"});
    const out = work.querySelector("[data-out]");
    const farmSel = work.querySelector("[data-farm]");
    const save = () => { const s2 = ss(KEY); s2.farm = farmSel.value; s2.extra = +work.querySelector("[data-extra]").value;
      const fr = work.querySelector("[data-from]"), to = work.querySelector("[data-to]"); if (fr) { s2.from = fr.value; s2.to = to.value; } ss(KEY, s2); };
    farmSel.onchange = () => { save(); if (f.need === "animal") { work.querySelector("[data-aid]").value = ""; work.querySelector("[data-aq]").value = ""; } loadBatches(); };
    const batchSel = work.querySelector("[data-batch]");
    async function loadBatches() {
      if (!batchSel || !farmSel.value) return;
      try {
        const r = await get({view: "forms", form: "asi-tutanak", farm: farmSel.value, from: work.querySelector("[data-from]").value, to: work.querySelector("[data-to]").value});
        batchSel.innerHTML = `<option value="">${T("Dönemdeki aşı kayıtları")}</option>` + (r.extra?.batches || []).map(b => `<option value="${esc(b.id)}">${esc(h.fmtD(b.created_at))} · ${esc(b.title || b.product_name)}</option>`).join("");
      } catch {}
    }
    loadBatches();
    if (f.need === "animal") animalPicker();
    let last = null;
    const run = async blank => {
      save();
      const p = {view: "forms", form, blank: blank ? "1" : ""};
      if (farmSel.value) p.farm = farmSel.value;
      if (f.need === "animal") { const aid = work.querySelector("[data-aid]").value; if (aid) p.animal = aid; else if (!blank) { toast(T("Bu form için hayvan seçin (ya da boş form basın)."), true); work.querySelector("[data-aq]").focus(); return; } }
      if (!blank && !p.farm && !p.animal) { toast(T("Bu form için işletme seçin (ya da boş form basın)."), true); return; }
      if (f.range) { p.from = work.querySelector("[data-from]").value; p.to = work.querySelector("[data-to]").value; }
      if (batchSel?.value) p.batch = batchSel.value;
      out.innerHTML = `<div class="hz-skel"><i></i><i></i><i></i></div>`;
      try {
        const x = await get(p);
        x.extraRows = blank ? 18 : +work.querySelector("[data-extra]").value;
        last = x;
        out.innerHTML = render(form, x, h);
        work.querySelector("[data-print]").disabled = false;
        work.querySelector("[data-csv]").disabled = !(x.rows || []).length || !CSV[form];
        if (x.truncated) toast(T("Liste çok uzun; ilk 1500 kayıt basıldı. Tarih aralığını daraltın."), true);
      } catch (e) { out.innerHTML = `<div class="lv-empty"><b>${T("Form hazırlanamadı.")}</b><p>${esc(e.message)}</p></div>`; }
    };
    work.querySelector("[data-fill]").onclick = () => run(false);
    work.querySelector("[data-blank]").onclick = () => run(true);
    work.querySelector("[data-print]").onclick = () => printDoc(out.querySelector(".lvf-doc"), f.wide);
    work.querySelector("[data-csv]").onclick = () => { if (last && CSV[form]) csv(form, last, h); };
  }

  function animalPicker() {
    const inp = work.querySelector("[data-aq]"), hid = work.querySelector("[data-aid]"), list = work.querySelector("[data-hits]");
    let t = 0, seq = 0;
    inp.addEventListener("input", () => {
      hid.value = ""; clearTimeout(t);
      const v = inp.value.trim(); if (v.length < 1) { list.hidden = true; return; }
      t = setTimeout(async () => {
        const my = ++seq;
        try {
          const r = await get({view: "animals", q: v, farm: work.querySelector("[data-farm]").value, status: "tum", limit: 12});
          if (my !== seq) return;
          const rows = r.animals || r.rows || [];
          list.innerHTML = rows.length ? rows.map(a => `<button type="button" role="option" data-id="${esc(a.id)}" data-tag="${esc(a.tag || a.name || "")}"><b>${esc(a.tag || a.name || "—")}</b><small>${esc(T(h.SPECIES?.[a.species] || a.species))} · ${esc(T(SEX[a.sex] || ""))}${a.breed ? " · " + esc(a.breed) : ""}${a.status !== "aktif" ? " · " + esc(T(STATUS[a.status] || a.status)) : ""}</small></button>`).join("") : `<p>${T("Eşleşen hayvan yok.")}</p>`;
          list.hidden = false;
        } catch { list.hidden = true; }
      }, 220);
    });
    list.addEventListener("click", e => {
      const b = e.target.closest("[data-id]"); if (!b) return;
      hid.value = b.dataset.id; inp.value = b.dataset.tag; list.hidden = true;
      const s = ss(KEY); s.animal = b.dataset.id; s.animalTag = b.dataset.tag; ss(KEY, s);
    });
    inp.addEventListener("keydown", e => { if (e.key === "Escape") list.hidden = true; });
    document.addEventListener("click", function off(e) { if (!list.isConnected) { document.removeEventListener("click", off); return; } if (!e.target.closest(".lvf-animal")) list.hidden = true; });
  }

  if (pick) open(pick, false);
  else work.innerHTML = `<div class="lvf-placeholder lvf-welcome">${icon("check", 40)}<h3>${T("Bir form seçin")}</h3><p>${T("Soldaki listeden bir belge seçin. Resmî belgeler denetimde, çizelgeler ahır panosunda, klinik formları sahada işinizi hızlandırır.")}</p></div>`;
}

/* ---------------------------------------------------------------- yazdırma */
function printDoc(doc, wide) {
  if (!doc) return;
  let st = document.getElementById("lvf-page");
  if (!st) { st = document.createElement("style"); st.id = "lvf-page"; document.head.append(st); }
  st.textContent = `@page{size:A4 ${wide ? "landscape" : "portrait"};margin:10mm}`;
  doc.classList.add("lvf-printing"); document.body.classList.add("lvf-print");
  const done = () => { document.body.classList.remove("lvf-print"); doc.classList.remove("lvf-printing"); removeEventListener("afterprint", done); };
  addEventListener("afterprint", done);
  window.print();
  setTimeout(done, 1500);
}

function csv(form, x, h) {
  const {T} = h;
  const [head, rows] = CSV[form](x, h);
  const q = v => { const s = String(v ?? ""); return /[;"\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
  const blob = new Blob(["﻿" + [head.map(c => T(c)), ...rows].map(r => r.map(q).join(";")).join("\r\n")], {type: "text/csv;charset=utf-8"});
  const u = URL.createObjectURL(blob), a = Object.assign(document.createElement("a"), {href: u, download: `${form}-${(x.farm?.name || x.animal?.tag || "bos").replace(/[^\p{L}\p{N}]+/gu, "-")}-${x.to || x.printedAt.slice(0, 10)}.csv`});
  document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(u), 4000);
}

/* ---------------------------------------------------------------- yardımcılar */
const D = s => s ? `${String(s).slice(8, 10)}.${String(s).slice(5, 7)}.${String(s).slice(0, 4)}` : "";
const DT = s => s ? D(s) + (String(s).length > 10 && String(s).slice(11, 16) !== "00:00" ? " " + String(s).slice(11, 16) : "") : "";
const n1 = (v, d = 1) => v == null || v === "" || Number.isNaN(+v) ? "" : Number(v).toLocaleString(undefined, {maximumFractionDigits: d});
const ageOf = b => { if (!b) return ""; const m = Math.floor((Date.now() - new Date(String(b).slice(0, 10))) / (30.44 * 864e5)); return m < 0 ? "" : m < 24 ? `${m} ay` : `${Math.floor(m / 12)} yaş`; };
const box = "<i class=\"lvf-box\"></i>";

function render(form, x, h) {
  const {T, esc} = h;
  const f = FORMS[form];
  const R = RENDER[form] || (() => "");
  const inner = R(x, h, {T, esc});
  const head = x.head || {};
  const logo = head.logo ? `<img src="${esc(head.logo)}" alt="" class="lvf-logo">` : `<span class="lvf-logo lvf-logo-ph" aria-hidden="true">${esc((head.name || "V").trim().slice(0, 1).toLocaleUpperCase("tr"))}</span>`;
  const contact = [head.address, head.phone, head.email, head.web].filter(Boolean).map(esc).join(" · ");
  return `<article class="lvf-doc${f.wide ? " is-wide" : ""}${x.blank ? " is-blank" : ""}" data-form="${esc(form)}">
    <header class="lvf-head">${logo}<div class="lvf-clinic"><b>${esc(head.name || T("Veteriner kliniği"))}</b>${head.title ? `<span>${esc(head.title)}</span>` : ""}${contact ? `<small>${contact}</small>` : ""}</div>
      <div class="lvf-meta"><span class="lvf-kind">${T(GROUPS.find(g => g[0] === f.g)[1])}</span><h1>${T(f.t)}</h1>
        <dl><dt>${T("Belge no")}</dt><dd>${esc(x.docNo)}</dd><dt>${T("Düzenleme")}</dt><dd>${x.blank ? "____ / ____ / ________" : esc(DT(x.printedAt))}</dd>
        ${f.range && !x.blank ? `<dt>${T("Dönem")}</dt><dd>${esc(D(x.from))} – ${esc(D(x.to))}</dd>` : ""}</dl></div></header>
    ${f.need === "animal" ? animalInfo(x, h) : farmInfo(x, h)}
    <div class="lvf-body">${inner}</div>
    <footer class="lvf-foot">${(SIGNS[form] || ["Veteriner hekim (ad soyad, diploma / oda sicil no, imza, kaşe)", "İşletme sahibi / sorumlusu (ad soyad, imza)"]).map(s => `<div class="lvf-sign"><span>${T(s)}</span></div>`).join("")}
      <p class="lvf-legal">${T(NOTE[f.g])} ${T("Belge no")}: ${esc(x.docNo)} · ${T("VetZimo ile hazırlandı")}${!x.blank && x.head?.vet ? ` · ${T("Hazırlayan")}: ${esc(x.head.vet)}` : ""}</p></footer>
  </article>`;
}
const NOTE = {
  resmi: "Bu belge klinik kayıtlarından hazırlanmıştır; resmî bildirimler (TÜRKVET, il / ilçe müdürlüğü) ayrıca ve süresi içinde yapılmalıdır.",
  suru: "Çizelge kayıtlarla önceden doldurulmuştur; sahada eklenen bilgiler en kısa sürede sisteme girilmelidir.",
  klinik: "Klinik değerlendirme ve tedavi kararı hekime aittir; arınma sürelerine uyulması işletme sahibinin yasal sorumluluğundadır."};
const SIGNS = {
  "arinma": ["Veteriner hekim (ad soyad, imza, kaşe)", "Tebellüğ eden işletme sahibi / sorumlusu", "Süt toplayıcı / alıcı (varsa)"],
  "asi-tutanak": ["Aşıyı uygulayan veteriner hekim", "Yardımcı personel / teknisyen", "İşletme sahibi / sorumlusu"],
  "numune": ["Numuneyi alan hekim", "Teslim eden", "Teslim alan laboratuvar (tarih, saat)"],
  "sevk-konsultasyon": ["Sevk eden veteriner hekim", "Kabul eden veteriner hekim / kurum"],
  "nekropsi": ["Nekropsiyi yapan veteriner hekim", "İşletme sahibi / tanık"],
  "sayim": ["Sayımı yapan", "İşletme sahibi / sorumlusu"],
  "ihbar": ["Bildiren veteriner hekim", "İşletme sahibi", "Teslim alan kurum yetkilisi"]};

function line(label, value, wide, h) {
  const v = value == null || value === "" ? "" : h.esc(String(value));
  return `<div class="lvf-f${wide ? " w2" : ""}"><span>${h.T(label)}</span><b>${v || "&nbsp;"}</b></div>`;
}
function farmInfo(x, h) {
  const f = x.farm || {};
  return `<section class="lvf-info"><h2>${h.T("İşletme bilgileri")}</h2><div class="lvf-fs">
    ${line("İşletme adı", f.name, true, h)}${line("İşletme tescil no", f.regNo, false, h)}${line("İşletme türü", f.kind ? h.T(f.kind) : "", false, h)}
    ${line("İşletme sahibi", f.owner, false, h)}${line("Telefon", f.phone, false, h)}${line("Adres / köy", f.address, true, h)}</div></section>`;
}
function animalInfo(x, h) {
  const a = x.animal || {}, f = x.farm || {};
  return `<section class="lvf-info"><h2>${h.T("Hayvan ve işletme bilgileri")}</h2><div class="lvf-fs">
    ${line("Küpe no", a.tag, false, h)}${line("RFID / elektronik no", a.rfid, false, h)}${line("Tür", a.speciesLabel ? h.T(a.speciesLabel) : "", false, h)}${line("Irk", a.breed, false, h)}
    ${line("Cinsiyet", a.sex ? h.T(SEX[a.sex]) : "", false, h)}${line("Doğum tarihi", a.birth ? D(a.birth) + (a.birthEstimated ? " (" + h.T("tahmini") + ")" : "") : "", false, h)}${line("Yaş", ageOf(a.birth), false, h)}${line("Laktasyon", a.lactation || (x.blank ? "" : "0"), false, h)}
    ${line("Ana küpe no", x.extra?.dam, false, h)}${line("Baba (boğa / koç)", a.sire, false, h)}${line("Renk / eşkal", a.color, false, h)}${line("Grup / bölme", a.group, false, h)}
    ${line("İşletme", f.name, true, h)}${line("İşletme tescil no", f.regNo, false, h)}${line("İşletme sahibi / telefon", [f.owner, f.phone].filter(Boolean).join(" · "), false, h)}</div></section>`;
}
/* Tablo: cols = [[başlık, fn(r) | null, sınıf]] — fn yoksa (elle doldurulacak sütun) boş hücre. */
function tbl(cols, rows, x, h, {num = true, min = 0} = {}) {
  const {T} = h;
  const blanks = Math.max(min - rows.length, 0) + (x.extraRows || 0);
  const all = [...rows, ...Array(blanks).fill(null)];
  if (!all.length) return `<p class="lvf-empty">${T("Bu dönem için kayıt yok.")}</p>`;
  return `<div class="lvf-tw"><table class="lvf-t"><thead><tr>${num ? "<th class=\"n\">#</th>" : ""}${cols.map(c => `<th class="${c[2] || ""}">${T(c[0])}</th>`).join("")}</tr></thead>
    <tbody>${all.map((r, i) => `<tr${r ? "" : ' class="lvf-blank"'}>${num ? `<td class="n">${i + 1}</td>` : ""}${cols.map(c => `<td class="${c[2] || ""}">${r && c[1] ? c[1](r) ?? "" : ""}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;
}
const sec = (title, html, h, cls = "") => `<section class="lvf-sec ${cls}"><h2>${h.T(title)}</h2>${html}</section>`;
const checks = (items, h, cols = 3) => `<ul class="lvf-checks c${cols}">${items.map(i => `<li>${box}<span>${h.T(i)}</span></li>`).join("")}</ul>`;
const lines = (n, cls = "") => `<div class="lvf-lines ${cls}">${"<i></i>".repeat(n)}</div>`;
const fieldsGrid = (labels, h, cols = 4) => `<div class="lvf-fs c${cols}">${labels.map(l => line(l, "", false, h)).join("")}</div>`;
const wd = (w, h) => !w ? "" : w.active ? (w.until ? DT(w.until) : h.T("Bilinmiyor")) : "—";

/* ---------------------------------------------------------------- şablonlar */
const RENDER = {
  "ilac-defteri": (x, h, {esc, T}) => sec("Uygulama kayıtları", tbl([
    ["Tarih / saat", r => esc(DT(r.at))], ["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Tanı / neden", r => esc(r.reason)],
    ["Ürün (ticari ad)", r => esc(r.product)], ["Seri / parti", r => esc(r.lot || "")], ["SKT", r => esc(D(r.expiry))], ["Doz", r => esc(r.dose || n1(r.qty, 2))],
    ["Yol", r => esc(r.route || "")], ["Süt arınma bitişi", r => r.unknownWd ? `<b class="lvf-warn">${T("Bilinmiyor")}</b>` : esc(DT(r.milkUntil) || "—")],
    ["Et arınma bitişi", r => esc(DT(r.meatUntil) || "—")], ["Uygulayan", r => esc(r.by)], ["Paraf", null, "sig"]], x.rows, x, h, {min: x.blank ? 0 : 0}), h)
    + `<p class="lvf-small">${T("Kayıtlar en az 5 yıl saklanmalıdır. Arınma süresi bilinmeyen ürünlerde süt / et, hekim serbest bırakana kadar kullanılmaz.")}</p>`,

  "arinma": (x, h, {esc, T}) => `<div class="lvf-alert">${T("Aşağıdaki hayvanların sütü ve / veya eti belirtilen tarih ve saate kadar insan tüketimine sunulamaz, tanka katılamaz, kesime sevk edilemez.")}</div>`
    + sec("Arınmadaki hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Grup", r => esc(r.group || "")],
      ["Uygulanan ürün(ler)", r => esc((r.products || []).join(", "))], ["Süt serbest", r => r.milk ? `<b>${esc(wd(r.milk, h))}</b>` : ""], ["Et serbest", r => r.meat ? `<b>${esc(wd(r.meat, h))}</b>` : ""],
      ["İşaretleme (bant / sprey)", null, "chk"]], x.rows, x, h), h)
    + sec("Uyarılar", checks(["Arınmadaki hayvanlar renkli bant / sprey ile işaretlendi", "Süt ayrı kapta sağılıp imha edilecek", "Süt toplayıcıya bilgi verildi", "Kesime sevk yapılmayacak"], h, 2), h),

  "sevk": (x, h, {esc, T}) => fieldsGrid(["Sevk tarihi", "Varış yeri (işletme / mezbaha / pazar)", "Araç plakası", "Sürücü ad soyad", "Sevk amacı", "Veteriner sağlık raporu no"], h, 3)
    + sec("Sevk edilecek hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["RFID", r => esc(r.rfid || "")], ["Tür", r => esc(T(r.species))], ["Irk", r => esc(r.breed || "")],
      ["Cinsiyet", r => esc(T(SEX[r.sex] || ""))], ["Doğum", r => esc(D(r.birth))], ["Arınma", r => r.withdrawal ? `<b class="lvf-warn">${T("VAR")}</b>${r.meatUntil ? " " + esc(D(r.meatUntil)) : ""}` : T("Yok")],
      ["Son aşılar", r => esc((r.vaccines || []).join(" / "))], ["Sevk", null, "chk"]], x.rows, x, h), h)
    + sec("Sevk öncesi kontrol", checks(["Tüm hayvanlar küpeli ve kayıtla uyumlu", "Arınmadaki hayvan sevk edilmiyor", "Klinik muayene yapıldı, hasta hayvan yok", "Aşı ve test şartları karşılandı", "Araç temizlik ve dezenfeksiyonu yapıldı", "TÜRKVET hareket kaydı yapıldı"], h, 2), h),

  "dogum-bildirim": (x, h, {esc, T}) => sec("Doğumlar", tbl([["Doğum tarihi", r => esc(D(r.date))], ["Ana küpe no", r => `<b>${esc(r.dam)}</b>`], ["Tür", r => esc(T(r.species))], ["Irk", r => esc(r.breed || "")],
      ["Yavru küpe no", r => r.needsTag ? `<b class="lvf-warn">${T("Küpelenecek")}</b>` : esc(r.calfTag || (r.alive ? "" : "—"))], ["RFID", r => esc(r.rfid || "")], ["Cinsiyet", r => esc(T(SEX[r.sex] || ""))],
      ["Baba", r => esc(r.sire || "")], ["Canlı", r => r.alive ? T("Evet") : `<b class="lvf-warn">${T("Ölü doğum")}</b>`], ["Doğum ağırlığı (kg)", r => esc(n1(r.weight))], ["Güçlük (1-5)", r => esc(r.ease ?? "")], ["Bildirim", null, "chk"]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("Yavrular mevzuattaki süre içinde küpelenmeli ve doğum TÜRKVET'e bildirilmelidir; ölü doğumlar da kayda geçirilir.")}</p>`,

  "cikis-bildirim": (x, h, {esc, T}) => sec("Çıkan hayvanlar", tbl([["Tarih", r => esc(D(r.date))], ["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["RFID", r => esc(r.rfid || "")], ["Tür", r => esc(T(r.species))],
      ["Irk", r => esc(r.breed || "")], ["Cinsiyet", r => esc(T(SEX[r.sex] || ""))], ["Doğum", r => esc(D(r.birth))], ["Çıkış şekli", r => esc(T(STATUS[r.status] || r.status))], ["Neden / not", r => esc(r.note || "")],
      ["Alıcı / mezbaha / imha yeri", null], ["Bildirim", null, "chk"]], x.rows, x, h), h)
    + sec("Ölüm halinde", checks(["Ölüm nedeni hekimce değerlendirildi", "Nekropsi / numune alındı", "Leş usulüne uygun imha edildi", "Küpe ve pasaport teslim edildi"], h, 2), h),

  "asi-tutanak": (x, h, {esc, T}) => {
    const b = x.extra?.batch;
    return fieldsGrid(["Aşı / ürün adı", "Üretici firma", "Seri / parti no", "Son kullanma tarihi", "Doz ve uygulama yolu", "Soğuk zincir (°C)", "Hastalık / program", "Rapel (tekrar) tarihi"], h, 4).replace(/<b>&nbsp;<\/b>/, b ? `<b>${esc(b.product_name)}</b>` : "<b>&nbsp;</b>")
      + (b ? `<p class="lvf-small"><b>${esc(b.title || b.product_name)}</b> · ${esc(D(b.created_at))}${b.approved_by ? " · " + T("Onaylayan") + ": " + esc(b.approved_by) : ""}</p>` : "")
      + sec("Uygulanan hayvanlar", tbl([["Tarih / saat", r => esc(DT(r.at))], ["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Cinsiyet", r => esc(T(SEX[r.sex] || ""))],
        ["Ürün", r => esc(r.product || (b ? b.product_name : ""))], ["Doz", r => esc(r.dose || "")], ["Yol", r => esc(r.route || "")], ["Seri no", r => esc(r.lot || "")],
        ["Durum", r => r.skipped ? `<b class="lvf-warn">${T("Uygulanmadı")}</b> ${esc(r.skipReason || "")}` : T("Uygulandı")], ["Uygulayan", r => esc(r.by || "")], ["Paraf", null, "sig"]], x.rows, x, h), h)
      + `<div class="lvf-fs c3">${line("Toplam uygulanan", x.blank ? "" : String(x.rows.filter(r => !r.skipped).length), false, h)}${line("Uygulanmayan / gerekçe", x.blank ? "" : String(x.rows.filter(r => r.skipped).length), false, h)}${line("Kullanılan / iade / imha doz", "", false, h)}</div>`;
  },

  "ihbar": (x, h, {esc, T}) => {
    const c = x.extra?.census || {};
    return sec("Şüphelenilen hastalık", checks(NOTIFIABLE, h, 3), h)
      + sec("Mevcut ve etkilenen hayvanlar", `<div class="lvf-tw"><table class="lvf-t"><thead><tr><th>${T("Tür")}</th><th>${T("Mevcut")}</th><th>${T("Dişi")}</th><th>${T("Erkek")}</th><th>${T("Hasta")}</th><th>${T("Ölü")}</th><th>${T("Kesilen / itlaf")}</th></tr></thead><tbody>
        ${(Object.keys(c).length ? Object.values(c) : [{label: "Sığır"}, {label: "Koyun"}, {label: "Keçi"}]).map(s => `<tr><td><b>${esc(T(s.label))}</b></td><td>${esc(s.total ?? "")}</td><td>${esc(s.female ?? "")}</td><td>${esc(s.male ?? "")}</td><td></td><td></td><td></td></tr>`).join("")}</tbody></table></div>`, h)
      + `<div class="lvf-fs c4">${["İlk belirti tarihi", "İhbar tarihi / saati", "Bildirilen kurum", "Konum (enlem, boylam)"].map(l => line(l, l.startsWith("Konum") && x.farm?.lat ? `${x.farm.lat}, ${x.farm.lng}` : "", false, h)).join("")}</div>`
      + sec("Klinik belirtiler", lines(4), h) + sec("Alınan önlemler", checks(["Hasta hayvanlar ayrıldı", "Hayvan giriş-çıkışı durduruldu", "Süt / ürün çıkışı durduruldu", "Dezenfeksiyon başladı", "Numune alındı", "Ziyaretçi girişi kısıtlandı"], h, 3), h)
      + `<div class="lvf-alert">${T("İhbarı mecburi hastalık şüphesinde en yakın il / ilçe tarım ve orman müdürlüğüne gecikmeksizin bildirim yapılır; resmî ekip gelene kadar hayvan, ürün ve araç hareketi yapılmaz. Güncel hastalık listesi için Bakanlık mevzuatını kontrol edin.")}</div>`;
  },

  "kimlik-karti": (x, h, {esc, T}) => {
    const e = x.extra || {}, ev = e.events || [];
    const vax = ev.filter(v => v.kind === "vaccine");
    const rp = e.repro;
    return (rp && x.animal?.sex === "D" ? `<div class="lvf-fs c4">${line("Üreme durumu", rp.label ? T(rp.label) : "", false, h)}${line("Son doğum", D(rp.lastCalving), false, h)}${line("Son tohumlama", D(rp.lastInsem), false, h)}${line("Beklenen doğum", D(rp.expected), false, h)}</div>` : "")
      + `<div class="lvf-fs c2">${line("Süt arınma", wd(e.withdrawal?.milk, h), false, h)}${line("Et arınma", wd(e.withdrawal?.meat, h), false, h)}</div>`
      + sec("Aşılar", tbl([["Tarih", r => esc(D(r.at))], ["Aşı", r => esc(r.data?.product || "")], ["Not", r => esc(r.data?.notes || "")], ["Hekim paraf", null, "sig"]], vax, x, h, {min: x.blank ? 8 : 0}), h)
      + sec("Tedaviler ve ilaç uygulamaları", tbl([["Tarih", r => esc(DT(r.at))], ["Ürün", r => esc(r.product_name)], ["Doz", r => esc(r.dose || "")], ["Yol", r => esc(r.route || "")], ["Seri", r => esc(r.lot_serial || "")],
        ["Süt arınma", r => esc(DT(r.milk_until) || "—")], ["Et arınma", r => esc(DT(r.meat_until) || "—")], ["Uygulayan", r => esc(r.author || "")]], e.admins || [], x, h, {min: x.blank ? 8 : 0}), h)
      + sec("Hastalık / vaka geçmişi", tbl([["Açılış", r => esc(D(r.opened))], ["Şikâyet", r => esc(r.complaint || "")], ["Tanı", r => esc(r.dx_final || r.dx_pre || "")], ["Durum", r => esc(T(r.status === "kapandi" ? "Kapandı" : "Açık"))], ["Sonuç", r => esc(r.outcome || "")]], e.cases || [], x, h, {min: x.blank ? 5 : 0}), h)
      + sec("Laboratuvar", tbl([["Tarih", r => esc(DT(r.taken))], ["Numune", r => esc(r.sample)], ["Test", r => esc(r.test)], ["Laboratuvar", r => esc(r.lab || "")], ["Sonuç", r => esc(r.result || T(r.status === "bekliyor" ? "Bekliyor" : r.status))]], e.labs || [], x, h, {min: x.blank ? 4 : 0}), h);
  },

  "ureme": (x, h, {esc, T}) => sec("Dişi hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Lak.", r => esc(r.lactation)], ["Durum", r => esc(T(r.state || ""))],
    ["Son doğum", r => esc(D(r.lastCalving))], ["Sağım günü (DIM)", r => esc(r.dim ?? "")], ["Son tohumlama", r => esc(D(r.lastInsem))], ["Tohumlama sayısı", r => esc(r.insemCount || "")],
    ["Gebelik muayenesi", r => esc(D(r.pregCheckDue))], ["Beklenen kızgınlık", r => esc(D(r.nextHeat))], ["Beklenen doğum", r => r.expected ? `<b>${esc(D(r.expected))}</b>` : ""],
    ["Kızgınlık (tarih)", null], ["Tohumlama / boğa", null], ["Gebelik sonucu", null]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("Hedefler (sığır): ilk tohumlama doğumdan 50-70 gün sonra, buzağılama aralığı 12-13 ay, gebe kalma başına tohumlama 2'nin altında.")}</p>`,

  "dogum-takvim": (x, h, {esc, T}) => sec("Gebe hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Lak.", r => esc(r.lactation)], ["Son tohumlama", r => esc(D(r.lastInsem))],
    ["Kuruya ayırma", r => r.dry ? T("Kuruda") : esc(D(r.dryOffDue))], ["Beklenen doğum", r => `<b>${esc(D(r.expected))}</b>`], ["Kalan gün", r => r.expected ? esc(String(Math.round((new Date(r.expected) - Date.now()) / 864e5))) : ""],
    ["Doğum bölmesine alındı", null, "chk"], ["Doğum tarihi", null], ["Yavru (cinsiyet / canlı)", null], ["Ağız sütü verildi", null, "chk"]], x.rows, x, h), h)
    + sec("Doğum hazırlığı", checks(["Doğum bölmesi temiz, altlık kuru", "Doğum ipi, eldiven, kayganlaştırıcı hazır", "İyot (göbek) ve ağız sütü (kolostrum) hazır", "Hekim telefonu panoda asılı", "Süt humması riskli inekler işaretli", "Kızgınlık / doğum kamerası kontrol edildi"], h, 3), h),

  "asi-takvim": (x, h, {esc, T}) => {
    const c = x.extra?.census || {};
    const big = !!(c.sigir || c.manda), small = !!(c.koyun || c.keci), none = !Object.keys(c).length;
    const last = (keys) => { const r = (x.rows || []).find(v => keys.some(k => String(v.product).toLocaleLowerCase("tr").includes(k))); return r ? `${D(r.last)} (${r.count})` : ""; };
    const prog = PROGRAM.filter(p => none || p[1] === "hepsi" || (p[1] === "buyuk" && big) || (p[1] === "kucuk" && small));
    return `<div class="lvf-tw"><table class="lvf-t lvf-cal"><thead><tr><th>${T("Aşı / uygulama")}</th><th>${T("Sıklık (öneri)")}</th><th>${T("Son uygulama (kayıt)")}</th>${MONTHS.map(m => `<th class="m">${T(m)}</th>`).join("")}</tr></thead>
      <tbody>${prog.map(p => `<tr><td><b>${esc(T(p[0]))}</b></td><td>${esc(T(p[2]))}</td><td>${x.blank ? "" : esc(last(p[3]))}</td>${MONTHS.map(() => `<td class="m"></td>`).join("")}</tr>`).join("")}
      ${Array(Math.max(3, x.extraRows || 0)).fill(`<tr class="lvf-blank"><td></td><td></td><td></td>${MONTHS.map(() => "<td class=\"m\"></td>").join("")}</tr>`).join("")}</tbody></table></div>`
      + `<p class="lvf-small">${T("Program öneri niteliğindedir; il hayvan sağlığı programı, bölgenin hastalık durumu ve hekim kararı esastır. Uygulanan ayın kutusuna tarih ve paraf yazın.")}</p>`;
  },

  "sut-meme": (x, h, {esc, T}) => sec("Sağmal hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Lak.", r => esc(r.lactation)], ["Son doğum", r => esc(D(r.lastCalving))],
    ["Ort. süt (L)", r => esc(n1(r.milkAvg))], ["Son süt (L)", r => esc(n1(r.milkLast))], ["SHS (bin/mL)", r => r.scc != null ? esc(n1(r.scc / 1000, 0)) : ""],
    ["Son mastitis", r => esc(D(r.mastitisAt))], ["Arınma", r => r.milkWithdrawal ? `<b class="lvf-warn">${esc(DT(r.milkUntil) || T("Bilinmiyor"))}</b>` : ""],
    ["CMT SÖ", null, "q"], ["CMT SA", null, "q"], ["CMT RÖ", null, "q"], ["CMT RA", null, "q"], ["Süt (L)", null]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("CMT: N negatif, T iz, 1-2-3 artan reaksiyon. SÖ sol ön, SA sol arka, RÖ sağ ön, RA sağ arka. SHS 200 bin/mL üzeri subklinik mastitis şüphesidir.")}</p>`,

  "tartim": (x, h, {esc, T}) => sec("Hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Cins.", r => esc(T(SEX[r.sex] || ""))], ["Grup", r => esc(r.group || "")], ["Yaş", r => esc(ageOf(r.birth))],
    ["Önceki (kg)", r => esc(n1(r.prev))], ["Son (kg)", r => esc(n1(r.last))], ["Son tartım", r => esc(D(r.lastAt))], ["GCAA (kg/gün)", r => r.adg != null ? esc(n1(r.adg, 2)) : ""], ["BCS", r => esc(n1(r.bcs))],
    ["Yeni tartım (kg)", null], ["Tarih", null], ["Not", null]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("GCAA: günlük canlı ağırlık artışı. Tartımı aynı saatte ve aç karnına yapın; şerit ölçümü tahmini kabul edilir.")}</p>`,

  "buzagi": (x, h, {esc, T}) => sec("Genç hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Cins.", r => esc(T(SEX[r.sex] || ""))], ["Doğum", r => esc(D(r.birth))], ["Ana", r => esc(r.dam || "")],
    ["Kolostrum (L / saat)", r => r.colostrum ? esc(`${n1(r.colostrum.liters)} / ${n1(r.colostrum.hours, 0)}`) : ""], ["Brix / serum TP", r => r.colostrum ? esc([n1(r.colostrum.brix), n1(r.colostrum.tp)].filter(Boolean).join(" / ")) : ""],
    ["Doğum ağ. (kg)", r => esc(n1(r.birthWeight))], ["Son ağ. (kg)", r => esc(n1(r.lastWeight))], ["Sütten kesim", r => esc(D(r.weaning))], ["Aşılar", r => esc((r.vaccines || []).join(" / "))],
    ["İshal / pnömoni", null], ["Not", null]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("Hedef: doğumdan sonraki ilk 2 saatte vücut ağırlığının %10-12'si kadar kaliteli (Brix 22 ve üzeri) ağız sütü; sütten kesimde doğum ağırlığının 2 katı.")}</p>`,

  "sayim": (x, h, {esc, T}) => `<div class="lvf-fs c4">${line("Sayım tarihi", "", false, h)}${line("Kayıttaki mevcut", x.blank ? "" : String(x.rows.length), false, h)}${line("Sayılan", "", false, h)}${line("Fark", "", false, h)}</div>`
    + sec("Hayvan listesi", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["RFID", r => esc(r.rfid || "")], ["Tür", r => esc(T(r.species))], ["Irk", r => esc(r.breed || "")], ["Cins.", r => esc(T(SEX[r.sex] || ""))],
      ["Doğum", r => esc(D(r.birth))], ["Grup", r => esc(r.group || "")], ["Var", null, "chk"], ["Küpe düşük", null, "chk"], ["Not", null]], x.rows, x, h), h),

  "kucukbas": (x, h, {esc, T}) => sec("Koyun ve keçiler", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Cins.", r => esc(T(SEX[r.sex] || ""))], ["Grup", r => esc(r.group || "")],
    ["FAMACHA", r => r.famacha != null ? esc(`${n1(r.famacha, 0)} (${D(r.famachaAt)})`) : ""], ["EPG", r => esc(n1(r.epg, 0))], ["BCS", r => esc(n1(r.bcs))], ["Ağırlık (kg)", r => esc(n1(r.weight))],
    ["Kırkım", r => esc(D(r.shearing))], ["Koç / teke", r => r.ram ? esc(`${r.ram} (${D(r.ramAt)})`) : ""], ["Yeni FAMACHA", null, "q"], ["İlaçlandı", null, "chk"], ["Not", null]], x.rows, x, h), h)
    + `<p class="lvf-small">${T("FAMACHA 1-2 normal, 3 sınırda, 4-5 anemik: yalnız 4-5 (ve gerekirse 3) olanları ilaçlayın; direnç gelişimini yavaşlatır.")}</p>`,

  "muayene": (x, h, {esc, T}) => {
    const e = x.extra || {}, last = (e.exams || [])[0], open = (e.cases || []).find(c => c.status !== "kapandi");
    return `<div class="lvf-fs c3">${line("Muayene tarihi / saati", "", false, h)}${line("Başvuru şekli", "", false, h)}${line("Açık vaka", open ? `${D(open.opened)} ${open.complaint || open.dx_pre || ""}` : "", false, h)}</div>`
      + sec("Anamnez", `<div class="lvf-fs c3">${["Şikâyet", "Başlangıç", "Yem / su tüketimi", "Süt verimindeki değişim", "Son doğum / gebelik", "Önceki tedaviler"].map(l => line(l, "", false, h)).join("")}</div>${lines(2)}`, h)
      + sec("Vital bulgular", `<div class="lvf-fs c4">${[["Ateş (°C)", "temp"], ["Nabız (/dk)", "pulse"], ["Solunum (/dk)", "resp"], ["Rumen hareketi (/2 dk)", "rumen"], ["BCS (1-5)", "bcs"], ["Canlı ağırlık (kg)", "weight"], ["Mukoza", "mucosa"], ["Dehidrasyon", "hydration"]].map(([l]) => line(l, "", false, h)).join("")}</div>`
        + (last ? `<p class="lvf-small">${T("Önceki muayene")}: ${esc(DT(last.at))} · ${T("Ateş")} ${esc(n1(last.temp))} · ${T("Nabız")} ${esc(last.pulse ?? "")} · ${T("Solunum")} ${esc(last.resp ?? "")}${last.findings ? " · " + esc(last.findings) : ""}</p>` : ""), h)
      + sec("Sistem muayenesi", `<div class="lvf-sys">${["Genel durum / davranış", "Sindirim (rumen, dışkı)", "Solunum", "Dolaşım", "Meme", "Üreme", "Ayak / hareket", "Deri / parazit", "Sinir sistemi", "Üriner sistem"].map(s => `<div><b>${T(s)}</b><span>${box}${T("Normal")}</span><span>${box}${T("Bulgu")}:</span><i></i></div>`).join("")}</div>`, h)
      + sec("Değerlendirme", `<div class="lvf-fs c2">${line("Ön tanı / ayırıcı tanı", "", true, h)}${line("Kesin tanı", "", true, h)}${line("İstenen tetkikler", "", true, h)}${line("Prognoz", "", false, h)}${line("Kontrol tarihi", "", false, h)}</div>`, h)
      + sec("Tedavi", tbl([["Ürün", null], ["Doz", null], ["Yol", null], ["Süre", null], ["Süt arınma", null], ["Et arınma", null]], [], {extraRows: 5}, h), h)
      + `<div class="lvf-fs c2">${line("Süt arınma (mevcut)", wd(e.withdrawal?.milk, h), false, h)}${line("Et arınma (mevcut)", wd(e.withdrawal?.meat, h), false, h)}</div>`;
  },

  "recete": (x, h, {esc, T}) => {
    const rows = x.rows || [];
    return sec("Tanı", `<div class="lvf-fs c2">${line("Tanı", rows[0]?.dx_final || rows[0]?.dx_pre || "", true, h)}</div>`, h)
      + sec("İlaçlar ve kullanım talimatı", tbl([["İlaç (ticari ad)", r => `<b>${esc(r.product_name)}</b>`], ["Doz", r => esc(r.dose || n1(r.qty_each, 2))], ["Yol", r => esc(r.route || "")],
        ["Sıklık", r => r.every_h ? esc(r.every_h >= 24 && r.every_h % 24 === 0 ? T("{n} günde bir").replace("{n}", r.every_h / 24) : `${r.every_h} ${T("saatte bir")}`) : ""], ["Toplam doz", r => esc(r.doses ?? "")],
        ["Başlangıç", r => esc(DT(r.starts))], ["Süt arınma (saat)", r => r.milk_h != null ? esc(r.milk_h) : `<b class="lvf-warn">${T("Hekime sorun")}</b>`], ["Et arınma (saat)", r => r.meat_h != null ? esc(r.meat_h) : `<b class="lvf-warn">${T("Hekime sorun")}</b>`],
        ["Not", r => esc(r.note || "")]], rows, x, h, {min: x.blank ? 5 : 0}), h)
      + sec("İşletme sahibine talimat", checks(["İlaçları tam süre ve belirtilen dozda kullanın", "Tedavi süresince ve arınma bitene kadar sütü tanka katmayın", "Arınma bitmeden kesime göndermeyin", "Kullanılan şişe ve iğneleri ayrı atık kabına atın", "Belirtiler kötüleşirse hekimi arayın", "Tedavi takip kartını doldurun"], h, 2), h);
  },

  "tedavi-takip": (x, h, {esc, T}) => {
    const rows = (x.rows || []).length ? x.rows : [null, null, null];
    const days = 10;
    return `<div class="lvf-tw"><table class="lvf-t lvf-cal"><thead><tr><th>${T("İlaç / doz / yol")}</th><th>${T("Sıklık")}</th>${Array.from({length: days}, (_, i) => `<th class="m">${T("Gün")} ${i + 1}<br><small>__/__</small></th>`).join("")}</tr></thead>
      <tbody>${rows.map(r => `<tr${r ? "" : ' class="lvf-blank"'}><td>${r ? `<b>${esc(r.product_name)}</b><br><small>${esc([r.dose || n1(r.qty_each, 2), r.route].filter(Boolean).join(" · "))}</small>` : ""}</td><td>${r?.every_h ? esc(r.every_h + " " + T("saat")) : ""}</td>${Array.from({length: days}, () => `<td class="m">${box}<small>${T("saat")}</small><br>${box}<small>${T("paraf")}</small></td>`).join("")}</tr>`).join("")}</tbody></table></div>`
      + sec("Günlük gözlem", tbl([["Tarih", null], ["Ateş (°C)", null], ["İştah", null], ["Süt (L)", null], ["Dışkı", null], ["Not / hekime bildirim", null]], [], {extraRows: 6}, h, {num: false}), h)
      + `<div class="lvf-alert">${T("Son doz tarihinden sonra arınma süresi bitene kadar süt ve et kullanılmaz.")} ${x.extra?.withdrawal?.milk?.active ? T("Süt arınma bitişi") + ": <b>" + esc(wd(x.extra.withdrawal.milk, h)) + "</b>" : ""} ${x.extra?.withdrawal?.meat?.active ? T("Et arınma bitişi") + ": <b>" + esc(wd(x.extra.withdrawal.meat, h)) + "</b>" : ""}</div>`;
  },

  "meme-tirnak": (x, h, {esc, T}) => {
    const m = (x.extra?.mastitis || [])[0], hf = (x.extra?.hoof || [])[0];
    const Q = [["SO", "Sol ön"], ["SA", "Sol arka"], ["RO", "Sağ ön"], ["RA", "Sağ arka"]];
    const qd = k => m?.data?.quarters?.[k];
    const fd = k => hf?.data?.feet?.[k];
    return sec("Meme muayenesi", `<div class="lvf-udder">${Q.map(([k, l]) => `<div class="lvf-q"><b>${T(l)}</b>
        <span>${T("CMT")}: ${["N", "T", "1", "2", "3"].map(v => `<em class="${qd(k)?.cmt === v ? "on" : ""}">${v}</em>`).join("")}</span>
        <span>${T("Süt")}: ${["normal", "pihti", "sulu", "kanli", "irin"].map(v => `<em class="${qd(k)?.milk === v ? "on" : ""}">${T({normal: "Normal", pihti: "Pıhtı", sulu: "Sulu", kanli: "Kanlı", irin: "İrinli"}[v])}</em>`).join("")}</span>
        <span>${T("Derece")}: ${["1", "2", "3"].map(v => `<em class="${qd(k)?.grade === v ? "on" : ""}">${v}</em>`).join("")} ${box}${T("Kör")}</span></div>`).join("")}</div>
      <div class="lvf-fs c3">${line("Somatik hücre (SHS)", m?.data?.scc ? n1(m.data.scc, 0) : "", false, h)}${line("Kültür / antibiyogram", m?.data?.culture || "", false, h)}${line("Son mastitis kaydı", m ? DT(m.at) : "", false, h)}</div>`, h)
      + sec("Ayak ve tırnak muayenesi", `<div class="lvf-fs c3">${line("Lokomosyon skoru (1-5)", hf?.num != null ? n1(hf.num, 0) : "", false, h)}${line("Tırnak bakımcısı", hf?.data?.trimmer || "", false, h)}${line("Kontrol tarihi", D(hf?.data?.recheck), false, h)}</div>`
        + tbl([["Ayak", r => `<b>${T(r[1])}</b>`], ["Tırnak (iç / dış)", r => esc(fd(r[0])?.claw || "")], ["Bölge (1-11)", r => esc(fd(r[0])?.zone || "")], ["Lezyon", r => esc(fd(r[0])?.lesion || "")],
          ["Tedavi", r => esc(fd(r[0])?.treatment || "")], ["Takoz", r => fd(r[0])?.block ? "✓" : box], ["Bandaj", r => fd(r[0])?.bandage ? "✓" : box]], Q, {...x, extraRows: 0}, h, {num: false}), h)
      + `<p class="lvf-small">${T("Bölge numaraları ICAR tırnak sağlığı atlasına göredir. Lezyon örnekleri: taban ülseri, beyaz çizgi hastalığı, dijital dermatit, interdijital flegmon, tırnak çatlağı.")}</p>`;
  },

  "numune": (x, h, {esc, T}) => `<div class="lvf-fs c4">${["Gönderilen laboratuvar", "Gönderim tarihi / saati", "Taşıma (soğuk zincir °C)", "Kargo / takip no"].map(l => line(l, "", false, h)).join("")}</div>`
    + sec("Numuneler", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Tür", r => esc(T(r.species))], ["Cins.", r => esc(T(SEX[r.sex] || ""))], ["Numune türü", r => esc(r.sample)], ["İstenen test", r => esc(r.test)],
      ["Yöntem", r => esc(r.method || "")], ["Alınma", r => esc(DT(r.taken))], ["Laboratuvar", r => esc(r.lab || "")], ["Kap / tüp no", null], ["Uygun geldi", null, "chk"]], x.rows, x, h), h)
    + sec("Klinik bilgi ve ön tanı", lines(3), h)
    + sec("Numune kontrol", checks(["Tüpler küpe no ile etiketli", "Kan (EDTA / serum) ayrı", "Süt numunesi steril ve soğuk", "Doku numunesi formalinde", "Ambalaj sızdırmaz", "İstek formu numuneyle birlikte"], h, 3), h),

  "sevk-konsultasyon": (x, h, {esc, T}) => {
    const e = x.extra || {};
    return `<div class="lvf-fs c3">${line("Sevk edilen hekim / kurum", "", false, h)}${line("Sevk tarihi", "", false, h)}${line("Aciliyet", "", false, h)}</div>`
      + sec("Sevk nedeni ve istenen", lines(3), h)
      + sec("Vaka geçmişi", tbl([["Açılış", r => esc(D(r.opened))], ["Şikâyet", r => esc(r.complaint || "")], ["Ön tanı", r => esc(r.dx_pre || "")], ["Kesin tanı", r => esc(r.dx_final || "")], ["Durum", r => esc(T(r.status === "kapandi" ? "Kapandı" : "Açık"))]], e.cases || [], {...x, extraRows: x.blank ? 3 : 0}, h), h)
      + sec("Son muayeneler", tbl([["Tarih", r => esc(DT(r.at))], ["Ateş", r => esc(n1(r.temp))], ["Nabız", r => esc(r.pulse ?? "")], ["Solunum", r => esc(r.resp ?? "")], ["Rumen", r => esc(r.rumen ?? "")], ["BCS", r => esc(n1(r.bcs))], ["Bulgular", r => esc(r.findings || "")]], (e.exams || []).slice(0, 5), {...x, extraRows: x.blank ? 3 : 0}, h), h)
      + sec("Uygulanan tedaviler", tbl([["Tarih", r => esc(DT(r.at))], ["Ürün", r => esc(r.product_name)], ["Doz", r => esc(r.dose || "")], ["Yol", r => esc(r.route || "")]], (e.admins || []).slice(0, 12), {...x, extraRows: x.blank ? 4 : 0}, h), h)
      + sec("Laboratuvar sonuçları", tbl([["Tarih", r => esc(DT(r.taken))], ["Test", r => esc(r.test)], ["Sonuç", r => esc(r.result || T("Bekliyor"))]], e.labs || [], {...x, extraRows: x.blank ? 3 : 0}, h), h)
      + sec("Konsültasyon yanıtı", lines(4), h);
  },

  "nekropsi": (x, h, {T}) => `<div class="lvf-fs c4">${["Ölüm tarihi / saati", "Nekropsi tarihi / saati", "Ölüm ile nekropsi arası (saat)", "Ölüm şekli (ani / hastalık / ötanazi)"].map(l => line(l, "", false, h)).join("")}</div>`
    + sec("Öykü", lines(3), h)
    + sec("Dış muayene", checks(["Kadavra kondisyonu iyi", "Doğal deliklerden kanama", "Şişkinlik (timpani)", "Dehidrasyon", "Dış parazit", "Travma / yara", "Sarılık", "Ödem"], h, 4), h)
    + sec("Sistem bulguları", `<div class="lvf-sys">${["Deri ve deri altı", "Ağız, yemek borusu, ön mideler", "Abomasum ve bağırsaklar", "Karaciğer ve safra", "Solunum sistemi", "Kalp ve damarlar", "Böbrek ve idrar yolları", "Üreme organları / fetüs", "Lenf düğümleri ve dalak", "Kas-iskelet ve eklemler", "Beyin / omurilik", "Meme"].map(s => `<div><b>${T(s)}</b><span>${box}${T("Normal")}</span><span>${box}${T("Bulgu")}:</span><i></i></div>`).join("")}</div>`, h)
    + sec("Alınan numuneler", tbl([["Doku / organ", null], ["Saklama (formalin / soğuk)", null], ["Test", null], ["Laboratuvar", null]], [], {extraRows: 5}, h), h)
    + sec("Ön tanı ve sonuç", lines(3), h)
    + `<div class="lvf-alert">${T("Şarbon şüphesinde (doğal deliklerden pıhtılaşmayan kan, hızlı şişkinlik) kadavra AÇILMAZ; resmî bildirim yapılır.")}</div>`,

  "saha-ziyaret": (x, h, {esc, T}) => {
    const e = x.extra || {}, c = e.census || {};
    return `<div class="lvf-fs c4">${line("Ziyaret tarihi", x.blank ? "" : D(e.today), false, h)}${line("Varış / ayrılış saati", "", false, h)}${line("Ziyaret amacı", "", false, h)}${line("Görüşülen kişi", "", false, h)}</div>`
      + sec("Mevcut", `<div class="lvf-fs c4">${(Object.keys(c).length ? Object.values(c) : [{label: "Sığır"}, {label: "Koyun"}, {label: "Keçi"}, {label: "Manda"}]).map(s => line(s.label, s.total != null ? `${s.total} (${T("Dişi")} ${s.female || 0} / ${T("Erkek")} ${s.male || 0})` : "", false, h)).join("")}</div>`, h)
      + sec("Açık vakalar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Açılış", r => esc(D(r.opened))], ["Sistem", r => esc(T(r.sys || ""))], ["Sorun", r => esc(r.problem || "")], ["Bugünkü durum", null], ["Karar", null]], e.openCases || [], {...x, extraRows: x.blank ? 6 : 2}, h), h)
      + sec("14 gün içindeki işler", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["İş", r => esc(T(r.task))], ["Tarih", r => esc(D(r.due))], ["Yapıldı", null, "chk"], ["Not", null]], e.tasks || [], {...x, extraRows: x.blank ? 6 : 2}, h), h)
      + sec("Arınmadaki hayvanlar", tbl([["Küpe no", r => `<b>${esc(r.tag)}</b>`], ["Süt serbest", r => r.milk ? esc(wd(r.milk, h)) : ""], ["Et serbest", r => r.meat ? esc(wd(r.meat, h)) : ""], ["Ürün", r => esc((r.products || []).join(", "))]], e.withdrawals || [], {...x, extraRows: x.blank ? 3 : 0}, h), h)
      + sec("Sürü sağlığı kontrolü", checks(["Su kaynakları temiz ve yeterli", "Yemlik alanı yeterli", "Altlık kuru ve temiz", "Havalandırma yeterli", "Sağım hijyeni uygun", "Ayak banyosu çalışıyor", "Buzağı bölmeleri temiz", "Biyogüvenlik (giriş, dezenfeksiyon)", "İlaç dolabı düzenli, SKT uygun", "Kayıtlar güncel"], h, 2), h)
      + sec("Hekim önerileri", lines(4), h);
  }
};

/* CSV: [başlıklar, satırlar] */
const CSV = {
  "ilac-defteri": x => [["Tarih", "Küpe no", "Tür", "Tanı / neden", "Ürün", "Seri", "SKT", "Doz", "Yol", "Süt arınma bitişi", "Et arınma bitişi", "Uygulayan"],
    x.rows.map(r => [r.at, r.tag, r.species, r.reason, r.product, r.lot, r.expiry, r.dose || r.qty, r.route, r.unknownWd ? "?" : r.milkUntil, r.meatUntil, r.by])],
  "arinma": x => [["Küpe no", "Tür", "Grup", "Ürünler", "Süt serbest", "Et serbest"], x.rows.map(r => [r.tag, r.species, r.group, (r.products || []).join(", "), r.milk?.until || (r.milk?.active ? "?" : ""), r.meat?.until || (r.meat?.active ? "?" : "")])],
  "sevk": x => [["Küpe no", "RFID", "Tür", "Irk", "Cinsiyet", "Doğum", "Arınma", "Son aşılar"], x.rows.map(r => [r.tag, r.rfid, r.species, r.breed, r.sex, r.birth, r.withdrawal ? "VAR" : "", (r.vaccines || []).join(" / ")])],
  "dogum-bildirim": x => [["Doğum tarihi", "Ana küpe no", "Tür", "Irk", "Yavru küpe no", "RFID", "Cinsiyet", "Baba", "Canlı", "Doğum ağırlığı"], x.rows.map(r => [r.date, r.dam, r.species, r.breed, r.calfTag, r.rfid, r.sex, r.sire, r.alive ? 1 : 0, r.weight])],
  "cikis-bildirim": x => [["Tarih", "Küpe no", "RFID", "Tür", "Irk", "Cinsiyet", "Doğum", "Çıkış şekli", "Neden / not"], x.rows.map(r => [r.date, r.tag, r.rfid, r.species, r.breed, r.sex, r.birth, r.status, r.note])],
  "asi-tutanak": x => [["Tarih", "Küpe no", "Tür", "Ürün", "Doz", "Yol", "Seri no", "Uygulandı", "Uygulayan"], x.rows.map(r => [r.at, r.tag, r.species, r.product || x.extra?.batch?.product_name || "", r.dose, r.route, r.lot, r.skipped ? 0 : 1, r.by])],
  "ureme": x => [["Küpe no", "Tür", "Laktasyon", "Durum", "Son doğum", "DIM", "Son tohumlama", "Tohumlama sayısı", "Gebelik muayenesi", "Beklenen kızgınlık", "Beklenen doğum"],
    x.rows.map(r => [r.tag, r.species, r.lactation, r.state, r.lastCalving, r.dim, r.lastInsem, r.insemCount, r.pregCheckDue, r.nextHeat, r.expected])],
  "dogum-takvim": x => [["Küpe no", "Tür", "Laktasyon", "Son tohumlama", "Kuruya ayırma", "Beklenen doğum"], x.rows.map(r => [r.tag, r.species, r.lactation, r.lastInsem, r.dry ? "Kuruda" : r.dryOffDue, r.expected])],
  "sut-meme": x => [["Küpe no", "Laktasyon", "Son doğum", "Ort. süt (L)", "Son süt (L)", "SHS", "Son mastitis", "Süt arınma"], x.rows.map(r => [r.tag, r.lactation, r.lastCalving, r.milkAvg, r.milkLast, r.scc, r.mastitisAt, r.milkWithdrawal ? (r.milkUntil || "?") : ""])],
  "tartim": x => [["Küpe no", "Tür", "Cinsiyet", "Grup", "Doğum", "Önceki (kg)", "Son (kg)", "Son tartım", "GCAA", "BCS"], x.rows.map(r => [r.tag, r.species, r.sex, r.group, r.birth, r.prev, r.last, r.lastAt, r.adg, r.bcs])],
  "buzagi": x => [["Küpe no", "Cinsiyet", "Doğum", "Ana", "Kolostrum (L)", "Kolostrum saat", "Brix", "Serum TP", "Doğum ağ.", "Son ağ.", "Sütten kesim"],
    x.rows.map(r => [r.tag, r.sex, r.birth, r.dam, r.colostrum?.liters, r.colostrum?.hours, r.colostrum?.brix, r.colostrum?.tp, r.birthWeight, r.lastWeight, r.weaning])],
  "sayim": x => [["Küpe no", "RFID", "Tür", "Irk", "Cinsiyet", "Doğum", "Grup", "Renk"], x.rows.map(r => [r.tag, r.rfid, r.species, r.breed, r.sex, r.birth, r.group, r.color])],
  "kucukbas": x => [["Küpe no", "Tür", "Cinsiyet", "Grup", "FAMACHA", "EPG", "BCS", "Ağırlık", "Kırkım", "Koç / teke"], x.rows.map(r => [r.tag, r.species, r.sex, r.group, r.famacha, r.epg, r.bcs, r.weight, r.shearing, r.ram])],
  "numune": x => [["Küpe no", "Tür", "Numune türü", "Test", "Yöntem", "Alınma", "Laboratuvar"], x.rows.map(r => [r.tag, r.species, r.sample, r.test, r.method, r.taken, r.lab])]};
