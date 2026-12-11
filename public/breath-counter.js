// Uykuda solunum sayacı penceresi (hasta sahibi ve klinik). İki yol: kamerayla otomatik sayım (görüntü cihazdan
// çıkmaz, kaydedilmez) veya her nefeste ekrana dokunarak sayım. Sonuç yalnız sayı olarak forma yazılır.
import {blockMeans, estimateRate, interpret} from "./breath-core.js?v=1";

const SECONDS = 30, W = 64, H = 48;
const CSS = `
.bc-dlg{width:min(520px,calc(100vw - 16px));max-height:calc(100dvh - 16px);padding:0;border:1px solid var(--line,#d9dce3);border-radius:18px;background:var(--paper,#fff);color:var(--ink,#1d2230);box-shadow:0 24px 60px rgba(0,0,0,.28);overflow:auto}
.bc-dlg::backdrop{background:rgba(10,14,25,.55)}
.bc-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 16px;border-bottom:1px solid var(--line,#d9dce3)}
.bc-head h2{margin:0;font-size:1.1rem}
.bc-body{display:grid;gap:12px;padding:14px 16px 16px;min-width:0}
.bc-body>*{min-width:0;max-width:100%}
.bc-note{margin:0;color:var(--muted,#5b6475);font-size:.9rem;line-height:1.5}
.bc-modes{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}
.bc-mode{display:grid;gap:4px;text-align:start;padding:12px;border:1px solid var(--line,#d9dce3);border-radius:14px;background:transparent;color:inherit;font:inherit;cursor:pointer}
.bc-mode strong{font-size:1rem}.bc-mode span{color:var(--muted,#5b6475);font-size:.86rem;line-height:1.4}
.bc-mode:hover,.bc-mode:focus-visible{border-color:var(--accent,var(--owner-accent,#6d4aff));outline:none}
.bc-stage{position:relative;border-radius:14px;overflow:hidden;background:#000;aspect-ratio:4/3;max-height:46dvh}
.bc-stage video{width:100%;height:100%;object-fit:cover;display:block}
.bc-ring{position:absolute;inset-inline-end:10px;top:10px;min-width:58px;padding:6px 10px;border-radius:999px;background:rgba(0,0,0,.6);color:#fff;font-weight:700;text-align:center;font-variant-numeric:tabular-nums}
.bc-wave{width:100%;height:54px;display:block;border:1px solid var(--line,#d9dce3);border-radius:10px}
.bc-bar{height:6px;border-radius:99px;background:var(--line,#d9dce3);overflow:hidden}.bc-bar i{display:block;height:100%;width:0;background:var(--accent,var(--owner-accent,#6d4aff));transition:width .25s linear}
.bc-tap{justify-self:center;width:min(220px,60vw);aspect-ratio:1;border-radius:50%;border:0;background:var(--accent,var(--owner-accent,#6d4aff));color:#fff;font:inherit;font-size:1.25rem;font-weight:700;cursor:pointer;touch-action:manipulation;user-select:none;-webkit-user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.2)}
.bc-tap:active{transform:scale(.97)}
.bc-count{text-align:center;font-size:2rem;font-weight:800;font-variant-numeric:tabular-nums}
.bc-result{display:grid;gap:6px;justify-items:center;text-align:center;padding:14px;border-radius:14px;border:1px solid var(--line,#d9dce3)}
.bc-result b{font-size:2.6rem;line-height:1;font-variant-numeric:tabular-nums}
.bc-result.is-urgent{border-color:#d92d20;background:rgba(217,45,32,.08)}.bc-result.is-soon{border-color:#dc6803;background:rgba(220,104,3,.08)}.bc-result.is-routine{border-color:#12b76a;background:rgba(18,183,106,.08)}
.bc-btns{display:flex;flex-wrap:wrap;gap:8px}
.bc-btns button,.bc-x{min-height:40px;padding:8px 14px;border-radius:12px;border:1px solid var(--line,#d9dce3);background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer}
.bc-btns .is-primary{background:var(--accent,var(--owner-accent,#6d4aff));border-color:transparent;color:#fff}
.bc-x{min-width:40px;padding:0}
.bc-err{color:#d92d20}
@media (prefers-reduced-motion:reduce){.bc-bar i{transition:none}}
`;

function el(tag, text = "", cls = "") { const n = document.createElement(tag); if (text) n.textContent = text; if (cls) n.className = cls; return n; }
function btn(text, cls = "") { const b = el("button", text, cls); b.type = "button"; return b; }

/**
 * @param {{onResult:(bpm:number, meta:{method:string, quality:string})=>void, title?:string, pet?:string}} options
 */
export function openBreathCounter({onResult, title = "Uykuda solunum sayımı", pet = ""} = {}) {
  if (!document.getElementById("bc-style")) { const s = el("style"); s.id = "bc-style"; s.textContent = CSS; document.head.append(s); }
  const dlg = el("dialog", "", "bc-dlg");
  if (/^(fa|ar|he|ur)\b/i.test(document.documentElement.lang || "")) dlg.dir = "rtl";
  dlg.setAttribute("aria-labelledby", "bc-title");
  const head = el("header", "", "bc-head"), h = el("h2", title); h.id = "bc-title";
  const close = btn("×", "bc-x"); close.setAttribute("aria-label", "Kapat");
  head.append(h, close);
  const body = el("div", "", "bc-body");
  dlg.append(head, body);
  document.body.append(dlg);
  let stream = null, raf = 0, timer = 0, lock = null, alive = true;
  const stop = () => {
    cancelAnimationFrame(raf); clearInterval(timer); raf = timer = 0;
    stream?.getTracks().forEach(t => t.stop()); stream = null;
    lock?.release?.().catch(() => {}); lock = null;
  };
  const finish = () => { if (!alive) return; alive = false; stop(); document.removeEventListener("visibilitychange", onHide); dlg.close(); dlg.remove(); };
  const onHide = () => { if (document.hidden && (stream || timer)) { stop(); intro("Ölçüm sırasında ekrandan çıkıldı; ölçüm durduruldu. Yeniden başlatın."); } };
  document.addEventListener("visibilitychange", onHide);
  close.addEventListener("click", finish);
  dlg.addEventListener("cancel", e => { e.preventDefault(); finish(); });
  const wake = async () => { try { lock = await navigator.wakeLock?.request("screen"); } catch { lock = null; } };

  function intro(message = "") {
    stop();
    const note = el("p", "Hayvanınız uyurken veya sakin yatarken ölçün. Nefes alıp vermenin bir tamamı bir nefes sayılır. 30 saniye sürer.", "bc-note");
    const modes = el("div", "", "bc-modes");
    const cam = btn("", "bc-mode"); cam.append(el("strong", "Kamerayla otomatik say"), el("span", "Telefonu bir yere dayayıp göğüs ve karın bölgesini 50–100 cm uzaktan görüntüleyin. Görüntü kaydedilmez, cihazdan çıkmaz."));
    const tap = btn("", "bc-mode"); tap.append(el("strong", "Dokunarak say"), el("span", "Her nefeste büyük düğmeye bir kez dokunun. En güvenilir yoldur."));
    modes.append(cam, tap);
    body.replaceChildren(...(pet ? [el("p", pet, "bc-note")] : []), note, modes);
    if (message) { const m = el("p", message, "bc-note bc-err"); m.setAttribute("role", "alert"); body.append(m); }
    const camOk = !!navigator.mediaDevices?.getUserMedia && window.isSecureContext;
    if (!camOk) { cam.disabled = true; cam.lastChild.textContent = "Bu tarayıcıda kamera kullanılamıyor; dokunarak sayın."; }
    cam.addEventListener("click", camera);
    tap.addEventListener("click", tapping);
    (camOk ? cam : tap).focus();
  }

  async function camera() {
    if (window.vzPermissions && !window.vzPermissions.gate("camera")) return intro("Kamera izni kapalı. Uygulama izinlerinden kamerayı açın veya dokunarak sayın.");
    try {
      stream = await navigator.mediaDevices.getUserMedia({audio: false, video: {facingMode: {ideal: "environment"}, width: {ideal: 320}, height: {ideal: 240}, frameRate: {ideal: 15, max: 30}}});
    } catch (e) {
      return intro(e?.name === "NotAllowedError" ? "Kamera izni verilmedi. Tarayıcı ayarlarından bu siteye kamera izni verin veya dokunarak sayın." : "Kamera açılamadı. Dokunarak sayabilirsiniz.");
    }
    if (!alive) return stop();
    const video = el("video"); video.muted = true; video.playsInline = true; video.setAttribute("playsinline", ""); video.srcObject = stream;
    const stage = el("div", "", "bc-stage"), ring = el("span", String(SECONDS), "bc-ring");
    ring.setAttribute("aria-hidden", "true");
    stage.append(video, ring);
    const wave = el("canvas", "", "bc-wave"); wave.width = 480; wave.height = 54; wave.setAttribute("aria-hidden", "true"); wave.hidden = true;
    const bar = el("div", "", "bc-bar"), fill = el("i"); bar.append(fill);
    const status = el("p", "Hazırlanıyor… Telefonu sabit tutun.", "bc-note"); status.setAttribute("role", "status");
    const btns = el("div", "", "bc-btns"), cancel = btn("Vazgeç"); btns.append(cancel);
    cancel.addEventListener("click", () => intro());
    body.replaceChildren(stage, bar, wave, status, btns);
    try { await video.play(); } catch { /* otomatik oynatma engeli: kareler yine okunur */ }
    await wake();
    const canvas = document.createElement("canvas"); canvas.width = W; canvas.height = H;
    const ctx = canvas.getContext("2d", {willReadFrequently: true});
    const frames = []; const warm = performance.now() + 1500; let start = 0, last = 0, lastDraw = 0;
    const tick = now => {
      if (!stream) return;
      raf = requestAnimationFrame(tick);
      if (now - last < 60 || video.readyState < 2) return; // ~15 kare/sn yeter; pil ve işlemci korunur
      last = now;
      if (now < warm) return; // otomatik pozlama otursun
      if (!start) { start = now; status.textContent = "Ölçülüyor… Telefonu ve hayvanı rahatsız etmeyin."; }
      ctx.drawImage(video, 0, 0, W, H);
      const {blocks, mean} = blockMeans(ctx.getImageData(0, 0, W, H).data, W, H);
      frames.push({t: (now - start) / 1000, blocks, mean});
      const left = Math.max(0, SECONDS - (now - start) / 1000);
      ring.textContent = String(Math.ceil(left));
      fill.style.width = (100 - left / SECONDS * 100).toFixed(1) + "%";
      if (now - lastDraw > 2500 && frames.length > 60) { lastDraw = now; draw(wave, estimateRate(frames).wave); }
      if (left <= 0) {
        stop();
        const r = estimateRate(frames); r.frames = frames.length;
        result(r.quality === "poor" ? null : r.bpm, "camera", r);
      }
    };
    raf = requestAnimationFrame(tick);
  }

  function tapping() {
    stop();
    const count = el("div", "0", "bc-count"); count.setAttribute("aria-live", "polite");
    const bar = el("div", "", "bc-bar"), fill = el("i"); bar.append(fill);
    const big = btn("Nefes", "bc-tap");
    const status = el("p", "İlk nefeste dokunduğunuzda 30 saniyelik süre başlar.", "bc-note"); status.setAttribute("role", "status");
    const btns = el("div", "", "bc-btns"), done = btn("Erken bitir"), cancel = btn("Vazgeç"); done.disabled = true; btns.append(done, cancel);
    body.replaceChildren(count, bar, big, status, btns);
    big.focus();
    let n = 0, t0 = 0;
    const end = () => {
      const secs = (performance.now() - t0) / 1000;
      clearInterval(timer); timer = 0; lock?.release?.().catch(() => {}); lock = null;
      if (secs < 15 || n < 2) return result(null, "tap", {seconds: Math.round(secs)});
      result(Math.round(n / Math.min(secs, SECONDS) * 60), "tap", {quality: "good", seconds: Math.round(Math.min(secs, SECONDS))});
    };
    big.addEventListener("pointerdown", e => {
      e.preventDefault();
      if (!t0) {
        t0 = performance.now(); void wake(); done.disabled = false;
        timer = setInterval(() => {
          const left = Math.max(0, SECONDS - (performance.now() - t0) / 1000);
          fill.style.width = (100 - left / SECONDS * 100).toFixed(1) + "%";
          status.textContent = Math.ceil(left) + " sn";
          if (left <= 0) end();
        }, 200);
      }
      n++; count.textContent = String(n);
      navigator.vibrate?.(12);
    });
    big.addEventListener("keydown", e => { if (e.key === " " || e.key === "Enter") { e.preventDefault(); big.dispatchEvent(new PointerEvent("pointerdown")); } });
    done.addEventListener("click", end);
    cancel.addEventListener("click", () => intro());
  }

  function result(bpm, method, meta = {}) {
    const box = el("div", "", "bc-result");
    box.dataset.quality = meta.quality || ""; box.dataset.confidence = String(meta.confidence ?? ""); box.dataset.raw = String(meta.bpm ?? ""); box.dataset.frames = String(meta.frames ?? "");
    const btns = el("div", "", "bc-btns");
    const again = btn("Tekrar ölç"), other = btn(method === "camera" ? "Dokunarak say" : "Kamerayla say");
    again.addEventListener("click", method === "camera" ? camera : tapping);
    other.addEventListener("click", method === "camera" ? tapping : camera);
    if (!bpm) {
      box.append(el("strong", "Güvenilir bir sayım yapılamadı."),
        el("p", method === "camera"
          ? (meta.moved > 0.12 ? "Görüntüde fazla hareket vardı. Telefonu bir yere dayayın ve hayvan uyurken tekrar deneyin." : "Nefes hareketi net seçilemedi. Işığı açın, göğüs-karın bölgesini kadraja alın veya dokunarak sayın.")
          : "Sayım için en az 15 saniye ve birkaç nefes gerekir.", "bc-note"));
      btns.append(again, other);
      body.replaceChildren(box, btns);
      return;
    }
    const info = interpret(bpm);
    box.classList.add("is-" + info.level);
    const unit = el("span", "nefes/dk");
    box.append(el("b", String(bpm)), unit, el("strong", info.text));
    const meth = el("p", method === "camera" ? (meta.quality === "good" ? "Kamerayla ölçüldü · güvenilirlik iyi" : "Kamerayla ölçüldü · güvenilirlik orta; dokunarak doğrulamanız önerilir") : "Dokunarak sayıldı", "bc-note");
    const note = el("p", "Eşikler kedi ve köpekler içindir. Bu bir ön değerlendirmedir, tanı değildir; şüphede kliniğinizi arayın.", "bc-note");
    const use = btn("Bu değeri kullan", "is-primary");
    use.addEventListener("click", () => { try { onResult?.(bpm, {method, quality: meta.quality || "good"}); } finally { finish(); } });
    btns.append(use, again, other);
    body.replaceChildren(box, meth, note, btns);
    use.focus();
  }

  function draw(canvas, wave) {
    const g = canvas.getContext("2d"); if (!g || !wave.length) return; canvas.hidden = false;
    const cs = getComputedStyle(dlg), col = cs.getPropertyValue("--accent").trim() || cs.getPropertyValue("--owner-accent").trim() || "#6d4aff";
    g.clearRect(0, 0, canvas.width, canvas.height); g.lineWidth = 2; g.strokeStyle = col; g.beginPath();
    wave.forEach((v, i) => { const x = i / (wave.length - 1 || 1) * canvas.width, y = canvas.height / 2 - v * (canvas.height / 2 - 4); i ? g.lineTo(x, y) : g.moveTo(x, y); });
    g.stroke();
  }

  dlg.showModal();
  intro();
  return {close: finish};
}

/** Bir sayı alanının yanına "Telefonla say" düğmesi ekler; sonuç alana yazılır ve input olayı tetiklenir. */
export function attachBreathButton(input, {pet = ""} = {}) {
  if (!input || input.dataset.breath) return null;
  input.dataset.breath = "1";
  const b = btn("Telefonla say", "button small ghost bc-open");
  b.addEventListener("click", () => openBreathCounter({pet, onResult: bpm => {
    input.value = String(bpm);
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
  }}));
  input.insertAdjacentElement("afterend", b);
  return b;
}
