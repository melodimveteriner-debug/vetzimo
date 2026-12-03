// Klinik: "Şifremi unuttum" istekleri.
// Hasta sahibi kartında (portal bölümünün altında) ve bayinin Hesaplar sayfasında durum + tek dokunuşla gönderim:
// SMS sırada → SMS gönderildi / bağlantı paylaşıldı (şifre bekleniyor) → Şifre yenilendi. SMS gidemezse kırmızı uyarı.
const CSS = `
.pr-box .prs-body{padding:0 15px 15px;display:grid;gap:10px}
.pr-row{display:flex;flex-wrap:wrap;gap:10px 14px;align-items:center;border:1px solid var(--line,#e6e0f5);border-radius:14px;padding:10px 12px;background:var(--paper,#fff)}
.pr-row.is-bad{border-color:#f2b8c6;box-shadow:0 0 0 3px #fdebef}
.pr-row.is-done{border-color:#bfe6d4}
.pr-info{display:grid;gap:3px;min-width:0;flex:1 1 280px}
.pr-info strong{overflow-wrap:anywhere}
.pr-info small{opacity:.75;font-size:.78rem}
.prs-pill{justify-self:start;font-size:.74rem;font-weight:800;border-radius:999px;padding:3px 10px;background:#efeaff;color:#4b2fa8}
.prs-pill.done{background:#e3f6ee;color:#0b5c43}.prs-pill.bad{background:#fdebef;color:#8c2240}.prs-pill.wait{background:#fff3d6;color:#8a5a00}
.prs-acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end;flex:0 1 auto}
.pr-msg{font-size:.82rem;flex-basis:100%;text-align:right}
.pr-qr{flex:1 1 100%;display:flex;flex-wrap:wrap;gap:14px;align-items:center;padding:12px;border:1px dashed var(--line,#e6e0f5);border-radius:14px;background:#fff}
.pr-qr svg{flex:0 0 auto;border-radius:10px}
.pr-qr-side{display:grid;gap:8px;max-width:340px}.pr-qr-side p{margin:0;font-size:.86rem;color:#1b1f2a}
@media (max-width:560px){.prs-acts{justify-content:flex-start}.pr-msg{text-align:left}}
`;
const css = () => { if (!document.getElementById("pr-clinic-css")) document.head.append(Object.assign(document.createElement("style"), {id: "pr-clinic-css", textContent: CSS})); };
const el = (tag, text, props = {}) => { const n = Object.assign(document.createElement(tag), props); if (text) n.textContent = text; return n; };
const BAD = ["failed", "nogateway", "stuck"], WAIT = ["sent", "shared", "queued"];
const fmt = t => new Intl.DateTimeFormat(document.documentElement.lang || "tr-TR", {day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit"}).format(new Date(t * 1000));

function row(item, {api, tr, onChange}) {
  const r = el("div", "", {className: "pr-row" + (BAD.includes(item.status) ? " is-bad" : item.status === "done" ? " is-done" : "")});
  const info = el("div", "", {className: "pr-info"});
  const cls = item.status === "done" ? "done" : BAD.includes(item.status) ? "bad" : WAIT.includes(item.status) ? "wait" : "";
  info.append(el("strong", (item.name || item.phone) + (item.name ? " · " + item.phone : "")),
    el("span", tr(item.label), {className: "prs-pill " + cls}),
    el("small", tr("İstek") + ": " + fmt(item.createdAt) + (item.doneAt ? " · " + tr("Yenilendi") + ": " + fmt(item.doneAt) : "") + (item.by ? " · " + item.by : "")));
  r.append(info);
  if (item.canSend) {
    const acts = el("div", "", {className: "prs-acts"}), msg = el("small", "", {className: "pr-msg", role: "status"});
    const send = async (channel, button) => {
      button.disabled = true; msg.textContent = "";
      // WhatsApp penceresi tıklama anında açılır (açılır pencere engeline takılmaz); bağlantı sunucudan gelince yönlendirilir.
      const win = channel === "whatsapp" || channel === "device" ? window.open("about:blank", "_blank") : null;
      try {
        const res = await api("/api/password-resets/send", {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify({id: item.id, channel})});
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw Error(data.error || tr("Gönderilemedi."));
        if (channel === "qr") { await showQr(data.link); msg.textContent = tr("Kişi karekodu telefonunun kamerasıyla okutsun ve yeni şifresini belirlesin."); button.disabled = false; return; }
        if (data.link) { if (win) win.location.href = data.link; else location.href = data.link; }
        msg.textContent = channel === "sms" ? tr("SMS sıraya alındı.") : channel === "device" ? tr("Yeni sekmede açıldı; kişi yeni şifresini bu bilgisayarda belirlesin, sonra sekmeyi kapatın.") : tr("WhatsApp açıldı; mesajı gönderin.");
        setTimeout(onChange, 1200);
      } catch (e) { win?.close(); msg.textContent = e.message; button.disabled = false; }
    };
    const sms = el("button", tr("SMS ile gönder"), {type: "button", className: "button small primary"});
    const wa = el("button", tr("WhatsApp ile gönder"), {type: "button", className: "button small"});
    const dev = el("button", tr("Bu bilgisayardan"), {type: "button", className: "button small"});
    const face = el("button", tr("Yüz yüze (karekod)"), {type: "button", className: "button small"});
    const qrBox = el("div", "", {className: "pr-qr"}); qrBox.hidden = true;
    const showQr = async link => {
      try {
        const {qrSvg} = await import("./qr.js");
        qrBox.innerHTML = qrSvg(link, {size: 180, label: tr("Şifre yenileme karekodu")});
      } catch { qrBox.textContent = ""; }
      const p = el("p", tr("Telefonun kamerasıyla okutun. Bağlantı tek kullanımlıktır ve 30 dakika geçerlidir."));
      const a = el("a", tr("Bağlantıyı bu bilgisayarda aç"), {href: link, target: "_blank", rel: "noopener", className: "button small"});
      const x = el("button", tr("Kapat"), {type: "button", className: "button small"}); x.addEventListener("click", () => { qrBox.hidden = true; qrBox.replaceChildren(); onChange(); });
      const side = el("div", "", {className: "pr-qr-side"}); side.append(p, a, x); qrBox.append(side); qrBox.hidden = false;
    };
    sms.addEventListener("click", () => send("sms", sms));
    wa.addEventListener("click", () => send("whatsapp", wa));
    dev.addEventListener("click", () => send("device", dev));
    face.addEventListener("click", () => send("qr", face));
    acts.append(sms, wa, dev, face, msg);
    r.append(acts, qrBox);
  }
  return r;
}

async function load(api, query) {
  try { const r = await api("/api/password-resets" + query); if (r.ok) return (await r.json()).items || []; } catch {}
  return null;
}

/** Hasta sahibi kartı: yalnız istek varsa görünür. */
export function mountResetCard(main, client, {api, tr = s => s}) {
  css();
  const box = el("section", "", {className: "panel pr-box record-section-reset"});
  box.dataset.client = client;
  const anchor = main.querySelector(".record-section-portal") || main.querySelector(".record-section-contact");
  anchor ? anchor.after(box) : main.append(box);
  box.hidden = true;
  const draw = async () => {
    const items = await load(api, "?client=" + encodeURIComponent(client));
    if (!box.isConnected) return;
    if (!items || !items.length) { box.hidden = true; return; }
    const head = el("header", "", {className: "panel-head"}), title = el("div");
    title.append(el("h2", tr("Şifre yenileme istekleri")), el("p", tr("Hasta sahibi “Şifremi unuttum” dedi. SMS gidemezse buradan tek dokunuşla SMS veya WhatsApp ile gönderin; şifresini yenileyince “Şifre yenilendi” görünür.")));
    head.append(title);
    const body = el("div", "", {className: "prs-body"});
    for (const it of items.slice(0, 5)) body.append(row(it, {api, tr, onChange: draw}));
    box.replaceChildren(head, body); box.hidden = false;
  };
  draw();
  return draw;
}

/** Bayi › Hesaplar: tüm istekler (ekip hesapları dahil), son 7 gün. */
export async function mountResetList(container, {api, tr = s => s}) {
  css();
  const box = el("section", "", {className: "panel suite-panel pr-box"});
  container.append(box);
  const draw = async () => {
    const items = await load(api, "");
    if (!items || !items.length) { box.hidden = true; return; }
    const open = items.filter(i => BAD.includes(i.status)).length;
    const title = el("h2", tr("Şifre yenileme istekleri"));
    if (open) title.append(" ", el("span", open + " " + tr("gönderilemedi"), {className: "prs-pill bad"}));
    const body = el("div", "", {className: "prs-body"});
    for (const it of items) body.append(row(it, {api, tr, onChange: draw}));
    box.replaceChildren(title, el("p", tr("Son 7 gündeki “Şifremi unuttum” istekleri ve durumları."), {className: "suite-muted"}), body); box.hidden = false;
  };
  await draw();
}
