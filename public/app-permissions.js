// VetZimo uygulama izinleri: Android/iOS (Capacitor), Windows/macOS (Electron) ve ana ekrana eklenen uygulamada
// ilk açılışta tüm izinler işaretli olarak listelenir; kullanıcı istemediklerini kaldırır, onaylayınca yalnız
// seçilenler işletim sisteminden istenir. Seçim cihazda saklanır ve uygulama yalnız izin verilen özellikleri kullanır.
// Sonradan Hesap Ayarları › Bildirimler › "Uygulama izinleri" bölümünden değiştirilebilir.
const KEY = "vz-perm-v1";
const cap = window.Capacitor;
const native = !!cap?.isNativePlatform?.();
const desktop = !!window.vetzimoDesktop;
const platform = native ? cap.getPlatform() : desktop ? "desktop" : "web";
const P = n => native ? cap.Plugins?.[n] : null;
const tr = s => (window.vzT ? window.vzT(s) : s);
const esc = v => String(v ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));

const ALL = [
  {k: "notify", i: "🔔", t: "Bildirimler", d: "Randevu, aşı hatırlatması, iş takibi ve mesajlar anında gelsin."},
  {k: "location", i: "📍", t: "Konum", d: "Evde hizmette yola çıkınca tahmini varış süresi hasta sahibine gitsin; hava durumu bölgenize göre gösterilsin."},
  {k: "camera", i: "📷", t: "Kamera", d: "Barkod ve ilaç karekodu okutma, hasta ve belge fotoğrafı çekme."},
  {k: "mic", i: "🎙️", t: "Mikrofon", d: "Bas Konuş ile sesli komut ve muayene dikte etme; yalnız düğmeye bastığınızda kullanılır."},
  {k: "photos", i: "🖼️", t: "Fotoğraflar ve dosyalar", d: "Galeriden fotoğraf ve belge seçip hasta dosyasına ekleme.", only: ["android", "ios"]},
];
const items = () => ALL.filter(x => !x.only || x.only.includes(platform));

function read() { try { return JSON.parse(localStorage.getItem(KEY) || "null"); } catch { return null; } }
function write(v) { try { localStorage.setItem(KEY, JSON.stringify(v)); } catch {} }

// Seçim yapılmadıysa (eski kurulum, tarayıcı) önceki davranış sürer: undefined döner, özellik kendi izin sorusunu sorar.
export function allowed(kind) { const c = read(); return c && kind in c.on ? !!c.on[kind] : undefined; }
export function decided() { return !!read(); }
// Ayarlardan tek bir izin açılınca/kapatılınca (ör. "Bildirimleri aç") seçim güncellenir.
export function set(kind, value) {
  const c = read() || {on: {}, got: {}, platform};
  c.on[kind] = !!value; c.at = Date.now(); write(c);
  document.dispatchEvent(new CustomEvent("vz-permissions", {detail: c.on}));
}

const ask = {
  // Giriş öncesi de çalışır: yalnız işletim sistemi izni alınır; cihaz kaydı oturum açılınca native-bridge'de yapılır.
  async notify() {
    if (desktop) return true;
    const Push = P("PushNotifications");
    if (Push?.requestPermissions) { const r = await Push.requestPermissions().catch(() => null); try { localStorage.setItem("vz-push-perm", r?.receive === "granted" ? "granted" : r?.receive === "denied" ? "denied" : "prompt"); } catch {} return r?.receive === "granted"; }
    if (!("Notification" in window)) return false;
    if (Notification.permission !== "default") return Notification.permission === "granted";
    return (await Notification.requestPermission()) === "granted";
  },
  async location() {
    const G = P("Geolocation");
    if (G?.requestPermissions) { const r = await G.requestPermissions({permissions: ["location"]}).catch(() => null); return r?.location === "granted"; }
    if (!navigator.geolocation) return false;
    return new Promise(res => navigator.geolocation.getCurrentPosition(() => res(true), () => res(false), {maximumAge: 600000, timeout: 20000}));
  },
  async camera() {
    const C = P("Camera");
    if (C?.requestPermissions) { const r = await C.requestPermissions({permissions: ["camera"]}).catch(() => null); if (r?.camera !== "granted") return false; }
    return media({video: true});
  },
  mic: () => media({audio: true}),
  async photos() {
    const C = P("Camera");
    if (!C?.requestPermissions) return true;
    const r = await C.requestPermissions({permissions: ["photos"]}).catch(() => null);
    return ["granted", "limited"].includes(r?.photos);
  },
};
async function media(c) {
  if (!navigator.mediaDevices?.getUserMedia) return false;
  try { const s = await navigator.mediaDevices.getUserMedia(c); s.getTracks().forEach(t => t.stop()); return true; } catch { return false; }
}

let open = null;
export function show({first = false} = {}) {
  if (open) return open;
  const prev = read()?.on || {}, prevGot = read()?.got || {};
  const list = items();
  const box = document.createElement("div");
  box.className = "vzp-wrap";
  if (/^(fa|ar|he|ur)\b/i.test(document.documentElement.lang)) box.dir = "rtl"; // Farsça vb. sağdan sola
  box.innerHTML = `<style>
.vzp-wrap{position:fixed;inset:0;z-index:2147483000;display:grid;place-items:center;padding:max(16px,env(safe-area-inset-top)) max(16px,env(safe-area-inset-right)) max(16px,env(safe-area-inset-bottom)) max(16px,env(safe-area-inset-left));background:rgba(15,10,40,.55);backdrop-filter:blur(4px)}
.vzp{width:min(480px,100%);max-height:100%;overflow:auto;background:var(--surface,#fff);color:var(--ink,#1d1b2c);border-radius:20px;box-shadow:0 24px 60px rgba(0,0,0,.35);padding:22px 20px 18px;font:15px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}
.vzp h2{margin:0 0 4px;font-size:1.2rem}.vzp>p{margin:0 0 14px;opacity:.75;font-size:.92rem}
.vzp label{display:grid;grid-template-columns:28px minmax(0,1fr) 26px;gap:12px;align-items:center;padding:12px;border:1.5px solid rgba(106,61,240,.18);border-radius:14px;margin-bottom:8px;cursor:pointer}
.vzp label:has(input:checked){border-color:#6a3df0;background:rgba(106,61,240,.06)}
.vzp .ic{font-size:1.4rem;line-height:1}.vzp b{display:block}.vzp small{display:block;opacity:.72;font-size:.82rem}
.vzp input{width:24px;height:24px;min-width:24px;accent-color:#6a3df0;margin:0}.vzp small.st:empty{display:none}.vzp label small.st{margin-top:4px}
.vzp .row{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;position:sticky;bottom:-18px;padding:8px 0 4px;background:var(--surface,#fff)}.vzp button{flex:1 1 160px;min-height:46px;border-radius:12px;border:1.5px solid rgba(106,61,240,.3);background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer}
.vzp button.go{background:linear-gradient(135deg,#6a3df0,#c13cf0);border:0;color:#fff}.vzp button:disabled{opacity:.6}
.vzp .st{min-height:1.2em;margin:10px 0 0;font-size:.85rem;opacity:.8}.vzp .ok{color:#15803d}.vzp .no{color:#b45309}
@media (prefers-color-scheme:dark){.vzp{background:var(--surface,#1c1830);color:var(--ink,#f1eefc)}}
:root[data-clinic-palette=nebula] .vzp{background:#1c1830;color:#f1eefc}:root[data-clinic-palette=nebula] .vzp .row{background:#1c1830}
@media (prefers-color-scheme:dark){.vzp .row{background:var(--surface,#1c1830)}}
</style><div class="vzp" role="dialog" aria-modal="true" aria-labelledby="vzpT">
<h2 id="vzpT">${esc(tr("Uygulama izinleri"))}</h2>
<p>${esc(tr(first ? "VetZimo'nun tam çalışması için aşağıdaki izinler işaretli geldi. İstemediklerinizin işaretini kaldırın; yalnız onayladıklarınız istenir ve kullanılır." : "İzinleri açıp kapatabilirsiniz. Kapattığınız özellik bu cihazda kullanılmaz."))}</p>
<form>${list.map(x => `<label><span class="ic" aria-hidden="true">${x.i}</span><span><b>${esc(tr(x.t))}</b><small>${esc(tr(x.d))}</small><small class="st" data-st="${x.k}"></small></span><input type="checkbox" name="${x.k}" ${first || prev[x.k] !== false ? "checked" : ""}></label>`).join("")}
<div class="row"><button type="button" data-all>${esc(tr("Hepsini kaldır"))}</button><button type="submit" class="go">${esc(tr("Onayla ve devam et"))}</button></div></form>
<p class="st" role="status" aria-live="polite"></p></div>`;
  document.body.append(box);
  const form = box.querySelector("form"), msg = box.querySelector("p.st"), go = form.querySelector(".go"), all = form.querySelector("[data-all]");
  const sync = () => { const any = [...form.elements].some(e => e.type === "checkbox" && e.checked); all.textContent = tr(any ? "Hepsini kaldır" : "Hepsini seç"); };
  form.addEventListener("change", sync); sync();
  all.addEventListener("click", () => { const any = [...form.elements].some(e => e.type === "checkbox" && e.checked); form.querySelectorAll("input[type=checkbox]").forEach(i => { i.checked = !any; }); sync(); });
  open = new Promise(done => {
    form.addEventListener("submit", async e => {
      e.preventDefault(); go.disabled = all.disabled = true;
      const on = {}, got = {};
      for (const x of list) on[x.k] = form.elements[x.k].checked;
      write({on, at: Date.now(), platform}); // önce seçim kaydedilir: istenmeyen izin hiçbir yerde sorulmaz
      for (const x of list) {
        if (!on[x.k]) continue;
        if (prev[x.k] && prevGot[x.k]) { got[x.k] = true; continue; } // zaten verilmiş izin tekrar sorulmaz
        const st = box.querySelector(`[data-st="${x.k}"]`);
        st.textContent = tr("İzin isteniyor…"); st.className = "st";
        let ok = false; try { ok = await ask[x.k](); } catch {}
        got[x.k] = ok; st.textContent = tr(ok ? "İzin verildi" : "Cihaz izni verilmedi; telefon ayarlarından açabilirsiniz."); st.className = "st " + (ok ? "ok" : "no");
      }
      write({on, got, at: Date.now(), platform});
      msg.textContent = tr("İzin tercihleriniz kaydedildi.");
      setTimeout(() => { box.remove(); open = null; done(on); }, Object.keys(got).length ? 900 : 150);
      document.dispatchEvent(new CustomEvent("vz-permissions", {detail: on}));
    });
  });
  setTimeout(() => go.focus({preventScroll: true}), 50);
  return open;
}

// Kapalı bir izin gereken özellik açılınca: kısa açıklama + "İzinleri düzenle".
export function blocked(kind) {
  const x = ALL.find(i => i.k === kind);
  return tr("Bu cihazda izin kapalı") + ": " + tr(x?.t || kind) + ". " + tr("Hesap Ayarları › Bildirimler › Uygulama izinleri bölümünden açabilirsiniz.");
}

// Özellik izni kullanmadan önce sorar: kapalıysa kullanıcıya bilgi + "İzinleri düzenle" gösterilir ve false döner.
// Seçim hiç yapılmadıysa (tarayıcı) true döner; özellik eskisi gibi kendi izin sorusunu sorar.
export function gate(kind) {
  if (allowed(kind) !== false) return true;
  document.querySelector(".vzp-note")?.remove();
  const n = document.createElement("div");
  n.className = "vzp-note"; if (/^(fa|ar|he|ur)\b/i.test(document.documentElement.lang)) n.dir = "rtl"; n.setAttribute("role", "alertdialog"); n.setAttribute("aria-live", "assertive");
  n.innerHTML = `<style>.vzp-note{position:fixed;left:50%;bottom:max(18px,env(safe-area-inset-bottom));transform:translateX(-50%);z-index:2147483001;width:min(440px,calc(100% - 32px));background:var(--surface,#fff);color:var(--ink,#1d1b2c);border:1.5px solid rgba(106,61,240,.35);border-radius:16px;box-shadow:0 18px 44px rgba(0,0,0,.3);padding:14px 16px;font:14px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}
.vzp-note p{margin:0 0 10px}.vzp-note div{display:flex;gap:8px;flex-wrap:wrap}.vzp-note button{flex:1 1 140px;min-height:42px;border-radius:11px;border:1.5px solid rgba(106,61,240,.3);background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer}.vzp-note button.go{background:linear-gradient(135deg,#6a3df0,#c13cf0);border:0;color:#fff}
@media (prefers-color-scheme:dark){.vzp-note{background:var(--surface,#1c1830);color:var(--ink,#f1eefc)}}:root[data-clinic-palette=nebula] .vzp-note{background:#1c1830;color:#f1eefc}</style>
<p></p><div><button type="button" class="go" data-edit-perm>${esc(tr("İzinleri düzenle"))}</button><button type="button" data-close-perm>${esc(tr("Kapat"))}</button></div>`;
  // Ayrı parçalar: sayfa çevirmeni (ui-copy.js) her cümleyi tek tek çevirebilsin.
  const x = ALL.find(i => i.k === kind), p = n.querySelector("p");
  for (const [t, c] of [[tr("Bu cihazda izin kapalı"), "b"], [": ", ""], [tr(x?.t || kind), "b"], [". ", ""], [tr("Hesap Ayarları › Bildirimler › Uygulama izinleri bölümünden açabilirsiniz."), "span"]])
    p.append(c ? Object.assign(document.createElement(c), {textContent: t}) : t);
  n.querySelector("[data-close-perm]").onclick = () => n.remove();
  n.querySelector("[data-edit-perm]").onclick = () => { n.remove(); show(); };
  document.body.append(n);
  setTimeout(() => n.querySelector(".go")?.focus({preventScroll: true}), 30);
  setTimeout(() => n.remove(), 15000);
  return false;
}

window.vzPermissions = {allowed, decided, show, blocked, gate, set, items: () => items().map(x => ({...x, on: allowed(x.k)}))};

// Uygulama (Android/iOS/masaüstü/ana ekran) ilk açıldığında bir kez gösterilir; normal tarayıcıda kendiliğinden açılmaz.
const app = native || desktop || matchMedia("(display-mode: standalone)").matches || navigator.standalone === true;
if (app && !decided()) {
  const start = () => setTimeout(() => show({first: true}), 600);
  document.readyState === "loading" ? document.addEventListener("DOMContentLoaded", start, {once: true}) : start();
}
