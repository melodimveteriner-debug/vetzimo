// VetZimo · Muayene Asistanı. Muayene boyunca konuşmayı dinler, yazıya döker ve bittiğinde SOAP alanlarını, satış
// kalemlerini, sonraki adımları ve hasta sahibine sade özeti hazırlar. Hekim kontrol edip "Forma aktar" demeden hiçbir
// şey kaydedilmez. Ses hiçbir yerde saklanmaz; metin yalnız bu pencerede (bellekte) tutulur ve pencere kapanınca silinir.
import {analyzeVisit} from "./exam-assist-core.js?v=1";

const STYLE = `
.ea-launch{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 14px;margin:0 0 6px;border:1px solid var(--line);border-radius:14px;background:color-mix(in srgb,var(--accent,#2563eb) 7%,var(--paper,#fff));grid-column:1/-1}
.ea-launch .ea-txt{flex:1 1 220px;min-width:0}.ea-launch strong{display:block}.ea-launch small{color:var(--muted)}
.ea-dlg.vz-dialog{width:min(860px,calc(100vw - 16px))}
.ea-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.ea-dot{width:12px;height:12px;border-radius:50%;background:var(--muted);flex:none}
.ea-on .ea-dot{background:#dc2626;box-shadow:0 0 0 0 rgba(220,38,38,.6);animation:ea-p 1.4s infinite}
.ea-paused .ea-dot{background:#d97706}
@keyframes ea-p{70%{box-shadow:0 0 0 10px rgba(220,38,38,0)}100%{box-shadow:0 0 0 0 rgba(220,38,38,0)}}
@media (prefers-reduced-motion:reduce){.ea-on .ea-dot{animation:none}}
.ea-time{font-variant-numeric:tabular-nums;font-weight:600}
.ea-status{color:var(--muted);flex:1 1 200px;min-width:0}
.ea-live{min-height:140px;max-height:38vh;overflow:auto;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--paper);white-space:pre-wrap;line-height:1.55}
.ea-live:empty::before{content:attr(data-empty);color:var(--muted)}
.ea-live i{color:var(--muted)}
.ea-text{width:100%;min-height:140px;max-height:38vh;resize:vertical;box-sizing:border-box}
.ea-note{font-size:.86rem;color:var(--muted);margin:0}
.ea-btns{display:flex;gap:8px;flex-wrap:wrap}
.ea-sec{border:1px solid var(--line);border-radius:12px;padding:10px 12px;display:grid;gap:8px;min-width:0}
.ea-sec h3{margin:0;font-size:1rem;display:flex;align-items:center;justify-content:space-between;gap:8px}
.ea-row{display:grid;grid-template-columns:26px minmax(0,1fr);gap:8px;align-items:start}
.ea-row>input[type=checkbox]{width:20px;height:20px;margin:6px 0 0}
.ea-row label{display:grid;gap:4px;min-width:0}.ea-row label span{font-size:.85rem;color:var(--muted)}
.ea-row textarea,.ea-row input:not([type=checkbox]),.ea-row select{width:100%;box-sizing:border-box;min-width:0}
.ea-dlg .vz-dialog-body>*,.ea-dlg .vz-dialog-body>*>*{min-width:0;max-width:100%;box-sizing:border-box}.ea-dlg select{max-width:100%;min-width:0}.ea-live{overflow-wrap:anywhere}
.ea-item{display:grid;grid-template-columns:26px minmax(0,1fr) 72px;gap:8px;align-items:center}
.ea-item input[type=number]{width:100%;box-sizing:border-box}
.ea-item .ea-fut{font-size:.8rem;color:var(--muted)}
.ea-steps{margin:0;padding-left:18px;display:grid;gap:4px}
.ea-sum{width:100%;min-height:150px;box-sizing:border-box}
.ea-stats{display:flex;gap:6px;flex-wrap:wrap}.ea-stats span{border:1px solid var(--line);border-radius:999px;padding:2px 10px;font-size:.82rem}
.ea-dlg details summary{cursor:pointer}
.ea-err{color:#b91c1c}
[dir=rtl] .ea-steps{padding-left:0;padding-right:18px}
@media (max-width:560px){.ea-item{grid-template-columns:26px minmax(0,1fr) 60px}.ea-dlg .vz-dialog-body{padding:12px}}
`;

const MIC = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-3px"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>';
const LANGS = {tr: "tr-TR", en: "en-US", de: "de-DE", es: "es-ES", fr: "fr-FR", it: "it-IT", pt: "pt-PT", nl: "nl-NL", ru: "ru-RU", fa: "fa-IR", id: "id-ID", ja: "ja-JP", ko: "ko-KR", zh: "zh-CN"};
const FIELDS = [
  ["title", "Başlık"], ["weight", "Kilo (kg)"], ["temperature", "Vücut sıcaklığı (°C)"], ["pulse", "Nabız (atım/dk)"], ["respiratory", "Solunum (nefes/dk)"],
  ["mucous", "Mukoza rengi"], ["crt", "Kapiller dolum zamanı (sn)"], ["hydration", "Dehidrasyon"], ["bcs", "Vücut kondisyon skoru (BCS)"], ["mcs", "Kas kondisyon skoru (MCS)"], ["pain", "Ağrı skoru (0 yok – 10 en şiddetli)"],
  ["symptoms", "Semptomlar"], ["complaint", "Şikâyet / anamnez"], ["findings", "Muayene bulguları"], ["assessment", "Değerlendirme / tanı"], ["problems", "Problem listesi (her satıra bir problem)"],
  ["tests", "Tetkikler ve sonuçları"], ["plan", "Tedavi / izlem planı"], ["next", "Kontrol tarihi"], ["nextTime", "Kontrol saati"],
];
const LONG = new Set(["symptoms", "complaint", "findings", "assessment", "problems", "tests", "plan"]);
const MAX_CHARS = 20000, MAX_MS = 45 * 60 * 1000;
const SR = typeof window !== "undefined" ? (window.SpeechRecognition || window.webkitSpeechRecognition) : null;
const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
const mmss = ms => { const s = Math.floor(ms / 1000); return String(Math.floor(s / 60)).padStart(2, "0") + ":" + String(s % 60).padStart(2, "0"); };
const rms = a => { let s = 0; for (let i = 0; i < a.length; i++) s += a[i] * a[i]; return Math.sqrt(s / (a.length || 1)); };

function style() {
  if (document.getElementById("ea-style")) return;
  const s = document.createElement("style"); s.id = "ea-style"; s.textContent = STYLE; document.head.append(s);
}
function lang() { return (document.documentElement.lang || "tr").slice(0, 2); }
function engineDefault() {
  try { if (localStorage.getItem("vetnet-voice-engine") === "local") return "local"; } catch {}
  return SR ? "browser" : "local";
}

/** Muayene formunun başına "Muayene Asistanı" şeridini ekler. */
export function mountExamAssistant(root, api) {
  if (!root || root.querySelector(".ea-launch")) return;
  style();
  const t = api.tr;
  const bar = el("div", "ea-launch");
  const txt = el("div", "ea-txt");
  txt.append(el("strong", "", t("Muayene Asistanı")), el("small", "", t("Muayene boyunca konuşmayı dinler; bitince muayene notunu, kalemleri, kontrol tarihini ve hasta sahibi özetini hazırlar. Siz onaylamadan hiçbir şey kaydedilmez.")));
  const btn = el("button", "button primary small"); btn.type = "button";
  btn.innerHTML = MIC; btn.append(document.createTextNode(" " + t("Dinlemeye başla")));
  btn.addEventListener("click", () => openAssistant(api, {autostart: true}));
  bar.append(txt, btn);
  root.prepend(bar);
}

/** Asistan penceresi: dinleme → düzenleme → önizleme → forma aktarma. */
export function openAssistant(api, opts = {}) {
  style();
  const t = api.tr;
  const d = api.dialog("Muayene Asistanı", "");
  d.classList.add("ea-dlg");
  if (/^(fa|ar|he|ur)\b/i.test(document.documentElement.lang || "")) d.dir = "rtl";
  const body = d.querySelector(".vz-dialog-body");
  const st = {engine: engineDefault(), active: false, paused: false, started: 0, elapsed: 0, segs: [], interim: "", rec: null, stream: null, mr: null, worker: null, queue: [], busy: false, pending: 0, tick: 0, wake: null, ctx: null, an: null, chunkStart: 0, silentSince: 0, closed: false};

  // ---------- 1) Dinleme ekranı ----------
  const top = el("div", "ea-top");
  const dot = el("span", "ea-dot"); dot.setAttribute("aria-hidden", "true");
  const time = el("span", "ea-time", "00:00");
  const status = el("span", "ea-status", t("Hazır. Başlatınca hekim ve hasta sahibinin konuşması yazıya dökülür.")); status.setAttribute("role", "status");
  top.append(dot, time, status);
  const live = el("div", "ea-live"); live.dataset.empty = t("Konuşma burada yazıya dökülür…"); live.setAttribute("aria-live", "polite");
  const text = el("textarea", "ea-text"); text.hidden = true; text.maxLength = MAX_CHARS; text.setAttribute("aria-label", t("Konuşma metni"));
  const engLabel = el("label", "ea-note");
  const eng = el("select");
  for (const [v, l] of [["browser", "Hızlı tanıma (tarayıcının tanıyıcısı)"], ["local", "Cihaz içi tanıma (ses cihazdan çıkmaz)"]]) { const o = el("option", "", t(l)); o.value = v; eng.append(o); }
  if (!SR) eng.querySelector('[value="browser"]').disabled = true;
  eng.value = st.engine;
  eng.addEventListener("change", () => { st.engine = eng.value; });
  engLabel.append(el("span", "", t("Tanıma motoru") + ": "), eng);
  const privacy = el("p", "ea-note", t("Ses kaydedilmez ve saklanmaz. Yazıya dökülen metin yalnız bu pencerede tutulur; pencere kapanınca silinir. Muayene formuna yalnız sizin onayladığınız bilgiler aktarılır."));
  const btns = el("div", "ea-btns");
  const bStart = mk("Dinlemeye başla", "primary"), bPause = mk("Duraklat"), bStop = mk("Bitir ve hazırla", "primary"), bType = mk("Metni düzenle / yaz"), bCancel = mk("Vazgeç", "ghost");
  bPause.hidden = bStop.hidden = true;
  btns.append(bStart, bPause, bStop, bType, bCancel);
  const view1 = el("div"); view1.style.cssText = "display:grid;gap:10px";
  view1.append(top, live, text, engLabel, privacy, btns);
  body.append(view1);
  const view2 = el("div"); view2.style.cssText = "display:grid;gap:12px"; view2.hidden = true; body.append(view2);

  function mk(label, kind = "") { const b = el("button", "button small " + kind, t(label)); b.type = "button"; return b; }
  const say = (m, err) => { status.textContent = m; status.classList.toggle("ea-err", !!err); };
  const transcript = () => st.segs.join(" | ");
  const idleMsg = () => say(st.segs.length ? t("Metin hazır. Kontrol edip hazırlayabilirsiniz.") : t("Konuşma algılanmadı. Tekrar başlatabilir veya metni yazabilirsiniz."));
  function render() {
    live.replaceChildren();
    const s = st.segs.join("\n");
    if (s) live.append(document.createTextNode(s));
    if (st.interim) { if (s) live.append(document.createTextNode("\n")); live.append(el("i", "", st.interim)); }
    live.scrollTop = live.scrollHeight;
  }
  function addSeg(s) {
    s = String(s || "").replace(/\s+/g, " ").trim();
    if (!s) return;
    if (transcript().length + s.length > MAX_CHARS) { say(t("Metin üst sınırına ulaşıldı; dinleme durduruldu."), true); stopAll(); return; }
    st.segs.push(s); render();
  }
  function setMode() {
    d.classList.toggle("ea-on", st.active && !st.paused);
    d.classList.toggle("ea-paused", st.active && st.paused);
    bStart.hidden = st.active; bPause.hidden = !st.active; bStop.hidden = !st.active && !st.segs.length && !st.pending && !st.interim && !text.value.trim();
    bPause.textContent = t(st.paused ? "Devam et" : "Duraklat");
    eng.disabled = st.active;
  }
  function timer() {
    clearInterval(st.tick);
    st.tick = setInterval(() => {
      const ms = st.elapsed + (st.active && !st.paused ? Date.now() - st.started : 0);
      time.textContent = mmss(ms);
      if (ms > MAX_MS) { say(t("45 dakikalık süre doldu; dinleme durduruldu."), true); stopAll(); }
    }, 500);
  }
  async function wake(on) {
    try { if (on && "wakeLock" in navigator && !st.wake) st.wake = await navigator.wakeLock.request("screen"); if (!on && st.wake) { await st.wake.release(); st.wake = null; } } catch {}
  }

  // ---------- Tarayıcı tanıyıcısı (sürekli; kapandıkça yeniden açılır) ----------
  function startBrowser() {
    const rec = new SR();
    const android = /Android/i.test(navigator.userAgent || "");
    rec.lang = LANGS[lang()] || "tr-TR"; rec.interimResults = true; rec.continuous = !android; rec.maxAlternatives = 1;
    let done = 0;
    rec.onaudiostart = () => { st.heard = true; };
    rec.onresult = e => {
      st.heard = true;
      let tmp = "";
      for (let i = done; i < e.results.length; i++) {
        if (e.results[i].isFinal) { addSeg(e.results[i][0].transcript); done = i + 1; }
        else tmp += e.results[i][0].transcript;
      }
      st.interim = tmp.trim(); render();
    };
    rec.onerror = e => {
      const er = e.error || "";
      if (er === "not-allowed") { say(t("Mikrofon izni verilmedi. Tarayıcı ayarlarından bu siteye mikrofon izni verin."), true); stopAll(); return; }
      if (["service-not-allowed", "network", "language-not-supported", "audio-capture"].includes(er)) {
        say(t("Hızlı tanıma bu cihazda kullanılamadı; cihaz içi tanımaya geçildi."));
        st.rec = null; try { rec.abort(); } catch {}
        st.engine = eng.value = "local"; startLocal(); return;
      }
    };
    rec.onend = () => {
      if (st.interim) { addSeg(st.interim); st.interim = ""; }
      if (st.rec === rec && st.active && !st.paused && !st.heard && ++st.deadEnds >= 3) {
        st.rec = null; say(t("Hızlı tanıma bu cihazda ses alamadı; cihaz içi tanımaya geçildi."));
        st.engine = eng.value = "local"; startLocal(); return;
      }
      if (st.active && !st.paused && st.rec === rec && !st.closed) { done = 0; try { rec.start(); } catch { setTimeout(() => { if (st.active && !st.paused && st.rec === rec) try { rec.start(); } catch {} }, 300); } }
    };
    st.rec = rec; st.heard = false; st.deadEnds = 0;
    try { rec.start(); } catch { say(t("Mikrofon başlatılamadı."), true); stopAll(); }
  }

  // ---------- Cihaz içi tanıma (Whisper; parçalar sessizlikte bölünür, sırayla çözülür) ----------
  function worker() {
    if (st.worker) return st.worker;
    const w = new Worker("/voice-local-worker.js?v=r29", {type: "module"});
    w.onmessage = ({data}) => {
      if (data.stage === "load") { say(t("Yerel ses modeli yükleniyor") + " · %" + data.progress); return; }
      if (data.stage === "transcribe") return;
      st.busy = false; st.pending = Math.max(0, st.pending - 1);
      if (data.error) say(t("Ses modeli çalıştırılamadı. Hızlı tanımayı deneyin."), true);
      else if (data.text && !/^\s*[[(].*[\])]\s*$/.test(data.text)) addSeg(data.text);
      if (!st.active && !st.pending) idleMsg();
      setMode(); pump();
    };
    w.onerror = () => { st.busy = false; st.pending = 0; st.queue = []; say(t("Ses modeli çalıştırılamadı. Hızlı tanımayı deneyin."), true); setMode(); };
    st.worker = w; return w;
  }
  function pump() {
    if (st.busy || !st.queue.length) return;
    st.busy = true;
    const samples = st.queue.shift();
    worker().postMessage({samples, profile: profile()}, [samples.buffer]);
  }
  const profile = () => { try { const p = localStorage.getItem("vetnet-voice-model"); return ["tiny", "base", "small"].includes(p) ? p : "base"; } catch { return "base"; } };
  async function toSamples(blobs, type) {
    const ac = new AudioContext();
    try {
      const buf = await ac.decodeAudioData(await new Blob(blobs, {type}).arrayBuffer());
      const len = Math.min(480000, Math.floor(buf.duration * 16000));
      if (len < 8000) return null;
      const off = new OfflineAudioContext(1, len, 16000), src = off.createBufferSource();
      src.buffer = buf; src.connect(off.destination); src.start();
      const out = (await off.startRendering()).getChannelData(0);
      if (rms(out) < 0.004) return null; // sessiz parça
      let peak = 0; for (const v of out) peak = Math.max(peak, Math.abs(v));
      const g = Math.min(4, Math.max(1, 0.45 / (peak || 1)));
      if (g > 1) for (let i = 0; i < out.length; i++) out[i] *= g;
      return new Float32Array(out);
    } finally { ac.close().catch(() => {}); }
  }
  function newChunk() {
    if (!st.stream) return;
    const mr = new MediaRecorder(st.stream), parts = [];
    mr.ondataavailable = e => e.data.size && parts.push(e.data);
    mr.onstop = async () => {
      let s = null;
      try { s = await toSamples(parts, mr.mimeType); } catch {}
      if (s && !st.closed) { st.queue.push(s); pump(); say(t("Konuşma cihazda metne çevriliyor…")); }
      else { st.pending = Math.max(0, st.pending - 1); if (!st.active && !st.pending) idleMsg(); setMode(); }
    };
    mr.start(); st.mr = mr; st.chunkStart = Date.now(); st.silentSince = 0;
  }
  async function startLocal() {
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder || !window.OfflineAudioContext || !window.WebAssembly) { say(t("Bu tarayıcıda cihaz içi tanıma kullanılamıyor."), true); stopAll(); return; }
    try {
      st.stream = await navigator.mediaDevices.getUserMedia({audio: {channelCount: 1, noiseSuppression: true, echoCancellation: true, autoGainControl: true}, video: false});
    } catch { say(t("Mikrofon açılamadı. Site iznini ve mikrofonu kontrol edin."), true); stopAll(); return; }
    if (!st.active || st.closed) { st.stream.getTracks().forEach(x => x.stop()); st.stream = null; return; }
    try { worker().postMessage({prepare: true, profile: profile()}); } catch {}
    try {
      st.ctx = new AudioContext(); st.an = st.ctx.createAnalyser(); st.an.fftSize = 1024;
      st.ctx.createMediaStreamSource(st.stream).connect(st.an);
    } catch {}
    newChunk();
    const buf = new Float32Array(1024);
    clearInterval(st.vad);
    st.vad = setInterval(() => {
      if (!st.mr || st.mr.state !== "recording") return;
      const age = Date.now() - st.chunkStart;
      let quiet = false;
      if (st.an) { st.an.getFloatTimeDomainData(buf); quiet = rms(buf) < 0.01; }
      if (quiet) st.silentSince ||= Date.now(); else st.silentSince = 0;
      // Sessizlikte (≥0,7 sn) 8 sn'den uzun parçayı böl; her durumda 25 sn'de böl.
      if (age > 25000 || age > 8000 && st.silentSince && Date.now() - st.silentSince > 700) { const old = st.mr; newChunk(); st.pending++; old.stop(); }
    }, 100);
    say(t("Dinliyorum. Muayeneye normal şekilde devam edin."));
  }

  // ---------- Denetim ----------
  async function start() {
    if (window.vzPermissions && !window.vzPermissions.gate("mic")) return;
    st.active = true; st.paused = false; st.started = Date.now();
    text.hidden = true; live.hidden = false;
    if (text.value.trim() && text.value.trim() !== st.segs.join("\n")) st.segs = text.value.split(/\n+/).map(s => s.trim()).filter(Boolean);
    setMode(); timer(); wake(true);
    if (st.engine === "browser" && SR) { startBrowser(); say(t("Dinliyorum. Muayeneye normal şekilde devam edin.")); }
    else await startLocal();
  }
  function halt() {
    if (st.rec) { const r = st.rec; st.rec = null; try { r.stop(); } catch {} }
    clearInterval(st.vad);
    if (st.mr && st.mr.state === "recording") { try { st.pending++; st.mr.stop(); } catch { st.pending = Math.max(0, st.pending - 1); } }
    st.mr = null;
    st.stream?.getTracks().forEach(x => x.stop()); st.stream = null;
    st.ctx?.close().catch(() => {}); st.ctx = null; st.an = null;
  }
  function stopAll() {
    if (st.active && !st.paused) st.elapsed += Date.now() - st.started;
    st.active = false; st.paused = false; halt(); wake(false);
    if (st.interim) { addSeg(st.interim); st.interim = ""; }
    setMode();
    if (!st.pending) idleMsg();
  }
  function pause() {
    if (!st.active) return;
    if (!st.paused) { st.elapsed += Date.now() - st.started; st.paused = true; halt(); say(t("Duraklatıldı.")); }
    else { st.paused = false; st.started = Date.now(); if (st.engine === "browser" && SR) startBrowser(); else startLocal(); say(t("Dinliyorum. Muayeneye normal şekilde devam edin.")); }
    setMode();
  }
  bStart.addEventListener("click", start);
  if (st.engine === "local") { try { worker().postMessage({prepare: true, profile: profile()}); } catch {} }
  if (opts.autostart) start();
  bPause.addEventListener("click", pause);
  bType.addEventListener("click", () => {
    if (st.active) stopAll();
    text.value = st.segs.join("\n"); text.hidden = false; live.hidden = true; text.focus({preventScroll: true});
    bStop.hidden = false;
  });
  text.addEventListener("input", () => { bStop.hidden = !text.value.trim() && !st.segs.length; });
  bStop.addEventListener("click", async () => {
    if (st.active) stopAll();
    if (!text.hidden) st.segs = text.value.split(/\n+/).map(s => s.trim()).filter(Boolean);
    if (st.pending) {
      if (st.finishing) return;
      st.finishing = true; bStop.disabled = bStart.disabled = true;
      say(t("Son konuşma parçaları çözülüyor…"));
      const until = Date.now() + 180000;
      while (st.pending && Date.now() < until && !st.closed) await new Promise(r => setTimeout(r, 250));
      st.finishing = false; bStop.disabled = bStart.disabled = false;
      if (st.closed) return;
      if (st.pending) { st.pending = 0; st.queue = []; say(t("Ses modeli yanıt vermedi. Metni düzenle / yaz ile devam edebilirsiniz."), true); setMode(); return; }
    }
    const all = transcript();
    if (!all.replace(/[\s|]/g, "")) { say(t("Konuşma algılanmadı. Tekrar başlatabilir veya metni yazabilirsiniz."), true); return; }
    review(all);
  });
  bCancel.addEventListener("click", () => d.close());
  const onVis = () => {
    // Arka plana geçince tanıyıcı kapanır; öne gelince kaldığı yerden devam eder.
    if (!document.hidden && st.active && !st.paused && st.engine === "browser" && !st.rec) startBrowser();
  };
  document.addEventListener("visibilitychange", onVis);
  d.addEventListener("close", () => {
    st.closed = true; halt(); wake(false); clearInterval(st.tick); document.removeEventListener("visibilitychange", onVis);
    st.worker?.terminate(); st.worker = null; st.segs = []; st.queue = []; text.value = "";
  });

  // ---------- 2) Önizleme ----------
  function review(all) {
    const ctx = api.context();
    const r = analyzeVisit(all, {catalog: api.catalog(), patient: ctx.patient, owner: ctx.owner, clinic: ctx.clinic});
    if (lang() !== "tr" && !r.fields.complaint) r.fields.complaint = all.replace(/\s*\|\s*/g, ". ");
    view1.hidden = true; view2.hidden = false; view2.replaceChildren();
    const stats = el("div", "ea-stats");
    stats.append(el("span", "", t("Dolan alan") + ": " + Object.keys(r.fields).length), el("span", "", t("Kalem") + ": " + r.items.length), el("span", "", t("Süre") + ": " + time.textContent));
    view2.append(el("p", "ea-note", t("Konuşmadan çıkarılan bilgileri kontrol edin. İşaretli olanlar muayene formuna aktarılır; formu kaydetmeden önce yine düzenleyebilirsiniz.")), stats);
    if (lang() !== "tr") view2.append(el("p", "ea-note", t("Ayrıntılı ayrıştırma şimdilik Türkçe konuşmada yapılır; diğer dillerde metin Şikâyet / anamnez alanına aktarılır.")));
    // Alanlar
    const sec1 = el("section", "ea-sec"); sec1.append(el("h3", "", t("Muayene notu (SOAP)")));
    const inputs = [];
    for (const [k, label] of FIELDS) {
      if (!r.fields[k]) continue;
      const row = el("div", "ea-row"), cb = el("input"); cb.type = "checkbox"; cb.checked = true; cb.setAttribute("aria-label", t(label));
      const lb = el("label"); lb.append(el("span", "", t(label)));
      let inp;
      if (LONG.has(k)) { inp = el("textarea"); inp.rows = Math.min(6, Math.max(2, Math.ceil(r.fields[k].length / 70))); }
      else { inp = el("input"); inp.type = k === "next" ? "date" : k === "nextTime" ? "time" : "text"; }
      inp.value = r.fields[k]; inp.maxLength = 4000;
      lb.append(inp); row.append(cb, lb); sec1.append(row); inputs.push([k, cb, inp]);
    }
    if (!inputs.length) sec1.append(el("p", "ea-note", t("Forma yazılacak bir bilgi bulunamadı. Metni düzenleyip yeniden hazırlayabilirsiniz.")));
    view2.append(sec1);
    // Kalemler
    const itemsIn = [];
    if (r.items.length) {
      const sec2 = el("section", "ea-sec"); sec2.append(el("h3", "", t("Satış kalemleri (ürün, hizmet, aşı)")));
      for (const it of r.items) {
        const row = el("div", "ea-item"), cb = el("input"); cb.type = "checkbox"; cb.checked = it.checked; cb.setAttribute("aria-label", it.name);
        const nm = el("div"); const s = el("span", "", it.name); s.dataset.uiPreserve = ""; nm.append(s);
        if (it.future) nm.append(el("div", "ea-fut", t("Sonraki ziyarette yapılacak")));
        else if (!it.checked) nm.append(el("div", "ea-fut", t("Konuşmada yapılmayacağı söylendi")));
        const q = el("input"); q.type = "number"; q.min = "1"; q.max = "20"; q.step = "1"; q.value = String(it.qty); q.setAttribute("aria-label", t("Adet"));
        row.append(cb, nm, q); sec2.append(row); itemsIn.push([it, cb, q]);
      }
      view2.append(sec2);
    }
    // Sonraki adımlar
    if (r.nextSteps.length) {
      const sec3 = el("section", "ea-sec"); sec3.append(el("h3", "", t("Sonraki adımlar")));
      const ol = el("ul", "ea-steps");
      for (const s of r.nextSteps) {
        const txt = s.type === "control" ? t("Kontrol randevusu") + ": " + api.date(s.date) + (s.time ? " " + s.time : "")
          : s.type === "planned" ? t("Planlanan") + ": " + s.name : t("Tetkik istemi") + ": " + t(s.name);
        ol.append(el("li", "", txt));
      }
      sec3.append(ol);
      if (r.tests.length) sec3.append(el("p", "ea-note", t("Tetkikleri istemek için formu “Muayeneyi kaydet ve tetkik ekle” ile kaydedin.")));
      view2.append(sec3);
    }
    // Sahip özeti
    const sec4 = el("section", "ea-sec"); sec4.append(el("h3", "", t("Hasta sahibine özet")));
    const sum = el("textarea", "ea-sum"); sum.value = r.ownerSummary; sum.maxLength = 1500; sum.setAttribute("aria-label", t("Hasta sahibine özet"));
    const sb = el("div", "ea-btns"), sMsg = el("p", "ea-note"); sMsg.setAttribute("role", "status");
    const bCopy = mk("Kopyala");
    bCopy.addEventListener("click", async () => { try { await navigator.clipboard.writeText(sum.value); sMsg.textContent = t("Kopyalandı."); } catch { sum.select(); sMsg.textContent = t("Metni seçtim; kopyalayabilirsiniz."); } });
    sb.append(bCopy);
    const own = ctx.owner;
    if (api.canSend() && own?.phone) {
      for (const [ch, label, ok] of [["sms", "SMS ile gönder", own.sms !== "Yok"], ["whatsapp", "WhatsApp ile gönder", own.whatsapp !== "Yok"]]) {
        const b = mk(label); b.disabled = !ok; if (!ok) b.title = t("Hasta sahibinin bu kanal için izni yok.");
        b.addEventListener("click", async () => {
          b.disabled = true; sMsg.textContent = t("Gönderiliyor…");
          try { sMsg.textContent = await api.send(ch, own.phone, sum.value.trim()); } catch (e) { sMsg.textContent = e.message || t("Gönderilemedi."); b.disabled = false; }
        });
        sb.append(b);
      }
    } else sb.append(el("span", "ea-note", own ? t("Hasta sahibinin telefonu kayıtlı değil.") : t("Hasta seçilince özet hasta sahibine gönderilebilir.")));
    sec4.append(sum, sb, sMsg);
    view2.append(sec4);
    // Konuşma metni
    const det = el("details"); det.append(el("summary", "", t("Konuşma metni")), el("p", "ea-note", all.replace(/\s*\|\s*/g, "\n")));
    det.lastChild.style.whiteSpace = "pre-wrap";
    view2.append(det);
    const fb = el("div", "ea-btns"), bApply = mk("Forma aktar", "primary"), bBack = mk("Geri dön ve düzenle"), out = el("p", "ea-note"); out.setAttribute("role", "status");
    bBack.addEventListener("click", () => { view2.hidden = true; view1.hidden = false; text.value = st.segs.join("\n"); text.hidden = false; live.hidden = true; bStop.hidden = false; setMode(); bStop.hidden = false; });
    bApply.addEventListener("click", () => {
      const fields = {};
      for (const [k, cb, inp] of inputs) if (cb.checked && inp.value.trim()) fields[k] = inp.value.trim();
      const msgs = [];
      if (Object.keys(fields).length) msgs.push(api.fill(fields));
      let n = 0;
      for (const [it, cb, q] of itemsIn) if (cb.checked) { const c = Math.max(1, Math.min(20, Math.floor(Number(q.value) || 1))); if (api.addItem(it.id, c)) n++; }
      if (n) msgs.push(t("Kalem eklendi") + ": " + n);
      api.toast(msgs.filter(Boolean).join(" · ") || t("Aktarılacak bilgi seçilmedi."));
      d.close();
    });
    fb.append(bApply, bBack);
    view2.append(fb, out);
    view2.querySelector("input,textarea,button")?.focus({preventScroll: true});
    d.querySelector(".vz-dialog-body").scrollTop = 0;
  }
  setMode(); render();
  return d;
}
