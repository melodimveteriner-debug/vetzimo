// Büyükbaş saha güzergahı: "Bugün yapılacaklar" ajandası, başlangıç konumu, gerçek yol ağına göre rota (en yakından en uzağa),
// yola çıktı / yaklaştı / vardı takibi ve işletme konumunun bir kez kaydı.
// Yol süreleri telefonda/tarayıcıda Türkiye yol ağı verisiyle (OpenStreetMap, visit-road-worker.js) hesaplanır — kuş uçuşu değildir.
// Yol verisi yüklenemezse rota yine kurulur ama mesafeler "tahmini" olarak işaretlenir.

const WORKER = "/visit-road-worker.js?v=50";
const MAX_STOPS = 25;
let live = null;      // {visit, farm, watch, timer, line, tail, seconds, last, info}
let worker = null, reqId = 0;

const meters = (a, b) => { const r = 6371000, p = Math.PI / 180, x = (b.lon - a.lon) * p * Math.cos((a.lat + b.lat) * p / 2), y = (b.lat - a.lat) * p; return Math.sqrt(x * x + y * y) * r; };
const km = m => m == null ? "—" : m >= 1000 ? (m / 1000).toLocaleString(undefined, {maximumFractionDigits: 1}) + " km" : Math.round(m) + " m";
const mins = s => s == null ? "—" : s >= 3600 ? Math.floor(s / 3600) + " sa " + Math.round((s % 3600) / 60) + " dk" : Math.max(1, Math.round(s / 60)) + " dk";
const hhmm = d => String(d.getHours()).padStart(2, "0") + ":" + String(d.getMinutes()).padStart(2, "0");
const plain = s => { const d = document.createElement("textarea"); d.innerHTML = s; return d.value; };

function road(points) {
  return new Promise(resolve => {
    try { worker ??= new Worker(WORKER); } catch { return resolve({error: "worker"}); }
    const id = ++reqId;
    const t = setTimeout(() => { worker.removeEventListener("message", done); resolve({error: "timeout"}); }, 45000);
    const done = ({data}) => { if (data.request !== id) return; clearTimeout(t); worker.removeEventListener("message", done); resolve(data); };
    worker.addEventListener("message", done);
    worker.postMessage({request: id, points});
  });
}

function here(opts = {}) {
  return new Promise((ok, no) => {
    if (!navigator.geolocation) return no(new Error("geo"));
    navigator.geolocation.getCurrentPosition(ok, no, {enableHighAccuracy: true, maximumAge: 20000, timeout: 20000, ...opts});
  });
}

// Tek bacak (bulunduğum yer → işletme): kalan mesafeyi rota çizgisi üzerinden ölçmek için çizgi ve kuyruk mesafeleri.
async function leg(from, to) {
  const d = await road([from, to]);
  const l = d.matrix?.[0]?.[0];
  if (d.error || !l) return null;
  const line = l.path.map(i => ({lat: d.positions[i][0] / 1e6, lon: d.positions[i][1] / 1e6}));
  const tail = [0]; for (let i = line.length - 2; i >= 0; i--) tail.unshift(tail[0] + meters(line[i], line[i + 1]));
  return {line, tail, meters: l.meters, seconds: l.seconds};
}
function leftOn(r, pos) {
  if (!r) return null;
  const p = {lat: pos.coords.latitude, lon: pos.coords.longitude};
  let best = -1, gap = Infinity;
  for (let i = 0; i < r.line.length; i++) { const d = meters(p, r.line[i]); if (d < gap) { gap = d; best = i; } }
  if (gap > 250) return null;
  const left = Math.round(r.tail[best] + gap), total = Math.max(1, r.tail[0]);
  return {roadMeters: left, roadSeconds: Math.round(r.seconds * left / total)};
}

export async function mountRoute(box, H) {
  const {get, post, T, esc, fmtD, chip, toast, canWrite} = H;
  const st = mountRoute.state ||= {day: "", from: "base", plan: null};
  const d = await get({view: "ext.route.day", day: st.day});
  st.day = d.day;
  if (st.plan && st.plan.day !== d.day) st.plan = null;
  const stops = d.stops, located = stops.filter(s => s.located && s.state !== "tamam"), missing = stops.filter(s => !s.located && s.state !== "tamam");
  const calls = stops.filter(s => s.source === "cagri" && s.state !== "tamam"), urgent = calls.filter(s => s.urgent).length;
  const plan = st.plan, legOf = id => plan?.legs.find(l => l.id === id);
  const stateChip = s => chip(T({planli: "Planlı", yolda: "Yolda", vardi: "Vardı", tamam: "Tamamlandı"}[s.state]), {tamam: "ok", yolda: "warn", vardi: "ok"}[s.state] || "");
  const nav = s => s.located ? `https://www.google.com/maps/dir/?api=1&destination=${s.lat},${s.lng}&travelmode=driving` : "";
  const shift = n => { const x = new Date(d.day + "T12:00:00"); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };

  box.innerHTML = `<div class="lr-route">
    <header class="lro-head">
      <div><h2>${T("Güzergah ve bugün yapılacaklar")}</h2><p class="lv-muted">${T("İşletmeler gerçek yol mesafesine göre en yakından en uzağa sıralanır; yola çıktığınızda ve yaklaştığınızda çiftliğe SMS gider.")}</p></div>
      <div class="lro-day"><button type="button" class="button small" data-day="${shift(-1)}" aria-label="${T("Önceki gün")}">‹</button>
        <input type="date" value="${esc(d.day)}" data-day-in aria-label="${T("Gün")}"><button type="button" class="button small" data-day="${shift(1)}" aria-label="${T("Sonraki gün")}">›</button>
        ${d.day !== d.today ? `<button type="button" class="lv-link" data-day="${d.today}">${T("Bugün")}</button>` : ""}</div>
    </header>
    <div class="lr-kpis">
      <div class="lr-kpi"><b>${stops.filter(s => s.state !== "tamam").length}</b><span>${T("Durak")}</span></div>
      <div class="lr-kpi ${urgent ? "late" : calls.length ? "now" : ""}"><b>${calls.length}</b><span>${T("Çiftlik çağrısı")}${urgent ? ` · ${urgent} ${T("acil")}` : ""}</span></div>
      <div class="lr-kpi"><b>${plan ? km(plan.meters) : "—"}</b><span>${T("Toplam yol")}${plan?.estimate ? " (" + T("tahmini") + ")" : ""}</span></div>
      <div class="lr-kpi"><b>${plan ? mins(plan.seconds) : "—"}</b><span>${T("Sürüş süresi")}</span></div>
    </div>
    ${live ? `<div class="lro-live" role="status"><span class="lro-pulse"></span><div><b>${T("Yoldasınız")}: ${esc(live.farm)}</b><span data-live>${esc(live.info || T("Konum alınıyor…"))}</span></div>
      <button type="button" class="button primary small" data-arrive="${esc(live.visit)}">${T("Vardım")}</button><button type="button" class="lv-link" data-live-stop>${T("Takibi durdur")}</button></div>` : ""}
    <section class="lv-card lro-start"><header><h2>${T("Başlangıç noktası")}</h2></header>
      <div class="lro-pad">
        <label class="lv-check"><input type="radio" name="lro-from" value="base" ${st.from === "base" ? "checked" : ""} ${d.base ? "" : "disabled"}><span>${d.base ? `${T("Kayıtlı başlangıç")}: <b>${esc(d.base.label)}</b>` : T("Kayıtlı başlangıç yok")}</span></label>
        <label class="lv-check"><input type="radio" name="lro-from" value="here" ${st.from === "here" || !d.base ? "checked" : ""}><span>${T("Şu anki konumumdan başla")}</span></label>
        <div class="lv-actions">${canWrite ? `<button type="button" class="button" data-base>📍 ${T(d.base ? "Başlangıç konumunu güncelle" : "Bulunduğum yeri başlangıç olarak kaydet")}</button>` : ""}
          <button type="button" class="button primary" data-plan ${located.length ? "" : "disabled"}>🧭 ${T("Rotayı oluştur")}</button>
          ${plan ? `<a class="button" target="_blank" rel="noopener" href="${esc(plan.gmaps)}">${T("Navigasyonda aç")}</a>` : ""}
          ${canWrite ? `<button type="button" class="button" data-new>${T("Ziyaret planla")}</button>` : ""}</div>
        <p class="lv-muted" data-plan-st aria-live="polite">${plan ? (plan.estimate ? T("Yol verisi bu bölge için yüklenemedi; süreler tahmini.") : T("Rota gerçek yol ağına göre hesaplandı.")) + " " + T("Başlangıç") + " " + plan.startAt : located.length ? "" : T("Rotaya girecek konumu kayıtlı işletme yok.")}</p>
      </div>
      ${plan ? `<div class="lro-map">${mapSvg(plan, stops, esc)}</div>` : ""}
    </section>
    ${missing.length ? `<p class="lro-warn">⚠ ${missing.length} ${T("işletmenin konumu kayıtlı değil, rotaya alınmadı. Vardığınızda \"Vardım\" deyince konum bir kez otomatik kaydedilir.")}</p>` : ""}
    <ol class="lro-stops">${stops.length ? stops.map(s => { const l = legOf(s.id); return `<li class="lro-stop ${s.state} ${s.urgent ? "urgent" : ""}" data-stop="${esc(s.id)}">
      <span class="lro-n">${l ? l.n : s.state === "tamam" ? "✓" : "•"}</span>
      <div class="lro-main">
        <div class="lro-top"><a href="#buyukbas/isletme/${esc(s.farm_id)}"><b>${esc(s.farm)}</b></a>${s.source === "cagri" ? chip(s.urgent ? T("Acil çağrı") : T("Çiftlik çağrısı"), s.urgent ? "danger" : "warn") : ""}${stateChip(s)}${s.tm ? chip("⏰ " + esc(s.tm)) : ""}</div>
        <p>${esc(s.purpose || "")}</p>
        <p class="lv-muted">${[s.owner_name, s.address].filter(Boolean).map(esc).join(" · ")}${s.phone ? ` · <a href="tel:${esc(s.phone)}">${esc(s.phone)}</a>` : ""}</p>
        ${l ? `<p class="lro-leg">🚗 ${km(l.meters)} · ${mins(l.seconds)} · ${T("varış")} ~${l.at}</p>` : ""}
        ${s.state === "yolda" && s.eta_s != null ? `<p class="lro-leg">${T("Kalan")}: ${km(+s.dist_m)} · ${mins(+s.eta_s)}${+s.approach_sent ? " · " + T("çiftliğe \"yaklaştı\" bildirildi") : ""}</p>` : ""}
        ${!s.located ? `<p class="lro-warn small">${T("Konum yok")}</p>` : ""}
      </div>
      <div class="lro-acts">${canWrite && s.state !== "tamam" ? `${s.state === "planli" ? `<button type="button" class="button small primary" data-go="${esc(s.id)}">${T("Yola çık")}</button>` : ""}
        ${s.state === "yolda" || s.state === "planli" ? `<button type="button" class="button small" data-arrive="${esc(s.id)}">${T("Vardım")}</button>` : ""}
        <button type="button" class="button small" data-done="${esc(s.id)}">${T("Tamamlandı")}</button>
        ${!s.located ? `<button type="button" class="lv-link" data-locate="${esc(s.farm_id)}">📍 ${T("Konumu buraya kaydet")}</button>` : ""}` : ""}
        ${s.located ? `<a class="lv-link" target="_blank" rel="noopener" href="${nav(s)}">${T("Yol tarifi")}</a>` : ""}
        ${canWrite ? `<button type="button" class="lv-link" data-edit="${esc(s.id)}">${T("Düzenle")}</button>` : ""}</div></li>`; }).join("") : `<li class="lv-muted lv-pad">${T("Bu gün için planlı ziyaret yok.")}</li>`}</ol>
    ${d.suggest.length ? `<section class="lv-card"><header><h2>${T("Bugün işi olan işletmeler")}</h2></header><div class="lv-list">${d.suggest.map(x => `<div class="lv-row"><b>${esc(x.farm)}</b>
      <span>${x.count} ${T("iş")}${x.late ? ` · <span class="lv-warn">${x.late} ${T("gecikmiş")}</span>` : ""}</span><span class="lv-muted">${x.titles.map(esc).join(" · ")}</span>
      ${canWrite ? `<button type="button" class="button small" data-add="${esc(x.farm_id)}">${T("Güzergaha ekle")}</button>` : ""}</div>`).join("")}</div></section>` : ""}
  </div>`;

  const rerender = () => mountRoute(box, H).catch(e => toast(e.message, true));
  box.querySelectorAll("[data-day]").forEach(b => b.onclick = () => { st.day = b.dataset.day; st.plan = null; rerender(); });
  box.querySelector("[data-day-in]").onchange = e => { if (e.target.value) { st.day = e.target.value; st.plan = null; rerender(); } };
  box.querySelectorAll("[name=lro-from]").forEach(r => r.onchange = () => { st.from = r.value; });
  box.querySelector("[data-new]")?.addEventListener("click", () => H.visitForm({day: d.day}));
  box.querySelectorAll("[data-edit]").forEach(b => b.onclick = () => { const s = stops.find(x => x.id === b.dataset.edit); H.visitForm({...s, farm_id: s.farm_id}); });
  const geoFail = e => toast(e?.code === 1 ? T("Konum izni verilmedi. Tarayıcı veya uygulama ayarlarından konum iznini açın.") : T("Konum alınamadı. Açık alanda tekrar deneyin."), true);

  box.querySelector("[data-base]")?.addEventListener("click", async ev => {
    const b = ev.currentTarget; b.disabled = true;
    try { const p = await here({maximumAge: 0}); await post({op: "ext.route.base", lat: p.coords.latitude, lng: p.coords.longitude, label: plain(T("Klinik / ev"))}); toast(T("Başlangıç konumu kaydedildi.")); st.from = "base"; rerender(); }
    catch (e) { e.message && !("code" in e) ? toast(e.message, true) : geoFail(e); } finally { b.disabled = false; }
  });
  box.querySelectorAll("[data-locate]").forEach(b => b.onclick = async () => {
    b.disabled = true;
    try { const p = await here({maximumAge: 0}); if ((p.coords.accuracy || 0) > 150) { toast(T("Konum hassasiyeti düşük. Açık alanda birkaç saniye bekleyip tekrar deneyin."), true); return; }
      const r = await post({op: "ext.route.locate", farm: b.dataset.locate, lat: p.coords.latitude, lng: p.coords.longitude}); toast(r.saved ? T("İşletme konumu kaydedildi.") : T("Bu işletmenin konumu zaten kayıtlı.")); rerender(); }
    catch (e) { "code" in e ? geoFail(e) : toast(e.message, true); } finally { b.disabled = false; }
  });
  box.querySelectorAll("[data-add]").forEach(b => b.onclick = async () => {
    b.disabled = true;
    try { const s = d.suggest.find(x => x.farm_id === b.dataset.add); await post({op: "ext.route.add", farm: b.dataset.add, day: d.day, purpose: plain(s.titles.join(" · ")).slice(0, 290)}); st.plan = null; rerender(); }
    catch (e) { toast(e.message, true); b.disabled = false; }
  });
  box.querySelectorAll("[data-done]").forEach(b => b.onclick = () => H.ask(plain(T("Ziyareti tamamla")), [["summary", "Ziyaret özeti", "textarea", {placeholder: plain(T("Yapılanlar, öneriler, sonraki kontrol"))}]],
    async v => { await post({op: "ext.route.done", visit: b.dataset.done, summary: v.summary || ""}); if (live?.visit === b.dataset.done) stopLive(); }, {label: "Tamamlandı"}));

  // Rota: başlangıç + konumlu duraklar → yol ağı süre matrisi → her adımda en yakın (süre) durak.
  box.querySelector("[data-plan]")?.addEventListener("click", async ev => {
    const b = ev.currentTarget, out = box.querySelector("[data-plan-st]");
    b.disabled = true; out.textContent = T("Bölgenin yol ağı hazırlanıyor, rota hesaplanıyor…");
    try {
      let start;
      if (st.from === "base" && d.base) start = {lat: d.base.lat, lon: d.base.lng, label: d.base.label};
      else { const p = await here(); start = {lat: p.coords.latitude, lon: p.coords.longitude, label: plain(T("Bulunduğunuz yer"))}; }
      const list = located.slice(0, MAX_STOPS);
      const r = await road([start, ...list.map(s => ({lat: s.lat, lon: s.lng}))]);
      const estimate = !!r.error || !r.matrix;
      const cost = (i, j) => { // i: 0 = başlangıç, 1..n durak; j: durak sırası
        const x = !estimate && r.matrix[i]?.[j];
        if (x) return x;
        const a = i === 0 ? start : {lat: list[i - 1].lat, lon: list[i - 1].lng}, c = {lat: list[j].lat, lon: list[j].lng};
        const m = meters(a, c) * 1.35; return {meters: Math.round(m), seconds: Math.round(m / (45 / 3.6)), path: null};
      };
      const left = new Set(list.map((_, j) => j)), order = []; let at = 0;
      while (left.size) { let best = -1; for (const j of left) if (best < 0 || cost(at, j).seconds < cost(at, best).seconds) best = j; order.push(best); left.delete(best); at = best + 1; }
      const t0 = new Date(Math.max(Date.now(), new Date(d.day + "T08:00:00").getTime()));
      let clock = t0.getTime(), sumM = 0, sumS = 0, prev = 0; const legs = [], lines = [];
      order.forEach((j, k) => { const c = cost(prev, j); sumM += c.meters; sumS += c.seconds; clock += c.seconds * 1000;
        legs.push({id: list[j].id, n: k + 1, meters: c.meters, seconds: c.seconds, at: hhmm(new Date(clock))});
        lines.push(c.path && r.positions ? c.path.map(i => [r.positions[i][0] / 1e6, r.positions[i][1] / 1e6]) : [[prev === 0 ? start.lat : list[prev - 1].lat, prev === 0 ? start.lon : list[prev - 1].lng], [list[j].lat, list[j].lng]]);
        clock += 30 * 60000; prev = j + 1; });
      const ordered = order.map(j => list[j]);
      const wp = ordered.slice(0, -1).slice(0, 9).map(s => s.lat + "," + s.lng).join("|"), last = ordered[ordered.length - 1];
      const gmaps = `https://www.google.com/maps/dir/?api=1&origin=${start.lat},${start.lon}&destination=${last.lat},${last.lng}${wp ? "&waypoints=" + encodeURIComponent(wp) : ""}&travelmode=driving`;
      st.plan = {day: d.day, legs, lines, start, meters: sumM, seconds: sumS, estimate, gmaps, startAt: hhmm(t0)};
      if (canWrite) await post({op: "ext.route.order", visits: [...ordered.map(s => s.id), ...stops.filter(s => !ordered.includes(s)).map(s => s.id)]});
      rerender();
    } catch (e) { "code" in e ? geoFail(e) : (out.textContent = e.message); }
    finally { b.disabled = false; }
  });

  // Yola çık: bulunduğum yerden işletmeye yol hesaplanır, sunucu çiftliğe "yola çıktı" SMS'i gönderir; konum 15 sn'de bir paylaşılır.
  box.querySelectorAll("[data-go]").forEach(b => b.onclick = async () => {
    const s = stops.find(x => x.id === b.dataset.go);
    if (live && live.visit !== s.id) stopLive();
    b.disabled = true;
    try {
      const p = await here({maximumAge: 0});
      const r = s.located ? await Promise.race([leg({lat: p.coords.latitude, lon: p.coords.longitude}, {lat: s.lat, lon: s.lng}), new Promise(ok => setTimeout(() => ok(null), 9000))]) : null;
      const res = await post({op: "ext.route.depart", visit: s.id, lat: p.coords.latitude, lng: p.coords.longitude, speed: p.coords.speed, ...(r ? {roadMeters: r.meters, roadSeconds: r.seconds} : {})});
      startLive(s, r, res, H, rerender);
      toast(res.notified?.length ? T("Yola çıktınız. Çiftliğe tahmini varış saatiyle SMS gönderildi.") : T("Yola çıktınız. Çiftlikte bildirim alacak kayıtlı telefon yok."));
      rerender();
    } catch (e) { "code" in e ? geoFail(e) : toast(e.message, true); b.disabled = false; }
  });
  box.querySelectorAll("[data-arrive]").forEach(b => b.onclick = async () => {
    b.disabled = true;
    let p = null; try { p = await here({maximumAge: 0, timeout: 12000}); } catch {}
    try {
      const res = await post({op: "ext.route.arrive", visit: b.dataset.arrive, ...(p ? {lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy} : {})});
      if (live?.visit === b.dataset.arrive) stopLive();
      toast(res.located ? T("Vardınız. İşletmenin konumu ilk kez kaydedildi.") : T("Vardınız. İyi çalışmalar."));
      rerender();
    } catch (e) { toast(e.message, true); b.disabled = false; }
  });
  box.querySelector("[data-live-stop]")?.addEventListener("click", () => { stopLive(); rerender(); });
}

function stopLive() {
  if (!live) return;
  if (live.watch != null) navigator.geolocation.clearWatch(live.watch);
  clearInterval(live.timer);
  live = null;
}

function startLive(s, r, res, H, rerender) {
  stopLive();
  const {post, T} = H;
  live = {visit: s.id, farm: s.farm, route: r, last: 0, pos: null, info: res.eta != null ? `${km(res.dist)} · ~${mins(res.eta)}` : ""};
  const paint = () => { const el = document.querySelector(".lro-live [data-live]"); if (el) el.textContent = live?.info || ""; };
  const send = async () => {
    if (!live?.pos || Date.now() - live.last < 15000) return;
    live.last = Date.now();
    const p = live.pos, x = leftOn(live.route, p);
    if (!x && s.located && !live.rerouting) { live.rerouting = true; leg({lat: p.coords.latitude, lon: p.coords.longitude}, {lat: s.lat, lon: s.lng}).then(n => { if (live) { live.route = n || live.route; live.rerouting = false; } }); }
    try {
      const out = await post({op: "ext.route.update", visit: s.id, lat: p.coords.latitude, lng: p.coords.longitude, speed: p.coords.speed, ...(x || {})});
      if (!live) return;
      live.info = out.eta != null ? `${km(out.dist)} · ~${mins(out.eta)}${out.approach ? " · " + plain(T("çiftliğe \"yaklaştı\" bildirildi")) : ""}` : live.info;
      paint();
    } catch (e) { if (e.status === 409) { stopLive(); rerender(); } }
  };
  live.watch = navigator.geolocation.watchPosition(p => { if (live) { live.pos = p; send(); } }, () => {}, {enableHighAccuracy: true, maximumAge: 5000, timeout: 30000});
  live.timer = setInterval(send, 15000);
}

// Basit rota haritası (SVG): yol çizgileri, numaralı duraklar, başlangıç. Harita karosu yüklenmez (çevrimdışı çalışır).
function mapSvg(plan, stops, esc) {
  const pts = [[plan.start.lat, plan.start.lon], ...plan.lines.flat()];
  let minLat = Math.min(...pts.map(p => p[0])), maxLat = Math.max(...pts.map(p => p[0])), minLon = Math.min(...pts.map(p => p[1])), maxLon = Math.max(...pts.map(p => p[1]));
  const k = Math.cos((minLat + maxLat) / 2 * Math.PI / 180), W = 640, Hh = 300, pad = 26;
  const sx = (maxLon - minLon) * k || 1e-3, sy = (maxLat - minLat) || 1e-3, sc = Math.min((W - 2 * pad) / sx, (Hh - 2 * pad) / sy);
  const X = lon => pad + (lon - minLon) * k * sc + ((W - 2 * pad) - sx * sc) / 2, Y = lat => Hh - pad - (lat - minLat) * sc - ((Hh - 2 * pad) - sy * sc) / 2;
  const path = line => line.map((p, i) => (i ? "L" : "M") + X(p[1]).toFixed(1) + " " + Y(p[0]).toFixed(1)).join("");
  const byId = Object.fromEntries(stops.map(s => [s.id, s]));
  return `<svg viewBox="0 0 ${W} ${Hh}" role="img" aria-label="Rota" preserveAspectRatio="xMidYMid meet">
    ${plan.lines.map((l, i) => `<path class="lro-line ${plan.estimate ? "est" : ""}" style="--i:${i}" d="${path(l)}"/>`).join("")}
    <g class="lro-base"><circle cx="${X(plan.start.lon)}" cy="${Y(plan.start.lat)}" r="9"/><text x="${X(plan.start.lon)}" y="${Y(plan.start.lat) + 4}">⌂</text></g>
    ${plan.legs.map(l => { const s = byId[l.id]; if (!s) return ""; return `<g class="lro-pin ${s.urgent ? "urgent" : ""} ${s.state}"><circle cx="${X(s.lng)}" cy="${Y(s.lat)}" r="11"/><text x="${X(s.lng)}" y="${Y(s.lat) + 4}">${l.n}</text><title>${esc(s.farm)}</title></g>`; }).join("")}
  </svg>`;
}
