// VetZimo Merkez · profesyonel yönetim görünümü: simgeler, komuta paleti, ana sayfa göstergeleri, paket vitrini, hediye SMS ve paket düzenleyici.
// Tüm işlemler mevcut uç noktalarla yapılır; bu dosya yalnız görünüm ve gezinme katmanıdır.
const SVG='http://www.w3.org/2000/svg';
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
const PATHS={
 panel:'<rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="4.5" rx="2"/><rect x="13.5" y="10.5" width="7.5" height="10.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/>',
 users:'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><circle cx="17" cy="9" r="2.6"/><path d="M16.5 14.2c2.6.1 4.4 1.8 5 4.6"/>',
 box:'<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>',
 card:'<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 9.5h19M6 15h4"/>',
 chart:'<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
 bell:'<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2.2 2.2 0 0 0 4 0"/>',
 message:'<path d="M4 5h16v11H9l-4.5 3.5V16H4z"/><path d="M8 9.5h8M8 12.5h5"/>',
 globe:'<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.6 2.8 3.8 5.8 3.8 9s-1.2 6.2-3.8 9c-2.6-2.8-3.8-5.8-3.8-9S9.4 5.8 12 3z"/>',
 phone:'<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18h3"/>',
 shield:'<path d="M12 3 4.5 6v5.5c0 4.6 3.2 8 7.5 9.5 4.3-1.5 7.5-4.9 7.5-9.5V6z"/><path d="m8.8 12 2.2 2.2 4.4-4.4"/>',
 dots:'<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
 search:'<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/>',
 gift:'<rect x="3.5" y="9" width="17" height="11.5" rx="2"/><path d="M3.5 13h17M12 9v11.5M12 9c-1.6-3.6-5.6-4.2-5.6-1.7C6.4 9 9.6 9 12 9zm0 0c1.6-3.6 5.6-4.2 5.6-1.7C17.6 9 14.4 9 12 9z"/>',
 money:'<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.8"/><path d="M6 9.5v5M18 9.5v5"/>',
 clock:'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.2 2"/>',
 inbox:'<path d="M3.5 13.5 6 5h12l2.5 8.5V19h-17z"/><path d="M3.5 13.5H9a3 3 0 0 0 6 0h5.5"/>',
 spark:'<path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M18.4 5.6l-2.8 2.8M8.4 15.6l-2.8 2.8"/>',
 lock:'<rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/>',
 check:'<path d="m5 12.5 4.5 4.5L19 7.5"/>',
 edit:'<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
 link:'<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
 trash:'<path d="M4.5 7h15M9.5 7V4.5h5V7M6.5 7l1 13h9l1-13"/>',
 eye:'<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="3"/>',
 plus:'<path d="M12 5v14M5 12h14"/>'
};
export function icon(name,cls='vzp-ico'){
 const s=document.createElementNS(SVG,'svg');s.setAttribute('viewBox','0 0 24 24');s.setAttribute('aria-hidden','true');s.setAttribute('class',cls);
 s.innerHTML=PATHS[name]||PATHS.dots;return s;
}
export const GROUP_ICONS={'Panel':'panel','Bayiler':'users','Paketler ve satış':'box','Ödemeler':'card','Finans ve raporlar':'chart','İletişim ve bildirimler':'bell',
 'SMS ve WhatsApp Business':'message','Satış sitesi':'globe','Uygulamalar ve entegrasyonlar':'phone','Sistem ve güvenlik':'shield','Diğer':'dots'};
const h=(tag,cls='',text='')=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!=='')n.textContent=text;return n;};
const MONTHS=['Oca','Şub','Mar','Nis','May','Haz','Tem','Ağu','Eyl','Eki','Kas','Ara'];
const mLabel=ym=>MONTHS[Number(ym.slice(5,7))-1]+(ym.slice(5,7)==='01'?' '+ym.slice(2,4):'');
// Doğrulanmış kategorik sıra (açık zemin): çivit, camgöbeği, turuncu, gök mavisi, pembe, hardal.
const PALETTE=['var(--vzp-c1)','var(--vzp-c2)','var(--vzp-c3)','var(--vzp-c4)','var(--vzp-c5)','var(--vzp-c6)'];

/* ---------------- Komuta paleti (Ctrl/⌘ + K) ---------------- */
export function commandPalette(tabs,url,groups){
 const groupOf=key=>(groups.find(([,keys])=>keys.includes(key))||['Diğer'])[0];
 const trigger=h('button','vzp-cmd-trigger');trigger.type='button';
 trigger.append(icon('search'),h('span','','Sayfa ara…'),h('kbd','',navigator.platform?.includes('Mac')?'⌘K':'Ctrl K'));
 const dlg=h('dialog','vzp-cmd');const box=h('div','vzp-cmd-box');
 const input=h('input');input.type='search';input.placeholder='Gitmek istediğiniz sayfayı yazın (ör. paket, ödeme, SMS)';input.setAttribute('aria-label','Sayfa ara');
 const list=h('ul','vzp-cmd-list');list.setAttribute('role','listbox');
 box.append(input,list);dlg.append(box);document.body.append(dlg);
 const norm=s=>s.toLocaleLowerCase('tr').normalize('NFD').replace(/[̀-ͯ]/g,'').replace(/ı/g,'i');
 let active=0,items=[];
 const render=()=>{
  const q=norm(input.value.trim());
  items=tabs.filter(([k,l])=>!q||norm(l+' '+groupOf(k)+' '+k).includes(q)).slice(0,12);
  active=Math.min(active,Math.max(0,items.length-1));
  list.replaceChildren(...items.map(([k,l],i)=>{const li=h('li');li.setAttribute('role','option');if(i===active)li.setAttribute('aria-selected','true');
   const a=h('a');a.href=url(k);a.append(icon(GROUP_ICONS[groupOf(k)]||'dots'),h('span','',l),h('small','',groupOf(k)));li.append(a);return li;}));
  if(!items.length)list.append(h('li','vzp-cmd-empty','Eşleşen sayfa yok.'));
 };
 const open=()=>{input.value='';active=0;render();dlg.showModal();input.focus();};
 trigger.addEventListener('click',open);
 input.addEventListener('input',()=>{active=0;render();});
 input.addEventListener('keydown',e=>{
  if(e.key==='ArrowDown'){active=Math.min(items.length-1,active+1);render();e.preventDefault();}
  else if(e.key==='ArrowUp'){active=Math.max(0,active-1);render();e.preventDefault();}
  else if(e.key==='Enter'&&items[active]){location.assign(url(items[active][0]));}
 });
 dlg.addEventListener('click',e=>{if(e.target===dlg)dlg.close();});
 addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();dlg.open?dlg.close():open();}});
 return trigger;
}

/* ---------------- Grafikler (satır içi SVG, her işaretin üzerine gelince değer) ---------------- */
function niceMax(v){if(v<=0)return 1;const p=10**Math.floor(Math.log10(v));const n=v/p;return (n<=1?1:n<=2?2:n<=5?5:10)*p;}
function barChart(labels,series,fmt,{height=210}={}){
 const W=640,H=height,L=46,R=8,T=12,B=26,iw=W-L-R,ih=H-T-B;
 const totals=labels.map((_,i)=>series.reduce((s,x)=>s+(x.values[i]||0),0));
 const max=niceMax(Math.max(...totals,0));const bw=Math.max(6,Math.min(26,iw/labels.length*.56));
 let g='';
 const any=totals.some(Boolean);
 for(let k=0;k<=3;k++){const y=T+ih-ih*k/3;g+=`<line x1="${L}" x2="${W-R}" y1="${y}" y2="${y}" class="vzp-grid"/>`+(any?`<text x="${L-8}" y="${y+4}" text-anchor="end" class="vzp-axis">${esc(fmt(max*k/3,true))}</text>`:'');}
 labels.forEach((lab,i)=>{
  const cx=L+iw*(i+.5)/labels.length;let y=T+ih;
  series.forEach((s,si)=>{const v=s.values[i]||0;if(!v)return;const bh=Math.max(2,ih*v/max);y-=bh;
   const top=si===series.length-1||series.slice(si+1).every(n=>!(n.values[i]||0));
   g+=`<rect x="${cx-bw/2}" y="${y}" width="${bw}" height="${bh-(si?0:0)}" rx="${top?4:0}" fill="${s.color}" class="vzp-bar"><title>${esc(lab+' · '+s.name+': '+fmt(v))}</title></rect>`;
   if(si<series.length-1)y-=2;});
  g+=`<text x="${cx}" y="${H-8}" text-anchor="middle" class="vzp-axis">${esc(lab)}</text>`;
 });
 if(!totals.some(Boolean))g+=`<text x="${L+iw/2}" y="${T+ih/2}" text-anchor="middle" class="vzp-empty">Bu dönemde kayıt yok</text>`;
 return `<svg viewBox="0 0 ${W} ${H}" class="vzp-chart" role="img">${g}</svg>`;
}
function areaChart(labels,values,color,fmt,{height=170,every=1}={}){
 const W=640,H=height,L=40,R=10,T=14,B=24,iw=W-L-R,ih=H-T-B;const max=niceMax(Math.max(...values,0));
 const pts=values.map((v,i)=>[L+iw*(values.length<2?.5:i/(values.length-1)),T+ih-ih*v/max]);
 const line=pts.map((p,i)=>(i?'L':'M')+p[0].toFixed(1)+' '+p[1].toFixed(1)).join('');
 const id='vzpg'+Math.random().toString(36).slice(2,8);
 let g=`<defs><linearGradient id="${id}" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="${color}" stop-opacity=".28"/><stop offset="1" stop-color="${color}" stop-opacity="0"/></linearGradient></defs>`;
 for(let k=0;k<=2;k++){const y=T+ih-ih*k/2;g+=`<line x1="${L}" x2="${W-R}" y1="${y}" y2="${y}" class="vzp-grid"/><text x="${L-8}" y="${y+4}" text-anchor="end" class="vzp-axis">${esc(fmt(max*k/2,true))}</text>`;}
 g+=`<path d="${line}L${pts.at(-1)[0]} ${T+ih}L${pts[0][0]} ${T+ih}Z" fill="url(#${id})"/><path d="${line}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" class="vzp-line"/>`;
 pts.forEach((p,i)=>{g+=`<circle cx="${p[0]}" cy="${p[1]}" r="9" fill="transparent" class="vzp-hit"><title>${esc(labels[i]+': '+fmt(values[i]))}</title></circle>`;
  if(values[i]&&(i===pts.length-1||values[i]===Math.max(...values)))g+=`<circle cx="${p[0]}" cy="${p[1]}" r="4" fill="${color}" stroke="var(--vzp-surface)" stroke-width="2"/>`;
  if(i%every===0||i===pts.length-1)g+=`<text x="${p[0]}" y="${H-6}" text-anchor="middle" class="vzp-axis">${esc(labels[i])}</text>`;});
 return `<svg viewBox="0 0 ${W} ${H}" class="vzp-chart" role="img">${g}</svg>`;
}
function donut(segments,centerTop,centerSub){
 const total=segments.reduce((s,x)=>s+x.value,0);const R=64,r=44,C=80;let a=-Math.PI/2,g='';
 if(!total)g+=`<circle cx="${C}" cy="${C}" r="${(R+r)/2}" fill="none" stroke="var(--vzp-line)" stroke-width="${R-r}"/>`;
 segments.forEach(s=>{if(!s.value)return;const frac=s.value/total;const b=a+frac*Math.PI*2-(segments.filter(x=>x.value).length>1?.03:0);
  const big=b-a>Math.PI?1:0;const p=(rad,ang)=>[C+rad*Math.cos(ang),C+rad*Math.sin(ang)];
  if(frac>=.999){g+=`<circle cx="${C}" cy="${C}" r="${(R+r)/2}" fill="none" stroke="${s.color}" stroke-width="${R-r}"><title>${esc(s.name+': '+s.value)}</title></circle>`;}
  else{const [x1,y1]=p(R,a),[x2,y2]=p(R,b),[x3,y3]=p(r,b),[x4,y4]=p(r,a);
   g+=`<path d="M${x1} ${y1}A${R} ${R} 0 ${big} 1 ${x2} ${y2}L${x3} ${y3}A${r} ${r} 0 ${big} 0 ${x4} ${y4}Z" fill="${s.color}" class="vzp-seg"><title>${esc(s.name+': '+s.value+' (%'+Math.round(frac*100)+')')}</title></path>`;}
  a+=frac*Math.PI*2;});
 g+=`<text x="${C}" y="${C+2}" text-anchor="middle" class="vzp-donut-n">${esc(centerTop)}</text><text x="${C}" y="${C+20}" text-anchor="middle" class="vzp-axis">${esc(centerSub)}</text>`;
 return `<svg viewBox="0 0 160 160" class="vzp-donut" role="img">${g}</svg>`;
}
function spark(values,color){
 const W=120,H=34,max=Math.max(...values,1);const pts=values.map((v,i)=>[(W-4)*i/Math.max(1,values.length-1)+2,H-3-(H-8)*v/max]);
 return `<svg viewBox="0 0 ${W} ${H}" class="vzp-spark" aria-hidden="true"><path d="${pts.map((p,i)=>(i?'L':'M')+p[0].toFixed(1)+' '+p[1].toFixed(1)).join('')}" fill="none" stroke="${color}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
}
const html=(cls,markup)=>{const d=h('div',cls);d.innerHTML=markup;return d;};
const legend=items=>{const u=h('ul','vzp-legend');for(const [name,color,val] of items){const li=h('li');const sw=h('i');sw.style.background=color;li.append(sw,h('span','',name),...(val!==undefined?[h('b','',val)]:[]));u.append(li);}return u;};
function panel(title,sub,...children){const s=h('section','vzp-panel');const head=h('header','vzp-panel-head');const t=h('div');t.append(h('h3','',title),...(sub?[h('p','',sub)]:[]));head.append(t);s.append(head,...children);return s;}

/* ---------------- Ana sayfa ---------------- */
export function mountDashboard(content,{ov,db,url,number,currency,session,stages}){
 const money=(c,short)=>{const v=Number(c)/100;if(short&&v>=1000)return '₺'+number.format(Math.round(v/100)/10)+'B';return currency(c);};
 const months=(db.months||[]).map(mLabel);
 const now=new Date();const hour=Number(new Intl.DateTimeFormat('tr-TR',{hour:'numeric',hour12:false,timeZone:'Europe/Istanbul'}).format(now));
 const greet=hour<6?'İyi geceler':hour<12?'Günaydın':hour<18?'İyi günler':'İyi akşamlar';
 // Karşılama bandı
 const hero=h('section','vzp-hero');
 const left=h('div','vzp-hero-text');
 left.append(h('span','vzp-eyebrow',new Intl.DateTimeFormat('tr-TR',{weekday:'long',day:'numeric',month:'long',year:'numeric',timeZone:'Europe/Istanbul'}).format(now)),
  h('h2','',greet+', '+(session.name||'yönetici')),
  h('p','',(ov.attention||[]).filter(a=>a.tone!=='setup').length?'Bugün ilgilenmeniz gereken işler aşağıda; tüm göstergeler canlı veriden hesaplanır.':'Bekleyen iş yok. Platformun genel durumunu aşağıdan izleyebilirsiniz.'));
 const quick=h('div','vzp-hero-actions');
 for(const [label,tab,ic] of [['Bayiler','bayiler','users'],['Paketler','paketler','box'],['Ödeme onayları','odemeler','card'],['Demo istekleri','basvurular','spark']]){const a=h('a','vzp-quick');a.href=url(tab);a.append(icon(ic),h('span','',label));quick.append(a);}
 left.append(quick);
 const pulse=h('div','vzp-hero-pulse');
 const p=db.partners||{total:0,active:0};
 pulse.innerHTML=`<div class="vzp-ring" style="--p:${p.total?Math.round(p.active/p.total*100):0}"><b>%${p.total?Math.round(p.active/p.total*100):0}</b><small>etkin bayi</small></div>`;
 hero.append(left,pulse);

 // KPI kutuları
 const m=ov.metrics||{};const rev=db.revenue||{subscription:[],addon:[]};const subs=db.subscriptions||{kinds:{},plans:[],expiring:[]};const leads=db.leads||{stages:{},daily:[]};
 const monthRev=(rev.subscription.at(-1)||0)+(rev.addon.at(-1)||0),prevRev=(rev.subscription.at(-2)||0)+(rev.addon.at(-2)||0);
 const paidNow=(subs.kinds.paid||0)+(subs.kinds.assigned||0);
 const kpis=[
  ['Toplam bayi',number.format(m.partners||0),number.format(m.active||0)+' etkin · '+number.format(p.seen7||0)+' bayi son 7 günde girdi','bayiler','users',(p.monthly||[]),'var(--vzp-c1)'],
  ['Bu ay platform geliri',money(monthRev),prevRev?((monthRev>=prevRev?'▲ %':'▼ %')+Math.abs(Math.round((monthRev-prevRev)/prevRev*100))+' geçen aya göre'):'Abonelik + ek paket','odeme-kanallari','money',rev.subscription.map((v,i)=>v+(rev.addon[i]||0)),'var(--vzp-c2)'],
  ['Ücretli / atanmış abonelik',number.format(paidNow),number.format(subs.kinds.trial||0)+' demo · '+number.format(subs.kinds.upgrade||0)+' süreli deneme','abonelikler','box',null,null],
  ['30 gün içinde bitecek',number.format(subs.expiring30||0),number.format(subs.expiring7||0)+' tanesi 7 gün içinde','abonelikler','clock',null,null],
  ['Demo dönüşümü',leads.demos?'%'+Math.round(leads.converted/leads.demos*100):'—',number.format(leads.converted||0)+' / '+number.format(leads.demos||0)+' demo ücretliye geçti','basvurular','spark',(leads.daily||[]).map(d=>d[1]),'var(--vzp-c4)'],
  ['Bekleyen işler',number.format((rev.pendingCount||0)+(db.inbox?.support||0)+(db.inbox?.contact||0)+(m.applications||0)),number.format(rev.pendingCount||0)+' havale · '+number.format(db.inbox?.support||0)+' destek · '+number.format(m.applications||0)+' başvuru','odemeler','inbox',null,null]
 ];
 const kgrid=h('div','vzp-kpis');
 kpis.forEach(([label,val,sub,tab,ic,series,color],i)=>{const a=h('a','vzp-kpi');a.href=url(tab);a.style.setProperty('--i',i);
  const top=h('div','vzp-kpi-top');const badge=h('span','vzp-kpi-ico');badge.append(icon(ic));top.append(badge,h('small','',label));
  a.append(top,h('strong','',val),h('span','vzp-kpi-sub',sub));
  if(series&&series.some(Boolean))a.append(html('vzp-kpi-spark',spark(series,color)));kgrid.append(a);});

 // Dikkat gerektirenler (mevcut sunucu listesi)
 const att=ov.attention||[];const urgent=att.filter(a=>a.tone!=='setup');
 const attList=h('div','vzp-attention');
 if(!att.length)attList.append(h('p','vzp-ok','Her şey yolunda: bekleyen onay, başvuru veya eksik kurulum yok.'));
 for(const a of att){const it=h('a','vzp-att tone-'+a.tone);it.href=url(a.tab);const c=h('span','vzp-att-n',a.count?number.format(a.count):(a.tone==='setup'?'Kur':'!'));const t=h('div');t.append(h('strong','',a.title),h('small','',a.detail));it.append(c,t,h('span','vzp-go','›'));attList.append(it);}
 const attPanel=panel('Dikkat gerektirenler',urgent.length?urgent.length+' bekleyen iş · önce bunlar':'Bekleyen iş yok',attList);

 // Gelir grafiği
 const revChart=html('vzp-chart-wrap',barChart(months,[{name:'Abonelik',color:PALETTE[0],values:rev.subscription},{name:'Ek paket',color:PALETTE[1],values:rev.addon}],money));
 const totalYear=rev.subscription.reduce((a,b)=>a+b,0)+rev.addon.reduce((a,b)=>a+b,0);
 const revPanel=panel('Platform geliri · son 12 ay','Ödenen abonelik ve ek paket siparişleri (KDV dahil tutar)',legend([['Abonelik',PALETTE[0],money(rev.subscription.reduce((a,b)=>a+b,0))],['Ek paket',PALETTE[1],money(rev.addon.reduce((a,b)=>a+b,0))],['Kart',PALETTE[3],money(rev.card||0)],['Havale',PALETTE[5],money(rev.bank||0)]]),revChart);
 revPanel.querySelector('header').append(h('strong','vzp-big',money(totalYear)));

 // Paket dağılımı
 const segs=(subs.plans||[]).slice(0,6).map((pl,i)=>({name:pl.name,value:pl.total,color:PALETTE[i%6]}));
 const totalSubs=segs.reduce((s,x)=>s+x.value,0);
 const dist=h('div','vzp-donut-row');dist.append(html('vzp-donut-wrap',donut(segs,number.format(totalSubs),'abonelik')),legend(segs.map(s=>[s.name,s.color,number.format(s.value)])));
 const distPanel=panel('Paket dağılımı','Bugün geçerli dönemi olan bayiler',dist);

 // Yeni bayiler
 const growth=html('vzp-chart-wrap',areaChart(months,p.monthly||[],PALETTE[0],(v,s)=>number.format(Math.round(v)),{every:1}));
 const growthPanel=panel('Yeni bayi kayıtları','Aylık katılım (son 12 ay)',growth);

 // Demo hunisi
 const stageNames=stages||{new:'Yeni',contacted:'Görüşüldü',qualified:'Değerlendiriliyor',won:'Olumlu',lost:'Olumsuz'};
 const st=leads.stages||{};const stMax=Math.max(1,...Object.values(st));
 const funnel=h('div','vzp-funnel');
 for(const [k,label] of Object.entries(stageNames)){const v=st[k]||0;const row=h('div','vzp-funnel-row');const bar=h('i');bar.style.width=(v/stMax*100)+'%';bar.className=k==='lost'?'is-lost':k==='won'?'is-won':'';
  row.append(h('span','',label),h('div','vzp-funnel-track'),h('b','',number.format(v)));row.children[1].append(bar);funnel.append(row);}
 funnel.append(html('vzp-chart-wrap vzp-mini',areaChart((leads.daily||[]).map(d=>d[0].slice(8)+'.'+d[0].slice(5,7)),(leads.daily||[]).map(d=>d[1]),PALETTE[3],v=>number.format(Math.round(v)),{height:120,every:7})));
 const funnelPanel=panel('Demo istekleri','Aşamalar ve son 30 günlük başvuru akışı',funnel);

 // Bitecek abonelikler
 const exp=h('ul','vzp-list');
 if(!subs.expiring?.length)exp.append(h('li','vzp-empty-row','30 gün içinde yenilenmeyi bekleyen abonelik yok.'));
 for(const e of subs.expiring||[]){const li=h('li');const days=Math.round((new Date(e.ends_on+'T12:00:00')-new Date(db.day+'T12:00:00'))/864e5);
  const a=h('a');a.href=url('bayiler',{partner:e.partner_id});a.append(h('strong','',e.name),h('small','',e.plan_name+(e.kind==='trial'?' · demo':'')));
  li.append(a,h('span','vzp-chip '+(days<=7?'is-warn':''),days<=0?'Bugün':days+' gün'));exp.append(li);}
 const expPanel=panel('Yaklaşan bitişler','Yenilemesi planlanmamış dönemler',exp);

 // Son ödemeler
 const pay=h('ul','vzp-list');
 if(!rev.recent?.length)pay.append(h('li','vzp-empty-row','Henüz ödenmiş sipariş yok.'));
 for(const r of rev.recent||[]){const li=h('li');const t=h('div');t.append(h('strong','',r.name||'Bayi'),h('small','',r.plan_name+' · '+(r.method==='card'?'Kart':'Havale')+' · '+new Date(r.paid_at*1000).toLocaleDateString('tr-TR')));li.append(t,h('b','',currency(r.amount)));pay.append(li);}
 const payPanel=panel('Son ödemeler','Kart ve onaylanmış havale',pay);

 // Hediye SMS özeti
 const g=db.gift||{enabled:false,stats:{}};
 const gift=h('div','vzp-gift-mini');
 const gi=h('span','vzp-gift-ico');gi.append(icon('gift'));
 const gt=h('div');gt.append(h('strong','',g.enabled?'Hediye SMS açık':'Hediye SMS kapalı'),h('small','',number.format(g.stats?.total||0)+' SMS · '+number.format(g.stats?.partners||0)+' bayiye verildi'));
 const ga=h('a','vzp-btn-ghost','Yönet');ga.href=url('paketler')+'#hediye';
 gift.append(gi,gt,h('span','vzp-chip '+(g.enabled?'is-ok':''),g.enabled?'Açık':'Kapalı'),ga);
 const giftPanel=panel('Hediye SMS','Yeni paketlere otomatik hediye',gift);

 // Son işlemler
 const actNames={'center.login':'Merkez girişi','package.updated':'Paket güncellendi','package.deleted':'Paket silindi','subscription.assigned':'Abonelik atandı','gift.enabled':'Hediye SMS açıldı','gift.disabled':'Hediye SMS kapatıldı','addons.credit':'Ek kredi yüklendi'};
 const act=h('ol','vzp-timeline');
 for(const r of db.activity||[]){const li=h('li');li.append(h('strong','',actNames[r.action]||r.action),h('small','',new Date(String(r.created_at).replace(' ','T')).toLocaleString('tr-TR',{dateStyle:'short',timeStyle:'short'})));act.append(li);}
 const actPanel=panel('Son işlemler','Yönetim işlem günlüğünden',act);
 const actLink=h('a','vzp-btn-ghost','Tüm günlük');actLink.href=url('kayitlar');actPanel.querySelector('header').append(actLink);

 const grid=h('div','vzp-dash');
 revPanel.classList.add('span-8');distPanel.classList.add('span-4');attPanel.classList.add('span-7');funnelPanel.classList.add('span-5');
 growthPanel.classList.add('span-6');expPanel.classList.add('span-6');payPanel.classList.add('span-5');actPanel.classList.add('span-7');giftPanel.classList.add('span-12');
 grid.append(attPanel,funnelPanel,revPanel,distPanel,growthPanel,expPanel,payPanel,actPanel,giftPanel);
 content.classList.add('vzp-plain');
 content.replaceChildren(hero,kgrid,grid);
}

/* ---------------- Paketler ---------------- */
export function mountPackages(content,ctx){
 const {catalog,featureFields,moduleFields,termFields,gift,paidOnly,number,currency,call,status,url,onEdit,onCreate,onAssign,onDelete,reload}=ctx;
 const plans=[...catalog].sort((a,b)=>(a.rank??50)-(b.rank??50));
 const capKeys=Object.keys(featureFields||{});
 const modKeys=Object.keys(moduleFields||{}),scoreTotal=modKeys.length+capKeys.length;
 /* Satış sitesindeki karşılaştırma tablosuyla aynı kural (Commerce::featureScore): modüller + özellikler. */
 const score=pl=>modKeys.filter(k=>((pl.modules&&pl.modules[k])??(pl.modules?'none':'write'))!=='none').length+capKeys.filter(k=>(pl.capabilities?pl.capabilities[k]!==false:true)&&!(pl.id==='ucretsiz'&&(paidOnly||[]).includes(k))).length;
 const limit=v=>v==='unlimited'||Number(v)>=999999?'Sınırsız':v==null||v===''?'—':typeof v==='number'?number.format(v):String(v);
 const head=h('section','vzp-pk-head');
 const published=plans.filter(p=>p.published!==false).length;
 const stats=[[number.format(plans.length),'paket'],[number.format(published),'satış sitesinde'],[number.format(scoreTotal),'yönetilebilir özellik'],[gift.enabled?'Açık':'Kapalı','hediye SMS']];
 const sgrid=h('div','vzp-pk-stats');for(const [v,l] of stats){const d=h('div');d.append(h('strong','',v),h('small','',l));sgrid.append(d);}
 const actions=h('div','vzp-pk-actions');
 const create=h('button','vzp-btn');create.type='button';create.append(icon('plus'),h('span','','Yeni paket'));create.addEventListener('click',onCreate);
 const site=h('a','vzp-btn-ghost');site.href='/platform/paketler';site.target='_blank';site.rel='noopener';site.append(icon('eye'),h('span','','Satış sitesinde gör'));
 actions.append(create,site);head.append(sgrid,actions);

 // Hediye SMS kontrol paneli
 const gp=h('section','vzp-gift');gp.id='hediye';
 const gl=h('div','vzp-gift-l');const gIco=h('span','vzp-gift-badge');gIco.append(icon('gift'));
 const gtext=h('div');gtext.append(h('h3','','Hediye SMS'),h('p','','Açıkken yeni açılan her ücretli veya yönetici tarafından atanan paket dönemine, paketin hediye adedi bayinin hesabına bir kez yüklenir. Kapattığınızda yeni dönemlere hediye gitmez; daha önce verilen hediyeler bayilerde kalır ve kullanılmaya devam eder. Demo dönemlerine hediye verilmez.'));
 gl.append(gIco,gtext);
 const form=h('form','vzp-gift-form');
 const sw=h('label','vzp-switch');const cb=h('input');cb.type='checkbox';cb.name='enabled';cb.checked=!!gift.enabled;sw.append(cb,h('i'),h('span','',gift.enabled?'Hediye açık':'Hediye kapalı'));
 cb.addEventListener('change',()=>{sw.lastChild.textContent=cb.checked?'Hediye açık':'Hediye kapalı';});
 const kind=h('label','vzp-field','Hediye türü');const sel=h('select');sel.name='kind';
 for(const [v,l] of [['vsms','VetZimo SMS (telefon gerekmez, kurumsal başlıkla)'],['sms','Kendi hattından ek SMS hakkı']]){const o=h('option','',l);o.value=v;sel.append(o);}sel.value=gift.kind||'vsms';kind.append(sel);
 const save=h('button','vzp-btn','Kaydet');save.type='submit';
 form.append(sw,kind,save);
 form.addEventListener('submit',async e=>{e.preventDefault();save.disabled=true;status.textContent='';delete status.dataset.tone;
  try{await call('sms-gift',{enabled:cb.checked,kind:sel.value});status.textContent=cb.checked?'Hediye SMS açıldı: yeni paket dönemlerine hediye yüklenecek.':'Hediye SMS kapatıldı: yeni dönemlere gitmez, verilenler sürer.';await reload();}
  catch(err){status.dataset.tone='error';status.textContent=err.message;}finally{save.disabled=false;}});
 const gs=gift.stats||{};
 const gstat=h('div','vzp-gift-stats');for(const [v,l] of [[number.format(gs.total||0),'SMS hediye edildi'],[number.format(gs.partners||0),'bayi'],[number.format(gs.grants||0),'hediye işlemi']]){const d=h('div');d.append(h('strong','',v),h('small','',l));gstat.append(d);}
 const per=h('div','vzp-gift-plans');
 for(const pl of plans){const n=Number(pl.giftSms||0);const c=h('button','vzp-gift-chip'+(n?' has':''));c.type='button';c.title='Hediye adedini ve satış sitesi metnini düzenle';
  c.append(h('span','',pl.name),h('b','',n?number.format(n)+' SMS':'Hediye yok'));c.addEventListener('click',()=>onEdit(pl,'gift'));per.append(c);}
 gp.append(gl,form,gstat,h('h4','','Paketlere göre hediye (değiştirmek için tıklayın)'),per);
 if(gs.recent?.length){const ul=h('ul','vzp-list vzp-gift-recent');for(const r of gs.recent.slice(0,5)){const li=h('li');const t=h('div');t.append(h('strong','',r.name||'Bayi'),h('small','',r.reason));li.append(t,h('b','','+'+number.format(r.delta)));ul.append(li);}gp.append(h('h4','','Son hediyeler'),ul);}

 // Paket kartları
 const cards=h('div','vzp-pk-grid');
 plans.forEach((pl,i)=>{
  const c=h('article','vzp-pk-card'+(pl.published===false?' is-draft':''));c.style.setProperty('--accent',PALETTE[i%6]);c.style.setProperty('--i',i);
  const on=score(pl);
  const top=h('div','vzp-pk-top');top.append(h('span','vzp-pk-rank','Seviye '+(pl.rank??'—')),h('span','vzp-chip '+(pl.published===false?'':'is-ok'),pl.published===false?'Taslak':'Yayında'));
  if(pl.id==='ucretsiz')top.append(h('span','vzp-chip is-demo','Demo paketi'));
  const price=h('div','vzp-pk-price');price.append(h('strong','',pl.id==='ucretsiz'?'Ücretsiz':pl.monthly==null?'Teklif ile':currency(pl.monthly)),h('small','',pl.id==='ucretsiz'?(pl.terms?.trial||14)+' gün deneme':pl.monthly==null?'':'aylık · '+(pl.vat==='excluded'?'+ KDV':'KDV dahil')+(pl.yearly!=null?' · yıllık '+currency(pl.yearly):'')));
  const ring=h('div','vzp-pk-ring');ring.style.setProperty('--p',scoreTotal?Math.round(on/scoreTotal*100):0);ring.append(h('b','',on+'/'+scoreTotal),h('small','','özellik'));
  const lim=h('ul','vzp-pk-limits');
  for(const [k,l] of [['users','Kullanıcı'],['branches','Şube'],['patients','Hasta'],['sms','Aylık SMS']]){const li=h('li');li.append(h('small','',l),h('b','',limit(pl.terms?.[k])));lim.append(li);}
  const body=h('div','vzp-pk-body');const t=h('div');t.append(h('h3','',pl.name),h('p','',pl.description||''));body.append(t,ring);
  c.append(top,body,price,lim);
  if(Number(pl.giftSms)>0){const gb=h('div','vzp-pk-gift'+(gift.enabled?'':' is-off'));gb.append(icon('gift'),h('span','',(pl.giftText||number.format(pl.giftSms)+' SMS hediye')+(gift.enabled?'':' · hediye kapalı')));c.append(gb);}
  const act=h('div','vzp-pk-act');
  const mk=(label,ic,fn,cls='')=>{const b=h('button','vzp-icon-btn '+cls);b.type='button';b.append(icon(ic),h('span','',label));b.addEventListener('click',async()=>{b.disabled=true;try{await fn();}catch(err){status.dataset.tone='error';status.textContent=err.message;}finally{b.disabled=false;}});return b;};
  act.append(mk('Düzenle','edit',()=>onEdit(pl)),mk('Bayilere bağla','link',()=>onAssign(pl)),mk('Sil','trash',()=>onDelete(pl),'is-danger'));
  c.append(act);cards.append(c);
 });

 // Özellik matrisi
 const filter=h('input','vzp-search');filter.type='search';filter.placeholder='Özellik ara…';filter.setAttribute('aria-label','Özellik ara');
 const wrap=h('div','vzp-matrix-wrap');const t=h('table','vzp-matrix');
 const thead=t.createTHead().insertRow();thead.append(h('th','','Özellik'));for(const pl of plans){const th=h('th','',pl.name);thead.append(th);}
 const tb=t.createTBody();
 const addRow=(label,cells,cls='')=>{const r=tb.insertRow();if(cls)r.className=cls;const th=h('th','',label);th.scope='row';r.append(th);for(const c of cells){const td=r.insertCell();if(c instanceof Node)td.append(c);else td.textContent=c;}return r;};
 const sec=label=>{const r=tb.insertRow();r.className='vzp-matrix-sec';const th=h('th','',label);th.colSpan=plans.length+1;r.append(th);};
 const yes=()=>{const s=h('span','vzp-yes');s.append(icon('check'));s.title='Açık';return s;};
 const no=()=>{const s=h('span','vzp-no');s.title='Kapalı';s.textContent='—';return s;};
 const paid=()=>{const s=h('span','vzp-paid');s.append(icon('lock'));s.title='Demoda görünür, ücretli sürümde çalışır';return s;};
 sec('Kullanım sınırları');
 for(const [k,[label]] of Object.entries(termFields||{}))if(!['support'].includes(k))addRow(label,plans.map(pl=>limit(pl.terms?.[k])));
 addRow('Hediye SMS',plans.map(pl=>Number(pl.giftSms)>0?number.format(pl.giftSms):'—'));
 sec('Özellikler');
 for(const k of capKeys){const r=addRow(featureFields[k],plans.map(pl=>{const on=pl.capabilities?pl.capabilities[k]!==false:true;return on?(pl.id==='ucretsiz'&&(paidOnly||[]).includes(k)?paid():yes()):no();}));r.dataset.q=String(featureFields[k]).toLocaleLowerCase('tr');}
 filter.addEventListener('input',()=>{const q=filter.value.trim().toLocaleLowerCase('tr');for(const r of tb.rows)if(r.dataset.q!==undefined)r.hidden=!!q&&!r.dataset.q.includes(q);});
 wrap.append(t);
 const mHead=h('div','vzp-matrix-head');mHead.append(h('h3','','Özellik karşılaştırması'),filter);
 const legendRow=h('p','vzp-matrix-legend');legendRow.append(yes(),h('span','','Açık'),no(),h('span','','Kapalı'),paid(),h('span','','Demoda görünür, ücretli sürümde çalışır'));
 const matrix=h('section','vzp-panel vzp-matrix-panel');matrix.append(mHead,legendRow,wrap);
 content.classList.add('vzp-plain');
 content.replaceChildren(head,gp,cards,matrix);
 if(location.hash==='#hediye')gp.scrollIntoView({block:'start'});
}

/* ---------------- Paket düzenleyici yerleşimi ---------------- */
export function packageEditorLayout(form,sections,{title,onBack,focus}){
 // sections: [[id,label,iconName,nodes[]]] — form alanları aynı adlarla bölümlere taşınır; kaydetme mantığı değişmez.
 const shell=h('div','vzp-editor');
 const nav=h('nav','vzp-editor-nav');nav.setAttribute('aria-label','Paket bölümleri');
 const back=h('button','vzp-btn-ghost');back.type='button';back.append(h('span','','‹ Paketlere dön'));back.addEventListener('click',onBack);
 nav.append(back,h('strong','vzp-editor-title',title));
 const submit=form.querySelector('button[type=submit],button:not([type])');
 const body=h('div','vzp-editor-body');
 for(const [id,label,ic,nodes] of sections){
  const sec=h('section','vzp-editor-sec');sec.id='pk-'+id;const hd=h('header');const b=h('span','vzp-kpi-ico');b.append(icon(ic));hd.append(b,h('h3','',label));sec.append(hd,...nodes);body.append(sec);
  const a=h('a','',label);a.href='#pk-'+id;a.prepend(icon(ic));a.addEventListener('click',e=>{e.preventDefault();sec.scrollIntoView({behavior:'smooth',block:'start'});});nav.append(a);
 }
 const bar=h('div','vzp-savebar');bar.append(h('span','','Değişiklikler kaydedilince satış sitesine ve bu paketteki bayilere hemen uygulanır.'));
 if(submit)bar.append(submit);
 form.replaceChildren(body,bar);
 shell.append(nav,form);
 if(focus)requestAnimationFrame(()=>shell.querySelector('#pk-'+focus)?.scrollIntoView({block:'start'}));
 return shell;
}
export function capabilityBoard(caps,paidOnly=[]){
 // Mevcut onay kutularını anahtar görünümüne çevirir, arama ve sayaç ekler (ad/değer aynı kalır).
 const rows=[...caps.querySelectorAll('label.center-cap')];
 const tools=h('div','vzp-cap-tools');
 const search=h('input','vzp-search');search.type='search';search.placeholder='Özellik ara…';search.setAttribute('aria-label','Özellik ara');
 const count=h('span','vzp-chip is-ok');
 const update=()=>{const on=rows.filter(r=>r.querySelector('input').checked).length;count.textContent=on+' / '+rows.length+' açık';};
 const grid=h('div','vzp-cap-grid');
 for(const r of rows){r.classList.add('vzp-cap');const input=r.querySelector('input');const key=input.name.slice(4);
  const sw=h('i','vzp-cap-sw');input.after(sw);if(paidOnly.includes(key)){const tag=h('em','vzp-cap-paid');tag.append(icon('lock'));tag.title='Demoda görünür, ücretli sürümde çalışır';r.append(tag);}
  input.addEventListener('change',update);grid.append(r);}
 search.addEventListener('input',()=>{const q=search.value.trim().toLocaleLowerCase('tr');for(const r of rows)r.hidden=!!q&&!r.textContent.toLocaleLowerCase('tr').includes(q);});
 const existing=caps.querySelector('.actions');if(existing){existing.querySelectorAll('button').forEach(b=>b.addEventListener('click',()=>setTimeout(update)));tools.append(existing);}
 tools.prepend(search,count);
 caps.append(tools,grid);update();
 return caps;
}
