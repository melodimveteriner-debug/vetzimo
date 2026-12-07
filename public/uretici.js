// Yetiştirici paneli: veteriner hekimin paylaştığı bağlantı (#belirteç) ile oturumsuz açılır.
// Yalnız bu işletmenin arınma kısıtlarını, yaklaşan işleri, tank eğilimini ve ziyaret özetlerini gösterir.
const root = document.getElementById("upRoot");
const token = location.hash.slice(1);
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const d = s => s ? `${s.slice(8, 10)}.${s.slice(5, 7)}.${s.slice(0, 4)}` : "";
const dt = s => s ? d(s) + (s.length > 10 ? " " + s.slice(11, 16) : "") : "";
async function call(method, body) {
  const r = await fetch("/api/lv-panel", {method, headers: {"X-Panel-Token": token, ...(body ? {"Content-Type": "application/json"} : {})}, body: body ? JSON.stringify(body) : undefined, cache: "no-store"});
  const j = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(j.error || j.message || "Bağlantı kurulamadı.");
  return j;
}
function fail(msg) {
  root.innerHTML = `<section class="up-hero"><div class="up-wave" aria-hidden="true"></div><p class="up-eyebrow">VetZimo</p><h1>Üretici paneli</h1></section><section class="up-card up-empty"><h2>Panel açılamadı</h2><p class="up-muted">${esc(msg)}</p></section>`;
}
async function load() {
  if (!/^[A-Za-z0-9_-]{24,64}$/.test(token)) return fail("Bağlantı eksik veya hatalı. Veteriner hekiminizden yeni bağlantı isteyin.");
  let p;
  try { p = await call("GET"); } catch (e) { return fail(e.message); }
  const total = p.animals.reduce((a, x) => a + x.n, 0);
  const maxL = Math.max(1, ...p.tank.map(t => +t.liters || 0));
  root.innerHTML = `<section class="up-hero"><div class="up-wave" aria-hidden="true"></div><p class="up-eyebrow">VetZimo · Üretici paneli</p><h1>${esc(p.farm.name)}</h1><p class="up-sub">${esc(p.farm.owner || "")}${p.farm.owner ? " · " : ""}${esc(p.farm.kind)}</p>
      <div class="up-stats"><span><b>${total}</b> hayvan</span>${p.animals.map(a => `<span>${esc(a.species)} <b>${a.n}</b></span>`).join("")}${p.nextVisit ? `<span>Sonraki ziyaret: <b>${d(p.nextVisit.day)} ${esc(p.nextVisit.tm || "")}</b></span>` : ""}</div></section>
    <section class="up-card ${p.withdrawals.length ? "up-alert" : ""}"><h2><i>!</i>Süt ve kesim kısıtları</h2>${p.withdrawals.length ? `<p class="up-muted">Bu hayvanların sütü tanka katılmamalı, kesime gönderilmemelidir.</p><ul class="up-list">${p.withdrawals.map(w => `<li><b>${esc(w.tag)}</b><span>${w.milk ? `<span class="up-chip bad">Süt: <b>${w.milk === "bilinmiyor" ? "süre bilinmiyor" : dt(w.milk)}</b></span> ` : ""}${w.meat ? `<span class="up-chip warn">Et: <b>${w.meat === "bilinmiyor" ? "süre bilinmiyor" : dt(w.meat)}</b></span>` : ""}</span></li>`).join("")}</ul>` : `<p class="up-muted"><span class="up-chip ok">✓</span> Şu anda arınma süresinde hayvan yok.</p>`}</section>
    <section class="up-card"><h2><i>✓</i>Önümüzdeki 7 günün işleri</h2>${p.tasks.length ? `<ul class="up-list">${p.tasks.map(t => `<li><span><b>${esc(t.tag)}</b> · <span>${esc(t.title)}</span></span><span class="up-chip">${d(t.due)}</span></li>`).join("")}</ul>` : `<p class="up-muted">Planlı iş yok.</p>`}</section>
    ${p.tank.length ? `<section class="up-card"><h2><i>≈</i>Tank sütü (son 30 gün)</h2><div class="up-tank" role="img" aria-label="Günlük tank litresi">${p.tank.map((t, n) => `<i style="--h:${Math.max(3, t.liters / maxL * 100).toFixed(0)}%;--n:${n}" title="${d(t.day)} · ${Math.round(t.liters)} L${t.scc ? " · SHS " + Math.round(t.scc / 1000) + "k" : ""}"></i>`).join("")}</div><p class="up-muted">Son kayıt: <b>${d(p.tank.at(-1).day)} · ${Math.round(p.tank.at(-1).liters)} L</b></p></section>` : ""}
    <section class="up-card"><h2><i>✎</i>Son ziyaretler</h2>${p.visits.length ? p.visits.map(v => `<div class="up-visit"><b>${d(v.day)}</b> · ${esc(v.vet || "")}${v.purpose ? ` · ${esc(v.purpose)}` : ""}${v.summary ? `<p>${esc(v.summary)}</p>` : ""}</div>`).join("") : `<p class="up-muted">Henüz tamamlanmış ziyaret yok.</p>`}</section>
    <section class="up-card"><h2><i>✉</i>Hekime bildirim gönder</h2><form class="up-form" id="upForm"><div class="up-row"><label>Küpe no (varsa)<input name="tag" maxlength="40" autocomplete="off"></label><label>Adınız<input name="name" maxlength="80" autocomplete="name"></label></div>
      <label>Ne gözlediniz?<textarea name="text" required maxlength="1000" placeholder="Örn. 1234 numaralı inek yem yemiyor, sütü düştü"></textarea></label>
      <label class="up-check"><input type="checkbox" name="urgent"> Acil (hayvan yatıyor, doğum güçlüğü, kanama…)</label><button class="up-btn">Gönder</button><div id="upMsg" aria-live="polite"></div></form>
      <p class="up-muted">Acil durumlarda veteriner hekiminizi telefonla da arayın.</p></section>
    <p class="up-foot"><span>Bağlantı geçerlilik: <b>${d(p.expires)}</b></span> · <span>Güncelleme: <b>${dt(p.generated)}</b></span></p>`;
  const f = document.getElementById("upForm"), msg = document.getElementById("upMsg");
  f.onsubmit = async e => {
    e.preventDefault();
    const b = f.querySelector("button"); b.disabled = true; msg.innerHTML = "";
    try { await call("POST", {tag: f.tag.value, name: f.name.value, text: f.text.value, urgent: f.urgent.checked}); f.reset(); msg.innerHTML = `<p class="up-msg ok">Bildiriminiz hekiminize iletildi.</p>`; }
    catch (er) { msg.innerHTML = `<p class="up-msg bad">${esc(er.message)}</p>`; }
    finally { b.disabled = false; }
  };
}
addEventListener("hashchange", () => location.reload());
load();
