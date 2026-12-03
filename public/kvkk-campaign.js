// Toplu SMS › KVKK ve iletişim onayı toplama: onayı olmayan hasta sahiplerine günlük sınırlı, şablonlu onay bağlantısı.
// Mesajlar sunucuda kuyruğa girer, Telefon Bağlantısı aralıklarıyla tek tek gider; onam formu SMS'leri her zaman önce gider.

function el(tag, text = "", props = {}) {
  const node = document.createElement(tag);
  if (text !== "") node.textContent = text;
  Object.assign(node, props);
  return node;
}

const STYLE = `.kvc{border:1px solid var(--line,#d9e1ea);border-radius:14px;margin:0 0 18px;background:var(--surface,#fff)}
.kvc>summary{cursor:pointer;list-style:none;display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;padding:14px 16px}
.kvc>summary::-webkit-details-marker{display:none}.kvc>summary h2{margin:0;font-size:1.05rem}
.kvc-badge{font-size:.78rem;font-weight:600;padding:3px 10px;border-radius:999px;background:#eef2f7;color:#475569}
.kvc-badge[data-on="1"]{background:#dcfce7;color:#166534}.kvc-body{padding:0 16px 16px;display:grid;gap:14px}
.kvc-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.kvc-stats div{border:1px solid var(--line,#e2e8f0);border-radius:10px;padding:8px 10px;display:grid;gap:2px;min-width:0}
.kvc-stats b{font-size:1.15rem}.kvc-stats span{font-size:.78rem;color:var(--muted,#64748b)}
.kvc-row{display:flex;flex-wrap:wrap;gap:10px 18px;align-items:center}.kvc-row label{display:flex;gap:6px;align-items:center}
.kvc-main{font-weight:600}.kvc-num{width:7em}.kvc textarea{width:100%;min-height:96px;font:inherit;box-sizing:border-box}
.kvc-fields{display:flex;flex-wrap:wrap;gap:6px}.kvc-fields button{font-size:.8rem;padding:3px 9px}
.kvc-preview{white-space:pre-wrap;border-left:3px solid #22c55e;background:rgba(34,197,94,.07);padding:10px 12px;border-radius:8px;font-size:.92rem;overflow-wrap:anywhere}
.kvc-note{font-size:.84rem;color:var(--muted,#64748b);margin:0}.kvc-warn{color:#b45309}.kvc-err{color:#b91c1c}`;

const LABELS = {klinik: "Klinik adı", klinik_telefon: "Klinik telefonu", sahip: "Hasta sahibi adı", link: "Onay bağlantısı"};

/** Mesaj karakter/parça sayısı (Türkçe karakter içeren SMS 67'şer karakterlik parçalara bölünür). */
function parts(text) {
  const n = [...text].length;
  return n <= 70 ? 1 : Math.ceil(n / 67);
}

export async function mountKvkkCampaign(root, call) {
  if (!root) return;
  let data;
  try { data = await call("permit-campaign"); } catch { root.hidden = true; return; } // yalnız klinik yöneticisi görür
  if (!document.getElementById("kvc-style")) document.head.append(el("style", STYLE, {id: "kvc-style"}));
  const box = el("details", "", {className: "kvc"});
  const summary = el("summary");
  const badge = el("span", "", {className: "kvc-badge"});
  summary.append(el("h2", "KVKK ve iletişim onayı toplama"), badge);
  const body = el("div", "", {className: "kvc-body"});
  box.append(summary, body);
  root.replaceChildren(box);

  const render = () => {
    const s = data.settings, st = data.stats, [clinic, clinicPhone] = data.clinic || ["", ""];
    badge.textContent = s.active ? "Gönderim açık · bugün " + st.sentToday + " / " + s.dailyLimit : "Kapalı";
    badge.dataset.on = s.active ? "1" : "0";
    body.replaceChildren();
    body.append(el("p", "Onayı olmayan tüm hasta sahiplerine KVKK ve iletişim onay bağlantısı gönderilir. Mesajlar hepsi bir anda gitmez: günlük sınıra ve Telefon Bağlantısı'ndaki gönderim aralığına uyularak tek tek gider. Onam formu ve şifre SMS'leri her zaman önce gönderilir, sırada beklemez.", {className: "kvc-note"}));
    const stats = el("div", "", {className: "kvc-stats"});
    for (const [v, l] of [[st.eligible, "Onayı yok, mesaj bekliyor"], [st.sentToday, "Bugün gönderilen"], [st.sentTotal, "Toplam gönderilen"], [st.signed, "Onaylayan"], [st.noPhone, "Telefonu olmayan"]]) {
      const d = el("div"); d.append(el("b", String(v ?? 0)), el("span", l)); stats.append(d);
    }
    body.append(stats);

    const form = el("form", "", {noValidate: true});
    form.style.cssText = "display:grid;gap:12px";
    const active = el("input", "", {type: "checkbox", name: "active", checked: s.active});
    const main = el("label", "", {className: "kvc-main"}); main.append(active, el("span", "KVKK ve iletişim onayı olmayanlara gönder"));
    const row1 = el("div", "", {className: "kvc-row"}); row1.append(main);
    const sms = el("input", "", {type: "checkbox", name: "sms", checked: s.sms});
    const wa = el("input", "", {type: "checkbox", name: "whatsapp", checked: s.whatsapp});
    const smsL = el("label"); smsL.append(sms, el("span", "SMS"));
    const waL = el("label"); waL.append(wa, el("span", "WhatsApp"));
    const limit = el("input", "", {type: "number", name: "dailyLimit", min: 1, max: 2000, value: s.dailyLimit, className: "kvc-num", required: true});
    const limL = el("label"); limL.append(el("span", "Günde en fazla"), limit, el("span", "kişi"));
    const row2 = el("div", "", {className: "kvc-row"}); row2.append(smsL, waL, limL);
    form.append(row1, row2);
    const routes = [];
    if (!data.routes.sms) routes.push("SMS için Telefon Bağlantısı bağlı değil.");
    if (!data.routes.whatsapp) routes.push("WhatsApp için Telefon Bağlantısı'nda WhatsApp açık değil.");
    if (routes.length) {
      const p = el("p", routes.join(" ") + " ", {className: "kvc-note kvc-warn"});
      p.append(el("a", "Telefon Bağlantısı", {href: "#telefon-baglantisi"}));
      form.append(p);
    }
    const g = data.gateway || {};
    if (g.smsInterval) form.append(el("p", "Gönderim saatleri " + (g.sendStart || "") + " başlangıçlı " + g.sendHours + " saat; iki SMS arası yaklaşık " + g.smsInterval + " sn; telefonun günlük SMS sınırı " + g.smsPerDay + ".", {className: "kvc-note"}));

    const tl = el("label", "", {className: "form-field"});
    const text = el("textarea", "", {name: "template", maxLength: 900, rows: 4});
    text.value = s.template;
    tl.append(el("span", "Mesaj şablonu (düzenlenebilir)"), text);
    const fields = el("div", "", {className: "kvc-fields"});
    for (const f of data.fields) {
      const b = el("button", "{" + f + "} · " + (LABELS[f] || f), {type: "button", className: "button"});
      b.addEventListener("click", () => { const at = text.selectionStart ?? text.value.length; text.setRangeText("{" + f + "}", at, text.selectionEnd ?? at, "end"); text.focus(); update(); });
      fields.append(b);
    }
    const reset = el("button", "Varsayılan şablon", {type: "button", className: "button"});
    reset.addEventListener("click", () => { text.value = data.defaultTemplate; update(); });
    fields.append(reset);
    const preview = el("div", "", {className: "kvc-preview"});
    preview.setAttribute("data-ui-preserve", "");
    const count = el("p", "", {className: "kvc-note"});
    const update = () => {
      let out = text.value.split("{klinik_telefon}").join(clinicPhone).split("{klinik}").join(clinic).split("{sahip}").join("Ayşe Yılmaz").split("{link}").join(data.sampleLink);
      if (!clinicPhone) out = out.replace(/\s*·?\s*Tel:\s*(?=\n|$)/u, "");
      preview.textContent = out.trim();
      const n = [...out.trim()].length;
      count.textContent = "Örnek mesaj: " + n + " karakter · yaklaşık " + parts(out.trim()) + " SMS" + (text.value.includes("{link}") ? "" : " · Şablonda {link} alanı olmalı.");
      count.classList.toggle("kvc-err", !text.value.includes("{link}"));
    };
    text.addEventListener("input", update);
    form.append(tl, fields, el("span", "Önizleme", {className: "kvc-note"}), preview, count);
    if (s.lastError) form.append(el("p", "Son uyarı: " + s.lastError, {className: "kvc-note kvc-err"}));
    const status = el("p", "", {className: "kvc-note", role: "status"});
    const save = el("button", "Kaydet", {type: "submit", className: "button primary"});
    const acts = el("div", "", {className: "kvc-row"}); acts.append(save, status);
    form.append(acts);
    form.addEventListener("submit", async e => {
      e.preventDefault(); status.textContent = ""; status.classList.remove("kvc-err");
      save.disabled = true;
      try {
        data = await call("permit-campaign", {active: active.checked, sms: sms.checked, whatsapp: wa.checked, dailyLimit: Number(limit.value), template: text.value});
        render(); box.open = true;
        const st2 = body.querySelector('[role="status"]');
        if (st2) st2.textContent = data.settings.active ? "Kaydedildi. Bugünkü pay kuyruğa alındı; mesajlar aralıklarla gönderilecek." : "Kaydedildi. Gönderim kapalı.";
      } catch (x) {
        status.textContent = x.message; status.classList.add("kvc-err"); save.disabled = false;
      }
    });
    body.append(form);
    update();
  };
  render();
}
