// Ürün ve Stok formu: Bakanlık ruhsatlı veteriner ilaç kataloğundan seçerek ürün kartı oluşturma (kedi-köpek ve büyükbaş klinikleri ortak).
// Seçimde ad Bakanlık kaydındaki hâliyle yazılır; tür (İlaç/Aşı), ruhsat sahibi, ilaç grubu, ambalaj ve birim boşsa doldurulur.
// Doz ve arınma bilgileri yalnız gösterilir (öneri niteliğinde, prospektüsle doğrulanır); forma sayı olarak yazılmaz.
const CSS = `.vz-dc{grid-column:1/-1;border:1px dashed color-mix(in srgb,currentColor 28%,transparent);border-radius:14px;padding:12px 14px;margin:0 0 6px;background:color-mix(in srgb,currentColor 3%,transparent)}
.vz-dc-head{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:baseline;margin-bottom:8px}.vz-dc-head b{font-size:.95rem}.vz-dc-head small{opacity:.7}
.vz-dc input[type=search]{width:100%;min-height:44px;box-sizing:border-box}
.vz-dc ul{list-style:none;margin:6px 0 0;padding:0;max-height:320px;overflow:auto;border-radius:10px}
.vz-dc li button{all:unset;box-sizing:border-box;display:block;width:100%;padding:9px 10px;border-radius:10px;cursor:pointer;line-height:1.35}
.vz-dc li button:hover,.vz-dc li button:focus-visible{background:color-mix(in srgb,currentColor 8%,transparent);outline:none}
.vz-dc li b{display:block}.vz-dc li small{display:block;opacity:.72;overflow-wrap:anywhere}
.vz-dc-chip{display:inline-block;font-size:.72rem;padding:1px 7px;border-radius:999px;margin:3px 4px 0 0;background:color-mix(in srgb,currentColor 10%,transparent)}
.vz-dc-card{margin-top:10px;padding:10px 12px;border-radius:12px;background:color-mix(in srgb,currentColor 6%,transparent);font-size:.88rem;line-height:1.45}
.vz-dc-card dl{display:grid;grid-template-columns:minmax(90px,auto) 1fr;gap:3px 12px;margin:6px 0}.vz-dc-card dt{opacity:.7}.vz-dc-card dd{margin:0;overflow-wrap:anywhere}
.vz-dc-card .vz-dc-warn{margin:6px 0 0;font-size:.8rem;opacity:.85}.vz-dc-x{float:right}`;

const ROUTE = {IM: "Kas içi", SC: "Deri altı", IV: "Damar içi", PO: "Ağızdan", IMM: "Meme içi", Intrauterin: "Rahim içi", Intravajinal: "Vajina içi",
  "Pour-on": "Sırta dökme", "Spot-on": "Ense damla", ID: "Deri içi", IP: "Karın içi", "Intraartiküler": "Eklem içi", Intranazal: "Burun içi", Göz: "Göz", Kulak: "Kulak", Topikal: "Deri üzeri"};
const SP = {sigir: "Sığır", manda: "Manda", koyun: "Koyun", keci: "Keçi", kanatli: "Kanatlı", at: "At", domuz: "Domuz", diger: "Diğer (kedi, köpek vb.)"};

const wdText = (h, T) => h == null ? null : h === 0 ? T("Sıfır") : h % 24 === 0 ? `${h / 24} ${T("gün")}` : `${h} ${T("saat")}`;

export function attachDrugPick(form, {api, tr, esc}) {
  if (!form || form.querySelector(".vz-dc")) return;
  const T = s => tr(s);
  if (!document.getElementById("vz-dc-css")) { const s = document.createElement("style"); s.id = "vz-dc-css"; s.textContent = CSS; document.head.append(s); }
  const first = form.querySelector('[name="category"]')?.closest(".form-field");
  if (!first) return;
  const box = document.createElement("div");
  box.className = "vz-dc";
  box.innerHTML = `<div class="vz-dc-head"><b>${esc(T("Bakanlık ilaç kataloğundan seç"))}</b><small>${esc(T("Ruhsatlı veteriner ilaçları: ad, etken madde veya ATCvet koduyla arayın."))}</small></div>
    <input type="search" autocomplete="off" enterkeyhint="search" data-dc-q placeholder="${esc(T("Örn. amoksisilin, Advocine, QJ01"))}" aria-label="${esc(T("Bakanlık ilaç kataloğunda ara"))}">
    <ul data-dc-res role="listbox" hidden></ul><div data-dc-card hidden></div>`;
  first.before(box);
  const q = box.querySelector("[data-dc-q]"), res = box.querySelector("[data-dc-res]"), card = box.querySelector("[data-dc-card]");
  let timer = 0, seq = 0, last = [];

  const getJson = async url => { const r = await api(url); const d = await r.json().catch(() => ({})); if (!r.ok) throw new Error(d.error || T("Katalog şu an açılamadı.")); return d; };
  const search = async () => {
    const term = q.value.trim(), my = ++seq;
    if (term.length < 2) { res.hidden = true; res.innerHTML = ""; return; }
    try {
      const d = await getJson("/api/drug-catalog?limit=12&q=" + encodeURIComponent(term));
      if (my !== seq) return;
      last = d.drugs || [];
      res.innerHTML = last.length ? last.map((x, i) => `<li><button type="button" role="option" data-i="${i}"><b>${esc(x.name)}</b>
        <small>${esc([x.actives, x.form].filter(Boolean).join(" · "))}</small><small>${esc(x.holder || "")}</small>
        ${(x.species || []).map(s => `<span class="vz-dc-chip">${esc(T(SP[s] || s))}</span>`).join("")}${(x.routes || []).slice(0, 4).map(r => `<span class="vz-dc-chip">${esc(T(ROUTE[r] || r))}</span>`).join("")}</button></li>`).join("")
        : `<li><small>${esc(T("Katalogda bulunamadı. Adı elle yazabilirsiniz."))}</small></li>`;
      res.hidden = false;
    } catch (e) { if (my === seq) { res.innerHTML = `<li><small>${esc(e.message)}</small></li>`; res.hidden = false; } }
  };
  q.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(search, 260); });
  q.addEventListener("keydown", e => { if (e.key === "Enter") { e.preventDefault(); clearTimeout(timer); search(); } if (e.key === "Escape") { res.hidden = true; } });

  const set = (name, value, onlyEmpty) => {
    const el = form.querySelector(`[name="${name}"]`);
    if (!el || value == null || value === "" || el.readOnly || el.disabled) return;
    if (onlyEmpty && String(el.value || "").trim() !== "" && !(el.tagName === "SELECT" && el.selectedIndex <= 0)) return;
    if (el.tagName === "SELECT" && ![...el.options].some(o => o.value === value)) return;
    el.value = String(value).slice(0, Number(el.maxLength) > 0 ? Number(el.maxLength) : 180);
    el.dispatchEvent(new Event("input", {bubbles: true})); el.dispatchEvent(new Event("change", {bubbles: true}));
  };
  const unitFor = form => /tablet|kapsül|bolus|pastil/i.test(form) ? "Adet" : /enjeksiyon|çözelti|süspansiyon|solüsyon|şurup|emülsiyon|losyon|pour|spot/i.test(form) ? "Şişe" : /toz|granül|premiks/i.test(form) ? "Paket" : "";

  res.addEventListener("click", async e => {
    const b = e.target.closest("button[data-i]"); if (!b) return;
    const x = last[Number(b.dataset.i)]; if (!x) return;
    res.hidden = true; q.value = x.name;
    let full = x;
    try { full = {...x, ...(await getJson("/api/drug-catalog?id=" + encodeURIComponent(x.id))).drug}; } catch {}
    const vaccine = /^QI/i.test(full.atc || "") || /aşı|vaccin/i.test(full.group || "");
    set("category", vaccine ? "Aşı" : "İlaç", false);
    set("name", full.name, false);
    set("brand", (full.holder || "").slice(0, 80), true);
    set("family", full.group || "", true);
    set("pack", (full.pack || [])[0] || "", true);
    set("unit", vaccine ? "Doz" : unitFor(full.form || ""), true);
    const wd = Object.entries(full.wd || {}).map(([s, w]) => {
      const parts = [w.milkBanned ? T("Sağmal hayvanda kullanılmaz") : wdText(w.milk, T) != null ? `${T("Süt")} ${wdText(w.milk, T)}` : null,
        w.foodBanned ? T("Gıda değeri olan hayvanlarda kullanılmaz") : wdText(w.meat, T) != null ? `${T("Et")} ${wdText(w.meat, T)}` : null].filter(Boolean);
      return parts.length ? `${T(SP[s] || s)}: ${parts.join(", ")}` : null;
    }).filter(Boolean);
    const dose = (full.dose || []).slice(0, 2).map(d => d.text).filter(Boolean);
    card.innerHTML = `<button type="button" class="ghost small vz-dc-x" data-dc-x aria-label="${esc(T("Kapat"))}">×</button><b>${esc(full.name)}</b>
      <dl><dt>${esc(T("Etken madde"))}</dt><dd>${esc(full.actives || "—")}</dd>
      <dt>${esc(T("Farmasötik şekil"))}</dt><dd>${esc(full.form || "—")}</dd>
      <dt>${esc(T("Hedef türler"))}</dt><dd>${esc(full.speciesSite || (full.species || full.sp || []).map(s => T(SP[s] || s)).join(", ") || "—")}</dd>
      <dt>${esc(T("Uygulama yolu"))}</dt><dd>${esc((full.routes || []).map(r => T(ROUTE[r] || r)).join(", ") || full.routesSite || "—")}</dd>
      ${full.atc ? `<dt>ATCvet</dt><dd>${esc(full.atc)}</dd>` : ""}
      ${wd.length ? `<dt>${esc(T("Arınma süresi"))}</dt><dd>${wd.map(esc).join("<br>")}</dd>` : ""}
      ${dose.length ? `<dt>${esc(T("Doz (prospektüs)"))}</dt><dd>${dose.map(t => esc(t.slice(0, 260))).join("<br>")}</dd>` : ""}
      ${(full.pack || []).length ? `<dt>${esc(T("Ambalaj"))}</dt><dd>${esc(full.pack.join(", "))}</dd>` : ""}</dl>
      <p class="vz-dc-warn">${esc(T("Doz ve arınma bilgileri prospektüsten otomatik okunmuştur; uygulamadan önce prospektüsle doğrulayın."))}</p>`;
    card.hidden = false; card.className = "vz-dc-card";
    card.querySelector("[data-dc-x]").onclick = () => { card.hidden = true; };
    form.querySelector('[name="price"]')?.focus();
  });
  box.addEventListener("focusout", e => { if (!box.contains(e.relatedTarget)) setTimeout(() => { if (!box.contains(document.activeElement)) res.hidden = true; }, 160); });
}
