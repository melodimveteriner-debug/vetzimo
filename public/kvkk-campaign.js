// Toplu SMS › KVKK ve iletişim onayı toplama: onayı olmayan hasta sahiplerine günlük sınırlı, şablonlu onay bağlantısı.
// Akış: ayarlar → Önizle (tüm alıcılar ve kişiye özel mesaj; × ile çıkar) → Onayla ve gönder. Mesajlar yalnız seçilen
// saatlerde, küçük partilerle kuyruğa girer; onam, şifre, aşı ve randevu mesajları her gün önce gider.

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
.kvc-badge[data-on="1"]{background:#dcfce7;color:#166534}.kvc-badge[data-wait="1"]{background:#fef3c7;color:#92400e}.kvc-body{padding:0 16px 16px;display:grid;gap:14px}
.kvc-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.kvc-stats div{border:1px solid var(--line,#e2e8f0);border-radius:10px;padding:8px 10px;display:grid;gap:2px;min-width:0}
.kvc-stats b{font-size:1.15rem}.kvc-stats span{font-size:.78rem;color:var(--muted,#64748b)}
.kvc-row{display:flex;flex-wrap:wrap;gap:10px 18px;align-items:center}.kvc-row label{display:flex;gap:6px;align-items:center}
.kvc-main{font-weight:600}.kvc-num{width:7em}.kvc textarea{width:100%;min-height:96px;font:inherit;box-sizing:border-box}
.kvc-fields{display:flex;flex-wrap:wrap;gap:6px}.kvc-fields button{font-size:.8rem;padding:3px 9px}
.kvc-preview{white-space:pre-wrap;border-left:3px solid #22c55e;background:rgba(34,197,94,.07);padding:10px 12px;border-radius:8px;font-size:.92rem;overflow-wrap:anywhere}
.kvc-note{font-size:.84rem;color:var(--muted,#64748b);margin:0}.kvc-warn{color:#b45309}.kvc-err{color:#b91c1c}.kvc-ok{color:#166534}
.kvc-time{width:7.5em}.kvc-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.kvc-pv{border:1px solid var(--line,#d9e1ea);border-radius:12px;padding:12px;display:grid;gap:10px;background:var(--surface-2,rgba(100,116,139,.04))}
.kvc-pv-head{display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;justify-content:space-between}.kvc-pv-head h3{margin:0;font-size:1rem}
.kvc-pv input[type=search]{flex:1;min-width:180px;max-width:320px}
.kvc-list{display:grid;gap:6px;max-height:min(60vh,560px);overflow:auto;padding-right:2px}
.kvc-item{display:grid;grid-template-columns:auto auto minmax(0,1fr);gap:4px 10px;align-items:start;border:1px solid var(--line,#e2e8f0);border-radius:10px;padding:8px 10px;background:var(--surface,#fff)}
.kvc-x{width:30px;height:30px;min-height:0;padding:0;border-radius:50%;border:1px solid #fecaca;background:#fff1f2;color:#b91c1c;font-size:1.05rem;line-height:1;cursor:pointer;display:grid;place-items:center}
.kvc-x:hover{background:#fee2e2}.kvc-x.back{border-color:#bbf7d0;background:#f0fdf4;color:#166534}
.kvc-no{font-size:.75rem;color:var(--muted,#64748b);padding-top:6px;min-width:2.2em;text-align:right}
.kvc-who{display:flex;flex-wrap:wrap;gap:2px 10px;font-weight:600;font-size:.9rem}.kvc-who small{font-weight:400;color:var(--muted,#64748b)}
.kvc-msg{grid-column:3;white-space:pre-wrap;font-size:.84rem;color:var(--text-2,#334155);overflow-wrap:anywhere;margin:0}
.kvc-more{justify-self:center}.kvc-reject{border-color:#fecaca!important;color:#b91c1c!important}
.kvc-recent{display:grid;gap:6px}.kvc-recent h3{margin:0;font-size:.95rem}
.kvc-rrow{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;border:1px solid var(--line,#e2e8f0);border-radius:10px;padding:7px 10px;font-size:.84rem;min-width:0}
.kvc-rrow small{color:var(--muted,#64748b);overflow-wrap:anywhere;min-width:0}
.kvc-st{font-size:.74rem;font-weight:600;padding:2px 8px;border-radius:999px;background:#eef2f7;color:#475569}
.kvc-st[data-s="sent"],.kvc-st[data-s="unknown"]{background:#dcfce7;color:#166534}.kvc-st[data-s="queued"],.kvc-st[data-s="claimed"]{background:#fef3c7;color:#92400e}
.kvc-st[data-s="failed"],.kvc-st[data-s="expired"],.kvc-st[data-s="cancelled"]{background:#fee2e2;color:#991b1b}
@media (max-width:560px){.kvc-item{grid-template-columns:auto minmax(0,1fr)}.kvc-no{display:none}.kvc-msg{grid-column:1/-1}}`;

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

  const render = (notice = "") => {
    const s = data.settings, st = data.stats, [clinic, clinicPhone] = data.clinic || ["", ""];
    // Kuyruğa alınmak gönderilmek değildir: "gönderildi" yalnız telefondan / VetZimo'dan gerçekten çıkan mesajlardır.
    const waiting = (st.waiting || 0) + (st.sending || 0);
    const why = s.active && Array.isArray(data.why) ? data.why : null;
    badge.textContent = s.active ? "Gönderim açık · bugün " + (st.sentToday || 0) + " gönderildi" + (waiting ? " · " + waiting + " kuyrukta" : "") + (why && why[2] ? " · bekliyor: " + why[0] : " · sınır " + s.dailyLimit) : (waiting ? "Kapalı · " + waiting + " kuyrukta" : "Kapalı");
    badge.dataset.on = s.active ? "1" : "0";
    badge.dataset.wait = why && why[2] ? "1" : "0";
    body.replaceChildren();
    body.append(el("p", "Onayı olmayan hasta sahiplerine KVKK ve iletişim onay bağlantısı gönderilir. Önce Önizle ile kime hangi mesajın gideceğini görün, istemediğiniz kişileri × ile çıkarın, sonra Onayla ve gönder deyin. Mesajlar hepsi bir anda gitmez: her gün yalnız seçtiğiniz saatler arasında ve günlük sınır kadar, tek tek gider. Onam formu, şifre, aşı ve randevu hatırlatmaları her gün önce gönderilir; kampanya kalan hakla ilerler.", {className: "kvc-note"}));
    if (why) body.append(el("p", why[0] + ": " + why[1], {className: "kvc-note " + (why[2] ? "kvc-warn" : "kvc-ok"), role: "status"}));
    const stats = el("div", "", {className: "kvc-stats"});
    for (const [v, l] of [[st.eligible, "Onayı yok, mesaj bekliyor"], [st.queuedToday, "Bugün kuyruğa alınan"], [waiting, "Kuyrukta bekleyen (henüz gitmedi)"], [st.sentToday, "Bugün gerçekten gönderilen"], [st.notSentToday, "Bugün gönderilemeyen / iptal"], [st.queuedTotal, "Toplam mesaj sırası açılan kişi"], [st.signed, "Onaylayan"], [st.skipped, "Listeden çıkarılan"], [st.noPhone, "Telefonu olmayan"]]) {
      const d = el("div"); d.append(el("b", String(v ?? 0)), el("span", l)); stats.append(d);
    }
    body.append(stats);
    // Son kampanya mesajları: Telefon Bağlantısı kuyruğu ve Gönderim geçmişindeki kayıtların aynısı.
    const recent = el("div", "", {className: "kvc-recent"});
    const rh = el("h3", "Son kampanya mesajları ");
    const rl = el("a", "Telefon Bağlantısı kuyruğunda aç", {href: "#telefon-baglantisi"}); rl.style.cssText = "font-size:.8rem;font-weight:400";
    rh.append(rl); recent.append(rh);
    const ST = {queued: "Kuyrukta, telefon/VetZimo sırası bekleniyor", claimed: "Gönderiliyor", sent: "Gönderildi", unknown: "Gönderildi (iletim bilinmiyor)", failed: "Gönderilemedi", expired: "Saat bitti, yarın yeniden sıraya alınır", cancelled: "İptal edildi"};
    const time = t => t ? new Date(t * 1000).toLocaleString("tr-TR", {day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit"}) : "";
    for (const r of data.recent || []) {
      const row = el("div", "", {className: "kvc-rrow"});
      row.append(el("span", ST[r.status] || r.status, {className: "kvc-st"}), el("span", r.phone), el("small", (r.channel === "whatsapp" ? "WhatsApp" : "SMS · " + (r.via === "vetzimo" ? "VetZimo" : "telefon hattı")) + " · sıraya " + time(r.createdAt) + (r.doneAt ? " · " + time(r.doneAt) : "") + (r.error ? " · " + r.error : "")));
      row.firstChild.dataset.s = r.status;
      recent.append(row);
    }
    if (!(data.recent || []).length) recent.append(el("p", "Son 7 günde kampanya mesajı yok.", {className: "kvc-note"}));
    else if (waiting && s.active) recent.append(el("p", "Kuyruktaki mesajlar telefonun gönderim saatleri içinde, telefon açık ve uygulama bağlıyken tek tek gider; seçtiğiniz bitiş saatine kadar gidemeyenler ertesi gün yeniden sıraya alınır.", {className: "kvc-note"}));
    body.append(recent);

    const form = el("form", "", {noValidate: true});
    form.style.cssText = "display:grid;gap:12px";
    const sms = el("input", "", {type: "checkbox", name: "sms", checked: s.sms});
    const wa = el("input", "", {type: "checkbox", name: "whatsapp", checked: s.whatsapp});
    const smsL = el("label"); smsL.append(sms, el("span", "SMS"));
    const waL = el("label"); waL.append(wa, el("span", "WhatsApp"));
    const limit = el("input", "", {type: "number", name: "dailyLimit", min: 1, max: 2000, value: s.dailyLimit, className: "kvc-num", required: true});
    const limL = el("label"); limL.append(el("span", "Günde en fazla"), limit, el("span", "kişi"));
    const row2 = el("div", "", {className: "kvc-row"}); row2.append(el("span", "Kanal:", {className: "kvc-main"}), smsL, waL, limL);
    const start = el("input", "", {type: "time", name: "sendStart", value: s.sendStart || "10:00", className: "kvc-time", step: 300});
    const end = el("input", "", {type: "time", name: "sendEnd", value: s.sendEnd || "18:00", className: "kvc-time", step: 300});
    const stL = el("label"); stL.append(el("span", "Başlangıç saati"), start);
    const enL = el("label"); enL.append(el("span", "Bitiş saati"), end);
    const row3 = el("div", "", {className: "kvc-row"}); row3.append(stL, enL);
    form.append(row2, row3);
    // Kanallar bağımsız: uyarı yalnız seçilen kanal için çıkar.
    const routeNote = el("p", "", {className: "kvc-note kvc-warn"});
    const drawRoutes = () => {
      const miss = [];
      if (sms.checked && !data.routes.sms) miss.push("SMS için Telefon Bağlantısı bağlı değil.");
      if (wa.checked && !data.routes.whatsapp) miss.push("WhatsApp için Telefon Bağlantısı'nda WhatsApp açık değil.");
      if (!sms.checked && !wa.checked) miss.push("En az bir kanal seçin.");
      routeNote.replaceChildren();
      routeNote.hidden = !miss.length;
      if (miss.length) { routeNote.append(miss.join(" ") + " "); if (sms.checked || wa.checked) routeNote.append(el("a", "Telefon Bağlantısı", {href: "#telefon-baglantisi"})); }
    };
    sms.addEventListener("change", drawRoutes); wa.addEventListener("change", drawRoutes);
    form.append(routeNote);
    const g = data.gateway || {};
    if (g.vetzimo) form.append(el("p", "SMS'ler VetZimo SMS ile gider: gönderim penceresi " + (g.sendStart || "") + " başlangıçlı " + g.sendHours + " saat. Günlük üst sınır bu kampanyanın günlük gönderim sayısıdır; telefonun günlük SMS sınırı uygulanmaz. Kampanya, bu pencereyle seçtiğiniz saatlerin kesiştiği sürede gönderilir.", {className: "kvc-note"}));
    else if (g.smsInterval) form.append(el("p", "Telefonun genel gönderim penceresi " + (g.sendStart || "") + " başlangıçlı " + g.sendHours + " saat; iki SMS arası yaklaşık " + g.smsInterval + " sn; telefonun günlük SMS sınırı " + g.smsPerDay + ". Kampanya, bu pencereyle seçtiğiniz saatlerin kesiştiği sürede gönderilir.", {className: "kvc-note"}));

    const tl = el("label", "", {className: "form-field"});
    const text = el("textarea", "", {name: "template", maxLength: 900, rows: 4});
    text.value = s.template;
    tl.append(el("span", "Mesaj şablonu (düzenlenebilir)"), text);
    const fields = el("div", "", {className: "kvc-fields"});
    const sample = el("div", "", {className: "kvc-preview"});
    sample.setAttribute("data-ui-preserve", "");
    const count = el("p", "", {className: "kvc-note"});
    const message = (owner, link) => {
      let out = text.value.split("{klinik_telefon}").join(clinicPhone).split("{klinik}").join(clinic).split("{sahip}").join(owner || "Hasta sahibimiz").split("{link}").join(link);
      if (!clinicPhone) out = out.replace(/\s*·?\s*Tel:\s*(?=\n|$)/u, "");
      return out.trim();
    };
    const update = () => {
      const out = message("Ayşe Yılmaz", data.sampleLink);
      sample.textContent = out;
      count.textContent = "Örnek mesaj: " + [...out].length + " karakter · yaklaşık " + parts(out) + " SMS" + (text.value.includes("{link}") ? "" : " · Şablonda {link} alanı olmalı.");
      count.classList.toggle("kvc-err", !text.value.includes("{link}"));
    };
    for (const f of data.fields) {
      const b = el("button", "{" + f + "} · " + (LABELS[f] || f), {type: "button", className: "button"});
      b.addEventListener("click", () => { const at = text.selectionStart ?? text.value.length; text.setRangeText("{" + f + "}", at, text.selectionEnd ?? at, "end"); text.focus(); update(); });
      fields.append(b);
    }
    const reset = el("button", "Varsayılan şablon", {type: "button", className: "button"});
    reset.addEventListener("click", () => { text.value = data.defaultTemplate; update(); });
    fields.append(reset);
    text.addEventListener("input", update);
    form.append(tl, fields, el("span", "Örnek mesaj", {className: "kvc-note"}), sample, count);
    if (s.lastError) form.append(el("p", "Son uyarı: " + s.lastError, {className: "kvc-note kvc-err"}));

    const status = el("p", notice, {className: "kvc-note kvc-ok", role: "status"});
    const fail = x => { status.textContent = x.message; status.className = "kvc-note kvc-err"; };
    const payload = active => ({action: "save", active, sms: sms.checked, whatsapp: wa.checked, dailyLimit: Number(limit.value), template: text.value, sendStart: start.value, sendEnd: end.value});
    const saveBtn = el("button", "Ayarları kaydet", {type: "submit", className: "button"});
    const previewBtn = el("button", "Önizle", {type: "button", className: "button primary"});
    const stopBtn = el("button", "Gönderimi durdur", {type: "button", className: "button kvc-reject"});
    const acts = el("div", "", {className: "kvc-acts"});
    acts.append(previewBtn, saveBtn);
    if (s.active) acts.append(stopBtn);
    acts.append(status);
    const pv = el("div"); pv.hidden = true;
    form.append(acts, pv);
    form.addEventListener("submit", async e => {
      e.preventDefault(); saveBtn.disabled = true;
      try { data = await call("permit-campaign", payload(s.active)); render("Ayarlar kaydedildi."); box.open = true; }
      catch (x) { fail(x); saveBtn.disabled = false; }
    });
    stopBtn.addEventListener("click", async () => {
      stopBtn.disabled = true;
      try { data = await call("permit-campaign", {action: "stop"}); render("Gönderim durduruldu." + (data.stoppedQueued ? " Kuyrukta bekleyen " + data.stoppedQueued + " kampanya mesajı iptal edildi (gönderim geçmişinde 'İptal' olarak görünür); yeniden başlatınca bu kişiler tekrar sıraya alınır." : "")); box.open = true; }
      catch (x) { fail(x); stopBtn.disabled = false; }
    });

    // Önizleme: gönderilecek herkes, kişiye özel mesajıyla; × ile çıkar, ↺ ile geri al; İptal / Onayla ve gönder.
    previewBtn.addEventListener("click", async () => {
      if (!text.value.includes("{link}")) { fail(new Error("Şablonda {link} alanı olmalı.")); return; }
      if (!sms.checked && !wa.checked) { fail(new Error("En az bir kanal seçin.")); return; }
      previewBtn.disabled = true; status.className = "kvc-note"; status.textContent = "Liste hazırlanıyor…";
      let list;
      try { list = await call("permit-campaign", {action: "preview"}); }
      catch (x) { fail(x); previewBtn.disabled = false; return; }
      status.textContent = ""; previewBtn.disabled = false;
      let people = list.recipients, out = list.skipped, shown = 50, filter = "";
      const head = el("div", "", {className: "kvc-pv-head"});
      const title = el("h3");
      const search = el("input", "", {type: "search", placeholder: "Ad veya telefonla ara"});
      head.append(title, search);
      const days = el("p", "", {className: "kvc-note"});
      const listBox = el("div", "", {className: "kvc-list"});
      const outToggle = el("button", "", {type: "button", className: "button"});
      const outBox = el("div", "", {className: "kvc-list"}); outBox.hidden = true;
      const cancel = el("button", "İptal", {type: "button", className: "button"});
      const go = el("button", "Onayla ve gönder", {type: "button", className: "button primary"});
      const pvStatus = el("p", "", {className: "kvc-note", role: "status"});
      const foot = el("div", "", {className: "kvc-acts"}); foot.append(go, cancel, pvStatus);
      const link = "(kişiye özel onay bağlantısı)";
      const match = p => !filter || (p.name + " " + p.phone).toLocaleLowerCase("tr").includes(filter);
      const item = (p, i, back) => {
        const row = el("div", "", {className: "kvc-item"});
        const x = el("button", back ? "↺" : "×", {type: "button", className: "kvc-x" + (back ? " back" : ""), title: back ? "Listeye geri ekle" : "Listeden çıkar", ariaLabel: (back ? "Geri ekle: " : "Listeden çıkar: ") + (p.name || p.phone)});
        x.addEventListener("click", async () => {
          x.disabled = true;
          try {
            await call("permit-campaign", {action: "skip", client: p.id, skip: !back});
            if (back) { out = out.filter(o => o.id !== p.id); people = [...people, p]; }
            else { people = people.filter(o => o.id !== p.id); out = [p, ...out]; }
            draw();
          } catch (e) { pvStatus.textContent = e.message; pvStatus.className = "kvc-note kvc-err"; x.disabled = false; }
        });
        const who = el("div", "", {className: "kvc-who"}); who.append(el("span", p.name || "Hasta sahibi"), el("small", p.phone));
        row.append(x, el("span", back ? "" : String(i + 1), {className: "kvc-no"}), who);
        if (!back) { const msg = el("p", message(p.name, link), {className: "kvc-msg"}); msg.setAttribute("data-ui-preserve", ""); row.append(msg); }
        return row;
      };
      const draw = () => {
        const list2 = people.filter(match);
        const daily = Math.max(1, Number(limit.value) || 1);
        title.textContent = people.length + " kişiye gönderilecek";
        days.textContent = people.length ? "Günde en fazla " + daily + " kişi, " + start.value + "–" + end.value + " arasında: yaklaşık " + Math.ceil(people.length / daily) + " günde tamamlanır. Gönderim sırası bu listedeki sıradır." : "Gönderilecek kimse kalmadı.";
        listBox.replaceChildren(...list2.slice(0, shown).map((p, i) => item(p, i, false)));
        if (list2.length > shown) {
          const more = el("button", "Daha fazla göster (" + (list2.length - shown) + " kişi daha)", {type: "button", className: "button kvc-more"});
          more.addEventListener("click", () => { shown += 100; draw(); });
          listBox.append(more);
        }
        if (!list2.length) listBox.append(el("p", filter ? "Aramayla eşleşen kişi yok." : "Liste boş.", {className: "kvc-note"}));
        outToggle.textContent = (outBox.hidden ? "Çıkarılanları göster" : "Çıkarılanları gizle") + " (" + out.length + ")";
        outToggle.hidden = !out.length;
        outBox.replaceChildren(...out.filter(match).map(p => item(p, 0, true)));
        go.disabled = !people.length;
      };
      search.addEventListener("input", () => { filter = search.value.trim().toLocaleLowerCase("tr"); shown = 50; draw(); });
      outToggle.addEventListener("click", () => { outBox.hidden = !outBox.hidden; draw(); });
      cancel.addEventListener("click", () => { pv.hidden = true; pv.replaceChildren(); previewBtn.scrollIntoView({block: "nearest"}); });
      go.addEventListener("click", async () => {
        go.disabled = true; pvStatus.className = "kvc-note"; pvStatus.textContent = "Başlatılıyor…";
        try {
          data = await call("permit-campaign", payload(true));
          render("Onaylandı. Gönderim başladı: her gün " + data.settings.sendStart + "–" + data.settings.sendEnd + " arasında günde en fazla " + data.settings.dailyLimit + " kişiye gidecek.");
          box.open = true;
        } catch (e) { pvStatus.textContent = e.message; pvStatus.className = "kvc-note kvc-err"; go.disabled = false; }
      });
      pv.className = "kvc-pv"; pv.hidden = false;
      pv.replaceChildren(head, days, listBox, outToggle, outBox, foot);
      draw();
      pv.scrollIntoView({block: "start", behavior: "smooth"});
    });
    body.append(form);
    drawRoutes();
    update();
  };
  render();
}
