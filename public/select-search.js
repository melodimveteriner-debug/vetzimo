// Uzun açılır listeler (8+ seçenek): üst aramadaki gibi yazarak aranır. Gerçek <select> sayfada kalır (form, doğrulama ve
// mevcut kod aynı çalışır); üstüne bir arama kutusu + süzülen liste gelir. Seçim yapılınca select'in değeri değişir ve
// "input" + "change" olayları tetiklenir. Seçenekler kod tarafından yenilenirse liste her açılışta güncel okunur.
// Büyük listelerde (ör. 30.000 hasta) yalnız ilk 200 eşleşme çizilir; yazarak daraltılır.
(() => {
  if (window.__vzSelectSearch) return;
  window.__vzSelectSearch = true;
  const MIN = 8, LIMIT = 200, BIG = 1000;
  // Çok büyük listeler (ör. 30.000 hasta): seçenekler bellekte tutulur, <select> içinde yalnız boş + seçili kalır.
  // Böylece form açılışında on binlerce <option> çizilmez (büyük klinikte 15+ sn donma). Kod select.value=… ile
  // listede olmayan bir kaydı seçerse seçenek kendiliğinden eklenir; dışarıdan liste yeniden yazılırsa tekrar okunur.
  const VAL = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value");
  const mine = new WeakSet();
  const keep = (sel, it) => { const o = new Option(it.text, it.value); o.disabled = !!it.disabled; o.setAttribute("data-ui-preserve", ""); mine.add(o); return o; };
  const setVirtual = (sel, all) => {
    sel._vzAll = all; sel._vzIdx = null;
    if (!Object.hasOwn(sel, "value")) Object.defineProperty(sel, "value", {configurable: true, enumerable: true,
      get() { return VAL.get.call(this); },
      set(v) {
        v = String(v ?? "");
        if (this._vzAll && v !== "" && ![...this.options].some(o => o.value === v)) { const it = (this._vzIdx ||= new Map(this._vzAll.map(x => [x.value, x]))).get(v); if (it) this.add(keep(this, it)); }
        VAL.set.call(this, v);
      }});
  };
  const virtualize = sel => {
    const all = [], kept = [], cur = sel.value;
    for (const o of sel.options) {
      all.push({value: o.value, text: o.text, disabled: o.disabled});
      if (o.value === "" ? !kept.some(k => k.value === "") : o.value === cur) { mine.add(o); kept.push(o); }
    }
    sel.replaceChildren(...kept); VAL.set.call(sel, cur); setVirtual(sel, all);
  };
  // Uygulama büyük listeyi hiç çizmeden verebilir: <select data-vz-big="…"> + window.__vzBig[…] = [{value,text}].
  const adopt = sel => {
    const t = sel.dataset?.vzBig, src = t && window.__vzBig?.[t]; if (!src) return false;
    delete window.__vzBig[t]; for (const o of sel.options) mine.add(o); setVirtual(sel, src); return true;
  };
  // Dışarıdan yeniden yazılan seçenekler: büyükse yeniden sanallaştır, küçükse sanal listeyi bırak.
  const resync = sel => {
    if (adopt(sel)) return;
    if (![...sel.options].some(o => !mine.has(o))) return;
    if (sel.options.length > BIG) virtualize(sel); else { sel._vzAll = null; sel._vzIdx = null; }
  };
  const norm = s => String(s || "").toLocaleLowerCase("tr-TR").normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/ı/g, "i").trim();
  const css = `
.vz-ss{position:relative;display:block;min-width:0}
.vz-ss-native{position:absolute!important;inset:auto auto 0 0!important;width:1px!important;height:1px!important;opacity:0!important;pointer-events:none!important;overflow:hidden!important}
.vz-ss-input{width:100%;box-sizing:border-box;padding-right:34px!important;background-image:linear-gradient(45deg,transparent 50%,currentColor 50%),linear-gradient(135deg,currentColor 50%,transparent 50%)!important;background-position:calc(100% - 17px) 52%,calc(100% - 12px) 52%!important;background-size:5px 5px,5px 5px!important;background-repeat:no-repeat!important;text-overflow:ellipsis}
.vz-ss-input:disabled{opacity:.6}
.vz-ss-list{position:absolute;z-index:2147483000;left:0;right:0;top:calc(100% + 4px);max-height:min(320px,50vh);overflow:auto;margin:0;padding:4px;list-style:none;background:var(--paper,#fff);color:var(--ink,#1f1a3d);border:1px solid var(--line,#ddd6f3);border-radius:12px;box-shadow:0 14px 34px rgba(30,20,80,.18)}
.vz-ss-list[hidden]{display:none}
.vz-ss-list li{padding:9px 11px;border-radius:9px;cursor:pointer;line-height:1.3;overflow-wrap:anywhere}
.vz-ss-list li[aria-selected=true],.vz-ss-list li:hover{background:color-mix(in srgb,var(--accent,#6d5df5) 14%,transparent)}
.vz-ss-list li.is-current{font-weight:800}
.vz-ss-list li.is-disabled{opacity:.45;cursor:default}
.vz-ss-list .vz-ss-more{cursor:default;font-size:.82em;opacity:.7}
@media (prefers-color-scheme:dark){.vz-ss-list{background:var(--paper,#1d1a33);color:var(--ink,#ece9ff)}}`;
  const addCss = () => { if (!document.getElementById("vz-ss-css")) document.head.append(Object.assign(document.createElement("style"), {id: "vz-ss-css", textContent: css})); };
  let seq = 0;

  function enhance(sel) {
    if (sel.dataset.vzSs || sel.multiple || sel.size > 1 || sel.dataset.noSearch !== undefined || sel.closest("[data-no-search],header,.topbar,[role=banner],.vetzimo-language") || /lang|locale|theme|branch/i.test(sel.id + " " + sel.className)) return;
    if (sel.options.length < MIN && !sel.dataset.vzBig) return;
    sel.dataset.vzSs = "1";
    if (!adopt(sel) && sel.options.length > BIG) virtualize(sel);
    addCss();
    const id = "vz-ss-" + (++seq);
    const wrap = document.createElement("span"); wrap.className = "vz-ss";
    const input = document.createElement("input");
    input.type = "text"; input.className = "vz-ss-input " + (sel.className || "");
    input.setAttribute("role", "combobox"); input.setAttribute("aria-autocomplete", "list"); input.setAttribute("aria-expanded", "false");
    input.setAttribute("aria-controls", id); input.autocomplete = "off"; input.spellcheck = false;
    const label = (sel.id ? document.querySelector(`label[for="${CSS.escape(sel.id)}"]`) : null) || sel.closest("label");
    // Etiket metni: içindeki <select>/seçenekler hariç (büyük klinikte binlerce seçenek etikete karışıp sayfayı kilitliyordu).
    const labelText = () => { if (!label) return ""; const c = label.cloneNode(true); c.querySelectorAll("select,option,optgroup,.vz-ss,ul,datalist").forEach(x => x.remove()); return c.textContent.replace(/\s+/g, " ").trim().slice(0, 120); };
    input.setAttribute("aria-label", sel.getAttribute("aria-label") || labelText());
    input.placeholder = "Yazarak arayın…"; input.setAttribute("data-ui-attributes", "placeholder");
    const list = document.createElement("ul"); list.id = id; list.className = "vz-ss-list"; list.setAttribute("role", "listbox"); list.hidden = true;
    sel.parentNode.insertBefore(wrap, sel);
    wrap.append(sel, input, list);
    sel.classList.add("vz-ss-native"); sel.tabIndex = -1;
    let items = [], active = -1, typed = false;

    const current = () => sel.options[sel.selectedIndex];
    const show = () => { const o = current(); input.value = o && o.value !== "" ? o.text.trim() : ""; input.disabled = sel.disabled; if (!input.value && o && o.text.trim()) input.placeholder = o.text.trim(); };
    const close = () => { list.hidden = true; input.setAttribute("aria-expanded", "false"); active = -1; if (!wrap.contains(document.activeElement) || !typed) show(); };
    const pick = i => {
      const o = items[i]; if (!o || o.disabled) return;
      if (sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event("input", {bubbles: true})); sel.dispatchEvent(new Event("change", {bubbles: true})); }
      typed = false; close(); show();
    };
    const mark = i => { const lis = list.querySelectorAll("li[data-i]"); lis.forEach(li => li.setAttribute("aria-selected", String(+li.dataset.i === i))); active = i; const li = list.querySelector(`li[data-i="${i}"]`); li?.scrollIntoView({block: "nearest"}); if (li) input.setAttribute("aria-activedescendant", li.id); };
    const render = q => {
      const n = norm(q), cur = sel.value, all = sel._vzAll || [...sel.options].map(o => ({value: o.value, text: o.text, disabled: o.disabled}));
      items = n ? all.filter(o => (o.n ??= norm(o.text)).includes(n) || norm(o.value) === n) : all;
      const shown = items.slice(0, LIMIT), frag = document.createDocumentFragment();
      shown.forEach((o, i) => {
        const li = document.createElement("li"); li.id = id + "-" + i; li.dataset.i = i; li.setAttribute("role", "option");
        li.textContent = o.text.trim() || "—"; if (o.value === cur && cur !== "") li.classList.add("is-current"); if (o.disabled) li.classList.add("is-disabled");
        frag.append(li);
      });
      if (!shown.length) { const li = document.createElement("li"); li.className = "vz-ss-more"; li.textContent = "Sonuç yok"; frag.append(li); }
      if (items.length > LIMIT) { const li = document.createElement("li"); li.className = "vz-ss-more"; li.append(`+${items.length - LIMIT} `, Object.assign(document.createElement("span"), {textContent: "sonuç daha · yazarak daraltın"})); frag.append(li); }
      list.replaceChildren(frag); list.hidden = false; input.setAttribute("aria-expanded", "true");
      mark(n ? 0 : Math.max(0, items.findIndex(o => o.value === cur)));
    };
    input.addEventListener("focus", () => { if (input.disabled) return; typed = false; input.select(); render(""); });
    input.addEventListener("click", () => { if (list.hidden && !input.disabled) render(""); });
    input.addEventListener("input", () => { typed = true; render(input.value); });
    input.addEventListener("keydown", e => {
      if (e.key === "ArrowDown" || e.key === "ArrowUp") { e.preventDefault(); if (list.hidden) render(""); const max = Math.min(items.length, LIMIT) - 1; mark(Math.max(0, Math.min(max, active + (e.key === "ArrowDown" ? 1 : -1)))); }
      else if (e.key === "Enter") { if (!list.hidden) { e.preventDefault(); pick(active); } }
      else if (e.key === "Escape") { typed = false; close(); }
      else if (e.key === "Tab") { if (!list.hidden && typed && items.length === 1) pick(0); else { typed = false; close(); } }
    });
    list.addEventListener("pointerdown", e => e.preventDefault());
    list.addEventListener("click", e => { const li = e.target.closest("li[data-i]"); if (li) pick(+li.dataset.i); });
    input.addEventListener("blur", () => setTimeout(() => { if (!wrap.contains(document.activeElement)) { typed = false; close(); } }, 120));
    sel.addEventListener("change", show);
    sel.addEventListener("vz-sync", show);
    sel.addEventListener("focus", () => input.focus());
    sel.addEventListener("invalid", () => { input.setCustomValidity?.(""); setTimeout(() => input.focus(), 0); });
    label && label.addEventListener("click", e => { e.preventDefault(); input.focus(); });
    new MutationObserver(() => { resync(sel); show(); }).observe(sel, {childList: true, subtree: true, attributes: true, attributeFilter: ["disabled"]});
    sel.form?.addEventListener("reset", () => setTimeout(show));
    show();
  }

  const scan = root => { if (root.nodeType !== 1) return; if (root.tagName === "SELECT") enhance(root); else root.querySelectorAll?.("select").forEach(enhance); };
  let pending = new Set(), raf = 0;
  const flush = () => { raf = 0; for (const n of pending) if (n.isConnected) scan(n); pending.clear(); };
  const start = () => {
    scan(document.body);
    new MutationObserver(ms => {
      for (const m of ms) {
        for (const n of m.addedNodes) if (n.nodeType === 1) {
          pending.add(n);
          // Sanal listeyi hemen bağla: aynı kare içinde select.value=… ile seçim yapan kod da çalışsın.
          if (n.tagName === "SELECT") adopt(n); else n.querySelectorAll?.("select[data-vz-big]").forEach(adopt);
        }
        // Seçenekleri sonradan doldurulan kısa liste 8'i geçince de aranabilir olsun.
        if (m.target.tagName === "SELECT" && !m.target.dataset.vzSs) pending.add(m.target);
      }
      if (pending.size && !raf) raf = requestAnimationFrame(flush);
    }).observe(document.body, {childList: true, subtree: true});
  };
  document.readyState === "loading" ? document.addEventListener("DOMContentLoaded", start) : start();
})();
