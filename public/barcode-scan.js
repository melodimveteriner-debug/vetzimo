// Barkodlu satış ortak modülü: USB/Bluetooth barkod okuyucu algılama, telefon/tablet kamerasıyla okuma,
// ilaç karekodu (GS1 DataMatrix) içinden GTIN çıkarma ve ürün eşleme. Pet ve büyükbaş ekranları aynı modülü kullanır.
// Kamera: tarayıcının kendi BarcodeDetector'ı (Android Chrome) varsa o, yoksa (iPhone/iPad) sitede barındırılan
// zxing-wasm okuyucusu. Dış sunucuya hiçbir istek yapılmaz.

const ZX = "/vendor/zxing-3.1.7/";
const NATIVE = ["ean_13", "ean_8", "upc_a", "upc_e", "code_128", "code_39", "code_93", "itf", "codabar", "data_matrix", "qr_code"];
const ZXF = ["EAN13", "EAN8", "UPCA", "UPCE", "Code128", "Code39", "Code93", "ITF", "Codabar", "DataMatrix", "QRCode"];

/** Okunan metinden aranacak adaylar: ham değer, GS1 (01) GTIN-14 ve bundan EAN-13 / EAN-8. */
export function candidates(raw) {
  const s = String(raw || "").replace(/^\]([A-Za-z][0-9])/, "").replace(/[\r\n]+$/, "").trim();
  const out = new Set(s ? [s] : []);
  const g = s.replace(/[\x1d␝]/g, "").match(/^(?:\(01\)|01)(\d{14})/);
  const digits = g ? g[1] : /^\d{14}$/.test(s) ? s : "";
  if (digits) {
    out.add(digits);
    const t = digits.replace(/^0+/, "");
    if (t.length <= 13) out.add(t.padStart(13, "0"));
    if (t.length <= 8) out.add(t.padStart(8, "0"));
    if (t.length <= 12) out.add(t.padStart(12, "0"));
  }
  if (/^\d{12}$/.test(s)) out.add("0" + s); // UPC-A → EAN-13
  if (/^0\d{12}$/.test(s)) out.add(s.slice(1)); // EAN-13 → UPC-A
  return [...out];
}

/** Ürün listesinde barkod veya stok koduna tam eşleşeni bulur (büyük/küçük harf duyarsız). */
export function findProduct(list, raw) {
  const c = candidates(raw).map(x => x.toLocaleLowerCase("tr"));
  if (!c.length) return null;
  const eq = v => v != null && v !== "" && c.includes(String(v).trim().toLocaleLowerCase("tr"));
  return list.find(p => eq(p.barcode)) || list.find(p => eq(p.sku)) || null;
}

/** Ürüne kaydedilecek sade barkod: karekoddan GTIN'in EAN-13 hali, diğerlerinde ham değer. */
export function plainCode(raw) {
  const s = String(raw || "").replace(/^\][A-Za-z][0-9]/, "").replace(/[\x1d␝]/g, "").trim();
  const g = s.match(/^(?:\(01\)|01)(\d{14})/);
  if (!g) return s.slice(0, 64);
  return g[1].startsWith("0") ? g[1].slice(1) : g[1];
}

let audio = null;
/** Kısa onay sesi (okuma başarılı: tiz, bulunamadı: pes) ve titreşim. */
export function feedback(ok) {
  try {
    audio ??= new (window.AudioContext || window.webkitAudioContext)();
    const o = audio.createOscillator(), g = audio.createGain();
    o.frequency.value = ok ? 1560 : 330; o.type = "square"; g.gain.value = .05;
    o.connect(g).connect(audio.destination); o.start(); o.stop(audio.currentTime + (ok ? .08 : .22));
  } catch {}
  try { navigator.vibrate?.(ok ? 40 : [80, 60, 80]); } catch {}
}

/**
 * Klavye gibi çalışan USB/Bluetooth barkod okuyucuyu algılar: çok hızlı gelen karakterler + Enter.
 * İmleç başka bir kutudaysa oraya yazılan barkod geri alınır ve onScan'e verilir. Dönen işlev dinlemeyi kapatır.
 * @param {(code:string)=>void} onScan @param {()=>boolean} active @param {{skip?:(el:Element)=>boolean}} [o]
 */
export function wedge(onScan, active, o = {}) {
  // Okuyucular karakterleri ~5-30 ms arayla yollar; insan bu hızda yazamaz.
  // Dördüncü hızlı karakterden itibaren tuşlar odaktaki kutuya yazılmaz; öncekiler Enter.da geri alınır.
  let buf = "", first = 0, last = 0, el = null, val = null, sig = "", held = "", tm = 0;
  const sign = e => e ? [e.tagName, e.type, e.name, e.id, e.dataset?.line].join("|") : "";
  const giveBack = () => {
    // Enter gelmedi: tutulan harfler insan yazımıymış, kutuya geri koy.
    if (!held || !el?.isConnected || !("value" in el)) return;
    try { el.setRangeText(held, el.selectionStart, el.selectionEnd, "end"); } catch { el.value += held; }
    el.dispatchEvent(new Event("input", {bubbles: true}));
  };
  const reset = () => { buf = ""; el = null; val = null; sig = ""; held = ""; };
  const key = e => {
    if (!active()) return;
    // timeStamp = tuşun geldiği an; ağır bir giriş işleyicisi sırayı geciktirse de okuyucu hızı doğru ölçülür.
    const now = e.timeStamp > 0 ? e.timeStamp : performance.now();
    if (e.key === "Enter") {
      const fast = buf.length >= 4 && now - last < 120 && (last - first) / Math.max(1, buf.length - 1) < 40;
      if (fast && !(el && o.skip?.(el))) {
        e.preventDefault(); e.stopImmediatePropagation();
        const t = el?.isConnected ? el : (sign(document.activeElement) === sig ? document.activeElement : null);
        if (t && val != null && "value" in t && t.value !== val) { t.value = val; t.dispatchEvent(new Event("input", {bubbles: true})); }
        const code = buf; reset(); onScan(code);
      } else { giveBack(); reset(); }
      return;
    }
    if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
    if (now - last > 60 || !buf) { giveBack(); reset(); first = now; el = document.activeElement; sig = sign(el); val = el && "value" in el ? el.value : null; }
    else if (!e.repeat && buf.length >= 3 && (now - first) / buf.length < 35 && !(el && o.skip?.(el))) { e.preventDefault(); held += e.key; }
    buf += e.key; last = now;
    clearTimeout(tm); tm = setTimeout(() => { if (performance.now() - last >= 140) { giveBack(); reset(); } }, 150);
  };
  document.addEventListener("keydown", key, true);
  return () => document.removeEventListener("keydown", key, true);
}

let zxing = null;
async function zxRead() {
  zxing ??= import(ZX + "reader/index.js").then(m => {
    m.prepareZXingModule({overrides: {locateFile: (p, pre) => p.endsWith(".wasm") ? ZX + p : pre + p}, fireImmediately: true});
    return m;
  });
  return zxing;
}

// Okuyucu: önce tarayıcının kendi BarcodeDetector'ı (Android Chrome); yoksa, desteklemiyorsa ya da hata verirse
// sitede barındırılan zxing-wasm. Her karede önce çerçevenin içi (barkodun tutulduğu yer) tam çözünürlükte,
// sonra (her 3 karede bir) tüm görüntü taranır: uzaktan tutulan küçük barkodlar da okunur.
async function nativeDetector() {
  if (!("BarcodeDetector" in window)) return null;
  try {
    const sup = await window.BarcodeDetector.getSupportedFormats();
    const f = NATIVE.filter(x => sup.includes(x));
    if (!f.includes("ean_13")) return null;
    const d = new window.BarcodeDetector({formats: f});
    return async src => (await d.detect(src)).map(x => x.rawValue).filter(Boolean);
  } catch { return null; }
}
async function zxDetector() {
  const m = await zxRead();
  await m.getZXingModule?.(); // wasm burada yüklenir: dosya eksikse hata hemen görünür
  const cv = document.createElement("canvas"), g = cv.getContext("2d", {willReadFrequently: true});
  const read = async (src, sx, sy, sw, sh, max) => {
    const s = Math.min(1, max / Math.max(sw, sh));
    cv.width = Math.max(1, Math.round(sw * s)); cv.height = Math.max(1, Math.round(sh * s));
    g.drawImage(src, sx, sy, sw, sh, 0, 0, cv.width, cv.height);
    const r = await m.readBarcodes(g.getImageData(0, 0, cv.width, cv.height), {formats: ZXF, tryHarder: true, tryRotate: true, tryInvert: false, tryDownscale: true, maxNumberOfSymbols: 1});
    return r.filter(x => x.isValid).map(x => x.text);
  };
  let n = 0;
  return async (src, roi) => {
    const w = src.videoWidth || src.width, h = src.videoHeight || src.height;
    if (!w || !h) return [];
    if (roi) { const out = await read(src, roi.x, roi.y, roi.w, roi.h, 1600); if (out.length) return out; }
    return ++n % 3 === 0 || !roi ? read(src, 0, 0, w, h, 1280) : [];
  };
}
async function detector() {
  const nat = await nativeDetector();
  let zx = null, zxFail = null, fails = 0, idle = 0;
  const getZx = async () => { if (zx) return zx; if (zxFail) throw zxFail; try { return zx = await zxDetector(); } catch (e) { zxFail = e; throw e; } };
  if (!nat) await getZx(); // yerleşik okuyucu yoksa zxing şart: yüklenemezse kullanıcıya söylenir
  return async (src, roi) => {
    if (nat && fails < 5) {
      try {
        const r = await nat(src); fails = 0;
        if (r.length) { idle = 0; return r; }
        // Yerleşik okuyucu bazı cihazlarda (eski Android WebView) hiçbir şey bulamaz: 4 sn sonra zxing de devreye girer.
        if (++idle < 30) return [];
      } catch { fails++; }
    }
    try { return await (await getZx())(src, roi); } catch { return []; }
  };
}

/** Görüntüde, ekrandaki çerçeveye denk gelen bölge (video object-fit:cover ile kırpılarak gösterilir). */
function roiOf(video, frame) {
  const vw = video.videoWidth, vh = video.videoHeight, vr = video.getBoundingClientRect(), fr = frame.getBoundingClientRect();
  if (!vw || !vh || !vr.width || !fr.width) return null;
  const sc = Math.max(vr.width / vw, vr.height / vh), ox = (vw * sc - vr.width) / 2, oy = (vh * sc - vr.height) / 2;
  const pad = 0.15; // çerçevenin biraz dışı da taransın
  let x = (fr.left - vr.left + ox) / sc, y = (fr.top - vr.top + oy) / sc, w = fr.width / sc, h = fr.height / sc;
  x -= w * pad; y -= h * pad * 2; w *= 1 + 2 * pad; h *= 1 + 4 * pad;
  x = Math.max(0, x); y = Math.max(0, y); w = Math.min(vw - x, w); h = Math.min(vh - y, h);
  return w > 20 && h > 20 ? {x: Math.round(x), y: Math.round(y), w: Math.round(w), h: Math.round(h)} : null;
}

/** Arka kameralar arasında ana kamerayı seçer (geniş açı / ultra geniş lensler yakına odaklanamaz). */
async function backCamera() {
  try {
    const devs = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === "videoinput");
    if (devs.length < 2 || !devs.some(d => d.label)) return null;
    const back = devs.filter(d => /back|rear|environment|arka|traseira|trasera|arrière|rück/i.test(d.label));
    if (back.length < 2) return null;
    const bad = /ultra|wide|geniş|tele|depth|macro|infrared|ir\b/i;
    return (back.find(d => /camera2 0\b|camera 0\b/i.test(d.label)) || back.find(d => !bad.test(d.label)) || back[0]).deviceId;
  } catch { return null; }
}

const CSS = `.bs-cam{position:fixed;inset:0;z-index:2147483000;background:#0b0d14;color:#fff;display:flex;flex-direction:column;font:15px/1.4 system-ui,sans-serif}
.bs-cam video{flex:1;min-height:0;width:100%;object-fit:cover;background:#000}
.bs-top{display:flex;align-items:center;gap:10px;padding:calc(10px + env(safe-area-inset-top)) 14px 10px;background:rgba(0,0,0,.55);position:absolute;left:0;right:0;top:0;z-index:2}
.bs-top b{flex:1;font-size:16px}.bs-btn{border:0;border-radius:12px;padding:10px 14px;font:inherit;font-weight:700;background:#fff;color:#1d1b3a;cursor:pointer;min-height:44px}
.bs-btn.ghost{background:rgba(255,255,255,.16);color:#fff}
.bs-frame{position:absolute;left:50%;top:46%;width:min(78vw,420px);height:min(42vw,220px);transform:translate(-50%,-50%);border:3px solid rgba(255,255,255,.9);border-radius:18px;box-shadow:0 0 0 100vmax rgba(0,0,0,.35);pointer-events:none}
.bs-frame::after{content:"";position:absolute;left:8%;right:8%;top:50%;height:2px;background:#ff3d71;box-shadow:0 0 12px #ff3d71;animation:bs-l 1.6s ease-in-out infinite}
@keyframes bs-l{0%,100%{transform:translateY(-40px)}50%{transform:translateY(40px)}}
.bs-frame.ok{border-color:#38d39f}.bs-frame.no{border-color:#ffb020}
.bs-bottom{position:absolute;left:0;right:0;bottom:0;padding:12px 14px calc(14px + env(safe-area-inset-bottom));background:linear-gradient(transparent,rgba(0,0,0,.8) 30%);display:grid;gap:8px}
.bs-msg{min-height:22px;font-weight:700;text-align:center}.bs-list{max-height:28vh;overflow:auto;display:grid;gap:4px;margin:0;padding:0;list-style:none}
.bs-list li{display:flex;justify-content:space-between;gap:10px;background:rgba(255,255,255,.1);border-radius:10px;padding:7px 10px}.bs-list li.no{background:rgba(255,176,32,.2)}
.bs-row{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}
@media (prefers-reduced-motion:reduce){.bs-frame::after{animation:none}}`;

/**
 * Tam ekran kamera okuyucu. Her okumada onCode çağrılır; {ok, text} dönerse listeye yazılır.
 * Aynı kod 1,8 sn içinde tekrar okunursa yok sayılır (ürün kamera önünde dururken çift eklenmesin).
 * @param {{title?:string, tr?:(s:string)=>string, continuous?:boolean, onCode:(code:string)=>({ok:boolean,text:string}|Promise<{ok:boolean,text:string}>)}} o
 */
const esc = v => String(v ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));

export async function openCamera(o) {
  const tr = o.tr || (s => s);
  // Uygulama izinlerinde kamera kapatıldıysa açılmaz; kullanıcıya "İzinleri düzenle" gösterilir.
  if (window.vzPermissions && !window.vzPermissions.gate("camera")) { o.onClose?.(); return; }
  if (!navigator.mediaDevices?.getUserMedia) throw new Error(tr("Bu tarayıcı kameraya erişemiyor. Güncel Chrome veya Safari kullanın."));
  if (!document.getElementById("bs-css")) document.head.append(Object.assign(document.createElement("style"), {id: "bs-css", textContent: CSS}));
  const box = document.createElement("div");
  box.className = "bs-cam"; box.setAttribute("role", "dialog"); box.setAttribute("aria-modal", "true");
  box.innerHTML = `<video playsinline muted autoplay></video><div class="bs-frame" aria-hidden="true"></div>
    <div class="bs-top"><b></b><button type="button" class="bs-btn ghost" data-torch hidden>${esc(tr("Fener"))}</button><button type="button" class="bs-btn" data-close>${esc(tr("Bitti"))}</button></div>
    <div class="bs-bottom"><div class="bs-msg" role="status" aria-live="polite"></div><ul class="bs-list"></ul></div>`;
  box.querySelector("b").textContent = tr(o.title || "Kamerayla barkod okut");
  const msg = box.querySelector(".bs-msg"), list = box.querySelector(".bs-list"), frame = box.querySelector(".bs-frame"), video = box.querySelector("video");
  msg.textContent = tr("Kamera açılıyor…");
  document.body.append(box);
  let stream = null, stop = false, seen = new Map(), busy = false;
  const close = () => { stop = true; stream?.getTracks().forEach(t => t.stop()); box.remove(); document.removeEventListener("keydown", onKey, true); o.onClose?.(); };
  const onKey = e => { if (e.key === "Escape") { e.preventDefault(); close(); } };
  document.addEventListener("keydown", onKey, true);
  box.querySelector("[data-close]").onclick = close;
  try {
    const want = {width: {ideal: 1920}, height: {ideal: 1080}};
    stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: "environment"}, ...want}, audio: false});
    // İzin verildikten sonra kamera adları okunabilir: çok kameralı telefonda ana arka kameraya geç.
    const main = await backCamera();
    if (main && stream.getVideoTracks()[0]?.getSettings?.().deviceId !== main) {
      try { const s2 = await navigator.mediaDevices.getUserMedia({video: {deviceId: {exact: main}, ...want}, audio: false}); stream.getTracks().forEach(t => t.stop()); stream = s2; } catch {}
    }
  } catch (e) {
    close();
    throw new Error(e?.name === "NotAllowedError" ? tr("Kamera izni verilmedi. Tarayıcı ayarlarından bu site için kameraya izin verin.") : tr("Kamera açılamadı."));
  }
  if (stop) { stream.getTracks().forEach(t => t.stop()); return; }
  video.srcObject = stream;
  try { await video.play(); } catch {}
  const track = stream.getVideoTracks()[0], caps = track.getCapabilities?.() || {};
  try { if (caps.focusMode?.includes("continuous")) await track.applyConstraints({advanced: [{focusMode: "continuous"}]}); } catch {}
  // Hafif yakınlaştırma: telefon barkoda çok yaklaştırılmadan (netlik kaybolmadan) okunur.
  try { if (caps.zoom && caps.zoom.max >= 1.6) await track.applyConstraints({advanced: [{zoom: Math.max(caps.zoom.min || 1, 1.6)}]}); } catch {}
  if (caps.torch) { const t = box.querySelector("[data-torch]"); let on = false; t.hidden = false; t.onclick = async () => { on = !on; try { await track.applyConstraints({advanced: [{torch: on}]}); } catch {} }; }
  let detect;
  try { detect = await detector(); } catch { msg.textContent = tr("Okuyucu yüklenemedi; sayfayı yenileyip tekrar deneyin."); frame.classList.add("no"); return; }
  msg.textContent = tr("Barkodu veya karekodu çerçeveye getirin.");
  const flash = c => { frame.classList.remove("ok", "no"); frame.classList.add(c); setTimeout(() => frame.classList.remove(c), 700); };
  const loop = async () => {
    if (stop) return;
    if (!busy && video.readyState >= 2) {
      busy = true;
      try {
        const codes = await detect(video, roiOf(video, frame)), now = Date.now();
        for (const code of codes) {
          if (!code || now - (seen.get(code) || 0) < 1800) { seen.set(code, now); continue; }
          seen.set(code, now);
          const r = await o.onCode(code) || {ok: false, text: code};
          feedback(r.ok); flash(r.ok ? "ok" : "no");
          msg.textContent = r.text;
          const li = document.createElement("li"); li.className = r.ok ? "" : "no";
          li.append(Object.assign(document.createElement("span"), {textContent: r.text}), Object.assign(document.createElement("small"), {textContent: new Date().toLocaleTimeString("tr-TR", {hour: "2-digit", minute: "2-digit", second: "2-digit"})}));
          list.prepend(li);
          if (o.continuous === false && r.ok) { setTimeout(close, 350); return; }
          break;
        }
      } catch {}
      busy = false;
    }
    setTimeout(loop, 60);
  };
  loop();
  return {close};
}

/** Dokunmatik cihaz mı (telefon/tablet)? Kamera düğmesini öne çıkarmak için. */
export const touch = () => matchMedia("(pointer:coarse)").matches;
