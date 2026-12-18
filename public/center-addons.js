// Merkez yönetimi · Ek paketler: SMS / WhatsApp kredisi, kullanıcı, şube, hasta ve hasta sahibi kaydı, depolama ve "Diğer" ek hizmet paketleri.
// Paketler bayinin Abonelik mağazasında (Ek paketler) satılır; kart (TEB Sanal POS) ödemesi otomatik, havale "Ödeme Kanalları"ndan onayla krediye dönüşür.
const money = cents => new Intl.NumberFormat("tr-TR", {style: "currency", currency: "TRY"}).format((cents || 0) / 100);
const ORDER = ["vsms", "sms", "whatsapp", "users", "branches", "patients", "clients", "storage", "other"];
const UNIT = {sms: "adet SMS", whatsapp: "adet mesaj", users: "kullanıcı", branches: "şube", patients: "hasta kaydı", clients: "hasta sahibi kaydı", storage: "GB", other: "adet"};

export async function mountAddonAdmin(content, {call, el, status}) {
  const [{packages, kinds, hidden}, orders] = await Promise.all([call("addons"), call("saas-orders")]);
  let rows = packages.map(p => ({...p}));
  const editor = el("div", "", {className: "addon-editor"});
  const input = (value, props = {}) => { const i = el("input", "", props); i.value = value ?? ""; return i; };

  function draw() {
    editor.replaceChildren();
    for (const kind of ORDER) {
      const group = el("section", "", {className: "addon-group"});
      const head = el("header", "", {className: "addon-group-head"});
      head.append(el("h4", kinds[kind] || kind));
      const add = el("button", "+ " + (kinds[kind] || kind) + " paketi ekle", {type: "button", className: "button small"});
      add.addEventListener("click", () => { rows.push({id: "", kind, name: "", quantity: kind === "sms" || kind === "whatsapp" ? 1000 : 1, price: null, vat: "included", active: true, description: ""}); draw(); });
      head.append(add);
      group.append(head);
      const list = rows.map((r, i) => [r, i]).filter(([r]) => r.kind === kind);
      if (!list.length) group.append(el("p", "Bu türde paket yok.", {className: "muted"}));
      for (const [r, i] of list) {
        const card = el("div", "", {className: "addon-row" + (r.active ? "" : " is-off")});
        const name = input(r.name, {maxLength: 80, placeholder: "Paket adı (ör. SMS 1.000)", ariaLabel: "Paket adı"});
        name.addEventListener("input", () => { r.name = name.value; });
        const qty = input(r.quantity, {type: "number", min: 1, max: 10000000, step: 1, ariaLabel: "Adet"});
        qty.addEventListener("input", () => { r.quantity = parseInt(qty.value, 10) || 0; });
        const price = input(r.price != null ? (r.price / 100).toFixed(2) : "", {type: "number", min: 0, step: "0.01", placeholder: "Fiyat (TL)", ariaLabel: "Fiyat TL"});
        price.addEventListener("input", () => { const v = parseFloat(price.value.replace(",", ".")); r.price = Number.isFinite(v) && v > 0 ? Math.round(v * 100) : null; });
        const vat = el("select", "", {ariaLabel: "KDV"});
        for (const [v, t] of [["included", "KDV dahil"], ["excluded", "+ KDV"]]) vat.append(el("option", t, {value: v, selected: r.vat === v}));
        vat.addEventListener("change", () => { r.vat = vat.value; });
        const active = el("label", "", {className: "addon-check"});
        const box = el("input", "", {type: "checkbox", checked: !!r.active});
        box.addEventListener("change", () => { r.active = box.checked; card.classList.toggle("is-off", !box.checked); });
        active.append(box, document.createTextNode(" Satışta"));
        const desc = input(r.description, {maxLength: 240, placeholder: "Kısa açıklama (bayi mağazasında görünür)", ariaLabel: "Açıklama"});
        desc.addEventListener("input", () => { r.description = desc.value; });
        const del = el("button", "Sil", {type: "button", className: "button small danger"});
        del.addEventListener("click", () => { rows.splice(i, 1); draw(); });
        const unit = el("span", UNIT[kind] || "", {className: "muted"});
        const q = el("div", "", {className: "addon-qty"}); q.append(qty, unit);
        card.append(name, q, price, vat, active, del, desc);
        group.append(card);
      }
      editor.append(group);
    }
  }
  // Genel gizleme: açıkken hiçbir bayi ek paket görmez ve satın alamaz (paket tek tek "Satışta" kutusuyla da kapatılabilir).
  const hideLabel = el("label", "", {className: "addon-check addon-hide"});
  const hideBox = el("input", "", {type: "checkbox", checked: !!hidden});
  hideLabel.append(hideBox, document.createTextNode(" Ek paketleri tüm bayilerden gizle"));
  const save = el("button", "Ek paketleri kaydet", {type: "button", className: "button primary"});
  save.addEventListener("click", async () => {
    save.disabled = true;
    try {
      const r = await call("addons", {hidden: hideBox.checked, packages: rows.map(({id, kind, name, quantity, price, vat, active, description}) => ({id, kind, name: name.trim(), quantity, price, vat, active, description: (description || "").trim()}))});
      rows = r.packages.map(p => ({...p})); draw();
      status.textContent = "Ek paketler kaydedildi. Bayi mağazasında hemen görünür.";
    } catch (e) { status.textContent = e.message; }
    finally { save.disabled = false; }
  });

  // ── Bayilere ek paket yükle: havale / elden ödeme sonrası bayiyi arayıp katalogdaki paketi yükler.
  const loader = mountLoader({call, el, kinds, packages: () => rows.filter(r => r.id)});

  const addonOrders = (orders.rows || []).filter(r => r.period === "addon");
  const labels = {pending: "Ödeme bekleniyor", review: "Havale kontrolü", paid: "Ödendi · kredi tanımlandı", failed: "Başarısız", rejected: "Reddedildi"};
  const tbl = el("div", "", {className: "table-wrap"});
  if (addonOrders.length) {
    const t = el("table");
    t.innerHTML = "<thead><tr><th>Tarih</th><th>Bayi</th><th>Paket</th><th>Tutar</th><th>Yöntem</th><th>Durum</th></tr></thead>";
    const body = el("tbody");
    for (const r of addonOrders) {
      const tr = el("tr");
      for (const v of [new Date(r.created_at * 1000).toLocaleString("tr-TR"), r.partner_name || r.partner_id, r.plan_name, money(r.amount), r.method === "card" ? "Kredi kartı" : "EFT / Havale", labels[r.status] || r.status]) tr.append(el("td", v));
      body.append(tr);
    }
    t.append(body); tbl.append(t);
  } else tbl.append(el("p", "Henüz ek paket siparişi yok.", {className: "muted"}));

  draw();
  const jump = el("a", "", {className: "ax-jump", href: "/yonetim?tab=ek-paket-yukle"});
  jump.append(el("strong", "Bayiye ek paket yükle"), el("span", "Havale / elden ödeme sonrası bayiyi arayıp SMS, WhatsApp ve diğer ek paketleri elle yükleyin →"));
  content.replaceChildren(
    jump,
    el("h3", "Ek paketler"),
    hideLabel,
    el("p", "Ek paketler yalnız ücretli aktif aboneliği olan bayilerin Abonelik mağazasında görünür; deneme (demo) ve Ücretsiz paketteki bayilerde ve satış sitesinde görünmez. Bayiler aylık SMS / WhatsApp hakkı bittiğinde bu paketlerden alır; ek kredi süresizdir ve aylık hak bittikten sonra kullanılır. Kullanıcı, şube, hasta, hasta sahibi kaydı ve depolama paketleri bayinin paket sınırına eklenir. \"Diğer\" türüyle kurulum, eğitim gibi serbest ek hizmetler satabilirsiniz. Fiyatı boş bırakılan paket satışta görünmez.", {className: "muted"}),
    editor, save,
    el("h3", "Bayilere ek paket yükle"), loader,
    el("h3", "Ek paket siparişleri"),
    el("p", "Havale ile ödenen ek paketleri \"Ödeme Kanalları\" sekmesinde tutarı doğrulayıp onaylayın; onayla kredi bayiye otomatik tanımlanır. Kartla ödemeler otomatik onaylanır.", {className: "muted"}),
    tbl);
}

/** Ayrı sayfa: Bayiler › Bayiye Ek Paket Yükle (bayi ayrıntısından ?partner= ile bayi seçili açılır). */
export async function mountAddonLoad(content, {call, el, partner = ""}) {
  const {packages, kinds} = await call("addons");
  const loader = mountLoader({call, el, kinds, packages: () => packages.filter(r => r.id), partner});
  const intro = el("div", "", {className: "ax-intro"});
  intro.append(el("h3", "Bayiye ek paket yükle"), el("p", "1) Bayiyi adı, kodu ya da telefonuyla arayın · 2) Paketi ve adedi seçin · 3) Havale referansını yazıp yükleyin. Aynı işlem iki kez kaydedilmez.", {className: "muted"}));
  content.replaceChildren(intro, loader);
}

const fmt = n => new Intl.NumberFormat("tr-TR").format(n || 0);
const CSS = `.ax-load{display:grid;gap:14px;max-width:1100px}\n.ax-jump{display:grid;gap:4px;margin:0 0 18px;padding:16px 18px;border-radius:14px;color:#fff;text-decoration:none;background:linear-gradient(120deg,var(--primary,#6d28d9),#db2777,var(--primary,#6d28d9));background-size:220% 100%;animation:axFlow 8s ease infinite;box-shadow:0 10px 26px -14px var(--primary,#6d28d9)}.ax-jump strong{font-size:17px}.ax-jump span{opacity:.92;font-size:14px}.ax-jump:hover{filter:brightness(1.06)}.ax-jump:focus-visible{outline:3px solid currentColor;outline-offset:3px}\n@keyframes axFlow{0%,100%{background-position:0 50%}50%{background-position:100% 50%}}@media (prefers-reduced-motion:reduce){.ax-jump{animation:none}}\n.ax-intro h3{margin:0 0 4px}
.ax-search{display:grid;gap:6px;position:relative}.ax-search input{width:100%;min-height:42px;font-size:15px}
.ax-hits{display:grid;gap:4px;max-height:280px;overflow:auto;border:1px solid var(--line,#ddd);border-radius:10px;padding:4px;background:var(--surface,#fff)}
.ax-hit{display:flex;justify-content:space-between;gap:10px;text-align:left;padding:9px 10px;border:0;border-radius:8px;background:transparent;color:inherit;cursor:pointer;font:inherit}
.ax-hit:hover,.ax-hit:focus-visible{background:color-mix(in srgb,var(--primary,#2563eb) 10%,transparent)}.ax-hit small{opacity:.7}
.ax-card{border:1px solid var(--line,#ddd);border-radius:12px;padding:14px;display:grid;gap:12px;min-width:0}
.ax-head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;align-items:center}.ax-head h4{margin:0;font-size:17px}
.ax-tag{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;background:color-mix(in srgb,currentColor 10%,transparent)}
.ax-tag.bad{color:#b42318}.ax-tag.ok{color:#067647}
.ax-bal{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:8px}
.ax-bal div{border:1px solid var(--line,#ddd);border-radius:10px;padding:8px 10px;min-width:0}.ax-bal b{display:block;font-size:18px;font-variant-numeric:tabular-nums}.ax-bal span{font-size:12px;opacity:.75}
.ax-bal div.low b{color:#b54708}.ax-bal div.zero b{color:#b42318}
.ax-pk{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,190px),1fr));gap:8px}
.ax-pk label{position:relative;display:grid;gap:2px;border:1px solid var(--line,#ddd);border-radius:10px;padding:10px;cursor:pointer;min-width:0}
.ax-pk label:has(input:checked){border-color:var(--primary,#2563eb);box-shadow:0 0 0 2px color-mix(in srgb,var(--primary,#2563eb) 30%,transparent)}
.ax-pk input{position:absolute;inset:0;width:1px;height:1px;margin:0;opacity:0;pointer-events:none}.ax-pk label:has(input:focus-visible){outline:2px solid var(--primary,#2563eb);outline-offset:2px}.ax-pk small{opacity:.7}
.ax-kind{margin:4px 0 0;font-size:13px;opacity:.75;grid-column:1/-1}
.ax-form{display:grid;grid-template-columns:110px minmax(0,1fr) auto;gap:8px;align-items:end}.ax-form label{display:grid;gap:4px;font-size:13px}
.ax-sum{font-size:14px}.ax-ok{color:#067647;font-weight:600}.ax-err{color:#b42318;font-weight:600}
.ax-led{width:100%;border-collapse:collapse;font-size:13px}.ax-led td,.ax-led th{padding:6px 8px;border-top:1px solid var(--line,#eee);text-align:left;vertical-align:top}
.ax-led td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.ax-led td.p{color:#067647}.ax-led td.m{color:#b42318}
@media(max-width:640px){.ax-form{grid-template-columns:1fr}}`;

function mountLoader({call, el, kinds, packages, partner = ""}) {
  if (!document.getElementById("ax-load-css")) { const st = document.createElement("style"); st.id = "ax-load-css"; st.textContent = CSS; document.head.append(st); }
  const root = el("div", "", {className: "ax-load"});
  const box = el("div", "", {className: "ax-search"});
  const q = el("input", "", {type: "search", placeholder: "Bayi ara: ad, kod veya telefon", ariaLabel: "Bayi ara", autocomplete: "off"});
  const hits = el("div", "", {className: "ax-hits", role: "listbox"}); hits.hidden = true;
  box.append(q, hits);
  const card = el("div", ""); 
  root.append(el("p", "Havale veya elden ödeme alındıktan sonra bayiyi bulun, paketi seçip yükleyin. Kredi hemen bayinin hesabına geçer. Ek krediler süresizdir: kullanılıp bitene ya da bayilik süresi sona erene kadar geçerlidir; bitince gönderim durur.", {className: "muted"}), box, card);

  let timer = 0, seq = 0, selected = null;
  const search = async () => {
    const my = ++seq, term = q.value.trim();
    try {
      const digits = term.replace(/\D/g, "");
      const url = "partners?pick=1&" + (digits.length >= 10 && digits.length === term.replace(/[\s()+-]/g, "").length ? "phone=" + digits.slice(-10) : "q=" + encodeURIComponent(term));
      const {partners = []} = await call(url);
      if (my !== seq) return;
      hits.replaceChildren(...(partners.length ? partners.slice(0, 30).map(p => {
        const b = el("button", "", {type: "button", className: "ax-hit", role: "option"});
        const left = el("span", ""); left.append(el("strong", p.name || p.id), document.createTextNode(p.code ? " · " + p.code : ""));
        b.append(left, el("small", (p.phone || "") + (Number(p.active) === 1 ? "" : " · pasif")));
        b.addEventListener("click", () => { hits.hidden = true; q.value = p.name || ""; open(p.id); });
        return b;
      }) : [el("p", "Eşleşen bayi yok.", {className: "muted"})]));
      hits.hidden = false;
    } catch (e) { if (my === seq) { hits.replaceChildren(el("p", e.message, {className: "ax-err"})); hits.hidden = false; } }
  };
  q.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(search, 250); });
  q.addEventListener("focus", () => { if (!hits.childElementCount) search(); else hits.hidden = false; });
  q.addEventListener("keydown", e => { if (e.key === "Escape") hits.hidden = true; if (e.key === "ArrowDown") hits.querySelector("button")?.focus(); });
  document.addEventListener("click", e => { if (root.isConnected && !box.contains(e.target)) hits.hidden = true; });
  if (partner) queueMicrotask(() => open(partner));

  async function open(id) {
    selected = id;
    card.replaceChildren(el("p", "Yükleniyor…", {className: "muted"}));
    try { const d = await call("addon-partner?id=" + encodeURIComponent(id)); if (selected === id) draw(d); }
    catch (e) { card.replaceChildren(el("p", e.message, {className: "ax-err"})); }
  }

  function draw(d) {
    const c = el("section", "", {className: "ax-card"});
    const head = el("div", "", {className: "ax-head"});
    const t = el("div", ""); t.append(el("h4", d.partner.name), el("small", [d.partner.code, d.partner.phone].filter(Boolean).join(" · "), {className: "muted"}));
    const tags = el("div", "");
    const sub = d.partner.subscription;
    if (sub) tags.append(el("span", (sub.plan_name || "Paket") + " · bitiş " + new Date(sub.ends_on + "T12:00:00").toLocaleDateString("tr-TR"), {className: "ax-tag"}));
    tags.append(document.createTextNode(" "), d.ended ? el("span", "Bayilik sona ermiş", {className: "ax-tag bad"}) : el("span", "Bayilik aktif", {className: "ax-tag ok"}));
    head.append(t, tags); c.append(head);

    const bal = el("div", "", {className: "ax-bal"});
    for (const k of ORDER) {
      const v = d.balances[k] || 0;
      if (!v && !["vsms", "sms", "whatsapp"].includes(k)) continue;
      const msg = ["vsms", "sms", "whatsapp"].includes(k);
      const tile = el("div", "", {className: msg && v <= 0 ? "zero" : msg && v <= 200 ? "low" : ""});
      tile.append(el("b", fmt(v)), el("span", kinds[k] || k));
      bal.append(tile);
    }
    c.append(el("strong", "Kalan ek krediler"), bal);

    const status = el("p", "", {className: "ax-sum", role: "status", ariaLive: "polite"});
    if (d.ended) c.append(el("p", "Bu bayinin bayilik süresi bitmiş. Önce aboneliği yenileyin; süresi bitmiş bayiye ek paket yüklenmez.", {className: "ax-err"}));
    else {
      if (!d.eligible) c.append(el("p", "Not: Bu bayi şu an ücretli pakette değil (deneme / Ücretsiz). Paket yine de yüklenebilir; bayi mağazasında ek paketleri görmez.", {className: "muted"}));
      const list = packages().filter(p => p.quantity > 0);
      const grid = el("div", "", {className: "ax-pk", role: "radiogroup", ariaLabel: "Ek paket"});
      let last = "";
      for (const k of ORDER) for (const p of list.filter(x => x.kind === k)) {
        if (k !== last) { grid.append(el("p", kinds[k] || k, {className: "ax-kind"})); last = k; }
        const l = el("label", "");
        const r = el("input", "", {type: "radio", name: "ax-pkg", value: p.id});
        l.append(r, el("strong", p.name || p.id), el("small", fmt(p.quantity) + " " + (UNIT[k] || "") + (p.price != null ? " · " + money(p.price) : "") + (p.active ? "" : " · satışta değil")));
        grid.append(l);
      }
      if (!list.length) grid.append(el("p", "Katalogda kayıtlı ek paket yok. Önce yukarıdan paket ekleyip kaydedin.", {className: "muted"}));
      const form = el("form", "", {className: "ax-form"});
      const count = el("input", "", {type: "number", min: 1, max: 100, step: 1, value: 1, required: true});
      const note = el("input", "", {maxLength: 160, placeholder: "Havale referansı / dekont no / not"});
      const lc = el("label", ""); lc.append(document.createTextNode("Paket adedi"), count);
      const ln = el("label", ""); ln.append(document.createTextNode("Ödeme notu"), note);
      const go = el("button", "Paketi yükle", {type: "submit", className: "button primary"});
      form.append(lc, ln, go);
      const summary = () => {
        const id = grid.querySelector("input:checked")?.value, p = list.find(x => x.id === id), n = Math.max(1, Math.min(100, parseInt(count.value, 10) || 1));
        status.className = "ax-sum"; status.textContent = p ? "Yüklenecek: " + fmt(p.quantity * n) + " " + (UNIT[p.kind] || kinds[p.kind] || "") + " (" + (p.name || p.id) + (n > 1 ? " × " + n : "") + ")" : "Bir paket seçin.";
      };
      grid.addEventListener("change", summary); count.addEventListener("input", summary);
      let requestId = crypto.randomUUID();
      form.addEventListener("submit", async e => {
        e.preventDefault();
        const id = grid.querySelector("input:checked")?.value;
        if (!id) { status.className = "ax-sum ax-err"; status.textContent = "Bir paket seçin."; return; }
        go.disabled = true;
        try {
          const r = await call("addon-load", {partnerId: d.partner.id, packageId: id, count: parseInt(count.value, 10) || 1, note: note.value.trim(), requestId});
          requestId = crypto.randomUUID();
          await open(d.partner.id);
          const s = card.querySelector(".ax-sum");
          if (s) { s.className = "ax-sum ax-ok"; s.textContent = (r.duplicate ? "Bu yükleme zaten yapılmıştı. " : "Yüklendi: ") + fmt(r.quantity) + " " + (kinds[r.kind] || r.kind) + ". Yeni bakiye: " + fmt(r.balances[r.kind]); }
        } catch (err) { status.className = "ax-sum ax-err"; status.textContent = err.message; go.disabled = false; }
      });
      c.append(el("strong", "Yüklenecek paket"), grid, form);
    }
    c.append(status);

    // Elle düzeltme: katalog dışı miktar ekleme / hatalı yüklemeyi düşme.
    const fix = el("details", "");
    fix.append(el("summary", "Elle düzeltme (katalog dışı miktar ekle / düş)"));
    const f = el("form", "", {className: "addon-credit"});
    const kind = el("select", "", {ariaLabel: "Tür"});
    for (const k of ORDER) kind.append(el("option", kinds[k] || k, {value: k}));
    const delta = el("input", "", {type: "number", required: true, step: 1, placeholder: "Adet (+ ekler, − düşer)", ariaLabel: "Adet"});
    const reason = el("input", "", {required: true, maxLength: 200, placeholder: "Açıklama (ör. kampanya hediyesi)", ariaLabel: "Açıklama"});
    const fs = el("p", "", {role: "status"});
    f.append(kind, delta, reason, el("button", "Kaydet", {type: "submit", className: "button"}));
    f.addEventListener("submit", async e => {
      e.preventDefault();
      try {
        await call("addon-credit", {partnerId: d.partner.id, kind: kind.value, delta: parseInt(delta.value, 10), reason: reason.value.trim()});
        await open(d.partner.id);
      } catch (err) { fs.className = "ax-err"; fs.textContent = err.message; }
    });
    fix.append(f, fs);
    if (!d.ended) c.append(fix);

    const led = el("div", "", {className: "table-wrap"});
    if (d.ledger.length) {
      const t2 = el("table", "", {className: "ax-led"});
      t2.innerHTML = "<thead><tr><th>Tarih</th><th>Tür</th><th>Açıklama</th><th>Adet</th></tr></thead>";
      const b = el("tbody");
      for (const r of d.ledger) {
        const tr = el("tr");
        tr.append(el("td", new Date(r.created_at).toLocaleString("tr-TR")), el("td", r.label), el("td", r.reason + (r.actor ? " · " + r.actor : "")), el("td", (r.delta > 0 ? "+" : "") + fmt(r.delta), {className: "n " + (r.delta > 0 ? "p" : "m")}));
        b.append(tr);
      }
      t2.append(b); led.append(t2);
    } else led.append(el("p", "Henüz ek kredi hareketi yok.", {className: "muted"}));
    c.append(el("strong", "Son hareketler"), led);
    card.replaceChildren(c);
  }
  return root;
}
