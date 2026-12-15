// VetZimo belge doğrulama: kod yalnız # kısmında taşınır (sunucu günlüğüne ve yönlendirene gitmez); sayfa oturumsuz çalışır.
const root = document.getElementById('bdRoot');
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const P = {
  ok: 'M20 6 9 17l-5-5', x: 'M18 6 6 18M6 6l12 12', clock: 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0',
  shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z', tag: 'M20 12l-8 8-9-9V3h8zM7.5 7.5h.01', syringe: 'M18 2l4 4M15 5l4 4M10 10l4 4M4 20l5-5M14 6l-9 9 4 4 9-9z',
  flask: 'M9 3h6M10 3v6l-5 9a2 2 0 0 0 2 3h10a2 2 0 0 0 2-3l-5-9V3', heart: 'M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8z',
  search: 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3', home: 'M3 11l9-8 9 8v10H5V11', phone: 'M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z',
};
const ic = n => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${P[n]}"/></svg>`;
const fmtD = s => { const m = String(s || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${m[3]}.${m[2]}.${m[1]}` : (s ? String(s) : '—'); };
const fmtDT = s => { const m = String(s || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}.${m[2]}.${m[1]} ${m[4]}:${m[5]}` : fmtD(s); };
const nf = v => new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 2 }).format(+v || 0);

function header() {
  return `<header class="cf-top"><div class="cf-top-in"><span class="cf-logo">${ic('shield')}</span><div class="cf-tt"><h1>Belge doğrulama</h1><small>VetZimo · veteriner hekim sağlık beyanı</small></div></div></header>`;
}
function shell(body) { root.innerHTML = header() + `<main class="bd-main">${body}<p class="bd-foot">Bu sayfa yalnız belgenin hekim tarafından düzenlendiği andaki bilgileri gösterir. Alıcı bilgisi gizlilik için kısaltılmıştır.</p></main>`; }

function form(msg = '', bad = false) {
  shell(`<section class="cf-card"><h2><span class="cf-h2l">${ic('search')}Belge kodunu girin</span></h2>
    <p class="cf-muted" style="margin-top:0">Satış / sağlık belgesinin altındaki 12 haneli doğrulama kodunu yazın ya da belgedeki karekodu telefonunuzun kamerasıyla okutun.</p>
    <form class="bd-form" id="bdF"><input id="bdK" class="bd-code" inputmode="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="24" placeholder="ÖRN. ABCD EFGH JKMN" aria-label="Doğrulama kodu" required>
    <button class="cf-btn" type="submit">${ic('ok')}Doğrula</button></form>
    ${msg ? `<div class="cf-alert ${bad ? 'bad' : 'info'}" style="margin-top:12px">${ic(bad ? 'x' : 'shield')}<p>${esc(msg)}</p></div>` : ''}</section>`);
  const f = document.getElementById('bdF');
  f.onsubmit = e => { e.preventDefault(); const k = document.getElementById('bdK').value.replace(/[^A-Za-z0-9]/g, ''); if (k.length < 10) { form('Kod en az 10 karakter olmalıdır.', true); return; } location.hash = 'k=' + k.toUpperCase(); };
  document.getElementById('bdK').focus();
}

function table(head, rows) {
  return `<div class="bd-tbl"><table><thead><tr>${head.map(h => `<th scope="col">${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map(c => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
}

function show(d, code) {
  const s = d.snapshot || {}; const a = s.animal || {}; const c = s.clinic || {};
  const seal = { gecerli: ['ok', 'ok'], iptal: ['bad', 'x'], suresi_doldu: ['warn', 'clock'] }[d.status] || ['warn', 'clock'];
  const facts = [['Küpe no', a.tag], ['Elektronik küpe', a.rfid], ['Adı', a.name], ['Tür', a.species], ['Irk', a.breed], ['Cinsiyet', a.sex], ['Doğum', a.birth ? fmtD(a.birth) : ''], ['Renk / işaret', a.color],
    ['Laktasyon', a.lactation ? String(a.lactation) : ''], ['Anne', a.dam], ['Baba', a.sire], ['İşletme', (s.farm || {}).name], ['İşletme tescil no', (s.farm || {}).regNo],
    ['Son tartım', s.weight ? `${nf(s.weight.kg)} kg · ${fmtD(s.weight.at)}` : '']].filter(x => x[1]);
  const wd = s.withdrawal || {}; const hasWd = wd.milk || wd.meat;
  const r = s.repro;
  shell(`
    <section class="bd-seal ${seal[0]}" role="status"><span class="bd-ring">${ic(seal[1])}</span><div><b>${esc(d.statusLabel)}</b>
      <p>${d.status === 'iptal' ? `İptal gerekçesi: ${esc(d.revokeReason || 'belirtilmedi')}` : d.status === 'gecerli' ? `Son geçerlilik: ${esc(fmtD(d.validUntil))}` : `Geçerlilik ${esc(fmtD(d.validUntil))} tarihinde sona erdi.`}</p>
      <p>Düzenlenme: ${esc(fmtDT(d.issued))} · Kod sonu <span class="bd-code">…${esc(d.tail)}</span></p></div></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('tag')}Hayvan bilgileri</span></h2><dl class="bd-facts">${facts.map(([k, v]) => `<div><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('shield')}Hekim beyanı</span></h2><blockquote class="bd-quote">${esc(s.statement || '')}</blockquote>
      <div class="bd-sign"><span>Veteriner hekim: <b>${esc(s.vet || '')}</b></span><span>Klinik: <b>${esc(c.name || '')}</b>${c.city ? ` · ${esc(c.city)}` : ''}</span>${c.phone ? `<span>Telefon: <b style="user-select:all">${esc(c.phone)}</b></span>` : ''}${s.buyer ? `<span>Alıcı: <b>${esc(s.buyer)}</b></span>` : ''}</div></section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('clock')}İlaç arınma durumu (belge anında)</span></h2>
      ${hasWd ? `<div class="cf-alert bad">${ic('x')}<p>${wd.milk ? `Süt arınması: ${esc(fmtDT(wd.milk))} tarihine kadar. ` : ''}${wd.meat ? `Et arınması: ${esc(fmtDT(wd.meat))} tarihine kadar.` : ''}</p></div>` : `<div class="cf-alert ok">${ic('ok')}<p>Belge düzenlendiğinde süren süt veya et arınması yoktu.</p></div>`}
      ${s.openCases ? `<p class="cf-muted cf-small">Belge anında açık vaka sayısı: ${nf(s.openCases)}</p>` : ''}</section>
    ${r ? `<section class="cf-card"><h2><span class="cf-h2l">${ic('heart')}Üreme durumu</span></h2><dl class="bd-facts">${[['Durum', r.label], ['Gebe', r.pregnant ? 'Evet' : 'Hayır'], ['Beklenen doğum', r.expected ? fmtD(r.expected) : ''], ['Son doğum', r.lastCalving ? fmtD(r.lastCalving) : ''], ['Son tohumlama', r.lastInsem ? fmtD(r.lastInsem) : '']].filter(x => x[1]).map(([k, v]) => `<div><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl></section>` : ''}
    <section class="cf-card"><h2><span class="cf-h2l">${ic('syringe')}Aşılar (son 13 ay)</span></h2>${(s.vaccines || []).length ? table(['Tarih', 'Aşı'], s.vaccines.map(v => [fmtD(v.at), v.name])) : '<p class="cf-muted" style="margin:0">Kayıtlı aşı yok.</p>'}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('syringe')}Tedaviler (son 60 gün)</span></h2>${(s.treatments || []).length ? table(['Tarih', 'İlaç', 'Süt arınma', 'Et arınma'], s.treatments.map(t => [fmtD(t.at), t.name, t.milk_until ? fmtDT(t.milk_until) : '—', t.meat_until ? fmtDT(t.meat_until) : '—'])) : '<p class="cf-muted" style="margin:0">Son 60 günde tedavi kaydı yok.</p>'}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('flask')}Tahliller (son 12 ay)</span></h2>${(s.labs || []).length ? table(['Tarih', 'Test', 'Durum', 'Sonuç'], s.labs.map(l => [fmtD(l.taken), l.test, l.status, l.result || '—'])) : '<p class="cf-muted" style="margin:0">Kayıtlı tahlil yok.</p>'}</section>
    <section class="cf-card"><h2><span class="cf-h2l">${ic('search')}Başka bir belge</span></h2><button class="cf-btn ghost" type="button" id="bdNew">${ic('search')}Yeni kod gir</button></section>`);
  document.getElementById('bdNew').onclick = () => { history.replaceState(null, '', location.pathname); form(); };
  document.title = `${d.statusLabel} · ${a.tag || 'Belge'} · VetZimo`;
}

async function run() {
  const m = location.hash.match(/k=([A-Za-z0-9]{6,32})/);
  if (!m) return form();
  const code = m[1].toUpperCase();
  root.innerHTML = header() + '<div class="cf-spin" role="progressbar" aria-label="Doğrulanıyor"></div>';
  try {
    const r = await fetch('/api/belge-dogrula?k=' + encodeURIComponent(code), { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'omit' });
    const d = await r.json().catch(() => ({}));
    if (r.status === 429) return form('Çok fazla deneme yapıldı. Lütfen birkaç dakika sonra tekrar deneyin.', true);
    if (!r.ok) return form(d.error || d.message || 'Belge bulunamadı. Kodu kontrol edin.', true);
    show(d, code);
  } catch { form('Bağlantı kurulamadı. İnternetinizi kontrol edip tekrar deneyin.', true); }
}
addEventListener('hashchange', run);
run();
