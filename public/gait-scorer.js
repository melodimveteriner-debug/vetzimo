// Videodan lokomosyon skoru penceresi (büyükbaş). Video telefonda çekilir veya seçilir, kareler yalnız bu cihazda
// küçültülüp işlenir; video yüklenmez, kaydedilmez. Sonuç hekim onayıyla skor alanına yazılır.
import {toGray, analyzeGait, LOCOMOTION} from "./gait-core.js?v=1";

const MAX_SEC = 20, FPS = 12, LONG = 160, LIVE_SEC = 10;
const CSS = `
.gs-dlg{width:min(560px,calc(100vw - 16px));max-height:calc(100dvh - 16px);padding:0;border:1px solid var(--line,#d9dce3);border-radius:18px;background:var(--paper,var(--surface,#fff));color:var(--ink,var(--text,#1d2230));box-shadow:0 24px 60px rgba(0,0,0,.28);overflow:auto}
.gs-dlg::backdrop{background:rgba(10,14,25,.55)}
.gs-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 16px;border-bottom:1px solid var(--line,#d9dce3)}
.gs-head h2{margin:0;font-size:1.1rem}
.gs-body{display:grid;gap:12px;padding:14px 16px 16px;min-width:0}
.gs-body>*{min-width:0;max-width:100%}
.gs-note{margin:0;color:var(--muted,#5b6475);font-size:.9rem;line-height:1.5}
.gs-tips{margin:0;padding-inline-start:1.2em;color:var(--muted,#5b6475);font-size:.88rem;line-height:1.5}
.gs-modes{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px}
.gs-mode{position:relative;display:grid;gap:4px;text-align:start;padding:12px;border:1px solid var(--line,#d9dce3);border-radius:14px;background:transparent;color:inherit;font:inherit;cursor:pointer}
.gs-mode strong{font-size:1rem}.gs-mode span{color:var(--muted,#5b6475);font-size:.86rem;line-height:1.4}
.gs-mode:hover,.gs-mode:focus-within,.gs-mode:focus-visible{border-color:var(--accent,#2f7d5b);outline:none}
.gs-mode input{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%}
.gs-stage{position:relative;border-radius:14px;overflow:hidden;background:#000;aspect-ratio:4/3;max-height:46dvh}
.gs-stage video{width:100%;height:100%;object-fit:contain;display:block}
.gs-ring{position:absolute;inset-inline-end:10px;top:10px;min-width:58px;padding:6px 10px;border-radius:999px;background:rgba(0,0,0,.6);color:#fff;font-weight:700;text-align:center;font-variant-numeric:tabular-nums}
.gs-bar{height:6px;border-radius:99px;background:var(--line,#d9dce3);overflow:hidden}.gs-bar i{display:block;height:100%;width:0;background:var(--accent,#2f7d5b);transition:width .2s linear}
.gs-result{display:grid;gap:6px;justify-items:center;text-align:center;padding:14px;border-radius:14px;border:1px solid var(--line,#d9dce3)}
.gs-result b{font-size:2.6rem;line-height:1;font-variant-numeric:tabular-nums}
.gs-result ul{margin:0;padding:0;list-style:none;display:grid;gap:2px;font-size:.9rem}
.gs-result.s1,.gs-result.s2{border-color:#12b76a;background:rgba(18,183,106,.08)}.gs-result.s3{border-color:#dc6803;background:rgba(220,104,3,.08)}.gs-result.s4,.gs-result.s5{border-color:#d92d20;background:rgba(217,45,32,.08)}
.gs-guide{display:grid;gap:6px;margin:0;padding:0;border:0}
.gs-guide legend{font-weight:700;margin-bottom:4px;padding:0}
.gs-guide label{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;align-items:start;padding:8px 10px;border:1px solid var(--line,#d9dce3);border-radius:12px;cursor:pointer}
.gs-guide label:has(input:checked){border-color:var(--accent,#2f7d5b);box-shadow:inset 0 0 0 1px var(--accent,#2f7d5b)}
.gs-guide input{grid-row:span 2;margin-top:3px}
.gs-guide b{font-size:.95rem}.gs-guide small{color:var(--muted,#5b6475);line-height:1.4}
.gs-btns{display:flex;flex-wrap:wrap;gap:8px}
.gs-btns button,.gs-x{min-height:40px;padding:8px 14px;border-radius:12px;border:1px solid var(--line,#d9dce3);background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer}
.gs-btns .is-primary{background:var(--accent,#2f7d5b);border-color:transparent;color:#fff}
.gs-x{min-width:40px;padding:0}
.gs-err{color:#d92d20}
@media (prefers-reduced-motion:reduce){.gs-bar i{transition:none}}
`;
const WHY = {
  short: "Video çok kısa. Hayvanın en az 3–4 saniye yürüdüğü bir görüntü çekin.",
  shake: "Görüntü sabit değil gibi. Telefonu iki elle sabit tutun veya bir yere dayayın; hayvanı takip etmek için çevirmeyin.",
  notvisible: "Hayvan kadrajda tam görünmedi. Yandan ve tüm gövde kadraja girecek uzaklıktan (5–10 m) çekin.",
  static: "Hayvan yeterince yürümedi. Kadrajın bir ucundan diğerine düz zeminde yürürken çekin.",
};
const QUALITY = {good: "Ölçüm güvenilirliği: iyi", fair: "Ölçüm güvenilirliği: orta", poor: "Ölçüm güvenilirliği: düşük"};

function el(tag, text = "", cls = "") { const n = document.createElement(tag); if (text) n.textContent = text; if (cls) n.className = cls; return n; }
function btn(text, cls = "") { const b = el("button", text, cls); b.type = "button"; return b; }
const wait = ms => new Promise(r => setTimeout(r, ms));

/**
 * @param {{onResult:(score:number, meta:{suggested:number|null, quality:string, features:object})=>void, title?:string, animal?:string, current?:number}} options
 */
export function openGaitScorer({onResult, title = "Videodan topallık değerlendirmesi", animal = "", current = 0} = {}) {
  if (!document.getElementById("gs-style")) { const s = el("style"); s.id = "gs-style"; s.textContent = CSS; document.head.append(s); }
  const dlg = el("dialog", "", "gs-dlg");
  if (/^(fa|ar|he|ur)\b/i.test(document.documentElement.lang || "")) dlg.dir = "rtl";
  dlg.setAttribute("aria-labelledby", "gs-title");
  const head = el("header", "", "gs-head"), h = el("h2", title); h.id = "gs-title";
  const close = btn("×", "gs-x"); close.setAttribute("aria-label", "Kapat");
  head.append(h, close);
  const body = el("div", "", "gs-body");
  dlg.append(head, body);
  document.body.append(dlg);
  let stream = null, url = "", video = null, run = 0, lock = null, alive = true, recTimer = 0;
  const stop = () => {
    run++; clearInterval(recTimer); recTimer = 0;
    stream?.getTracks().forEach(t => t.stop()); stream = null;
    if (video) { video.pause(); video.removeAttribute("src"); video.srcObject = null; video.load?.(); video = null; }
    if (url) { URL.revokeObjectURL(url); url = ""; }
    lock?.release?.().catch(() => {}); lock = null;
  };
  const finish = () => { if (!alive) return; alive = false; stop(); document.removeEventListener("visibilitychange", onHide); dlg.close(); dlg.remove(); };
  const onHide = () => { if (document.hidden && video) { stop(); intro("Kayıt sırasında ekrandan çıkıldı; işlem durduruldu."); } };
  document.addEventListener("visibilitychange", onHide);
  close.addEventListener("click", finish);
  dlg.addEventListener("cancel", e => { e.preventDefault(); finish(); });

  function intro(message = "") {
    stop();
    const note = el("p", "Hayvanı düz ve kaygan olmayan zeminde, yandan 5–10 metre uzaktan, kadrajın bir ucundan diğerine yürürken çekin. Görüntü bu cihazda işlenir; yüklenmez ve saklanmaz.", "gs-note");
    const tips = el("ul", "", "gs-tips");
    for (const t of ["Telefonu yatay ve sabit tutun; hayvanı takip etmek için çevirmeyin.", "Tüm gövde, baş ve bacaklar kadrajda görünsün.", "Önünden başka hayvan veya insan geçmesin.", "En az 4 saniyelik yürüyüş yeterlidir."]) tips.append(el("li", t));
    const modes = el("div", "", "gs-modes");
    const file = el("label", "", "gs-mode");
    const inp = el("input"); inp.type = "file"; inp.accept = "video/*"; inp.setAttribute("capture", "environment"); inp.setAttribute("aria-label", "Video çek veya seç");
    file.append(el("strong", "Video çek veya seç"), el("span", "Telefonun kamerasıyla çekin ya da galeriden bir video seçin (en fazla 20 sn incelenir)."), inp);
    const live = btn("", "gs-mode"); live.append(el("strong", "Canlı kamerayla 10 sn kaydet"), el("span", "Kamera bu pencerede açılır, 10 saniye sonra kendiliğinden durur."));
    const manual = btn("", "gs-mode"); manual.append(el("strong", "Videosuz, tabloya bakarak seç"), el("span", "1–5 skor tanımlarını açar."));
    modes.append(file, live, manual);
    body.replaceChildren(...(animal ? [el("p", animal, "gs-note")] : []), note, tips, modes);
    if (message) { const m = el("p", message, "gs-note gs-err"); m.setAttribute("role", "alert"); body.append(m); }
    const camOk = !!navigator.mediaDevices?.getUserMedia && window.isSecureContext;
    if (!camOk) { live.disabled = true; live.lastChild.textContent = "Bu tarayıcıda canlı kamera kullanılamıyor; video çekip seçin."; }
    inp.addEventListener("change", () => { const f = inp.files?.[0]; if (f) fromFile(f); });
    live.addEventListener("click", fromCamera);
    manual.addEventListener("click", () => result(null));
  }

  function stage(label) {
    video = el("video"); video.muted = true; video.playsInline = true; video.setAttribute("playsinline", ""); video.setAttribute("muted", "");
    const st = el("div", "", "gs-stage"), ring = el("div", "", "gs-ring"), bar = el("div", "", "gs-bar"), fill = el("i"), info = el("p", label, "gs-note");
    bar.append(fill); st.append(video, ring);
    const cancel = btn("Vazgeç"); cancel.addEventListener("click", () => intro());
    const row = el("div", "", "gs-btns"); row.append(cancel);
    body.replaceChildren(st, bar, info, row);
    return {ring, fill, info};
  }

  // Oynayan videodan ~12 kare/sn örnekle; her kareyi uzun kenarı 160 px olacak şekilde küçült.
  async function sample(limitSec, ui, token) {
    const vw = video.videoWidth || 640, vh = video.videoHeight || 480, k = LONG / Math.max(vw, vh);
    const W = Math.max(8, Math.round(vw * k)), H = Math.max(8, Math.round(vh * k));
    const cv = el("canvas"); cv.width = W; cv.height = H;
    const ctx = cv.getContext("2d", {willReadFrequently: true});
    const frames = []; let start = null, last = -1;
    await new Promise(resolve => {
      const tick = (now, meta) => {
        if (token !== run || !video) return resolve();
        const t = meta?.mediaTime ?? video.currentTime;
        if (start == null) start = t;
        const rel = t - start;
        if (rel - last >= 1 / FPS - 0.004) {
          last = rel;
          try { ctx.drawImage(video, 0, 0, W, H); frames.push({t: rel, g: toGray(ctx.getImageData(0, 0, W, H).data, W, H)}); } catch { /* kare hazır değil */ }
        }
        ui.fill.style.width = `${Math.min(100, rel / limitSec * 100)}%`;
        ui.ring.textContent = `${Math.max(0, Math.ceil(limitSec - rel))} sn`;
        if (rel >= limitSec || video.ended) return resolve();
        if (video.requestVideoFrameCallback) video.requestVideoFrameCallback(tick); else requestAnimationFrame(n => tick(n));
      };
      video.addEventListener("ended", () => resolve(), {once: true});
      if (video.requestVideoFrameCallback) video.requestVideoFrameCallback(tick); else requestAnimationFrame(n => tick(n));
    });
    return {frames, W, H};
  }

  async function analyse(frames, W, H, token) {
    body.replaceChildren(el("p", "İnceleniyor…", "gs-note"));
    await wait(30);
    if (token !== run) return;
    let r;
    try { r = analyzeGait(frames, W, H); } catch { r = {score: null, quality: "poor", reason: "notvisible", features: {}, reasons: []}; }
    stop();
    result(r);
  }

  async function fromFile(file) {
    if (!/^video\//.test(file.type || "video/")) return intro("Bu dosya bir video değil.");
    stop(); const token = ++run;
    const ui = stage("Video bu cihazda inceleniyor…");
    url = URL.createObjectURL(file);
    video.src = url;
    try {
      await new Promise((ok, bad) => { video.onloadedmetadata = ok; video.onerror = () => bad(new Error("decode")); });
      const limit = Math.min(MAX_SEC, Number.isFinite(video.duration) && video.duration > 0 ? video.duration : MAX_SEC);
      await video.play();
      const {frames, W, H} = await sample(limit, ui, token);
      if (token !== run) return;
      await analyse(frames, W, H, token);
    } catch { if (token === run) intro("Video açılamadı. Telefonun kendi kamerasıyla çekilmiş bir video seçin veya canlı kamerayı kullanın."); }
  }

  async function fromCamera() {
    if (window.vzPermissions && !window.vzPermissions.gate("camera")) return intro("Kamera izni kapalı. Uygulama izinlerinden kamerayı açın.");
    stop(); const token = ++run;
    const ui = stage("Hayvan kadrajın bir ucundan diğerine yürürken kaydedin.");
    try {
      stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: "environment"}, width: {ideal: 640}, height: {ideal: 480}, frameRate: {ideal: 24}}, audio: false});
    } catch { if (token === run) intro("Kameraya erişilemedi. İzin verin veya video çekip seçin."); return; }
    if (token !== run) { stream.getTracks().forEach(t => t.stop()); return; }
    try { lock = await navigator.wakeLock?.request("screen"); } catch { lock = null; }
    video.srcObject = stream;
    try { await video.play(); } catch {}
    // kısa hazırlık: pozlama otursun
    for (let i = 3; i > 0 && token === run; i--) { ui.ring.textContent = String(i); ui.info.textContent = "Hazırlanın…"; await wait(700); }
    if (token !== run) return;
    ui.info.textContent = "Kaydediliyor… Telefonu sabit tutun.";
    const {frames, W, H} = await sample(LIVE_SEC, ui, token);
    if (token !== run) return;
    await analyse(frames, W, H, token);
  }

  function result(r) {
    const suggested = r?.score ?? null;
    const parts = [];
    if (r) {
      const box = el("div", "", `gs-result${suggested ? " s" + suggested : ""}`);
      box.setAttribute("role", "status");
      box.dataset.score = suggested ?? ""; box.dataset.quality = r.quality || "";
      box.dataset.features = JSON.stringify(r.features || {});
      if (suggested) {
        box.append(el("span", "Önerilen lokomosyon skoru"), el("b", String(suggested)), el("span", LOCOMOTION[suggested - 1][1]));
        const ul = el("ul"); for (const x of r.reasons || []) ul.append(el("li", x)); box.append(ul, el("small", QUALITY[r.quality] || ""));
      } else {
        box.append(el("span", "Güvenilir bir değerlendirme yapılamadı"));
        box.append(el("small", WHY[r.reason] || WHY.notvisible));
      }
      parts.push(box);
    }
    const guide = el("fieldset", "", "gs-guide");
    guide.append(el("legend", "Skoru seçin (hekim onayı)"));
    const pick = suggested || current || 0;
    for (const [n, name, desc] of LOCOMOTION) {
      const lab = el("label"), rb = el("input"); rb.type = "radio"; rb.name = "gs-score"; rb.value = String(n); rb.checked = n === pick;
      const t = el("b", `${n} · `); t.append(el("span", name)); lab.append(rb, t, el("small", desc));
      guide.append(lab);
    }
    const disc = el("p", "Bu öneri, videodaki sırt kamburu, baş sallama, adım düzeni ve yürüme hızı ölçülerek hesaplanan yardımcı bir göstergedir; eğitilmiş bir yapay zekâ modeli veya tanı değildir. Son kararı hekim verir.", "gs-note");
    const row = el("div", "", "gs-btns");
    const use = btn("Bu skoru kullan", "is-primary"), again = btn(r ? "Yeniden çek" : "Videoyla değerlendir");
    use.addEventListener("click", () => {
      const v = Number(guide.querySelector("input:checked")?.value || 0);
      if (!v) { guide.querySelector("input")?.focus(); return; }
      onResult?.(v, {suggested, quality: r?.quality || "manual", features: r?.features || {}});
      finish();
    });
    again.addEventListener("click", () => intro());
    row.append(use, again);
    body.replaceChildren(...parts, guide, disc, row);
    (suggested ? use : guide.querySelector("input:checked") || guide.querySelector("input"))?.focus();
  }

  dlg.showModal();
  intro();
  return {close: finish};
}

/** Skor alanının yanına "Videodan değerlendir" düğmesi ekler. */
export function attachGaitButton(select, {animal = ""} = {}) {
  if (!select || select.dataset.gait) return;
  select.dataset.gait = "1";
  const b = btn("Videodan değerlendir", "lv-link gs-open");
  b.style.marginTop = "6px";
  b.addEventListener("click", () => openGaitScorer({animal, current: Number(select.value) || 0, onResult: v => {
    select.value = String(v);
    select.dispatchEvent(new Event("input", {bubbles: true}));
    select.dispatchEvent(new Event("change", {bubbles: true}));
  }}));
  select.insertAdjacentElement("afterend", b);
}
