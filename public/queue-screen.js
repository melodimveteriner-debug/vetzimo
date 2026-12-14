// Sıramatik oturumsuz ekranları: bekleme salonu TV'si, giriş kiosku, hasta sahibinin sıra takibi.
// Sunucudan gelen her metin textContent ile yazılır (HTML yorumlanmaz). Sayfa çevirileri #qs-boot içinde gelir.
const boot = JSON.parse(document.getElementById("qs-boot").textContent || "{}");
const root = document.getElementById("qs");
const T = boot.tr || {};
const t = (s, v = {}) => String(T[s] ?? s).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
const api = (path, opt) => fetch(path, { credentials: "omit", cache: "no-store", ...opt }).then(async r => { const j = await r.json().catch(() => ({})); if (!r.ok) throw Object.assign(new Error(t(j.error || "Bir hata oluştu. Lütfen tekrar deneyin.")), { status: r.status }); return j; });
const LOCALES = { tr: "tr-TR", en: "en-US", de: "de-DE", es: "es-ES", fr: "fr-FR", it: "it-IT", nl: "nl-NL", pt: "pt-PT", id: "id-ID", ru: "ru-RU", zh: "zh-CN", ja: "ja-JP", ko: "ko-KR", fa: "fa-IR" };
const loc = LOCALES[boot.lang] || "tr-TR";

let audio = null;
function chime(times = 1) {
  try {
    audio = audio || new (window.AudioContext || window.webkitAudioContext)();
    const now = audio.currentTime;
    for (let k = 0; k < times; k++) [[880, 0], [660, 0.28]].forEach(([f, d]) => {
      const o = audio.createOscillator(), g = audio.createGain();
      o.type = "sine"; o.frequency.value = f; o.connect(g); g.connect(audio.destination);
      const s = now + d + k * 0.7;
      g.gain.setValueAtTime(0.0001, s); g.gain.exponentialRampToValueAtTime(0.35, s + 0.03); g.gain.exponentialRampToValueAtTime(0.0001, s + 0.5);
      o.start(s); o.stop(s + 0.55);
    });
  } catch {}
}
function speak(text) {
  try {
    if (!("speechSynthesis" in window)) return;
    const u = new SpeechSynthesisUtterance(text);
    u.lang = loc; u.rate = 0.92;
    const v = speechSynthesis.getVoices().find(x => x.lang?.toLowerCase().startsWith(loc.slice(0, 2)));
    if (v) u.voice = v;
    speechSynthesis.speak(u);
  } catch {}
}
// "A012" → "A 12": anons doğal okunur.
const spoken = label => label.replace(/^([A-Z])0*(\d+)$/, "$1 $2");
let wakeLock = null;
async function keepAwake() { try { wakeLock = await navigator.wakeLock?.request("screen"); } catch {} }
document.addEventListener("visibilitychange", () => { if (document.visibilityState === "visible" && wakeLock !== null) keepAwake(); });

// ------------------------------------------------------------------ TV
function tv() {
  let rev = 0, offset = 0, data = null, seen = null, unlocked = false, failures = 0, timer = 0;
  const queue = [];
  root.replaceChildren();
  const head = el("header", "qs-head"), clinic = el("h1", "qs-clinic", t("Sıramatik")), clock = el("time", "qs-clock");
  head.append(clinic, clock);
  const now = el("section", "qs-now"), recent = el("section", "qs-recent"), lines = el("section", "qs-lines"), ticker = el("div", "qs-ticker"), offline = el("div", "qs-offline");
  offline.hidden = true; ticker.hidden = true;
  const grid = el("div", "qs-grid"); grid.append(now, recent);
  const gate = el("button", "qs-gate", t("Sesli anons için ekrana bir kez dokunun"));
  gate.type = "button";
  gate.onclick = async () => {
    unlocked = true; gate.remove(); chime(); try { speechSynthesis.getVoices(); speechSynthesis.speak(new SpeechSynthesisUtterance(" ")); } catch {}
    try { await document.documentElement.requestFullscreen?.(); } catch {}
    keepAwake();
  };
  root.append(head, offline, grid, lines, ticker, gate);
  const tick = () => { clock.textContent = new Date(Date.now() + offset).toLocaleTimeString(loc, { hour: "2-digit", minute: "2-digit" }); };
  setInterval(tick, 1000); tick();

  const render = () => {
    clinic.textContent = data.clinic || t("Sıramatik");
    const calls = data.calls || [];
    now.replaceChildren(el("h2", "qs-cap", t("Şimdi çağrılan")));
    if (calls[0]) {
      const c = calls[0], card = el("div", "qs-big");
      card.dataset.id = c.id + ":" + c.recalls;
      card.append(el("div", "qs-num", c.label), el("div", "qs-room", c.room));
      const who = [c.pet, c.owner].filter(Boolean).join(" · ");
      if (who) card.append(el("div", "qs-who", who));
      now.append(card);
    } else now.append(el("p", "qs-empty", t("Bekleyen yok")));
    recent.replaceChildren(el("h2", "qs-cap", t("Son çağrılanlar")));
    const list = el("ol", "qs-list");
    for (const c of calls.slice(1, 7)) { const li = el("li"); li.append(el("b", "", c.label), el("span", "", c.room)); list.append(li); }
    recent.append(list);
    lines.replaceChildren();
    for (const l of data.lines || []) {
      const box = el("div", "qs-line");
      const top = el("div", "qs-line-top"); top.append(el("b", "qs-line-k", l.k), el("span", "qs-line-n", l.name), el("span", "qs-line-c", l.waiting + " " + t("bekliyor")));
      box.append(top, el("div", "qs-line-next", l.next.length ? t("Sıradakiler") + ": " + l.next.join("  ") : t("Bekleyen yok")));
      lines.append(box);
    }
    const tk = data.settings?.ticker || "";
    ticker.hidden = !tk; ticker.replaceChildren(el("span", "", tk));
  };
  const announce = () => {
    if (!queue.length) return;
    const c = queue.shift();
    const big = now.querySelector(".qs-big");
    if (big) { big.classList.remove("is-flash"); void big.offsetWidth; big.classList.add("is-flash"); }
    if (unlocked) {
      if (data.settings?.chime !== false) chime(2);
      if (data.settings?.voice !== false) setTimeout(() => speak(t("{num} numara, {room}", { num: spoken(c.label), room: c.room })), 1300);
    }
    setTimeout(announce, 5200);
  };
  const poll = async () => {
    clearTimeout(timer);
    try {
      const j = await api(`/api/queue-screen/${encodeURIComponent(boot.token)}?rev=${rev}`);
      offset = j.now * 1000 - Date.now(); failures = 0; offline.hidden = true;
      if (!j.same) {
        data = j; rev = j.rev;
        const keys = new Map((j.calls || []).map(c => [c.id + ":" + c.recalls, c]));
        if (seen === null) seen = new Set(keys.keys());
        else {
          const fresh = [...keys].filter(([k, c]) => !seen.has(k) && c.calledAt && j.now - c.calledAt < 90).map(([, c]) => c).reverse();
          keys.forEach((_, k) => seen.add(k));
          const idle = !queue.length; queue.push(...fresh); render(); if (idle && fresh.length) announce();
          timer = setTimeout(poll, 3000); return;
        }
        render();
      }
    } catch (e) {
      failures++;
      if (e.status === 404) { root.replaceChildren(el("p", "qs-fatal", t("Ekran bağlantısı geçersiz veya kaldırılmış."))); return; }
      offline.textContent = t("Bağlantı kesildi, yeniden deneniyor…"); offline.hidden = failures < 2;
    }
    timer = setTimeout(poll, failures ? Math.min(30000, 3000 * failures) : 3000);
  };
  poll();
}

// ------------------------------------------------------------------ Kiosk
function kiosk() {
  let info = null, busy = false, back = 0;
  const show = async () => {
    clearTimeout(back);
    root.replaceChildren(el("p", "qs-empty", "…"));
    try { info = await api(`/api/queue-kiosk/${encodeURIComponent(boot.token)}`); }
    catch (e) { root.replaceChildren(el("p", "qs-fatal", e.status === 404 ? t("Ekran bağlantısı geçersiz veya kaldırılmış.") : e.message)); setTimeout(show, 15000); return; }
    const wrap = el("div", "qs-kiosk");
    wrap.append(el("h1", "qs-clinic", info.clinic), el("h2", "qs-kiosk-title", t("Sıra numarası al")));
    if (!info.open) { wrap.append(el("p", "qs-fatal", t("Kiosktan numara alma şu an kapalı. Lütfen resepsiyona başvurun."))); root.replaceChildren(wrap); setTimeout(show, 60000); return; }
    const lab = el("label", "qs-field"), inp = el("input");
    inp.maxLength = 40; inp.autocomplete = "off"; inp.placeholder = t("Hasta adı (isteğe bağlı)"); inp.setAttribute("aria-label", t("Hasta adı (isteğe bağlı)"));
    lab.append(inp);
    const pick = el("div", "qs-pick"); pick.setAttribute("role", "group"); pick.setAttribute("aria-label", t("Hizmet seçin"));
    for (const l of info.lines) {
      const b = el("button", "qs-pick-btn"); b.type = "button";
      b.append(el("b", "", l.k), el("span", "", l.name));
      b.onclick = () => take(l.k, inp.value.trim(), b);
      pick.append(b);
    }
    wrap.append(el("p", "qs-hint", t("Hizmet seçin")), pick, lab);
    root.replaceChildren(wrap);
  };
  const take = async (line, pet, btn) => {
    if (busy) return; busy = true; btn.disabled = true; btn.lastChild.textContent = t("Numara alınıyor…");
    try {
      const r = await api(`/api/queue-kiosk/${encodeURIComponent(boot.token)}`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ line, pet }) });
      const url = `${location.origin}/sira/takip/${r.track}${boot.lang !== "tr" ? "?lang=" + boot.lang : ""}`;
      const done = el("div", "qs-kiosk qs-ticket");
      done.append(el("p", "qs-hint", t("Numaranız")), el("div", "qs-num", r.label), el("p", "qs-ahead", t("Önünüzde {n} kişi var", { n: r.ahead })));
      try {
        const { qrSvg } = await import("/qr.js?v=1");
        const q = el("div", "qs-qr"); q.innerHTML = qrSvg(url, { size: 220, margin: 2, label: t("Sıra takibi") });
        done.append(q, el("p", "qs-hint", t("Sıranızı telefonunuzdan izlemek için QR kodu okutun")));
      } catch {}
      const again = el("button", "qs-again", t("Yeni numara al")); again.type = "button"; again.onclick = show;
      done.append(again);
      root.replaceChildren(done);
      chime();
      back = setTimeout(show, 25000);
    } catch (e) {
      root.append(el("p", "qs-error", e.message));
      setTimeout(show, 4000);
    } finally { busy = false; }
  };
  show();
}

// ------------------------------------------------------------------ Hasta sahibi takibi
function track() {
  let last = "", armed = false, timer = 0;
  const card = el("div", "qs-track");
  const arm = el("button", "qs-arm", t("Çağrıldığınızda ses ve titreşim için dokunun")); arm.type = "button";
  arm.onclick = () => { armed = true; chime(); arm.remove(); keepAwake(); };
  root.replaceChildren(card, arm, el("p", "qs-foot", t("Sayfa kendiliğinden yenilenir.")));
  const poll = async () => {
    clearTimeout(timer);
    let next = 15000;
    try {
      const j = await api(`/api/queue-track/${encodeURIComponent(boot.token)}`);
      card.replaceChildren(el("p", "qs-clinic", j.clinic), el("p", "qs-hint", t("Sıranız")), el("div", "qs-num", j.label));
      if (j.line) card.append(el("p", "qs-line-n", j.line));
      const msg = el("p", "qs-state");
      card.dataset.status = j.status;
      if (j.status === "waiting") {
        msg.textContent = t("Önünüzde {n} kişi var", { n: j.ahead });
        card.append(msg);
        if (j.est != null) card.append(el("p", "qs-hint", t("Tahmini bekleme: yaklaşık {m} dk", { m: j.est })));
        next = j.ahead <= 2 ? 6000 : 12000;
      } else if (j.status === "called") {
        msg.textContent = t("Sıra sizde!"); card.append(msg, el("p", "qs-room", t("Lütfen {room} bölümüne geçin", { room: j.room })));
        next = 8000;
      } else if (j.status === "serving") { msg.textContent = t("Hizmetiniz sürüyor"); card.append(msg); next = 20000; }
      else if (j.status === "done") { msg.textContent = t("Tamamlandı. Geçmiş olsun!"); card.append(msg); next = 0; }
      else if (j.status === "noshow") { msg.textContent = t("Çağrıldınız ama gelmediniz. Lütfen resepsiyona başvurun."); card.append(msg); next = 20000; }
      else { msg.textContent = t("Bu numara iptal edildi."); card.append(msg); next = 0; }
      const key = j.status + j.label;
      if (last && key !== last && j.status === "called" && armed) { chime(3); try { navigator.vibrate?.([400, 200, 400, 200, 600]); } catch {} }
      last = key;
    } catch (e) {
      if (e.status === 404) { card.replaceChildren(el("p", "qs-fatal", t("Sıra bilgisi bulunamadı veya süresi doldu."))); arm.remove(); return; }
      next = 20000;
    }
    if (next) timer = setTimeout(poll, next);
  };
  document.addEventListener("visibilitychange", () => { if (document.visibilityState === "visible") poll(); });
  poll();
}

({ tv, kiosk, track })[boot.mode]?.();
