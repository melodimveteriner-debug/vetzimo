// İYS onayları: imzalı onay formlarındaki ticari ileti tercihleri İYS'ye kendiliğinden bildirilir; kâğıt/ıslak imza onayları elle eklenir;
// İYS'deki retler (vatandaşın e-Devlet / İYS uygulamasından verdiği) çekilir ve bu numaralara ticari ileti gönderilmez.
// Sunucudan gelen metinler yalnız textContent ile yazılır. Bağlantı şifresi hiçbir zaman ekrana geri gelmez.

const STATE = { pending: "Sırada", sending: "Gönderiliyor", sent: "İYS'ye bildirildi", failed: "Yeniden denenecek", rejected: "Reddedildi", cancelled: "İptal edildi" };
const SOURCE = {
  HS_FIZIKSEL_ORTAM: "Fiziksel ortam (klinikte)", HS_ISLAK_IMZA: "Islak imzalı form", HS_WEB: "Web / çevrim içi form", HS_CAGRI_MERKEZI: "Çağrı merkezi / telefon",
  HS_MESAJ: "SMS ile", HS_EPOSTA: "E-posta ile", HS_SOSYAL_MEDYA: "Sosyal medya", HS_ETKINLIK: "Etkinlik", HS_MOBIL: "Mobil uygulama", HS_EORTAM: "Diğer elektronik ortam",
};
const ORIGIN = { permit: "Onay formu", manual: "Elle kayıt", iys: "İYS", local: "VetZimo" };
const TABS = [["queue", "Bildirim kuyruğu"], ["due", "Süresi yaklaşanlar"], ["ret", "İYS retleri"], ["add", "Elle kayıt ekle"], ["query", "Numara sorgula"], ["settings", "Bağlantı ayarları"], ["help", "Nasıl çalışır?"]];

export function mountIys(root, { fetch: api, tr, toast, go }) {
  if (!document.querySelector("link[data-iys-css]")) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/iys-consent.css?v=1"; l.dataset.iysCss = "1"; document.head.appendChild(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "iy-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const lang = () => document.documentElement.lang || "tr-TR";
  const nf = new Intl.NumberFormat(lang());
  const when = sec => { if (!sec) return "—"; try { return new Date(sec * 1000).toLocaleString(lang(), { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }); } catch { return ""; } };
  const stamp = s => { if (!s) return "—"; try { return new Date(s.replace(" ", "T") + "+03:00").toLocaleString(lang(), { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }); } catch { return s; } };
  const phone = p => (/^\+905\d{9}$/.test(p) ? "0" + p.slice(3, 6) + " " + p.slice(6, 9) + " " + p.slice(9, 11) + " " + p.slice(11) : p);
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-iys-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-iys-" + k, JSON.stringify(v)); } catch {} } };

  let data = null, busy = false, tab = store.get("tab", "queue"), filter = { state: "", q: "", page: 1 };

  const load = async () => {
    if (busy) return; busy = true;
    const qs = new URLSearchParams({ state: filter.state, q: filter.q, page: String(filter.page) });
    try {
      const r = await api("/api/iys?" + qs);
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || t("Sayfa yüklenemedi."));
      data = j; render();
    } catch (e) { if (!data) root.replaceChildren(el("p", "iy-error", t(e.message))); else toast(t(e.message)); }
    finally { busy = false; }
  };
  const send = async (action, body) => {
    const r = await api("/api/iys/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || t("İşlem tamamlanamadı."));
    return j;
  };
  const guard = async (b, fn) => { if (b.disabled) return; b.disabled = true; b.setAttribute("aria-busy", "true"); try { await fn(); } catch (e) { toast(t(e.message)); } finally { b.disabled = false; b.removeAttribute("aria-busy"); } };

  const badge = (text, kind) => el("span", "iy-badge is-" + kind, text);
  const stateBadge = s => badge(t(STATE[s] || s), { pending: "info", sending: "info", sent: "ok", failed: "warn", rejected: "bad", cancelled: "mute" }[s] || "mute");
  const statusBadge = s => badge(s === "ONAY" ? t("Onay") : t("Ret"), s === "ONAY" ? "ok" : "bad");
  const field = (label, input, hint) => { const w = el("label", "iy-field"); w.appendChild(el("span", "", label)); w.appendChild(input); if (hint) w.appendChild(el("small", "", hint)); return w; };
  const input = (type, value = "", attrs = {}) => { const i = el("input"); i.type = type; i.value = value; for (const [k, v] of Object.entries(attrs)) i.setAttribute(k, v); return i; };
  const select = (opts, value) => { const s = el("select"); for (const [v, l] of opts) { const o = el("option", "", l); o.value = v; s.appendChild(o); } s.value = value; if (s.selectedIndex < 0) s.selectedIndex = 0; return s; };

  const deadlineText = r => {
    if (r.status !== "ONAY" || !["pending", "sending", "failed"].includes(r.state)) return el("span", "iy-muted", "—");
    const left = r.deadline - data.now;
    if (left < 0) return badge(t("Süre geçti"), "bad");
    const h = Math.floor(left / 3600);
    return badge(h < 24 ? t("{n} saat kaldı", { n: h }) : t("{n} gün kaldı", { n: Math.ceil(h / 24) }), h < 24 ? "warn" : "info");
  };

  // ------------------------------------------------------------------ bölümler
  function hero() {
    const s = data.settings;
    const h = el("section", "iy-hero");
    const tx = el("div", "iy-hero-text");
    tx.appendChild(el("span", "iy-eyebrow", t("İleti Yönetim Sistemi")));
    tx.appendChild(el("h1", "", t("İYS Onayları")));
    tx.appendChild(el("p", "", t("Ticari ileti onaylarınız İYS'ye kendiliğinden bildirilir; İYS'de ret veren numaralara kampanya mesajı gönderilmez.")));
    h.appendChild(tx);
    const st = el("div", "iy-status");
    let kind = "ok", label = t("Bağlı ve çalışıyor");
    if (!data.eligible) { kind = "mute"; label = t(data.reason); }
    else if (!s.enabled) { kind = "mute"; label = t("Entegrasyon kapalı"); }
    else if (!data.ready) { kind = "warn"; label = t("Bağlantı bilgileri eksik"); }
    else if (s.lastError) { kind = "bad"; label = t("Son eşitlemede hata"); }
    st.appendChild(badge(label, kind));
    if (s.enabled) {
      st.appendChild(el("small", "", t("Son bildirim: {a}", { a: when(s.lastPush) })));
      st.appendChild(el("small", "", t("Son İYS eşitlemesi: {a}", { a: when(s.lastPull) })));
      if (s.env === "test") st.appendChild(badge(t("Test ortamı"), "warn"));
    }
    const ctl = el("div", "iy-hero-ctl");
    if (data.canManage && data.ready && data.eligible) {
      const b = btn(t("Şimdi eşitle"), "is-light");
      b.onclick = () => guard(b, async () => { const j = await send("sync"); toast(t("{a} kayıt bildirildi, {b} değişiklik alındı.", { a: j.sent || 0, b: j.pulled || 0 })); await load(); });
      ctl.appendChild(b);
    }
    ctl.appendChild(btn(t("Yenile"), "is-ghost", () => load()));
    st.appendChild(ctl);
    h.appendChild(st);
    return h;
  }

  function notices() {
    const w = el("div", "iy-notices");
    const s = data.settings;
    if (data.late) w.appendChild(el("p", "iy-note is-bad", t("{n} onay 3 iş günü içinde İYS'ye bildirilemedi. Kayıtları kontrol edin.", { n: data.late })));
    if (data.soon) w.appendChild(el("p", "iy-note is-warn", t("{n} onayın İYS'ye bildirim süresi 24 saatten az.", { n: data.soon })));
    if (s.enabled && s.lastError) w.appendChild(el("p", "iy-note is-bad", t("İYS hatası: {e}", { e: s.lastError })));
    if (!s.enabled && data.eligible) w.appendChild(el("p", "iy-note is-info", data.canManage ? t("Entegrasyonu açmak için Bağlantı ayarları sekmesine İYS bilgilerinizi girin.") : t("İYS entegrasyonu henüz açılmadı. Bayi yöneticinizle görüşün.")));
    return w.childNodes.length ? w : null;
  }

  function tiles() {
    const c = data.counts, w = el("div", "iy-tiles");
    const tile = (label, value, kind, sub, go2) => {
      const d = el(go2 ? "button" : "div", "iy-tile is-" + kind); if (go2) { d.type = "button"; d.onclick = go2; }
      d.appendChild(el("span", "", label)); d.appendChild(el("b", "", nf.format(value))); if (sub) d.appendChild(el("small", "", sub)); return d;
    };
    const pick = st => () => { filter = { state: st, q: "", page: 1 }; setTab("queue"); load(); };
    w.appendChild(tile(t("Bildirim bekleyen"), (c.pending || 0) + (c.sending || 0), "info", t("Sıradaki kayıtlar"), pick("pending")));
    w.appendChild(tile(t("İYS'ye bildirildi"), c.sent || 0, "ok", null, pick("sent")));
    w.appendChild(tile(t("Yeniden denenecek"), c.failed || 0, "warn", t("Geçici hata"), pick("failed")));
    w.appendChild(tile(t("Reddedildi"), c.rejected || 0, "bad", t("Düzeltip yeniden gönderin"), pick("rejected")));
    w.appendChild(tile(t("Onaylı numara"), data.stateCounts.ONAY || 0, "ok", t("İYS'de ONAY")));
    w.appendChild(tile(t("Ret veren numara"), data.stateCounts.RET || 0, "bad", t("Ticari ileti gönderilmez"), () => setTab("ret")));
    return w;
  }

  function tabs() {
    const nav = el("div", "iy-tabs"); nav.setAttribute("role", "tablist");
    for (const [k, label] of TABS) {
      if (k === "settings" && !data.canManage) continue;
      if ((k === "add") && !data.canWrite) continue;
      const b = el("button", k === tab ? "is-on" : "", t(label)); b.type = "button"; b.setAttribute("role", "tab"); b.setAttribute("aria-selected", String(k === tab));
      if (k === "due" && (data.late || data.soon)) b.appendChild(el("i", "iy-dot", nf.format(data.late + data.soon)));
      b.onclick = () => setTab(k); nav.appendChild(b);
    }
    return nav;
  }
  const setTab = k => { tab = k; store.set("tab", k); render(); };

  const rowsTable = (rows, actions) => {
    const w = el("div", "iy-tbl"); const tb = el("table"); const th = el("thead"); const hr = el("tr");
    const heads = [t("Numara"), t("Müşteri"), t("Tercih"), t("Kaynak"), t("Onay tarihi"), t("Son gün"), t("Durum"), ""];
    heads.forEach(h => { const c = el("th", "", h); c.scope = "col"; hr.appendChild(c); });
    th.appendChild(hr); tb.appendChild(th);
    const body = el("tbody");
    for (const r of rows) {
      const tr2 = el("tr", r.late ? "is-late" : "");
      const cell = (label, v) => { const c = el("td"); c.dataset.label = label; if (v instanceof Node) c.appendChild(v); else c.textContent = v; tr2.appendChild(c); return c; };
      cell(heads[0], phone(r.recipient)).classList.add("iy-num");
      const who = el("div", "iy-who"); who.appendChild(el("span", "", r.clientName || "—")); who.appendChild(el("small", "", t(ORIGIN[r.origin] || r.origin) + (r.createdBy ? " · " + r.createdBy : ""))); cell(heads[1], who);
      cell(heads[2], statusBadge(r.status));
      cell(heads[3], t(SOURCE[r.source] || r.source));
      cell(heads[4], stamp(r.consentDate));
      cell(heads[5], deadlineText(r));
      const st = el("div", "iy-st"); st.appendChild(stateBadge(r.state));
      if (r.state === "sent" && r.sentAt) st.appendChild(el("small", "", when(r.sentAt)));
      if (r.error) st.appendChild(el("small", "iy-err", r.error));
      if (r.note) st.appendChild(el("small", "", r.note));
      cell(heads[6], st);
      const act = el("div", "iy-act");
      if (actions && data.canWrite) {
        if (["failed", "rejected", "cancelled"].includes(r.state)) { const b = btn(t("Yeniden gönder"), "is-small"); b.onclick = () => guard(b, async () => { await send("retry", { id: r.id }); toast(t("Kayıt yeniden sıraya alındı.")); await load(); }); act.appendChild(b); }
        if (["pending", "failed"].includes(r.state)) { const b = btn(t("İptal"), "is-small is-ghost"); b.onclick = () => guard(b, async () => { await send("cancel", { id: r.id }); toast(t("Kayıt iptal edildi.")); await load(); }); act.appendChild(b); }
      }
      cell("", act);
      body.appendChild(tr2);
    }
    tb.appendChild(body); w.appendChild(tb); return w;
  };

  function queue() {
    const c = el("section", "iy-card");
    const bar = el("div", "iy-bar");
    const st = select([["", t("Tüm durumlar")], ["pending", t("Sırada")], ["sent", t("İYS'ye bildirildi")], ["failed", t("Yeniden denenecek")], ["rejected", t("Reddedildi")], ["cancelled", t("İptal edildi")]], filter.state);
    st.setAttribute("aria-label", t("Durum"));
    st.onchange = () => { filter.state = st.value; filter.page = 1; load(); };
    const q = input("search", filter.q, { placeholder: t("Numara ara"), inputmode: "numeric", "aria-label": t("Numara ara") });
    let deb = 0; q.oninput = () => { clearTimeout(deb); deb = setTimeout(() => { filter.q = q.value.trim(); filter.page = 1; load(); }, 400); };
    bar.appendChild(st); bar.appendChild(q);
    bar.appendChild(el("span", "iy-muted", t("{n} kayıt", { n: nf.format(data.total) })));
    c.appendChild(bar);
    if (!data.rows.length) c.appendChild(el("p", "iy-empty", t("Bu görünümde kayıt yok.")));
    else c.appendChild(rowsTable(data.rows, true));
    if (data.pages > 1) {
      const p = el("div", "iy-pager");
      const prev = btn("‹", "is-small is-ghost", () => { filter.page--; load(); }); prev.disabled = data.page <= 1; prev.setAttribute("aria-label", t("Önceki sayfa"));
      const next = btn("›", "is-small is-ghost", () => { filter.page++; load(); }); next.disabled = data.page >= data.pages; next.setAttribute("aria-label", t("Sonraki sayfa"));
      p.appendChild(prev); p.appendChild(el("span", "", t("Sayfa {a} / {b}", { a: data.page, b: data.pages }))); p.appendChild(next);
      c.appendChild(p);
    }
    return c;
  }

  function due() {
    const c = el("section", "iy-card");
    c.appendChild(el("h2", "", t("Bildirim süresi yaklaşan onaylar")));
    c.appendChild(el("p", "iy-muted", t("Kanun gereği, klinikte alınan ticari ileti onayı alındıktan sonra 3 iş günü içinde İYS'ye yüklenmelidir. Hafta sonu sayılmaz; resmî tatilleri ayrıca dikkate alın.")));
    if (!data.due.length) c.appendChild(el("p", "iy-empty", t("Süresi yaklaşan bildirim yok.")));
    else c.appendChild(rowsTable(data.due, true));
    return c;
  }

  function retList() {
    const c = el("section", "iy-card");
    c.appendChild(el("h2", "", t("İYS'de ret görünen numaralar")));
    c.appendChild(el("p", "iy-muted", t("Bu numaralara toplu ve kampanya mesajı gönderilmez; müşteri kartındaki işaretten bağımsız olarak engellenir. Bilgilendirme mesajları (randevu, aşı hatırlatma) etkilenmez.")));
    if (!data.retList.length) { c.appendChild(el("p", "iy-empty", t("Ret veren numara yok."))); return c; }
    const ol = el("ul", "iy-ret");
    for (const r of data.retList) {
      const li = el("li"); li.appendChild(el("b", "", phone(r.recipient)));
      li.appendChild(el("span", "", t(SOURCE[r.source] || r.source || "—") + " · " + stamp(r.consentDate)));
      li.appendChild(badge(t(ORIGIN[r.origin] || r.origin), r.origin === "iys" ? "info" : "mute"));
      ol.appendChild(li);
    }
    c.appendChild(ol); return c;
  }

  function addForm() {
    const f = el("form", "iy-card iy-form");
    f.appendChild(el("h2", "", t("Elle onay veya ret ekle")));
    f.appendChild(el("p", "iy-muted", t("Kâğıt form, ıslak imza ya da telefonla alınan onay ve retleri buradan ekleyin. Belgenin aslını saklayın; İYS denetiminde istenebilir.")));
    const grid = el("div", "iy-grid");
    const ph = input("tel", "", { placeholder: "05XX XXX XX XX", autocomplete: "off", required: "" });
    const nm = input("text", "", { maxlength: "160", placeholder: t("İsteğe bağlı") });
    const stt = select([["ONAY", t("Onay (ticari ileti almak istiyor)")], ["RET", t("Ret (ticari ileti istemiyor)")]], "ONAY");
    const src = select((data.sources || []).map(k => [k, t(SOURCE[k] || k)]), "HS_ISLAK_IMZA");
    const now = new Date(); now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
    const dt = input("datetime-local", now.toISOString().slice(0, 16), { required: "" });
    dt.max = now.toISOString().slice(0, 16);
    const note = input("text", "", { maxlength: "200", placeholder: t("Örn. form no, dosya yeri") });
    grid.appendChild(field(t("Cep telefonu"), ph));
    grid.appendChild(field(t("Müşteri adı"), nm));
    grid.appendChild(field(t("Tercih"), stt));
    grid.appendChild(field(t("Onayın alındığı yer"), src));
    grid.appendChild(field(t("Onay tarihi ve saati"), dt, t("İYS'ye bildirim süresi bu tarihten itibaren 3 iş günüdür.")));
    grid.appendChild(field(t("Not"), note));
    f.appendChild(grid);
    const sub = el("button", "iy-btn is-primary", t("Kuyruğa ekle")); sub.type = "submit";
    f.appendChild(sub);
    f.onsubmit = e => { e.preventDefault(); guard(sub, async () => {
      await send("add", { recipient: ph.value, clientName: nm.value, status: stt.value, source: src.value, consentDate: dt.value.replace("T", " "), note: note.value });
      toast(t("Kayıt kuyruğa eklendi.")); ph.value = ""; nm.value = ""; note.value = ""; tab = "queue"; filter = { state: "", q: "", page: 1 }; await load();
    }); };
    return f;
  }

  function queryForm() {
    const f = el("form", "iy-card iy-form");
    f.appendChild(el("h2", "", t("Numaranın İYS durumunu sorgula")));
    f.appendChild(el("p", "iy-muted", t("Kampanya göndermeden önce bir numaranın İYS'deki güncel onay durumunu görün. Sorgu sayısı sınırlıdır.")));
    const row = el("div", "iy-bar");
    const ph = input("tel", "", { placeholder: "05XX XXX XX XX", required: "", "aria-label": t("Cep telefonu") });
    const sub = el("button", "iy-btn is-primary", t("Sorgula")); sub.type = "submit";
    row.appendChild(ph); row.appendChild(sub); f.appendChild(row);
    const out = el("div", "iy-result"); out.setAttribute("aria-live", "polite"); f.appendChild(out);
    if (!data.ready) { sub.disabled = true; out.appendChild(el("p", "iy-muted", t("Sorgu için İYS entegrasyonu açık ve bağlantı bilgileri tam olmalıdır."))); }
    f.onsubmit = e => { e.preventDefault(); guard(sub, async () => {
      const j = await send("query", { recipient: ph.value });
      out.replaceChildren();
      if (!j.found) { out.appendChild(badge(t("İYS'de kayıt yok"), "mute")); out.appendChild(el("p", "iy-muted", t("Bu numaraya ticari ileti göndermek için önce onay alın."))); return; }
      out.appendChild(statusBadge(j.status));
      out.appendChild(el("p", "", phone(j.recipient) + " · " + t(SOURCE[j.source] || j.source) + " · " + stamp(j.consentDate)));
    }); };
    return f;
  }

  function settingsForm() {
    const s = data.settings;
    const f = el("form", "iy-card iy-form");
    f.appendChild(el("h2", "", t("İYS bağlantı ayarları")));
    f.appendChild(el("p", "iy-muted", t("Bilgileri iys.org.tr'deki hizmet sağlayıcı hesabınızdan alın (İYS kodu, marka kodu ve API kullanıcısı). Şifre şifrelenerek saklanır ve bir daha gösterilmez.")));
    if (!data.eligible) f.appendChild(el("p", "iy-note is-info", t(data.reason)));
    const grid = el("div", "iy-grid");
    const en = input("checkbox"); en.checked = !!s.enabled;
    const sw = el("label", "iy-switch"); sw.appendChild(en); sw.appendChild(el("span", "", t("İYS entegrasyonu açık")));
    const env = select([["live", t("Canlı ortam")], ["test", t("Test ortamı")]], s.env);
    const code = input("text", s.iysCode, { inputmode: "numeric", maxlength: "12", autocomplete: "off" });
    const brand = input("text", s.brandCode, { inputmode: "numeric", maxlength: "12", autocomplete: "off" });
    const user = input("text", s.username, { maxlength: "120", autocomplete: "off" });
    const pass = input("password", "", { maxlength: "200", autocomplete: "new-password", placeholder: s.hasSecret ? t("Kayıtlı · değiştirmek için yazın") : "" });
    const auto = input("checkbox"); auto.checked = s.autoSend !== false;
    const sw2 = el("label", "iy-switch"); sw2.appendChild(auto); sw2.appendChild(el("span", "", t("İmzalı onay formlarını kendiliğinden bildir")));
    grid.appendChild(sw); grid.appendChild(field(t("Ortam"), env));
    grid.appendChild(field(t("İYS kodu"), code)); grid.appendChild(field(t("Marka kodu"), brand));
    grid.appendChild(field(t("API kullanıcı adı"), user)); grid.appendChild(field(t("API şifresi"), pass));
    grid.appendChild(sw2);
    f.appendChild(grid);
    if (s.updatedAt) f.appendChild(el("p", "iy-muted", t("Son değişiklik: {who} · {at}", { who: s.updatedBy || "—", at: when(s.updatedAt) })));
    const row = el("div", "iy-bar");
    const sub = el("button", "iy-btn is-primary", t("Kaydet")); sub.type = "submit";
    row.appendChild(sub);
    if (s.iysCode && s.hasSecret) {
      const tb = btn(t("Bağlantıyı dene"), "is-ghost");
      tb.onclick = () => guard(tb, async () => { await send("test"); toast(t("İYS bağlantısı başarılı.")); await load(); });
      row.appendChild(tb);
    }
    f.appendChild(row);
    f.onsubmit = e => { e.preventDefault(); guard(sub, async () => {
      await send("settings", { enabled: en.checked, env: env.value, iysCode: code.value.trim(), brandCode: brand.value.trim(), username: user.value.trim(), password: pass.value, autoSend: auto.checked });
      pass.value = ""; toast(t("İYS ayarları kaydedildi.")); await load();
    }); };
    return f;
  }

  function help() {
    const c = el("section", "iy-card iy-help");
    c.appendChild(el("h2", "", t("İYS entegrasyonu nasıl çalışır?")));
    const steps = [
      t("Kliniğiniz iys.org.tr üzerinden hizmet sağlayıcı olarak kayıt olur ve bir API kullanıcısı oluşturur."),
      t("Bayi yöneticisi bu sayfadaki Bağlantı ayarları sekmesine İYS kodu, marka kodu ve API bilgilerini girer."),
      t("Müşteri onay formunda \"Kampanya, indirim ve tanıtım iletileri\" seçeneğini işaretleyip imzaladığında onay kendiliğinden İYS'ye bildirilir."),
      t("Daha önce onay veren bir müşteri yeni formda bu seçeneği kaldırırsa İYS'ye ret bildirilir."),
      t("Kâğıt formla ya da telefonla alınan onayları Elle kayıt ekle sekmesinden girin."),
      t("İYS'deki değişiklikler yarım saatte bir alınır. Müşteri İYS'den ret verdiyse toplu kampanya mesajı o numaraya gitmez."),
    ];
    const ol = el("ol"); for (const s of steps) ol.appendChild(el("li", "", s)); c.appendChild(ol);
    c.appendChild(el("p", "iy-note is-info", t("Randevu, aşı ve borç hatırlatmaları gibi bilgilendirme mesajları ticari ileti sayılmaz; İYS onayı gerektirmez ve bu entegrasyondan etkilenmez.")));
    return c;
  }

  function render() {
    const page = el("div", "iy-page");
    page.appendChild(hero());
    const n = notices(); if (n) page.appendChild(n);
    page.appendChild(tiles());
    if (!TABS.some(([k]) => k === tab) || (tab === "settings" && !data.canManage) || (tab === "add" && !data.canWrite)) tab = "queue";
    page.appendChild(tabs());
    const body = { queue, due, ret: retList, add: addForm, query: queryForm, settings: settingsForm, help }[tab]();
    page.appendChild(body);
    root.replaceChildren(page);
  }

  root.replaceChildren(el("p", "iy-loading", t("İYS onayları yükleniyor…")));
  load();
}
