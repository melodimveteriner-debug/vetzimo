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

export async function mountCenterSms(root, {call}) {
  css();
  const msg = h("p", "mk-status", "", {role: "status"});
  const say = (t, bad) => { msg.textContent = t; msg.classList.toggle("mk-error", !!bad); };
  const run = async (btn, fn) => { btn.disabled = true; try { await fn(); } catch (e) { say(e.message, true); } finally { btn.disabled = false; } };

  let lastPackages = [];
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
      lab("İleti türü (İYS)", iys, "Hatırlatma, onam ve şifre mesajları bilgilendirme amaçlıdır. Kampanya mesajı gönderiyorsanız ticari seçin; İYS'de reddi olan alıcıya gönderilmez."),
      h("strong", "", "Merkez SMS'leri (demo doğrulama kodu, size gelen uyarılar, abonelik hatırlatmaları)"), centerBox,
      lab("Yeni demoya hediye VetZimo SMS kredisi", gift, "Telefonla doğrulanıp otomatik açılan her demoya bir kez tanımlanır. 0 = yok."),
      lab("İş ortağı kodu", partnerCode, "Netgsm size verdiyse; boş bırakılabilir."), rmL, h("div", "mk-row", null), save);
    f.addEventListener("submit", e => { e.preventDefault(); run(save, async () => {
      draw(await call("sms-provider", {...collectWa(), enabled: en.checked, apiKey: key.value.trim(), sender: sender.value.trim(), iys: iys.value, demoGift: parseInt(gift.value, 10) || 0,
        partnerCode: partnerCode.value.trim(), centerSms: centerVal(), removeKey: rm.checked}));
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
      h("p", "mk-muted", "Netgsm'den aldığınız SMS'leri bayilere paket olarak satarsınız. Bayi Ayarlar › Hesap ve abonelik › Abonelik mağazası › VetZimo SMS sekmesinden kartla (PayTR) veya havaleyle alır; ödeme onaylanınca kredisi tanımlanır. 1 kredi = 1 SMS parçası (160 standart / 155 Türkçe / 70 Unicode karakter)."));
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
    wrap.append(status, msg, cols, cols2, log);
    root.replaceChildren(wrap);
  };
  draw(await call("sms-provider"));
}
