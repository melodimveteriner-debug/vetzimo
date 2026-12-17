// VetZimo uygulama köprüsü: aynı web arayüzü Android/iOS (Capacitor), Windows/macOS (Electron) ve tarayıcıda (PWA)
// çalışırken işletim sistemi özelliklerini kullanır: push bildirimi, simge rozeti, bildirime dokununca ilgili sayfa,
// izin açıklaması, biyometrik kilit, çevrimdışı bildirimi, sürüm denetimi ve hata raporu. Oturum yoksa hiçbir şey yapmaz.
import {allowed, decided, set as setPermission} from "./app-permissions.js?v=1";
const cap = window.Capacitor;
const native = !!cap?.isNativePlatform?.();
const desktop = window.vetzimoDesktop || null;
const platform = native ? cap.getPlatform() : desktop ? desktop.platform : "web";
const P = name => native ? cap.Plugins?.[name] : null;
const store = {get: k => { try { return localStorage.getItem("vz-" + k); } catch { return null; } }, set: (k, v) => { try { localStorage.setItem("vz-" + k, v); } catch {} }};
let cfg = null, scope = "";
const tr = s => (window.vzT ? window.vzT(s) : s);

// Aynı tarayıcıda başka sekme farklı üyeliğe geçtiyse bu sekme KENDİLİĞİNDEN YENİLENMEZ (açık satış/düzenleme formu
// kaybolmasın diye); kullanıcıya bilgi verilir, kaydını bitirince "Yenile" ile geçer. Yoklama durur.
let scopeNoticed = false;
function scopeChanged() {
  if (scopeNoticed) return; scopeNoticed = true;
  const bar = document.createElement("div");
  bar.className = "vz-scope-bar"; bar.setAttribute("role", "status");
  bar.innerHTML = `<span></span><button type="button"></button>`;
  bar.querySelector("span").textContent = tr("Başka bir sekmede farklı bir hesaba geçildi. Açık kaydınızı bitirdikten sonra sayfayı yenileyin.");
  const b = bar.querySelector("button"); b.textContent = tr("Yenile"); b.addEventListener("click", () => location.reload());
  document.body.append(bar);
}

async function call(path, body) {
  const r = await fetch(path, body ? {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/json", "X-VeTNet-Scope": scope}, body: JSON.stringify(body)} : {credentials: "same-origin", headers: scope ? {"X-VeTNet-Scope": scope} : {}});
  if (r.status === 409 && !body) { scopeChanged(); const e = Error(""); e.status = 409; throw e; }
  const d = await r.json().catch(() => ({}));
  if (!r.ok) { const e = Error(d.error || "İşlem tamamlanamadı."); e.status = r.status; throw e; }
  return d;
}

function deviceInfo() {
  const ua = navigator.userAgent;
  return {appVersion: window.VZ_APP_VERSION || (native && platform === "android" ? vzAndroidVersion() : "") || desktop?.version || "", osVersion: (ua.match(/(Android [\d.]+|OS [\d_]+|Windows NT [\d.]+|Mac OS X [\d_]+)/) || [""])[0].replace(/_/g, "."), model: "", locale: (navigator.language || "tr").slice(0, 2)};
}

// ── Bildirim izni: önce kısa açıklama, sonra işletim sisteminin gerçek izin penceresi.
function primer() {
  return new Promise(resolve => {
    const d = document.createElement("dialog");
    d.className = "vz-primer";
    d.innerHTML = `<form method="dialog"><div class="vz-primer-icon" aria-hidden="true">🔔</div><h2></h2><p></p><ul><li></li><li></li><li></li></ul><div class="vz-primer-actions"><button value="later" class="ghost"></button><button value="ok" class="primary"></button></div></form>`;
    d.querySelector("h2").textContent = tr("Önemli gelişmelerden anında haberdar olun");
    d.querySelector("p").textContent = tr("VetZimo yalnız sizin için önemli olanları bildirir. Hangi bildirimlerin geleceğini Ayarlar'dan istediğiniz zaman değiştirebilirsiniz.");
    const li = d.querySelectorAll("li");
    li[0].textContent = tr("Randevu, aşı ve kontrol hatırlatmaları");
    li[1].textContent = tr("Tetkik sonuçları, mesajlar ve evde hizmet durumu");
    li[2].textContent = tr("Hasta bilgileri kilit ekranında gösterilmez");
    d.querySelector('[value="later"]').textContent = tr("Şimdi değil");
    d.querySelector('[value="ok"]').textContent = tr("Bildirimlere izin ver");
    d.addEventListener("close", () => { d.remove(); resolve(d.returnValue === "ok"); });
    document.body.append(d);
    d.showModal();
  });
}

export function permissionState() {
  if (native) return store.get("push-perm") || "prompt";
  if (desktop) return "granted";
  if (!("Notification" in window)) return "unsupported";
  return Notification.permission === "default" ? "prompt" : Notification.permission;
}

// Tüm kanallar sesli ve ekranda belirir (önem 4 = yüksek, 5 = acil). Android kanal önemi sonradan değişmediği için kimlik "vzs_" yapıldı.
const CHANNELS = [["appointments", "Randevular", 4], ["vaccines", "Aşı ve kontroller", 4], ["homeVisits", "Evde hizmet", 4], ["patients", "Hasta işlemleri", 4], ["labs", "Tetkik sonuçları", 4],
  ["payments", "Ödeme ve tahsilat", 4], ["stock", "Stok uyarıları", 4], ["messages", "Mesajlar", 4], ["homecare", "Evden takip", 4], ["support", "Destek", 4], ["announcements", "Duyurular", 4], ["security", "Güvenlik", 5], ["system", "Sistem", 4]];

// Android: Firebase yapılandırması (google-services.json) olmadan derlenmiş uygulamada PushNotifications.register()
// uygulamayı anında kapatır (FirebaseApp başlatılmamış). Uygulama Firebase'in hazır olduğunu bildirmiyorsa kayıt yapılmaz.
export const pushSupported = () => native && (platform !== "android" || window.VZAndroid?.pushReady?.() === true);
async function registerNative(ask) {
  const Push = P("PushNotifications");
  if (!Push || !pushSupported()) return false;
  let perm = await Push.checkPermissions();
  if (perm.receive === "prompt" || perm.receive === "prompt-with-rationale") {
    if (!ask || !(await primer())) return false;
    perm = await Push.requestPermissions();
  }
  store.set("push-perm", perm.receive === "granted" ? "granted" : perm.receive === "denied" ? "denied" : "prompt");
  if (perm.receive !== "granted") return false;
  if (platform === "android") for (const [id, name, importance] of CHANNELS) {
    try { await Push.deleteChannel?.({id: "vz_" + id}); } catch {}
    try { await Push.createChannel({id: "vzs_" + id, name: tr(name), importance, visibility: id === "security" || id === "system" ? 1 : 0, sound: cfg?.sound && cfg.sound !== "default" && cfg.sound !== "silent" && !soundChannels(cfg.sound) ? cfg.sound : undefined, vibration: true, lights: true}); } catch {}
  }
  await ensureSoundChannels(Push);
  await Push.removeAllListeners?.();
  Push.addListener("registration", async t => {
    try { await call("/api/app/device", {platform, provider: platform === "ios" ? "apns" : "fcm", token: t.value, sound: cfg?.sound, ...deviceInfo()}); } catch {}
  });
  Push.addListener("registrationError", e => report("Push kaydı: " + (e?.error || "")));
  Push.addListener("pushNotificationReceived", n => { inAppToast(n.title, n.body, n.data?.href); beep(); refreshBadge(); });
  Push.addListener("pushNotificationActionPerformed", a => open(a.notification?.data || {}));
  await Push.register();
  return true;
}

async function registerWeb(ask) {
  if (!("serviceWorker" in navigator) || !("PushManager" in window) || !cfg?.vapid) return false;
  const reg = await navigator.serviceWorker.ready;
  if (Notification.permission === "default") {
    if (!ask || !(await primer())) return false;
    if ((await Notification.requestPermission()) !== "granted") return false;
  }
  if (Notification.permission !== "granted") return false;
  const key = Uint8Array.from(atob(cfg.vapid.replace(/-/g, "+").replace(/_/g, "/") + "===".slice((cfg.vapid.length + 3) % 4)), c => c.charCodeAt(0));
  let sub = await reg.pushManager.getSubscription();
  if (!sub) sub = await reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: key});
  await call("/api/app/device", {platform: "web", provider: "webpush", subscription: sub.toJSON(), sound: cfg?.sound, ...deviceInfo()});
  return true;
}

export async function enablePush() {
  const ok = await enablePushInner();
  if (ok) setPermission("notify", true);
  return ok;
}
async function enablePushInner() {
  if (!cfg) await load();
  if (native) {
    const ok = await registerNative(true);
    if (!ok && store.get("push-perm") === "denied") {
      // İzin reddedilmişse kullanıcıyı uygulama ayarlarına yönlendir.
      try { await P("NativeSettings")?.openAndroid?.({option: "application_details"}) ?? await P("App")?.openUrl?.({url: "app-settings:"}); } catch {}
    }
    return ok;
  }
  if (desktop) { await call("/api/app/device", {platform, provider: "desktop", ...deviceInfo()}); return true; }
  if (Notification.permission === "denied") throw Error(tr("Bildirimler tarayıcı ayarlarından engellenmiş. Adres çubuğundaki kilit simgesinden izin verin."));
  return registerWeb(true);
}

export function setSound(sound) { if (cfg) cfg.sound = sound; if (native && platform === "android") ensureSoundChannels(P("PushNotifications")).catch(() => {}); }

// Android kanal sesi kanal oluşturulduktan sonra değiştirilemez. Sesleri pakette bulunan uygulama sürümlerinde (1.2.0+)
// (görünen sürüm 1.1.1 kalan 4+ derlemeler dahil) seçilen her ses kendi kanallarını ("vzx_<ses>_<tür>") kullanır; sunucu da bu sürümlere aynı kanal kimliğini gönderir.
// Eski sürümlerde hiçbir şey değişmez ("vzs_<tür>" kanalları ve sistem sesi).
function vzAndroidVersion() { try { return String(window.VZAndroid?.appVersion?.() || ""); } catch { return ""; } }
function soundChannels(sound) {
  if (!native || platform !== "android" || !sound || sound === "default" || sound === "silent") return false;
  try { return window.VZAndroid?.hasSound?.(sound) === true; } catch { return false; }
}
async function ensureSoundChannels(Push) {
  if (!Push || !native || platform !== "android" || typeof window.VZAndroid?.hasSound !== "function") return;
  const sound = cfg?.sound || "default", want = soundChannels(sound) ? "vzx_" + sound + "_" : "";
  try {
    const list = (await Push.listChannels?.())?.channels || [];
    for (const c of list) if (String(c.id).startsWith("vzx_") && (!want || !String(c.id).startsWith(want))) { try { await Push.deleteChannel({id: c.id}); } catch {} }
  } catch {}
  if (want) for (const [id, name, importance] of CHANNELS) {
    try { await Push.createChannel({id: want + id, name: tr(name), importance, visibility: id === "security" || id === "system" ? 1 : 0, sound, vibration: true, lights: true}); } catch {}
  }
}

// ── Rozet: okunmamış bildirim sayısı simgede (destekleyen sistemlerde) ve uygulama içinde.
let lastBadge = -1;
export async function refreshBadge(count) {
  if (count == null) { try { count = (await call("/api/app/notifications?unread=1")).unread; } catch { return; } }
  if (count === lastBadge) return;
  lastBadge = count;
  document.documentElement.dataset.unread = String(count);
  window.dispatchEvent(new CustomEvent("vz-unread", {detail: count}));
  try {
    if (native) { const B = P("Badge"); if (B) count ? await B.set({count}) : await B.clear(); }
    else if (desktop) desktop.setBadge(count);
    else if (navigator.setAppBadge) count ? await navigator.setAppBadge(count) : await navigator.clearAppBadge();
  } catch {}
}

// ── Bildirime dokununca: doğru kurum (gerekirse geçiş) ve doğru sayfa; bildirim okundu sayılır.
async function open(data) {
  const id = Number(data.id || 0), href = typeof data.href === "string" && data.href.startsWith("/") ? data.href : "/app", membership = data.membership || "";
  try { if (id) await call("/api/app/notifications", {action: "read", ids: [id]}); } catch {}
  try { if (membership && cfg && membership !== cfg.scope && cfg.role !== "center") await call("/api/identity/select", {membershipId: membership}); } catch {}
  const target = new URL(href, location.origin);
  if (target.pathname === location.pathname && !membership) location.hash = target.hash; else location.assign(target.pathname + target.search + target.hash);
  refreshBadge();
}

// Uygulama açıkken gelen bildirimde de kısa bir ses çalınır (cihaz sessizde değilse; kullanıcı "Sessiz" seçtiyse çalmaz).
let beepCtx = null;
function beep() {
  if (cfg?.sound === "silent") return;
  // Seçilen VetZimo sesi (kuş, kedi, köpek…) uygulama açıkken de aynen çalınır; çalınamazsa kısa sinyal sesi.
  if (cfg?.sound && /^vz_[a-z]{2,16}$/.test(cfg.sound)) {
    try { const a = new Audio("/sounds/" + cfg.sound + ".wav"); a.volume = .9; a.play().catch(tone); return; } catch {}
  }
  tone();
}
function tone() {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext; if (!Ctx) return;
    beepCtx ||= new Ctx(); if (beepCtx.state === "suspended") beepCtx.resume().catch(() => {});
    const t0 = beepCtx.currentTime + .02;
    for (const [at, f] of [[0, 660], [.15, 880]]) {
      const o = beepCtx.createOscillator(), g = beepCtx.createGain();
      o.frequency.value = f; g.gain.setValueAtTime(1e-4, t0 + at); g.gain.exponentialRampToValueAtTime(.2, t0 + at + .02); g.gain.exponentialRampToValueAtTime(1e-4, t0 + at + .18);
      o.connect(g).connect(beepCtx.destination); o.start(t0 + at); o.stop(t0 + at + .2);
    }
  } catch {}
}

function inAppToast(title, body, href) {
  const t = document.createElement("button");
  t.type = "button"; t.className = "vz-inapp";
  t.innerHTML = "<strong></strong><span></span>";
  t.querySelector("strong").textContent = title || "VetZimo";
  t.querySelector("span").textContent = body || "";
  t.addEventListener("click", () => { t.remove(); if (href) open({href}); });
  document.body.append(t);
  setTimeout(() => t.remove(), 6000);
}

// ── Masaüstü: işletim sistemi bildirimleri uygulama içinden (push servisi yok).
async function desktopPoll() {
  try {
    const d = await call("/api/app/notifications?unread=1");
    const seen = Number(store.get("desk-last") || 0);
    const fresh = d.items.filter(i => i.id > seen).reverse();
    if (allowed("notify") !== false) for (const i of fresh.slice(-3)) desktop.notify({title: i.title, body: i.body || i.clinic, href: i.href, id: i.id, membership: i.membership});
    if (d.items[0]) store.set("desk-last", String(Math.max(seen, d.items[0].id)));
    refreshBadge(d.unread);
  } catch {}
}

// ── Biyometrik kilit (isteğe bağlı): uygulama 5 dakikadan uzun arka planda kalınca Face ID / parmak izi istenir.
let hiddenAt = 0;
async function biometricGate() {
  if (!native || store.get("bio") !== "1") return;
  const Bio = P("BiometricAuth");
  if (!Bio) return;
  const cover = document.createElement("div");
  cover.className = "vz-lock";
  cover.innerHTML = '<div><img src="/vetzimo-pwa-192.png" alt=""><h2>VetZimo kilitli</h2><button type="button" class="primary">Kilidi aç</button><a href="/app" data-out>Çıkış yap</a></div>';
  document.body.append(cover);
  const unlock = async () => { try { await Bio.authenticate({reason: tr("VetZimo'yu açmak için doğrulayın"), cancelTitle: tr("Vazgeç"), allowDeviceCredential: true}); cover.remove(); } catch {} };
  cover.querySelector("button").addEventListener("click", unlock);
  cover.querySelector("[data-out]").addEventListener("click", async e => { e.preventDefault(); try { await fetch("/api/identity/logout", {method: "POST", credentials: "same-origin", headers: {"X-VeTNet-Scope": scope}}); } catch {} location.assign("/app"); });
  unlock();
}
export async function setBiometric(on) {
  const Bio = P("BiometricAuth");
  if (!Bio) throw Error(tr("Bu cihazda biyometrik doğrulama yok."));
  const info = await Bio.checkBiometry();
  if (!info.isAvailable && !info.deviceIsSecure) throw Error(tr("Cihazda Face ID, Touch ID veya parmak izi tanımlı değil."));
  if (on) await Bio.authenticate({reason: tr("Biyometrik kilidi açmak için doğrulayın"), allowDeviceCredential: true});
  store.set("bio", on ? "1" : "0");
}
export const biometricOn = () => store.get("bio") === "1";

// ── Sürüm denetimi (mağaza ve masaüstü uygulamaları)
async function checkRelease() {
  if ((!native && !desktop) || desktop?.autoUpdate) return;
  // Otomatik güncelleyicisi olmayan eski masaüstü sürümleri (1.0.x): indirme merkezindeki sürümle karşılaştırılır.
  if (desktop) {
    try {
      const files = (await (await fetch("/download/manifest.json", {credentials: "same-origin", cache: "no-store"})).json()).files || {};
      const key = platform === "windows" ? "windows" : platform === "linux" ? "linux" : (/arm|aarch/i.test(navigator.userAgent) ? "macos-arm64" : "macos-x64");
      const f = files[key] || (platform === "macos" ? files["macos-arm64"] : null);
      const cmp = (a, b) => { const x = String(a).split(".").map(Number), y = String(b).split(".").map(Number); for (let i = 0; i < 3; i++) if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) - (y[i] || 0); return 0; };
      if (f?.version && cmp(f.version, desktop.version || "0") > 0) {
        const bar = document.createElement("div"); bar.className = "vz-update";
        bar.innerHTML = "<span></span><a target='_blank' rel='noopener'></a><button type='button' aria-label='Kapat'>×</button>";
        bar.querySelector("span").textContent = tr("Yeni VetZimo sürümü hazır") + " (" + f.version + ")";
        const a = bar.querySelector("a"); a.textContent = tr("Güncelle"); a.href = f.url;
        bar.querySelector("button").addEventListener("click", () => bar.remove());
        document.body.append(bar);
      }
    } catch {}
    return;
  }
  // Android paketi mağaza dışından (indirme merkezi) kurulur: indirme merkezindeki sürümle karşılaştırılır.
  if (platform === "android") {
    try {
      const info = await P("App").getInfo(), v = info.version || "0", b = Number(info.build) || 0;
      const f = ((await (await fetch("/download/manifest.json", {credentials: "same-origin", cache: "no-store"})).json()).files || {}).android;
      const cmp = (a, b) => { const x = String(a).split(".").map(Number), y = String(b).split(".").map(Number); for (let i = 0; i < 3; i++) if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) - (y[i] || 0); return 0; };
      // Görünen sürüm aynı kalsa da gizli derleme numarası (build) büyükse yeni paket vardır.
      const d = f?.version ? cmp(f.version, v) : 0, skip = f ? f.version + (f.build ? "+" + f.build : "") : "";
      if (f?.version && (d > 0 || (d === 0 && Number(f.build) > b)) && store.get("apk-skip") !== skip) {
        const bar = document.createElement("div"); bar.className = "vz-update";
        bar.innerHTML = "<span></span><a target='_blank' rel='noopener'></a><button type='button' aria-label='Kapat'>×</button>";
        bar.querySelector("span").textContent = tr("Yeni VetZimo sürümü hazır") + " (" + f.version + ")";
        const a = bar.querySelector("a"); a.textContent = tr("Güncelle"); a.href = location.origin + (f.url || "/download/android");
        bar.querySelector("button").addEventListener("click", () => { store.set("apk-skip", skip); bar.remove(); });
        document.body.append(bar);
      }
    } catch {}
    return;
  }
  let build = 0;
  try { build = native ? Number((await P("App").getInfo()).build) : Number(desktop.build || 0); } catch {}
  try {
    const r = await call(`/api/app/release?platform=${platform}&build=${build}`);
    if (!r.update) return;
    const bar = document.createElement("div");
    bar.className = "vz-update" + (r.required ? " required" : "");
    bar.innerHTML = "<span></span><a target='_blank' rel='noopener'></a>" + (r.required ? "" : "<button type='button' aria-label='Kapat'>×</button>");
    bar.querySelector("span").textContent = r.required ? tr("Devam etmek için VetZimo'yu güncelleyin.") : tr("Yeni VetZimo sürümü hazır") + " (" + r.latest.version + ")";
    const a = bar.querySelector("a"); a.textContent = tr("Güncelle"); a.href = r.latest.url || (platform === "ios" ? "https://apps.apple.com/" : "https://play.google.com/store/apps/details?id=com.vetzimo.app");
    bar.querySelector("button")?.addEventListener("click", () => bar.remove());
    document.body.append(bar);
  } catch {}
}

// ── Hata raporu: sayfa başına en çok 5 hata
let reported = 0;
function report(message, stack = "") {
  if (reported++ >= 5 || !message) return;
  fetch("/api/app/error", {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/json"}, keepalive: true,
    body: JSON.stringify({platform, message: String(message).slice(0, 480), stack: String(stack).slice(0, 3900), page: location.pathname + location.hash.split("/")[0], version: window.VZ_APP_VERSION || ""})}).catch(() => {});
}
addEventListener("error", e => { if (e.message && !/ResizeObserver|Script error/.test(e.message)) report(e.message, e.error?.stack); });
addEventListener("unhandledrejection", e => { const m = e.reason?.message || String(e.reason || ""); if (m && !/Failed to fetch|NetworkError|AbortError|Load failed/.test(m)) report(m, e.reason?.stack); });

// ── Çevrimdışı bilgilendirme
function offlineBanner() {
  const bar = document.createElement("div");
  bar.className = "vz-offline"; bar.setAttribute("role", "status"); bar.hidden = navigator.onLine;
  bar.textContent = tr("İnternet bağlantısı yok. Bağlantı gelince bildirimler ve kayıtlar kendiliğinden güncellenir.");
  document.body.append(bar);
  addEventListener("offline", () => { bar.hidden = false; });
  addEventListener("online", () => { bar.hidden = true; refreshBadge(); });
}

// ── Uygulama oturumu kalıcılığı: iOS (WKWebView) ve bazı Android sürümleri uygulama arka plandan temizlenince oturum
// çerezini kaybedebilir. Girişte sunucunun verdiği tek kullanımlık "geri yükleme anahtarı" cihazın kalıcı ayar deposunda
// (Preferences: iOS UserDefaults / Android SharedPreferences) tutulur; çerez yoksa şifre sorulmadan oturum yenilenir.
// Çıkış yapınca anahtar silinir. Anahtar her kullanımda yenilenir; sunucuda çıkış/şifre değişikliği onu da geçersiz kılar.
const RESTORE = "vz-restore";
// iOS'ta ana ekrana eklenen tam ekran kısayol (navigator.standalone) ve Android/masaüstünde kurulan web uygulaması da
// "uygulama" sayılır: oturum cihazda kalıcıdır, çerez kaybolursa anahtarla şifresiz geri yüklenir.
const webApp = !native && !desktop && (navigator.standalone === true || matchMedia("(display-mode: standalone), (display-mode: fullscreen)").matches);
const keeper = native || webApp;
const prefs = {
  async get() { const Pr = P("Preferences"); try { return Pr ? (await Pr.get({key: RESTORE}))?.value || null : localStorage.getItem(RESTORE); } catch { return null; } },
  async set(v) { const Pr = P("Preferences"); try { Pr ? await Pr.set({key: RESTORE, value: v}) : localStorage.setItem(RESTORE, v); } catch {} },
  async drop() { const Pr = P("Preferences"); try { Pr ? await Pr.remove({key: RESTORE}) : localStorage.removeItem(RESTORE); } catch {} }
};
function keepSession() {
  if (!keeper || window.__vzKeep) return; window.__vzKeep = true;
  const f = window.fetch.bind(window);
  window.fetch = async (input, init) => {
    if (webApp) { // sunucu kısayolu tarayıcı kimliğinden ayıramaz: aynı sitedeki API isteklerine işaret eklenir
      try {
        const u = new URL(typeof input === "string" ? input : input.url, location.href);
        if (u.origin === location.origin && u.pathname.startsWith("/api/")) {
          const h = new Headers(init?.headers || (typeof input === "string" ? undefined : input.headers)); h.set("X-VetZimo-App", "web");
          init = {...(init || {}), headers: h};
        }
      } catch {}
    }
    const res = await f(input, init);
    try {
      const path = new URL(typeof input === "string" ? input : input.url, location.href).pathname;
      if (/^\/api\/identity\/(phone\/login|app\/restore|app\/restore-token)$/.test(path) && res.ok) {
        res.clone().json().then(d => { if (d?.restore) prefs.set(d.restore); }).catch(() => {});
      } else if (path === "/api/identity/logout") prefs.drop();
    } catch {}
    return res;
  };
}
async function restoreSession() {
  if (!keeper) return false;
  const key = await prefs.get();
  try { if (!key || sessionStorage.getItem("vz-restore-tried")) return false; sessionStorage.setItem("vz-restore-tried", "1"); } catch { if (!key) return false; }
  const cover = document.createElement("div"); cover.className = "vz-lock vz-restoring";
  cover.innerHTML = '<div><img src="/vetzimo-pwa-192.png" alt=""><h2></h2></div>'; cover.querySelector("h2").textContent = tr("Oturum açılıyor…");
  document.body.append(cover);
  try {
    const r = await fetch("/api/identity/app/restore", {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/json"}, body: JSON.stringify({restore: key})});
    const d = await r.json().catch(() => ({}));
    if (r.ok && d.restore) {
      await prefs.set(d.restore);
      const here = location.pathname.replace(/\/$/, "");
      location.replace(here === "/app" || here === "" ? (d.destination || "/clinic") + location.hash : location.href);
      return true;
    }
    if (r.status === 401) await prefs.drop(); // anahtar geçersiz (çıkış yapılmış, şifre değişmiş): normal giriş
  } catch {}
  cover.remove();
  return false;
}
async function ensureRestoreKey() {
  if (!keeper || await prefs.get()) return;
  try { await call("/api/identity/app/restore-token", {}); } catch {} // yanıtı fetch sarmalayıcısı saklar
}

async function load() {
  cfg = await call("/api/app/config");
  scope = cfg.scope || "";
  return cfg;
}

// Uygulama penceresinde (Windows/macOS/Linux masaüstü, iOS/Android uygulaması, ana ekrana eklenen PWA) tarayıcının
// geri/ileri düğmeleri yoktur: üst çubuğa Geri ve İleri eklenir. Tarayıcı sekmesinde gösterilmez.
const appWindow = desktop || native || matchMedia("(display-mode: standalone)").matches || navigator.standalone === true;
function appNav() {
  if (!appWindow || document.querySelector(".vz-appnav")) return;
  const nav = document.createElement("div");
  nav.className = "vz-appnav"; nav.setAttribute("role", "group"); nav.setAttribute("aria-label", tr("Gezinme"));
  const mk = (cls, label, svg, fn) => { const b = document.createElement("button"); b.type = "button"; b.className = cls; b.title = label; b.setAttribute("aria-label", label);
    b.innerHTML = `<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="${svg}" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>`; b.addEventListener("click", fn); return b; };
  const back = mk("vz-appnav-back", tr("Geri"), "M15 5l-7 7 7 7", () => goBack());
  const fwd = mk("vz-appnav-fwd", tr("İleri"), "M9 5l7 7-7 7", () => goForward());
  nav.append(back, fwd);
  const sync = () => { const n = window.navigation; if (n && "canGoBack" in n) { back.disabled = !n.canGoBack; fwd.disabled = !n.canGoForward; } else back.disabled = history.length < 2; };
  window.navigation?.addEventListener?.("navigatesuccess", () => setTimeout(sync)); addEventListener("hashchange", () => setTimeout(sync)); addEventListener("popstate", () => setTimeout(sync));
  sync();
  const place = () => {
    const host = document.querySelector(".topbar .header-brand") || document.querySelector(".identity-brand") || document.querySelector("header");
    if (host) { host.prepend(nav); nav.classList.remove("vz-appnav-float"); } else { nav.classList.add("vz-appnav-float"); document.body.append(nav); }
  };
  document.body ? place() : addEventListener("DOMContentLoaded", place, {once: true});
}

// Masaüstü uygulamasının eski sürümlerinde (1.0.0) sağ tık menüsü yoktu: yeni sürüm (1.0.1+) yerleşik menüyü kendisi gösterir,
// eski kurulu sürümlerde bu sayfa içi menü çıkar (Geri, İleri, Yenile, Kes, Kopyala, Yapıştır, Tümünü seç, bağlantıyı kopyala).
function contextMenu() {
  if (!desktop || desktop.contextMenu) return;
  let menu = null, saved = null;
  const close = () => { menu?.remove(); menu = null; };
  const editable = el => el && (el.isContentEditable || (/^(INPUT|TEXTAREA)$/.test(el.tagName) && !el.readOnly && !el.disabled && !/^(checkbox|radio|button|submit|file|range|color)$/.test(el.type || "")));
  addEventListener("contextmenu", e => {
    if (e.defaultPrevented || e.shiftKey) return;
    e.preventDefault(); close();
    const target = e.target, edit = editable(target) ? target : null, link = target.closest?.("a[href]");
    const text = String(getSelection() || "") || (edit && typeof edit.selectionStart === "number" ? edit.value.slice(edit.selectionStart, edit.selectionEnd) : "");
    saved = edit;
    menu = document.createElement("div"); menu.className = "vz-ctx"; menu.setAttribute("role", "menu");
    const item = (label, key, fn, on = true) => { const b = document.createElement("button"); b.type = "button"; b.setAttribute("role", "menuitem"); b.disabled = !on;
      b.innerHTML = `<span></span><kbd></kbd>`; b.firstChild.textContent = tr(label); b.lastChild.textContent = key; b.addEventListener("mousedown", ev => ev.preventDefault());
      b.addEventListener("click", async () => { close(); saved?.focus?.(); try { await fn(); } catch {} }); menu.append(b); };
    const sep = () => menu.append(Object.assign(document.createElement("hr"), {}));
    const n = window.navigation;
    item("Geri", "Alt+←", () => goBack(), n && "canGoBack" in n ? n.canGoBack : true);
    item("İleri", "Alt+→", () => goForward(), n && "canGoForward" in n ? n.canGoForward : true);
    item("Yenile", "Ctrl+R", () => { if (confirmLeave()) { dirty.clear(); location.reload(); } });
    sep();
    if (edit) item("Kes", "Ctrl+X", () => document.execCommand("cut"), !!text);
    item("Kopyala", "Ctrl+C", () => document.execCommand("copy") || navigator.clipboard?.writeText(text), !!text);
    if (edit) item("Yapıştır", "Ctrl+V", async () => {
      let pasted = false;
      try { const t = await navigator.clipboard.readText(); if (t) pasted = document.execCommand("insertText", false, t); } catch {}
      if (!pasted) pasted = document.execCommand("paste");
      if (!pasted) toast(tr("Yapıştırmak için Ctrl+V tuşlarına basın."));
    });
    item("Tümünü seç", "Ctrl+A", () => edit ? edit.select?.() ?? document.execCommand("selectAll") : document.execCommand("selectAll"));
    if (link) { sep(); item("Bağlantıyı kopyala", "", () => navigator.clipboard.writeText(link.href)); }
    document.body.append(menu);
    const r = menu.getBoundingClientRect();
    menu.style.left = Math.max(4, Math.min(e.clientX, innerWidth - r.width - 4)) + "px";
    menu.style.top = Math.max(4, Math.min(e.clientY, innerHeight - r.height - 4)) + "px";
    menu.querySelector("button:not(:disabled)")?.focus({preventScroll: true});
  });
  addEventListener("mousedown", e => { if (menu && !menu.contains(e.target)) close(); }, true);
  addEventListener("keydown", e => { if (e.key === "Escape") close(); });
  addEventListener("blur", close); addEventListener("scroll", close, true); addEventListener("resize", close);
}
function toast(text) {
  const t = document.createElement("div"); t.className = "vz-ctx-toast"; t.setAttribute("role", "status"); t.textContent = text;
  document.body.append(t); setTimeout(() => t.remove(), 2600);
}
// Alt+← / Alt+→ ve faredeki geri/ileri tuşları (eski masaüstü sürümünde de çalışır).
function navKeys() {
  if (!appWindow) return;
  addEventListener("keydown", e => { if (e.altKey && !e.ctrlKey && !e.metaKey && (e.key === "ArrowLeft" || e.key === "ArrowRight")) { e.preventDefault(); e.key === "ArrowLeft" ? goBack() : goForward(); } });
  addEventListener("mouseup", e => { if (e.button === 3) { e.preventDefault(); goBack(); } else if (e.button === 4) { e.preventDefault(); goForward(); } });
}

// ── Kaydedilmemiş değişiklik uyarısı (tüm cihazlar): kullanıcı bir formda değişiklik yapıp kaydetmeden
// Geri, menüden başka sayfa, Vazgeç/Kapat, yenileme veya pencereyi kapatma yaparsa onay istenir.
// Kaydet düğmesi olmayan (anında kaydeden) formlar, arama kutuları ve giriş/şifre formları izlenmez.
const dirty = new Set();
const guardable = f => f && f.tagName === "FORM" && f.getAttribute("role") !== "search" && !f.hasAttribute("data-vz-noguard") && f.method !== "dialog"
  && !(f.querySelector("input[type=password]") && f.querySelectorAll("input:not([type=hidden]),textarea,select").length <= 4) && !f.closest("header,.topbar") && !!f.querySelector("button[type=submit],button:not([type]),input[type=submit]");
function dirtyNow() {
  for (const f of dirty) if (!f.isConnected || f.closest("[hidden]")) dirty.delete(f);
  return dirty.size > 0;
}
export function confirmLeave() {
  if (!dirtyNow()) return true;
  if (!confirm(tr("Kaydedilmemiş değişiklikler var. Kaydetmeden çıkmak istiyor musunuz?"))) return false;
  dirty.clear();
  return true;
}
function unsavedGuard() {
  const mark = e => {
    if (!e.isTrusted) return;
    const t = e.target, f = t?.form || t?.closest?.("form");
    if (!guardable(f) || /^(search|hidden|button|submit)$/.test(t.type || "") || t.closest?.("[data-vz-noguard]")) return;
    dirty.add(f);
  };
  addEventListener("input", mark, true); addEventListener("change", mark, true);
  addEventListener("submit", e => dirty.delete(e.target), true);
  addEventListener("reset", e => dirty.delete(e.target), true);
  // Vazgeç / Kapat düğmeleri
  addEventListener("click", e => {
    const b = e.target.closest?.("[data-close],[data-cancel],.dialog-close");
    if (!b) return;
    const f = b.closest("form") || b.closest("section,dialog")?.querySelector("form");
    if (!f || !dirty.has(f)) return;
    if (confirm(tr("Kaydedilmemiş değişiklikler var. Kaydetmeden çıkmak istiyor musunuz?"))) dirty.delete(f);
    else { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);
  // Pencere kapatma / yenileme
  addEventListener("beforeunload", e => { if (dirtyNow()) { e.preventDefault(); e.returnValue = ""; } });
  // Uygulama içi gezinme (menü, Geri/İleri, adres değişimi): Navigation API destekleyen cihazlarda iptal edilebilir.
  window.navigation?.addEventListener?.("navigate", e => {
    if (!e.cancelable || e.navigationType === "reload" || !dirtyNow()) return;
    if (e.hashChange && e.navigationType === "replace") return;
    if (!confirmLeave()) e.preventDefault();
  });
  new MutationObserver(() => { if (dirty.size) dirtyNow(); }).observe(document.documentElement, {childList: true, subtree: true});
}
const goBack = () => { if (confirmLeave()) history.back(); };
const goForward = () => { if (confirmLeave()) history.forward(); };

// ── Masaüstü: sayfada bul (Ctrl+F)
function findBar() {
  if (!desktop?.find || !desktop.onFindOpen) return;
  let bar = null, input = null, count = null;
  const close = () => { desktop.stopFind(); bar?.remove(); bar = null; };
  const run = (forward = true, next = false) => { const t = input.value.trim(); if (!t) { count.textContent = ""; desktop.find(""); return; } desktop.find(t, {forward, next}); };
  const open = () => {
    if (bar) { input.focus(); input.select(); return; }
    bar = document.createElement("div"); bar.className = "vz-find"; bar.setAttribute("role", "search");
    bar.innerHTML = '<input type="search" data-vz-noguard><span class="vz-find-count" aria-live="polite"></span><button type="button" data-d="prev">↑</button><button type="button" data-d="next">↓</button><button type="button" data-d="close">×</button>';
    input = bar.querySelector("input"); count = bar.querySelector(".vz-find-count");
    input.placeholder = tr("Sayfada bul"); input.setAttribute("aria-label", tr("Sayfada bul"));
    const [p, n, c] = bar.querySelectorAll("button");
    p.title = p.ariaLabel = tr("Önceki"); n.title = n.ariaLabel = tr("Sonraki"); c.title = c.ariaLabel = tr("Kapat");
    let timer = 0;
    input.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => run(true, false), 150); });
    input.addEventListener("keydown", e => { if (e.key === "Enter") { e.preventDefault(); run(!e.shiftKey, true); } else if (e.key === "Escape") { e.preventDefault(); close(); } });
    p.addEventListener("click", () => run(false, true)); n.addEventListener("click", () => run(true, true)); c.addEventListener("click", close);
    document.body.append(bar); input.focus();
  };
  desktop.onFindOpen(open);
  desktop.onFindResult?.(r => { if (count) count.textContent = r.total ? `${r.active}/${r.total}` : tr("Sonuç yok"); });
  addEventListener("keydown", e => { if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === "f") { e.preventDefault(); open(); } else if (e.key === "Escape" && bar && !bar.contains(document.activeElement)) close(); });
}

// ── Masaüstü: otomatik güncelleme (indirme arka planda; hazır olunca şerit)
function desktopUpdates() {
  if (!desktop?.autoUpdate) return;
  let bar = null;
  const show = st => {
    if (st?.state !== "ready") return;
    bar?.remove();
    bar = document.createElement("div"); bar.className = "vz-update";
    bar.innerHTML = "<span></span><a href='#' role='button'></a><button type='button'>×</button>";
    bar.querySelector("span").textContent = tr("VetZimo güncellemesi hazır") + " (" + st.version + ")";
    const a = bar.querySelector("a"); a.textContent = tr("Yeniden başlat ve güncelle");
    a.addEventListener("click", e => { e.preventDefault(); if (confirmLeave()) desktop.installUpdate(); });
    const x = bar.querySelector("button"); x.setAttribute("aria-label", tr("Kapat")); x.title = tr("Sonra (kapatırken kurulur)");
    x.addEventListener("click", () => bar.remove());
    document.body.append(bar);
  };
  desktop.onUpdate?.(show);
  desktop.updateState?.().then(show).catch(() => {});
}

// ── Mobil / tablet (uygulama ve tarayıcı): sayfanın en üstündeyken aşağı çekerek yenileme.
// Yanlışlıkla yenilenmesin diye: yalnız tek parmakla, sayfa ve içindeki kaydırma alanları en üstteyken, belirgin dikey
// çekişte (~150 px) ve bırakıldığında hâlâ en üstteyse; açık pencere/menü, harita, imza, çizim ve yazı alanlarında çalışmaz.
// Kaydedilmemiş form varsa önce sorulur. Adres (#sayfa) korunur; ana sayfa önbellekten anında açılır.
const touchApp = !desktop && matchMedia("(pointer: coarse)").matches && "ontouchstart" in window;
const blocked = el => !!el?.closest?.("canvas,input,textarea,select,[contenteditable=true],[contenteditable=''],dialog,.leaflet-container,.maplibregl-map,[data-no-ptr],.vz-lock,.signature-pad,.sig-pad,.vz-find,video");
const overlayOpen = () => [...document.querySelectorAll("dialog[open],[aria-modal=true],.vz-lock")].some(n => !n.hidden && n.getClientRects().length && getComputedStyle(n).visibility !== "hidden");
const scrolledParent = el => { for (let n = el; n && n !== document.body && n !== document.documentElement; n = n.parentElement) { if (n.scrollTop > 0 && /(auto|scroll)/.test(getComputedStyle(n).overflowY)) return true; } return false; };
const atTop = el => (scrollY || document.documentElement.scrollTop || 0) <= 0 && !scrolledParent(el);
function pullToRefresh() {
  if (!touchApp) return;
  // Tarayıcının kendi çekerek yenilemesiyle çift yenileme olmasın.
  document.documentElement.style.overscrollBehaviorY = "contain"; document.body.style.overscrollBehaviorY = "contain";
  const LIMIT = 75; // gösterge mesafesi (parmak ≈ 150 px)
  let y0 = null, x0 = 0, dy = 0, start = null, ind = null, busy = false;
  const reset = () => { y0 = null; dy = 0; start = null; if (ind) { delete ind.dataset.top; ind.style.transform = "translate(-50%,-60px)"; ind.style.opacity = "0"; ind.classList.remove("ready"); } };
  addEventListener("touchstart", e => {
    if (busy || e.touches.length !== 1 || blocked(e.target) || overlayOpen() || !atTop(e.target) || String(getSelection?.() || "")) { y0 = null; return; }
    y0 = e.touches[0].clientY; x0 = e.touches[0].clientX; dy = 0; start = e.target;
  }, {passive: true});
  addEventListener("touchmove", e => {
    if (y0 === null) return;
    if (e.touches.length !== 1) { reset(); return; }
    dy = e.touches[0].clientY - y0;
    const dx = Math.abs(e.touches[0].clientX - x0);
    if (dy < 0 || (dy < 30 && dx > dy) || dx > 60) { if (dy < -10 || dx > 60) reset(); return; }
    if (!atTop(start)) { reset(); return; }
    if (!ind) {
      ind = document.createElement("div"); ind.className = "vz-ptr"; ind.setAttribute("role", "status"); ind.setAttribute("aria-label", tr("Yenile"));
      ind.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.34-5.66M20 4v5h-5" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      document.body.append(ind);
    }
    if (!ind.dataset.top) { // gösterge üst çubuğun hemen altından iner
      const bar = [...document.querySelectorAll("header,.topbar,.app-header,.clinic-topbar,[role=banner]")].map(n => n.getBoundingClientRect()).filter(r => r.top <= 1 && r.height < 160 && r.width > innerWidth / 2).reduce((m, r) => Math.max(m, r.bottom), 0);
      ind.style.top = Math.max(0, bar) + 8 + "px"; ind.dataset.top = "1";
    }
    const d = Math.min(dy * 0.5, 95);
    ind.style.opacity = String(Math.min(1, d / 45)); ind.style.transform = `translate(-50%,${d - 50}px) rotate(${d * 4}deg)`;
    const ready = d >= LIMIT;
    if (ready && !ind.classList.contains("ready")) navigator.vibrate?.(8);
    ind.classList.toggle("ready", ready);
  }, {passive: true});
  addEventListener("touchend", () => {
    if (y0 !== null && dy * 0.5 >= LIMIT && atTop(start) && !overlayOpen() && confirmLeave()) {
      busy = true; ind?.classList.add("spin"); dirty.clear();
      setTimeout(() => location.reload(), 150); return;
    }
    reset();
  }, {passive: true});
  addEventListener("touchcancel", reset, {passive: true});
}

// ── Mobil / tablet: ekranın sol kenarından sağa kaydırınca geri (Android'de sistemin kendi geri hareketi kullanılır)
function edgeSwipeBack() {
  const android = platform === "android" || /Android/i.test(navigator.userAgent);
  if (!touchApp || !appWindow || android) return;
  let x0 = null, y0 = 0, chip = null;
  addEventListener("touchstart", e => { const t = e.touches[0]; x0 = e.touches.length === 1 && t.clientX <= 22 && !blocked(e.target) ? t.clientX : null; y0 = t.clientY; }, {passive: true});
  addEventListener("touchmove", e => {
    if (x0 === null) return;
    const dx = e.touches[0].clientX - x0, dy = Math.abs(e.touches[0].clientY - y0);
    if (dy > 50) { x0 = null; chip?.remove(); chip = null; return; }
    if (!chip) { chip = document.createElement("div"); chip.className = "vz-swipe-back"; chip.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'; chip.style.top = (y0 - 22) + "px"; document.body.append(chip); }
    const d = Math.max(0, Math.min(dx, 110));
    chip.style.transform = `translateX(${d - 48}px)`; chip.classList.toggle("ready", d >= 80);
  }, {passive: true});
  const end = () => { const go = chip?.classList.contains("ready"); chip?.remove(); chip = null; x0 = null; if (go) goBack(); };
  addEventListener("touchend", end, {passive: true}); addEventListener("touchcancel", () => { chip?.remove(); chip = null; x0 = null; }, {passive: true});
}

// ── Android uygulaması (1.1+): WebView kendiliğinden indirme ve yazdırma yapmaz; VZAndroid köprüsü kullanılır.
// Donanım geri tuşu: açık pencereyi kapatır, kaydedilmemiş değişiklikte sorar, geçmiş yoksa uygulamayı arka plana alır.
function androidApp() {
  if (!native || platform !== "android") return;
  const App = P("App");
  App?.addListener?.("backButton", ({canGoBack}) => {
    const dlg = [...document.querySelectorAll("dialog[open]")].pop();
    if (dlg) { const x = dlg.querySelector("[data-close],[data-cancel],.dialog-close,button[value=close],button[value=cancel]"); if (x) x.click(); else dlg.close(); return; }
    const pop = document.querySelector(".vz-ctx, .vz-find:not([hidden])");
    if (pop) { pop.remove?.(); return; }
    if (canGoBack || history.length > 1) goBack(); else if (confirmLeave()) App.minimizeApp?.();
  });
  const A = window.VZAndroid;
  if (!A) return;
  window.print = () => A.print(document.title || "VetZimo");
  // Gizli çerçevede hazırlanan belgeler (onam, hesap dökümü) ayrı yazdırılır.
  const d = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, "contentWindow");
  if (d?.get) Object.defineProperty(HTMLIFrameElement.prototype, "contentWindow", {configurable: true, enumerable: d.enumerable, get() {
    const w = d.get.call(this);
    try { if (w && !w.__vzPrint) { w.__vzPrint = true; w.print = () => A.printHtml("<!doctype html>" + w.document.documentElement.outerHTML, w.document.title || document.title || "VetZimo", location.origin + "/"); }; } catch {}
    return w;
  }});
  // <a download href="blob:|data:"> (Excel, CSV, PDF, yedek): dosya adı korunarak İndirilenler/VetZimo klasörüne kaydedilir.
  // Güvenlik politikası blob/data adreslerinin fetch ile okunmasına izin vermez: blob oluşturulurken saklanır.
  const blobs = window.__vzBlobs = new Map();
  const mk = URL.createObjectURL, rv = URL.revokeObjectURL;
  URL.createObjectURL = function (o) { const u = mk.call(URL, o); if (o instanceof Blob) blobs.set(u, o); return u; };
  URL.revokeObjectURL = function (u) { setTimeout(() => blobs.delete(u), 60000); return rv.call(URL, u); };
  const send = (blob, name) => { const r = new FileReader(); r.onload = () => A.saveBase64(String(r.result).split(",")[1] || "", blob.type || "application/octet-stream", name); r.onerror = () => A.failed(String(r.error)); r.readAsDataURL(blob); };
  const save = a => {
    const href = a.href || "", name = a.getAttribute("download") || "VetZimo";
    if (href.startsWith("blob:")) { const b = blobs.get(href); if (!b) return false; send(b, name); return true; }
    if (!href.startsWith("data:")) return false;
    const i = href.indexOf(","), head = href.slice(5, i), body = href.slice(i + 1);
    try { A.saveBase64(/;base64/i.test(head) ? body.replace(/\s/g, "") : btoa(unescape(encodeURIComponent(decodeURIComponent(body)))), head.split(";")[0] || "application/octet-stream", name); } catch (e) { A.failed(String(e?.message || e)); }
    return true;
  };
  const click = HTMLAnchorElement.prototype.click;
  HTMLAnchorElement.prototype.click = function () { if (this.hasAttribute("download") && save(this)) return; return click.call(this); };
  document.addEventListener("click", e => { const a = e.target.closest?.("a[download]"); if (a && save(a)) e.preventDefault(); }, true);
}

async function init() {
  const css = document.createElement("link"); css.rel = "stylesheet"; css.href = "/native-bridge.css?v=5"; document.head.append(css);
  appNav(); contextMenu(); navKeys(); unsavedGuard(); findBar(); desktopUpdates(); /* Sayfa kendiliğinden yenilenmez; mobil/tablette yalnız en üstte bilinçli aşağı çekişle ya da menüdeki "Yenile" ile. */ pullToRefresh(); edgeSwipeBack(); androidApp();
  if (!native && !desktop && "serviceWorker" in navigator && isSecureContext) navigator.serviceWorker.register("/vetzimo-sw.js", {scope: "/", updateViaCache: "none"}).catch(() => {});
  offlineBanner();
  keepSession();
  try { await load(); } catch (e) { if (e?.status === 401 || e?.status === 403) await restoreSession(); return; } // giriş yapılmamış: uygulamada oturumu geri yükle
  try { sessionStorage.removeItem("vz-restore-tried"); } catch {}
  ensureRestoreKey();
  document.documentElement.dataset.platform = platform;
  // Bildirimden açıldıysa (servis çalışanı ?vzn=..&vzm=.. ekler)
  const q = new URLSearchParams(location.search);
  if (q.get("vzn") || q.get("vzm")) { const id = q.get("vzn"), m = q.get("vzm"); history.replaceState(null, "", location.pathname + location.hash); if (id) call("/api/app/notifications", {action: "read", ids: [Number(id)]}).catch(() => {}); if (m && m !== cfg.scope && cfg.role !== "center") { try { await call("/api/identity/select", {membershipId: m}); location.reload(); return; } catch {} } }
  navigator.serviceWorker?.addEventListener?.("message", e => { if (e.data?.type === "vz-open") open(e.data); if (e.data?.type === "vz-resubscribe") registerWeb(false).catch(() => {}); });
  // İzin daha önce verildiyse sessizce yeniden kayıt (anahtar yenilenmiş olabilir); verilmediyse soru sorulmaz.
  // Uygulama izinlerinde bildirim kapatıldıysa bu cihaz kaydedilmez ve sunucudaki kaydı devre dışı bırakılır.
  const pushOff = allowed("notify") === false;
  if (pushOff) call("/api/app/device", {action: "mute"}).catch(() => {});
  if (native) { if (!pushOff) registerNative(false).catch(() => {}); }
  else if (desktop) { if (!pushOff) call("/api/app/device", {platform, provider: "desktop", ...deviceInfo()}).catch(() => {}); desktop.onOpen?.(open); desktopPoll(); setInterval(() => document.hidden || desktopPoll(), 30000); }
  else if (!pushOff && "Notification" in window && Notification.permission === "granted") registerWeb(false).catch(() => {});
  refreshBadge(cfg.badge);
  setInterval(() => document.hidden || scopeNoticed || refreshBadge(), 60000);
  document.addEventListener("visibilitychange", () => { if (document.hidden) hiddenAt = Date.now(); else { refreshBadge(); if (hiddenAt && Date.now() - hiddenAt > 300000) biometricGate(); } });
  if (native) { P("App")?.addListener?.("appUrlOpen", e => { try { const u = new URL(e.url); open({href: u.searchParams.get("href") || u.pathname}); } catch {} }); biometricGate(); }
  checkRelease();
  // İzinler uygulamanın ilk açılışında izin ekranında (app-permissions.js) sorulur. Seçim sonradan değişirse:
  document.addEventListener("vz-permissions", e => {
    if (e.detail?.notify === false) { call("/api/app/device", {action: "mute"}).catch(() => {}); return; }
    if (native) registerNative(false).catch(() => {});
    else if (desktop) call("/api/app/device", {platform, provider: "desktop", ...deviceInfo()}).catch(() => {});
    else if ("Notification" in window && Notification.permission === "granted") registerWeb(false).catch(() => {});
  });
}

window.VetZimoNative = {platform, native, desktop: !!desktop, confirmLeave, enablePush, permissionState, setSound, refreshBadge, setBiometric, biometricOn, open};
window.vzEnablePush = enablePush;
init();
