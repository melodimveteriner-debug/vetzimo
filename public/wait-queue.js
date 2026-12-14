// Sıramatik (klinik ekibi): bilet ver, oda olarak sıradakini çağır, hizmete al, tamamla, başka hatta aktar;
// randevudan "geldi" kaydı; yöneticiler için hat/oda ayarları ve TV/kiosk ekran bağlantıları.
// Sunucudan gelen metinler textContent ile yazılır; tarih ve süreler cihaz saatine göre değil sunucu saatine göre hesaplanır.

const LANGS = [["tr", "Türkçe"], ["en", "English"], ["de", "Deutsch"], ["es", "Español"], ["fr", "Français"], ["it", "Italiano"], ["nl", "Nederlands"], ["pt", "Português"], ["id", "Bahasa Indonesia"], ["ru", "Русский"], ["zh", "中文"], ["ja", "日本語"], ["ko", "한국어"], ["fa", "فارسی"]];

export function mountWaitQueue(root, { fetch: api, tr, toast, branch, searchPatients, appointments, ownerOf }) {
  if (!document.querySelector('link[data-wq-css]')) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/wait-queue.css?v=1"; l.dataset.wqCss = "1"; document.head.append(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "wq-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-wq-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-wq-" + k, JSON.stringify(v)); } catch {} } };
  // Bayi yöneticisi şube seçebilir; seçim yoksa sunucu ilk etkin şubeyi açar.
  let pickBranch = store.get("branch", "");
  const curBranch = () => pickBranch || branch() || "";
  let data = null, tab = store.get("tab", "hall"), offset = 0, busy = false, timer = 0, picked = null, issuedCard = null;
  const nowSec = () => Math.floor(Date.now() / 1000 + offset);
  const mins = s => Math.max(0, Math.round((nowSec() - s) / 60));
  const send = async (action, body = {}) => {
    if (busy) return null; busy = true;
    try {
      const r = await api("/api/queue/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ branch: data?.branch || curBranch(), ...body }) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || t("İşlem tamamlanamadı."));
      if (j.board) { data = j.board; offset = data.now - Date.now() / 1000; }
      return j;
    } catch (e) { toast(t(e.message)); return null; }
    finally { busy = false; }
  };
  const load = async (quiet) => {
    try {
      const r = await api("/api/queue?branch=" + encodeURIComponent(curBranch()));
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || t("Sayfa yüklenemedi."));
      data = j; offset = j.now - Date.now() / 1000;
      // Ayarlar/Ekranlar sekmesinde kaydedilmemiş değişiklik silinmesin: arka plan yenilemesi yalnız sayaçları günceller.
      if (!quiet || (tab === "hall" && !root.contains(document.activeElement))) render();
      else renderLive();
    } catch (e) {
      // Kayıtlı şube seçimi artık geçerli değilse (pasif/silinmiş) seçim bırakılır ve varsayılan şube açılır.
      if (!quiet && pickBranch) { pickBranch = ""; store.set("branch", ""); return load(false); }
      if (!quiet) { root.replaceChildren(el("p", "wq-error", t(e.message))); }
    }
  };
  const schedule = () => { clearTimeout(timer); timer = setTimeout(async () => { if (!root.isConnected) return; if (document.visibilityState === "visible" && !busy) await load(true); schedule(); }, 6000); };

  const lineName = k => data.settings.lines.find(l => l.k === k)?.name || k;
  const byOrder = (a, b) => b.priority - a.priority || a.createdAt - b.createdAt || a.num - b.num;
  const badge = (text, cls) => el("span", "wq-badge " + cls, text);
  const who = x => [x.pet, x.owner].filter(Boolean).join(" · ") || t("İsimsiz");

  // ---------------------------------------------------------------- iskelet
  function render() {
    if (!data) return;
    root.replaceChildren();
    const page = el("div", "wq-page");
    const hero = el("header", "wq-hero");
    const ht = el("div", "wq-hero-text");
    ht.append(el("h1", "", t("Sıramatik")), el("p", "", t("Bekleme salonu sırası: numara verin, odadan çağırın, TV ekranında sesli anonsla gösterin.")));
    const stats = el("div", "wq-stats"); stats.id = "wqStats";
    if ((data.branches || []).length > 1) {
      const lab = el("label", "wq-branch"); lab.append(el("span", "", t("Şube")));
      const sel = el("select");
      for (const b of data.branches) { const o = el("option", "", b.name || b.id); o.value = b.id; o.selected = b.id === data.branch; sel.append(o); }
      sel.onchange = () => { pickBranch = sel.value; store.set("branch", pickBranch); issuedCard = null; load(false); };
      lab.append(sel); ht.append(lab);
    }
    hero.append(ht, stats);
    const tabs = el("div", "wq-tabs"); tabs.setAttribute("role", "tablist");
    const list = [["hall", t("Salon")], ["checkin", t("Randevudan al")]];
    if (data.canManage) list.push(["settings", t("Ayarlar")], ["screens", t("Ekranlar")]);
    if (!list.some(([k]) => k === tab)) tab = "hall";
    for (const [k, label] of list) {
      const b = btn(label, "wq-tab" + (k === tab ? " is-on" : ""), () => { tab = k; store.set("tab", k); render(); });
      b.setAttribute("role", "tab"); b.setAttribute("aria-selected", String(k === tab)); tabs.append(b);
    }
    const body = el("div", "wq-body"); body.id = "wqBody";
    page.append(hero, tabs, body);
    root.append(page);
    renderStats();
    ({ hall, checkin, settings, screens })[tab](body);
  }
  // Odak bir alandayken (yazarken) tüm sayfa yeniden çizilmez: yalnız canlı listeler ve sayaçlar güncellenir.
  function renderLive() {
    renderStats();
    const live = root.querySelector("#wqLive");
    if (live && tab === "hall") { const n = el("div"); n.id = "wqLive"; n.className = live.className; live.replaceWith(n); hallLive(n); }
  }
  function renderStats() {
    const s = data.stats, box = root.querySelector("#wqStats"); if (!box) return;
    const items = [[t("Bekleyen"), s.waiting], [t("Odada"), s.active], [t("Tamamlanan"), s.done], [t("Ort. bekleme"), s.avgWait == null ? "—" : t("{m} dk", { m: s.avgWait })], [t("Ort. hizmet"), s.avgService == null ? "—" : t("{m} dk", { m: s.avgService })], [t("Gelmedi"), s.noshow]];
    box.replaceChildren(...items.map(([k, v]) => { const d = el("div", "wq-stat"); d.append(el("b", "", String(v)), el("span", "", k)); return d; }));
  }

  // ---------------------------------------------------------------- salon
  function hall(body) {
    const grid = el("div", "wq-hall");
    const left = el("div", "wq-col");
    if (data.canWrite) left.append(issueForm(), roomPanel());
    const live = el("div", "wq-col wq-live"); live.id = "wqLive";
    grid.append(left, live);
    body.append(grid);
    hallLive(live);
  }

  function issueForm() {
    const f = el("form", "wq-card wq-issue");
    f.append(el("h2", "", t("Numara ver")));
    let line = store.get("line", data.settings.lines[0].k);
    if (!data.settings.lines.some(l => l.k === line)) line = data.settings.lines[0].k;
    const chips = el("div", "wq-chips"); chips.setAttribute("role", "radiogroup"); chips.setAttribute("aria-label", t("Hizmet hattı"));
    const drawChips = () => chips.replaceChildren(...data.settings.lines.map(l => { const b = btn(l.k + " · " + l.name, "wq-chip" + (l.k === line ? " is-on" : ""), () => { line = l.k; store.set("line", line); drawChips(); }); b.setAttribute("role", "radio"); b.setAttribute("aria-checked", String(l.k === line)); return b; }));
    drawChips();
    const search = el("input"); search.type = "search"; search.placeholder = t("Hasta ara veya adını yazın"); search.autocomplete = "off"; search.maxLength = 60;
    search.setAttribute("aria-label", t("Hasta"));
    const sug = el("div", "wq-sug"); sug.hidden = true;
    const chosen = el("div", "wq-chosen"); chosen.hidden = true;
    const note = el("input"); note.maxLength = 160; note.placeholder = t("Not (ör. kusma, kontrol)"); note.setAttribute("aria-label", t("Not"));
    const urg = el("label", "wq-check"); const ub = el("input"); ub.type = "checkbox"; urg.append(ub, el("span", "", t("Acil (sıranın önüne alır)")));
    const showPicked = () => {
      chosen.hidden = !picked; chosen.replaceChildren();
      if (picked) chosen.append(el("span", "", picked.name + (picked.owner ? " · " + picked.owner : "")), btn("×", "wq-x", () => { picked = null; showPicked(); search.hidden = false; search.focus(); }));
      search.hidden = !!picked;
    };
    search.oninput = () => {
      const q = search.value.trim(); sug.replaceChildren();
      const list = q.length >= 2 ? searchPatients(q) : [];
      sug.hidden = !list.length;
      for (const p of list) sug.append(btn(p.label, "wq-sug-item", () => { picked = { id: p.id, name: p.name, owner: ownerOf(p.id) }; sug.hidden = true; search.value = ""; showPicked(); }));
    };
    const submit = btn(t("Numara ver"), "wq-primary"); submit.type = "submit";
    f.onsubmit = async e => {
      e.preventDefault();
      const pet = picked ? picked.name : search.value.trim();
      if (!pet) { toast(t("Hasta adını yazın veya kayıtlı hastayı seçin.")); search.focus(); return; }
      const j = await send("issue", { line, pet, patient: picked?.id || "", owner: picked?.owner || "", note: note.value.trim(), urgent: ub.checked });
      if (!j) return;
      picked = null; search.value = ""; note.value = ""; ub.checked = false;
      issuedCard = j.ticket; render();
    };
    const fields = el("div", "wq-fields");
    fields.append(search, chosen, sug, note, urg);
    f.append(chips, fields, submit);
    if (issuedCard) f.append(ticketSlip(issuedCard));
    showPicked();
    return f;
  }

  function ticketSlip(tk) {
    const box = el("div", "wq-slip");
    const url = location.origin + "/sira/takip/" + tk.track;
    const txt = el("div", "wq-slip-text");
    txt.append(el("span", "", t("Verilen numara")), el("b", "wq-slip-num", tk.label), el("small", "", t("Hasta sahibi QR kodu okutarak sırasını telefonundan izleyebilir.")));
    const qr = el("div", "wq-slip-qr");
    import("./qr.js?v=1").then(({ qrSvg }) => { qr.innerHTML = qrSvg(url, { size: 120, margin: 2, label: t("Sıra takibi") }); }).catch(() => {});
    const close = btn("×", "wq-x", () => { issuedCard = null; box.remove(); }); close.setAttribute("aria-label", t("Kapat"));
    const copy = btn(t("Bağlantıyı kopyala"), "wq-ghost", async () => { try { await navigator.clipboard.writeText(url); toast(t("Kopyalandı.")); } catch { toast(url); } });
    box.append(txt, qr, close, copy);
    return box;
  }

  function roomPanel() {
    const card = el("section", "wq-card wq-room");
    let room = store.get("room", data.settings.rooms[0]);
    if (!data.settings.rooms.includes(room)) room = data.settings.rooms[0];
    let lines = store.get("roomLines", data.settings.lines.map(l => l.k)).filter(k => data.settings.lines.some(l => l.k === k));
    if (!lines.length) lines = data.settings.lines.map(l => l.k);
    const head = el("div", "wq-room-head");
    head.append(el("h2", "", t("Odam")));
    const sel = el("select"); sel.setAttribute("aria-label", t("Oda veya masa"));
    for (const r of data.settings.rooms) { const o = el("option", "", r); o.value = r; o.selected = r === room; sel.append(o); }
    sel.onchange = () => { store.set("room", sel.value); render(); };
    head.append(sel);
    const lf = el("div", "wq-chips wq-small");
    for (const l of data.settings.lines) {
      const on = lines.includes(l.k);
      const b = btn(l.k + " · " + l.name, "wq-chip" + (on ? " is-on" : ""), () => { const next = on ? lines.filter(x => x !== l.k) : [...lines, l.k]; if (!next.length) return; store.set("roomLines", next); render(); });
      b.setAttribute("aria-pressed", String(on)); lf.append(b);
    }
    const mine = data.tickets.filter(x => x.room === room && (x.status === "called" || x.status === "serving")).sort((a, b) => (b.calledAt || 0) - (a.calledAt || 0))[0];
    const next = btn(mine ? t("Tamamla ve sıradakini çağır") : t("Sıradakini çağır"), "wq-primary wq-next", async () => {
      const j = await send("next", { room, lines });
      if (j) { toast(j.called ? t("{num} çağrıldı → {room}", { num: j.called.label, room }) : t("Bekleyen hasta yok.")); render(); }
    });
    card.append(head, el("p", "wq-muted", t("Çağıracağım hatlar")), lf, next);
    if (mine) {
      const cur = el("div", "wq-current wq-st-" + mine.status);
      const top = el("div", "wq-current-top");
      top.append(el("b", "wq-current-num", mine.label), el("span", "", who(mine)));
      cur.append(top, el("small", "wq-muted", (mine.status === "serving" ? t("Hizmette") : t("Çağrıldı")) + " · " + t("{m} dk", { m: mins(mine.servingAt || mine.calledAt) })));
      if (mine.note) cur.append(el("small", "wq-note", mine.note));
      const acts = el("div", "wq-acts");
      acts.append(btn(t("Tekrar çağır"), "wq-ghost", () => send("recall", { id: mine.id }).then(j => j && render())));
      if (mine.status === "called") acts.append(btn(t("Hizmete başla"), "wq-ghost", () => send("serve", { id: mine.id }).then(j => j && render())), btn(t("Gelmedi"), "wq-ghost wq-warn", () => send("noshow", { id: mine.id }).then(j => j && render())));
      acts.append(btn(t("Tamamla"), "wq-ghost wq-ok", () => send("done", { id: mine.id }).then(j => j && render())));
      acts.append(transferMenu(mine));
      cur.append(acts);
      card.append(cur);
    }
    return card;
  }

  function transferMenu(x) {
    const wrap = el("label", "wq-transfer");
    const s = el("select"); s.setAttribute("aria-label", t("Başka hatta aktar"));
    const o0 = el("option", "", t("Hatta aktar…")); o0.value = ""; s.append(o0);
    for (const l of data.settings.lines) if (l.k !== x.line) { const o = el("option", "", l.k + " · " + l.name); o.value = l.k; s.append(o); }
    s.onchange = async () => { if (!s.value) return; const j = await send("transfer", { id: x.id, line: s.value }); if (j) { toast(t("Yeni numara: {num}", { num: j.ticket.label })); render(); } else s.value = ""; };
    wrap.append(s);
    return wrap;
  }

  function hallLive(box) {
    const tk = data.tickets;
    const active = tk.filter(x => x.status === "called" || x.status === "serving").sort((a, b) => (b.calledAt || 0) - (a.calledAt || 0));
    const sec = el("section", "wq-card");
    sec.append(el("h2", "", t("Odalarda") + " (" + active.length + ")"));
    if (!active.length) sec.append(el("p", "wq-muted", t("Şu an çağrılmış hasta yok.")));
    const ul = el("ul", "wq-rows");
    for (const x of active) {
      const li = el("li", "wq-row wq-st-" + x.status);
      li.append(el("b", "wq-label", x.label), el("span", "wq-who", who(x)), el("span", "wq-room-tag", x.room), el("span", "wq-time", t("{m} dk", { m: mins(x.servingAt || x.calledAt) })));
      if (data.canWrite) { const m = el("div", "wq-acts wq-tight"); m.append(btn(t("Tekrar çağır"), "wq-mini", () => send("recall", { id: x.id }).then(j => j && render())), btn(t("Tamamla"), "wq-mini wq-ok", () => send("done", { id: x.id }).then(j => j && render()))); li.append(m); }
      ul.append(li);
    }
    sec.append(ul);
    box.append(sec);
    const cols = el("div", "wq-lines");
    for (const l of data.settings.lines) {
      const w = tk.filter(x => x.status === "waiting" && x.line === l.k).sort(byOrder);
      const c = el("section", "wq-card wq-line");
      const h = el("h2"); h.append(el("span", "wq-k", l.k), el("span", "", l.name), el("small", "wq-muted", w.length + " " + t("bekliyor") + " · ~" + t("{m} dk", { m: (data.stats.lines[l.k]?.avgService || l.minutes) }) + "/" + t("hasta")));
      c.append(h);
      if (!w.length) c.append(el("p", "wq-muted", t("Bekleyen yok")));
      const ul2 = el("ul", "wq-rows");
      w.forEach((x, i) => {
        const li = el("li", "wq-row");
        li.append(el("b", "wq-label", x.label), el("span", "wq-who", who(x)));
        const tags = el("span", "wq-tags");
        if (x.priority === 2) tags.append(badge(t("Acil"), "is-bad"));
        else if (x.appointment) tags.append(badge(t("Randevulu"), "is-info"));
        if (x.source === "kiosk") tags.append(badge(t("Kiosk"), ""));
        if (x.source === "transfer") tags.append(badge(t("Aktarıldı"), ""));
        li.append(tags, el("span", "wq-time" + (mins(x.createdAt) >= 30 ? " is-late" : ""), t("{m} dk", { m: mins(x.createdAt) })));
        if (x.note) li.append(el("small", "wq-note", x.note));
        if (data.canWrite) {
          const m = el("div", "wq-acts wq-tight");
          const room = store.get("room", data.settings.rooms[0]);
          m.append(btn(t("Çağır"), "wq-mini wq-ok", () => send("call", { id: x.id, room: data.settings.rooms.includes(room) ? room : data.settings.rooms[0] }).then(j => j && render())));
          if (x.priority < 2) m.append(btn(t("Acil"), "wq-mini wq-warn", () => send("urgent", { id: x.id }).then(j => j && render())));
          m.append(confirmBtn(t("İptal"), () => send("cancel", { id: x.id }).then(j => j && render())));
          li.append(m);
        }
        li.title = i === 0 ? t("Sıradaki") : "";
        ul2.append(li);
      });
      c.append(ul2);
      cols.append(c);
    }
    box.append(cols);
    const closed = tk.filter(x => ["done", "noshow", "cancel"].includes(x.status)).sort((a, b) => (b.doneAt || 0) - (a.doneAt || 0));
    if (closed.length) {
      const d = el("details", "wq-card wq-closed");
      d.append(el("summary", "", t("Bugün tamamlananlar") + " (" + closed.length + ")"));
      const ul3 = el("ul", "wq-rows");
      for (const x of closed.slice(0, 200)) {
        const li = el("li", "wq-row wq-st-" + x.status);
        const st = { done: t("Tamamlandı"), noshow: t("Gelmedi"), cancel: t("İptal") }[x.status];
        li.append(el("b", "wq-label", x.label), el("span", "wq-who", who(x)), el("span", "wq-room-tag", x.room || "—"), badge(st, x.status === "done" ? "is-ok" : "is-warn"));
        if (data.canWrite && x.status !== "done") { const m = el("div", "wq-acts wq-tight"); m.append(btn(t("Sıraya geri al"), "wq-mini", () => send("requeue", { id: x.id }).then(j => j && render()))); li.append(m); }
        if (data.canWrite && x.status === "done") { const m = el("div", "wq-acts wq-tight"); m.append(transferMenu(x)); li.append(m); }
        ul3.append(li);
      }
      d.append(ul3);
      box.append(d);
    }
  }

  function confirmBtn(text, on) {
    let armed = 0;
    const b = btn(text, "wq-mini wq-bad", () => {
      if (armed) { clearTimeout(armed); armed = 0; on(); return; }
      b.textContent = t("Emin misiniz?"); b.classList.add("is-armed");
      armed = setTimeout(() => { armed = 0; b.textContent = text; b.classList.remove("is-armed"); }, 3000);
    });
    return b;
  }

  // ---------------------------------------------------------------- randevudan sıraya al
  function checkin(body) {
    const card = el("section", "wq-card");
    card.append(el("h2", "", t("Bugünkü randevular")), el("p", "wq-muted", t("Hasta geldiğinde \"Geldi\" deyin; randevulu hastalar sırada önceliklidir ve aynı randevu iki kez sıraya alınamaz.")));
    const list = appointments();
    const queued = new Map(data.tickets.filter(x => x.appointment).map(x => [x.appointment, x]));
    if (!list.length) card.append(el("p", "wq-muted", t("Bugün için randevu yok.")));
    const ul = el("ul", "wq-rows");
    for (const a of list) {
      const li = el("li", "wq-row");
      li.append(el("b", "wq-label", a.time || "—"), el("span", "wq-who", [a.patient, a.owner].filter(Boolean).join(" · ") || t("İsimsiz")), el("span", "wq-room-tag", [a.service, a.clinician].filter(Boolean).join(" · ")));
      const q = queued.get(a.id);
      if (q) li.append(badge(q.label + " · " + ({ waiting: t("Bekliyor"), called: t("Çağrıldı"), serving: t("Hizmette"), done: t("Tamamlandı"), noshow: t("Gelmedi"), cancel: t("İptal") }[q.status] || ""), "is-info"));
      else if (data.canWrite) {
        const m = el("div", "wq-acts wq-tight");
        const s = el("select"); s.setAttribute("aria-label", t("Hizmet hattı"));
        for (const l of data.settings.lines) { const o = el("option", "", l.k + " · " + l.name); o.value = l.k; s.append(o); }
        m.append(s, btn(t("Geldi — sıraya al"), "wq-mini wq-ok", async () => {
          const j = await send("issue", { line: s.value, pet: a.patient || "", patient: a.patientId || "", owner: a.owner || "", appointment: a.id, note: a.service || "" });
          if (j) { toast(t("Verilen numara") + ": " + j.ticket.label); issuedCard = j.ticket; tab = "hall"; store.set("tab", tab); render(); }
        }));
        li.append(m);
      }
      ul.append(li);
    }
    card.append(ul);
    body.append(card);
  }

  // ---------------------------------------------------------------- ayarlar
  function settings(body) {
    const s = structuredClone(data.settings);
    const card = el("form", "wq-card wq-settings");
    card.append(el("h2", "", t("Hizmet hatları")), el("p", "wq-muted", t("Her hat kendi numara serisini kullanır (A001, B001…). Süre, tahmini bekleme hesabında başlangıç değeridir; gün içinde gerçek sürelerle güncellenir.")));
    const lines = el("div", "wq-edit-lines");
    const drawLines = () => {
      lines.replaceChildren();
      s.lines.forEach((l, i) => {
        const row = el("div", "wq-edit-line");
        const k = el("span", "wq-k", "ABCDEF"[i]);
        const n = el("input"); n.value = l.name; n.maxLength = 40; n.setAttribute("aria-label", t("Hat adı")); n.oninput = () => { l.name = n.value; };
        const m = el("input"); m.type = "number"; m.min = "1"; m.max = "120"; m.value = l.minutes; m.setAttribute("aria-label", t("Ortalama dakika")); m.oninput = () => { l.minutes = +m.value || 10; };
        const u = el("span", "wq-muted", t("dk"));
        row.append(k, n, m, u);
        if (s.lines.length > 1) row.append(btn("×", "wq-x", () => { s.lines.splice(i, 1); drawLines(); }));
        lines.append(row);
      });
      if (s.lines.length < 6) lines.append(btn(t("Hat ekle"), "wq-ghost", () => { s.lines.push({ name: "", minutes: 10 }); drawLines(); }));
    };
    drawLines();
    card.append(lines, el("h2", "", t("Odalar ve masalar")));
    const rooms = el("div", "wq-chips");
    const drawRooms = () => {
      rooms.replaceChildren(...s.rooms.map((r, i) => { const c = el("span", "wq-chip is-on"); c.append(el("span", "", r)); if (s.rooms.length > 1) c.append(btn("×", "wq-x", () => { s.rooms.splice(i, 1); drawRooms(); })); return c; }));
      if (s.rooms.length < 16) {
        const add = el("input"); add.placeholder = t("Oda ekle ve Enter'a basın"); add.maxLength = 40; add.className = "wq-add";
        add.onkeydown = e => { if (e.key === "Enter") { e.preventDefault(); const v = add.value.trim(); if (v && !s.rooms.includes(v)) { s.rooms.push(v); drawRooms(); rooms.querySelector(".wq-add")?.focus(); } } };
        rooms.append(add);
      }
    };
    drawRooms();
    card.append(rooms, el("h2", "", t("TV ekranı ve kiosk")));
    const toggles = [["showPet", t("Ekranda hasta adını göster")], ["showOwner", t("Ekranda sahip adını göster (ad + soyadın baş harfi)")], ["voice", t("Sesli anons")], ["chime", t("Çağrı sesi (zil)")], ["kiosk", t("Kiosktan numara alınabilsin")]];
    const tg = el("div", "wq-toggles");
    for (const [k, label] of toggles) { const lb = el("label", "wq-check"); const c = el("input"); c.type = "checkbox"; c.checked = !!s[k]; c.onchange = () => { s[k] = c.checked; }; lb.append(c, el("span", "", label)); tg.append(lb); }
    const langL = el("label", "wq-field"); langL.append(el("span", "", t("Ekran ve anons dili")));
    const lang = el("select"); for (const [k, n] of LANGS) { const o = el("option", "", n); o.value = k; o.selected = s.lang === k; lang.append(o); } lang.onchange = () => { s.lang = lang.value; };
    langL.append(lang);
    const tickL = el("label", "wq-field"); tickL.append(el("span", "", t("Kayan yazı (isteğe bağlı)")));
    const tick = el("input"); tick.maxLength = 160; tick.value = s.ticker; tick.placeholder = t("ör. Kuduz aşısı kampanyası bu ay %15 indirimli"); tick.oninput = () => { s.ticker = tick.value; };
    tickL.append(tick);
    tg.append(langL, tickL);
    card.append(tg, el("p", "wq-muted", t("Kişisel verilerin korunması için TV ekranında varsayılan olarak yalnız numara ve hasta adı görünür; sahip adı tam yazılmaz.")));
    const save = btn(t("Ayarları kaydet"), "wq-primary"); save.type = "submit";
    card.onsubmit = async e => { e.preventDefault(); const j = await send("settings", { settings: s }); if (j) { toast(t("Kaydedildi.")); render(); } };
    card.append(save);
    body.append(card);
  }

  // ---------------------------------------------------------------- ekranlar
  function screens(body) {
    const card = el("section", "wq-card");
    card.append(el("h2", "", t("Ekran bağlantıları")), el("p", "wq-muted", t("Bekleme salonundaki TV'de veya girişteki tablette bağlantıyı bir kez açın; ekran oturum açmadan çalışır. Bağlantı yalnız oluşturulurken gösterilir, kaybolursa kaldırıp yenisini oluşturun.")));
    const ul = el("ul", "wq-rows");
    for (const s of data.screens || []) {
      const li = el("li", "wq-row");
      li.append(el("span", "wq-dot" + (s.online ? " is-on" : ""), ""), el("b", "wq-who", s.name), badge(s.kind === "tv" ? t("TV ekranı") : t("Kiosk"), "is-info"),
        el("span", "wq-muted", s.online ? t("Çevrimiçi") : (s.lastSeen ? t("Son görülme: {d}", { d: new Date(s.lastSeen * 1000).toLocaleString() }) : t("Henüz açılmadı"))));
      const m = el("div", "wq-acts wq-tight"); m.append(confirmBtn(t("Kaldır"), () => send("screen-revoke", { id: s.id }).then(j => j && render()))); li.append(m);
      ul.append(li);
    }
    if (!(data.screens || []).length) card.append(el("p", "wq-muted", t("Henüz ekran bağlantısı yok.")));
    card.append(ul);
    const f = el("form", "wq-new-screen");
    const kind = el("select"); [["tv", t("TV ekranı (bekleme salonu)")], ["kiosk", t("Kiosk (hasta sahibi numara alır)")]].forEach(([k, n]) => { const o = el("option", "", n); o.value = k; kind.append(o); });
    kind.setAttribute("aria-label", t("Ekran türü"));
    const name = el("input"); name.maxLength = 60; name.placeholder = t("Ekran adı (ör. Salon TV)"); name.setAttribute("aria-label", t("Ekran adı"));
    const go = btn(t("Bağlantı oluştur"), "wq-primary"); go.type = "submit";
    f.append(kind, name, go);
    f.onsubmit = async e => {
      e.preventDefault();
      const j = await send("screen", { kind: kind.value, name: name.value.trim() });
      if (!j) return;
      render();
      const url = location.origin + j.screen.path;
      const box = el("div", "wq-secret");
      const txt = el("div");
      txt.append(el("b", "", j.screen.name), el("p", "wq-muted", t("Bu bağlantı yalnız şimdi gösterilir. Ekranda açın veya QR kodu ekran cihazıyla okutun.")));
      const code = el("code", "wq-url", url);
      const acts = el("div", "wq-acts");
      acts.append(btn(t("Bağlantıyı kopyala"), "wq-ghost", async () => { try { await navigator.clipboard.writeText(url); toast(t("Kopyalandı.")); } catch { toast(url); } }));
      const open = el("a", "wq-btn wq-ghost", t("Bu cihazda aç")); open.href = url; open.target = "_blank"; open.rel = "noopener noreferrer"; acts.append(open);
      txt.append(code, acts);
      const qr = el("div", "wq-slip-qr");
      import("./qr.js?v=1").then(({ qrSvg }) => { qr.innerHTML = qrSvg(url, { size: 160, margin: 2, label: j.screen.name }); }).catch(() => {});
      box.append(txt, qr);
      root.querySelector("#wqBody .wq-card")?.prepend(box);
    };
    card.append(el("h2", "", t("Yeni ekran")), f);
    body.append(card);
  }

  root.textContent = t("Yükleniyor…");
  load(false).then(schedule);
}
