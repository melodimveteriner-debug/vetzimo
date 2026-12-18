// Merkez paneli · SMS ve WhatsApp Business: VetZimo SMS (Netgsm v3 API) ayarları, merkez mesajlarının yolu (demo doğrulama
// kodu, yöneticiye uyarılar, abonelik hatırlatmaları), WhatsApp Cloud API (onaylı şablon), deneme gönderimi, SMS paketleri
// ve gönderim kaydı. Gizli anahtarlar sunucuda şifreli saklanır; ekrana hiçbir zaman geri gönderilmez.
const STYLE = "/center-market.css?v=3";
const h = (tag, cls, text, props = {}) => { const n = Object.assign(document.createElement(tag), props); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
const css = () => { if (!document.querySelector(`link[href="${STYLE}"]`)) document.head.append(Object.assign(document.createElement("link"), {rel: "stylesheet", href: STYLE})); };
const when = t => t ? new Date(t * 1000).toLocaleString("tr-TR", {day: "numeric", month: "short", hour: "2-digit", minute: "2-digit"}) : "—";
const money = c => c == null ? "Teklif ile" : new Intl.NumberFormat("tr-TR", {style: "currency", currency: "TRY"}).format(c / 100);
const lab = (text, input, note) => { const l = h("label", "mk-label"); l.append(h("span", "", text), input); if (note) l.append(h("small", "mk-muted", note)); return l; };
const chk = (label, on) => { const l = h("label", "mk-switch"); const c = h("input", "", null, {type: "checkbox", checked: !!on}); l.append(c, h("span", "", label)); return [l, c]; };
const radios = (name, value, items) => {
  const box = h("div"); box.style.cssText = "display:flex;flex-direction:column;gap:6px;margin:4px 0 10px"; const inputs = [];
  for (const [v, t] of items) { const l = h("label"); l.style.cssText = "display:flex;align-items:center;gap:8px;font-weight:500;cursor:pointer"; const r = h("input", "", null, {type: "radio", name, value: v, checked: value === v}); r.style.cssText = "width:auto;margin:0;flex:none"; inputs.push(r); l.append(r, h("span", "", t)); box.append(l); }
  return [box, () => (inputs.find(i => i.checked) || {}).value];
};
const STATUS = {queued: "Sırada", claimed: "Gönderiliyor", sent: "Gönderildi", failed: "Hata", expired: "Süresi doldu", cancelled: "İptal", unknown: "Belirsiz"};
const DLR = {DELIVERED: "İletildi", NOT_DELIVERED: "İletilmedi", PENDING: "Operatörde"};
const SOURCE = {reminder: "Hatırlatma", bulk: "Toplu", inbox: "Sohbet", test: "Deneme", manual: "Bağlantı/onam", center: "Merkez"};

// ── Detaylı SMS inceleme: tarih, bayi, numara, durum, kanal ve türe göre süzme; günlük/aylık toplam, bayi kredileri, mutabakat.
const STATE = {delivered: "İletildi", sent: "Operatöre iletildi", not_delivered: "İletilmedi", pending: "Bekliyor", failed: "Hatalı", expired: "Süresi doldu", cancelled: "İptal"};
const STATE_TONE = {delivered: "ok", sent: "ok", not_delivered: "bad", failed: "bad", expired: "bad", cancelled: "muted", pending: "wait"};
const REVIEW_CSS = `.mk-sr-filter{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));align-items:end}
.mk-sr-filter .mk-label{margin:0}.mk-sr-quick{display:flex;flex-wrap:wrap;gap:6px}
.mk-sr-tag{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.76rem;font-weight:700;white-space:nowrap;border:1px solid transparent}
.mk-sr-tag.ok{color:var(--mk-ok);background:color-mix(in srgb,var(--mk-ok) 13%,transparent)}
.mk-sr-tag.bad{color:#d9483b;background:color-mix(in srgb,#d9483b 13%,transparent)}
.mk-sr-tag.wait{color:var(--mk-warn);background:color-mix(in srgb,var(--mk-warn) 14%,transparent)}
.mk-sr-tag.muted{color:var(--mk-muted);border-color:var(--mk-line)}
.mk-sr-kpis .mk-kpi strong{font-size:1.35rem}.mk-sr-kpis .mk-kpi.ok strong{color:var(--mk-ok)}.mk-sr-kpis .mk-kpi.bad strong{color:#d9483b}.mk-sr-kpis .mk-kpi.wait strong{color:var(--mk-warn)}
.mk-sr-bar{display:flex;gap:2px;width:120px;height:8px}.mk-sr-bar i{display:block;height:100%;border-radius:4px}.mk-sr-bar .o{background:var(--mk-ok)}.mk-sr-bar .b{background:#d9483b}.mk-sr-bar .w{background:var(--mk-warn)}
.mk-sr-note{padding:10px 12px;border-radius:12px;font-size:.86rem;border:1px solid var(--mk-line)}.mk-sr-note.ok{border-color:color-mix(in srgb,var(--mk-ok) 45%,transparent);background:color-mix(in srgb,var(--mk-ok) 8%,transparent)}
.mk-sr-note.bad{border-color:color-mix(in srgb,#d9483b 45%,transparent);background:color-mix(in srgb,#d9483b 8%,transparent)}
.mk-sr-pager{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between}
.mk-sr-link{border:0;background:none;padding:0;font:inherit;color:var(--mk-accent);cursor:pointer;text-align:left;text-decoration:underline;text-underline-offset:2px}
.mk-sr-wrap{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden;white-space:normal;min-width:160px;max-width:380px;overflow-wrap:anywhere;line-height:1.35}
.mk-sr-sec{display:grid;gap:10px;grid-template-columns:minmax(0,1fr);min-width:0}.mk-sr-sec>*{min-width:0}.mk-sr-sec h4{font-size:.95rem}`;
const nf = n => Number(n || 0).toLocaleString("tr-TR");
const ymd = d => d.toLocaleDateString("sv-SE", {timeZone: "Europe/Istanbul"});
const sum = (c, keys) => keys.reduce((a, k) => a + (c[k] || 0), 0);
const OK = ["delivered", "sent"], BAD = ["not_delivered", "failed", "expired", "cancelled"];

function mountReview(call) {
  if (!document.getElementById("mk-sms-review-css")) document.head.append(Object.assign(document.createElement("style"), {id: "mk-sms-review-css", textContent: REVIEW_CSS}));
  const sec = h("section", "mk-card mk-sr-sec");
  const filter = {from: "", to: "", partner: "", phone: "", state: "", channel: "", source: "", page: 1};
  const form = h("form", "mk-sr-filter", null, {noValidate: true});
  const from = h("input", "mk-input", null, {type: "date"}), to = h("input", "mk-input", null, {type: "date"});
  const partner = h("select", "mk-input"); partner.append(new Option("Tüm bayiler ve merkez", ""));
  const phone = h("input", "mk-input", null, {type: "search", inputMode: "tel", placeholder: "05xx… (en az 4 hane)", autocomplete: "off", maxLength: 20});
  const state = h("select", "mk-input");
  for (const [v, t] of [["", "Tüm durumlar"], ["ok", "Gönderilenler (tümü)"], ["delivered", "İletildi"], ["sent", "Operatöre iletildi (rapor bekleniyor)"], ["bad", "Gönderilemeyenler (tümü)"],
    ["not_delivered", "İletilmedi (operatör teslim edemedi)"], ["failed", "Hatalı"], ["expired", "Süresi doldu"], ["cancelled", "İptal"], ["pending", "Bekliyor (sırada)"]]) state.append(new Option(t, v));
  const channel = h("select", "mk-input"); for (const [v, t] of [["", "SMS ve WhatsApp"], ["sms", "SMS (Netgsm)"], ["whatsapp", "WhatsApp Business"]]) channel.append(new Option(t, v));
  const source = h("select", "mk-input"); source.append(new Option("Tüm türler", "")); for (const [v, t] of Object.entries(SOURCE)) source.append(new Option(t, v));
  const go = h("button", "mk-btn primary", "Süz", {type: "submit"}), clear = h("button", "mk-btn", "Temizle", {type: "button"});
  const btns = h("div", "mk-sr-quick"); btns.append(go, clear);
  form.append(lab("Başlangıç", from), lab("Bitiş", to), lab("Bayi", partner), lab("Numara", phone), lab("Durum", state), lab("Kanal", channel), lab("Tür", source), btns);
  const quick = h("div", "mk-sr-quick");
  const now = () => new Date();
  const ranges = [["Bugün", () => [now(), now()]], ["Son 7 gün", () => [new Date(Date.now() - 6 * 864e5), now()]], ["Bu ay", () => { const d = new Date(ymd(now()) + "T12:00:00"); d.setDate(1); return [d, now()]; }],
    ["Geçen ay", () => { const d = new Date(ymd(now()) + "T12:00:00"); d.setDate(0); const s = new Date(d); s.setDate(1); return [s, d]; }], ["Son 12 ay", () => { const d = new Date(ymd(now()) + "T12:00:00"); d.setMonth(d.getMonth() - 11); d.setDate(1); return [d, now()]; }]];
  for (const [t, fn] of ranges) { const b = h("button", "mk-btn small", t, {type: "button"}); b.addEventListener("click", () => { const [a, z] = fn(); from.value = ymd(a); to.value = ymd(z); submit(); }); quick.append(b); }
  const out = h("div", "mk-sr-sec"), state$ = h("p", "mk-muted", "Yükleniyor…", {role: "status"});
  sec.append(h("h3", "", "Detaylı SMS inceleme"),
    h("p", "mk-muted", "Merkezden (Netgsm ve WhatsApp Business) giden tüm mesajlar. Kredi yalnız gönderilen mesajdan düşer: hatalı, süresi dolan, iptal edilen ve operatörün teslim edemediği (iletilmedi) mesajların kredisi bayiye otomatik iade edilir. Sırada bekleyen mesajın kredisi ayrılır ama kalan krediden düşmez."),
    form, quick, state$, out);
  const submit = () => { Object.assign(filter, {from: from.value, to: to.value, partner: partner.value, phone: phone.value.trim(), state: state.value, channel: channel.value, source: source.value, page: 1}); load(); };
  form.addEventListener("submit", e => { e.preventDefault(); submit(); });
  clear.addEventListener("click", () => { for (const i of [from, to, phone]) i.value = ""; for (const i of [partner, state, channel, source]) i.value = ""; submit(); });
  const setAndLoad = patch => { Object.assign(filter, patch, {page: patch.page || 1}); if ("partner" in patch) partner.value = patch.partner; if ("phone" in patch) phone.value = patch.phone; if ("state" in patch) state.value = patch.state; load(); sec.scrollIntoView({block: "start", behavior: "smooth"}); };
  let seq = 0, optsDone = false;
  async function load() {
    const my = ++seq; go.disabled = true; state$.textContent = "Yükleniyor…"; state$.classList.remove("mk-error");
    try {
      const q = new URLSearchParams(Object.entries(filter).filter(([, v]) => v !== "" && v != null).map(([k, v]) => [k, String(v)]));
      const r = await call("sms-provider-report" + (q.toString() ? "?" + q : ""));
      if (my !== seq) return;
      if (!optsDone || partner.options.length < 2) { for (const o of r.partnerOptions || []) partner.append(new Option(o.name, o.id)); optsDone = true; }
      from.value = r.filter.from; to.value = r.filter.to; partner.value = r.filter.partner || ""; filter.from = r.filter.from; filter.to = r.filter.to; filter.page = r.filter.page;
      state$.textContent = "Aralık: " + r.filter.from.split("-").reverse().join(".") + " – " + r.filter.to.split("-").reverse().join(".") + " · güncellendi " + when(r.generatedAt);
      out.replaceChildren(...render(r));
    } catch (e) { if (my === seq) { state$.textContent = e.message; state$.classList.add("mk-error"); } }
    finally { if (my === seq) go.disabled = false; }
  }
  const table = (head, rows, numeric = []) => {
    const w = h("div", "mk-table"), t = h("table"), th = h("thead"), tr = h("tr");
    head.forEach((x, i) => { const c = h("th", numeric.includes(i) ? "n" : "", x); c.scope = "col"; tr.append(c); }); th.append(tr);
    const tb = h("tbody"); for (const r of rows) { const row = h("tr"); r.forEach((x, i) => { const c = h("td", numeric.includes(i) ? "n" : ""); if (x instanceof Node) c.append(x); else c.textContent = x; row.append(c); }); tb.append(row); }
    t.append(th, tb); w.append(t); return w;
  };
  const tag = st => h("span", "mk-sr-tag " + (STATE_TONE[st] || "muted"), STATE[st] || st);
  const bar = c => { const all = Math.max(1, sum(c, Object.keys(STATE))), b = h("div", "mk-sr-bar"); b.setAttribute("aria-hidden", "true");
    for (const [cls, n] of [["o", sum(c, OK)], ["b", sum(c, BAD)], ["w", c.pending || 0]]) if (n) { const i = h("i", cls); i.style.width = Math.max(4, n / all * 100) + "%"; b.append(i); } return b; };
  function render(r) {
    const t = r.totals, c = t.count, pr = r.periods, cr = r.credit, parts = [];
    // Dönem özetleri (tarih süzgecinden bağımsız)
    const per = h("div", "mk-kpis mk-sr-kpis");
    const kpi = (label, value, note, tone) => { const k = h("div", "mk-kpi" + (tone ? " " + tone : "")); k.append(h("span", "", label), h("strong", "", value), note ? h("small", "", note) : ""); return k; };
    per.append(kpi("Bugün gönderilen", nf(pr.today.sent), nf(pr.today.units) + " SMS parçası · " + nf(pr.today.bad) + " gönderilemedi", "ok"),
      kpi("Bu ay gönderilen", nf(pr.month.sent), nf(pr.month.units) + " SMS parçası · " + nf(pr.month.bad) + " gönderilemedi", "ok"),
      kpi("Tüm zamanlar", nf(pr.all.sent), nf(pr.all.units) + " SMS parçası · " + nf(pr.all.bad) + " gönderilemedi"),
      kpi("Şu an sırada", nf(pr.queued), "gönderilmeyi bekleyen mesaj", pr.queued ? "wait" : ""));
    parts.push(h("h4", "", "Günlük · aylık · toplam"), per);
    // Seçili aralık
    const rk = h("div", "mk-kpis mk-sr-kpis");
    rk.append(kpi("Toplam mesaj", nf(t.messages), nf(t.parts) + " SMS parçası"),
      kpi("Gönderilen", nf(sum(c, OK)), nf(c.delivered) + " iletildi · " + nf(c.sent) + " rapor bekleniyor", "ok"),
      kpi("Gönderilemeyen", nf(sum(c, BAD)), nf(c.not_delivered) + " iletilmedi · " + nf(c.failed) + " hatalı · " + nf(c.expired) + " süresi doldu · " + nf(c.cancelled) + " iptal", sum(c, BAD) ? "bad" : ""),
      kpi("Bekliyor", nf(c.pending), nf(t.creditPending) + " kredi ayrıldı", c.pending ? "wait" : ""),
      kpi("Harcanan kredi", nf(t.creditSpent), "gönderilen bayi SMS'leri"),
      kpi("İade edilen kredi", nf(t.creditRefunded), "gönderilemeyen bayi SMS'leri"));
    parts.push(h("h4", "", "Seçili aralık"), rk);
    // Kredi durumu
    const ck = h("div", "mk-kpis mk-sr-kpis");
    ck.append(kpi("Yüklenen kredi", nf(cr.loaded), "satın alınan + tanımlanan"), kpi("Gönderilen (düşen)", nf(cr.spent), "yalnız gönderilen SMS'ler", "ok"),
      kpi("Bekleyen (ayrılan)", nf(cr.pending), "gönderilemezse iade edilir", cr.pending ? "wait" : ""), kpi("İade edilen", nf(cr.refunded), "gönderilemeyen mesajlar"),
      kpi("Kalan", nf(cr.left), "yüklenen − gönderilen"), kpi("Hemen kullanılabilir", nf(cr.available), "kalan − bekleyen"));
    parts.push(h("h4", "", r.filter.partner ? "Kredi durumu (seçili bayi, tüm zamanlar)" : "Kredi durumu (tüm bayiler, tüm zamanlar)"), ck);
    parts.push(r.mismatch.length
      ? h("p", "mk-sr-note bad", "Mutabakat uyarısı (son 90 gün): " + r.mismatch.map(x => x.name + " · defter ile gönderim kayıtları arasında " + nf(Math.abs(x.mismatch)) + " kredi " + (x.mismatch > 0 ? "fazla düşüm" : "eksik düşüm")).join("; ") + ". Bayinin kredi defterini Ek paketler sekmesinden kontrol edin.")
      : h("p", "mk-sr-note ok", "✓ Mutabakat tamam: son 90 günde bayilerden düşülen her kredi, gönderilmiş ya da sırada bekleyen bir mesaja karşılık geliyor; gönderilemeyenlerin tamamı iade edilmiş."));
    // Bayiler
    if (r.partners.length) {
      parts.push(h("h4", "", "Bayiler" + (r.partnerCount > r.partners.length ? " (ilk " + r.partners.length + " / " + nf(r.partnerCount) + ")" : "")),
        table(["Bayi", "Aralıkta mesaj", "Gönderilen", "Gönderilemeyen", "Yüklenen", "Gönderilen (düşen)", "Bekleyen", "İade", "Kalan", "Kullanılabilir", "Mutabakat"],
          r.partners.map(p => { const b = h("button", "mk-sr-link", p.name, {type: "button", title: "Bu bayinin mesajlarını göster"}); b.addEventListener("click", () => setAndLoad({partner: p.center ? "center" : p.id}));
            return [b, nf(sum(p.range.count, Object.keys(STATE))), nf(sum(p.range.count, OK)), nf(sum(p.range.count, BAD)), p.center ? "—" : nf(p.loaded), p.center ? "—" : nf(p.spent), p.center ? "—" : nf(p.pending),
              p.center ? "—" : nf(p.refunded), p.center ? "Netgsm hesabı" : nf(p.left), p.center ? "—" : nf(p.available), p.mismatch ? h("span", "mk-sr-tag bad", (p.mismatch > 0 ? "+" : "") + p.mismatch) : h("span", "mk-sr-tag ok", "✓")]; }), [1, 2, 3, 4, 5, 6, 7, 8, 9]));
    }
    // Günlük ve aylık
    const days = r.daily.filter(d => sum(d.count, Object.keys(STATE)));
    const dayRow = (label, d) => [label, bar(d.count), nf(sum(d.count, Object.keys(STATE))), nf(sum(d.count, OK)), nf(d.count.delivered), nf(d.count.not_delivered), nf(d.count.failed + d.count.expired + d.count.cancelled), nf(d.count.pending), nf(d.units), nf(d.credit)];
    const dHead = ["", "", "Toplam", "Gönderilen", "İletildi", "İletilmedi", "Hatalı/süre/iptal", "Bekliyor", "SMS parçası", "Kredi"];
    const dayTable = list => table(["Gün", ...dHead.slice(1)], list.map(d => dayRow(new Date(d.day + "T12:00:00").toLocaleDateString("tr-TR", {day: "numeric", month: "short", year: "numeric", weekday: "short"}), d)), [2, 3, 4, 5, 6, 7, 8, 9]);
    parts.push(h("h4", "", "Günlük" + (days.length > 31 ? " (son 31 gönderim günü)" : "")));
    if (!days.length) parts.push(h("p", "mk-muted", "Bu aralıkta gönderim yok."));
    else {
      const holder = h("div"); holder.append(dayTable(days.slice(0, 31))); parts.push(holder);
      if (days.length > 31) { const more = h("button", "mk-btn small", "Tüm günleri göster (" + days.length + ")", {type: "button"}); more.addEventListener("click", () => { holder.replaceChildren(dayTable(days)); more.remove(); }); parts.push(more); }
    }
    parts.push(h("h4", "", "Aylık (son 12 ay)"), table(["Ay", ...dHead.slice(1)], r.monthly.map(m => dayRow(new Date(m.month + "-15T12:00:00").toLocaleDateString("tr-TR", {month: "long", year: "numeric"}), m)), [2, 3, 4, 5, 6, 7, 8, 9]));
    // Mesajlar
    const pager = h("div", "mk-sr-pager");
    const prev = h("button", "mk-btn small", "‹ Önceki", {type: "button", disabled: r.filter.page <= 1}), next = h("button", "mk-btn small", "Sonraki ›", {type: "button", disabled: r.filter.page >= r.pages});
    prev.addEventListener("click", () => setAndLoad({page: r.filter.page - 1})); next.addEventListener("click", () => setAndLoad({page: r.filter.page + 1}));
    const nav = h("div", "mk-sr-quick"); nav.append(prev, next);
    pager.append(h("span", "mk-muted", nf(r.total) + " mesaj · sayfa " + r.filter.page + " / " + r.pages), nav);
    parts.push(h("h4", "", "Mesajlar"));
    if (!r.list.length) parts.push(h("p", "mk-muted", "Süzgece uyan mesaj yok."));
    else {
      parts.push(table(["Zaman", "Bayi", "Kanal", "Numara", "Tür", "Durum", "Parça", "Kredi", "Ayrıntı", "Mesaj"], r.list.map(x => {
        const ph = h("button", "mk-sr-link", x.phone, {type: "button", title: "Bu numaraya giden tüm mesajlar"}); ph.addEventListener("click", () => setAndLoad({phone: x.phone.replace(/\D/g, "")}));
        const pa = h("button", "mk-sr-link", x.partner, {type: "button", title: "Bu bayinin mesajları"}); pa.addEventListener("click", () => setAndLoad({partner: x.partnerId}));
        const td = h("span", "mk-sr-wrap", x.body); td.title = x.body;
        const info = h("span", "mk-sr-wrap", (x.error || "") + (x.doneAt && !x.error ? "işlem " + when(x.doneAt) : ""));
        return [when(x.at), pa, x.via === "wacloud" ? "WhatsApp Business" : "SMS", ph, SOURCE[x.source] || x.source, tag(x.state), String(x.units || "—"),
          !x.charged ? "—" : (OK.includes(x.state) ? "düştü" : x.state === "pending" ? "ayrıldı" : "iade"), info, td];
      }), [6]));
      parts.push(pager);
    }
    return parts;
  }
  load();
  return sec;
}

export async function mountCenterSms(root, {call}) {
  css();
  const msg = h("p", "mk-status", "", {role: "status"});
  const say = (t, bad) => { msg.textContent = t; msg.classList.toggle("mk-error", !!bad); };
  const run = async (btn, fn) => { btn.disabled = true; try { await fn(); } catch (e) { say(e.message, true); } finally { btn.disabled = false; } };

  let lastPackages = [];
  const review = mountReview(call);
  const draw = data => {
    // Kaydet/deneme yanıtları paket listesini taşımaz: son bilinen liste korunur, eksik alanlar ekranı düşürmez.
    if (Array.isArray(data.packages)) lastPackages = data.packages;
    data = {...data, packages: lastPackages, log: Array.isArray(data.log) ? data.log : []};
    const s = data.settings || {}, st = data.stats || {};
    const wrap = h("div", "mk");
    // ── durum
    const kpis = h("div", "mk-kpis");
    const kpi = (label, value, note) => { const k = h("div", "mk-kpi"); k.append(h("span", "", label), h("strong", "", String(value)), note ? h("small", "", note) : ""); kpis.append(k); };
    kpi("Netgsm", data.ready ? "Açık" : "Kapalı", data.ready ? "Gönderici: " + s.sender : "API anahtarı ve başlık gerekli");
    kpi("WhatsApp Business", data.waReady ? "Açık" : "Kapalı", data.waReady ? "Şablon: " + s.waTemplate : "Merkez mesajları için isteğe bağlı");
    kpi("VetZimo SMS kullanan bayi", data.clinics, "Telefon Bağlantısı › Ayarlar'dan seçilir");
    kpi("Son 30 gün gönderilen", st.sent, st.units + " SMS kredisi · " + st.delivered + " iletildi");
    kpi("Son 30 gün hatalı", st.failed, st.queued ? st.queued + " mesaj sırada" : "Sırada bekleyen yok");
    const bal = h("div", "mk-kpi"); const balVal = h("strong", "", data.balance ? data.balance.value : "—");
    const balBtn = h("button", "mk-btn", "Bakiyeyi sorgula", {type: "button"});
    balBtn.addEventListener("click", () => run(balBtn, async () => { const r = await call("sms-provider-balance"); balVal.textContent = r.balance.value; balNote.textContent = (r.balance.type === "AdetSMS" ? "adet SMS" : r.balance.type || "") + " · az önce"; say("Netgsm bakiyesi alındı."); }));
    const balNote = h("small", "", data.balance ? (data.balance.type === "AdetSMS" ? "adet SMS" : data.balance.type) + " · " + when(data.balanceAt) : "Netgsm hesabınızdaki bakiye");
    bal.append(h("span", "", "Netgsm bakiyesi"), balVal, balNote, balBtn); kpis.append(bal);
    const status = h("section", "mk-card"); status.append(h("h3", "", "Durum"), kpis);
    if (s.lastError) status.append(h("p", "mk-error", "Son hata (" + when(s.lastErrorAt) + "): " + s.lastError));

    // ── Netgsm
    const f = h("form", "mk-card mk-demo", null, {noValidate: true});
    const [enL, en] = chk("VetZimo SMS'i aç (Netgsm)", s.enabled);
    const key = h("input", "mk-input", null, {type: "password", autocomplete: "off", placeholder: s.hasKey ? "Kayıtlı · değiştirmek için yeni anahtarı yazın" : "Netgsm API anahtarı", maxLength: 200});
    const sender = h("input", "mk-input", null, {value: s.sender, maxLength: 11, placeholder: "ör. VETZIMO", autocomplete: "off"});
    const senderList = h("datalist", "", null, {id: "vz-sms-senders"}); sender.setAttribute("list", senderList.id);
    const senderBtn = h("button", "mk-btn", "Netgsm'deki başlıkları getir", {type: "button"});
    senderBtn.addEventListener("click", () => run(senderBtn, async () => {
      const r = await call("sms-provider-senders"); senderList.replaceChildren(...(r.senders || []).map(x => h("option", "", null, {value: x.name})));
      say((r.senders || []).length ? "Başlıklar: " + r.senders.map(x => x.name + (x.usable ? "" : " (kullanılamaz: " + (x.reason || "onaysız") + ")")).join(", ") : "Netgsm'de kayıtlı başlık yok.");
    }));
    const iys = h("select", "mk-input");
    for (const [v, t] of [["NONE", "Bilgilendirme (İYS kontrolü yok) · önerilen"], ["BRAND", "Ticari · marka İYS kontrolü"], ["RETAILER", "Ticari · bayi İYS kontrolü"], ["BRAND_AND_RETAILER", "Ticari · marka + bayi"]]) iys.append(new Option(t, v, false, s.iys === v));
    const optOut = h("input", "mk-input", null, {value: s.optOut || "Ret: iys.org.tr", maxLength: 60, placeholder: "Ret: iys.org.tr"});
    const gift = h("input", "mk-input", null, {type: "number", min: 0, max: 1000, value: s.demoGift});
    const partnerCode = h("input", "mk-input", null, {value: s.partnerCode, maxLength: 40, placeholder: "Netgsm iş ortağı kodu (varsa)"});
    const [centerBox, centerVal] = radios("vz-center-sms", s.centerSms, [["phone", "Merkez telefon hattından (ücretsiz)"], ["netgsm", "Netgsm'den (kurumsal başlıkla)"]]);
    const [rmL, rm] = chk("API anahtarını sil ve Netgsm'i kapat", false);
    const save = h("button", "mk-btn primary", "Netgsm ayarlarını kaydet", {type: "submit"});
    const guide = h("ol", "mk-list");
    for (const t of ["Netgsm panelinde Ayarlar › API Anahtarları bölümünden yeni anahtar oluşturun (yalnız SMS yetkisi yeterli).",
      "Anahtarın IP kısıtlamasına bu sunucunun IP adresini ekleyin; aksi hâlde Netgsm 403 (IP izni yok) döner.",
      "SMS başlığınız Netgsm'de onaylı olmalı; buraya birebir aynı yazın ya da \"başlıkları getir\" ile seçin.",
      "Anahtarı yalnız bu forma yazın: sunucuda şifreli saklanır, ekranda bir daha gösterilmez. E-posta veya sohbetle paylaşmayın.",
      "Kaydettikten sonra aşağıdaki Deneme gönderimi ile kendi numaranıza bir SMS gönderin."]) guide.append(h("li", "", t));
    f.append(h("h3", "", "VetZimo SMS · Netgsm"),
      h("p", "mk-muted", "Açıkken bayiler Telefon Bağlantısı › Ayarlar'da \"SMS'leri VetZimo'dan gönder\" seçeneğini görür. Seçen bayinin SMS'leri (hatırlatma, toplu mesaj, onam ve onay bağlantıları, şifre ve davet mesajları, sohbet yanıtları) aynı şablonlarla Netgsm'den gider; telefon SMS göndermeyi bırakır. Her SMS parçası bayinin aldığı SMS paketinden düşer; gönderilemeyen mesajın kredisi iade edilir."),
      guide, enL,
      lab("Netgsm API anahtarı", key, s.hasKey ? "Kayıtlı. Boş bırakırsanız değişmez." : "Netgsm panelinden kopyalayın."),
      lab("Gönderici başlığı (SMS başlığı)", sender, "En çok 11 karakter, Netgsm'de onaylı olmalı."), senderList, senderBtn,
      lab("Ticari iletilerde İYS kontrolü", iys, "Yalnız ticari iletilere (kampanya, doğum günü kutlaması) uygulanır. Hatırlatma, onam, şifre ve ödeme bilgilendirmeleri her zaman İYS kontrolü olmadan (bilgilendirme) gider. Ticari iletiler zaten yalnız ticari ileti onayı olan alıcılara kuyruğa alınır."),
      lab("Ticari ileti ret satırı", optOut, "Ticari SMS'lerin sonuna otomatik eklenir (yasal ücretsiz ret yolu). Ör. \"Ret: iys.org.tr\". Klinik adı da otomatik eklenir."),
      h("strong", "", "Merkez SMS'leri (demo doğrulama kodu, size gelen uyarılar, abonelik hatırlatmaları)"), centerBox,
      lab("Yeni demoya hediye VetZimo SMS kredisi", gift, "Telefonla doğrulanıp otomatik açılan her demoya bir kez tanımlanır. 0 = yok."),
      lab("İş ortağı kodu", partnerCode, "Netgsm size verdiyse; boş bırakılabilir."), rmL, h("div", "mk-row", null), save);
    f.addEventListener("submit", e => { e.preventDefault(); run(save, async () => {
      draw(await call("sms-provider", {...collectWa(), enabled: en.checked, apiKey: key.value.trim(), sender: sender.value.trim(), iys: iys.value, demoGift: parseInt(gift.value, 10) || 0,
        partnerCode: partnerCode.value.trim(), centerSms: centerVal(), removeKey: rm.checked, optOut: optOut.value.trim()}));
      say("Netgsm ayarları kaydedildi.");
    }); });

    // ── WhatsApp Business
    const w = h("form", "mk-card mk-demo", null, {noValidate: true});
    const [waL, waOn] = chk("WhatsApp Business'ı aç (WhatsApp Cloud API)", s.waEnabled);
    const waToken = h("input", "mk-input", null, {type: "password", autocomplete: "off", maxLength: 600, placeholder: s.hasWaToken ? "Kayıtlı · değiştirmek için yazın" : "Kalıcı erişim belirteci (System User token)"});
    const waPhone = h("input", "mk-input", null, {value: s.waPhoneId, inputMode: "numeric", maxLength: 30, placeholder: "Phone number ID"});
    const waTpl = h("input", "mk-input", null, {value: s.waTemplate, maxLength: 60, placeholder: "ör. vetzimo_bildirim"});
    const waLang = h("input", "mk-input", null, {value: s.waLanguage, maxLength: 10});
    const waVer = h("input", "mk-input", null, {value: s.waVersion, maxLength: 8});
    const [waBox, waVal] = radios("vz-center-wa", s.centerWa, [["phone", "Merkez telefon hattından"], ["cloud", "WhatsApp Business (Cloud API)"]]);
    const [waRmL, waRm] = chk("WhatsApp belirtecini sil ve kapat", false);
    function collectWa() { return {waEnabled: waOn.checked, waToken: waToken.value.trim(), waPhoneId: waPhone.value.trim(), waTemplate: waTpl.value.trim(), waLanguage: waLang.value.trim(), waVersion: waVer.value.trim(), centerWa: waVal(), removeWa: waRm.checked}; }
    const waSave = h("button", "mk-btn primary", "WhatsApp ayarlarını kaydet", {type: "submit"});
    const waGuide = h("ol", "mk-list");
    for (const t of ["Meta Business hesabında WhatsApp Business Platform'u açıp numaranızı doğrulayın.",
      "WhatsApp Manager › Mesaj şablonları'nda \"Yardımcı (Utility)\" kategorisinde, gövdesi yalnız {{1}} olan bir şablon oluşturup onaylatın (ör. adı vetzimo_bildirim, dil Türkçe).",
      "İş ayarları › Sistem kullanıcıları'nda kalıcı belirteç (whatsapp_business_messaging izni) üretin; Phone number ID'yi API kurulum sayfasından kopyalayın.",
      "Merkez WhatsApp mesajları bu şablonla gider: mesaj metni {{1}} alanına yazılır (satır sonları · ile birleştirilir)."]) waGuide.append(h("li", "", t));
    w.append(h("h3", "", "WhatsApp Business · merkez mesajları"),
      h("p", "mk-muted", "Bayilerin WhatsApp mesajları kendi numaralarından (Telefon Bağlantısı) gitmeye devam eder. Bu ayar yalnız VetZimo merkezinin size ve bayilere giden WhatsApp mesajları içindir; Meta mesaj başına ücret alır."),
      waGuide, waL, lab("Erişim belirteci", waToken, s.hasWaToken ? "Kayıtlı. Boş bırakırsanız değişmez." : ""), lab("Telefon numarası kimliği (Phone number ID)", waPhone),
      lab("Onaylı şablon adı", waTpl), lab("Şablon dili", waLang, "tr, en_US gibi"), lab("Graph API sürümü", waVer),
      h("strong", "", "Merkez WhatsApp mesajları"), waBox, waRmL, waSave);
    w.addEventListener("submit", e => { e.preventDefault(); run(waSave, async () => {
      draw(await call("sms-provider", {enabled: en.checked, sender: sender.value.trim(), iys: iys.value, demoGift: parseInt(gift.value, 10) || 0, partnerCode: partnerCode.value.trim(), centerSms: centerVal(), ...collectWa()}));
      say("WhatsApp Business ayarları kaydedildi.");
    }); });

    // ── deneme
    const t = h("form", "mk-card", null, {noValidate: true});
    const tch = h("select", "mk-input"); tch.append(new Option("SMS (Netgsm)", "sms"), new Option("WhatsApp Business", "whatsapp"));
    const tph = h("input", "mk-input", null, {type: "tel", placeholder: "05xx xxx xx xx", autocomplete: "tel"});
    const ttx = h("input", "mk-input", null, {value: "VetZimo deneme mesajı", maxLength: 300});
    const tplan = h("small", "mk-muted");
    const seg = () => { const n = [...ttx.value].length, tr = /[şŞğĞıİç]/.test(ttx.value), uni = /[^\x0a\x0d\x20-\x7eşŞğĞıİçÇöÖüÜéèàùìòÄÑÅÆØßäñåæø£¥§¿¡€]/.test(ttx.value);
      const [one, multi] = uni ? [70, 67] : tr ? [155, 150] : [160, 153]; tplan.textContent = n + " karakter · yaklaşık " + (n <= one ? 1 : Math.ceil(n / multi)) + " SMS (" + (uni ? "Unicode" : tr ? "Türkçe" : "standart") + ")"; };
    ttx.addEventListener("input", seg); seg();
    const tbtn = h("button", "mk-btn primary", "Deneme gönder", {type: "submit"});
    const tres = h("p", "mk-muted", "");
    t.append(h("h3", "", "Deneme gönderimi"), lab("Kanal", tch), lab("Telefon", tph), lab("Metin", ttx), tplan, tbtn, tres);
    t.addEventListener("submit", e => { e.preventDefault(); run(tbtn, async () => {
      const r = await call("sms-provider-test", {channel: tch.value, phone: tph.value, text: ttx.value});
      const x = r.result || {}; draw(r);
      say(x.status === "sent" ? "Gönderildi" + (x.units ? " · " + x.units + " SMS" : "") + (x.ext_id ? " · iş no " + x.ext_id : "") + "." : (STATUS[x.status] || x.status) + (x.error ? ": " + x.error : ""), x.status !== "sent");
    }); });

    // ── paketler
    const p = h("section", "mk-card");
    p.append(h("h3", "", "VetZimo SMS paketleri (bayilere satılan)"),
      h("p", "mk-muted", "Netgsm'den aldığınız SMS'leri bayilere paket olarak satarsınız. Bayi Ayarlar › Hesap ve abonelik › Abonelik mağazası › VetZimo SMS sekmesinden kartla (TEB Sanal POS) veya havaleyle alır; ödeme onaylanınca kredisi tanımlanır. 1 kredi = 1 SMS parçası (160 standart / 155 Türkçe / 70 Unicode karakter)."));
    if (!data.packages.length) p.append(h("p", "mk-muted", "SMS paketi tanımlı değil."));
    else { const ul = h("ul", "mk-list"); for (const x of data.packages) ul.append(h("li", "", x.name + " · " + Number(x.quantity).toLocaleString("tr-TR") + " SMS · " + money(x.amount) + (x.active ? "" : " · satışta değil"))); p.append(ul); }
    p.append(h("a", "mk-btn", "Paketleri ve fiyatları düzenle, bayiye elle kredi tanımla", {href: "/yonetim?tab=ek-paketler"}));

    // ── kayıt
    const log = h("section", "mk-card");
    log.append(h("h3", "", "Son VetZimo SMS ve WhatsApp Business gönderimleri"));
    if (!data.log.length) log.append(h("p", "mk-muted", "Henüz gönderim yok."));
    else {
      const wrapT = h("div", "mk-table"), tbl = h("table");
      tbl.innerHTML = "<thead><tr><th scope=col>Zaman</th><th scope=col>Hesap</th><th scope=col>Kanal</th><th scope=col>Numara</th><th scope=col>Tür</th><th scope=col>Durum</th><th scope=col>Kredi</th><th scope=col>Mesaj</th></tr></thead>";
      const tb = h("tbody");
      for (const r of data.log) {
        const tr = h("tr");
        tr.append(h("td", "", when(r.at)), h("td", "", r.partner), h("td", "", r.via === "wacloud" ? "WhatsApp Business" : "SMS"), h("td", "", r.phone), h("td", "", SOURCE[r.source] || r.source),
          h("td", "", (STATUS[r.status] || r.status) + (r.dlr ? " · " + (DLR[r.dlr] || r.dlr) : "") + (r.error ? " · " + r.error : "")), h("td", "", r.units ? String(r.units) : "—"), h("td", "", r.body));
        tb.append(tr);
      }
      tbl.append(tb); wrapT.append(tbl); log.append(wrapT);
    }
    const cols = h("div", "mk-cols"); cols.append(f, w);
    const cols2 = h("div", "mk-cols"); cols2.append(t, p);
    wrap.append(status, msg, review, cols, cols2, log);
    root.replaceChildren(wrap);
  };
  draw(await call("sms-provider"));
}
