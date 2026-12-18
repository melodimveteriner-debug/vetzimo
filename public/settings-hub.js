// Ayarlar merkezi: dağınık ayar sayfaları tek yerde, kategorilere ayrılmış sekmelerde. Her kart yalnız kullanıcının
// yetkili olduğu sayfayı gösterir; alt sayfalarda üstte "Ayarlar › kategori" şeridi ve kardeş sekmeler çıkar.
// Uygulama bildirim tercihleri (kategori sessize alma, ses, sessiz saatler), cihazlar ve hesap silme burada çalışır.
const STYLE = "/settings-hub.css?v=5";
export const GROUPS = [
  ["klinik", "Klinik", [
    ["settings", "Genel ayarlar", "Klinik adı, logo, iletişim, çalışma saatleri ve varsayılanlar"],
    ["branches", "Şubeler", "Şube bilgileri ve şubeler arası paylaşım"],
    ["services", "Hizmetler", "Hizmet listesi ve fiyatlar"],
    ["cikti-sablonlari", "Çıktı şablonları", "Reçete, fatura, onam ve rapor çıktıları"],
    ["google-yorum", "Google yorum bağlantısı", "Evde hizmet sonrası hasta sahibine gidecek değerlendirme bağlantısı"],
    ["yasal-metinler", "Yasal metinler ve şirket bilgileri", "KVKK aydınlatma, açık rıza, gizlilik, çerez, kullanım koşulları · şirket bilgileri ve logo"],
    ["hasta-sahibi-odemeleri", "Hasta sahibi ödemeleri", "Borcu olan hasta sahipleri kartla (TEB Sanal POS veya PayTR) ya da havale ile öder; havale onayları"],
  ]],
  ["ekip", "Ekip ve yetkiler", [
    ["merkezi-hesaplar", "Personel hesapları ve yetkiler", "Kim neyi görür ve yapar · görev şablonları (Danışma, Klinik personeli, Kasa personeli) · hasta sahibi erişimi"],
    ["users", "Personel adları (takvim listesi)", "Takvim ve hekim seçimlerinde görünen adlar · giriş hesabı açmaz, yetki vermez"],
    ["bayi-admin", "Bayi yönetimi", "Bayi bilgileri ve şubeler"],
    ["personel-plani", "Vardiya ve izinler", "Çalışma planı, izin ve nöbet"],
    ["iki-adimli-dogrulama", "İki adımlı doğrulama", "Ekip hesapları için ek güvenlik"],
  ]],
  ["mesajlar", "SMS, WhatsApp ve mesajlar", [
    ["telefon-baglantisi", "1 · Gönderim hattı ve saatleri", "SMS ve WhatsApp kliniğin telefonundan gider: telefonu bağlama, gönderim saatleri, mesaj arası bekleme, günlük sınır, Instagram/Facebook/Telegram aktarımı"],
    ["hatirlaticilar", "2 · Otomatik SMS ve WhatsApp", "Aşı, randevu, kontrol, doğum günü ve borç mesajları: açık/kapalı, kaç saat önce, hangi kanal, metin"],
    ["templates", "3 · Mesaj şablonları", "Elle ve toplu gönderilen hazır SMS ve WhatsApp metinleri"],
    ["gelen-kutusu", "4 · Sohbet kanalları", "WhatsApp, Instagram, Facebook, Telegram, SMS ve e-posta mesajlarını tek yerde yanıtlama"],
    ["bayi-hesabim", "Aylık gönderim hakkı", "Paketinize göre bu ay gönderilen SMS ve WhatsApp sayısı"],
  ]],
  ["iletisim", "Bildirimler", [
    ["bildirimler", "Uygulama bildirimleri", "Telefon, tablet ve bilgisayar bildirimleri, sesler, sessiz saatler"],
    ["bildirim-merkezi", "Hasta sahibine e-posta bildirimleri", "Hasta sahibine giden e-posta bildirimleri"],
    ["bildirim-epostasi", "E-posta ayarları", "Hangi e-postalar gelsin: anında, günlük özet, kapalı"],
  ]],
  ["entegrasyon", "Entegrasyonlar", [
    ["cihaz-entegrasyonu", "Cihaz entegrasyonu", "Hemogram, biyokimya, kan gazı, idrar, röntgen, ultrason, MR ve tomografi"],
    ["e-belgeler", "e-Fatura / e-Arşiv / e-SMM", "Ajanla API'siz e-belge"],
    ["bakanlik-koprusu", "Bakanlık köprüsü", "e-Reçete ve aşı kayıtları"],
    ["ajanlar", "Ajanlar ve indirmeler", "Klinik ajanı ve telefon ajanı kurulum dosyaları"],
    ["okc", "Yazar kasa (ÖKC)", "Ödeme kaydedici cihazlar"],
    ["web-sitem", "Web sitesi", "Klinik web sitesi ve online randevu"],
    ["api-erisimi", "API ve webhook", "Muhasebe, CRM ve raporlama yazılımlarına salt okuma erişim ve anlık bildirim"],
    ["evde-hizmet", "Evde hizmet", "Bölgeler, fiyatlar ve rota"],
  ]],
  ["gorunum", "Görünüm ve ses", [
    ["tema", "Tema", "Prizma · Işıltı veya Nebula · Neon Gece"],
    ["bas-konus", "Bas Konuş", "Sesli komut ve dikte ayarları"],
  ]],
  ["hesap", "Hesap ve abonelik", [
    ["hesabim", "Hesabım", "Ad, telefon, şifre değiştirme, iki adımlı doğrulama"],
    ["abonelik", "Abonelik", "Paket ve bitiş tarihi"],
    ["kredi-magazasi", "Abonelik mağazası", "Paket yükseltme ve online ödeme"],
    ["cihazlarim", "Cihazlarım ve hesabımı sil", "Bildirim alan cihazlar, hesap silme talebi"],
    ["kurum-sec", "Kurum değiştir", "Birden fazla klinikte çalışanlar için"],
  ]],
  ["veri", "Veri", [
    ["import", "Yedekleme ve içe aktarma", "Excel/CSV, diğer yazılımlardan aktarma, yedek"],
    ["activity", "İşlem geçmişi", "Kim, ne zaman, ne yaptı"],
    ["son-degisiklikler", "Son değişiklikler", "VetZimo sürüm notları"],
  ]],
];
const INLINE = new Set(["hesabim", "bildirimler", "cihazlarim", "tema", "bas-konus", "google-yorum", "ajanlar", "hasta-sahibi-odemeleri"]);
const ROUTE_GROUP = Object.fromEntries(GROUPS.flatMap(([g, , items]) => items.map(([r]) => [r, g])));
const h = (tag, cls, text, props = {}) => { const n = Object.assign(document.createElement(tag), props); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
const css = () => { if (!document.querySelector(`link[href="${STYLE}"]`)) document.head.append(Object.assign(document.createElement("link"), {rel: "stylesheet", href: STYLE})); };

/** ctx: {allowed(route), tr, api(path, init), scope, openTheme(), openVoice(), inline: {google-yorum: fn(root)}} */
export function mountSettingsHub(root, ctx) {
  css();
  const tr = ctx.tr || (s => s);
  const visible = GROUPS.map(([k, l, items]) => [k, l, items.filter(([r]) => INLINE.has(r) ? (ctx.inlineAllowed?.(r) ?? true) : ctx.allowed(r))]).filter(([, , items]) => items.length);
  let tab = (new URLSearchParams(location.hash.split("?")[1] || "").get("sekme")) || sessionStorage.getItem("vz-settings-tab") || visible[0]?.[0];
  if (!visible.some(([k]) => k === tab)) tab = visible[0]?.[0];
  const wrap = h("section", "sh-root");
  const head = h("header", "sh-head");
  head.append(h("h2", "", tr("Ayarlar")), h("p", "", tr("Kliniğinizin tüm ayarları tek yerde. Yalnız yetkili olduğunuz bölümler görünür.")));
  const search = h("input", "sh-search", null, {type: "search", placeholder: tr("Ayar ara…"), autocomplete: "off"});
  search.setAttribute("aria-label", tr("Ayar ara"));
  head.append(search);
  const nav = h("div", "sh-tabs"); nav.setAttribute("role", "tablist");
  const body = h("div", "sh-body");
  wrap.append(head, nav, body);
  root.replaceChildren(wrap);
  const card = ([route, title, desc]) => {
    const a = h("a", "sh-card", null, {href: INLINE.has(route) ? "#ayarlar?sekme=" + ROUTE_GROUP[route] + "&bolum=" + route : "#" + route});
    a.append(h("strong", "", tr(title)), h("span", "", tr(desc)));
    if (INLINE.has(route)) a.addEventListener("click", e => { e.preventDefault(); openInline(route, title); });
    else a.addEventListener("click", () => { try { sessionStorage.setItem("vz-sh", "1"); } catch {} });
    return a;
  };
  function openInline(route, title) {
    if (route === "tema") return ctx.openTheme?.();
    if (route === "bas-konus") return ctx.openVoice?.();
    const panel = h("div", "sh-inline");
    const back = h("button", "sh-back", null, {type: "button"}); back.append(h("span", "", "← "), h("span", "", tr("Ayarlar")));
    back.addEventListener("click", draw);
    panel.append(back, h("h3", "", tr(title)));
    const area = h("div", "sh-inline-body");
    panel.append(area);
    body.replaceChildren(panel);
    if (route === "bildirimler") notificationPrefs(area, ctx);
    else if (route === "hesabim") accountPanel(area, ctx);
    else if (route === "cihazlarim") devicesAndAccount(area, ctx);
    else if (route === "ajanlar") import("./agent-access.js?v=1").then(m => m.mountAgentDownloads(area, {tr}));
    else if (route === "hasta-sahibi-odemeleri") import("./owner-pay.js?v=3").then(m => m.mountOwnerPayAdmin(area, {api: ctx.api, scope: ctx.scope, tr}));
    else ctx.inline?.[route]?.(area);
  }
  function draw() {
    const q = search.value.trim().toLocaleLowerCase("tr");
    nav.hidden = !!q;
    nav.replaceChildren(...visible.map(([k, l]) => {
      const b = h("button", "sh-tab", tr(l), {type: "button"}); b.setAttribute("role", "tab"); b.setAttribute("aria-selected", String(k === tab));
      b.addEventListener("click", () => { tab = k; try { sessionStorage.setItem("vz-settings-tab", k); } catch {} draw(); });
      return b;
    }));
    const items = q ? visible.flatMap(([, , it]) => it).filter(([, t, d]) => (tr(t) + " " + tr(d)).toLocaleLowerCase("tr").includes(q)) : (visible.find(([k]) => k === tab)?.[2] || []);
    const grid = h("div", "sh-grid");
    items.forEach(i => grid.append(card(i)));
    body.replaceChildren(items.length ? grid : h("p", "sh-empty", tr("Eşleşen ayar bulunamadı.")));
  }
  search.addEventListener("input", draw);
  draw();
  const want = new URLSearchParams(location.hash.split("?")[1] || "").get("bolum");
  if (want && INLINE.has(want)) { const it = GROUPS.flatMap(([, , x]) => x).find(([r]) => r === want); if (it) openInline(want, it[1]); }
}

/** Ayar alt sayfalarında üst şerit: Ayarlar › kategori ve kardeş sekmeler. */
export function settingsCrumb(route, main, ctx) {
  const g = ROUTE_GROUP[route];
  main.querySelector(":scope > .sh-crumb")?.remove();
  if (!g || !main) return;
  css();
  const tr = ctx.tr || (s => s);
  const [, label, items] = GROUPS.find(([k]) => k === g);
  const bar = h("nav", "sh-crumb"); bar.setAttribute("aria-label", tr("Ayarlar"));
  const top = h("div", "sh-crumb-top");
  const home = h("a", "", null, {href: "#ayarlar?sekme=" + g}); home.append(h("span", "", "← "), h("span", "", tr("Ayarlar")));
  top.append(home, h("span", "", "›"), h("strong", "", tr(label)));
  const tabs = h("div", "sh-crumb-tabs");
  items.filter(([r]) => INLINE.has(r) ? false : ctx.allowed(r)).forEach(([r, t]) => {
    const a = h("a", r === route ? "on" : "", tr(t), {href: "#" + r}); if (r === route) a.setAttribute("aria-current", "page");
    a.addEventListener("click", () => { try { sessionStorage.setItem("vz-sh", "1"); } catch {} });
    tabs.append(a);
  });
  bar.append(top, tabs);
  const nav = main.querySelector(":scope > .module-nav");
  nav ? nav.after(bar) : main.prepend(bar);
}

async function json(ctx, path, body) {
  const r = await ctx.api(path, body ? {method: "POST", headers: {"Content-Type": "application/json", "X-VeTNet-Scope": ctx.scope}, body: JSON.stringify(body)} : {});
  const d = await r.json().catch(() => ({}));
  if (!r.ok) throw Error(d.error || "İşlem tamamlanamadı.");
  return d;
}

const SOUND = {default: "Sistem sesi", vz_chime: "VetZimo · çan", vz_soft: "VetZimo · yumuşak", vz_alert: "VetZimo · dikkat",
  vz_bird: "Kuş cıvıltısı", vz_cat: "Kedi miyavı", vz_dog: "Köpek havlaması", vz_drop: "Su damlası", vz_marimba: "Marimba",
  vz_crystal: "Kristal çan", vz_paw: "Pati dokunuşu", vz_tune: "Neşeli melodi", silent: "Sessiz"};
const SOUND_GROUPS = [["Genel", ["default", "vz_chime", "vz_soft", "vz_alert"]], ["Hayvan sesleri", ["vz_bird", "vz_cat", "vz_dog"]],
  ["Kısa melodiler", ["vz_drop", "vz_marimba", "vz_crystal", "vz_paw", "vz_tune"]], ["Diğer", ["silent"]]];

export async function notificationPrefs(root, ctx) {
  const tr = ctx.tr || (s => s);
  let s;
  try { s = await json(ctx, "/api/app/config"); } catch (e) { root.replaceChildren(h("p", "sh-error", e.message)); return; }
  const native = window.VetZimoNative;
  const form = h("form", "sh-form");
  const status = h("p", "sh-status", "", {hidden: true});
  const permission = h("div", "sh-perm");
  const permText = () => native?.permissionState?.() || (typeof Notification !== "undefined" ? Notification.permission : "unsupported");
  const drawPerm = () => {
    const st = permText();
    permission.replaceChildren(h("strong", "", tr("Bu cihaz")), h("span", "", st === "granted" ? tr("Bildirimler açık") : st === "denied" ? tr("Bildirimler cihaz ayarlarından kapatılmış") : st === "unsupported" ? tr("Bu tarayıcı bildirim desteklemiyor") : tr("Bildirim izni henüz verilmedi")));
    if (st !== "granted" && st !== "unsupported") {
      const b = h("button", "sh-btn primary", st === "denied" ? tr("Cihaz ayarlarını aç") : tr("Bildirimleri aç"), {type: "button"});
      b.addEventListener("click", async () => {
        try { await (native?.enablePush?.() ?? window.vzEnablePush?.()); } catch (e) { status.hidden = false; status.textContent = e.message; }
        drawPerm();
      });
      permission.append(b);
    }
  };
  drawPerm();
  const cats = h("fieldset", "sh-cats"); cats.append(h("legend", "", tr("Hangi bildirimler gelsin?")));
  s.categories.forEach(c => {
    const l = h("label", "sh-switch"); const i = h("input", "", null, {type: "checkbox", name: "cat", value: c.key, checked: c.critical || !s.muted.includes(c.key), disabled: c.critical});
    l.append(i, h("span", "", tr(c.label)), c.critical ? h("small", "", tr("Kapatılamaz")) : ""); cats.append(l);
  });
  const sound = h("select", "", null, {name: "sound"});
  const placed = new Set();
  for (const [label, keys] of SOUND_GROUPS) {
    const own = keys.filter(k => s.sounds.includes(k)); if (!own.length) continue;
    const g = document.createElement("optgroup"); g.label = tr(label);
    own.forEach(k => { placed.add(k); g.append(new Option(tr(SOUND[k] || k), k, false, k === s.sound)); });
    sound.append(g);
  }
  s.sounds.filter(k => !placed.has(k)).forEach(k => sound.append(new Option(tr(SOUND[k] || k), k, false, k === s.sound)));
  let player = null;
  const preview = () => {
    try { player?.pause(); } catch {}
    if (sound.value === "silent") return;
    player = new Audio("/sounds/" + (sound.value === "default" ? "vz_chime" : sound.value) + ".wav"); player.play().catch(() => {});
  };
  const try1 = h("button", "sh-btn", tr("Dinle"), {type: "button"});
  try1.addEventListener("click", preview);
  sound.addEventListener("change", preview);
  const soundRow = h("div", "sh-row"); soundRow.append(h("label", "sh-field", null), try1); soundRow.firstChild.append(h("span", "", tr("Bildirim sesi")), sound);
  const soundNote = h("small", "sh-hint", tr("Telefonda uygulama kapalıyken yeni sesler (hayvan sesleri ve kısa melodiler) 1.2.0 ve üzeri uygulama sürümünde çalar; eski sürümde sistem sesi kullanılır. Uygulama açıkken ve bilgisayarda seçtiğiniz ses hemen çalar."));
  const quietOn = h("input", "", null, {type: "checkbox", checked: !!s.quiet?.on});
  const from = h("input", "", null, {type: "time", value: s.quiet?.from || "22:00"}), to = h("input", "", null, {type: "time", value: s.quiet?.to || "08:00"});
  const quiet = h("div", "sh-row"); const ql = h("label", "sh-switch"); ql.append(quietOn, h("span", "", tr("Sessiz saatler (kritik bildirimler yine gelir)")));
  quiet.append(ql, from, h("span", "", "–"), to);
  // Uygulama izinleri (kurulumda seçilenler): her izin açık/kapalı görünür, "İzinleri düzenle" ile değiştirilir.
  const appPerm = h("div", "sh-perm sh-app-perm");
  const drawAppPerm = () => {
    const P = window.vzPermissions;
    if (!P) { appPerm.hidden = true; return; }
    appPerm.hidden = false;
    const list = h("ul", "sh-perm-list");
    for (const x of P.items()) {
      const li = h("li", x.on === false ? "off" : "on");
      const lab = h("span", ""); lab.append(h("i", "", x.i, {ariaHidden: "true"}), " ", h("b", "", tr(x.t))); li.append(lab, h("small", "", x.on === false ? tr("Kapalı") : x.on ? tr("Açık") : tr("Sorulmadı")));
      list.append(li);
    }
    const b = h("button", "sh-btn", tr("İzinleri düzenle"), {type: "button"});
    b.addEventListener("click", async () => { await P.show(); drawAppPerm(); drawPerm(); });
    appPerm.replaceChildren(h("strong", "", tr("Uygulama izinleri")), list, b);
  };
  drawAppPerm();
  form.append(permission, appPerm, cats, soundRow, soundNote, quiet, h("button", "sh-btn primary", tr("Kaydet"), {type: "submit"}), status);
  form.addEventListener("submit", async e => {
    e.preventDefault();
    const muted = [...cats.querySelectorAll("input:not(:checked):not(:disabled)")].map(i => i.value);
    try {
      s = await json(ctx, "/api/app/preferences", {muted, sound: sound.value, quiet: {on: quietOn.checked, from: from.value, to: to.value}});
      status.hidden = false; status.textContent = tr("Kaydedildi."); native?.setSound?.(sound.value);
    } catch (er) { status.hidden = false; status.textContent = er.message; }
  });
  root.replaceChildren(form);
  if (["dealer", "branch", "staff"].includes(s.role)) root.append(selfTest(ctx, tr));
  if (["dealer", "branch"].includes(s.role)) root.append(teamPush(ctx, tr));
}

const PUSH_STATE = {sent: ["ok", "İletildi"], queued: ["wait", "Sırada"], retry: ["wait", "Yeniden denenecek"], muted: ["warn", "Sessize alınmış"], quiet: ["warn", "Sessiz saat"], invalid: ["bad", "Anahtar geçersiz"], failed: ["bad", "İletilemedi"]};
const ago = (ts, tr) => {
  if (!ts) return "—";
  const m = Math.round((Date.now() / 1000 - ts) / 60);
  return m < 1 ? tr("az önce") : m < 60 ? m + " " + tr("dk önce") : m < 1440 ? Math.round(m / 60) + " " + tr("sa önce") : Math.round(m / 1440) + " " + tr("gün önce");
};
const testResult = (d, tr) => {
  const box = h("div", "sh-test-result", null, {role: "status"});
  if (!d.devices.length) { box.className += " bad"; box.append(h("strong", "", tr("Kayıtlı telefon bulunamadı")), h("span", "", tr("Kişi VetZimo uygulamasını açıp kendi hesabıyla giriş yapmalı ve bildirim iznini onaylamalı."))); return box; }
  box.className += d.delivered ? " ok" : " bad";
  box.append(h("strong", "", d.delivered ? tr("Deneme bildirimi telefona iletildi") : tr("Deneme bildirimi iletilemedi")));
  const ul = h("ul", "");
  d.devices.forEach(x => { const li = h("li", PUSH_STATE[x.status]?.[0] || ""); li.append(h("b", "", (PLATFORM[x.platform] || x.platform) + (x.model ? " · " + x.model : "")), h("span", "", tr(x.reason))); ul.append(li); });
  box.append(ul);
  if (d.delivered) box.append(h("small", "", tr("Telefonda ses gelmediyse: telefonun sessiz/odak modu ve VetZimo bildirim kanalının sesi kapalı olabilir.")));
  return box;
};

/** Herkes: kendi telefonlarına sesli deneme bildirimi; sonuç cihaz cihaz görünür. */
function selfTest(ctx, tr) {
  const wrap = h("section", "sh-push-test");
  const b = h("button", "sh-btn", tr("Bana deneme bildirimi gönder"), {type: "button"});
  const out = h("div", "");
  b.addEventListener("click", async () => {
    b.disabled = true; out.replaceChildren(h("p", "sh-muted", tr("Gönderiliyor…")));
    try { out.replaceChildren(testResult(await json(ctx, "/api/app/device", {action: "test"}), tr)); }
    catch (e) { out.replaceChildren(h("p", "sh-error", e.message)); }
    b.disabled = false;
  });
  wrap.append(h("h4", "", tr("Bildirim denemesi")), h("p", "sh-muted", tr("Telefonunuza sesli bir deneme bildirimi gönderir ve ulaşıp ulaşmadığını gösterir.")), b, out);
  return wrap;
}

/** Bayi ve şube yöneticisi: ekipte kimin telefonuna bildirim gidiyor, gitmiyorsa neden ve deneme bildirimi. */
function teamPush(ctx, tr) {
  const wrap = h("section", "sh-team-push");
  const head = h("div", "sh-team-head");
  const refresh = h("button", "sh-btn", tr("Yenile"), {type: "button"});
  const search = h("input", "", null, {type: "search", placeholder: tr("Kişi ara"), ariaLabel: tr("Kişi ara")});
  const filter = h("select", "", null, {ariaLabel: tr("Durum")});
  [["", "Tümü"], ["problem", "Sorunlu"], ["none", "Telefonu kayıtlı değil"], ["ready", "Hazır"]].forEach(([v, t]) => filter.append(new Option(tr(t), v)));
  head.append(h("h4", "", tr("Ekip bildirim durumu")), search, filter, refresh);
  const intro = h("p", "sh-muted", tr("Ekibinizde kimin telefonuna sesli bildirim gittiğini, gitmiyorsa nedenini burada görürsünüz. Her kişiye deneme bildirimi gönderebilirsiniz."));
  const stats = h("div", "sh-team-stats"), server = h("p", "sh-team-server"), list = h("div", "sh-team-list");
  let data = null;
  const draw = () => {
    if (!data) return;
    const q = search.value.trim().toLocaleLowerCase("tr");
    const rows = data.members.filter(m => (!filter.value || m.state === filter.value) && (!q || (m.name + " " + m.branch + " " + m.roleLabel).toLocaleLowerCase("tr").includes(q)));
    list.replaceChildren(...(rows.length ? rows.map(card) : [h("p", "sh-empty", tr("Eşleşen kişi yok."))]));
  };
  const card = m => {
    const c = h("article", "sh-team-card " + m.state);
    const top = h("div", "sh-team-top");
    const badge = h("span", "sh-team-badge " + m.state, tr(m.state === "ready" ? "Hazır" : m.state === "none" ? "Telefon yok" : "Sorun var"));
    const who = h("div", "sh-team-who"); who.append(h("strong", "", m.name + (m.self ? " (" + tr("siz") + ")" : "")), h("span", "", tr(m.roleLabel) + " · " + tr(m.branch)));
    top.append(who, badge); c.append(top);
    const devs = h("ul", "sh-team-devs");
    m.devices.forEach(d => {
      const st = PUSH_STATE[d.lastStatus] || ["", ""];
      const li = h("li", d.active ? st[0] : "off");
      li.append(h("b", "", (PLATFORM[d.platform] || d.platform) + (d.model ? " · " + d.model : "")),
        h("span", "", (d.app ? "v" + d.app + " · " : "") + tr("Son görülme") + ": " + ago(d.seen, tr) + " · " + tr("7 günde iletilen") + ": " + d.sent7),
        h("small", "", tr(d.reason) + (d.lastAt ? " · " + ago(d.lastAt, tr) : "")));
      devs.append(li);
    });
    if (m.devices.length) c.append(devs);
    const meta = h("p", "sh-team-meta", tr("Son 7 günde oluşan bildirim") + ": " + m.produced7);
    c.append(meta);
    if (m.advice.length) {
      const ul = h("ul", "sh-team-advice");
      m.advice.forEach(a => { const li = h("li", ""); li.append(h("span", "", tr(a.t))); if (a.items) li.append(h("b", "", " " + a.items.map(tr).join(", "))); if (a.after) li.append(h("span", "", " " + tr(a.after))); ul.append(li); });
      c.append(ul);
    }
    const out = h("div", "");
    const t = h("button", "sh-btn primary", tr("Deneme bildirimi gönder"), {type: "button"});
    t.addEventListener("click", async () => {
      t.disabled = true; out.replaceChildren(h("p", "sh-muted", tr("Gönderiliyor…")));
      try { out.replaceChildren(testResult(await json(ctx, "/api/app/team", {membership: m.id}), tr)); load(false); }
      catch (e) { out.replaceChildren(h("p", "sh-error", e.message)); }
      t.disabled = false;
    });
    c.append(t, out);
    return c;
  };
  const load = async (spin = true) => {
    if (spin) list.replaceChildren(h("p", "sh-muted", tr("Yükleniyor…")));
    try {
      const fresh = await json(ctx, "/api/app/team");
      const keep = data && list.querySelector(".sh-test-result");
      data = fresh;
      const sm = data.summary;
      stats.replaceChildren(...[["Ekip", sm.members, ""], ["Hazır", sm.ready, "ok"], ["Telefon yok", sm.noDevice, "warn"], ["Sorun var", sm.problem, "bad"]].map(([l, v, k]) => { const x = h("div", "sh-team-stat " + k); x.append(h("b", "", String(v)), h("span", "", tr(l))); return x; }));
      server.replaceChildren(h("span", data.server.android ? "ok" : "bad", "Android: " + tr(data.server.android ? "hazır" : "sunucu ayarı eksik")), h("span", data.server.ios ? "ok" : "bad", "iPhone: " + tr(data.server.ios ? "hazır" : "sunucu ayarı eksik")));
      if (!keep) draw();
    } catch (e) { list.replaceChildren(h("p", "sh-error", e.message)); }
  };
  refresh.addEventListener("click", () => load());
  search.addEventListener("input", draw); filter.addEventListener("change", draw);
  wrap.append(head, intro, stats, server, list);
  load();
  return wrap;
}

const PLATFORM = {android: "Android", ios: "iPhone / iPad", web: "Tarayıcı", windows: "Windows", macos: "macOS", linux: "Linux"};

/** Hesabım: profil, şifre değiştirme ve hesapla ilgili kısayollar (sağ üst menüdeki "Hesap Ayarları" buraya açılır). */
export async function accountPanel(root, ctx) {
  const tr = ctx.tr || (s => s);
  const info = h("div", "sh-account");
  root.replaceChildren(info);
  try {
    const p = await json(ctx, "/api/identity/profile");
    info.append(h("p", "", null), h("div", "sh-account-id"));
    info.lastChild.append(h("strong", "", p.name || tr("VetZimo kullanıcısı")), h("span", "", tr("Giriş telefonu") + ": " + (p.identifier || "—")));
  } catch (e) { info.append(h("p", "sh-error", e.message)); }
  const form = h("form", "sh-form");
  const field = (label, name, auto) => { const l = h("label", "sh-field"); const i = h("input", "", null, {type: "password", name, required: true, autocomplete: auto, maxLength: 128}); l.append(h("span", "", tr(label)), i); form.append(l); return i; };
  form.append(h("h4", "", tr("Şifre değiştir")));
  const cur = field("Mevcut şifre", "currentPassword", "current-password"), next = field("Yeni şifre · en az 12 karakter", "password", "new-password"), rep = field("Yeni şifre (tekrar)", "repeat", "new-password");
  next.minLength = 12;
  const msg = h("p", "sh-muted", "", {role: "status"}), save = h("button", "sh-btn primary", tr("Şifreyi güncelle"), {type: "submit"});
  form.append(msg, save, h("p", "sh-muted", tr("Şifre değişince tüm cihazlarda yeniden giriş yapmanız gerekir.")));
  form.addEventListener("submit", async e => {
    e.preventDefault();
    if (next.value !== rep.value) { msg.textContent = tr("Yeni şifreler eşleşmiyor."); return; }
    save.disabled = true; msg.textContent = tr("Kaydediliyor…");
    try { await json(ctx, "/api/identity/password/change", {currentPassword: cur.value, password: next.value}); location.assign("/app"); }
    catch (er) { msg.textContent = er.message; save.disabled = false; }
  });
  const links = h("div", "sh-account-links");
  for (const [href, label, d] of [["#iki-adimli-dogrulama", "İki adımlı doğrulama", "Girişte telefon uygulamasından kod"], ["#bildirim-epostasi", "E-posta ayarları", "Adres ve e-posta türü izinleri"],
    ["#ayarlar?sekme=hesap&bolum=cihazlarim", "Cihazlarım", "Bildirim alan cihazlar ve hesap silme"], ["#abonelik", "Abonelik", "Paket ve bitiş tarihi"]]) {
    if (!href.startsWith("#ayarlar") && ctx.allowed && !ctx.allowed(href.slice(1))) continue;
    const a = h("a", "sh-card", null, {href}); a.append(h("strong", "", tr(label)), h("span", "", tr(d)));
    if (href.includes("bolum=cihazlarim")) a.addEventListener("click", ev => { ev.preventDefault(); location.hash = "ayarlar?sekme=hesap&bolum=cihazlarim"; });
    links.append(a);
  }
  root.append(form, links);
}

export async function devicesAndAccount(root, ctx) {
  const tr = ctx.tr || (s => s);
  let s;
  try { s = await json(ctx, "/api/app/config"); } catch (e) { root.replaceChildren(h("p", "sh-error", e.message)); return; }
  const list = h("ul", "sh-devices");
  const draw = () => list.replaceChildren(...(s.devices.length ? s.devices.map(d => {
    const li = h("li"); li.append(h("strong", "", (PLATFORM[d.platform] || d.platform) + (d.model ? " · " + d.model : "")), h("span", "", tr("Son görülme") + ": " + new Date(d.seen_at * 1000).toLocaleString()));
    const b = h("button", "sh-btn", tr("Kaldır"), {type: "button"});
    b.addEventListener("click", async () => { s = await json(ctx, "/api/app/device", {action: "revoke", id: d.id}); draw(); });
    li.append(b); return li;
  }) : [h("li", "sh-empty", tr("Bildirim alan cihaz yok."))]));
  draw();
  const del = h("form", "sh-danger");
  const state = await json(ctx, "/api/app/deletion").catch(() => null);
  del.append(h("h4", "", tr("Hesabımı sil")), h("p", "", tr("Giriş bilgileriniz, cihaz kayıtlarınız ve bildirimleriniz silinir. Kliniklerin tuttuğu tıbbi kayıtlar yasal saklama yükümlülüğü nedeniyle klinikte kalır.")));
  if (state?.status === "pending") del.append(h("p", "sh-status", tr("Silme talebiniz alındı; en geç 30 gün içinde tamamlanır.")));
  else if (state) {
    const pw = h("input", "", null, {type: "password", autocomplete: "current-password", required: true, placeholder: tr("Şifreniz")});
    const ok = h("input", "", null, {type: "checkbox", required: true}); const l = h("label", "sh-switch"); l.append(ok, h("span", "", tr("Hesabımın silinmesini istiyorum.")));
    const msg = h("p", "sh-status", "", {hidden: true});
    del.append(pw, l, h("button", "sh-btn danger", tr("Silme talebi gönder"), {type: "submit"}), msg);
    del.addEventListener("submit", async e => { e.preventDefault(); try { await json(ctx, "/api/app/deletion", {confirm: true, password: pw.value}); msg.hidden = false; msg.textContent = tr("Silme talebiniz alındı; en geç 30 gün içinde tamamlanır."); pw.value = ""; } catch (er) { msg.hidden = false; msg.textContent = er.message; } });
  } else del.append(h("p", "", tr("Bu hesap türü uygulama üzerinden silinemez; VetZimo destek ile iletişime geçin.")));
  const extra = [];
  const N = window.VetZimoNative;
  if (N?.native) {
    // Uygulamada: Face ID / Touch ID / parmak izi ile kilit (uygulama 5 dk arka planda kalınca)
    const bio = h("input", "", null, {type: "checkbox", checked: N.biometricOn()});
    const l = h("label", "sh-switch"); l.append(bio, h("span", "", tr("Biyometrik kilit (Face ID, Touch ID veya parmak izi)")));
    const msg = h("p", "sh-status", "", {hidden: true});
    bio.addEventListener("change", async () => { try { await N.setBiometric(bio.checked); msg.hidden = false; msg.textContent = bio.checked ? tr("Biyometrik kilit açıldı.") : tr("Biyometrik kilit kapatıldı."); } catch (e) { bio.checked = !bio.checked; msg.hidden = false; msg.textContent = e.message; } });
    extra.push(h("h4", "", tr("Güvenlik")), l, msg);
  }
  root.replaceChildren(...extra, h("h4", "", tr("Bildirim alan cihazlar")), list, del);
}
