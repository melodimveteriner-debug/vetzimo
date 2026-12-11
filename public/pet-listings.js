// Hayvan ilanları: sahiplendirme (yuva arıyor), kayıp, bulundu, çiftleştirme (eş arıyor).
// Klinik uygulaması ("İlanlar" sayfası + hasta kartından hazır doldurulmuş ilan) ve hasta sahibi panelinde ortak bileşen.
// Kalp çerçeve: çiftleştirmede erkek mavi, dişi pembe renk geçişli. "Web sitemizde yayınlansın" kutusu varsayılan işaretli.
const KINDS = [
  {id: "adopt", label: "Yuva arıyor", long: "Sahiplendirme", icon: "🏡", color: "#0f9d6b"},
  {id: "lost", label: "Kayıp", long: "Kayıp ilanı", icon: "🔎", color: "#e0342b"},
  {id: "found", label: "Bulundu", long: "Bulunan hayvan", icon: "📍", color: "#1f7ae0"},
  {id: "mate", label: "Eş arıyor", long: "Çiftleştirme", icon: "💞", color: "#ec4899"},
];
const SPECIES = [
  {id: "cat", label: "Kedi", icon: "🐱"}, {id: "dog", label: "Köpek", icon: "🐶"},
  {id: "bird", label: "Kuş", icon: "🐦"}, {id: "other", label: "Diğer", icon: "🐾"},
];
const KIND = Object.fromEntries(KINDS.map(k => [k.id, k]));
const SPEC = Object.fromEntries(SPECIES.map(s => [s.id, s]));

export function speciesOf(raw) {
  const s = String(raw || "").toLocaleLowerCase("tr");
  if (/kedi|cat|felis/.test(s)) return "cat";
  if (/köpek|kopek|dog|canis/.test(s)) return "dog";
  if (/kuş|kus|bird|muhabbet|papağan|papagan|kanarya|güvercin|sultan/.test(s)) return "bird";
  return s ? "other" : "";
}
export function sexOf(raw) {
  const s = String(raw || "").toLocaleLowerCase("tr");
  return /erkek|male|♂/.test(s) && !/female|dişi/.test(s) ? "male" : /dişi|disi|female|♀/.test(s) ? "female" : "unknown";
}
export function ageOf(birth, tr = s => s) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(birth || "")) return "";
  const b = new Date(birth + "T12:00:00"), n = new Date();
  let m = (n.getFullYear() - b.getFullYear()) * 12 + n.getMonth() - b.getMonth();
  if (n.getDate() < b.getDate()) m--;
  if (m < 0) return "";
  return m < 12 ? m + " " + tr("aylık") : Math.floor(m / 12) + " " + tr("yaşında");
}

/** Hasta kaydındaki kısırlık değeri: "Evet"/"Hayır"/true/false/1/0 → "1" | "0" | "" */
export function neuteredOf(raw) {
  if (raw === true || raw === 1) return "1";
  if (raw === false || raw === 0) return "0";
  const s = String(raw ?? "").trim().toLocaleLowerCase("tr");
  if (/^(evet|yes|1|true|kısır|kisir)$/.test(s)) return "1";
  if (/^(hayır|hayir|no|0|false)$/.test(s)) return "0";
  return "";
}
/** İlan türüne göre hazır açıklama taslağı (kullanıcı değiştirebilir). */
export function draftBody(kind, pet, tr = s => s) {
  if (!pet) return "";
  const n = String(pet.name || "").trim() || tr("Dostumuz");
  const facts = [pet.breed, ageOf(pet.birth, tr), pet.color].map(x => String(x || "").trim()).filter(Boolean).join(", ");
  const about = facts ? " (" + facts + ")" : "";
  if (kind === "mate") return n + about + " " + tr("için sağlıklı, aşıları tam ve uyumlu bir eş arıyoruz. Ayrıntılar için iletişime geçebilirsiniz.");
  if (kind === "lost") return n + about + " " + tr("kayboldu. Görenlerin veya bilgisi olanların lütfen bizimle iletişime geçmesini rica ediyoruz.");
  if (kind === "found") return n + about + " " + tr("bulundu. Sahibinin veya tanıyanların bizimle iletişime geçmesini rica ediyoruz.");
  return n + about + " " + tr("için sevgi dolu, sorumlu ve kalıcı bir yuva arıyoruz. Ayrıntılar için iletişime geçebilirsiniz.");
}

/** Hasta kaydındaki fotoğraf (data URL) ilan kapağına uygunsa döner; değilse "". */
function petCover(pet) {
  const u = typeof pet?.photo === "string" ? pet.photo : "";
  if (!/^data:image\/(jpeg|png|webp);base64,/.test(u) || u.length > 6e6) return Promise.resolve("");
  return new Promise(ok => {
    const i = new Image();
    i.onload = () => ok(i.naturalWidth >= 160 && i.naturalHeight >= 160 ? u : "");
    i.onerror = () => ok("");
    i.src = u;
  });
}

function ensureCss() {
  if (document.getElementById("pl-css")) return;
  document.head.append(Object.assign(document.createElement("link"), {id: "pl-css", rel: "stylesheet", href: "/pet-listings.css?v=3"}));
}

async function shrink(file) {
  if (!/^image\/(jpeg|png|webp)$/.test(file.type)) throw new Error("Fotoğraf JPG, PNG veya WEBP olmalı.");
  if (file.size > 25e6) throw new Error("Fotoğraf çok büyük; daha küçük bir fotoğraf seçin.");
  // blob: adresi uygulamanın güvenlik politikasında (img-src 'self' data:) engelli; dosya data: olarak okunur.
  const url = await new Promise((ok, no) => { const r = new FileReader(); r.onload = () => ok(String(r.result)); r.onerror = () => no(new Error("Fotoğraf okunamadı.")); r.readAsDataURL(file); });
  {
    const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => no(new Error("Fotoğraf okunamadı. JPG, PNG veya WEBP seçin.")); i.src = url; });
    const scale = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
    if (img.naturalWidth < 160 || img.naturalHeight < 160) throw new Error("Fotoğraf geçersiz veya çok küçük.");
    const c = document.createElement("canvas");
    c.width = Math.round(img.naturalWidth * scale); c.height = Math.round(img.naturalHeight * scale);
    const g = c.getContext("2d"); g.fillStyle = "#fff"; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
    return c.toDataURL("image/jpeg", .86);
  }
}

/**
 * @param {HTMLElement} host
 * @param {{fetch:(url:string,init?:RequestInit)=>Promise<Response>, tr?:(s:string)=>string, toast?:(s:string)=>void,
 *   mode:'clinic'|'owner', pets?:Array<object>, preset?:{kind?:string,patient?:object}|null, defaults?:object, compact?:boolean}} o
 */
export function mountListings(host, o) {
  ensureCss();
  const tr = o.tr || (s => s), toast = o.toast || (() => {});
  const owner = o.mode === "owner";
  const el = (tag, text, props = {}) => { const n = Object.assign(document.createElement(tag), props); if (text != null && text !== "") n.textContent = text; return n; };
  const st = {kind: "", species: "", sex: "", branch: "", q: "", mine: false, status: "active", page: 1, data: null, busy: false};
  const call = async (path, body) => {
    const r = await o.fetch(path, body === undefined ? {credentials: "same-origin"} : {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)});
    let j = {}; try { j = await r.json(); } catch {}
    if (!r.ok) throw new Error(j.error || tr("İşlem tamamlanamadı."));
    return j;
  };

  const root = el("div", "", {className: "pl-root"});
  host.replaceChildren(root);
  const hero = el("section", "", {className: "pl-hero"});
  const heroText = el("div");
  heroText.append(el("span", tr(owner ? "Dostlarımız için" : "Klinik ilan panosu"), {className: "pl-eyebrow"}), el("h1", tr("İlanlar")),
    el("p", tr(owner ? "Yuva arayan, kaybolan, bulunan ve eş arayan dostlar. İlan verin, tüm ilanları görün; izin verirseniz web sitemizde de yayınlanır."
                     : "Sahiplendirme, kayıp, bulundu ve çiftleştirme ilanları. Hasta kartından ya da sahipsiz hayvanlar için elle ekleyin; izinli ilanlar web sitesinde otomatik yayınlanır.")));
  const newBtn = el("button", "＋ " + tr("Yeni ilan ver"), {type: "button", className: "pl-new"});
  hero.append(heroText, newBtn);
  const tabs = el("div", "", {className: "pl-tabs", role: "group"});
  tabs.setAttribute("aria-label", tr("İlan türü"));
  const filters = el("div", "", {className: "pl-filters"});
  const search = el("input", "", {type: "search", placeholder: tr("Ara: ad, ırk, ilçe, renk…"), maxLength: 60});
  search.setAttribute("aria-label", tr("İlanlarda ara"));
  const speciesSel = el("select"); speciesSel.setAttribute("aria-label", tr("Hayvan türü"));
  speciesSel.append(new Option(tr("Tüm hayvanlar"), ""), ...SPECIES.map(s => new Option(s.icon + " " + tr(s.label), s.id)));
  const sexSel = el("select"); sexSel.setAttribute("aria-label", tr("Cinsiyet"));
  sexSel.append(new Option(tr("Tüm cinsiyetler"), ""), new Option("♂ " + tr("Erkek"), "male"), new Option("♀ " + tr("Dişi"), "female"));
  const branchSel = el("select"); branchSel.setAttribute("aria-label", tr("Şube")); branchSel.hidden = true;
  const statusSel = el("select"); statusSel.setAttribute("aria-label", tr("Durum"));
  if (owner) statusSel.hidden = true;
  else statusSel.append(new Option(tr("Yayındakiler"), "active"), new Option(tr("Sonuçlananlar"), "closed"), new Option(tr("Süresi dolanlar"), "expired"), new Option(tr("Yayından kaldırılanlar"), "hidden"));
  const mineBtn = el("button", "★ " + tr("İlanlarım"), {type: "button", className: "pl-chip"});
  mineBtn.setAttribute("aria-pressed", "false"); mineBtn.hidden = !owner;
  filters.append(search, speciesSel, sexSel, branchSel, statusSel, mineBtn);
  const grid = el("div", "", {className: "pl-grid", "aria-live": "polite"});
  const pager = el("nav", "", {className: "pl-pager"});
  pager.setAttribute("aria-label", tr("Sayfalar"));
  root.append(hero, tabs, filters, grid, pager);

  let timer;
  search.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => { st.q = search.value.trim(); st.page = 1; load(); }, 300); });
  speciesSel.addEventListener("change", () => { st.species = speciesSel.value; st.page = 1; load(); });
  sexSel.addEventListener("change", () => { st.sex = sexSel.value; st.page = 1; load(); });
  branchSel.addEventListener("change", () => { st.branch = branchSel.value; st.page = 1; load(); });
  statusSel.addEventListener("change", () => { st.status = statusSel.value; st.page = 1; load(); });
  mineBtn.addEventListener("click", () => { st.mine = !st.mine; mineBtn.setAttribute("aria-pressed", String(st.mine)); st.status = st.mine ? "mine" : "active"; st.page = 1; load(); });
  newBtn.addEventListener("click", () => openForm(null, {}));

  function renderTabs(counts = {}) {
    tabs.replaceChildren();
    for (const k of [{id: "", label: "Tümü", color: ""}, ...KINDS]) {
      const b = el("button", "", {type: "button", className: "pl-tab"});
      if (k.color) { const dot = el("i"); dot.style.background = k.color; b.append(dot); }
      b.append(el("span", tr(k.label)), el("b", String(counts[k.id || "all"] ?? 0)));
      b.setAttribute("aria-pressed", String(st.kind === k.id));
      b.addEventListener("click", () => { st.kind = k.id; st.page = 1; load(); });
      tabs.append(b);
    }
  }

  const fmtDate = t => t ? new Date(t * 1000).toLocaleDateString(document.documentElement.lang || "tr", {day: "numeric", month: "short", year: "numeric"}) : "";
  const stateLabel = s => ({closed: "Sonuçlandı", expired: "Süresi doldu", hidden: "Yayından kaldırıldı"})[s] || "";
  const noImg = sp => el("span", (SPEC[sp] || SPEC.other).icon, {className: "pl-noimg", "aria-hidden": "true"});

  function media(item) {
    const first = item.photos[0];
    if (item.kind === "mate") {
      const box = el("div", "", {className: "pl-mate-media"});
      const heart = el("div", "", {className: "pl-heart"}); heart.dataset.sex = item.sex;
      const ph = el("div", "", {className: "pl-heart-photo"});
      ph.append(first ? el("img", "", {src: first.url, alt: item.petName || item.title, loading: "lazy"}) : noImg(item.species));
      heart.append(ph);
      const mark = el("span", item.sex === "male" ? "♂" : "♀", {className: "pl-sexmark", title: tr(item.sex === "male" ? "Erkek" : "Dişi")});
      mark.style.setProperty("--ha", item.sex === "male" ? "var(--pl-male-a)" : "var(--pl-female-a)");
      mark.style.setProperty("--hb", item.sex === "male" ? "var(--pl-male-b)" : "var(--pl-female-b)");
      box.append(heart, mark, ribbon(item));
      if (item.status !== "active") box.append(el("span", tr(stateLabel(item.status)), {className: "pl-state"}));
      return box;
    }
    const m = el("div", "", {className: "pl-media"});
    m.append(first ? el("img", "", {src: first.url, alt: item.petName || item.title, loading: "lazy"}) : noImg(item.species), ribbon(item));
    if (item.photos.length > 1) m.append(el("span", "📷 " + item.photos.length, {className: "pl-count"}));
    if (item.status !== "active") m.append(el("span", tr(stateLabel(item.status)), {className: "pl-state"}));
    return m;
  }
  function ribbon(item) { const k = KIND[item.kind]; return el("span", k.icon + " " + tr(k.label), {className: "pl-ribbon"}); }

  function tags(item, full = false) {
    const t = el("div", "", {className: "pl-meta"});
    const add = (txt, cls = "") => txt && t.append(el("span", txt, {className: "pl-tag " + cls}));
    add((SPEC[item.species] || SPEC.other).icon + " " + (item.species === "other" ? item.speciesLabel : tr(item.speciesLabel)));
    if (item.sex !== "unknown") add((item.sex === "male" ? "♂ " : "♀ ") + tr(item.sex === "male" ? "Erkek" : "Dişi"), item.sex === "male" ? "is-male" : "is-female");
    add(item.breed); add(item.age);
    add([item.district, item.city].filter(Boolean).join(", ") && "📍 " + [item.district, item.city].filter(Boolean).join(", "));
    if (item.kind === "lost" && item.reward) add("🎁 " + item.reward, "is-reward");
    if (full || item.canManage) add(item.webPublish ? "🌐 " + tr("Web sitesinde") : "🔒 " + tr("Yalnız panelde"), item.webPublish ? "is-web" : "is-noweb");
    return t;
  }

  function card(item) {
    const c = el("article", "", {className: "pl-card" + (item.status !== "active" ? " is-" + item.status : "")});
    c.dataset.kind = item.kind; c.dataset.sex = item.sex;
    const inner = el("div", "", {className: "pl-card-in"});
    if (item.kind === "lost") inner.append(el("span", tr("KAYIP"), {className: "pl-lost-head"}));
    const mediaEl = media(item); mediaEl.classList.add("is-click"); mediaEl.addEventListener("click", () => openView(item));
    inner.append(mediaEl);
    const body = el("div", "", {className: "pl-body"});
    const h = el("h3", item.title); h.setAttribute("data-ui-preserve", "");
    body.append(h, tags(item));
    const text = el("p", item.body, {className: "pl-text"}); text.setAttribute("data-ui-preserve", "");
    body.append(text);
    const foot = el("div", "", {className: "pl-foot"});
    foot.append(el("span", [item.byClinic ? "🩺 " + tr("Klinik ilanı") : "", item.branchName, fmtDate(item.updatedAt)].filter(Boolean).join(" · ")));
    const acts = el("div", "", {className: "pl-actions"});
    const view = el("button", tr("Ayrıntı"), {type: "button", className: "pl-btn is-primary"});
    view.addEventListener("click", () => openView(item));
    acts.append(view);
    if (item.canManage) {
      const edit = el("button", tr("Düzenle"), {type: "button", className: "pl-btn"});
      edit.addEventListener("click", () => openForm(item, {}));
      acts.append(edit);
    }
    foot.append(acts);
    body.append(foot);
    inner.append(body);
    c.append(inner);
    return c;
  }

  async function load() {
    const q = new URLSearchParams({page: String(st.page), per: "12"});
    if (st.kind) q.set("kind", st.kind);
    if (st.species) q.set("species", st.species);
    if (st.sex) q.set("sex", st.sex);
    if (st.branch) q.set("branch", st.branch);
    if (st.q) q.set("q", st.q);
    if (st.mine) { q.set("mine", "1"); q.set("status", "mine"); } else q.set("status", st.status);
    grid.setAttribute("aria-busy", "true");
    try {
      const d = st.data = await call("/api/pet-listings?" + q);
      renderTabs(d.counts);
      if (!owner && d.branches && Object.keys(d.branches).length > 1 && branchSel.hidden) {
        branchSel.append(new Option(tr("Tüm şubeler"), ""), ...Object.entries(d.branches).map(([id, name]) => new Option(name || id, id)));
        branchSel.hidden = false;
      }
      newBtn.hidden = !d.canCreate;
      grid.replaceChildren(...d.items.map(card));
      if (!d.items.length) {
        const e = el("div", "", {className: "pl-empty"});
        e.append(el("strong", tr(st.mine ? "Henüz ilanınız yok." : "Bu seçimde ilan bulunamadı.")), el("span", tr("Yeni bir ilan vermek için “Yeni ilan ver” düğmesini kullanın.")));
        grid.append(e);
      }
      pager.replaceChildren();
      if (d.pages > 1) {
        const prev = el("button", "‹ " + tr("Önceki"), {type: "button", className: "pl-btn", disabled: d.page <= 1});
        const next = el("button", tr("Sonraki") + " ›", {type: "button", className: "pl-btn", disabled: d.page >= d.pages});
        prev.addEventListener("click", () => { st.page--; load(); root.scrollIntoView({block: "start", behavior: "smooth"}); });
        next.addEventListener("click", () => { st.page++; load(); root.scrollIntoView({block: "start", behavior: "smooth"}); });
        pager.append(prev, el("span", d.page + " / " + d.pages + " · " + d.total + " " + tr("ilan")), next);
      }
    } catch (e) {
      const err = el("div", "", {className: "pl-empty"}); err.append(el("strong", e.message));
      grid.replaceChildren(err);
    } finally { grid.removeAttribute("aria-busy"); }
  }

  function dialog() {
    const d = el("dialog", "", {className: "pl-dialog"});
    d.addEventListener("close", () => d.remove());
    d.addEventListener("click", e => { if (e.target === d) d.close(); });
    root.append(d);
    return d;
  }
  const head = (d, title) => {
    const h = el("div", "", {className: "pl-dhead"});
    const x = el("button", "×", {type: "button", className: "pl-x"}); x.setAttribute("aria-label", tr("Kapat"));
    x.addEventListener("click", () => d.close());
    h.append(el("h2", title), x);
    return h;
  };

  function openView(item) {
    const d = dialog();
    const v = el("div", "", {className: "pl-view"});
    v.append(head(d, item.title));
    const mediaBox = el("div", "", {className: "pl-view-media"});
    if (item.photos.length) {
      const main = el("div", "", {className: "pl-view-main"});
      const big = el("img", "", {src: item.photos[0].url, alt: item.petName || item.title});
      main.append(big);
      mediaBox.append(main);
      if (item.photos.length > 1) {
        const th = el("div", "", {className: "pl-thumbs"});
        item.photos.forEach((p, i) => {
          const b = el("button", "", {type: "button"}); b.append(el("img", "", {src: p.url, alt: ""}));
          b.setAttribute("aria-current", String(i === 0)); b.setAttribute("aria-label", tr("Fotoğraf") + " " + (i + 1));
          b.addEventListener("click", () => { big.src = p.url; th.querySelectorAll("button").forEach(x => x.setAttribute("aria-current", String(x === b))); });
          th.append(b);
        });
        mediaBox.append(th);
      }
    } else if (item.kind === "mate") { const c = card(item); mediaBox.append(c.querySelector(".pl-mate-media")); }
    v.append(mediaBox, tags(item, true));
    const facts = el("dl", "", {className: "pl-facts"});
    const fact = (k, val) => { if (val == null || val === "") return; const w = el("div"); w.append(el("dt", tr(k)), el("dd", String(val))); facts.append(w); };
    fact("İlan türü", tr(KIND[item.kind].long));
    fact("Adı", item.petName); fact("Irk", item.breed); fact("Yaş", item.age); fact("Renk / belirgin işaret", item.color);
    fact("Kısırlaştırma", item.neutered == null ? "" : tr(item.neutered ? "Kısır" : "Kısır değil"));
    fact("Aşılar", item.vaccinated == null ? "" : tr(item.vaccinated ? "Aşıları tam" : "Aşıları eksik"));
    fact(item.kind === "lost" ? "Kaybolduğu yer" : "Bulunduğu yer", item.place);
    fact(item.kind === "lost" ? "Kaybolduğu tarih" : "Bulunduğu tarih", item.eventDate ? new Date(item.eventDate + "T12:00:00").toLocaleDateString(document.documentElement.lang || "tr") : "");
    fact("Ödül", item.reward); fact("Şube", item.branchName); fact("Yayın tarihi", fmtDate(item.createdAt));
    if (item.canManage) fact("Yayın bitişi", fmtDate(item.expiresAt));
    if (!owner && item.authorName) fact("İlanı veren", item.authorName);
    v.append(facts);
    const desc = el("p", item.body, {className: "pl-desc"}); desc.setAttribute("data-ui-preserve", "");
    v.append(desc);
    const contact = el("div", "", {className: "pl-contact"});
    if (item.contactPhone) {
      const digits = item.contactPhone.replace(/\D/g, "");
      contact.append(el("strong", [item.contactName, item.contactPhone].filter(Boolean).join(" · ")));
      contact.append(el("a", "📞 " + tr("Ara"), {className: "pl-btn is-primary", href: "tel:" + digits}));
      const wa = digits.length === 11 && digits[0] === "0" ? "9" + digits : digits;
      contact.append(el("a", "WhatsApp", {className: "pl-btn", href: "https://wa.me/" + wa, target: "_blank", rel: "noopener"}));
    } else contact.append(el("span", tr("İlan sahibi telefonunu gizledi. Bilgi için kliniğimizle iletişime geçin.")));
    v.append(contact);
    if (item.canManage) {
      const acts = el("div", "", {className: "pl-dfoot"});
      const act = (label, action, cls = "", confirmText = "") => {
        const b = el("button", tr(label), {type: "button", className: "pl-btn " + cls});
        b.addEventListener("click", async () => {
          if (confirmText && b.dataset.armed !== "1") { b.dataset.armed = "1"; b.textContent = tr(confirmText); return; }
          b.disabled = true;
          try { await call("/api/pet-listings/" + action, {id: item.id}); toast(tr("İlan güncellendi.")); d.close(); load(); }
          catch (e) { toast(e.message); b.disabled = false; }
        });
        acts.append(b);
      };
      const edit = el("button", tr("Düzenle"), {type: "button", className: "pl-btn"});
      edit.addEventListener("click", () => { d.close(); openForm(item, {}); });
      acts.append(edit);
      if (item.status === "active") act(item.kind === "lost" ? "Bulundu, kapat" : item.kind === "adopt" ? "Yuva buldu, kapat" : "Sonuçlandı, kapat", "close");
      if (item.status !== "active" || item.expiresAt - Date.now() / 1000 < 60 * 86400) act("Yeniden yayınla (90 gün)", "renew");
      if (!owner && item.status === "active") act("Yayından kaldır", "hide", "", "Emin misiniz? Tekrar dokunun");
      if (!owner && item.status === "hidden") act("Yayına geri al", "unhide");
      act("Sil", "delete", "is-danger", "Kalıcı silinsin mi? Tekrar dokunun");
      v.append(acts);
    }
    d.append(v);
    d.showModal();
  }

  /** İlan Oluştur: önce tür seçilir (eş arıyor, kayıp, yuva arıyor), sonra form hastanın bilgileriyle dolu açılır. */
  function pickKind(preset) {
    const d = dialog();
    d.classList.add("pl-pick");
    const pet = preset.patient || null;
    const box = el("div", "", {className: "pl-view"});
    d.append(box);
    box.append(head(d, tr("İlan Oluştur")));
    box.append(el("p", pet?.name ? pet.name + " · " + tr("Hangi ilanı oluşturmak istiyorsunuz?") : tr("Hangi ilanı oluşturmak istiyorsunuz?"), {className: "pl-pick-lead"}));
    const list = el("div", "", {className: "pl-pick-list"});
    const opts = [
      ["mate", "Eş arıyor", "Çiftleştirme için uygun bir eş bulun."],
      ["lost", "Kayıp", "Kaybolan dostunuzu hızla duyurun."],
      ["adopt", "Yuva arıyor", "Sahiplendirme için sevgi dolu bir yuva bulun."],
    ];
    for (const [id, label, hint] of opts) {
      const k = KIND[id];
      const b = el("button", "", {type: "button", className: "pl-pick-opt"});
      b.dataset.kind = id; b.style.setProperty("--c", k.color);
      const t = el("span", "", {className: "pl-pick-t"});
      t.append(el("b", tr(label)), el("small", tr(hint)));
      b.append(el("span", k.icon, {className: "pl-pick-i", "aria-hidden": "true"}), t, el("span", "›", {className: "pl-pick-go", "aria-hidden": "true"}));
      b.addEventListener("click", () => { d.close(); openForm(null, {...preset, kind: id, choose: false}); });
      list.append(b);
    }
    box.append(list);
    d.showModal();
    list.querySelector("button")?.focus();
  }

  /** Yeni ilan / düzenleme. preset: {kind, patient:{id,name,species,breed,sex,birth,color}} */
  function openForm(item, preset) {
    const d = dialog();
    const f = el("form"); f.noValidate = true;
    f.append(head(d, tr(item ? "İlanı düzenle" : "Yeni ilan ver")));
    const val = item || {};
    const pet = preset.patient || null;
    let curPet = pet;
    // İlan türü
    f.append(el("p", tr("İlan türü"), {className: "pl-sec"}));
    const kinds = el("div", "", {className: "pl-kinds", role: "radiogroup"});
    for (const k of KINDS) {
      const l = el("label", "", {className: "pl-kind"}); l.style.setProperty("--c", k.color);
      const r = el("input", "", {type: "radio", name: "kind", value: k.id, checked: (val.kind || preset.kind || "adopt") === k.id});
      l.append(r, el("span", k.icon), el("b", tr(k.label)));
      kinds.append(l);
    }
    f.append(kinds);
    // Hayvan seçimi (hasta sahibi: kendi dostları veya sahipsiz/listede yok)
    let petSel = null;
    const pets = (o.pets || []).filter(p => p && p.id);
    if (!item && owner && pets.length) {
      const w = el("label", "", {className: "pl-field"});
      w.append(el("span", tr("Hangi dostunuz için?")));
      petSel = el("select", "", {name: "patient"});
      petSel.append(new Option(tr("Sahipsiz / listede olmayan bir hayvan"), ""), ...pets.map(p => new Option(p.name + (p.species ? " · " + tr(p.species) : ""), p.id)));
      if (pet?.id && pets.some(p => p.id === pet.id)) petSel.value = pet.id;
      w.append(petSel);
      f.append(w);
    }
    f.append(el("p", tr("Hayvan"), {className: "pl-sec"}));
    const species = el("div", "", {className: "pl-species", role: "radiogroup"});
    for (const s of SPECIES) {
      const l = el("label");
      l.append(el("input", "", {type: "radio", name: "species", value: s.id, checked: (val.species || speciesOf(pet?.species)) === s.id}), el("span", s.icon + " " + tr(s.label)));
      species.append(l);
    }
    f.append(species);
    const fields = el("div", "", {className: "pl-fields"});
    const field = (name, label, opts = {}) => {
      const w = el("label", "", {className: "pl-field" + (opts.wide ? " is-wide" : "")});
      w.append(el("span", tr(label)));
      let input;
      if (opts.type === "textarea") input = el("textarea", "", {name, maxLength: opts.max || 3000, rows: 5});
      else if (opts.type === "select") { input = el("select", "", {name}); for (const [v, t] of opts.options) input.append(new Option(tr(t), v)); }
      else input = el("input", "", {name, type: opts.type || "text", maxLength: opts.max || 80});
      if (opts.placeholder) input.placeholder = tr(opts.placeholder);
      if (opts.value != null) input.value = opts.value;
      w.append(input);
      if (opts.hint) w.append(el("small", tr(opts.hint)));
      fields.append(w);
      return {w, input};
    };
    const note = field("speciesNote", "Türü (Diğer için)", {max: 40, placeholder: "ör. tavşan, hamster, kaplumbağa", value: val.speciesNote || (speciesOf(pet?.species) === "other" ? pet?.species : "")});
    const sex = field("sex", "Cinsiyet", {type: "select", options: [["unknown", "Bilinmiyor"], ["female", "♀ Dişi"], ["male", "♂ Erkek"]], value: val.sex || sexOf(pet?.sex)});
    const name = field("petName", "Adı", {max: 60, value: val.petName ?? pet?.name ?? ""});
    const breed = field("breed", "Irk", {max: 80, value: val.breed ?? pet?.breed ?? ""});
    const age = field("age", "Yaş", {max: 40, placeholder: "ör. 2 yaşında, 4 aylık", value: val.age ?? ageOf(pet?.birth, tr)});
    const color = field("color", "Renk / belirgin işaret", {max: 60, value: val.color ?? pet?.color ?? ""});
    const yn = v => v === true ? "1" : v === false ? "0" : "";
    const neut = field("neutered", "Kısırlaştırma", {type: "select", options: [["", "Belirtilmedi"], ["1", "Kısır"], ["0", "Kısır değil"]], value: item ? yn(val.neutered) : neuteredOf(pet?.neutered)});
    const vacc = field("vaccinated", "Aşılar", {type: "select", options: [["", "Belirtilmedi"], ["1", "Aşıları tam"], ["0", "Aşıları eksik"]], value: item ? yn(val.vaccinated) : yn(pet?.vaccinated)});
    const place = field("place", "Kaybolduğu / bulunduğu yer", {max: 160, wide: true, placeholder: "ör. Moda sahili, park girişi", value: val.place || ""});
    const event = field("eventDate", "Tarih", {type: "date", value: val.eventDate || ""});
    event.input.max = new Date().toISOString().slice(0, 10);
    const reward = field("reward", "Ödül (isteğe bağlı)", {max: 80, value: val.reward || ""});
    const title = field("title", "Başlık", {max: 120, wide: true, placeholder: "Boş bırakırsanız otomatik oluşturulur", value: val.title || ""});
    const body = field("body", "Açıklama", {type: "textarea", wide: true, hint: "Karakteri, sağlık durumu, alışkanlıkları, aradığınız yuva veya eş… (en az 15 karakter)", value: val.body || draftBody(preset.kind || "adopt", pet, tr)});
    const city = field("city", "İl", {max: 60, value: val.city ?? o.defaults?.city ?? ""});
    const district = field("district", "İlçe", {max: 60, value: val.district ?? o.defaults?.district ?? ""});
    const cname = field("contactName", "İletişim kişisi", {max: 80, value: val.contactName ?? o.defaults?.contactName ?? ""});
    const cphone = field("contactPhone", "İletişim telefonu", {type: "tel", max: 20, placeholder: "05xx xxx xx xx", value: val.contactPhone ?? o.defaults?.contactPhone ?? ""});
    let branch = null;
    if (!item && !owner && st.data?.branches && Object.keys(st.data.branches).length > 1 && o.role === "dealer")
      branch = field("branch", "Şube", {type: "select", options: Object.entries(st.data.branches).map(([id, n]) => [id, n || id]), value: preset.patient?.branch || ""});
    f.append(fields);
    const show = el("label", "", {className: "pl-check"});
    const showInput = el("input", "", {type: "checkbox", name: "showPhone", checked: item ? !!item.showPhone : true});
    show.append(showInput, el("span", tr("Telefonum ilanda görünsün")));
    f.append(show);

    // Fotoğraflar (en fazla 4; ilk fotoğraf kapak)
    f.append(el("p", tr("Fotoğraflar (en fazla 4)"), {className: "pl-sec"}));
    const photos = (val.photos || []).map(p => ({id: p.id, src: p.url}));
    // Hasta fotoğrafı kapak olarak eklenir (çok küçükse sunucu reddedeceği için atlanır).
    const setPetPhoto = p => {
      const i = photos.findIndex(x => x.fromPet); if (i >= 0) photos.splice(i, 1);
      drawPhotos();
      return petCover(p).then(u => { if (u && p === curPet && photos.length < 4 && !photos.some(x => x.fromPet)) { photos.unshift({data: u, src: u, fromPet: true}); drawPhotos(); } });
    };
    const ph = el("div", "", {className: "pl-photos"});
    const file = el("input", "", {type: "file", accept: "image/jpeg,image/png,image/webp", multiple: true, hidden: true});
    const drawPhotos = () => {
      ph.replaceChildren();
      photos.forEach((p, i) => {
        const b = el("div", "", {className: "pl-ph" + (i === 0 ? " is-first" : "")}); b.dataset.cover = tr("Kapak");
        b.append(el("img", "", {src: p.src, alt: ""}));
        const x = el("button", "×", {type: "button"}); x.setAttribute("aria-label", tr("Fotoğrafı kaldır"));
        x.addEventListener("click", () => { photos.splice(i, 1); drawPhotos(); });
        b.append(x); ph.append(b);
      });
      if (photos.length < 4) {
        const add = el("button", "", {type: "button", className: "pl-addph"});
        add.append(el("span", "📷 " + tr("Fotoğraf ekle")));
        add.addEventListener("click", () => file.click());
        ph.append(add);
      }
    };
    file.addEventListener("change", async () => {
      for (const fl of [...file.files].slice(0, 4 - photos.length)) {
        try { const data = await shrink(fl); photos.push({data, src: data}); } catch (e) { showErr(tr(e.message)); }
      }
      file.value = ""; drawPhotos();
    });
    drawPhotos();
    f.append(ph, file);

    // Web sitesi yayın izni (varsayılan işaretli; kaldırılırsa yalnız VetZimo içinde kalır)
    const consent = el("label", "", {className: "pl-consent"});
    const web = el("input", "", {type: "checkbox", name: "webPublish", checked: item ? !!item.webPublish : true});
    const ctext = el("span");
    ctext.append(el("strong", tr("Web sitemizde de yayınlanmasına izin veriyorum.")),
      el("small", tr("İşareti kaldırırsanız ilan yalnız klinik panelinde ve hasta sahiplerinin panelinde görünür; web sitesinde yayınlanmaz.")));
    consent.append(web, ctext);
    f.append(consent);
    const err = el("p", "", {className: "pl-err", hidden: true, role: "alert"});
    const showErr = m => { err.textContent = m; err.hidden = false; err.scrollIntoView({block: "nearest"}); };
    f.append(err);
    const foot = el("div", "", {className: "pl-dfoot"});
    const cancel = el("button", tr("Vazgeç"), {type: "button", className: "pl-btn"});
    cancel.addEventListener("click", () => d.close());
    const save = el("button", tr(item ? "Kaydet" : "İlanı yayınla"), {type: "submit", className: "pl-btn is-primary"});
    foot.append(cancel, save);
    f.append(foot);

    const sync = () => {
      const kind = f.querySelector("input[name=kind]:checked")?.value;
      const sp = f.querySelector("input[name=species]:checked")?.value;
      note.w.hidden = sp !== "other";
      const lf = kind === "lost" || kind === "found";
      place.w.hidden = event.w.hidden = !lf;
      reward.w.hidden = kind !== "lost";
      place.w.querySelector("span").textContent = tr(kind === "found" ? "Bulunduğu yer" : "Kaybolduğu yer");
      event.w.querySelector("span").textContent = tr(kind === "found" ? "Bulunduğu tarih" : "Kaybolduğu tarih");
      sex.input.required = kind === "mate";
      sex.w.querySelector("span").textContent = tr(kind === "mate" ? "Cinsiyet (zorunlu)" : "Cinsiyet");
      neut.w.hidden = kind === "lost" || kind === "found";
    };
    // Açıklama hâlâ otomatik taslaksa, tür değişince taslak da değişir (kullanıcı yazdıysa dokunulmaz).
    let autoBody = item ? "" : body.input.value;
    const redraft = () => {
      if (item || body.input.value !== autoBody) return;
      body.input.value = autoBody = draftBody(f.querySelector("input[name=kind]:checked")?.value, curPet, tr);
    };
    f.addEventListener("change", e => { if (e.target.name === "kind" || e.target.name === "species") sync(); if (e.target.name === "kind") redraft(); });
    petSel?.addEventListener("change", () => {
      const p = pets.find(x => x.id === petSel.value);
      if (!p) return;
      const sp = speciesOf(p.species);
      const r = f.querySelector(`input[name=species][value="${sp || "other"}"]`); if (r) r.checked = true;
      if (sp === "other") note.input.value = p.species || "";
      name.input.value = p.name || ""; breed.input.value = p.breed || ""; sex.input.value = sexOf(p.sex);
      age.input.value = ageOf(p.birth, tr); if (p.color) color.input.value = p.color;
      neut.input.value = neuteredOf(p.neutered); vacc.input.value = yn(p.vaccinated);
      curPet = p; setPetPhoto(p); redraft();
      sync();
    });
    sync();
    if (!item && pet) setPetPhoto(pet);

    f.addEventListener("submit", async e => {
      e.preventDefault();
      err.hidden = true;
      const kind = f.querySelector("input[name=kind]:checked")?.value;
      const sp = f.querySelector("input[name=species]:checked")?.value;
      if (!sp) return showErr(tr("Hayvan türünü seçin (kedi, köpek, kuş veya diğer)."));
      if (kind === "mate" && sex.input.value === "unknown") return showErr(tr("Çiftleştirme ilanında cinsiyet seçilmelidir."));
      if (body.input.value.trim().length < 15) return showErr(tr("Açıklamayı biraz daha ayrıntılı yazın (en az 15 karakter)."));
      if (!city.input.value.trim()) return showErr(tr("İl yazın."));
      if (!cphone.input.value.trim()) return showErr(tr("İletişim telefonu yazın."));
      const tri = v => v === "1" ? true : v === "0" ? false : null;
      const payload = {
        kind, species: sp, speciesNote: note.input.value, sex: sex.input.value, petName: name.input.value, breed: breed.input.value, age: age.input.value,
        color: color.input.value, neutered: tri(neut.input.value), vaccinated: tri(vacc.input.value), place: place.input.value, eventDate: event.input.value,
        reward: reward.input.value, title: title.input.value, body: body.input.value, city: city.input.value, district: district.input.value,
        contactName: cname.input.value, contactPhone: cphone.input.value, showPhone: showInput.checked, webPublish: web.checked,
        photos: photos.map(p => p.id || p.data),
      };
      if (item) payload.id = item.id;
      const pid = petSel ? petSel.value : (!item && pet?.id) || "";
      if (pid) payload.patient = pid;
      if (branch) payload.branch = branch.input.value;
      save.disabled = true; save.textContent = tr("Kaydediliyor…");
      try {
        await call("/api/pet-listings", payload);
        toast(tr(item ? "İlan güncellendi." : web.checked ? "İlan yayınlandı; web sitesinde de görünecek." : "İlan yayınlandı."));
        d.close(); st.page = 1; load();
      } catch (x) { showErr(x.message); save.disabled = false; save.textContent = tr(item ? "Kaydet" : "İlanı yayınla"); }
    });
    d.append(f);
    d.showModal();
  }

  renderTabs();
  const create = preset => { preset = preset || {}; return preset.choose ? pickKind(preset) : openForm(null, preset); };
  load().then(() => { if (o.preset && st.data?.canCreate) create(o.preset); });
  return {reload: load, create};
}
