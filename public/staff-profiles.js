// Klinik: Ekip Profilleri ve Ödüller.
// Herkes kendi profilini doldurur (doğum tarihi tam ve zorunlu). Bayi yöneticisi tüm profilleri düzeltir, fotoğraf ekler/kaldırır,
// profili siler ve web sitesinin "Ekibimiz" bölümünde yayınlar. Aylık sıralama (kâr + satış adedi), puan, ekstra kazanç ve yıl sonu hediyeleri.
const CSS = `
.sp-page{display:grid;gap:18px}
.sp-hero{position:relative;overflow:hidden;border-radius:22px;padding:22px 24px;color:#fff;background:linear-gradient(120deg,var(--accent,#6a3df0),color-mix(in srgb,var(--accent,#6a3df0) 55%,#ec4899));box-shadow:0 18px 40px color-mix(in srgb,var(--accent,#6a3df0) 25%,transparent)}
.sp-hero h2{margin:0 0 4px;font-size:1.35rem;color:#fff}.sp-hero p{margin:0;opacity:.92;max-width:64ch}
.sp-hero:after{content:"";position:absolute;right:-40px;top:-60px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.12);animation:spFloat 9s ease-in-out infinite}
@keyframes spFloat{50%{transform:translate(-18px,16px) scale(1.06)}}
@media (prefers-reduced-motion:reduce){.sp-hero:after{animation:none}}
.sp-tabs{display:flex;gap:6px;flex-wrap:wrap}
.sp-tabs button{border:1px solid color-mix(in srgb,var(--accent,#6a3df0) 25%,transparent);background:var(--paper,#fff);color:inherit;border-radius:999px;padding:8px 16px;font:inherit;cursor:pointer}
.sp-tabs button[aria-selected=true]{background:var(--accent,#6a3df0);color:#fff;border-color:transparent}
.sp-scope button{padding:6px 13px;font-size:.88rem}.sp-scope button[aria-selected=true]{background:color-mix(in srgb,var(--accent,#6a3df0) 14%,var(--paper,#fff));color:var(--accent,#6a3df0);border-color:var(--accent,#6a3df0)}
.sp-note{border-radius:14px;padding:12px 14px;background:color-mix(in srgb,var(--accent,#6a3df0) 9%,var(--paper,#fff));border:1px solid color-mix(in srgb,var(--accent,#6a3df0) 22%,transparent)}
.sp-pend{display:inline-block;white-space:nowrap;padding:2px 9px;border-radius:999px;font-size:.82rem;font-weight:600;color:#92400e;background:color-mix(in srgb,#f59e0b 18%,var(--paper,#fff))}
@media (prefers-color-scheme:dark){:root:not([data-theme=light]) .sp-pend{color:#fcd34d;background:#3a2c10}}
.sp-um-list{display:grid;gap:10px}
.sp-um-row{display:grid;grid-template-columns:minmax(0,1fr) minmax(160px,240px) auto;gap:10px;align-items:center;padding:10px 12px;border-radius:14px;border:1px dashed color-mix(in srgb,var(--accent,#6a3df0) 35%,transparent)}
.sp-um-info{display:grid;gap:2px;min-width:0}.sp-um-info strong{overflow-wrap:anywhere}.sp-um-info small{opacity:.75}
.sp-um-row select{width:100%;min-height:40px;border-radius:10px;padding:6px 10px;font:inherit;border:1px solid color-mix(in srgb,var(--accent,#6a3df0) 25%,transparent);background:var(--paper,#fff);color:inherit}
@media (max-width:640px){.sp-um-row{grid-template-columns:1fr}}
.sp-note.warn{background:color-mix(in srgb,#f59e0b 12%,var(--paper,#fff));border-color:color-mix(in srgb,#f59e0b 40%,transparent)}
.sp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:16px}
.sp-card{display:grid;gap:10px;align-content:start;padding:16px;border-radius:18px;background:var(--paper,#fff);box-shadow:0 10px 26px rgba(30,20,70,.08);border:1px solid color-mix(in srgb,var(--accent,#6a3df0) 12%,transparent);min-width:0;transition:transform .18s,box-shadow .18s}
.sp-card:hover{transform:translateY(-3px);box-shadow:0 16px 34px rgba(30,20,70,.12)}
.sp-head{display:flex;gap:12px;align-items:center;min-width:0}
.sp-avatar{flex:0 0 64px;width:64px;height:64px;border-radius:50%;object-fit:cover;display:grid;place-items:center;font-weight:700;font-size:1.3rem;color:#fff;background:linear-gradient(135deg,var(--accent,#6a3df0),#ec4899)}
.sp-head div{min-width:0}.sp-head strong{display:block;overflow-wrap:anywhere}.sp-head small{color:var(--muted,#667);display:block}
.sp-badges{display:flex;gap:6px;flex-wrap:wrap}
.sp-badge{font-size:.78rem;border-radius:999px;padding:3px 9px;background:color-mix(in srgb,var(--accent,#6a3df0) 10%,transparent)}
.sp-badge.live{background:color-mix(in srgb,#10b981 16%,transparent)}.sp-badge.cake{background:color-mix(in srgb,#f59e0b 20%,transparent)}
.sp-bio{margin:0;color:var(--muted,#556);font-size:.92rem;overflow-wrap:anywhere}
.sp-actions{display:flex;gap:6px;flex-wrap:wrap}.sp-actions .button{padding:6px 10px;font-size:.85rem}
.sp-danger{color:#b91c1c!important;border-color:color-mix(in srgb,#b91c1c 35%,transparent)!important}
.sp-form{display:grid;gap:14px;padding:18px;border-radius:18px;background:var(--paper,#fff);box-shadow:0 12px 30px rgba(30,20,70,.1)}
.sp-form .row{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}
.sp-form label{display:grid;gap:4px;font-weight:600;align-content:start}.sp-form label small{font-weight:400;color:var(--muted,#667)}
.sp-form input,.sp-form textarea{font:inherit;padding:9px 11px;border-radius:10px;border:1px solid color-mix(in srgb,var(--ink,#223) 18%,transparent);background:transparent;color:inherit;min-width:0}
.sp-form textarea{min-height:90px;resize:vertical}
.sp-form fieldset{border:1px dashed color-mix(in srgb,var(--accent,#6a3df0) 40%,transparent);border-radius:14px;padding:12px 14px;display:grid;gap:10px;min-width:0}
.sp-form legend{font-weight:700;padding:0 6px}
.sp-photo-row{display:flex;gap:14px;align-items:center;flex-wrap:wrap}
.sp-board{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px}
.sp-panel{padding:16px;border-radius:18px;background:var(--paper,#fff);box-shadow:0 10px 26px rgba(30,20,70,.08);min-width:0}
.sp-panel h3{margin:0 0 10px;font-size:1.05rem}
.sp-podium{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:end;gap:8px;margin:6px 0 12px}
.sp-step{text-align:center;border-radius:12px 12px 4px 4px;padding:8px 6px;color:#fff;animation:spRise .6s ease-out both;min-width:0}
.sp-step b{display:block;font-size:1.3rem}.sp-step span{display:block;font-size:.8rem;overflow-wrap:anywhere}
.sp-step.p1{min-height:118px;background:linear-gradient(180deg,#f59e0b,#d97706);order:2}
.sp-step.p2{min-height:92px;background:linear-gradient(180deg,#94a3b8,#64748b);order:1;animation-delay:.1s}
.sp-step.p3{min-height:74px;background:linear-gradient(180deg,#c08457,#9a6a44);order:3;animation-delay:.2s}
@keyframes spRise{from{transform:scaleY(.2);transform-origin:bottom;opacity:0}}
@media (prefers-reduced-motion:reduce){.sp-step{animation:none}}
.sp-table{width:100%;border-collapse:collapse;font-size:.9rem}.sp-table th,.sp-table td{text-align:left;padding:7px 6px;border-bottom:1px solid color-mix(in srgb,var(--ink,#223) 9%,transparent)}
.sp-table td.n,.sp-table th.n{text-align:right;font-variant-numeric:tabular-nums}.sp-table td:first-child{min-width:120px}
.sp-wrap{overflow-x:auto}
.sp-chip{display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:5px 12px;font-size:.85rem;font-weight:600;background:color-mix(in srgb,#10b981 14%,var(--paper,#fff));border:1px solid color-mix(in srgb,#10b981 35%,transparent)}
.sp-people{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:8px}
.sp-people label{display:flex;align-items:center;gap:10px;font-weight:500;padding:8px 10px;border-radius:12px;border:1px solid color-mix(in srgb,var(--ink,#223) 12%,transparent);cursor:pointer;min-width:0}
.sp-people label:has(input:checked){border-color:color-mix(in srgb,#10b981 55%,transparent);background:color-mix(in srgb,#10b981 7%,transparent)}
.sp-people input{width:18px;height:18px;flex:0 0 auto}.sp-people span{overflow-wrap:anywhere}.sp-people small{display:block;color:var(--muted,#667)}
.sp-self{max-width:860px}
.sp-gift{display:grid;grid-template-columns:120px 1fr auto;gap:8px;align-items:center}
@media (max-width:560px){.sp-gift{grid-template-columns:1fr}.sp-hero{padding:18px}}
`;

const h = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };

// mode: "full" (eski tek sayfa), "hub" (Ekip, Ödüller ve Prim sayfasının sekmesi; başlık dışarıda) veya "self" (sağ üst menü › Profili düzenle).
export function mountStaffProfiles(root, { api, tr, toast, money, readonly = false, mode = "full" }) {
  if (!document.getElementById("sp-css")) { const s = h("style"); s.id = "sp-css"; s.textContent = CSS; document.head.append(s); }
  const T = s => (tr ? tr(s) : s);
  const say = m => (toast ? toast(m) : alert(m));
  const fmt = c => (money ? money((c || 0) / 100) : ((c || 0) / 100).toLocaleString("tr-TR", { style: "currency", currency: "TRY" }));
  let data = null, tab = "team", editing = null, busy = false;

  async function call(path, body) {
    if (busy) return; busy = true;
    try {
      const r = await api("/api/staff-profiles" + path, body === undefined ? {} : { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || T("İşlem tamamlanamadı."));
      data = j; return true;
    } catch (e) { say(e.message); return false; }
    finally { busy = false; }
  }
  const load = async () => { root.textContent = T("Yükleniyor…"); if (await call("")) render(); else root.textContent = T("Ekip profilleri yüklenemedi."); };

  const roleName = r => ({ dealer: T("Bayi yöneticisi"), branch: T("Şube yöneticisi"), staff: T("Personel") }[r] || r);
  const initials = n => (n || "?").split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0].toLocaleUpperCase("tr")).join("");
  const dayText = b => { if (!b) return ""; const p = b.split("-"); return p.length === 3 ? p[2] + "." + p[1] + "." + p[0] : p[1] + "." + p[0]; };
  function avatar(m) {
    if (!m.photo) return h("span", "sp-avatar", initials(m.name));
    const i = h("img", "sp-avatar"); i.src = "/api/staff-photo/" + m.photo; i.alt = m.name; i.loading = "lazy"; return i;
  }

  function renderSelf() {
    root.replaceChildren();
    root.classList.add("sp-page", "sp-self");
    const me = data.members.find(m => m.self);
    const hero = h("section", "sp-hero");
    hero.append(h("h2", "", T("Profilim")), h("p", "", T("Ekip profilinizi buradan düzenleyin. Doğum tarihiniz ekip içinde doğum günü hatırlatması için kullanılır.")));
    root.append(hero);
    if (!me) { root.append(h("p", "sp-note warn", T("Ekip profilleri yüklenemedi."))); return; }
    root.append(form(me));
  }

  function render() {
    if (mode === "self") return renderSelf();
    root.replaceChildren();
    root.classList.add("sp-page");
    if (mode !== "hub") {
      const hero = h("section", "sp-hero");
      hero.append(h("h2", "", T("Ekip Profilleri ve Ödüller")), h("p", "", T("Ekibinizi tanıtın, ayın en çok kâr ve satış yapanlarını ödüllendirin, doğum günlerini kaçırmayın.")));
      root.append(hero);
    }
    const me = data.members.find(m => m.self);
    if (me && !me.birthday) {
      const n = h("div", "sp-note warn"); n.append(h("strong", "", T("Profilinizi tamamlayın:") + " "), document.createTextNode(T("Doğum tarihinizi gün, ay ve yıl olarak eksiksiz girin.")));
      const b = h("button", "button primary", T("Profilimi düzenle")); b.type = "button"; b.style.marginLeft = "10px"; b.onclick = () => { editing = me.account; tab = "team"; render(); };
      n.append(b); root.append(n);
    }
    const tabs = h("div", "sp-tabs"); tabs.setAttribute("role", "tablist");
    const list = [["team", T("Ekip")], ["board", T("Sıralama ve puanlar")]];
    if (data.canManage) list.push(["rules", T("Puan ve hediye kuralları")]);
    for (const [k, l] of list) {
      const b = h("button", "", l); b.type = "button"; b.setAttribute("role", "tab"); b.setAttribute("aria-selected", String(tab === k));
      b.onclick = () => { tab = k; editing = null; render(); }; tabs.append(b);
    }
    if (data.canManage) {
      const inc = data.members.filter(m => m.included !== false).length;
      const chip = h("span", "sp-chip", "✔ " + T("Puan ve ödüllere dahil") + ": " + inc + "/" + data.members.length);
      chip.title = T("Katılımcıları Puan ve hediye kuralları sekmesinden seçin."); tabs.append(chip);
    }
    root.append(tabs);
    if (tab === "team") root.append(editing ? form(data.members.find(m => m.account === editing)) : team());
    else if (tab === "board") root.append(board());
    else root.append(rules());
  }

  function team() {
    const wrap = h("div");
    const tomorrow = data.members.filter(m => m.birthdayTomorrow && !m.self);
    if (tomorrow.length && data.canManage) wrap.append(h("p", "sp-note", "🎂 " + tomorrow.map(m => T("Yarın {name} doğum günü.").replace("{name}", m.name)).join(" ")));
    const grid = h("div", "sp-grid");
    for (const m of data.members) {
      const card = h("article", "sp-card");
      const head = h("div", "sp-head"), info = h("div");
      info.append(h("strong", "", m.name), h("small", "", [m.title, m.specialty].filter(Boolean).join(" · ") || m.roles.map(roleName).join(", ")));
      head.append(avatar(m), info); card.append(head);
      const badges = h("div", "sp-badges");
      for (const r of m.roles) badges.append(h("span", "sp-badge", roleName(r)));
      if (m.published) badges.append(h("span", "sp-badge live", "🌐 " + T("Web sitesinde yayında")));
      if (m.birthdayTomorrow) badges.append(h("span", "sp-badge cake", "🎂 " + T("Yarın doğum günü")));
      else if (m.birthday) badges.append(h("span", "sp-badge", "🎂 " + dayText(m.birthday)));
      if (!m.hasProfile) badges.append(h("span", "sp-badge", T("Profil yok")));
      if (data.canManage && m.included === false) badges.append(h("span", "sp-badge", "⛔ " + T("Puana dahil değil")));
      card.append(badges);
      if (m.bioShort) card.append(h("p", "sp-bio", m.bioShort));
      if (m.hobbies) card.append(h("p", "sp-bio", "🎯 " + m.hobbies));
      if (!readonly) card.append(actions(m));
      grid.append(card);
    }
    wrap.append(grid);
    return wrap;
  }

  function btn(label, fn, cls = "button") { const b = h("button", cls, label); b.type = "button"; b.onclick = fn; return b; }
  function actions(m) {
    const a = h("div", "sp-actions");
    if (m.self || data.canManage) a.append(btn(m.hasProfile ? T("Düzelt") : T("Profil oluştur"), () => { editing = m.account; render(); }));
    if (!data.canManage || !m.hasProfile) return a;
    a.append(photoButton(m, T(m.photo ? "Fotoğrafı değiştir" : "Fotoğraf ekle")));
    if (m.photo) a.append(btn(T("Kaldır"), async () => { if (await call("/remove-photo", { account: m.account })) { say(T("Fotoğraf kaldırıldı.")); render(); } }));
    a.append(btn(m.published ? T("Yayından kaldır") : T("Profil yayınla"), async () => {
      if (await call(m.published ? "/unpublish" : "/publish", { account: m.account })) { say(m.published ? T("Profil web sitesinden kaldırıldı.") : T("Profil web sitesinin Ekibimiz bölümünde yayınlandı.")); render(); }
    }, m.published ? "button" : "button primary"));
    const del = btn(T("Sil"), async () => {
      if (del.dataset.armed !== "1") { del.dataset.armed = "1"; del.textContent = T("Emin misiniz? Sil"); setTimeout(() => { if (del.isConnected) { del.dataset.armed = ""; del.textContent = T("Sil"); } }, 4000); return; }
      if (await call("/delete", { account: m.account })) { say(T("Profil silindi.")); render(); }
    }, "button sp-danger");
    a.append(del);
    return a;
  }

  function photoButton(m, label) {
    const lab = h("label", "button"); lab.textContent = label;
    const inp = h("input"); inp.type = "file"; inp.accept = "image/jpeg,image/png,image/webp"; inp.hidden = true;
    inp.onchange = async () => {
      const f = inp.files?.[0]; inp.value = ""; if (!f) return;
      try {
        const image = await shrink(f);
        if (await call("/photo", { account: m.account, image })) { say(T("Fotoğraf eklendi.")); render(); }
      } catch { say(T("Fotoğraf okunamadı. JPG, PNG veya WEBP seçin.")); }
    };
    lab.append(inp); return lab;
  }
  // Fotoğraf cihazda kare kırpılır ve 640 piksele küçültülür (sunucuya küçük dosya gider).
  function shrink(file) {
    return new Promise((resolve, reject) => {
      // Uygulamanın güvenlik politikası blob: görsellere izin vermez; dosya data: adresi olarak okunur.
      const reader = new FileReader(), img = new Image();
      img.onload = () => {
        const side = Math.min(img.naturalWidth, img.naturalHeight), size = Math.min(640, side);
        if (side < 120) { reject(new Error("small")); return; }
        const c = document.createElement("canvas"); c.width = c.height = size;
        c.getContext("2d").drawImage(img, (img.naturalWidth - side) / 2, (img.naturalHeight - side) / 2, side, side, 0, 0, size, size);
        resolve(c.toDataURL("image/jpeg", 0.86));
      };
      img.onerror = () => reject(new Error("read"));
      reader.onload = () => { img.src = String(reader.result); };
      reader.onerror = () => reject(new Error("read"));
      reader.readAsDataURL(file);
    });
  }

  function field(label, name, value, { type = "text", max, hint, area = false, required = false } = {}) {
    const l = h("label"); l.append(document.createTextNode(label));
    const i = area ? h("textarea") : h("input");
    if (!area) i.type = type; i.name = name; i.value = value || ""; if (max) i.maxLength = max; if (required) i.required = true;
    l.append(i); if (hint) l.append(h("small", "", hint));
    if (max && area) { const c = h("small", "", ""); const upd = () => { c.textContent = i.value.length + " / " + max; }; i.addEventListener("input", upd); upd(); l.append(c); }
    return l;
  }

  function form(m) {
    if (!m) { editing = null; return team(); }
    const f = h("form", "sp-form");
    f.append(h("h3", "", (m.hasProfile ? T("Profili düzelt") : T("Profil oluştur")) + " · " + m.memberName));
    const row = h("div", "row");
    const today = new Date().toISOString().slice(0, 10);
    const bday = field(T("Doğum tarihi"), "birthday", m.birthday && m.birthday.length === 10 ? m.birthday : "", { type: "date", required: true, hint: T("Gün, ay ve yıl eksiksiz girilmelidir. Bayi yöneticilerine bir gün önce hatırlatılır.") });
    bday.querySelector("input").max = today;
    row.append(field(T("Ad soyad"), "name", m.name, { max: 120, required: true }), field(T("Unvan"), "title", m.title, { max: 80, hint: T("Örn. Veteriner Hekim, Veteriner Sağlık Teknikeri") }),
      field(T("Uzmanlık"), "specialty", m.specialty, { max: 120 }), bday);
    f.append(row);
    const pub = h("fieldset"); pub.append(h("legend", "", T("Profil fotoğrafı ve Kısa biyografisi (Web sitenizde yayınlanacak)")));
    const pr = h("div", "sp-photo-row"); pr.append(avatar(m));
    if (data.canManage && m.hasProfile && !readonly) {
      pr.append(photoButton(m, T(m.photo ? "Fotoğrafı değiştir" : "Fotoğraf ekle")));
      if (m.photo) pr.append(btn(T("Kaldır"), async () => { if (await call("/remove-photo", { account: m.account })) { say(T("Fotoğraf kaldırıldı.")); render(); } }));
    } else pr.append(h("small", "", data.canManage ? T("Fotoğraf eklemek için önce profili kaydedin.") : T("Profil fotoğrafını bayi yöneticisi ekler.")));
    pub.append(pr, field(T("Kısa biyografi"), "bioShort", m.bioShort, { area: true, max: 400, hint: T("Yalnız VetZimo web sitenizin Ekibimiz bölümünde, bayi yöneticisi yayınlarsa görünür.") }));
    f.append(pub);
    const priv = h("fieldset"); priv.append(h("legend", "", T("Ekip içi bilgiler (web sitesinde yayınlanmaz)")));
    priv.append(field(T("Detaylı biyografi"), "bio", m.bio, { area: true, max: 4000 }), field(T("Hobiler ve ilgi alanları"), "hobbies", m.hobbies, { max: 400, hint: T("Örn. doğa yürüyüşü, fotoğrafçılık, kedi bakımı") }));
    if (data.canManage) priv.append(field(T("Web sitesindeki sıra"), "position", String(m.position || 0), { type: "number", hint: T("Küçük sayı önce gösterilir.") }));
    f.append(priv);
    const bar = h("div", "sp-actions");
    const save = h("button", "button primary", T("Kaydet")); save.type = "submit";
    bar.append(save, btn(T("Vazgeç"), () => { if (mode === "self") history.back(); else { editing = null; render(); } }));
    f.append(bar);
    f.onsubmit = async ev => {
      ev.preventDefault();
      const v = Object.fromEntries(new FormData(f).entries());
      if (!/^\d{4}-\d{2}-\d{2}$/.test(v.birthday || "")) { say(T("Doğum tarihini gün, ay ve yıl olarak eksiksiz girin.")); return; }
      const body = { account: m.account, name: v.name, title: v.title, specialty: v.specialty, birthday: v.birthday, bioShort: v.bioShort, bio: v.bio, hobbies: v.hobbies };
      if (data.canManage) body.position = Number(v.position || 0);
      if (await call("", body)) { say(T("Profil kaydedildi.")); editing = null; render(); }
      else if (mode === "self") save.disabled = false;
    };
    if (readonly) f.querySelectorAll("input,textarea,button[type=submit]").forEach(x => { x.disabled = true; });
    return f;
  }

  const monthName = p => { const [y, m] = p.split("-"); return new Date(+y, +m - 1, 1).toLocaleDateString("tr-TR", { month: "long", year: "numeric" }); };
  function podium(rows, key, title, value) {
    const p = h("div", "sp-panel"); p.append(h("h3", "", title));
    const top = rows.filter(r => r[key] > 0).sort((a, b) => a[key] - b[key]).slice(0, 3);
    if (!top.length) { p.append(h("p", "sp-bio", T("Bu ay henüz satış yok."))); return p; }
    const pod = h("div", "sp-podium");
    for (const r of top) { const s = h("div", "sp-step p" + r[key]); s.append(h("b", "", ["🥇", "🥈", "🥉"][r[key] - 1]), h("span", "", r.name)); if (value) s.append(h("span", "", value(r))); pod.append(s); }
    p.append(pod); return p;
  }
  function table(rows, cols) {
    const w = h("div", "sp-wrap"), t = h("table", "sp-table"), tr = h("tr");
    for (const [l, , n] of cols) { const th = h("th", n ? "n" : "", l); th.scope = "col"; tr.append(th); }
    const thead = h("thead"); thead.append(tr); t.append(thead);
    const tb = h("tbody");
    for (const r of rows) { const row = h("tr"); for (const [, f, n] of cols) { const v = f(r), td = h("td", n ? "n" : "", v instanceof Node ? "" : v); if (v instanceof Node) td.append(v); row.append(td); } tb.append(row); }
    t.append(tb); w.append(t); return w;
  }
  const SCOPE = { all: "Puan tüm şubelerin genel sıralamasından verilir.", branch: "Puan her şubenin kendi sıralamasından verilir.", both: "Puan hem genel sıralamadan hem şube sıralamasından verilir." };
  let boardView = "all";
  function board() {
    const b = data.board, wrap = h("div", "sp-page"), mgr = data.canManage;
    // Şube görünümü: Tüm şubeler (genel) + her şube (ortak veri kullanan şubeler tek grup).
    const groups = new Map();
    for (const gr of [...(b.groups || []), ...((b.last && b.last.groups) || [])]) if (!groups.has(gr.id)) groups.set(gr.id, gr.name);
    if (boardView !== "all" && !groups.has(boardView)) boardView = "all";
    const pick = list => ((list || []).find(x => x.id === boardView) || { rows: [] }).rows;
    if (groups.size) {
      const seg = h("div", "sp-tabs sp-scope"); seg.setAttribute("role", "tablist");
      for (const [id, name] of [["all", "🏢 " + T("Tüm şubeler")], ...[...groups].map(([id, n]) => [id, "📍 " + n])]) {
        const x = btn(name, () => { boardView = id; render(); }, "sp-tab" + (boardView === id ? " active" : ""));
        x.setAttribute("role", "tab"); x.setAttribute("aria-selected", String(boardView === id)); seg.append(x);
      }
      wrap.append(seg, h("p", "sp-bio", T(SCOPE[b.scope || "all"])));
    }
    const byBranch = boardView !== "all";
    const live = byBranch ? pick(b.groups) : (b.live || []);
    const lastRows = byBranch ? pick(b.last.groups) : b.last.rows;
    const g = h("div", "sp-board");
    g.append(podium(live, "rankProfit", "💰 " + T("En çok kâr") + " · " + monthName(b.period), mgr ? r => fmt(r.profit) : null),
      podium(live, "rankSales", "🛒 " + T("En çok satış") + " · " + monthName(b.period), mgr ? r => r.sales + " " + T("satış") : null));
    wrap.append(g);
    const split = !byBranch && b.scope === "both";
    const cols = [[T("Ekip üyesi"), r => r.name], [T("Kâr sırası"), r => r.rankProfit || "—", 1], [T("Satış sırası"), r => r.rankSales || "—", 1],
      ...(split ? [[T("Genel puan"), r => r.pointsAll ?? 0, 1], [T("Şube puanı"), r => r.pointsBranch ?? 0, 1]] : []),
      [byBranch ? T("Şube puanı") : T("Puan"), r => r.points, 1]];
    const money = mgr ? [[T("Satış"), r => r.sales ?? 0, 1], [T("Ciro"), r => fmt(r.revenue), 1], [T("Kâr"), r => fmt(r.profit), 1]] : [];
    // Bu ay yapılıp henüz tahsil edilmeyen satışlar: sıralamaya ve puana girmez, tahsil edildiği ay sayılır.
    const pendCol = [[T("Tahsil edilmedi"), r => {
      const n = r.pendingCount || 0; if (!n) return "—";
      const el = h("span", "sp-pend", n + " " + T("satış") + (mgr && r.pending ? " · " + fmt(r.pending) : ""));
      el.title = T("Bu satışlar tahsil edilmediği için sıralamaya ve puana sayılmadı; tahsil edildiği ay sayılır."); return el;
    }, 1]];
    const where = byBranch ? " · " + groups.get(boardView) : (groups.size ? " · " + T("Tüm şubeler") : "");
    const p1 = h("div", "sp-panel"); p1.append(h("h3", "", T("Bu ayın canlı sıralaması (ay sonunda kesinleşir)") + where));
    if (mgr) p1.append(h("p", "sp-bio", T("Ciro ve kâr tahsilat esasıdır: yalnız tahsil edilen para, alındığı ayda sayılır.")));
    const pendTotal = live.reduce((a, r) => a + (r.pendingCount || 0), 0);
    if (pendTotal) p1.append(h("p", "sp-note warn", "⏳ " + T("Tahsil edilmeyen {n} satış sıralamaya ve puana sayılmadı. Tahsilat alındığında o ayın puanına eklenir.").replace("{n}", pendTotal)));
    p1.append(live.length ? table(live, [...cols, ...money, ...pendCol]) : h("p", "sp-bio", T("Bu ay henüz satış yok.")));
    wrap.append(p1);
    if (mgr && !byBranch && (b.unmatched || []).length) wrap.append(unmatchedPanel(b.unmatched));
    const p2 = h("div", "sp-panel"); p2.append(h("h3", "", monthName(b.last.period) + " · " + T("kesinleşen puanlar") + where));
    p2.append(lastRows.length ? table(lastRows, [...cols, ...(mgr ? [...money, ...(byBranch ? [] : [[T("Ekstra kazanç"), r => fmt(r.bonus), 1]])] : [])])
      : h("p", "sp-bio", b.last.closedAt ? T("Bu ay puan alan olmadı.") : T("Ay kapanışı bekleniyor.")));
    wrap.append(p2);
    const p3 = h("div", "sp-panel"); p3.append(h("h3", "", b.year.year + " · " + T("yıl toplamı ve yıl sonu hediyeleri") + (groups.size ? " · " + T("Tüm şubeler") : "")));
    p3.append(b.year.rows.length ? table(b.year.rows, [[T("Ekip üyesi"), r => r.name], [T("Puan"), r => r.points, 1], [T("Ay"), r => r.months ?? 0, 1],
      ...(mgr ? [[T("Ekstra kazanç"), r => fmt(r.bonus), 1]] : []), [T("Hediye"), r => r.gift || "—"]]) : h("p", "sp-bio", T("Henüz kesinleşen ay yok.")));
    if (data.rules.gifts.length) p3.append(h("p", "sp-bio", "🎁 " + data.rules.gifts.map(g => g.points + " " + T("puan") + ": " + g.gift).join(" · ")));
    wrap.append(p3);
    return wrap;
  }

  // Satışta farklı yazılmış personel adları (ör. "Dr. Merve", "merve yücel (Merkez)") hiçbir üyeyle eşleşmezse sıralamaya giremez;
  // yönetici bu adı bir ekip üyesine bağlar, sonraki tüm hesaplarda o üyeye sayılır.
  function unmatchedPanel(rows) {
    const p = h("div", "sp-panel sp-unmatched");
    p.append(h("h3", "", "🔗 " + T("Eşleşmeyen satış adları")),
      h("p", "sp-bio", T("Bu adlarla yapılan satışlar hiçbir ekip üyesine bağlı olmadığı için sıralamaya girmedi. Adı doğru kişiye bağlayın; geçmiş ve gelecek satışlar o kişiye sayılır.")));
    const list = h("div", "sp-um-list");
    for (const r of rows) {
      const row = h("div", "sp-um-row"), info = h("div", "sp-um-info");
      info.append(h("strong", "", r.name), h("small", "", [r.sales ? r.sales + " " + T("satış") + " · " + fmt(r.revenue) : "", r.pendingCount ? r.pendingCount + " " + T("tahsil edilmedi") : ""].filter(Boolean).join(" · ")));
      const sel = h("select"); sel.setAttribute("aria-label", T("Ekip üyesi seçin"));
      sel.append(new Option(T("Ekip üyesi seçin"), ""));
      for (const m of data.members) sel.append(new Option(m.memberName || m.name, m.account));
      const go = btn(T("Bağla"), async () => {
        if (!sel.value) { say(T("Ekip üyesi seçin")); return; }
        go.disabled = true;
        if (await call("/alias", { name: r.name, account: sel.value })) { say(T("Ad eşleştirildi.")); render(); } else go.disabled = false;
      }, "button primary");
      if (r.name === "Belirtilmemiş") { sel.disabled = true; go.disabled = true; info.append(h("small", "", T("Satışta personel seçilmemiş; satış kaydından personel seçin."))); }
      row.append(info, sel, go); list.append(row);
    }
    p.append(list); return p;
  }

  function rules() {
    const r = data.rules, f = h("form", "sp-form");
    f.append(h("h3", "", T("Puan ve hediye kuralları")), h("p", "sp-bio", T("Her ay sonunda en çok kâr ve en çok satış yapan ilk üç kişiye puan verilir. Puan × TL değeri o ayın ekstra kazancıdır; yıl toplamı hediye basamaklarını belirler.")));
    const num = (label, name, v, step = "1") => { const l = field(label, name, String(v), { type: "number" }); const i = l.querySelector("input"); i.min = "0"; i.step = step; return l; };
    const r1 = h("div", "row");
    r1.append(num("💰 " + T("Kâr 1."), "p0", r.profit[0]), num(T("Kâr 2."), "p1", r.profit[1]), num(T("Kâr 3."), "p2", r.profit[2]));
    const r2 = h("div", "row");
    r2.append(num("🛒 " + T("Satış 1."), "s0", r.sales[0]), num(T("Satış 2."), "s1", r.sales[1]), num(T("Satış 3."), "s2", r.sales[2]));
    const r3 = h("div", "row"); r3.append(num(T("1 puanın TL değeri (ekstra kazanç)"), "pointValue", r.pointValue, "0.01"));
    const sc = h("label", "", T("Puan kaynağı (şubeler)")), sel = h("select"); sel.name = "scope";
    for (const [k, l] of [["all", "Genel sıralama (tüm şubeler birlikte)"], ["branch", "Şube içi sıralama (her şube ayrı)"], ["both", "İkisi birden (genel + şube)"]]) {
      const o = h("option", "", T(l)); o.value = k; o.selected = (r.scope || "all") === k; sel.append(o);
    }
    sc.append(sel, h("small", "", T("İki sıralama da her zaman görünür. Tek şubeniz varsa puan bir kez verilir.")));
    r3.append(sc);
    f.append(r1, r2, r3);
    const people = h("fieldset"); people.append(h("legend", "", "👥 " + T("Sıralama, puan ve ödüllere dahil olanlar")));
    people.append(h("small", "", T("İşareti kaldırılan kişi sıralamada görünmez ve puan almaz. Yeni eklenen ekip üyeleri otomatik dahil olur.")));
    const pbox = h("div", "sp-people");
    for (const m of data.members) {
      const l = h("label"), c = h("input"); c.type = "checkbox"; c.checked = m.included !== false; c.dataset.account = m.account;
      const t = h("span"); t.append(document.createTextNode(m.name), h("small", "", m.roles.map(roleName).join(", ")));
      l.append(c, t); pbox.append(l);
    }
    const all = h("div", "sp-actions");
    all.append(btn(T("Tümünü seç"), () => pbox.querySelectorAll("input").forEach(x => { x.checked = true; })), btn(T("Hiçbirini seçme"), () => pbox.querySelectorAll("input").forEach(x => { x.checked = false; })));
    people.append(pbox, all);
    f.append(people);
    const gifts = h("fieldset"); gifts.append(h("legend", "", "🎁 " + T("Yıl sonu hediye basamakları")));
    const rowsBox = h("div", "sp-page");
    const addRow = (g = { points: "", gift: "" }) => {
      const line = h("div", "sp-gift");
      const p = h("input"); p.type = "number"; p.min = "1"; p.placeholder = T("Puan"); p.value = g.points; p.dataset.k = "points";
      const t = h("input"); t.maxLength = 120; t.placeholder = T("Hediye (örn. hafta sonu tatili)"); t.value = g.gift; t.dataset.k = "gift";
      line.append(p, t, btn(T("Kaldır"), () => line.remove(), "button sp-danger")); rowsBox.append(line);
    };
    r.gifts.forEach(addRow); if (!r.gifts.length) addRow();
    gifts.append(rowsBox, btn(T("Basamak ekle"), () => addRow()));
    f.append(gifts);
    const save = h("button", "button primary", T("Kuralları kaydet")); save.type = "submit";
    f.append(save);
    f.onsubmit = async ev => {
      ev.preventDefault();
      const v = Object.fromEntries(new FormData(f).entries());
      const body = { rules: { profit: [v.p0, v.p1, v.p2].map(Number), sales: [v.s0, v.s1, v.s2].map(Number), pointValue: Number(v.pointValue || 0), scope: v.scope || "all",
        exclude: [...pbox.querySelectorAll("input[data-account]")].filter(x => !x.checked).map(x => x.dataset.account),
        gifts: [...rowsBox.children].map(l => ({ points: Number(l.querySelector("[data-k=points]").value || 0), gift: l.querySelector("[data-k=gift]").value })) } };
      if (await call("/rules", body)) { say(T("Kurallar kaydedildi.")); render(); }
    };
    if (readonly) f.querySelectorAll("input,button").forEach(x => { x.disabled = true; });
    return f;
  }

  load();
}
