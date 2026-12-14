// API ve Webhook yönetimi (yalnız bayi yöneticisi): salt okuma API anahtarları, kapsamlar, IP/şube/süre kısıtı,
// tek seferlik anahtar gösterimi, webhook adresleri (imzalı, yalnız kimlik taşıyan olaylar), 14 günlük kullanım,
// istek kaydı ve kopyalanabilir hızlı başlangıç belgeleri. Tüm metinler tr() ile 13 dile çevrilir; veriler DOM ile basılır.
const STYLE = "/open-api.css?v=1";
const DAYS = [[30, "30 gün"], [90, "90 gün"], [180, "180 gün"], [365, "1 yıl"], [0, "Süresiz"]];
const EVENT_LABEL = {patients: "Hastalar", clients: "Hasta sahipleri", appointments: "Randevular", vaccines: "Aşılar", exams: "Muayeneler", sales: "Satışlar", collections: "Tahsilatlar", products: "Ürünler"};
const REASON = {manual: "Elle iptal edildi", creator_removed: "Oluşturan yönetici ekipten çıktı"};

function h(tag, cls = "", text = "", props = {}) {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text !== "" && text != null) n.textContent = text;
  for (const [k, v] of Object.entries(props)) {
    if (k === "on") for (const [ev, fn] of Object.entries(v)) n.addEventListener(ev, fn);
    else if (k in n && !k.startsWith("aria") && k !== "role") n[k] = v;
    else n.setAttribute(k, v);
  }
  return n;
}

export function mountOpenApi(root, {fetch, tr, toast, lang = "tr"}) {
  if (!document.querySelector(`link[href="${STYLE}"]`)) document.head.append(h("link", "", "", {rel: "stylesheet", href: STYLE}));
  let data = null, tab = "keys", busy = false;
  const fmt = new Intl.DateTimeFormat("tr", {day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit"});
  const day = new Intl.DateTimeFormat(lang, {day: "2-digit", month: "short"});
  const when = t => t ? fmt.format(new Date(t * 1000)) : "—";
  const base = location.origin + "/api/v1";

  async function call(path, body) {
    const r = await fetch(path, body ? {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)} : {});
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(tr(j.error || "Sunucu isteği tamamlayamadı."));
    return j;
  }
  async function load() {
    root.replaceChildren(h("p", "oa-muted", tr("Yükleniyor…"), {role: "status"}));
    try { data = await call("/api/open-api"); render(); }
    catch (e) { root.replaceChildren(h("p", "oa-alert", e.message, {role: "alert"})); }
  }
  const copyBtn = (text, label = "Kopyala") => h("button", "oa-btn ghost sm", tr(label), {type: "button", on: {click: async ev => {
    const b = ev.currentTarget;
    try { await navigator.clipboard.writeText(text); b.textContent = tr("Kopyalandı"); setTimeout(() => (b.textContent = tr(label)), 1600); }
    catch { const sel = b.closest(".oa-secret, .oa-code")?.querySelector("code, pre"); if (sel) { const rg = document.createRange(); rg.selectNodeContents(sel); getSelection().removeAllRanges(); getSelection().addRange(rg); } }
  }}});
  const chip = (text, cls = "") => h("span", "oa-chip " + cls, text);
  const scopeLabel = s => tr(data.scopes[s] || s);

  function render() {
    const page = h("div", "oa-page");
    const hero = h("section", "oa-hero");
    const ht = h("div", "oa-hero-text");
    ht.append(h("p", "oa-eyebrow", "API · Webhook"), h("h1", "", tr("API ve Webhook")),
      h("p", "", tr("Muhasebe, CRM, raporlama veya kendi yazılımınız klinik verilerinizi güvenle okusun; değişiklikler olduğunda anında haber alsın. API yalnız okuma yapar, veri değiştiremez.")));
    const stats = h("div", "oa-stats");
    const active = data.keys.filter(k => k.state === "active").length;
    const today = data.usage.length ? data.usage[data.usage.length - 1] : null;
    for (const [n, l] of [[`${active}/${data.limits.keys}`, "Etkin anahtar"], [`${data.hooks.filter(x => x.active).length}/${data.limits.hooks}`, "Etkin webhook"],
      [String(data.usage.reduce((a, d) => a + d.requests, 0)), "İstek (14 gün)"], [`${data.limits.perMinute}/${tr("dk")}`, "İstek sınırı"]]) {
      const s = h("div", "oa-stat"); s.append(h("strong", "", n), h("span", "", tr(l))); stats.append(s);
    }
    hero.append(ht, stats);
    page.append(hero);
    if (!data.eligible) {
      const n = h("div", "oa-notice", "", {role: "note"});
      n.append(h("strong", "", tr(data.reason || "API erişimi bu hesapta kapalı.")),
        h("span", "", tr("Mevcut anahtarlar ve webhook'lar abonelik yeniden etkinleşene kadar çalışmaz.")), h("a", "oa-btn sm", tr("Paketleri gör"), {href: "#abonelik"}));
      page.append(n);
    }
    const tabs = h("div", "oa-tabs", "", {role: "tablist"});
    const body = h("div", "oa-body");
    for (const [k, l] of [["keys", "API anahtarları"], ["hooks", "Webhook'lar"], ["usage", "Kullanım ve kayıt"], ["docs", "Belgeler"]]) {
      tabs.append(h("button", "oa-tab", tr(l), {type: "button", role: "tab", "aria-selected": String(k === tab), on: {click: () => { tab = k; render(); }}}));
    }
    page.append(tabs, body);
    root.replaceChildren(page);
    ({keys: keysTab, hooks: hooksTab, usage: usageTab, docs: docsTab})[tab](body);
  }

  // ------------------------------------------------------------------ ortak kimlik doğrulama alanları
  function authFields(form) {
    const wrap = h("div", "oa-row");
    const pw = h("label", "oa-field"); pw.append(h("span", "", tr("Şifreniz")), h("input", "", "", {name: "password", type: "password", autocomplete: "current-password", required: true}));
    wrap.append(pw);
    if (data.twoFactor) {
      const c = h("label", "oa-field"); c.append(h("span", "", tr("Doğrulama kodu")), h("input", "", "", {name: "code", inputMode: "numeric", autocomplete: "one-time-code", maxLength: 9, required: true, placeholder: "123456"}));
      wrap.append(c);
    }
    form.append(wrap, h("p", "oa-hint", tr("Güvenlik için bu işlemde şifreniz yeniden sorulur.")));
  }
  function branchField(form, label) {
    if (data.branches.length < 2) return;
    const f = h("label", "oa-field"); const sel = h("select", "", "", {name: "branch"});
    sel.append(h("option", "", tr("Tüm şubeler"), {value: ""}));
    for (const b of data.branches) sel.append(h("option", "", b.name, {value: b.id}));
    f.append(h("span", "", tr(label)), sel); form.append(f);
  }
  const branchName = id => id ? (data.branches.find(b => b.id === id)?.name || id) : tr("Tüm şubeler");
  async function submit(form, path, payload, done) {
    if (busy) return;
    const msg = form.querySelector(".oa-msg"); msg.textContent = ""; msg.className = "oa-msg";
    busy = true; form.querySelector("[type=submit]").disabled = true;
    try { const r = await call(path, payload); data = r.overview || r; done(r); }
    catch (e) { msg.textContent = e.message; msg.className = "oa-msg oa-alert"; }
    finally { busy = false; const b = form.querySelector("[type=submit]"); if (b) b.disabled = false; }
  }
  function secretBox(title, text, value, note) {
    const box = h("div", "oa-secret", "", {role: "alert"});
    const row = h("div", "oa-secret-row"); row.append(h("code", "", value), copyBtn(value));
    box.append(h("strong", "", tr(title)), h("p", "", tr(text)), row, h("p", "oa-hint", tr(note)));
    return box;
  }
  function confirmButton(label, cls, ask, run) {
    const b = h("button", "oa-btn sm " + cls, tr(label), {type: "button"});
    let armed = false, timer;
    b.addEventListener("click", async () => {
      if (!armed) { armed = true; b.textContent = tr(ask); b.classList.add("armed"); timer = setTimeout(() => { armed = false; b.textContent = tr(label); b.classList.remove("armed"); }, 4000); return; }
      clearTimeout(timer); b.disabled = true;
      try { await run(); } catch (e) { toast?.(e.message); b.disabled = false; }
    });
    return b;
  }

  // ------------------------------------------------------------------ anahtarlar
  function keysTab(body) {
    const list = h("div", "oa-list");
    if (!data.keys.length) list.append(h("p", "oa-empty", tr("Henüz API anahtarı yok. Bağlayacağınız her yazılım için ayrı, yalnız gereken izinlere sahip bir anahtar oluşturun.")));
    for (const k of data.keys) {
      const c = h("article", "oa-card" + (k.state !== "active" ? " off" : ""));
      const top = h("div", "oa-card-top");
      const t = h("div", "oa-card-title"); t.append(h("strong", "", k.name), h("code", "oa-mono", k.hint));
      const st = {active: ["Etkin", "ok"], expired: ["Süresi doldu", "warn"], revoked: ["İptal edildi", "bad"]}[k.state];
      top.append(t, chip(tr(st[0]), st[1]));
      const sc = h("div", "oa-chips");
      for (const s of k.scopes) sc.append(chip(scopeLabel(s), data.sensitive.includes(s) ? "sens" : ""));
      const meta = h("dl", "oa-meta");
      const add = (l, v) => { meta.append(h("dt", "", tr(l)), h("dd", "", v)); };
      add("Şube", branchName(k.branch));
      add("IP kısıtı", k.ips.length ? k.ips.join(", ") : tr("Yok (her yerden)"));
      add("Oluşturan", `${k.createdBy || "—"} · ${when(k.createdAt)}`);
      add("Geçerlilik", k.expiresAt ? when(k.expiresAt) : tr("Süresiz"));
      add("Son kullanım", k.lastUsedAt ? `${when(k.lastUsedAt)} · ${k.lastIp}` : tr("Hiç kullanılmadı"));
      if (k.state === "revoked" && k.revokedReason) add("İptal nedeni", tr(REASON[k.revokedReason] || k.revokedReason));
      c.append(top, sc, meta);
      if (k.state === "active") {
        const acts = h("div", "oa-actions");
        acts.append(confirmButton("İptal et", "danger", "Emin misiniz? Tekrar dokunun", async () => { data = await call("/api/open-api/revoke", {id: k.id}); toast?.(tr("Anahtar iptal edildi.")); render(); }));
        c.append(acts);
      }
      list.append(c);
    }
    body.append(keyForm(), list);
  }

  function keyForm() {
    const wrap = h("details", "oa-create");
    wrap.open = data.eligible && !data.keys.some(k => k.state === "active");
    wrap.append(h("summary", "", tr("Yeni API anahtarı oluştur")));
    if (!data.eligible) { wrap.append(h("p", "oa-hint", tr(data.reason))); return wrap; }
    const form = h("form", "oa-form", "", {noValidate: false});
    const name = h("label", "oa-field"); name.append(h("span", "", tr("Anahtar adı")), h("input", "", "", {name: "name", maxLength: 80, required: true, placeholder: tr("ör. Muhasebe yazılımı")}));
    form.append(name);
    const fs = h("fieldset", "oa-scopes"); fs.append(h("legend", "", tr("İzinler (yalnız gerekenleri seçin)")));
    for (const [s, l] of Object.entries(data.scopes)) {
      const lb = h("label", "oa-check" + (data.sensitive.includes(s) ? " sens" : ""));
      lb.append(h("input", "", "", {type: "checkbox", name: "scope", value: s}), h("span", "", tr(l)), h("code", "oa-mono", s));
      if (data.sensitive.includes(s)) lb.append(h("em", "", tr("Hassas")));
      fs.append(lb);
    }
    const sensOk = h("label", "oa-check warn"); sensOk.hidden = true;
    sensOk.append(h("input", "", "", {type: "checkbox", name: "sensitiveOk"}), h("span", "", tr("Hassas kişisel veri (iletişim bilgisi / muayene) paylaşacağımı, alıcı yazılımın KVKK'ya uygun veri işleme sözleşmesi olduğunu ve yalnız gerekli amaçla kullanılacağını onaylıyorum.")));
    fs.addEventListener("change", () => { sensOk.hidden = ![...fs.querySelectorAll("input:checked")].some(i => data.sensitive.includes(i.value)); });
    form.append(fs, sensOk);
    const row = h("div", "oa-row");
    branchField(row, "Şube kısıtı");
    const days = h("label", "oa-field"); const ds = h("select", "", "", {name: "days"});
    for (const [v, l] of DAYS) ds.append(h("option", "", tr(l), {value: String(v), selected: v === 365}));
    days.append(h("span", "", tr("Geçerlilik süresi")), ds); row.append(days);
    form.append(row);
    const ips = h("label", "oa-field"); ips.append(h("span", "", tr("İzin verilen IP adresleri (isteğe bağlı)")), h("textarea", "", "", {name: "ips", rows: 2, placeholder: "203.0.113.10, 198.51.100.0/24"}));
    form.append(ips, h("p", "oa-hint", tr("Boş bırakılırsa her IP'den kullanılabilir. Sabit IP'li sunucularda listeyi doldurmanız önerilir (en fazla 20, IPv4/IPv6 ve aralık).")));
    const terms = h("details", "oa-terms");
    terms.append(h("summary", "", tr("API kullanım ve veri sorumluluğu koşulları")));
    const ul = h("ul");
    for (const t of ["API yalnız okuma içindir; kayıt ekleme, değiştirme veya silme yapılamaz.",
      "Anahtar bir şifre gibidir: yalnız güvenli sunucuda saklayın, tarayıcıya, mobil uygulamaya veya herkese açık koda koymayın.",
      "Paylaşılan veriler için veri sorumlusu kliniğinizdir; alıcı yazılımla KVKK'ya uygun sözleşme yapmak sizin sorumluluğunuzdadır.",
      "Kimlik numarası, klinik notları, serbest metinler ve fotoğraflar API ile hiçbir zaman verilmez.",
      "İstek sınırı dakikada 60, günde 10.000'dir; tüm istekler 90 gün kayıt altında tutulur.",
      "Anahtarı oluşturan yönetici ekipten çıkarsa veya abonelik sona ererse anahtar kendiliğinden kapanır.",
      "Kötüye kullanım şüphesinde VetZimo erişimi askıya alabilir."]) ul.append(h("li", "", tr(t)));
    terms.append(ul);
    const tc = h("label", "oa-check"); tc.append(h("input", "", "", {type: "checkbox", name: "terms", required: true}), h("span", "", tr("Koşulları okudum ve kabul ediyorum.")));
    form.append(terms, tc);
    authFields(form);
    form.append(h("p", "oa-msg", "", {"aria-live": "polite"}), h("button", "oa-btn primary", tr("Anahtarı oluştur"), {type: "submit"}));
    const out = h("div");
    form.addEventListener("submit", ev => {
      ev.preventDefault();
      const f = form.elements;
      submit(form, "/api/open-api/key", {name: f.name.value, scopes: [...form.querySelectorAll("input[name=scope]:checked")].map(i => i.value),
        sensitiveOk: f.sensitiveOk.checked, branch: f.branch?.value || "", days: Number(f.days.value), ips: f.ips.value, terms: f.terms.checked,
        password: f.password.value, code: f.code?.value || ""}, r => {
        render();
        const target = root.querySelector(".oa-body");
        target.prepend(secretBox("Anahtarınız hazır", "Bu anahtar yalnız şimdi gösterilir. Kopyalayıp güvenli bir yerde saklayın; kaybederseniz iptal edip yenisini oluşturun.", r.token,
          "İsteklerde başlık olarak gönderin: Authorization: Bearer <anahtar>"));
        toast?.(tr("API anahtarı oluşturuldu."));
      });
    });
    wrap.append(form, out);
    return wrap;
  }

  // ------------------------------------------------------------------ webhook'lar
  function hooksTab(body) {
    body.append(h("p", "oa-lead", tr("Seçtiğiniz kayıtlar eklendiğinde, değiştiğinde veya silindiğinde adresinize imzalı bir bildirim gönderilir. Bildirim kişisel veri taşımaz; yalnız olay türü ve kayıt kimliğini içerir, ayrıntı API ile okunur.")));
    const form = hookForm();
    const list = h("div", "oa-list");
    if (!data.hooks.length) list.append(h("p", "oa-empty", tr("Henüz webhook yok.")));
    for (const w of data.hooks) {
      const c = h("article", "oa-card" + (w.active ? "" : " off"));
      const top = h("div", "oa-card-top");
      const t = h("div", "oa-card-title"); t.append(h("strong", "oa-url", w.url));
      top.append(t, chip(tr(w.active ? "Etkin" : "Durduruldu"), w.active ? "ok" : "warn"));
      const ev = h("div", "oa-chips"); for (const e of w.events) ev.append(chip(tr(EVENT_LABEL[e] || e)));
      const meta = h("dl", "oa-meta");
      const add = (l, v) => { meta.append(h("dt", "", tr(l)), h("dd", "", v)); };
      add("Şube", branchName(w.branch));
      add("Son teslim", w.lastAt ? `${when(w.lastAt)} · HTTP ${w.lastStatus || "—"}` : tr("Henüz yok"));
      add("Son 7 gün", `${tr("Gönderildi")}: ${w.week.sent || 0} · ${tr("Bekliyor")}: ${w.week.pending || 0} · ${tr("Başarısız")}: ${w.week.failed || 0}`);
      if (w.failures) add("Art arda hata", String(w.failures));
      if (!w.active && w.disabledReason) add("Durum", tr(w.disabledReason));
      const acts = h("div", "oa-actions");
      const act = (a, label, cls = "ghost") => h("button", "oa-btn sm " + cls, tr(label), {type: "button", on: {click: async e => {
        e.currentTarget.disabled = true;
        try { data = await call("/api/open-api/hook-" + a, {id: w.id}); toast?.(tr(a === "test" ? "Test bildirimi kuyruğa alındı; bir dakika içinde gönderilir." : "Webhook güncellendi.")); render(); }
        catch (er) { toast?.(er.message); e.currentTarget.disabled = false; }
      }}});
      acts.append(act("test", "Test gönder"), w.active ? act("pause", "Durdur") : act("resume", "Sürdür"),
        confirmButton("Sil", "danger", "Emin misiniz? Tekrar dokunun", async () => { data = await call("/api/open-api/hook-delete", {id: w.id}); toast?.(tr("Webhook silindi.")); render(); }));
      c.append(top, ev, meta, acts);
      list.append(c);
    }
    body.append(form, list);
  }

  function hookForm() {
    const wrap = h("details", "oa-create");
    wrap.open = data.eligible && !data.hooks.length;
    wrap.append(h("summary", "", tr("Yeni webhook ekle")));
    if (!data.eligible) { wrap.append(h("p", "oa-hint", tr(data.reason))); return wrap; }
    const form = h("form", "oa-form");
    const url = h("label", "oa-field"); url.append(h("span", "", tr("Bildirim adresi (https)")), h("input", "", "", {name: "url", type: "url", required: true, maxLength: 500, placeholder: "https://ornek.com/vetzimo-webhook", inputMode: "url"}));
    form.append(url, h("p", "oa-hint", tr("Yalnız https ve herkese açık alan adları kabul edilir; iç ağ, IP adresi ve yönlendirmeler engellenir.")));
    const fs = h("fieldset", "oa-scopes grid"); fs.append(h("legend", "", tr("Olaylar")));
    for (const e of data.events) { const lb = h("label", "oa-check"); lb.append(h("input", "", "", {type: "checkbox", name: "event", value: e}), h("span", "", tr(EVENT_LABEL[e] || e))); fs.append(lb); }
    form.append(fs);
    const row = h("div", "oa-row"); branchField(row, "Yalnız bu şube"); if (row.children.length) form.append(row);
    authFields(form);
    form.append(h("p", "oa-msg", "", {"aria-live": "polite"}), h("button", "oa-btn primary", tr("Webhook ekle"), {type: "submit"}));
    form.addEventListener("submit", ev => {
      ev.preventDefault();
      const f = form.elements;
      submit(form, "/api/open-api/hook", {url: f.url.value.trim(), events: [...form.querySelectorAll("input[name=event]:checked")].map(i => i.value), branch: f.branch?.value || "",
        password: f.password.value, code: f.code?.value || ""}, r => {
        render();
        root.querySelector(".oa-body").prepend(secretBox("İmza anahtarı", "Bu imza anahtarı yalnız şimdi gösterilir. Sunucunuzda X-VetZimo-Signature başlığını doğrulamak için saklayın.", r.secret,
          "Belgeler sekmesinde imza doğrulama örneği bulunur."));
        toast?.(tr("Webhook eklendi."));
      });
    });
    wrap.append(form);
    return wrap;
  }

  // ------------------------------------------------------------------ kullanım
  function usageTab(body) {
    const days = [];
    const map = Object.fromEntries(data.usage.map(d => [d.day, d]));
    const now = new Date();
    for (let i = 13; i >= 0; i--) {
      const d = new Date(now.getTime() - i * 86400000 + 3 * 3600000);
      const k = d.toISOString().slice(0, 10);
      days.push({k, d, r: map[k]?.requests || 0, e: map[k]?.errors || 0});
    }
    const max = Math.max(1, ...days.map(d => d.r));
    const card = h("section", "oa-panel");
    const head = h("div", "oa-panel-head");
    const total = days.reduce((a, d) => a + d.r, 0), err = days.reduce((a, d) => a + d.e, 0);
    head.append(h("h2", "", tr("Son 14 gün")), h("span", "oa-muted", `${total} ${tr("istek")} · ${err} ${tr("hatalı")}`));
    const legend = h("div", "oa-legend"); legend.append(h("span", "ok", tr("Başarılı")), h("span", "bad", tr("Hatalı")));
    const chart = h("div", "oa-chart", "", {role: "img", "aria-label": tr("Günlük istek grafiği")});
    for (const d of days) {
      const col = h("div", "oa-col", "", {title: `${day.format(d.d)} · ${d.r} ${tr("istek")} · ${d.e} ${tr("hatalı")}`, tabIndex: 0});
      const bar = h("div", "oa-bar");
      bar.style.height = `${Math.max(d.r ? 4 : 0, Math.round(d.r / max * 100))}%`;
      const bad = h("div", "oa-bar-bad"); bad.style.height = d.r ? `${Math.round(d.e / d.r * 100)}%` : "0";
      bar.append(bad);
      col.append(h("span", "oa-col-n", d.r ? String(d.r) : ""), bar, h("span", "oa-col-l", day.format(d.d)));
      chart.append(col);
    }
    card.append(head, legend, chart);
    const log = h("section", "oa-panel");
    log.append(h("div", "oa-panel-head", "", {}));
    log.firstChild.append(h("h2", "", tr("Son istekler")), h("span", "oa-muted", tr("90 gün saklanır")));
    if (!data.log.length) log.append(h("p", "oa-empty", tr("Henüz istek yok.")));
    else {
      const wrap = h("div", "oa-table-wrap"); const tb = h("table", "oa-table");
      const tr0 = h("tr"); for (const l of ["Zaman", "Anahtar", "İstek", "Sonuç", "Kayıt", "Süre", "IP"]) tr0.append(h("th", "", tr(l), {scope: "col"}));
      const thead = h("thead"); thead.append(tr0); const tbody = h("tbody");
      for (const r of data.log) {
        const row = h("tr");
        const code = h("span", "oa-code-pill " + (r.status < 300 ? "ok" : r.status === 429 ? "warn" : "bad"), String(r.status));
        const req = h("td"); req.append(h("code", "oa-mono", `${r.method} ${r.path}`));
        const res = h("td"); res.append(code);
        row.append(h("td", "", when(r.at)), h("td", "", r.key || "—"), req, res, h("td", "", String(r.rows)), h("td", "", `${r.ms} ms`), h("td", "oa-mono", r.ip));
        tbody.append(row);
      }
      tb.append(thead, tbody); wrap.append(tb); log.append(wrap);
    }
    body.append(card, log);
  }

  // ------------------------------------------------------------------ belgeler
  function docsTab(body) {
    const code = (txt) => { const b = h("div", "oa-code"); const pre = h("pre"); pre.append(h("code", "", txt)); b.append(copyBtn(txt), pre); return b; };
    const sec = (title, ...nodes) => { const s = h("section", "oa-panel oa-doc"); s.append(h("h2", "", tr(title)), ...nodes); return s; };
    const p = t => h("p", "", tr(t));
    const resTable = h("div", "oa-table-wrap"); const t = h("table", "oa-table");
    const th = h("tr"); for (const l of ["Uç nokta", "İzin", "Açıklama"]) th.append(h("th", "", tr(l), {scope: "col"}));
    const thead = h("thead"); thead.append(th); const tb = h("tbody");
    const rows = [["GET /api/v1", "—", "Anahtarın izinleri ve sınırlar"], ["GET /api/v1/clinic", "clinic:read", "Klinik adı ve şubeler"]];
    for (const r of data.events) rows.push([`GET /api/v1/${r}`, `${r}:read`, "Sayfalı liste (limit, cursor, branch)"], [`GET /api/v1/${r}/{id}`, `${r}:read`, "Tek kayıt"]);
    for (const [a, b, c] of rows) { const r = h("tr"); const c1 = h("td"); c1.append(h("code", "oa-mono", a)); r.append(c1, h("td", "oa-mono", b), h("td", "", tr(c))); tb.append(r); }
    t.append(thead, tb); resTable.append(t);
    body.append(
      sec("Hızlı başlangıç", p("Tüm istekler HTTPS ile ve anahtar başlıkta gönderilerek yapılır. Yanıtlar JSON'dur; tarih alanları YYYY-AA-GG biçimindedir."),
        code(`curl -s ${base}/patients?limit=50 \\\n  -H "Authorization: Bearer vz_live_xxxxxxxxxxxx_…"`)),
      sec("Uç noktalar", resTable),
      sec("Sayfalama", p("Listeler en fazla 100 kayıt döner. Yanıttaki next değeri boş değilse bir sonraki sayfa için cursor olarak gönderin."),
        code(`{ "data": [ … ], "next": "bzEyMzQ" }\n\ncurl -s "${base}/patients?limit=100&cursor=bzEyMzQ" -H "Authorization: Bearer …"`)),
      sec("Sınırlar ve hatalar", p("Dakikada 60, günde 10.000 istek. Kalan hak X-RateLimit-Remaining başlığında yazar; aşıldığında 429 ve Retry-After döner."),
        code(`401  Anahtar yok, geçersiz, süresi dolmuş veya iptal edilmiş\n403  İzin (kapsam) yok, IP izinli değil veya abonelik kapalı\n404  Kayıt veya uç nokta bulunamadı\n405  Yalnız GET desteklenir\n429  İstek sınırı aşıldı`)),
      sec("Webhook imzasını doğrulama", p("Her bildirimde X-VetZimo-Signature: t=<zaman>,v1=<imza> başlığı bulunur. İmza, \"t.gövde\" metninin imza anahtarınızla HMAC-SHA256 değeridir. 5 dakikadan eski bildirimleri reddedin ve X-VetZimo-Delivery kimliğiyle tekrarları ayıklayın."),
        code(`// Node.js\nconst crypto = require("crypto");\nfunction verify(rawBody, header, secret) {\n  const m = /t=(\\d+),v1=([a-f0-9]{64})/.exec(header || "");\n  if (!m || Math.abs(Date.now() / 1000 - Number(m[1])) > 300) return false;\n  const sig = crypto.createHmac("sha256", secret).update(m[1] + "." + rawBody).digest("hex");\n  return crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(m[2]));\n}`),
        code(`<?php // PHP\nfunction vz_verify(string $raw, string $header, string $secret): bool {\n  if (!preg_match('/t=(\\d+),v1=([a-f0-9]{64})/', $header, $m) || abs(time() - (int)$m[1]) > 300) return false;\n  return hash_equals(hash_hmac('sha256', $m[1].'.'.$raw, $secret), $m[2]);\n}`),
        p("Örnek bildirim gövdesi:"),
        code(`{\n  "id": "9f2c…",\n  "type": "patients.changed",\n  "created": 1765700000,\n  "revision": 4821,\n  "data": { "id": "p-1042", "branch": "merkez", "url": "/api/v1/patients/p-1042" }\n}`),
        p("Olay türleri: <kaynak>.changed, <kaynak>.deleted ve toplu içe aktarımlarda <kaynak>.bulk_changed. Başarısız teslimler artan aralıklarla 8 kez yeniden denenir; art arda 50 hatada webhook durdurulur.")),
      sec("Güvenlik önerileri", (() => { const ul = h("ul"); for (const x of ["Her entegrasyon için ayrı anahtar ve yalnız gereken izinleri kullanın.", "Sabit IP'li sunucularda IP kısıtı tanımlayın.", "Anahtarları düzenli aralıklarla yenileyin; kullanılmayanları iptal edin.", "Anahtarı tarayıcıda, mobil uygulamada veya herkese açık depoda kullanmayın."]) ul.append(h("li", "", tr(x))); return ul; })()));
  }

  load();
}
