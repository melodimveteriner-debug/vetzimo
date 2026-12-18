// Hasta sahibi borç ödemesi (hasta sahibi girişi) ve kliniğin ödeme ayarları / havale onayları (Ayarlar › Hasta sahibi ödemeleri).
const STYLE = "/owner-pay.css?v=3";
const h = (tag, cls, text, props = {}) => { const n = Object.assign(document.createElement(tag), props); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
const css = () => { if (!document.querySelector(`link[href="${STYLE}"]`)) document.head.append(Object.assign(document.createElement("link"), {rel: "stylesheet", href: STYLE})); };
const tl = (c, lang = document.documentElement.lang || "tr") => new Intl.NumberFormat(lang, {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(c / 100) + " ₺";
const when = t => t ? new Date(t * 1000).toLocaleString(document.documentElement.lang || "tr", {day: "numeric", month: "short", hour: "2-digit", minute: "2-digit"}) : "—";
const STATUS = {pending: "Ödeme bekleniyor", review: "Klinik onayı bekliyor", paid: "Ödendi", failed: "Tamamlanmadı", rejected: "Reddedildi",
  settling: "Banka onayı kontrol ediliyor", hold: "İnceleniyor (tutar farkı)", voided: "İptal edildi (borç kapalıydı)", refund: "İade bekliyor", refunded: "İade edildi"};
const GATEWAY = {teb: "TEB", paytr: "PayTR"};
/** Ödeme koşulları onay kutusu: kliniğin koşulları + platform koşulları + KVKK aydınlatması bağlantılarıyla. */
const termsBox = (tr, links, text) => {
  const l = h("label", "op-terms"); const c = h("input", "", null, {type: "checkbox", required: true});
  const span = h("span");
  const a = (href, label) => h("a", "", tr(label), {href, target: "_blank", rel: "noopener"});
  span.append(...(links.clinic ? [a(links.clinic, "Ödeme ve İade Koşulları"), document.createTextNode(", ")] : []),
    a(links.platform || "/platform/yasal/odeme-kosullari", "Ödeme, İade ve Sorumluluk Koşulları"),
    ...(links.kvkk ? [document.createTextNode(" " + tr("ve") + " "), a(links.kvkk, "KVKK Aydınlatma Metni")] : []),
    document.createTextNode(" — " + tr(text)));
  l.append(c, span); return [l, c];
};

/** Hasta sahibi: borç kartı + kartla / havale ile ödeme. */
export async function mountOwnerPay(root, {scope, tr = s => s}) {
  css();
  const call = async (body) => {
    const r = await fetch("/api/owner-pay", body ? {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/json", "X-VeTNet-Scope": scope}, body: JSON.stringify(body)} : {credentials: "same-origin"});
    const d = await r.json().catch(() => ({})); if (!r.ok) throw Error(d.error || tr("İşlem tamamlanamadı.")); return d;
  };
  let info;
  try { info = await call(); } catch { return; }
  const draw = () => {
    const box = h("section", "op-card");
    box.append(h("h2", "", tr("Borç ödeme")));
    if (info.debt <= 0) { box.append(h("p", "op-muted", tr("Ödenecek borcunuz bulunmuyor."))); }
    else if (!info.card && !info.bank) { box.append(h("p", "", tr("Borcunuz")), h("strong", "op-amount", tl(info.debt)), h("p", "op-muted", tr("Ödeme için kliniğinizle iletişime geçin."))); }
    else {
      const amount = h("input", "op-input", null, {type: "number", min: "1", max: String(info.debt / 100), step: "0.01", value: (info.debt / 100).toFixed(2), inputMode: "decimal"});
      const lab = h("label", "op-label"); lab.append(h("span", "", tr("Ödenecek tutar (₺)")), amount);
      const msg = h("p", "op-msg", "", {role: "status"});
      const actions = h("div", "op-actions");
      const [termsL, terms] = termsBox(tr, info.terms || {}, "okudum, anladım ve kabul ediyorum.");
      const go = async method => {
        const cents = Math.round(Number(amount.value) * 100);
        if (!(cents >= 100 && cents <= info.debt)) { msg.textContent = tr("Tutar 1,00 TL ile borcunuz arasında olmalı."); return; }
        if (!terms.checked) { msg.textContent = tr("Ödeme koşullarını ve aydınlatma metnini onaylayın."); terms.focus(); return; }
        actions.querySelectorAll("button").forEach(b => { b.disabled = true; }); msg.textContent = tr("Hazırlanıyor…");
        try {
          const r = await call({op: "start", method, amount: cents, terms: true});
          if (r.method === "card") { location.assign(r.url); return; }
          bank(r);
        } catch (e) { msg.textContent = e.message; actions.querySelectorAll("button").forEach(b => { b.disabled = false; }); }
      };
      if (info.card) { const b = h("button", "button primary", tr("Kartla öde"), {type: "button"}); b.addEventListener("click", () => go("card")); actions.append(b); }
      if (info.bank) { const b = h("button", "button secondary", tr("Havale / EFT ile öde"), {type: "button"}); b.addEventListener("click", () => go("bank")); actions.append(b); }
      box.append(h("p", "", tr("Borcunuz")), h("strong", "op-amount", tl(info.debt)), lab, termsL, actions, msg);
      if (info.card) box.append(h("p", "op-muted", info.cardProvider === "paytr"
        ? tr("Kart ödemeleri kliniğinizin güvenli PayTR ödeme sayfasında yapılır; ödeme kasaya kendiliğinden işlenir.")
        : tr("Kart ödemeleri Türkiye Ekonomi Bankası (TEB) Sanal POS'un 3D Secure sayfasında yapılır; kart bilgileriniz kliniğe ve VetZimo'ya ulaşmaz. Ödeme kasaya kendiliğinden işlenir.")));
    }
    if (info.payments?.length) {
      const ul = h("ul", "op-list");
      for (const p of info.payments) { const li = h("li"); li.append(h("span", "", when(p.created_at)), h("b", "", tl(p.amount)), h("small", "op-st " + p.status, tr(STATUS[p.status] || p.status))); ul.append(li); }
      if (info.payments.some(p => ["pending", "settling"].includes(p.status) && p.method === "card")) box.append(h("p", "op-muted", tr("Bankadan onay bekleyen kart ödemeniz varsa tekrar ödeme yapmayın; sonuç birkaç dakika içinde kendiliğinden işlenir.")));
      box.append(h("h3", "", tr("Son ödemelerim")), ul);
    }
    root.replaceChildren(box);
  };
  const bank = r => {
    const box = h("section", "op-card");
    const copy = (label, value) => { const row = h("div", "op-copy"); const b = h("button", "button secondary small", tr("Kopyala"), {type: "button"}); b.addEventListener("click", () => navigator.clipboard?.writeText(value).then(() => { b.textContent = tr("Kopyalandı"); }, () => {})); row.append(h("span", "", tr(label)), h("b", "", value), b); return row; };
    const ref = h("input", "op-input", null, {maxLength: 100, placeholder: tr("Banka işlem referansı (isteğe bağlı)")});
    const done = h("button", "button primary", tr("Havaleyi yaptım"), {type: "button"});
    const msg = h("p", "op-msg", "", {role: "status"});
    done.addEventListener("click", async () => { done.disabled = true; try { info = await call({op: "notify", id: r.id, reference: ref.value}); draw(); } catch (e) { msg.textContent = e.message; done.disabled = false; } });
    box.append(h("h2", "", tr("Havale / EFT bilgileri")),
      h("p", "", tr("Aşağıdaki hesaba havale yapın ve açıklamaya ödeme kodunu yazın. Klinik ödemeyi gördüğünde borcunuzdan düşülür.")),
      copy("Alıcı", r.bank.beneficiary), copy("IBAN", r.bank.iban), ...(r.bank.bankName ? [copy("Banka", r.bank.bankName)] : []), copy("Tutar", tl(r.amount)), copy("Açıklama (ödeme kodu)", r.code),
      ref, done, msg);
    root.replaceChildren(box);
  };
  draw();
}

/** Klinik: PayTR ve havale ayarları (bayi yöneticisi), onay bekleyen havaleler ve son ödemeler. */
export async function mountOwnerPayAdmin(root, {api, scope, tr = s => s}) {
  css();
  const call = async body => {
    const r = await api("/api/clinic/owner-payments", body ? {method: "POST", headers: {"Content-Type": "application/json", "X-VeTNet-Scope": scope}, body: JSON.stringify(body)} : {});
    const d = await r.json().catch(() => ({})); if (!r.ok) throw Error(d.error || tr("İşlem tamamlanamadı.")); return d;
  };
  const draw = data => {
    const wrap = h("div", "op-admin");
    const s = data.settings;
    if (s) {
      const f = h("form", "op-card", null, {noValidate: true});
      const chk = (label, on) => { const l = h("label", "op-check"); const c = h("input", "", null, {type: "checkbox", checked: on}); l.append(c, h("span", "", tr(label))); return [l, c]; };
      const inp = (label, value, props = {}) => { const l = h("label", "op-label"); const i = h("input", "op-input", null, {value: value || "", ...props}); l.append(h("span", "", tr(label)), i); return [l, i]; };
      const sec = (title, note) => { const fs = h("fieldset", "op-set"); fs.append(h("legend", "", tr(title))); if (note) fs.append(h("p", "op-muted", tr(note))); return fs; };
      // Birincil kart altyapısı: hasta sahibi "Kartla öde" dediğinde önce bu açılır; açılamazsa diğeri kendiliğinden denenir.
      const provL = h("label", "op-label"); const prov = h("select", "op-input");
      for (const [v, t] of [["teb", "Türkiye Ekonomi Bankası (TEB) Sanal POS"], ["paytr", "PayTR"]]) prov.append(h("option", "", tr(t), {value: v, selected: s.cardProvider === v}));
      provL.append(h("span", "", tr("Birincil kart altyapısı")), prov);
      // TEB Sanal POS (bayinin kendi üye işyeri sözleşmesi)
      const t = s.teb || {};
      const tebSet = sec("Türkiye Ekonomi Bankası (TEB) Sanal POS", "TEB ile kendi adınıza üye işyeri (Sanal POS) sözleşmesi yaptıysanız bankanın verdiği bilgileri girin. Tahsilat 3D Secure ile doğrudan TEB hesabınıza geçer.");
      const [tebOnL, tebOn] = chk("TEB ile kartla ödemeyi aç", t.enabled), [tebTestL, tebTest] = chk("TEB test ortamı (gerçek para çekilmez)", t.test !== false);
      const [cidL, cid] = inp("Mağaza numarası (Client ID)", t.clientId, {inputMode: "numeric", maxLength: 20, autocomplete: "off"});
      const [tuserL, tuser] = inp("API kullanıcı adı", t.apiUser, {maxLength: 64, autocomplete: "off"});
      const [skL, sk] = inp(t.hasStoreKey ? "Mağaza anahtarı (Store Key) · kayıtlı, değiştirmek için yazın" : "Mağaza anahtarı (Store Key)", "", {type: "password", autocomplete: "new-password", maxLength: 128});
      const [apL, ap] = inp(t.hasApiPass ? "API şifresi · kayıtlı, değiştirmek için yazın" : "API şifresi", "", {type: "password", autocomplete: "new-password", maxLength: 128});
      // Banka adresleri: boş bırakılırsa seçili ortamın TEB varsayılanı kullanılır; yalnız banka farklı adres verdiyse doldurulur.
      const mode = () => (tebTest.checked ? "test" : "live");
      const custom = (v, k) => (v && t.defaults && v !== t.defaults.test?.[k] && v !== t.defaults.live?.[k] ? v : "");
      const adv = h("details", "op-adv"); adv.append(h("summary", "", tr("Gelişmiş: banka adresleri")));
      const [gateL, gate] = inp("3D ödeme sayfası adresi", custom(t.gate, "gate"), {maxLength: 200, inputMode: "url"});
      const [apiL, apiU] = inp("Sorgu / iade (API) adresi", custom(t.api, "api"), {maxLength: 200, inputMode: "url"});
      const ph = () => { gate.placeholder = t.defaults?.[mode()]?.gate || ""; apiU.placeholder = t.defaults?.[mode()]?.api || ""; };
      tebTest.addEventListener("change", ph); ph();
      adv.append(gateL, apiL, h("p", "op-muted", tr("Boş bırakırsanız seçili ortamın TEB adresi kullanılır.")));
      const ret = h("p", "op-muted"); ret.append(h("span", "", tr("TEB'e bildireceğiniz başarılı/başarısız dönüş adresi: ")), h("code", "", data.tebReturn || ""));
      tebSet.append(tebOnL, tebTestL, cidL, tuserL, skL, apL, adv, ret);
      const paySet = sec("PayTR", "PayTR ile kendi mağaza sözleşmeniz varsa bilgilerini girin. İki altyapıyı birlikte açarsanız birincisi açılamadığında diğeri kullanılır.");
      const [cardL, card] = chk("PayTR ile kartla ödemeyi aç (kendi PayTR mağazanız)", s.card), [testL, test] = chk("PayTR test modu (gerçek para çekilmez)", s.test);
      const [midL, mid] = inp("PayTR Mağaza No", s.merchantId, {inputMode: "numeric", maxLength: 12});
      const [keyL, key] = inp(s.hasKey ? "Mağaza Parola · kayıtlı, değiştirmek için yazın" : "Mağaza Parola (merchant_key)", "", {type: "password", autocomplete: "off", maxLength: 64});
      const [saltL, salt] = inp(s.hasSalt ? "Mağaza Gizli Anahtar · kayıtlı, değiştirmek için yazın" : "Mağaza Gizli Anahtar (merchant_salt)", "", {type: "password", autocomplete: "off", maxLength: 64});
      const [bankL, bank] = chk("Havale / EFT ile ödemeyi aç", s.bank);
      const [ibanL, iban] = inp("IBAN", s.iban, {maxLength: 34, placeholder: "TR.."});
      const [benL, ben] = inp("Alıcı adı", s.beneficiary, {maxLength: 120});
      const [bnL, bn] = inp("Banka (isteğe bağlı)", s.bankName, {maxLength: 80});
      // Farklı bankalar için ek hesaplar (en çok 4): hasta sahibine ödeme sayfasında hepsi gösterilir.
      const extra = h("div", "op-banks");
      const bankRows = [];
      const addBank = (x = {}) => {
        if (bankRows.length >= 4) return;
        const row = h("div", "op-bank-row");
        const [nL, n] = inp("Banka", x.bankName, {maxLength: 80}), [iL, i] = inp("IBAN", x.iban, {maxLength: 34, placeholder: "TR.."}), [bL, bb] = inp("Alıcı adı", x.beneficiary, {maxLength: 120});
        const del = h("button", "button secondary small", tr("Kaldır"), {type: "button"});
        del.addEventListener("click", () => { row.remove(); bankRows.splice(bankRows.indexOf(item), 1); more.hidden = bankRows.length >= 4; });
        const item = {n, i, bb};
        row.append(nL, iL, bL, del); extra.append(row); bankRows.push(item);
        more.hidden = bankRows.length >= 4;
      };
      const more = h("button", "button secondary small", tr("+ Başka banka hesabı ekle"), {type: "button"});
      more.addEventListener("click", () => addBank());
      for (const x of s.banks || []) addBank(x);
      const msg = h("p", "op-msg", "", {role: "status"});
      const save = h("button", "button primary", tr("Kaydet"), {type: "submit"});
      const cb = h("p", "op-muted"); cb.append(h("span", "", tr("PayTR panelinde Bildirim URL alanına yazın: ")), h("code", "", data.callback));
      paySet.append(cardL, testL, midL, keyL, saltL, cb);
      const bankSet = sec("Havale / EFT", "Hasta sahibi tutarı doğrudan IBAN'ınıza gönderir; hesabınızda gördükten sonra onaylarsınız.");
      bankSet.append(bankL, ibanL, benL, bnL, extra, more);
      // Ödeme, İade ve Sorumluluk Koşulları onayı (kart veya havale açıkken zorunlu).
      const [termsL, terms] = termsBox(tr, {platform: "/platform/yasal/odeme-kosullari"}, "okudum; bayi, kullanıcı ve hasta sahibi ödemelerinde kendi rolüm çerçevesindeki sorumluluğu kliniğim adına kabul ediyorum.");
      const termsInfo = s.terms?.at ? h("p", "op-muted", `${tr("Son onay")}: ${when(s.terms.at)}${s.terms.by ? " · " + s.terms.by : ""}`) : null;
      f.append(h("h3", "", tr("Hasta sahibi ödeme ayarları")), h("p", "op-muted", tr("Borcu olan hasta sahipleri, hasta sahibi girişinden veya gönderdiğiniz ödeme bağlantısından kartla ya da havale ile öder. Ödemeler kendi hesabınıza gelir.")),
        provL, tebSet, paySet, bankSet, termsL, ...(termsInfo ? [termsInfo] : []),
        h("p", "op-muted", tr("Borcu olan hasta sahiplerine Muhasebe › Borç Hatırlatma ekranından “Ödeme talebi” gönderebilirsiniz: toplam borç, ödeme bağlantısı, klinik adı ve telefonu SMS ile gider; uygulama hesabı olana bildirim de düşer.")), msg, save);
      f.addEventListener("submit", async e => {
        e.preventDefault();
        if ((card.checked || bank.checked || tebOn.checked) && !terms.checked) { msg.textContent = tr("Ödeme, İade ve Sorumluluk Koşulları'nı onaylayın."); terms.focus(); return; }
        save.disabled = true; msg.textContent = tr("Kaydediliyor…");
        try { draw(await call({op: "settings", cardProvider: prov.value, terms: terms.checked,
          teb: {enabled: tebOn.checked, test: tebTest.checked, clientId: cid.value.trim(), apiUser: tuser.value.trim(), storeKey: sk.value, apiPass: ap.value, gate: gate.value.trim(), api: apiU.value.trim()},
          card: card.checked, test: test.checked, merchantId: mid.value, key: key.value, salt: salt.value, bank: bank.checked, iban: iban.value, beneficiary: ben.value, bankName: bn.value, banks: bankRows.map(x => ({bankName: x.n.value, iban: x.i.value, beneficiary: x.bb.value}))})); }
        catch (er) { msg.textContent = er.message; save.disabled = false; }
      });
      wrap.append(f);
    }
    const list = h("section", "op-card");
    list.append(h("h3", "", tr("Hasta sahibi ödemeleri")));
    const waiting = data.payments.filter(p => p.method === "bank" && ["pending", "review"].includes(p.status));
    if (waiting.length) list.append(h("p", "op-muted", tr("Havaleyi banka hesabınızda gördükten sonra onaylayın; tutar borçlu satışlara tahsilat olarak işlenir.")));
    if (!data.payments.length) list.append(h("p", "op-muted", tr("Henüz online ödeme yok.")));
    for (const p of data.payments) {
      const row = h("div", "op-row");
      const via = p.method === "card" ? tr("Kart") + (GATEWAY[p.gateway] ? " · " + GATEWAY[p.gateway] : "") : tr("Havale");
      const left = h("div"); left.append(h("b", "", p.customer_name || "—"), h("small", "", `${when(p.created_at)} · ${via} · ${tr("Kod")} ${p.code}${p.reference ? " · " + tr("Ref") + " " + p.reference : ""}${p.bank_ref ? " · " + tr("Banka ref.") + " " + p.bank_ref : ""}${p.terms_at ? " · " + tr("Koşullar onaylı") : ""}`));
      row.append(left, h("strong", "", tl(p.amount)), h("span", "op-st " + p.status, tr(STATUS[p.status] || p.status)));
      const rowMsg = h("p", "op-msg", "", {role: "status"});
      if (p.method === "bank" && ["pending", "review"].includes(p.status)) {
        const ok = h("button", "button primary small", tr("Hesaba geçti · onayla"), {type: "button"});
        const no = h("button", "button secondary small", tr("Reddet"), {type: "button"});
        ok.addEventListener("click", async () => { ok.disabled = true; try { draw(await call({op: "decide", id: p.id, action: "approve", verified: true})); } catch (e) { rowMsg.textContent = e.message; ok.disabled = false; } });
        no.addEventListener("click", async () => { no.disabled = true; try { draw(await call({op: "decide", id: p.id, action: "reject"})); } catch (e) { rowMsg.textContent = e.message; no.disabled = false; } });
        const act = h("div", "op-actions"); act.append(ok, no); row.append(act, rowMsg);
      }
      if (p.status === "refund" && s) {
        // Borç başka yolla kapandıktan sonra gelen ve iptal edilemeyen TEB tahsilatı: iki adımlı onayla bankadan iade.
        const act = h("div", "op-actions");
        const ask = h("button", "button secondary small", tr("İade et"), {type: "button"});
        ask.addEventListener("click", () => {
          const yes = h("button", "button primary small", tr("Evet, kartına iade et"), {type: "button"}), cancel = h("button", "button secondary small", tr("Vazgeç"), {type: "button"});
          cancel.addEventListener("click", () => act.replaceChildren(ask));
          yes.addEventListener("click", async () => { yes.disabled = cancel.disabled = true; rowMsg.textContent = tr("Bankaya iade isteği gönderiliyor…");
            try { draw(await call({op: "teb-refund", id: p.id, confirm: true})); } catch (e) { rowMsg.textContent = e.message; yes.disabled = cancel.disabled = false; } });
          act.replaceChildren(h("span", "op-muted", `${tl(p.amount)} ${tr("tutarı hasta sahibinin kartına iade edilecek.")}`), yes, cancel);
        });
        act.append(ask); row.append(act, rowMsg);
      }
      list.append(row);
    }
    wrap.append(list);
    root.replaceChildren(wrap);
  };
  try { draw(await call()); } catch (e) { root.replaceChildren(h("p", "op-msg", e.message)); }
}
