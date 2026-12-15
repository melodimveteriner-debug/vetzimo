// Hasta dosyası › Klinik kayıtlar: profesyonel sağlık zaman çizelgesi.
// Özet sayaçlar + tür süzgeci + arama, "Yaklaşan" şeridi, aylara göre gruplanmış geçmiş; satırın tamamı kaydı açar.
const TYPES = {
  exams: {label: "Muayene", hue: "#6d5df5", icon: '<path d="M6 3v6a6 6 0 0 0 12 0V3M6 3H4m2 0h2m10 0h-2m2 0h2M12 15v2a4 4 0 0 0 8 0v-1"/><circle cx="20" cy="14" r="2"/>'},
  labs: {label: "Tetkik", hue: "#0e9f8e", icon: '<path d="M9 3h6M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2h12.4a1.5 1.5 0 0 0 1.3-2L14 9V3"/><path d="M7.5 14h9"/>'},
  treatments: {label: "Tedavi", hue: "#e0742c", icon: '<rect x="3" y="9" width="18" height="6" rx="3" transform="rotate(-45 12 12)"/><path d="m9.5 9.5 5 5"/>'},
  followups: {label: "Aşı ve takip", hue: "#2f7de1", icon: '<path d="m18 2 4 4M17 7l3-3M19 9 8.5 19.5 4.5 15.5 15 5M10 11l3 3M3 21l2.5-2.5"/>'},
  prescriptions: {label: "Reçete", hue: "#c2417f", icon: '<path d="M6 3h8l4 4v14H6z"/><path d="M9 12h6M9 16h4"/>'},
  stays: {label: "Yatış ve konaklama", hue: "#8a5a2b", icon: '<path d="M3 18V7M3 14h18v4M21 14v-2a3 3 0 0 0-3-3h-7v5"/><circle cx="7" cy="11" r="2"/>'},
  surgeries: {label: "Ameliyat", hue: "#d33f49", icon: '<path d="m14 4 6 6-9.5 9.5a2.1 2.1 0 0 1-3-3z"/><path d="m4 20 3.5-3.5"/>'},
  appointments: {label: "Randevu", hue: "#4b8a3c", icon: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>'},
  weights: {label: "Kilo kaydı", hue: "#7a7f8c", icon: '<path d="M5 20h14l-2-12H7z"/><circle cx="12" cy="5" r="2"/>'},
};
const DONE = new Set(["Tamamlandı", "Yapıldı", "Taburcu", "Exitus (Ex)", "Görüşüldü"]);
const CANCEL = new Set(["İptal", "İptal Edildi", "Reddedildi", "Gelmedi"]);
const lang = () => document.documentElement.lang || "tr";
const make = (tag, text = "", className = "") => {
  const el = document.createElement(tag);
  if (text) el.textContent = text;
  if (className) el.className = className;
  return el;
};
const svg = path => `<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${path}</svg>`;
const todayIso = () => {
  const d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
  return d.toISOString().slice(0, 10);
};
const fold = value => String(value || "").toLocaleLowerCase("tr").normalize("NFKD").replace(/[̀-ͯ]/g, "");

function statusTone(event, today) {
  if (CANCEL.has(event.status)) return "cancel";
  if (DONE.has(event.status)) return "done";
  if (event.date && event.date < today && (event.type === "followups" || event.type === "appointments")) return "late";
  if (event.date && event.date >= today) return "planned";
  return event.status ? "neutral" : "";
}

export function mountPatientRecords(root, events, {openRecord, openExam, removeRecord, comparison} = {}) {
  const today = todayIso();
  const monthFmt = new Intl.DateTimeFormat(lang(), {month: "long", year: "numeric", timeZone: "UTC"});
  const dayFmt = new Intl.DateTimeFormat(lang(), {day: "2-digit", timeZone: "UTC"});
  const monFmt = new Intl.DateTimeFormat(lang(), {month: "short", timeZone: "UTC"});
  const fullFmt = new Intl.DateTimeFormat(lang(), {dateStyle: "medium", timeZone: "UTC"});
  const asDate = iso => new Date(iso + "T00:00:00Z");
  let type = "", query = "", page = 1, size = 15;
  try { const v = localStorage.getItem("vz-pr-size"); if (v) size = v === "all" ? Infinity : Math.max(15, +v || 15); } catch {}

  root.className = "pr-records";
  root.replaceChildren();

  // Son iki muayene karşılaştırması: kısa ölçüm şeridi
  if (comparison && comparison.values.length) {
    const box = make("section", "", "pr-compare");
    box.append(make("strong", "Son iki tamamlanan muayene"), make("span", fullFmt.format(asDate(comparison.previous)) + " → " + fullFmt.format(asDate(comparison.latest)), "pr-compare-dates"));
    const list = make("div", "", "pr-compare-values");
    for (const v of comparison.values) {
      const trend = v.current > v.before ? "up" : v.current < v.before ? "down" : "same";
      const cell = make("div", "", "pr-compare-cell " + trend);
      cell.append(make("small", v.label), make("b", v.current + " " + v.unit), make("span", (trend === "up" ? "▲ " : trend === "down" ? "▼ " : "= ") + v.before + " " + v.unit));
      list.append(cell);
    }
    box.append(list);
    root.append(box);
  }

  // Araç çubuğu: tür süzgeci (sayaçlı) + arama
  const counts = {};
  for (const e of events) counts[e.type] = (counts[e.type] || 0) + 1;
  const bar = make("div", "", "pr-toolbar");
  const chips = make("div", "", "pr-chips");
  chips.setAttribute("role", "group");
  chips.setAttribute("aria-label", "Kayıt türü");
  const chip = (key, label, count) => {
    const b = make("button", "", "pr-chip");
    b.type = "button";
    b.dataset.type = key;
    if (key) b.style.setProperty("--hue", TYPES[key].hue);
    b.append(make("span", label), make("b", String(count)));
    b.setAttribute("aria-pressed", String(type === key));
    b.addEventListener("click", () => { type = key; page = 1; render(); });
    return b;
  };
  const search = make("input", "", "pr-search");
  search.type = "search";
  search.placeholder = "Kayıtlarda ara";
  search.setAttribute("aria-label", "Kayıtlarda ara");
  let timer;
  search.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => { query = fold(search.value.trim()); page = 1; render(); }, 180); });
  bar.append(chips, search);
  const status = make("p", "", "pr-status");
  status.setAttribute("role", "status");
  const upcoming = make("section", "", "pr-upcoming");
  const list = make("div", "", "pr-timeline");
  // Sayfalama: sayfa başına 15 / 50 / 100 / Tümü + sayfa numaraları (seçim bu tarayıcıda hatırlanır).
  const pager = make("nav", "", "pr-pager");
  pager.setAttribute("aria-label", "Sayfalama");
  root.append(bar, status, upcoming, list, pager);
  function drawPager(total) {
    pager.replaceChildren();
    if (total <= 15) { pager.hidden = true; return; }
    pager.hidden = false;
    const pages = size === Infinity ? 1 : Math.ceil(total / size);
    if (page > pages) page = pages;
    const sizes = make("div", "", "pr-sizes");
    sizes.append(make("span", "Sayfa başına", "pr-meta"));
    for (const [v, label] of [[15, "15"], [50, "50"], [100, "100"], [Infinity, "Tümü"]]) {
      const b = make("button", label, "pr-size"); b.type = "button"; b.setAttribute("aria-pressed", String(size === v));
      b.addEventListener("click", () => { size = v; page = 1; try { localStorage.setItem("vz-pr-size", v === Infinity ? "all" : String(v)); } catch {} render(); list.scrollIntoView({block: "start", behavior: "smooth"}); });
      sizes.append(b);
    }
    const nums = make("div", "", "pr-pages");
    const go = (n, label = String(n), cur = false) => { const b = make("button", label, "pr-page" + (cur ? " is-current" : "")); b.type = "button"; if (cur) b.setAttribute("aria-current", "page"); b.disabled = n < 1 || n > pages; b.addEventListener("click", () => { page = n; render(); list.scrollIntoView({block: "start", behavior: "smooth"}); }); return b; };
    if (pages > 1) {
      nums.append(go(page - 1, "‹"));
      const want = new Set([1, pages, page - 1, page, page + 1].filter(n => n >= 1 && n <= pages));
      let prev = 0;
      for (const n of [...want].sort((a, b) => a - b)) { if (n - prev > 1) nums.append(make("span", "…", "pr-gap")); nums.append(go(n, String(n), n === page)); prev = n; }
      nums.append(go(page + 1, "›"));
    }
    const from = size === Infinity ? 1 : (page - 1) * size + 1, to = size === Infinity ? total : Math.min(total, page * size);
    pager.append(sizes, nums, make("span", from + "–" + to + " / " + total, "pr-meta"));
  }

  function row(event, compact = false, up = false) {
    const meta = TYPES[event.type] || {label: event.label, hue: "#7a7f8c", icon: ""};
    const tone = statusTone(event, today);
    const item = make("article", "", "pr-item" + (compact ? " compact" : "") + (up ? " is-up" : ""));
    item.style.setProperty("--hue", meta.hue);
    const canOpen = openRecord?.allowed(event);
    if (canOpen) {
      item.tabIndex = 0;
      item.setAttribute("role", "button");
      item.setAttribute("aria-label", event.title + " · " + meta.label);
      const open = () => openRecord.run(event);
      item.addEventListener("click", e => { if (!e.target.closest("button,summary,a")) open(); });
      item.addEventListener("keydown", e => { if ((e.key === "Enter" || e.key === " ") && e.target === item) { e.preventDefault(); open(); } });
    }
    const date = make("div", "", "pr-date");
    if (event.date) date.append(make("b", dayFmt.format(asDate(event.date))), make("span", monFmt.format(asDate(event.date))));
    else date.append(make("span", "—"));
    const dot = make("span", "", "pr-dot");
    dot.innerHTML = svg(meta.icon);
    const body = make("div", "", "pr-body");
    const head = make("div", "", "pr-head");
    const title = make("strong", event.title);
    title.dataset.uiPreserve = "";
    head.append(title, make("span", meta.label, "pr-type"));
    if (event.status) head.append(make("span", event.status, "pr-pill " + tone));
    else if (tone === "planned") head.append(make("span", "Planlandı", "pr-pill planned"));
    const info = [event.dateLabel && event.date ? event.dateLabel + ": " + fullFmt.format(asDate(event.date)) : "", event.time, event.author].filter(Boolean).join(" · ");
    body.append(head);
    if (info) body.append(make("small", info, "pr-meta"));
    if (event.summary && !compact) {
      const p = make("p", event.summary, "pr-summary");
      p.dataset.uiPreserve = "";
      body.append(p);
      if (event.summary.length > 160) {
        const toggle = make("button", "Özeti göster", "pr-link");
        toggle.type = "button";
        toggle.addEventListener("click", () => { const open = item.classList.toggle("expanded"); toggle.textContent = open ? "Özeti gizle" : "Özeti göster"; });
        body.append(toggle);
      }
    }
    if (openExam?.allowed(event)) {
      const linked = make("button", "Bağlı muayeneyi aç", "pr-link");
      linked.type = "button";
      linked.addEventListener("click", () => openExam.run(event));
      body.append(linked);
    }
    item.append(date, ...(up ? [] : [dot]), body);
    // Yaklaşan satırı: tür simgesi sağda, düzenle düğmesinin önünde.
    if (up) { const box = make("div", "", "pr-acts"); box.append(dot); item.append(box); }
    // Köşe düğmeleri: düzenle (kaydı açar) ve sil (yetki varsa; aşı ve takip kayıtları).
    const canRemove = removeRecord?.allowed(event);
    if (canOpen || canRemove) {
      const acts = up ? item.querySelector(".pr-acts") : make("div", "", "pr-acts");
      if (canOpen) { const e = make("button", "", "pr-act"); e.type = "button"; e.title = e.ariaLabel = "Düzenle"; e.innerHTML = svg('<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>'); e.addEventListener("click", () => openRecord.run(event)); acts.append(e); }
      if (canRemove) { const d = make("button", "", "pr-act danger"); d.type = "button"; d.title = d.ariaLabel = "Sil"; d.innerHTML = svg('<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>'); d.addEventListener("click", () => removeRecord.run(event)); acts.append(d); }
      item.append(acts);
    }
    return item;
  }

  function render() {
    chips.replaceChildren(chip("", "Tümü", events.length), ...Object.keys(TYPES).filter(k => counts[k]).map(k => chip(k, TYPES[k].label, counts[k])));
    const filtered = events.filter(e => (!type || e.type === type) &&
      (!query || fold([e.title, e.label, e.status, e.author, e.summary].join(" ")).includes(query)));
    const future = filtered.filter(e => e.date && e.date > today && !DONE.has(e.status) && !CANCEL.has(e.status)).reverse();
    const upcomingSet = new Set(future);
    const past = filtered.filter(e => !upcomingSet.has(e));
    status.textContent = filtered.length ? filtered.length + " kayıt" : "";
    upcoming.replaceChildren();
    if (future.length) {
      const head = make("div", "", "pr-group-head");
      head.append(make("h3", "Yaklaşan"), make("span", String(future.length), "pr-count"));
      const strip = make("div", "", "pr-upcoming-list");
      future.forEach(e => strip.append(row(e, false, true)));
      upcoming.append(head, strip);
    }
    list.replaceChildren();
    if (!filtered.length) {
      const empty = make("div", "", "pr-empty");
      empty.append(make("strong", "Kayıt bulunamadı"), make("span", "Süzgeci veya aramayı değiştirin."));
      list.append(empty);
    }
    let month = "", group = null;
    const start = size === Infinity ? 0 : (page - 1) * size;
    for (const e of past.slice(start, size === Infinity ? undefined : start + size)) {
      const key = e.date ? e.date.slice(0, 7) : "—";
      if (key !== month) {
        month = key;
        const section = make("section", "", "pr-month");
        const head = make("div", "", "pr-group-head");
        head.append(make("h3", e.date ? monthFmt.format(asDate(e.date)) : "Tarih belirtilmemiş"));
        group = make("div", "", "pr-month-list");
        section.append(head, group);
        list.append(section);
      }
      group.append(row(e));
    }
    drawPager(past.length);
  }
  render();
}
