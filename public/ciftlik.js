/*
 * VetZimo Çiftlik — çiftlik ekibinin (sahip, çoban, sağımcı, bakıcı, zooteknist) telefon uygulaması.
 * Oturum: davet bağlantısı (#d=…) ile 6 haneli PIN belirlenir, sonra telefon + PIN. Belirteç yalnız bu cihazda saklanır ve
 * X-Farm-Session başlığıyla gönderilir. Yetkiler her istekte sunucudan okunur; ekranda yalnız rolün yapabildikleri görünür.
 * Ahırda bağlantı koparsa olay / bildirim / mesaj / yem / hesap kayıtları cihazda sıraya alınır ve aynı işlem anahtarıyla
 * yeniden gönderilir (sunucu ikinci kez kaydetmez).
 */
const API = '/api/ciftlik';
const K = { s: 'vz-cf-s', dev: 'vz-cf-dev', out: 'vz-cf-out', fail: 'vz-cf-fail', home: 'vz-cf-home', an: 'vz-cf-an', theme: 'vz-cf-theme' };
const root = document.getElementById('cfRoot');
const LS = {
  get(k) { try { return localStorage.getItem(k); } catch { return null; } },
  set(k, v) { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch { /* özel pencere */ } },
  json(k, d) { try { return JSON.parse(localStorage.getItem(k) || '') ?? d; } catch { return d; } },
};
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const NF = new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 2 });
const nf = v => (v === null || v === undefined || v === '' || isNaN(+v)) ? '—' : NF.format(+v);
const money = v => nf(v) + ' ₺';
const pad = n => String(n).padStart(2, '0');
const today = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; };
const nowLocal = () => { const d = new Date(); return `${today()}T${pad(d.getHours())}:${pad(d.getMinutes())}`; };
const fmtD = s => { if (!s) return '—'; const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${m[3]}.${m[2]}.${m[1]}` : String(s); };
const fmtDT = s => { if (!s) return '—'; const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}.${m[2]}.${m[1]} ${m[4]}:${m[5]}` : fmtD(s); };
const rnd = n => { const a = new Uint8Array(n); crypto.getRandomValues(a); return btoa(String.fromCharCode(...a)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
const opKey = () => 'cf' + rnd(18);
const device = () => { let d = LS.get(K.dev); if (!d || !/^[A-Za-z0-9_-]{8,40}$/.test(d)) { d = rnd(12); LS.set(K.dev, d); } return d; };
const devLabel = () => { const u = navigator.userAgent; const os = /iPhone|iPad/.test(u) ? 'iPhone/iPad' : /Android/.test(u) ? 'Android' : /Windows/.test(u) ? 'Windows' : /Mac/.test(u) ? 'Mac' : 'Cihaz'; return `${os} ${device().slice(0, 6)}`; };
const age = b => { if (!b) return '—'; const d = (Date.now() - new Date(b + 'T00:00:00').getTime()) / 864e5; if (!(d >= 0)) return '—'; return d < 60 ? `${Math.floor(d)} gün` : d < 730 ? `${Math.floor(d / 30.4)} ay` : `${(d / 365.25).toFixed(1).replace('.', ',')} yaş`; };

/* ---------------------------------------------------------------- simgeler */
const P = {
  pin: 'M12 21s-7-5.6-7-11a7 7 0 0 1 14 0c0 5.4-7 11-7 11zM12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5',
  herd: 'M4 15c0-3 2-5 5-5h5c2 0 4 1 5 3l2 1v3h-2M6 15v4M10 15v4M15 15v4M18 15v4M6 10l-1-3M12 10V7',
  home: 'M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
  list: 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
  plus: 'M12 5v14M5 12h14',
  bell: 'M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 21h4',
  menu: 'M4 6h16M4 12h16M4 18h16',
  syringe: 'M18 2l4 4M15 5l4 4M4 20l3-3M7 17l-2-2 9-9 4 4-9 9zM10 10l2 2',
  alert: 'M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z',
  cross: 'M12 2v20M5 8h14',
  msg: 'M21 12a8 8 0 0 1-12 7l-6 2 2-6a8 8 0 1 1 16-3z',
  mic: 'M12 2a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3zM19 10a7 7 0 0 1-14 0M12 17v5',
  scan: 'M3 7V4h3M21 7V4h-3M3 17v3h3M21 17v3h-3M7 8v8M10 8v8M13 8v8M17 8v8',
  sack: 'M8 3h8l-2 4h-4zM6 9c-2 3-2 12 6 12s8-9 6-12z',
  milk: 'M8 2h8M9 2v4l-2 3v13h10V9l-2-3V2M7 13h10',
  coin: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zM15 9a3 3 0 0 0-3-2c-2 0-3 1-3 2.5S10 12 12 12s3 1 3 2.5-1 2.5-3 2.5a3 3 0 0 1-3-2M12 5v2M12 17v2',
  leaf: 'M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.5 19 2c1 2 2 4.2 2 8 0 5.5-4.8 10-10 10zM2 21c0-3 1.9-5.4 5-6',
  grass: 'M2 21h20M5 21c0-4 1-8 3-10M9 21c0-5 1-9 4-12M14 21c0-4 1-7 3-9M18 21c0-3 1-5 3-6',
  cam: 'M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2zM12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
  x: 'M18 6 6 18M6 6l12 12',
  trash: 'M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6',
  back: 'M15 18l-6-6 6-6',
  phone: 'M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z',
  user: 'M20 21a8 8 0 0 0-16 0M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10z',
  gear: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
  cal: 'M3 5h18v16H3zM3 10h18M8 3v4M16 3v4',
  tag: 'M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8zM7 7h.01',
  upload: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12',
  out: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
  wifi: 'M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0M2 9a15 15 0 0 1 20 0M12 20h.01',
  shield: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
  chart: 'M3 3v18h18M7 15l4-4 3 3 5-6',
  ok: 'M20 6 9 17l-5-5',
};
const ic = (n, cls = '') => `<svg class="${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${P[n] || P.list}"/></svg>`;

/* ---------------------------------------------------------------- etiketler */
const KIND = { heat: 'Kızgınlık', insemination: 'Tohumlama', pregcheck: 'Gebelik muayenesi', calving: 'Doğum', abort: 'Yavru atma', dryoff: 'Kuruya çıkış', milk: 'Süt', weight: 'Tartım',
  mastitis: 'Meme muayenesi', hoof: 'Tırnak / topallık', vaccine: 'Aşı', note: 'Not', move: 'Grup değişikliği', bcs: 'Kondisyon (BCS)', colostrum: 'Kolostrum', weaning: 'Sütten kesim',
  sync_in: 'Sünger / CIDR takıldı', sync_out: 'Sünger / CIDR çıkarıldı', fresh: 'Taze inek kontrolü', famacha: 'FAMACHA', fec: 'Dışkı yumurta sayımı', shearing: 'Kırkım', ram: 'Koç / teke katımı' };
const FEMALE = ['heat', 'insemination', 'calving', 'milk', 'ram'];
const TASK = { calving: 'Doğum', dryoff: 'Kuruya çıkış', protocol: 'Protokol', dose: 'Tedavi dozu', sync: 'Senkronizasyon', heat: 'Kızgınlık takibi', fresh: 'Taze inek kontrolü', pregcheck: 'Gebelik muayenesi', hoof: 'Tırnak bakımı' };
const SPECIES = { sigir: 'Sığır', manda: 'Manda', koyun: 'Koyun', keci: 'Keçi' };
const RSTATUS = { bekliyor: ['Hekim onayı bekliyor', 'warn'], onaylandi: ['Hekim onayladı', ''], reddedildi: ['Hekim düzeltme istedi', 'bad'] };
const SCAN = { tamam: 'Sayıldı', tekrar: 'Zaten sayıldı', 'tanınmadı': 'Tanınmadı', baska_grup: 'Başka grupta', baska_isletme: 'Başka işletmenin', cikisli: 'Çıkışı yapılmış' };

/* ---------------------------------------------------------------- tema */
function applyTheme() { const t = LS.get(K.theme); if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t; else delete document.documentElement.dataset.theme; }
applyTheme();

/* ---------------------------------------------------------------- sunucu */
const session = () => LS.get(K.s) || '';
function clearLocal() { for (const k of [K.s, K.home, K.an, K.out, K.fail]) LS.set(k, null); }
async function api(method, q = {}, body = null, auth = true) {
  const url = API + (method === 'GET' ? '?' + new URLSearchParams(q) : '');
  const h = { Accept: 'application/json' };
  if (auth && session()) h['X-Farm-Session'] = session();
  if (body) h['Content-Type'] = 'application/json';
  let r;
  try { r = await fetch(url, { method, headers: h, body: body ? JSON.stringify(body) : undefined, credentials: 'omit', cache: 'no-store' }); }
  catch { const e = new Error('İnternet bağlantısı yok.'); e.offline = true; throw e; }
  let d = {};
  try { d = await r.json(); } catch { /* boş yanıt */ }
  if (!r.ok) {
    const e = new Error(d.error || 'İşlem yapılamadı. Biraz sonra yeniden deneyin.'); e.status = r.status;
    if (r.status === 401 && auth) { clearLocal(); setTimeout(() => { location.hash = '#giris'; render(); }, 0); }
    if (r.status >= 500 || r.status === 502 || r.status === 503) e.offline = r.status >= 502;
    throw e;
  }
  return d;
}
const get = (view, q = {}) => api('GET', { view, ...q });
const QUEUE = ['event', 'report', 'msg', 'feed.move', 'fin.save', 'call'];

/** Kayıt gönder; bağlantı yoksa ve işlem tekrar güvenliyse sıraya al. */
async function send(body, label) {
  if (QUEUE.includes(body.op) && !body.opKey) body.opKey = opKey();
  try { return await api('POST', {}, body); }
  catch (e) {
    if (e.offline && QUEUE.includes(body.op)) {
      const q = LS.json(K.out, []); q.push({ body, label, at: new Date().toISOString() }); LS.set(K.out, JSON.stringify(q.slice(-300)));
      netBadge();
      return { queued: true };
    }
    throw e;
  }
}
let flushing = false;
async function flush() {
  if (flushing || !session()) return;
  const q = LS.json(K.out, []); if (!q.length) return;
  flushing = true; let sent = 0;
  try {
    while (q.length) {
      const it = q[0];
      try { await api('POST', {}, it.body); sent++; }
      catch (e) {
        if (e.offline) break;
        const f = LS.json(K.fail, []); f.unshift({ label: it.label, error: e.message, at: it.at }); LS.set(K.fail, JSON.stringify(f.slice(0, 30)));
      }
      q.shift(); LS.set(K.out, JSON.stringify(q));
    }
  } finally { flushing = false; netBadge(); }
  if (sent) toast(`Bekleyen ${sent} kayıt gönderildi.`);
}
addEventListener('online', () => { netBadge(); flush(); });
addEventListener('offline', netBadge);
setInterval(flush, 45000);

/* ---------------------------------------------------------------- arayüz yardımcıları */
let toastT;
function toast(msg, bad = false) {
  document.querySelector('.cf-toast')?.remove();
  const t = document.createElement('div'); t.className = 'cf-toast' + (bad ? ' bad' : ''); t.setAttribute('role', 'status'); t.textContent = msg;
  document.body.append(t); clearTimeout(toastT); toastT = setTimeout(() => t.remove(), bad ? 5200 : 3200);
}
function netBadge() {
  const el = document.getElementById('cfNet'); if (!el) return;
  const n = LS.json(K.out, []).length;
  el.hidden = navigator.onLine && !n;
  el.className = 'cf-net' + (navigator.onLine ? '' : ' off');
  el.textContent = navigator.onLine ? `${n} kayıt bekliyor` : (n ? `Çevrim dışı · ${n} bekliyor` : 'Çevrim dışı');
}
const empty = (t, icon = 'herd') => `<div class="cf-empty">${ic(icon)}${esc(t)}</div>`;
const chip = (t, c = '') => `<span class="cf-chip ${c}">${esc(t)}</span>`;
const field = (label, input, hint = '') => `<label class="cf-f"><span>${esc(label)}</span>${input}${hint ? `<small class="cf-hint">${esc(hint)}</small>` : ''}</label>`;
const seg = (name, opts, val) => `<div class="cf-seg" role="radiogroup">${Object.entries(opts).map(([k, v]) => `<label><input type="radio" name="${name}" value="${esc(k)}"${String(k) === String(val) ? ' checked' : ''}><span>${esc(v)}</span></label>`).join('')}</div>`;
const sel = (name, opts, val, blank = '') => `<select name="${name}">${blank !== null ? `<option value="">${esc(blank || 'Seçin')}</option>` : ''}${Object.entries(opts).map(([k, v]) => `<option value="${esc(k)}"${String(k) === String(val ?? '') ? ' selected' : ''}>${esc(v)}</option>`).join('')}</select>`;
const check = (name, label, on = false) => `<label class="cf-check"><input type="checkbox" name="${name}"${on ? ' checked' : ''}><span>${esc(label)}</span></label>`;
const avatar = a => `<span class="cf-av ${a.sex === 'D' || a.sex === 'E' ? a.sex : ''}">${esc((SPECIES[a.species] || '•').slice(0, 2))}</span>`;
function formData(form) {
  const o = {};
  for (const el of form.elements) {
    if (!el.name || el.disabled) continue;
    if (el.type === 'radio') { if (el.checked) o[el.name] = el.value; continue; }
    if (el.type === 'checkbox') { o[el.name] = el.checked; continue; }
    if (el.type === 'file') continue;
    const v = el.value.trim();
    if (v !== '') o[el.name] = v;
  }
  return o;
}
async function busy(btn, fn) {
  if (btn.disabled) return; btn.disabled = true; const t = btn.innerHTML; btn.innerHTML = 'Kaydediliyor…';
  try { await fn(); } finally { btn.disabled = false; btn.innerHTML = t; }
}
function sheet(title, html, onOpen) {
  const d = document.createElement('dialog'); d.className = 'cf-dlg';
  d.innerHTML = `<div class="cf-sheet"><div class="cf-grab"></div><h2><span>${esc(title)}</span><button type="button" class="cf-x" data-close aria-label="Kapat">${ic('x')}</button></h2>${html}</div>`;
  document.body.append(d);
  d.addEventListener('click', e => { if (e.target === d || e.target.closest('[data-close]')) d.close(); });
  d.addEventListener('close', () => d.remove());
  d.showModal(); onOpen?.(d);
  return d;
}

/* ---------------------------------------------------------------- veriler (önbellekli) */
let HOME = LS.json(K.home, null);
let ANIMALS = LS.json(K.an, null);
async function loadHome(force = false) {
  if (HOME && !force && HOME._t && Date.now() - HOME._t < 60000) return HOME;
  try { HOME = await get('home'); HOME._t = Date.now(); LS.set(K.home, JSON.stringify(HOME)); }
  catch (e) { if (!(e.offline && HOME)) throw e; }
  return HOME;
}
async function loadAnimals(force = false) {
  if (ANIMALS && !force && ANIMALS._t && Date.now() - ANIMALS._t < 60000) return ANIMALS.animals;
  try { const d = await get('animals'); ANIMALS = { animals: d.animals || [], _t: Date.now() }; try { LS.set(K.an, JSON.stringify(ANIMALS)); } catch { /* yer yok */ } }
  catch (e) { if (!(e.offline && ANIMALS)) throw e; }
  return ANIMALS.animals;
}
const perm = p => !!HOME?.me?.perms?.[p];
const canEvent = k => (HOME?.me?.perms?.events || []).includes(k);
const norm = s => String(s || '').toUpperCase().replace(/[\s.-]/g, '');
function findAnimal(list, v) {
  const n = norm(v); if (!n) return null;
  return list.find(a => norm(a.tag) === n || norm(a.rfid) === n) || list.find(a => (a.name || '').toLocaleUpperCase('tr') === String(v).toLocaleUpperCase('tr')) || null;
}
const animalList = (list, only) => `<datalist id="cfAnList">${list.filter(a => !only || only(a)).slice(0, 3000).map(a => `<option value="${esc(a.tag || a.rfid || a.name)}">${esc([a.name, SPECIES[a.species], a.grp].filter(Boolean).join(' · '))}</option>`).join('')}</datalist>`;

/* ---------------------------------------------------------------- iskelet */
function shell(active, body) {
  const h = HOME || {}; const n = h.pendingReports || 0;
  root.innerHTML = `<header class="cf-top"><div class="cf-top-in"><span class="cf-logo">${ic('herd')}</span><div class="cf-tt"><h1>${esc(h.farm?.name || 'Çiftlik')}</h1><small>${esc([h.me?.name, h.me?.roleLabel].filter(Boolean).join(' · '))}</small></div>
    <span class="cf-net" id="cfNet" hidden></span><button class="cf-ib" type="button" data-go="#ayarlar" aria-label="Ayarlar">${ic('gear')}</button></div></header>
    <main class="cf-main" id="cfMain">${body}</main>
    <nav class="cf-nav" aria-label="Alt menü"><div class="cf-nav-in">
      <a href="#ana"${active === 'ana' ? ' aria-current="page"' : ''}>${ic('home')}<span>Ana sayfa</span></a>
      <a href="#hayvanlar"${active === 'hayvanlar' ? ' aria-current="page"' : ''}>${ic('herd')}<span>Hayvanlar</span></a>
      <a href="#kayit" class="cf-fab"${active === 'kayit' ? ' aria-current="page"' : ''}><span class="cf-fabi">${ic('plus')}</span><span>Kayıt</span></a>
      <a href="#bildirimler"${active === 'bildirimler' ? ' aria-current="page"' : ''}>${ic('bell')}<span>Bildirimler</span>${n ? `<b class="cf-badge">${n > 99 ? '99+' : n}</b>` : ''}</a>
      <a href="#menu"${active === 'menu' ? ' aria-current="page"' : ''}>${ic('menu')}<span>Menü</span></a></div></nav>`;
  netBadge();
  return document.getElementById('cfMain');
}
function loading(active) { shell(active, '<div class="cf-spin" role="progressbar" aria-label="Yükleniyor"></div>'); }
function fail(active, e) {
  const m = shell(active, `<div class="cf-card"><div class="cf-alert bad">${ic('alert')}<p>${esc(e.message)}</p></div><p></p><button class="cf-btn ghost" type="button" data-retry>Yeniden dene</button></div>`);
  m.querySelector('[data-retry]').onclick = () => render();
}
root.addEventListener('click', e => { const g = e.target.closest('[data-go]'); if (g) { e.preventDefault(); location.hash = g.dataset.go; } });

/* ---------------------------------------------------------------- giriş ve davet */
let INVITE = '';
function loginShell(inner) {
  root.innerHTML = `<div class="cf-login"><section class="cf-hero"><div class="cf-hero-in"><p class="cf-eyebrow">VetZimo Çiftlik</p><h1>Sürünüz cebinizde</h1>
    <p>Doğum, süt, tartım, ilaç ve hasta bildirimi — veteriner hekiminizle aynı kayıtta.</p></div>${herdArt()}</section>
    <div class="cf-lbox">${inner}<div class="cf-feat"><div>${ic('wifi')}Bağlantı yokken de kayıt</div><div>${ic('mic')}Sesle kayıt</div><div>${ic('shield')}Yalnız kendi işletmeniz</div></div>
    <p class="cf-foot">Hesap ve davet bağlantısı veteriner hekiminiz tarafından verilir.</p></div></div>`;
}
const herdArt = () => `<svg class="cf-herd" viewBox="0 0 200 90" aria-hidden="true" fill="#fff"><path d="M20 60c0-12 8-20 22-20h30c10 0 16 4 20 10l10 4v10h-8v16h-8V66H42v14h-8V66h-6v14h-8zM96 40l6-10 4 2-4 9zM140 62c0-9 6-15 16-15h18c7 0 11 3 14 7l8 3v8h-6v12h-6V70h-26v12h-6V70h-4v12h-6z"/></svg>`;
function loginPage(msg = '') {
  loginShell(`<form class="cf-card cf-form" id="cfLogin" autocomplete="on"><h2>Giriş yapın</h2>
    ${field('Cep telefonu', '<input name="phone" type="tel" inputmode="tel" autocomplete="tel" required placeholder="05xx xxx xx xx" maxlength="20">')}
    ${field('PIN (6 rakam)', '<input name="pin" type="password" inputmode="numeric" autocomplete="current-password" pattern="[0-9]{6}" maxlength="6" required style="letter-spacing:.5em;font-size:1.3rem;text-align:center">')}
    <p class="cf-err" id="cfErr">${esc(msg)}</p><button class="cf-btn" type="submit">${ic('out')}Giriş</button>
    <p class="cf-hint">PIN'inizi unuttuysanız veteriner hekiminizden yeni davet bağlantısı isteyin.</p></form>`);
  const f = document.getElementById('cfLogin');
  f.onsubmit = async ev => {
    ev.preventDefault(); const b = f.querySelector('button[type=submit]'); const err = document.getElementById('cfErr'); err.textContent = '';
    const d = formData(f);
    await busy(b, async () => {
      try {
        const r = await api('POST', {}, { op: 'login', phone: d.phone, pin: d.pin, device: devLabel() }, false);
        if (r.choose) return chooseFarm(r.choose, d);
        start(r.session);
      } catch (e) { err.textContent = e.message; }
    });
  };
}
function chooseFarm(list, d) {
  loginShell(`<div class="cf-card"><h2>Hangi işletme?</h2><p class="cf-muted cf-small">Bu telefon numarası birden çok işletmede kayıtlı.</p><div class="cf-list">${list.map(x => `<button type="button" class="cf-row" data-m="${esc(x.member)}"><span class="cf-av">${ic('herd')}</span><span class="cf-rm"><b>${esc(x.farm)}</b><span>${esc(x.role)} · ${esc(x.clinic)}</span></span></button>`).join('')}</div><p class="cf-err" id="cfErr"></p></div>`);
  root.querySelectorAll('[data-m]').forEach(b => b.onclick = async () => {
    try { const r = await api('POST', {}, { op: 'login', phone: d.phone, pin: d.pin, member: b.dataset.m, device: devLabel() }, false); start(r.session); }
    catch (e) { document.getElementById('cfErr').textContent = e.message; }
  });
}
async function invitePage() {
  loginShell('<div class="cf-card"><div class="cf-spin"></div></div>');
  let inv;
  try { inv = await api('POST', {}, { op: 'invite.check', invite: INVITE }, false); }
  catch (e) { INVITE = ''; return loginPage(e.message); }
  loginShell(`<form class="cf-card cf-form" id="cfInv"><h2>Hoş geldiniz, ${esc(inv.name)}</h2>
    <div class="cf-alert ok">${ic('ok')}<p><b>${esc(inv.farm)}</b> işletmesine <b>${esc(inv.role)}</b> olarak davet edildiniz. Veteriner hekiminiz: ${esc(inv.clinic)}.</p></div>
    <p class="cf-muted cf-small">Giriş telefonunuz: ${esc(inv.phone)}. Şimdi 6 haneli bir PIN belirleyin; sonraki girişlerde telefon numaranız ve bu PIN yeterli.</p>
    ${field('Yeni PIN', '<input name="pin" type="password" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{6}" maxlength="6" required style="letter-spacing:.5em;font-size:1.3rem;text-align:center">', '111111, 123456 gibi kolay PIN kabul edilmez.')}
    ${field('PIN tekrar', '<input name="pin2" type="password" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{6}" maxlength="6" required style="letter-spacing:.5em;font-size:1.3rem;text-align:center">')}
    <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}PIN'i kaydet ve başla</button>
    <p class="cf-hint">Kayıtlarınız yalnız bu işletme ve veteriner hekiminiz tarafından görülür. Telefonunuzu kaybederseniz hekiminiz oturumu kapatabilir.</p></form>`);
  const f = document.getElementById('cfInv');
  f.onsubmit = async ev => {
    ev.preventDefault(); const d = formData(f); const err = document.getElementById('cfErr'); err.textContent = '';
    if (d.pin !== d.pin2) { err.textContent = 'İki PIN aynı değil.'; return; }
    await busy(f.querySelector('button[type=submit]'), async () => {
      try { const r = await api('POST', {}, { op: 'invite.accept', invite: INVITE, pin: d.pin, device: devLabel() }, false); INVITE = ''; start(r.session); }
      catch (e) { err.textContent = e.message; }
    });
  };
}
function start(tok) { LS.set(K.s, tok); HOME = null; ANIMALS = null; LS.set(K.home, null); LS.set(K.an, null); location.hash = '#ana'; render(); }

/* ---------------------------------------------------------------- ana sayfa */
function greet() { const h = new Date().getHours(); return h < 11 ? 'Günaydın' : h < 18 ? 'İyi günler' : 'İyi akşamlar'; }
async function homePage() {
  loading('ana');
  const h = await loadHome(true);
  const total = (h.counts || []).reduce((s, c) => s + (+c.n || 0), 0);
  const due = (h.tasks || []).filter(t => !t.due || t.due <= today()).length;
  const q = [];
  if ((h.me.perms.events || []).length) q.push(['#kayit', 'plus', 'Kayıt gir', '']);
  q.push(['#ses', 'mic', 'Sesle kayıt', 'blue']);
  if (perm('report')) q.push(['#bildir/ilac', 'syringe', 'İlaç uyguladım', 'amber'], ['#bildir/hastalik', 'cross', 'Hasta hayvan', 'red'], ['#bildir/olum', 'alert', 'Ölüm bildir', 'red']);
  q.push(['#mesaj', 'msg', 'Hekime mesaj', 'blue']);
  if (perm('count')) q.push(['#sayim', 'scan', 'Ağıl sayımı', '']);
  if (perm('tank')) q.push(['#tank', 'milk', 'Tank sütü', '']);
  if (perm('feed')) q.push(['#yem', 'sack', 'Yem deposu', 'amber']);
  if (perm('animal')) q.push(['#ekle', 'tag', 'Hayvan ekle', '']);
  const fails = LS.json(K.fail, []);
  const m = shell('ana', `
    <section class="cf-card"><p class="cf-muted cf-small" style="margin:0">${esc(greet())},</p><p class="cf-title">${esc(h.me.name)}</p>
      <div class="cf-chips" style="margin-top:8px">${chip(h.me.roleLabel)}${h.farm.kindLabel ? chip(h.farm.kindLabel, 'gray') : ''}${h.nextVisit ? chip(`Hekim ziyareti: ${fmtD(h.nextVisit.day)}${h.nextVisit.tm ? ' ' + String(h.nextVisit.tm).slice(0, 5) : ''}`, 'info') : ''}</div></section>
    ${callCard(h)}
    ${fails.length ? `<div class="cf-alert bad">${ic('alert')}<p>${fails.length} kayıt gönderilemedi: ${esc(fails[0].label || '')} — ${esc(fails[0].error)} <button class="cf-btn sm ghost" type="button" data-clearfail>Tamam</button></p></div>` : ''}
    <div class="cf-kpis"><div class="cf-kpi ok"><b>${nf(total)}</b><span>Aktif hayvan</span></div><div class="cf-kpi ${h.withdrawals.length ? 'bad' : ''}"><b>${nf(h.withdrawals.length)}</b><span>Arınmada</span></div>
      <div class="cf-kpi ${due ? 'warn' : ''}"><b>${nf(due)}</b><span>Bugünkü iş</span></div><div class="cf-kpi"><b>${nf(h.pendingReports)}</b><span>Onay bekleyen bildirim</span></div></div>
    ${h.withdrawals.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('alert')}Arınma süresindeki hayvanlar</span></h2><div class="cf-alert bad">${ic('milk')}<p>Bu hayvanların sütü tanka katılmaz, eti kesime / satışa gönderilmez.</p></div><p></p>
      <div class="cf-list" id="cfWd">${h.withdrawals.map((w, i) => `<button type="button" class="cf-row late"${i >= 5 ? ' hidden' : ''} data-go="#hayvan/${esc(w.id)}"><span class="cf-av">${ic('syringe')}</span><span class="cf-rm"><b>${esc(w.tag)}</b><span>${[w.milk ? `Süt: ${esc(fmtDT(w.milk))}` : '', w.meat ? `Et: ${esc(fmtDT(w.meat))}` : ''].filter(Boolean).join(' · ')}</span></span></button>`).join('')}</div>${h.withdrawals.length > 5 ? `<button type="button" class="cf-btn ghost" id="cfWdAll">Tümünü göster (${nf(h.withdrawals.length)})</button>` : ''}</section>` : ''}
    <section class="cf-quick" aria-label="Hızlı işlemler">${q.map(([href, i, t, c]) => `<button type="button" class="cf-q ${c}" data-go="${href}"><i>${ic(i)}</i>${esc(t)}</button>`).join('')}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('cal')}Yapılacaklar (7 gün)</span>${chip(String(h.tasks.length), 'gray')}</h2>
      ${h.tasks.length ? `<div class="cf-list">${h.tasks.slice(0, 15).map(t => `<button type="button" class="cf-row${t.late ? ' late' : ''}"${t.animal ? ` data-go="#hayvan/${esc(t.animal)}"` : ''}><span class="cf-av">${ic(t.type === 'calving' ? 'herd' : t.type === 'dose' ? 'syringe' : 'cal')}</span><span class="cf-rm"><b>${t.tag ? esc(t.tag) + ' · ' : ''}${esc(TASK[t.type] || t.title)}</b><span>${esc(t.title)}${t.due ? ' · ' + esc(fmtD(t.due)) : ''}</span></span>${t.late ? chip('Gecikti', 'bad') : ''}</button>`).join('')}</div>` : empty('Önümüzdeki 7 günde planlı iş yok.', 'cal')}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('herd')}Sürü</span></h2>${h.counts.length ? `<div class="cf-bars">${speciesBars(h.counts)}</div>` : empty('Bu işletmede aktif hayvan yok.')}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Son kayıtlarım</span></h2>${h.mine.length ? `<div class="cf-tl">${h.mine.map(e => `<div><span></span><p style="margin:0"><b>${esc(KIND[e.kind] || e.kind)} · ${esc(e.tag || '')}${e.num !== null && e.num !== undefined ? ' · ' + nf(e.num) : ''}</b><span>${esc(fmtDT(e.at))}</span></p></div>`).join('')}</div>` : empty('Henüz kayıt girmediniz. Alttaki + düğmesiyle başlayın.', 'plus')}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('phone')}Veteriner hekiminiz</span></h2><p style="margin:0"><b>${esc(h.clinic.name)}</b></p>${h.clinic.phone ? `<p class="cf-out" style="margin:6px 0 0"><span style="user-select:all">${esc(h.clinic.phone)}</span><a class="cf-btn sm" href="tel:${esc(String(h.clinic.phone).replace(/[^\d+]/g, ''))}">${ic('phone')}Ara</a></p>` : ''}</section>
    <p class="cf-foot">Son güncelleme ${esc(fmtDT(h.generated))}</p>`);
  m.querySelector('[data-clearfail]')?.addEventListener('click', () => { LS.set(K.fail, null); render(); });
  m.querySelector('[data-call]')?.addEventListener('click', () => callSheet(h));
  m.querySelector('#cfWdAll')?.addEventListener('click', e => { m.querySelectorAll('#cfWd [hidden]').forEach(x => { x.hidden = false; }); e.currentTarget.remove(); });
}
/* ---------------------------------------------------------------- veteriner hekim çağır + hekim yolda */
function callCard(h) {
  const r = h.route || {}, road = r.road, call = r.call;
  const live = road ? (road.arrived ? `<div class="cf-alert ok">${ic('check')}<p><b>Veteriner hekim işletmenize ulaştı.</b></p></div>`
    : `<div class="cf-alert ${road.approaching ? 'warn' : 'info'}">${ic('pin')}<p><b>${road.approaching ? 'Veteriner hekim yaklaştı' : 'Veteriner hekim yolda'}</b>${road.etaAt ? ` · tahmini varış <b>${esc(road.etaAt)}</b>` : ''}${road.dist != null ? ` · ${road.dist >= 1000 ? (road.dist / 1000).toFixed(1) + ' km' : road.dist + ' m'} kaldı` : ''}. Lütfen hayvanları hazırlayın.</p></div>`) : '';
  if (!perm('report')) return live;
  return `${live}<section class="cf-card cf-call"><div><b>Veteriner hekim mi lazım?</b><p class="cf-muted cf-small" style="margin:2px 0 0">${call ? `Çağrınız hekime iletildi (${call.day === today() ? 'bugün' : esc(fmtD(call.day))}${call.urgent ? ', acil' : ''}). Hekim yola çıkınca SMS ile haber verilir.` : 'Çağrınız hekimin güzergahına düşer; yola çıkınca ve yaklaşınca SMS ile haber verilir.'}</p></div>
    ${call ? '' : `<button type="button" class="cf-btn red" data-call>${ic('phone')}Veteriner Hekim Çağır</button>`}</section>`;
}
async function callSheet(h) {
  let list = []; try { list = await loadAnimals(); } catch { /* hayvan seçimi isteğe bağlı */ }
  const d = sheet('Veteriner Hekim Çağır', `<form class="cf-form" id="cfCall" novalidate>
    ${field('Neden çağırıyorsunuz?', '<textarea name="text" maxlength="600" required placeholder="ör. 3 inekte ateş ve iştahsızlık, doğum güçlüğü, aşı zamanı…"></textarea>')}
    ${field('Ne zaman?', seg('when', { bugun: 'Bugün', yarin: 'Yarın' }, 'bugun'))}
    ${list.length ? field('Hayvan (isteğe bağlı)', `<input name="animalTag" list="cfCallAn" autocomplete="off" placeholder="Küpe no"><datalist id="cfCallAn">${list.slice(0, 400).map(a => `<option value="${esc(a.tag || a.name)}">`).join('')}</datalist>`) : ''}
    ${check('urgent', 'Acil — hayvanın hayati durumu var')}
    <p class="cf-err" id="cfCallErr"></p><button class="cf-btn red" type="submit">${ic('phone')}Hekimi çağır</button>
    <p class="cf-hint">Hayati acil durumlarda kliniği telefonla da arayın${h.clinic.phone ? ': ' + esc(h.clinic.phone) : ''}.</p></form>`);
  const f = d.querySelector('#cfCall');
  f.onsubmit = async ev => {
    ev.preventDefault(); const err = f.querySelector('#cfCallErr'); err.textContent = '';
    const v = formData(f);
    if (!v.text) { err.textContent = 'Neden çağırdığınızı kısaca yazın.'; return; }
    let an = null; if (v.animalTag) { an = findAnimal(list, v.animalTag); if (!an) { err.textContent = 'Hayvan bu işletmede bulunamadı.'; return; } }
    await busy(f.querySelector('[type=submit]'), async () => {
      try { const r = await send({ op: 'call', text: v.text, when: v.when || 'bugun', urgent: !!v.urgent, animal: an?.id || '' }, 'Veteriner hekim çağrısı');
        toast(r.queued ? 'Bağlantı yok: çağrı telefonda bekliyor, bağlantı gelince hekime iletilecek.' : 'Çağrınız veteriner hekime iletildi.'); d.close(); HOME._t = 0; render(); }
      catch (e) { err.textContent = e.message; }
    });
  };
}
function speciesBars(counts) {
  const by = {}; for (const c of counts) { by[c.species] ??= { D: 0, E: 0 }; by[c.species][c.sex === 'E' ? 'E' : 'D'] += +c.n; }
  const max = Math.max(1, ...Object.values(by).map(v => v.D + v.E));
  return Object.entries(by).map(([s, v]) => `<div class="cf-bar"><span>${esc(SPECIES[s] || s)}</span><i><em style="width:${Math.round((v.D + v.E) / max * 100)}%"></em></i><b>${nf(v.D + v.E)} <small class="cf-muted">(<span>${nf(v.D)} dişi</span> · <span>${nf(v.E)} erkek</span>)</small></b></div>`).join('');
}

/* ---------------------------------------------------------------- hayvanlar */
let AF = { q: '', f: 'all', n: 60 };
async function animalsPage() {
  loading('hayvanlar');
  await loadHome();
  const list = await loadAnimals(true);
  const groups = [...new Set(list.map(a => a.grp).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'tr'));
  const tabs = { all: 'Tümü', D: 'Dişi', E: 'Erkek', wd: 'Arınmada', preg: 'Gebe', ...Object.fromEntries(groups.slice(0, 20).map(g => ['g:' + g, g])) };
  const m = shell('hayvanlar', `<section class="cf-card"><h2><span class="cf-h2l">${ic('herd')}Hayvanlar</span>${chip(nf(list.length), 'gray')}</h2>
    <div class="cf-search"><input type="search" id="cfQ" placeholder="Küpe, RFID veya ad — okuyucuyla da okutabilirsiniz" value="${esc(AF.q)}" autocomplete="off" enterkeyhint="search">${perm('animal') ? `<button class="cf-btn sm" type="button" data-go="#ekle" aria-label="Hayvan ekle">${ic('plus')}</button>` : ''}</div>
    <p></p><div class="cf-tabs" role="toolbar">${Object.entries(tabs).map(([k, v]) => `<button type="button" class="cf-tab" data-f="${esc(k)}" aria-pressed="${AF.f === k}">${esc(v)}</button>`).join('')}</div></section>
    <div class="cf-list" id="cfList"></div>`);
  const draw = () => {
    const q = AF.q.trim().toLocaleUpperCase('tr'); const nq = norm(AF.q);
    const rows = list.filter(a => {
      if (AF.f === 'D' || AF.f === 'E') { if (a.sex !== AF.f) return false; }
      else if (AF.f === 'wd') { if (!a.wdMilk && !a.wdMeat) return false; }
      else if (AF.f === 'preg') { if (!a.repro || !/gebe|doğur/i.test(a.repro.label || '')) return false; }
      else if (AF.f.startsWith('g:') && a.grp !== AF.f.slice(2)) return false;
      return !q || norm(a.tag).includes(nq) || norm(a.rfid).includes(nq) || (a.name || '').toLocaleUpperCase('tr').includes(q) || (a.breed || '').toLocaleUpperCase('tr').includes(q);
    });
    const box = m.querySelector('#cfList');
    box.innerHTML = rows.length ? rows.slice(0, AF.n).map(a => `<button type="button" class="cf-row" data-go="#hayvan/${esc(a.id)}">${avatar(a)}<span class="cf-rm"><b>${esc(a.tag || a.rfid || 'Küpesiz')}${a.name ? ' · ' + esc(a.name) : ''}</b><span>${esc([SPECIES[a.species], a.sex === 'D' ? 'Dişi' : 'Erkek', a.breed, age(a.birth)].filter(Boolean).join(' · '))}</span>
      <span class="cf-chips" style="margin-top:4px">${a.grp ? chip(a.grp, 'gray') : ''}${a.repro?.label ? chip(a.repro.label, 'info') : ''}${a.wdMilk ? chip('Süt arınma', 'bad') : ''}${a.wdMeat ? chip('Et arınma', 'bad') : ''}${a.photos ? chip(`${a.photos} foto`, 'gray') : ''}</span></span></button>`).join('')
      + (rows.length > AF.n ? `<button type="button" class="cf-btn ghost" id="cfMore">Daha fazla göster (${nf(rows.length - AF.n)})</button>` : '')
      : empty(list.length ? 'Aramaya uyan hayvan yok.' : 'Bu işletmede aktif hayvan yok.');
    box.querySelector('#cfMore')?.addEventListener('click', () => { AF.n += 100; draw(); });
  };
  draw();
  const inp = m.querySelector('#cfQ');
  inp.oninput = () => { AF.q = inp.value; AF.n = 60; draw(); };
  // Klavye kipindeki küpe/RFID okuyucu Enter gönderir: tam eşleşen hayvan doğrudan açılır.
  inp.onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); const a = findAnimal(list, inp.value); if (a) location.hash = '#hayvan/' + a.id; else toast('Bu küpe bu işletmede bulunamadı.', true); } };
  m.querySelectorAll('[data-f]').forEach(b => b.onclick = () => { AF.f = b.dataset.f; AF.n = 60; m.querySelectorAll('[data-f]').forEach(x => x.setAttribute('aria-pressed', x === b)); draw(); });
}

/* ---------------------------------------------------------------- hayvan kartı */
function lineChart(pts, unit) {
  if (pts.length < 2) return '';
  const W = 320, H = 120, L = 30, B = 18;
  const xs = pts.map(p => new Date(String(p.x).replace(' ', 'T')).getTime()); const ys = pts.map(p => +p.y);
  const x0 = Math.min(...xs), x1 = Math.max(...xs) || x0 + 1, y0 = Math.min(...ys) * .95, y1 = Math.max(...ys) * 1.03 || 1;
  const X = v => L + (W - L - 6) * ((v - x0) / ((x1 - x0) || 1)), Y = v => 6 + (H - B - 6) * (1 - (v - y0) / ((y1 - y0) || 1));
  const d = pts.map((p, i) => `${i ? 'L' : 'M'}${X(xs[i]).toFixed(1)},${Y(ys[i]).toFixed(1)}`).join('');
  return `<svg class="cf-chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(unit)} grafiği"><line class="ax" x1="${L}" y1="${H - B}" x2="${W}" y2="${H - B}"/><text x="0" y="12">${nf(y1)}</text><text x="0" y="${H - B}">${nf(y0)}</text>
    <path class="ar" d="${d}L${X(xs.at(-1)).toFixed(1)},${H - B}L${X(xs[0]).toFixed(1)},${H - B}Z"/><path class="ln" d="${d}"/>${pts.map((p, i) => `<circle class="dt" cx="${X(xs[i]).toFixed(1)}" cy="${Y(ys[i]).toFixed(1)}" r="3"><title>${esc(fmtD(p.x))}: ${nf(p.y)} ${esc(unit)}</title></circle>`).join('')}
    <text x="${L}" y="${H - 4}">${esc(fmtD(pts[0].x))}</text><text x="${W - 60}" y="${H - 4}">${esc(fmtD(pts.at(-1).x))}</text></svg>`;
}
function barChart(rows, unit) {
  if (!rows.length) return '';
  const W = 320, H = 110, B = 16; const max = Math.max(1, ...rows.map(r => +r.l)); const w = (W - 4) / rows.length;
  return `<svg class="cf-chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(unit)} grafiği"><line class="ax" x1="0" y1="${H - B}" x2="${W}" y2="${H - B}"/>${rows.map((r, i) => { const h = (H - B - 8) * (+r.l / max); return `<rect class="br" x="${(2 + i * w).toFixed(1)}" y="${(H - B - h).toFixed(1)}" width="${Math.max(1, w - 2).toFixed(1)}" height="${h.toFixed(1)}" rx="2" style="animation-delay:${Math.min(i * 12, 600)}ms"><title>${esc(fmtD(r.day))}: ${nf(r.l)} ${esc(unit)}</title></rect>`; }).join('')}
    <text x="0" y="${H - 3}">${esc(fmtD(rows[0].day))}</text><text x="${W - 60}" y="${H - 3}">${esc(fmtD(rows.at(-1).day))}</text><text x="${W - 70}" y="10">en çok ${nf(max)} ${esc(unit)}</text></svg>`;
}
function evDetail(e) {
  const d = e.data || {}; const p = [];
  if (e.kind === 'calving') p.push(`${d.alive ?? 0} canlı yavru`, d.ease ? `güçlük ${d.ease}/5` : '');
  if (e.kind === 'insemination') p.push(d.bull || '', d.method === 'dogal' ? 'doğal aşım' : '');
  if (e.kind === 'pregcheck') p.push({ gebe: 'Gebe', bos: 'Boş', supheli: 'Şüpheli' }[d.result] || '');
  if (e.kind === 'milk') p.push(d.discard ? 'imha edildi' : '', { sabah: 'sabah', oglen: 'öğle', aksam: 'akşam' }[d.session] || '');
  if (e.kind === 'weight' && d.adg !== null && d.adg !== undefined) p.push(`günlük artış ${nf(d.adg)} kg`);
  if (d.text) p.push(d.text); if (d.notes) p.push(d.notes); if (d.product) p.push(d.product);
  return p.filter(Boolean).join(' · ');
}
async function animalPage(id) {
  loading('hayvanlar');
  await loadHome();
  const d = await get('animal', { id });
  const a = d.animal; const w = d.withdrawal || {};
  const evq = (HOME.me.perms.events || []).filter(k => !FEMALE.includes(k) || a.sex === 'D');
  const m = shell('hayvanlar', `<button class="cf-back" type="button" data-go="#hayvanlar">${ic('back')}Hayvanlar</button>
    <section class="cf-card"><div class="cf-ahead">${avatar(a)}<div style="min-width:0"><p class="cf-title" style="margin:0">${esc(a.tag || a.rfid || a.name || 'Küpesiz')}</p><p class="cf-muted" style="margin:0">${esc([a.name, SPECIES[a.species], a.sex === 'D' ? 'Dişi' : 'Erkek', a.breed].filter(Boolean).join(' · '))}</p>
      <div class="cf-chips" style="margin-top:6px">${a.status !== 'aktif' ? chip({ satildi: 'Satıldı', oldu: 'Öldü', kesim: 'Kesime gitti' }[a.status] || a.status, 'bad') : ''}${d.repro?.label ? chip(d.repro.label, 'info') : ''}${a.grp ? chip(a.grp, 'gray') : ''}</div></div></div>
      <div class="cf-facts"><div><span>Yaş</span><b>${esc(age(a.birth))}</b></div><div><span>Doğum</span><b>${esc(fmtD(a.birth))}</b></div><div><span>Laktasyon</span><b>${nf(a.lactation)}</b></div>
        <div><span>RFID</span><b>${esc(a.rfid || '—')}</b></div><div><span>Ana</span><b>${d.dam ? `<a href="#hayvan/${esc(d.dam.id)}">${esc(d.dam.tag || d.dam.name)}</a>` : '—'}</b></div><div><span>Beklenen doğum</span><b>${esc(fmtD(d.repro?.expected))}</b></div></div></section>
    ${w.milk?.active || w.meat?.active ? `<div class="cf-alert bad">${ic('alert')}<p>${w.milk?.active ? `<b>Süt arınması:</b> ${w.milk.until ? esc(fmtDT(w.milk.until)) + ' tarihine kadar sütü tanka katmayın.' : 'süre bilinmiyor, hekiminize danışın.'} ` : ''}${w.meat?.active ? `<b>Et arınması:</b> ${w.meat.until ? esc(fmtDT(w.meat.until)) + ' tarihine kadar kesime / satışa göndermeyin.' : 'süre bilinmiyor.'}` : ''}</p></div>` : ''}
    ${a.status === 'aktif' && evq.length ? `<section class="cf-quick">${evq.slice(0, 8).map(k => `<button type="button" class="cf-q" data-go="#kayit/${k}/${esc(a.id)}"><i>${ic(k === 'milk' ? 'milk' : k === 'weight' ? 'chart' : k === 'note' ? 'list' : k === 'calving' ? 'herd' : 'plus')}</i>${esc(KIND[k])}</button>`).join('')}</section>` : ''}
    <section class="cf-card"><h2><span class="cf-h2l">${ic('cam')}Fotoğraflar</span>${chip(`${d.photos.length}/3`, 'gray')}</h2><div class="cf-photos" id="cfPh">${d.photos.map(p => `<div class="cf-ph" data-ph="${esc(p.id)}"><div class="cf-spin" style="margin:30% auto"></div></div>`).join('')}
      ${perm('photo') && d.photos.length < 3 ? `<label class="cf-ph cf-ph-add">${ic('cam')}Fotoğraf ekle<input type="file" accept="image/*" capture="environment" hidden id="cfPhIn"></label>` : ''}</div>${!d.photos.length && !perm('photo') ? empty('Fotoğraf yok.', 'cam') : ''}</section>
    ${d.weights.length > 1 ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('chart')}Canlı ağırlık</span>${chip(nf(d.weights.at(-1).num) + ' kg', '')}</h2>${lineChart(d.weights.map(x => ({ x: x.at, y: x.num })), 'kg')}</section>` : ''}
    ${d.milk.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('milk')}Süt (son 120 gün)</span>${chip(nf(d.milk.at(-1).l) + ' L', '')}</h2>${barChart(d.milk, 'L')}</section>` : ''}
    ${d.admins.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('syringe')}İlaç uygulamaları</span></h2><div class="cf-list">${d.admins.map(x => `<div class="cf-row"><span class="cf-av">${ic('syringe')}</span><span class="cf-rm"><b>${esc(x.product_name)}</b><span>${esc(fmtDT(x.at))}${x.milk_until ? ' · süt ' + esc(fmtD(x.milk_until)) : ''}${x.meat_until ? ' · et ' + esc(fmtD(x.meat_until)) : ''}</span></span></div>`).join('')}</div></section>` : ''}
    <section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Kayıt geçmişi</span>${chip(String(d.events.length), 'gray')}</h2>${d.events.length ? `<div class="cf-tl">${d.events.map(e => `<div><span></span><p style="margin:0"><b>${esc(KIND[e.kind] || e.kind)}${e.num !== null && e.num !== undefined ? ' · ' + nf(e.num) : ''}</b><span>${esc(fmtDT(e.at))} · ${esc(e.author || '')}</span>${evDetail(e) ? `<span>${esc(evDetail(e))}</span>` : ''}</p></div>`).join('')}</div>` : empty('Henüz kayıt yok.', 'list')}</section>
    ${d.young.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('herd')}Yavruları</span></h2><div class="cf-list">${d.young.map(y => `<button type="button" class="cf-row" data-go="#hayvan/${esc(y.id)}">${avatar({ ...y, species: a.species })}<span class="cf-rm"><b>${esc(y.tag || y.name || '—')}</b><span>${esc(fmtD(y.birth))} · ${y.sex === 'D' ? 'Dişi' : 'Erkek'}</span></span></button>`).join('')}</div></section>` : ''}
    <section class="cf-card"><h2><span class="cf-h2l">${ic('gear')}Diğer işlemler</span></h2><div class="cf-btns">
      ${perm('report') ? `<button class="cf-btn ghost" type="button" data-go="#bildir/hastalik/${esc(a.id)}">${ic('cross')}Hasta bildir</button><button class="cf-btn ghost" type="button" data-go="#bildir/ilac/${esc(a.id)}">${ic('syringe')}İlaç uyguladım</button>` : ''}
      <button class="cf-btn ghost" type="button" data-go="#mesaj/${esc(a.id)}">${ic('msg')}Hekime yaz</button><button class="cf-btn ghost" type="button" id="cfLost">${ic('tag')}Küpesi düştü</button>
      ${perm('exit') && a.status === 'aktif' ? `<button class="cf-btn red" type="button" id="cfExit">${ic('out')}Çıkış (satış / ölüm / kesim)</button>` : ''}</div></section>`);
  // fotoğraflar sırayla yüklenir (her biri ayrı istek, sayfa açılışını bekletmez)
  for (const el of m.querySelectorAll('[data-ph]')) {
    get('photo', { id: el.dataset.ph }).then(p => {
      el.innerHTML = `<img src="${esc(p.image)}" alt="${esc(p.caption || 'Hayvan fotoğrafı')}" loading="lazy">${perm('photo') ? `<button type="button" aria-label="Sil">${ic('trash')}</button>` : ''}`;
      el.querySelector('img').onclick = () => sheet(p.caption || a.tag || 'Fotoğraf', `<img class="cf-img" src="${esc(p.image)}" alt="">`);
      el.querySelector('button')?.addEventListener('click', async ev => {
        ev.stopPropagation(); if (!await confirmSheet('Fotoğraf silinsin mi?', 'Sil')) return;
        try { await send({ op: 'photo.del', id: el.dataset.ph }); toast('Fotoğraf silindi.'); animalPage(id); } catch (e) { toast(e.message, true); }
      });
    }).catch(() => { el.innerHTML = empty('Açılamadı', 'cam'); });
  }
  m.querySelector('#cfPhIn')?.addEventListener('change', async ev => {
    const f = ev.target.files?.[0]; if (!f) return;
    try { toast('Fotoğraf küçültülüyor…'); const image = await shrink(f); await send({ op: 'photo.add', animal: a.id, image, caption: '' }); toast('Fotoğraf eklendi.'); ANIMALS = null; animalPage(id); }
    catch (e) { toast(e.message, true); }
  });
  m.querySelector('#cfLost').onclick = () => lostSheet(a);
  m.querySelector('#cfExit')?.addEventListener('click', () => exitSheet(a, id));
}
function confirmSheet(text, yes = 'Evet') {
  return new Promise(res => {
    let ok = false;
    const d = sheet(text, `<div class="cf-btns"><button class="cf-btn ghost" type="button" data-close>Vazgeç</button><button class="cf-btn red" type="button" id="cfYes">${esc(yes)}</button></div>`);
    d.querySelector('#cfYes').onclick = () => { ok = true; d.close(); };
    d.addEventListener('close', () => res(ok));
  });
}
function lostSheet(a) {
  const d = sheet(`Küpe kaybı · ${a.tag || ''}`, `<form class="cf-form">${field('Hangi küpe?', seg('side', { sol: 'Sol kulak', sag: 'Sağ kulak', ikisi: 'İkisi', rfid: 'Elektronik (RFID)' }, 'sol'))}${field('Not', '<textarea name="note" maxlength="300" placeholder="Ne zaman / nerede fark ettiniz?"></textarea>')}
    <p class="cf-hint">Hekiminiz yeni küpe ve resmi bildirim için bilgilendirilir.</p><button class="cf-btn" type="submit">Bildir</button></form>`);
  const f = d.querySelector('form');
  f.onsubmit = async ev => { ev.preventDefault(); await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'rec.lost.report', animal: a.id, ...formData(f) }); toast(r.existing ? 'Bu hayvan için açık küpe kaybı kaydı zaten var.' : 'Küpe kaybı bildirildi.'); d.close(); } catch (e) { toast(e.message, true); } }); };
}
function exitSheet(a, id) {
  const d = sheet(`Çıkış · ${a.tag || ''}`, `<form class="cf-form">${field('Durum', seg('status', { satildi: 'Satıldı', oldu: 'Öldü', kesim: 'Kesime gitti' }, 'satildi'))}
    ${field('Tarih ve saat', `<input type="datetime-local" name="at" value="${nowLocal()}" max="${nowLocal()}" required>`)}${field('Neden', sel('reason', HOME.exitReasons || {}, ''))}${field('Not', '<textarea name="note" maxlength="400"></textarea>')}
    <div class="cf-alert">${ic('alert')}<p>Arınma süresi bitmemiş hayvan kesime / satışa gönderilemez. Ölümde hekiminize ayrıca "Ölüm bildir" ile haber verin.</p></div><button class="cf-btn red" type="submit">Çıkışı kaydet</button></form>`);
  const f = d.querySelector('form');
  f.onsubmit = async ev => { ev.preventDefault(); await busy(f.querySelector('[type=submit]'), async () => { try { await send({ op: 'animal.exit', animal: a.id, ...formData(f) }); toast('Çıkış kaydedildi.'); d.close(); ANIMALS = null; animalPage(id); } catch (e) { toast(e.message, true); } }); };
}
/** Telefondaki büyük fotoğraf JPEG'e çevrilip 1280 piksele ve 680 KB altına indirilir (konum bilgisi gönderilmez). */
async function shrink(file) {
  if (!/^image\//.test(file.type)) throw new Error('Fotoğraf seçin.');
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => no(new Error('Fotoğraf okunamadı.')); i.src = url; });
    let max = 1280, q = .82;
    for (let n = 0; n < 8; n++) {
      const s = Math.min(1, max / Math.max(img.naturalWidth, img.naturalHeight));
      const c = document.createElement('canvas'); c.width = Math.max(32, Math.round(img.naturalWidth * s)); c.height = Math.max(32, Math.round(img.naturalHeight * s));
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
      const data = c.toDataURL('image/jpeg', q);
      if ((data.length - 23) * .75 < 680000) return data;
      q -= .12; if (q < .5) { max = Math.round(max * .8); q = .78; }
    }
    throw new Error('Fotoğraf küçültülemedi. Daha küçük bir fotoğraf seçin.');
  } finally { URL.revokeObjectURL(url); }
}

/* ---------------------------------------------------------------- olay kaydı */
const calfBox = i => `<div class="cf-calf"><b>${i + 1}. yavru</b>${seg('c' + i + 'sex', { D: 'Dişi', E: 'Erkek' }, 'D')}<div class="cf-grid2">${field('Doğum ağırlığı (kg)', `<input type="number" name="c${i}weight" step="0.1" min="0.5" max="120" inputmode="decimal">`)}${field('Küpe (varsa)', `<input name="c${i}tag" maxlength="40" autocomplete="off">`)}</div>${check('c' + i + 'alive', 'Canlı doğdu', true)}</div>`;
function kindFields(k, h) {
  switch (k) {
    case 'milk': return `<div class="cf-grid2">${field('Süt (litre)', '<input type="number" name="liters" step="0.1" min="0" max="120" inputmode="decimal" required>')}${field('Sağım', sel('session', { sabah: 'Sabah', oglen: 'Öğle', aksam: 'Akşam', gun: 'Günlük toplam' }, 'sabah', null))}</div>${check('discard', 'Süt imha edildi / ayrı sağıldı (arınma, mastitis)')}`;
    case 'weight': return `<div class="cf-grid2">${field('Canlı ağırlık (kg)', '<input type="number" name="kg" step="0.1" min="0.5" max="2500" inputmode="decimal" required>')}${field('Ölçüm', sel('source', { tarti: 'Kantar / tartı', serit: 'Şerit metre', tahmini: 'Göz kararı' }, 'tarti', null))}</div>`;
    case 'heat': return `${field('Belirtiler', '<input name="signs" maxlength="300" placeholder="Atlama, akıntı, böğürme…">')}${field('Nasıl fark edildi?', seg('source', { gozlem: 'Gözlem', pedometre: 'Pedometre', sensor: 'Sensör' }, 'gozlem'))}`;
    case 'insemination': return `${field('Yöntem', seg('method', { suni: 'Suni tohumlama', dogal: 'Doğal aşım' }, 'suni'))}<div class="cf-grid2">${field('Boğa / sperma', '<input name="bull" maxlength="120" required>')}${field('Payet no', '<input name="straw" maxlength="80">')}</div>${field('Uygulayan', '<input name="tech" maxlength="120">')}`;
    case 'calving': return `${field('Doğum güçlüğü', seg('ease', { 1: '1 Kolay', 2: '2 Hafif yardım', 3: '3 Yardımla', 4: '4 Zor', 5: '5 Operasyon' }, 1))}${field('Yavru sayısı', seg('calves', { 1: 'Tek', 2: 'İkiz', 3: 'Üçüz' }, 1))}<div id="cfCalves">${calfBox(0)}</div>${check('retained', 'Son atılmadı (yavru zarı kaldı)')}${field('Not', '<textarea name="notes" maxlength="400"></textarea>')}`;
    case 'bcs': return field('Kondisyon puanı (1–5)', '<input type="number" name="score" step="0.25" min="1" max="5" inputmode="decimal" required>', '1 çok zayıf · 3 ideal · 5 çok yağlı');
    case 'famacha': return `${field('FAMACHA (1–5)', seg('score', { 1: '1', 2: '2', 3: '3', 4: '4', 5: '5' }, 2))}${check('treated', 'İlaçlandı')}`;
    case 'colostrum': return `<div class="cf-grid2">${field('Kolostrum (litre)', '<input type="number" name="liters" step="0.1" min="0" max="10" inputmode="decimal">')}${field('Doğumdan sonra (saat)', '<input type="number" name="hours" step="0.5" min="0" max="72" inputmode="decimal">')}</div>${field('Brix (%)', '<input type="number" name="brix" step="0.1" min="0" max="40" inputmode="decimal">')}${check('navel', 'Göbek bakımı yapıldı')}`;
    case 'weaning': return `${field('Sütten kesim ağırlığı (kg)', '<input type="number" name="kg" step="0.1" min="0.5" max="800" inputmode="decimal">')}${field('Not', '<textarea name="notes" maxlength="300"></textarea>')}`;
    case 'shearing': return `${field('Yapağı (kg)', '<input type="number" name="kg" step="0.1" min="0" max="30" inputmode="decimal">')}${field('Not', '<textarea name="notes" maxlength="300"></textarea>')}`;
    case 'ram': return `<div class="cf-grid2">${field('Koç / teke', '<input name="ram" maxlength="120" required>')}${field('Katım bitişi', `<input type="date" name="until" min="${today()}">`)}</div>`;
    case 'move': return `${field('Yeni grup / bölme', `<input name="group" maxlength="80" list="cfGroups" required>`)}<datalist id="cfGroups">${(h.groups || []).map(g => `<option value="${esc(g)}">`).join('')}</datalist>`;
    default: return field('Not', '<textarea name="text" maxlength="1000" required placeholder="Gözleminizi yazın"></textarea>');
  }
}
async function eventPage(kind, animalId, prefill = {}) {
  loading('kayit');
  const h = await loadHome();
  const kinds = h.me.perms.events || [];
  if (!kinds.length) { shell('kayit', `<div class="cf-card">${empty('Rolünüz kayıt girişine açık değil. Hasta veya ilaç için Bildirimler bölümünü kullanın.', 'shield')}</div>`); return; }
  const list = await loadAnimals();
  kind = kinds.includes(kind) ? kind : kinds[0];
  const fixed = animalId ? list.find(a => a.id === animalId) : null;
  const m = shell('kayit', `<section class="cf-card"><h2><span class="cf-h2l">${ic('plus')}Yeni kayıt</span><button class="cf-btn sm ghost" type="button" data-go="#ses">${ic('mic')}Sesle</button></h2>
    <div class="cf-tabs" role="toolbar">${kinds.map(k => `<button type="button" class="cf-tab" data-k="${k}" aria-pressed="${k === kind}">${esc(KIND[k] || k)}</button>`).join('')}</div></section>
    <form class="cf-card cf-form" id="cfEv" novalidate>
      ${fixed ? `<div class="cf-row" style="cursor:default">${avatar(fixed)}<span class="cf-rm"><b>${esc(fixed.tag || fixed.name)}</b><span>${esc([SPECIES[fixed.species], fixed.grp].filter(Boolean).join(' · '))}</span></span><a class="cf-btn sm ghost" href="#kayit/${kind}">Değiştir</a></div>`
        : `${field('Hayvan (küpe / RFID)', `<input name="animalTag" list="cfAnList" required autocomplete="off" placeholder="Küpe yazın veya okutun" value="${esc(prefill.tag || '')}" enterkeyhint="next">`)}${animalList(list, FEMALE.includes(kind) ? a => a.sex === 'D' : null)}`}
      ${field('Tarih ve saat', `<input type="datetime-local" name="at" value="${nowLocal()}" max="${nowLocal()}" required>`)}
      <div id="cfKind">${kindFields(kind, h)}</div>
      <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Kaydet</button>
      ${FEMALE.includes(kind) ? '<p class="cf-hint">Bu kayıt yalnız dişi hayvanlar için girilir.</p>' : ''}</form>`);
  m.querySelectorAll('[data-k]').forEach(b => b.onclick = () => { location.hash = `#kayit/${b.dataset.k}${fixed ? '/' + fixed.id : ''}`; });
  const f = m.querySelector('#cfEv');
  for (const [k, v] of Object.entries(prefill)) { const el = f.elements[k]; if (el && k !== 'tag') el.value = v; }
  f.querySelectorAll('[name=calves]').forEach(r => r.onchange = () => {
    const n = +formData(f).calves || 1; const box = f.querySelector('#cfCalves'); const cur = box.children.length;
    const tpl = document.createElement('div');
    for (let i = cur; i < n; i++) { tpl.innerHTML = calfBox(i); box.append(...tpl.children); }
    while (box.children.length > n) box.lastElementChild.remove();
  });
  f.onsubmit = async ev => {
    ev.preventDefault(); const err = f.querySelector('#cfErr'); err.textContent = '';
    const d = formData(f);
    const an = fixed || findAnimal(list, d.animalTag || '');
    if (!an) { err.textContent = 'Hayvan bu işletmede bulunamadı. Küpeyi kontrol edin.'; return; }
    if (FEMALE.includes(kind) && an.sex !== 'D') { err.textContent = 'Bu kayıt yalnız dişi hayvan için girilir.'; return; }
    if (!f.reportValidity()) return;
    const body = { op: 'event', kind, animal: an.id, at: d.at, device: devLabel() };
    for (const [k, v] of Object.entries(d)) if (!/^c\d/.test(k) && !['animalTag', 'at', 'calves'].includes(k)) body[k] = v;
    if (kind === 'calving') {
      body.calves = []; const n = +d.calves || 1;
      for (let i = 0; i < n; i++) body.calves.push({ sex: d[`c${i}sex`] || 'D', alive: d[`c${i}alive`] !== false, weight: d[`c${i}weight`] || null, tag: d[`c${i}tag`] || '' });
    }
    if (kind === 'insemination' && body.method === 'dogal' && !body.bull) body.bull = 'Doğal aşım';
    await busy(f.querySelector('[type=submit]'), async () => {
      try {
        const r = await send(body, `${KIND[kind]} · ${an.tag || an.name}`);
        HOME && (HOME._t = 0);
        toast(r.queued ? 'Bağlantı yok: kayıt telefonda bekliyor, bağlantı gelince gönderilecek.' : r.duplicate ? 'Bu kayıt zaten alınmıştı.' : `${KIND[kind]} kaydedildi${r.adg !== null && r.adg !== undefined ? ` · günlük artış ${nf(r.adg)} kg` : ''}.`);
        if (kind === 'calving' || kind === 'move') ANIMALS = null;
        if (fixed) location.hash = '#hayvan/' + fixed.id; else { history.replaceState(null, '', '#kayit/' + kind); eventPage(kind); }
      } catch (e) { err.textContent = e.message; }
    });
  };
}

/* ---------------------------------------------------------------- sesle kayıt */
const VOICE = [['milk', /süt|sağ[ıi]m|litre/], ['weight', /kilo|tart[ıi]|a[ğg][ıi]rl[ıi]k|\bkg\b/], ['heat', /k[ıi]zg[ıi]n|azg[ıi]n/], ['insemination', /tohum|suni|a[şs][ıi]land[ıi]/],
  ['calving', /do[ğg]urdu|do[ğg]um|buza[ğg][ıi]lad[ıi]|kuzulad[ıi]|o[ğg]laklad[ıi]/], ['bcs', /kondisyon|\bbcs\b/], ['famacha', /famacha/], ['shearing', /k[ıi]rk/], ['weaning', /s[üu]tten kes/], ['move', /grub|grup|b[öo]lme/], ['note', /\bnot\b/]];
function parseVoice(text, list) {
  const s = text.toLocaleLowerCase('tr').replace(/(\d),(\d)/g, '$1.$2');
  const kinds = HOME.me.perms.events || [];
  const kind = (VOICE.find(([k, re]) => kinds.includes(k) && re.test(s)) || [])[0] || (kinds.includes('note') ? 'note' : '');
  const nums = (s.match(/\d+(?:\.\d+)?/g) || []);
  let animal = null, used = -1;
  // Küpe: tam eşleşme ya da sonu eşleşen tek hayvan (uzun sayılar önce).
  const order = nums.map((n, i) => [n, i]).sort((a, b) => b[0].length - a[0].length);
  for (const [n, i] of order) {
    if (n.includes('.')) continue;
    const ex = list.filter(a => norm(a.tag) === n || norm(a.rfid) === n);
    const ends = ex.length ? ex : list.filter(a => n.length >= 2 && (norm(a.tag).endsWith(n) || norm(a.rfid).endsWith(n)));
    if (ends.length === 1) { animal = ends[0]; used = i; break; }
  }
  const val = nums.find((n, i) => i !== used);
  const pre = {};
  if (kind === 'milk' && val) pre.liters = val;
  if ((kind === 'weight' || kind === 'weaning' || kind === 'shearing') && val) pre.kg = val;
  if ((kind === 'bcs' || kind === 'famacha') && val) pre.score = val;
  if (kind === 'milk') pre.session = /ak[şs]am/.test(s) ? 'aksam' : /[öo][ğg]le/.test(s) ? 'oglen' : /sabah/.test(s) ? 'sabah' : 'gun';
  if (kind === 'note') pre.text = text;
  if (kind === 'heat') pre.signs = text.slice(0, 300);
  if (kind === 'move') { const g = s.match(/(?:grub[ua]|grup|b[öo]lme(?:ye|ya)?)\s+(.+)$/); if (g) pre.group = g[1].trim().slice(0, 80); }
  return { kind, animal, pre };
}
async function voicePage() {
  loading('kayit');
  await loadHome(); const list = await loadAnimals();
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const m = shell('kayit', `<section class="cf-card"><h2><span class="cf-h2l">${ic('mic')}Sesle kayıt</span></h2>
    <p class="cf-muted cf-small"><span>Örnek:</span> <b>“1024 sabah süt 18 litre”</b>, <b>“küpe 356 tartım 412 kilo”</b>, <b>“87 kızgınlık gösterdi”</b><br><span>Söyledikten sonra kaydı kontrol edip onaylarsınız.</span></p>
    ${SR ? `<button class="cf-mic" type="button" id="cfMic" aria-label="Konuşmaya başla">${ic('mic')}</button>` : `<div class="cf-alert info">${ic('mic')}<p>Bu tarayıcı sesle yazmayı desteklemiyor. Klavyenizdeki mikrofon tuşuyla aşağıya söyleyebilirsiniz.</p></div><p></p>`}
    <p class="cf-said" id="cfSaid" aria-live="polite"></p>
    <form class="cf-search" id="cfVt"><input id="cfVi" placeholder="Veya buraya yazın / dikte edin" autocomplete="off"><button class="cf-btn sm" type="submit">Çöz</button></form></section><div id="cfVr"></div>`);
  const show = text => {
    m.querySelector('#cfSaid').textContent = text ? `“${text}”` : '';
    const r = parseVoice(text, list); const box = m.querySelector('#cfVr');
    if (!r.kind) { box.innerHTML = `<div class="cf-card">${empty('Kayıt türü anlaşılamadı. Süt, tartım, kızgınlık, doğum gibi bir kelime söyleyin.', 'mic')}</div>`; return; }
    box.innerHTML = `<section class="cf-card"><h2><span class="cf-h2l">${ic('ok')}Anlaşılan</span></h2><div class="cf-facts"><div><span>Kayıt</span><b>${esc(KIND[r.kind])}</b></div><div><span>Hayvan</span><b>${esc(r.animal ? (r.animal.tag || r.animal.name) : 'bulunamadı')}</b></div>
      <div><span>Değer</span><b>${esc(r.pre.liters || r.pre.kg || r.pre.score || r.pre.group || '—')}</b></div></div><p></p><button class="cf-btn" type="button" id="cfGoV">Kontrol et ve kaydet</button></section>`;
    box.querySelector('#cfGoV').onclick = () => { history.replaceState(null, '', `#kayit/${r.kind}${r.animal ? '/' + r.animal.id : ''}`); eventPage(r.kind, r.animal?.id, { ...r.pre, tag: '' }); };
  };
  m.querySelector('#cfVt').onsubmit = e => { e.preventDefault(); show(m.querySelector('#cfVi').value.trim()); };
  const mic = m.querySelector('#cfMic');
  if (mic) {
    let rec = null;
    mic.onclick = () => {
      if (rec) { rec.stop(); return; }
      rec = new SR(); rec.lang = 'tr-TR'; rec.interimResults = true; rec.maxAlternatives = 1;
      mic.classList.add('on'); let last = '';
      rec.onresult = e => { last = [...e.results].map(x => x[0].transcript).join(' '); m.querySelector('#cfSaid').textContent = last; };
      rec.onerror = e => { toast(e.error === 'not-allowed' ? 'Mikrofon izni verilmedi. Tarayıcı ayarlarından izin verin.' : 'Ses anlaşılamadı, tekrar deneyin.', true); };
      rec.onend = () => { mic.classList.remove('on'); rec = null; if (last) show(last); };
      try { rec.start(); } catch { mic.classList.remove('on'); rec = null; }
    };
  }
}

/* ---------------------------------------------------------------- bildirim (ilaç / hastalık / ölüm) */
async function reportPage(kind, animalId) {
  loading('bildirimler');
  const h = await loadHome();
  if (!perm('report')) { shell('bildirimler', `<div class="cf-card">${empty('Rolünüz bildirim göndermeye açık değil. Hekime mesaj yazabilirsiniz.', 'shield')}<p></p><button class="cf-btn" type="button" data-go="#mesaj">Hekime mesaj</button></div>`); return; }
  const list = await loadAnimals();
  kind = h.reportKinds[kind] ? kind : 'hastalik';
  const fixed = animalId ? list.find(a => a.id === animalId) : null;
  const m = shell('bildirimler', `<form class="cf-card cf-form" id="cfRp" novalidate><h2><span class="cf-h2l">${ic('bell')}Hekime bildir</span></h2>
    ${field('Ne oldu?', seg('kind', h.reportKinds, kind))}
    ${fixed ? `<div class="cf-row" style="cursor:default">${avatar(fixed)}<span class="cf-rm"><b>${esc(fixed.tag || fixed.name)}</b><span>${esc(SPECIES[fixed.species] || '')}</span></span></div>` : `${field('Hayvan (küpe)', `<input name="animalTag" list="cfAnList" autocomplete="off" placeholder="İlaç ve ölümde zorunlu">`)}${animalList(list)}`}
    ${field('Ne zaman?', `<input type="datetime-local" name="at" value="${nowLocal()}" max="${nowLocal()}" required>`)}
    <div id="cfIl"><div class="cf-grid2">${field('İlaç / aşı adı', '<input name="product" maxlength="200">')}${field('Doz', '<input name="dose" maxlength="80" placeholder="ör. 10 mL">')}</div>
      <div class="cf-grid2">${field('Uygulama yolu', sel('route', { 'kas içi': 'Kas içi (IM)', 'deri altı': 'Deri altı (SC)', 'damar içi': 'Damar içi (IV)', ağızdan: 'Ağızdan', 'meme içi': 'Meme içi', 'rahim içi': 'Rahim içi', haricen: 'Haricen / dökme' }, ''))}${field('Seri / lot no', '<input name="lot" maxlength="60">')}</div>
      ${field('Uygulayan', `<input name="by" maxlength="120" value="${esc(h.me.name)}">`)}<div class="cf-alert">${ic('alert')}<p>Arınma süresini hekiminiz onaylayınca uygulama ekranında göreceksiniz. O zamana kadar bu hayvanın sütünü ayrı sağın.</p></div></div>
    <div id="cfOl">${field('Ölüm nedeni (tahmini)', sel('reason', h.exitReasons, 'hastalik', null))}</div>
    ${field('Açıklama', '<textarea name="text" maxlength="1000" placeholder="Belirtiler, ateş, iştah, ne gözlediniz?"></textarea>')}
    ${check('urgent', 'Acil — hekim hemen arasın')}
    <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('bell')}Hekime gönder</button>
    <p class="cf-hint">Bildirim hekim onayına düşer; onaylanınca hayvanın kaydına işlenir.</p></form>`);
  const f = m.querySelector('#cfRp');
  const sync = () => { const k = formData(f).kind; f.querySelector('#cfIl').hidden = k !== 'ilac'; f.querySelector('#cfOl').hidden = k !== 'olum'; };
  f.querySelectorAll('[name=kind]').forEach(r => r.onchange = sync); sync();
  f.onsubmit = async ev => {
    ev.preventDefault(); const err = f.querySelector('#cfErr'); err.textContent = '';
    const d = formData(f);
    let an = fixed;
    if (!an && d.animalTag) { an = findAnimal(list, d.animalTag); if (!an) { err.textContent = 'Hayvan bu işletmede bulunamadı.'; return; } }
    if ((d.kind === 'ilac' || d.kind === 'olum') && !an) { err.textContent = 'Hayvanı seçin.'; return; }
    if (d.kind === 'ilac' && !d.product) { err.textContent = 'İlaç / aşı adını yazın.'; return; }
    const body = { op: 'report', kind: d.kind, animal: an?.id || '', at: d.at, text: d.text || '', urgent: !!d.urgent };
    if (d.kind === 'ilac') Object.assign(body, { product: d.product, dose: d.dose || '', route: d.route || '', lot: d.lot || '', by: d.by || '' });
    if (d.kind === 'olum') body.reason = d.reason;
    await busy(f.querySelector('[type=submit]'), async () => {
      try { const r = await send(body, `${h.reportKinds[d.kind]}${an ? ' · ' + (an.tag || '') : ''}`); toast(r.queued ? 'Bağlantı yok: bildirim telefonda bekliyor, bağlantı gelince gönderilecek.' : 'Bildirim hekiminize iletildi.'); HOME._t = 0; location.hash = '#bildirimler'; }
      catch (e) { err.textContent = e.message; }
    });
  };
}
async function reportsPage() {
  loading('bildirimler');
  const h = await loadHome();
  let rows = [];
  try { rows = (await get('reports')).reports || []; } catch (e) { if (!e.offline) throw e; }
  const out = LS.json(K.out, []);
  shell('bildirimler', `<section class="cf-card"><h2><span class="cf-h2l">${ic('bell')}Bildirimler</span>${perm('report') ? `<button class="cf-btn sm" type="button" data-go="#bildir">${ic('plus')}Yeni</button>` : ''}</h2>
      ${perm('report') ? `<div class="cf-quick">${Object.entries(h.reportKinds).map(([k, v]) => `<button type="button" class="cf-q ${k === 'olum' || k === 'hastalik' ? 'red' : k === 'ilac' ? 'amber' : ''}" data-go="#bildir/${k}"><i>${ic(k === 'ilac' ? 'syringe' : k === 'olum' ? 'alert' : k === 'hastalik' ? 'cross' : 'bell')}</i>${esc(v)}</button>`).join('')}</div>` : ''}</section>
    ${out.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('wifi')}Gönderilmeyi bekleyenler</span>${chip(String(out.length), 'warn')}</h2><div class="cf-list">${out.map(o => `<div class="cf-row"><span class="cf-av">${ic('wifi')}</span><span class="cf-rm"><b>${esc(o.label || o.body.op)}</b><span>${esc(fmtDT(o.at.replace('T', ' ')))}</span></span></div>`).join('')}</div><p></p><button class="cf-btn ghost" type="button" id="cfFlush">Şimdi göndermeyi dene</button></section>` : ''}
    <section class="cf-card"><h2><span class="cf-h2l">${ic('list')}İşletmenin bildirimleri</span>${chip(String(rows.length), 'gray')}</h2>${rows.length ? `<div class="cf-list">${rows.map(r => { const s = RSTATUS[r.status] || [r.status, 'gray']; return `<div class="cf-row">${'<span class="cf-av">' + ic(r.kind === 'ilac' ? 'syringe' : r.kind === 'olum' ? 'alert' : 'cross') + '</span>'}<span class="cf-rm"><b>${esc(r.kindLabel)}${r.tag ? ' · ' + esc(r.tag) : ''}</b><span>${esc(fmtDT(r.at))}${r.data?.product ? ' · ' + esc(r.data.product) : ''}${r.data?.text ? ' · ' + esc(r.data.text) : ''}</span>${r.decision_note ? `<span>Hekim notu: ${esc(r.decision_note)}</span>` : ''}<span class="cf-chips" style="margin-top:4px">${chip(s[0], s[1])}</span></span></div>`; }).join('')}</div>` : empty('Henüz bildirim yok.', 'bell')}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('msg')}Hekime mesaj</span></h2><button class="cf-btn ghost" type="button" data-go="#mesaj">${ic('msg')}Mesaj yaz</button></section>`);
  document.getElementById('cfFlush')?.addEventListener('click', async () => { await flush(); render(); });
}
async function msgPage(animalId) {
  loading('bildirimler');
  const h = await loadHome(); const list = await loadAnimals();
  const fixed = animalId ? list.find(a => a.id === animalId) : null;
  const m = shell('bildirimler', `<form class="cf-card cf-form" id="cfMs"><h2><span class="cf-h2l">${ic('msg')}${esc(h.clinic.name || 'Hekime')} mesaj</span></h2>
    ${fixed ? `<div class="cf-row" style="cursor:default">${avatar(fixed)}<span class="cf-rm"><b>${esc(fixed.tag || fixed.name)}</b><span>Mesaj bu hayvanla ilişkilendirilir</span></span></div>` : `${field('Hayvan (isteğe bağlı)', '<input name="animalTag" list="cfAnList" autocomplete="off">')}${animalList(list)}`}
    ${field('Mesajınız', '<textarea name="text" maxlength="1000" required placeholder="Sorunuzu veya bilgiyi yazın"></textarea>')}${check('urgent', 'Acil')}
    <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('msg')}Gönder</button><p class="cf-hint">Hayati acil durumlarda hekiminizi telefonla arayın${h.clinic.phone ? ': ' + esc(h.clinic.phone) : ''}.</p></form>`);
  const f = m.querySelector('#cfMs');
  f.onsubmit = async ev => {
    ev.preventDefault(); const d = formData(f); const err = f.querySelector('#cfErr'); err.textContent = '';
    let an = fixed; if (!an && d.animalTag) { an = findAnimal(list, d.animalTag); if (!an) { err.textContent = 'Hayvan bulunamadı.'; return; } }
    if (!d.text) { err.textContent = 'Mesajı yazın.'; return; }
    await busy(f.querySelector('[type=submit]'), async () => {
      try { const r = await send({ op: 'msg', text: d.text, animal: an?.id || '', urgent: !!d.urgent }, 'Mesaj'); toast(r.queued ? 'Bağlantı yok: mesaj bağlantı gelince gönderilecek.' : 'Mesajınız iletildi.'); f.reset(); }
      catch (e) { err.textContent = e.message; }
    });
  };
}

/* ---------------------------------------------------------------- ağıl sayımı */
async function countPage(id) {
  loading('menu');
  await loadHome();
  if (!perm('count')) return denied();
  if (id) return countRun(id);
  const d = await get('rec.counts');
  const m = shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('scan')}Ağıl sayımı</span></h2><p class="cf-muted cf-small">Küpe veya RFID okuyucuyla (klavye kipinde) hayvanları okutun; eksik ve fazla hayvanlar anında çıkar.</p>
    <form class="cf-form" id="cfCs">${field('Hangi grup?', sel('group', Object.fromEntries(Object.entries(d.groups || {}).map(([g, n]) => [g, `${g || 'Grupsuz'} (${n})`])), '', 'Tüm sürü'))}<button class="cf-btn" type="submit">${ic('scan')}Sayımı başlat</button></form></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Son sayımlar</span></h2>${d.counts.length ? `<div class="cf-list">${d.counts.map(c => `<button type="button" class="cf-row" data-go="#sayim/${esc(c.id)}"><span class="cf-av">${ic('scan')}</span><span class="cf-rm"><b>${esc(c.grp || 'Tüm sürü')} · ${nf(c.seen)}/${nf(c.expected)}</b><span>${esc(fmtDT(c.started_at))} · ${esc(c.author)}</span></span>${chip(c.status === 'acik' ? 'Açık' : 'Bitti', c.status === 'acik' ? 'warn' : '')}</button>`).join('')}</div>` : empty('Henüz sayım yok.', 'scan')}</section>
    ${d.lost?.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('tag')}Küpesi düşenler</span>${chip(String(d.lost.length), 'warn')}</h2><div class="cf-list">${d.lost.map(l => `<button type="button" class="cf-row" data-go="#hayvan/${esc(l.animal_id)}"><span class="cf-av">${ic('tag')}</span><span class="cf-rm"><b>${esc(l.tag || l.name)}</b><span>${esc(fmtD(l.reported_at))} · ${esc(l.reporter)}</span></span>${chip(l.replaced ? 'Yenilendi' : 'Bekliyor', l.replaced ? '' : 'warn')}</button>`).join('')}</div></section>` : ''}`);
  const f = m.querySelector('#cfCs');
  f.onsubmit = async ev => { ev.preventDefault(); await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'rec.count.start', group: formData(f).group || '' }); if (r.existing) toast('Bu grup için açık sayım vardı; kaldığınız yerden devam.'); location.hash = '#sayim/' + r.id; } catch (e) { toast(e.message, true); } }); };
}
async function countRun(id) {
  const v = await get('rec.count', { id });
  const open = v.count.status === 'acik';
  const m = shell('menu', `<button class="cf-back" type="button" data-go="#sayim">${ic('back')}Sayımlar</button>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('scan')}${esc(v.count.grp || 'Tüm sürü')}</span>${chip(open ? 'Sayım açık' : 'Bitti', open ? 'warn' : '')}</h2>
      <p class="cf-title" id="cfCn">${nf(v.found)} / ${nf(v.expected)}</p><div class="cf-meter"><i id="cfCm" style="width:${v.expected ? Math.round(v.found / v.expected * 100) : 0}%"></i></div>
      ${open ? `<p></p><div class="cf-scan"><input id="cfSc" class="cf-f" placeholder="Küpe / RFID okutun veya yazın" autocomplete="off" autocapitalize="characters" enterkeyhint="done" style="border:1.5px solid var(--line);border-radius:14px;background:var(--paper)">
        <div class="cf-btns"><label class="cf-btn ghost">${ic('upload')}Okuyucu dosyası<input type="file" id="cfScF" accept=".txt,.csv,text/plain,text/csv" hidden></label><button class="cf-btn ghost" type="button" id="cfScP">Toplu yapıştır</button></div>
        <div class="cf-feed" id="cfFeed" aria-live="polite"></div><button class="cf-btn" type="button" id="cfFin">${ic('ok')}Sayımı bitir</button></div>` : ''}</section>
    ${!open || v.missing.length < 200 ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('alert')}Görülmeyenler</span>${chip(String(v.missing.length), v.missing.length ? 'bad' : '')}</h2>${v.missing.length ? `<div class="cf-list">${v.missing.map(a => `<div class="cf-row"><span class="cf-av">${ic('herd')}</span><span class="cf-rm"><b>${esc(a.tag || a.name || a.rfid)}</b><span>${esc(a.grp || '')}${a.tagLost ? ' · küpesi düşmüş' : ''}</span></span>${a.tagLost ? chip('Küpe kaybı', 'warn') : `<button class="cf-btn sm ghost" type="button" data-lost="${esc(a.id)}" data-tag="${esc(a.tag || '')}">Küpe düştü</button>`}</div>`).join('')}</div>` : empty('Eksik hayvan yok.', 'ok')}</section>` : ''}
    ${v.extra.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('herd')}Fazla / başka gruptan</span>${chip(String(v.extra.length), 'warn')}</h2><div class="cf-list">${v.extra.map(a => `<div class="cf-row"><span class="cf-av">${ic('herd')}</span><span class="cf-rm"><b>${esc(a.tag)}</b><span>${esc(a.grp || '')}</span></span>${a.otherFarm ? chip('Başka işletme', 'bad') : ''}</div>`).join('')}</div></section>` : ''}
    ${v.unknown.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('tag')}Tanınmayan küpeler</span>${chip(String(v.unknown.length), 'bad')}</h2><p class="cf-small" style="word-break:break-all">${v.unknown.map(esc).join(', ')}</p></section>` : ''}`);
  m.querySelectorAll('[data-lost]').forEach(b => b.onclick = () => lostSheet({ id: b.dataset.lost, tag: b.dataset.tag }));
  if (!open) return;
  const inp = m.querySelector('#cfSc'); inp.focus();
  const feed = m.querySelector('#cfFeed');
  const push = async codes => {
    codes = codes.map(c => String(c).trim()).filter(Boolean); if (!codes.length) return;
    try {
      for (let i = 0; i < codes.length; i += 2000) {
        const r = await send({ op: 'rec.count.scan', id, codes: codes.slice(i, i + 2000) });
        for (const x of r.results.slice(-40)) { const el = document.createElement('div'); el.className = x.result; el.innerHTML = `<b>${esc(x.tag || x.code)}</b><span>${esc(SCAN[x.result] || x.result)}${x.group ? ' · ' + esc(x.group) : ''}</span>`; feed.prepend(el); }
        while (feed.children.length > 60) feed.lastElementChild.remove();
        m.querySelector('#cfCn').textContent = `${nf(r.seen)} / ${nf(r.expected)}`; m.querySelector('#cfCm').style.width = `${r.expected ? Math.round(r.seen / r.expected * 100) : 0}%`;
        if (r.results.some(x => x.result !== 'tamam' && x.result !== 'tekrar') && navigator.vibrate) navigator.vibrate(180);
      }
    } catch (e) { toast(e.message, true); }
  };
  inp.onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); const c = inp.value; inp.value = ''; push([c]); } };
  m.querySelector('#cfScF').onchange = async e => { const f = e.target.files?.[0]; if (!f) return; if (f.size > 2e6) return toast('Dosya çok büyük (en çok 2 MB).', true); const t = await f.text(); push(t.split(/[\r\n,;\t]+/)); e.target.value = ''; };
  m.querySelector('#cfScP').onclick = () => {
    const d = sheet('Toplu küpe listesi', `<form class="cf-form">${field('Her satıra bir küpe / RFID', '<textarea name="codes" rows="8" required></textarea>')}<button class="cf-btn" type="submit">Okut</button></form>`);
    d.querySelector('form').onsubmit = ev => { ev.preventDefault(); const t = d.querySelector('textarea').value; d.close(); push(t.split(/[\r\n,;\t]+/)); };
  };
  m.querySelector('#cfFin').onclick = async () => { if (!await confirmSheet('Sayım bitirilsin mi?', 'Bitir')) return; try { await send({ op: 'rec.count.finish', id }); toast('Sayım bitti.'); countRun(id); } catch (e) { toast(e.message, true); } };
}

/* ---------------------------------------------------------------- yem, tank, hesap, rasyon, mera */
function denied() { shell('menu', `<div class="cf-card">${empty('Bu bölüm için yetkiniz yok. Veteriner hekiminizden yetki isteyin.', 'shield')}</div>`); }
async function feedPage() {
  loading('menu'); await loadHome(); if (!perm('feed')) return denied();
  const d = await get('feed.stock');
  const feeds = Object.fromEntries((d.feeds ? Object.values(d.feeds) : []).filter(f => !f.archived).map(f => [f.id, f.name]));
  const max = Math.max(1, ...(d.stock || d.rows || []).map(s => Math.max(0, s.balance)));
  const stock = d.stock || d.rows || [];
  const m = shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('sack')}Yem deposu</span></h2>${stock.length ? `<div class="cf-bars">${stock.map(s => `<div class="cf-bar ${esc(s.level)}"><span>${esc(s.name)}</span><i><em style="width:${Math.round(Math.max(0, s.balance) / max * 100)}%"></em></i><b>${nf(s.balance)} kg${s.daysLeft !== null && s.daysLeft !== undefined ? ` · ${nf(s.daysLeft)} gün` : ''}</b></div>`).join('')}</div>
      ${stock.some(s => s.level === 'kritik' || s.level === 'eksik') ? `<p></p><div class="cf-alert bad">${ic('alert')}<p>Bazı yemler bir haftadan az yetecek. Sipariş verin.</p></div>` : ''}` : empty('Henüz yem hareketi yok. İlk alımı aşağıdan girin.', 'sack')}</section>
    <form class="cf-card cf-form" id="cfFd"><h2><span class="cf-h2l">${ic('plus')}Yem hareketi</span></h2>${field('Hareket', seg('kind', { alim: 'Alım', tuketim: 'Tüketim', zayi: 'Zayi', sayim: 'Sayım' }, 'tuketim'))}
      ${field('Yem', sel('feed', feeds, ''))}<div class="cf-grid2">${field('Miktar (kg)', '<input type="number" name="kg" step="0.1" min="0" inputmode="decimal" required>', 'Sayımda depodaki gerçek miktarı yazın.')}${field('Tarih', `<input type="date" name="day" value="${today()}" max="${today()}" required>`)}</div>
      <div id="cfBuy" class="cf-grid2">${field('Tutar (₺)', '<input type="number" name="amount" step="0.01" min="0" inputmode="decimal">')}${field('Tedarikçi', '<input name="supplier" maxlength="120">')}</div>${field('Not', '<input name="note" maxlength="300">')}
      <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Kaydet</button></form>
    ${(d.moves || []).length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Son hareketler</span></h2><div class="cf-list">${d.moves.filter(x => !+x.voided).slice(0, 20).map(x => `<div class="cf-row"><span class="cf-av">${ic('sack')}</span><span class="cf-rm"><b>${esc(x.name)} · ${nf(x.kg)} kg</b><span>${esc(fmtD(x.day))} · ${esc({ alim: 'Alım', tuketim: 'Tüketim', zayi: 'Zayi', sayim: 'Sayım farkı', rasyon: 'Rasyon' }[x.kind] || x.kind)} · ${esc(x.author || '')}</span></span></div>`).join('')}</div></section>` : ''}`);
  const f = m.querySelector('#cfFd');
  const sync = () => { f.querySelector('#cfBuy').hidden = formData(f).kind !== 'alim'; }; f.querySelectorAll('[name=kind]').forEach(r => r.onchange = sync); sync();
  f.onsubmit = async ev => {
    ev.preventDefault(); const d2 = formData(f); const err = f.querySelector('#cfErr'); err.textContent = '';
    if (!d2.feed) { err.textContent = 'Yemi seçin.'; return; }
    await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'feed.move', ...d2 }, `Yem · ${feeds[d2.feed] || ''}`); toast(r.queued ? 'Bağlantı yok: kayıt bekliyor.' : 'Yem hareketi kaydedildi.'); feedPage(); } catch (e) { err.textContent = e.message; } });
  };
}
async function tankPage() {
  loading('menu'); await loadHome(); if (!perm('tank')) return denied();
  const m = shell('menu', `<form class="cf-card cf-form" id="cfTk"><h2><span class="cf-h2l">${ic('milk')}Tank sütü</span></h2><div class="cf-grid2">${field('Tarih', `<input type="date" name="day" value="${today()}" max="${today()}" required>`)}${field('Sağım', sel('session', { sabah: 'Sabah', oglen: 'Öğle', aksam: 'Akşam', gun: 'Günlük toplam' }, 'sabah', null))}</div>
    ${field('Tanka giren süt (litre)', '<input type="number" name="liters" step="0.1" min="0" inputmode="decimal" required>')}<div class="cf-grid2">${field('Yağ (%)', '<input type="number" name="fat" step="0.01" min="0" max="15" inputmode="decimal">')}${field('Protein (%)', '<input type="number" name="protein" step="0.01" min="0" max="10" inputmode="decimal">')}</div>
    ${field('Somatik hücre (hücre/mL)', '<input type="number" name="scc" step="1000" min="0" inputmode="numeric">', 'Mandıra analiz fişinden')}${field('Kaynak', seg('source', { manuel: 'Ölçüm', cihaz: 'Sayaç', mandira: 'Mandıra fişi' }, 'manuel'))}
    <div class="cf-alert">${ic('alert')}<p>Arınmadaki hayvanların sütü tanka katılmaz.</p></div><p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Kaydet</button></form>`);
  const f = m.querySelector('#cfTk');
  f.onsubmit = async ev => { ev.preventDefault(); const err = f.querySelector('#cfErr'); err.textContent = ''; await busy(f.querySelector('[type=submit]'), async () => { try { await send({ op: 'tank', ...formData(f) }); toast('Tank sütü kaydedildi.'); f.reset(); f.elements.day.value = today(); } catch (e) { err.textContent = e.message; } }); };
}
async function finPage() {
  loading('menu'); await loadHome(); if (!perm('finance')) return denied();
  const d = await get('fin.ledger');
  const mx = Math.max(1, ...d.months.map(x => Math.max(x.gelir, x.gider)));
  const m = shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('coin')}Çiftlik hesabı</span>${chip(`${fmtD(d.from)} – ${fmtD(d.to)}`, 'gray')}</h2>
      <div class="cf-kpis"><div class="cf-kpi ok"><b>${money(d.income)}</b><span>Gelir</span></div><div class="cf-kpi bad"><b>${money(d.expense)}</b><span>Gider</span></div><div class="cf-kpi ${d.net >= 0 ? 'ok' : 'bad'}"><b>${money(d.net)}</b><span>Net</span></div><div class="cf-kpi"><b>${d.kpi.costPerLiter !== null ? money(d.kpi.costPerLiter) : '—'}</b><span>Litre başı maliyet</span></div></div>
      ${d.months.length ? `<p></p><svg class="cf-chart" viewBox="0 0 320 120" role="img" aria-label="Aylık gelir ve gider">${d.months.map((x, i) => { const w = 300 / d.months.length; const hg = 90 * x.gelir / mx, hx = 90 * x.gider / mx; return `<rect class="br" x="${(10 + i * w).toFixed(1)}" y="${(100 - hg).toFixed(1)}" width="${(w / 2 - 2).toFixed(1)}" height="${hg.toFixed(1)}" rx="2"><title>${esc(x.month)} gelir ${money(x.gelir)}</title></rect><rect class="br neg" x="${(10 + i * w + w / 2).toFixed(1)}" y="${(100 - hx).toFixed(1)}" width="${(w / 2 - 2).toFixed(1)}" height="${hx.toFixed(1)}" rx="2"><title>${esc(x.month)} gider ${money(x.gider)}</title></rect><text x="${(10 + i * w).toFixed(1)}" y="114">${esc(x.month.slice(5))}</text>`; }).join('')}</svg><p class="cf-hint">Yeşil gelir, kırmızı gider.</p>` : ''}
      <p class="cf-hint">${esc(d.separate)}</p></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('chart')}Kalemler</span></h2>${d.cats.length ? `<div class="cf-bars">${d.cats.map(c => `<div class="cf-bar ${c.kind === 'gider' ? 'az' : ''}"><span>${esc(c.label)}</span><i><em style="width:${Math.round(c.amount / Math.max(1, d.cats[0].amount) * 100)}%"></em></i><b>${money(c.amount)}</b></div>`).join('')}</div>` : empty('Kayıt yok.', 'coin')}</section>
    <form class="cf-card cf-form" id="cfFn"><h2><span class="cf-h2l">${ic('plus')}Gelir / gider ekle</span></h2>${field('Tür', seg('kind', { gider: 'Gider', gelir: 'Gelir' }, 'gider'))}<div id="cfCat"></div>
      <div class="cf-grid2">${field('Tutar (₺)', '<input type="number" name="amount" step="0.01" min="0.01" inputmode="decimal" required>')}${field('Tarih', `<input type="date" name="day" value="${today()}" required>`)}</div>
      <div class="cf-grid2">${field('Miktar', '<input type="number" name="qty" step="0.01" min="0" inputmode="decimal">')}${field('Birim', '<input name="unit" maxlength="12" placeholder="L, kg, baş">')}</div>${field('Açıklama', '<input name="note" maxlength="300">')}
      <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Kaydet</button></form>
    ${d.rows.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Son kayıtlar</span></h2><div class="cf-list">${d.rows.filter(r => !+r.voided).slice(0, 25).map(r => `<div class="cf-row"><span class="cf-av">${ic('coin')}</span><span class="cf-rm"><b>${esc((r.kind === 'gelir' ? d.income_cats : d.expense_cats)[r.cat] || r.cat)} · ${money(r.amount)}</b><span>${esc(fmtD(r.day))}${r.note ? ' · ' + esc(r.note) : ''}</span></span>${chip(r.kind === 'gelir' ? 'Gelir' : 'Gider', r.kind === 'gelir' ? '' : 'bad')}</div>`).join('')}</div></section>` : ''}`);
  const f = m.querySelector('#cfFn');
  const sync = () => { f.querySelector('#cfCat').innerHTML = field('Kalem', sel('cat', formData(f).kind === 'gelir' ? d.income_cats : d.expense_cats, '')); };
  f.querySelectorAll('[name=kind]').forEach(r => r.onchange = sync); sync();
  f.onsubmit = async ev => {
    ev.preventDefault(); const v = formData(f); const err = f.querySelector('#cfErr'); err.textContent = '';
    if (!v.cat) { err.textContent = 'Kalemi seçin.'; return; }
    await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'fin.save', ...v }, `${v.kind === 'gelir' ? 'Gelir' : 'Gider'} · ${v.amount} ₺`); toast(r.queued ? 'Bağlantı yok: kayıt bekliyor.' : 'Kaydedildi.'); finPage(); } catch (e) { err.textContent = e.message; } });
  };
}
async function rationPage(id) {
  loading('menu'); await loadHome(); if (!perm('ration')) return denied();
  if (id) return rationOne(id);
  const d = await get('ration.list');
  shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('leaf')}Rasyonlar</span></h2><div class="cf-alert info">${ic('shield')}<p>${esc(d.note || 'Rasyonun son kararı hekim / zooteknisttedir.')}</p></div><p></p>
    ${d.rations.length ? `<div class="cf-list">${d.rations.map(r => `<button type="button" class="cf-row cf-wrap" data-go="#rasyon/${esc(r.id)}"><span class="cf-av">${ic('leaf')}</span><span class="cf-rm"><b>${esc(r.name)}</b><span>${esc([r.grp, (d.stages || {})[r.stage] || r.stage, r.head ? `${r.head} baş` : ''].filter(Boolean).join(' · '))}${+r.cost_head ? ` · <bdi>baş/gün ${money(r.cost_head)}</bdi>` : ''}</span></span>${chip(r.status === 'aktif' ? 'Uygulanıyor' : 'Taslak', r.status === 'aktif' ? '' : 'gray')}</button>`).join('')}</div>` : empty('Henüz rasyon hazırlanmadı. Hekiminiz veya zooteknistiniz hazırlayınca burada görünür.', 'leaf')}</section>`);
}
async function rationOne(id) {
  const d = await get('ration.one', { id });
  const r = d.ration; const mx = d.mixing || { rows: [], head: 1, total: 0 };
  const kind = { kaba: 'Kaba yem', kesif: 'Kesif yem', mineral: 'Mineral / vitamin', yan: 'Yan ürün' };
  shell('menu', `<button class="cf-back" type="button" data-go="#rasyon">${ic('back')}Rasyonlar</button><section class="cf-card">
      <p class="cf-title" style="margin:0 0 4px">${esc(r.name)}</p>
      <div class="cf-chips">${chip(r.status === 'aktif' ? 'Uygulanıyor' : 'Taslak', r.status === 'aktif' ? '' : 'gray')}${r.grp ? chip(r.grp, 'gray') : ''}${chip((d.stages || {})[r.stage] || r.stage, 'info')}</div>
      <div class="cf-kpis" style="margin-top:12px"><div class="cf-kpi"><b>${nf(mx.head)}</b><span>Baş</span></div><div class="cf-kpi"><b>${nf(mx.total)} kg</b><span>Günlük karışım</span></div>${r.dmi ? `<div class="cf-kpi"><b>${nf(r.dmi)} kg</b><span>Baş başına kuru madde</span></div>` : ''}${+r.cost_head ? `<div class="cf-kpi"><b>${money(r.cost_head)}</b><span>Baş başına günlük maliyet</span></div>` : ''}</div>
      <p class="cf-muted cf-small">${esc(r.author || '')} · ${esc(fmtDT(r.updated_at))}</p></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('list')}Baş başına günlük (yaş yem)</span></h2>
      ${(d.lines || []).length ? `<div class="cf-list">${d.lines.map(l => `<div class="cf-row cf-wrap"><span class="cf-av">${ic('sack')}</span><span class="cf-rm"><b>${esc(l.name)}</b><span>${esc(kind[l.kind] || l.kind)}</span></span><b>${nf(l.kg)} kg</b></div>`).join('')}</div>` : empty('Bu rasyonda yem satırı yok.', 'sack')}</section>
    ${mx.rows.length ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('scan')}Karma makinesi sırası · ${nf(mx.head)} baş</span></h2>
      <p class="cf-muted cf-small" style="margin-top:0">Yemleri bu sırayla ekleyin. Kantar göstergesi "Kantarda" değerine gelince bir sonrakine geçin.</p>
      <ol class="cf-mix">${mx.rows.map(x => `<li><span><b>${esc(x.name)}</b><small>${nf(x.perHead)} kg × ${nf(mx.head)} baş</small></span><span><b>${nf(x.total)} kg</b><small>Kantarda ${nf(x.cumulative)} kg</small></span></li>`).join('')}</ol></section>` : ''}
    <div class="cf-alert info">${ic('shield')}<p>${esc(d.note || '')}</p></div>`);
}
async function pasturePage() {
  loading('menu'); await loadHome(); if (!perm('feed')) return denied();
  const d = await get('rec.pasture');
  const rows = d.pastures || d.rows || [];
  const free = Object.fromEntries(rows.filter(p => !p.active).map(p => [p.id, `${p.name}${p.ready ? ' · hazır' : p.rested !== null && p.rested !== undefined ? ` · ${p.rested} gün dinlendi` : ''}`]));
  const m = shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('grass')}Meralar</span></h2>${rows.length ? `<div class="cf-list">${rows.map(p => `<div class="cf-row cf-wrap"><span class="cf-av">${ic('grass')}</span><span class="cf-rm"><b>${esc(p.name)} · ${nf(p.area_ha)} ha</b><span>${p.active ? `Otlatılıyor: ${esc(p.active.grp || 'tüm sürü')} · ${nf(p.active.head)} baş · ${nf(p.active.days)}. gün${p.active.maxDays ? ` / en çok ${nf(p.active.maxDays)}` : ''}` : p.ready ? 'Dinlendi, kullanıma hazır' : `Dinleniyor · ${nf(p.rested)} / ${nf(p.rest_days)} gün`}</span></span>
      ${p.active ? (p.active.over ? chip('Süre aşıldı', 'bad') : '') + `<button class="cf-btn sm ghost" type="button" data-end="${esc(p.active.id)}">Çıkar</button>` : chip(p.ready ? 'Hazır' : 'Dinleniyor', p.ready ? '' : 'warn')}</div>`).join('')}</div>` : empty('Henüz mera tanımlanmadı. Hekiminiz mera haritasını çizince burada görünür.', 'grass')}</section>
    ${Object.keys(free).length ? `<form class="cf-card cf-form" id="cfGz"><h2><span class="cf-h2l">${ic('plus')}Sürüyü meraya çıkar</span></h2>${field('Mera', sel('pasture', free, ''))}${field('Grup', sel('group', Object.fromEntries(Object.entries(d.groups || {}).map(([g, n]) => [g, `${g || 'Grupsuz'} (${n})`])), '', 'Tüm sürü'))}
      <div class="cf-grid2">${field('Baş sayısı', '<input type="number" name="head" min="1" max="100000" inputmode="numeric">', 'Boş bırakırsanız gruptaki hayvan sayısı alınır.')}${field('Başlangıç', `<input type="date" name="start" value="${today()}">`)}</div><p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Başlat</button></form>` : ''}`);
  m.querySelectorAll('[data-end]').forEach(b => b.onclick = async () => { if (!await confirmSheet('Sürü meradan çıkarılsın mı?', 'Çıkar')) return; try { await send({ op: 'rec.graze.end', id: b.dataset.end, end: today() }); toast('Otlatma bitti.'); pasturePage(); } catch (e) { toast(e.message, true); } });
  const f = m.querySelector('#cfGz');
  if (f) f.onsubmit = async ev => { ev.preventDefault(); const v = formData(f); const err = f.querySelector('#cfErr'); if (!v.pasture) { err.textContent = 'Merayı seçin.'; return; } await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'rec.graze.start', ...v }); toast(r.plannedEnd ? `Otlatma başladı · önerilen bitiş ${fmtD(r.plannedEnd)}` : 'Otlatma başladı.'); pasturePage(); } catch (e) { err.textContent = e.message; } }); };
}

/* ---------------------------------------------------------------- hayvan ekleme ve toplu aktarım */
async function addPage() {
  loading('menu'); const h = await loadHome(); if (!perm('animal')) return denied();
  const list = await loadAnimals();
  const m = shell('menu', `<form class="cf-card cf-form" id="cfAd"><h2><span class="cf-h2l">${ic('tag')}Hayvan ekle</span>${perm('import') ? `<button class="cf-btn sm ghost" type="button" data-go="#aktar">${ic('upload')}Toplu aktar</button>` : ''}</h2>
    <div class="cf-grid2">${field('Küpe no', '<input name="tag" maxlength="40" autocapitalize="characters" autocomplete="off" required placeholder="TR…">')}${field('RFID (varsa)', '<input name="rfid" maxlength="40" inputmode="numeric" autocomplete="off">')}</div>
    <div class="cf-grid2">${field('Tür', sel('species', h.species || SPECIES, Object.keys(h.species || SPECIES)[h.farm.kind === 'koyun' ? 2 : h.farm.kind === 'keci' ? 3 : 0], null))}${field('Cinsiyet', seg('sex', { D: 'Dişi', E: 'Erkek' }, 'D'))}</div>
    <div class="cf-grid2">${field('Irk', '<input name="breed" maxlength="80" placeholder="Holstein, Simental, Merinos…">')}${field('Doğum tarihi', `<input type="date" name="birth" max="${today()}">`)}</div>
    <div class="cf-grid2">${field('Grup / bölme', `<input name="group" maxlength="80" list="cfGroups">`)}<datalist id="cfGroups">${(h.groups || []).map(g => `<option value="${esc(g)}">`).join('')}</datalist>${field('Adı (isteğe bağlı)', '<input name="name" maxlength="80">')}</div>
    <div class="cf-grid2">${field('Anası (küpe)', '<input name="damTag" list="cfAnList" autocomplete="off">')}${animalList(list, a => a.sex === 'D')}${field('Babası', '<input name="sire" maxlength="120">')}</div>
    ${field('Nereden geldi?', seg('source', { kayit: 'Mevcut', satinalma: 'Satın alındı', dogum: 'Çiftlikte doğdu' }, 'kayit'))}${field('Not', '<textarea name="notes" maxlength="500"></textarea>')}
    <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">${ic('ok')}Kaydet</button></form>`);
  const f = m.querySelector('#cfAd');
  f.onsubmit = async ev => {
    ev.preventDefault(); const v = formData(f); const err = f.querySelector('#cfErr'); err.textContent = '';
    if (v.damTag) { const dm = findAnimal(list, v.damTag); if (!dm) { err.textContent = 'Ana bu işletmede bulunamadı.'; return; } v.dam = dm.id; }
    delete v.damTag;
    await busy(f.querySelector('[type=submit]'), async () => { try { const r = await send({ op: 'animal.add', ...v }); ANIMALS = null; toast('Hayvan eklendi.'); location.hash = '#hayvan/' + r.id; } catch (e) { err.textContent = e.message; } });
  };
}
const COLS = { tag: /^(k[üu]pe|kulak|tag|hayvan ?no|k[üu]pe ?no)/, rfid: /^(rfid|elektronik|[çc]ip)/, species: /^(t[üu]r|species|cins$)/, sex: /^(cinsiyet|sex|c\.)/, birth: /^(do[ğg]um|birth|d\.? ?tar)/, breed: /^([ıi]rk|breed)/, group: /^(grup|b[öo]lme|group|padok)/, name: /^(ad|isim|name)/, color: /^(renk|color)/, dam: /^(ana|anne|dam)/, sire: /^(baba|bo[ğg]a|sire)/, notes: /^(not|a[çc][ıi]klama)/ };
function parseTable(text) {
  const lines = text.replace(/^﻿/, '').split(/\r?\n/).filter(l => l.trim());
  if (lines.length < 2) return { rows: [], cols: [] };
  const sep = ['\t', ';', ','].map(s => [s, lines[0].split(s).length]).sort((a, b) => b[1] - a[1])[0][0];
  const cells = l => { const out = []; let cur = '', q = false; for (const ch of l) { if (ch === '"') q = !q; else if (ch === sep && !q) { out.push(cur); cur = ''; } else cur += ch; } out.push(cur); return out.map(x => x.trim()); };
  const head = cells(lines[0]).map(x => x.toLocaleLowerCase('tr'));
  const map = head.map(hd => Object.keys(COLS).find(k => COLS[k].test(hd)) || null);
  const dt = v => { const m = v.match(/^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$/); return m ? `${m[3]}-${pad(m[2])}-${pad(m[1])}` : v; };
  const rows = lines.slice(1, 2001).map(l => { const c = cells(l); const o = {}; map.forEach((k, i) => { if (k && c[i]) o[k] = k === 'birth' ? dt(c[i]) : c[i]; }); return o; }).filter(o => Object.keys(o).length);
  return { rows, cols: map.filter(Boolean) };
}
async function importPage() {
  loading('menu'); await loadHome(); if (!perm('import')) return denied();
  const m = shell('menu', `<section class="cf-card cf-form"><h2><span class="cf-h2l">${ic('upload')}Toplu hayvan aktarımı</span></h2>
    <p class="cf-muted cf-small">Excel'de sütunları seçip kopyalayın ve aşağıya yapıştırın ya da CSV dosyası seçin. İlk satır başlık olmalı: <b>Küpe, RFID, Tür, Cinsiyet, Doğum, Irk, Grup, Ad, Ana, Baba</b><br><span>En çok 2000 satır.</span></p>
    <label class="cf-btn ghost">${ic('upload')}CSV dosyası seç<input type="file" id="cfImF" accept=".csv,.txt,text/csv,text/plain" hidden></label>
    ${field('Veya yapıştırın', '<textarea id="cfImT" rows="7" placeholder="Küpe\tTür\tCinsiyet\tDoğum…"></textarea>')}
    ${check('allowBadTag', 'Biçimi resmî küpe biçimine uymayan küpeleri de al')}
    <div class="cf-btns"><button class="cf-btn ghost" type="button" id="cfImC">Kontrol et</button><button class="cf-btn" type="button" id="cfImA" disabled>${ic('ok')}Aktar</button></div><div id="cfImR"></div></section>`);
  let rows = [];
  const report = (r, dry) => {
    m.querySelector('#cfImR').innerHTML = `<p></p><div class="cf-alert ${r.problemCount ? '' : 'ok'}">${ic(r.problemCount ? 'alert' : 'ok')}<p>${dry ? `${nf(r.ready)} satır eklenmeye hazır` : `${nf(r.added)} hayvan eklendi`}${r.existing ? `, ${nf(r.existing)} zaten kayıtlı` : ''}${r.problemCount ? `, ${nf(r.problemCount)} satırda sorun var` : ''}.</p></div>
      ${(r.problems || []).length ? `<div class="cf-list" style="margin-top:8px">${r.problems.slice(0, 50).map(p => `<div class="cf-row"><span class="cf-av">${nf(p.row)}</span><span class="cf-rm"><b>${esc(p.msg)}</b></span></div>`).join('')}</div>` : ''}`;
  };
  const check2 = async () => {
    const t = parseTable(m.querySelector('#cfImT').value); rows = t.rows;
    if (!rows.length || !t.cols.includes('tag')) { m.querySelector('#cfImR').innerHTML = `<p></p><div class="cf-alert bad">${ic('alert')}<p>Başlık satırında "Küpe" sütunu bulunamadı veya veri yok.</p></div>`; m.querySelector('#cfImA').disabled = true; return; }
    try { const r = await send({ op: 'import.animals', rows, dry: true, allowBadTag: m.querySelector('[name=allowBadTag]').checked }); report(r, true); m.querySelector('#cfImA').disabled = !r.ready; } catch (e) { toast(e.message, true); }
  };
  m.querySelector('#cfImF').onchange = async e => { const f = e.target.files?.[0]; if (!f) return; if (f.size > 1.2e6) return toast('Dosya çok büyük; 2000 satırlık parçalara bölün.', true); m.querySelector('#cfImT').value = await f.text(); check2(); };
  m.querySelector('#cfImC').onclick = check2;
  m.querySelector('[name=allowBadTag]').onchange = () => { m.querySelector('#cfImA').disabled = true; };
  m.querySelector('#cfImA').onclick = async ev => { await busy(ev.currentTarget, async () => { try { const r = await send({ op: 'import.animals', rows, allowBadTag: m.querySelector('[name=allowBadTag]').checked }); report(r, false); ANIMALS = null; m.querySelector('#cfImA').disabled = true; } catch (e) { toast(e.message, true); } }); };
}

/* ---------------------------------------------------------------- menü ve ayarlar */
async function menuPage() {
  loading('menu'); const h = await loadHome();
  const items = [['#hayvanlar', 'herd', 'Hayvanlar', 1], ['#kayit', 'plus', 'Kayıt gir', (h.me.perms.events || []).length], ['#ses', 'mic', 'Sesle kayıt', 1], ['#bildirimler', 'bell', 'Bildirimler', 1], ['#mesaj', 'msg', 'Hekime mesaj', 1],
    ['#sayim', 'scan', 'Ağıl sayımı', perm('count')], ['#tank', 'milk', 'Tank sütü', perm('tank')], ['#yem', 'sack', 'Yem deposu', perm('feed')], ['#mera', 'grass', 'Mera', perm('feed')], ['#rasyon', 'leaf', 'Rasyon', perm('ration')],
    ['#hesap', 'coin', 'Çiftlik hesabı', perm('finance')], ['#ekle', 'tag', 'Hayvan ekle', perm('animal')], ['#aktar', 'upload', 'Toplu aktarım', perm('import')], ['#ayarlar', 'gear', 'Ayarlar', 1]].filter(x => x[3]);
  shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('menu')}Menü</span></h2><div class="cf-menu">${items.map(([href, i, t]) => `<button type="button" class="cf-q" data-go="${href}"><i>${ic(i)}</i>${esc(t)}</button>`).join('')}</div></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('shield')}Rolünüz: ${esc(h.me.roleLabel)}</span></h2><p class="cf-muted cf-small" style="margin:0">Görebildiğiniz bölümleri veteriner hekiminiz belirler. Daha fazla yetki için hekiminizle görüşün.</p></section>`);
}
async function settingsPage() {
  loading('menu'); const h = await loadHome();
  const th = LS.get(K.theme) || 'auto';
  const m = shell('menu', `<section class="cf-card"><h2><span class="cf-h2l">${ic('user')}${esc(h.me.name)}</span>${chip(h.me.roleLabel)}</h2><p class="cf-muted cf-small" style="margin:0">${esc(h.farm.name)} · ${esc(h.clinic.name)}</p></section>
    <section class="cf-card cf-form"><h2><span class="cf-h2l">${ic('bell')}Günlük SMS özeti</span></h2>${check('notify', 'Doğum, tedavi dozu ve arınma bitişlerini her sabah SMS ile gönder', h.me.notify)}<p class="cf-hint">Günde en çok bir SMS. Saat 07.00–20.00 arası.</p></section>
    <section class="cf-card cf-form"><h2><span class="cf-h2l">${ic('gear')}Görünüm</span></h2>${seg('theme', { auto: 'Telefona göre', light: 'Açık', dark: 'Koyu' }, th)}</section>
    <form class="cf-card cf-form" id="cfPin"><h2><span class="cf-h2l">${ic('shield')}PIN değiştir</span></h2>${field('Mevcut PIN', '<input name="old" type="password" inputmode="numeric" maxlength="6" autocomplete="current-password" required>')}
      <div class="cf-grid2">${field('Yeni PIN', '<input name="pin" type="password" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="new-password" required>')}${field('Yeni PIN tekrar', '<input name="pin2" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password" required>')}</div>
      <p class="cf-err" id="cfErr"></p><button class="cf-btn" type="submit">PIN'i değiştir</button><p class="cf-hint">PIN değişince diğer telefonlardaki oturumlar kapanır.</p></form>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('wifi')}Bekleyen kayıtlar</span>${chip(String(LS.json(K.out, []).length), 'gray')}</h2><button class="cf-btn ghost" type="button" id="cfFl">Şimdi gönder</button></section>
    <button class="cf-btn red" type="button" id="cfOut">${ic('out')}Bu telefondan çıkış yap</button><p class="cf-foot">VetZimo Çiftlik · ${esc(devLabel())}</p>`);
  m.querySelector('[name=notify]').onchange = async e => { try { await send({ op: 'notify', on: e.target.checked }); HOME._t = 0; toast(e.target.checked ? 'Günlük SMS açıldı.' : 'Günlük SMS kapatıldı.'); } catch (er) { e.target.checked = !e.target.checked; toast(er.message, true); } };
  m.querySelectorAll('[name=theme]').forEach(r => r.onchange = () => { LS.set(K.theme, r.value === 'auto' ? null : r.value); applyTheme(); });
  m.querySelector('#cfFl').onclick = async () => { await flush(); settingsPage(); };
  const f = m.querySelector('#cfPin');
  f.onsubmit = async ev => { ev.preventDefault(); const v = formData(f); const err = f.querySelector('#cfErr'); err.textContent = ''; if (v.pin !== v.pin2) { err.textContent = 'Yeni PIN\'ler aynı değil.'; return; } await busy(f.querySelector('[type=submit]'), async () => { try { await send({ op: 'pin', old: v.old, pin: v.pin }); f.reset(); toast('PIN değiştirildi.'); } catch (e) { err.textContent = e.message; } }); };
  m.querySelector('#cfOut').onclick = async () => {
    const n = LS.json(K.out, []).length;
    if (!await confirmSheet(n ? `${n} kayıt henüz gönderilmedi. Çıkarsanız silinir. Yine de çıkılsın mı?` : 'Bu telefondan çıkış yapılsın mı?', 'Çıkış yap')) return;
    try { await api('POST', {}, { op: 'logout' }); } catch { /* çevrim dışı: yerelde kapat */ }
    clearLocal(); HOME = null; ANIMALS = null; location.hash = '#giris'; render();
  };
}

/* ---------------------------------------------------------------- yönlendirme */
async function render() {
  const raw = location.hash.slice(1);
  if (raw.startsWith('d=')) { INVITE = raw.slice(2).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64); history.replaceState(null, '', location.pathname + '#davet'); }
  if (INVITE) return invitePage();
  if (!session()) return loginPage();
  const [r, a, b] = raw.split('/').map(decodeURIComponent);
  const routes = {
    ana: homePage, hayvanlar: animalsPage, hayvan: () => animalPage(a), kayit: () => eventPage(a, b), ses: voicePage, bildir: () => reportPage(a, b), bildirimler: reportsPage, mesaj: () => msgPage(a),
    sayim: () => countPage(a), yem: feedPage, tank: tankPage, hesap: finPage, rasyon: () => rationPage(a), mera: pasturePage, ekle: addPage, aktar: importPage, menu: menuPage, ayarlar: settingsPage,
  };
  const fn = routes[r] || homePage;
  try { await fn(); scrollTo(0, 0); }
  catch (e) {
    if (e.status === 401) return;
    fail(r || 'ana', e);
  }
  flush();
}
addEventListener('hashchange', render);
render();
