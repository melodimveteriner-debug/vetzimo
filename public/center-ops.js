import {waveChart} from './wave-chart.js';
import {sitePalettes,darkPalette,loadAppearance} from './theme.js?v=2';
import {paginate} from './paged.js?v=2';
import {icon,GROUP_ICONS,commandPalette,mountDashboard,mountPackages,packageEditorLayout,capabilityBoard} from './center-pro.js?v=3';
let opsFeatureFields={};
export async function opsFetch(path,body,scope){
 const headers=scope?{'X-VeTNet-Scope':scope}:{};
 const response=await fetch(path,body?{method:'POST',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify(body)}:{headers});
 const text=await response.text();let data;
 try{data=JSON.parse(text);}catch{throw Error(response.ok||response.status>=500?'Sunucu yanıtı yarıda kesildi (HTTP '+response.status+'). Sunucunun PHP bellek veya süre sınırı yetersiz olabilir; cPanel › PHP seçenekleri › memory_limit en az 512M yapıp tekrar deneyin.':'İşlem tamamlanamadı (HTTP '+response.status+').');}
 if(!response.ok)throw Error(data.error||'İşlem tamamlanamadı.');return data;
}
export async function mountCenterSuite(ui,session){
 const {uiText,uiLabel,mountLanguageSelect,view,el,heading,field,makeForm,status,logoutButton}=ui;
 const tabs=[
  ['genel','Genel Bakış',overview],['analiz','Gelişmiş Panel',analytics],['bayiler','Bayiler ve Yetkiler',list],
  ['muhasebe','Muhasebe',()=>finance('all')],['satislar','Satışlardan Alınan Ödemeler',()=>finance('sales')],
  ['tahsilatlar','Ek Tahsilatlar',()=>finance('collections')],['raporlar','Mali Raporlar',()=>finance('summary')],
  ['basvurular','Demo İstek-Değerlendirme',crm],['paketler','Yazılım Paketleri',plans],['ek-paketler','Ek Paketler',addonPackages],['ek-paket-yukle','Bayiye Ek Paket Yükle',addonLoad],
  ['abonelikler','Bayi Abonelikleri',subscriptions],['destek','Destek Talepleri',support],
  ['uygulamalar','Uygulama Yönetimi',nativeApps],['tema','Ayarlar ve Tema',theme],['bildirimler','Bildirim Merkezi',notifications],['guvenlik','Güvenlik',security],['kayitlar','İşlem Günlüğü',audit],['saglik','Sistem Sağlığı',health],
  ['odemeler','Ödeme Onayları',()=>manage('payments')],['odeme-kanallari','Ödeme Kanalları',paymentChannels],['magaza-banka','Mağaza Havale Ayarları',()=>manage('shop_bank')],['site','Satış Sitesi Stüdyosu',marketEditor],['yasal','Yasal Metinler',legalDocs],
  ['duyurular','Duyurular',()=>manage('announcements')],['reklam','Reklam Yönetimi',()=>manage('ads')],
  ['degisiklikler','Son Değişiklikler',()=>manage('releases')],
  ['yedekleme','Yedekleme',()=>backup(false)],['aktarim','Klinik Verisi İçe Aktar',()=>backup(true)],
  ['okc','Entegrasyonlar · ÖKC',()=>manage('okc')],['evde-hizmet','Evde Hizmet Paketleri',visitPackages],
  ['iletisim','İletişim Mesajları',contactInbox],['bilgi-talepleri','Bilgi Talepleri',infoRequests],['merkez-iletisim','Merkez Bildirimleri',centerContact],['sms-whatsapp','SMS ve WhatsApp Business',smsWhatsApp],['ekip','Merkez Ekibi',centerTeam]
 ];
 // Departman hesapları yalnız kendi bölümlerini görür (sunucu da aynı kuralı uygular).
 const department=session.department||'owner';
 const DEPARTMENT_TABS={support:['destek','iletisim'],dealer:['odeme-kanallari','abonelikler','ek-paket-yukle','ek-paketler','odemeler','bilgi-talepleri']};
 if(DEPARTMENT_TABS[department]){const keep=tabs.filter(([k])=>DEPARTMENT_TABS[department].includes(k));tabs.splice(0,tabs.length,...keep);}
 const localizedTabs={genel:'overview',muhasebe:'accounting',raporlar:'reports',paketler:'pricing',basvurular:'demo',tema:'settings'};
 for (const item of tabs) item[1]=localizedTabs[item[0]] ? uiText(localizedTabs[item[0]],item[1]) : uiLabel(item[1]);
 const params=new URLSearchParams(location.search);
 const tab=tabs.find(([key])=>key===params.get('tab'))||tabs[0];
 const url=(key,extra={})=>'/yonetim?'+new URLSearchParams({tab:key,...extra});
 const call=(action,body)=>opsFetch('/api/cpanel-center/'+action,body,session.scopeId);
 // 10.000 bayilik liste birkaç sekmede kullanılır: oturum içinde 60 sn bellekte tutulur, yeni bayi eklenince yenilenir.
 let partnersCache=null;
 const partnersList=async()=>{if(partnersCache&&Date.now()-partnersCache.at<60000)return partnersCache.data;const data=await call('partners');partnersCache={at:Date.now(),data};return data;};
 // Bayi seçici: tam liste indirilmez; sunucuda ad, kod, telefon, e-posta veya şube adıyla aranır (en fazla 50 sonuç).
 const pickPartners=params=>call('partners?'+new URLSearchParams({pick:'1',...params})).then(data=>data.partners||[]);
 const partnerNames=async ids=>{const list=[...new Set(ids.filter(id=>/^[a-f0-9]{32}$/.test(id||'')))];const map=new Map();
  for(let i=0;i<list.length;i+=200)for(const row of await pickPartners({ids:list.slice(i,i+200).join(',')}))map.set(row.id,row.name);return map;};
 function partnerPicker(label,{empty='Bayi seçin',required=true}={}){
  const wrapper=el('label',label);wrapper.className='ops-partner-picker';
  const select=el('select','',{name:'partner'});select.required=required;
  const input=el('input','',{type:'search',placeholder:'Ad, kod, telefon, e-posta veya şube adıyla arayın',autocomplete:'off'});
  input.setAttribute('aria-label','Bayi ara');
  wrapper.append(select,input);
  let seq=0,timer,pinned=null;
  const fill=rows=>{
   const prior=select.value;
   if(pinned&&!rows.some(row=>row.id===pinned.id))rows=[pinned,...rows];
   select.replaceChildren(el('option',empty,{value:''}));
   for(const row of rows)select.append(el('option',row.name+(row.code?' · '+row.code:''),{value:row.id}));
   const query=input.value.trim();
   select.value=rows.some(row=>row.id===prior)?prior:(rows.length===1&&query?rows[0].id:'');
   if(select.value!==prior)select.dispatchEvent(new Event('change',{bubbles:true}));
  };
  const load=async()=>{const my=++seq;const rows=await pickPartners({q:input.value.trim()});if(my===seq)fill(rows);};
  input.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>load().catch(error=>{status.textContent=error.message;}),250);});
  input.addEventListener('keydown',event=>{if(event.key==='Enter')event.preventDefault();});
  const ready=load().catch(error=>{status.textContent=error.message;});
  const setValue=async id=>{await ready;if(!id)return;const [row]=await pickPartners({ids:id});if(!row)return;pinned=row;
   if(![...select.options].some(option=>option.value===id))select.append(el('option',row.name+(row.code?' · '+row.code:''),{value:id}));
   select.value=id;select.dispatchEvent(new Event('change',{bubbles:true}));};
  return {wrapper,select,input,setValue,ready};
 }
 const applyAppearance=appearance=>{
  const palette=appearance.palette||'prizma';
  document.body.dataset.centerPalette=palette;
  document.body.classList.toggle('center-dark',darkPalette(palette));
 };
 document.body.classList.add('center-suite');
 try{document.body.classList.toggle('center-compact',localStorage.getItem('vetnet-cpanel-compact')==='1');}catch{}
 applyAppearance(await loadAppearance());
 heading('Merkez Yönetimi');
 document.body.classList.add('vzp');
 view.firstChild.className='visually-hidden';
 const shell=el('div','',{className:'center-shell'});
 const sidebar=el('aside','',{className:'center-sidebar'});
 const nav=el('nav','',{id:'center-navigation'});
 nav.setAttribute('aria-label','Yönetim menüsü');
 const menu=el('button','☰ Menü',{type:'button',className:'center-menu-toggle'});
 menu.setAttribute('aria-controls',nav.id);
 const mobile=matchMedia('(max-width:850px)');
 const setMenu=open=>{nav.hidden=!open;menu.setAttribute('aria-expanded',String(open));};
 setMenu(!mobile.matches);
 menu.addEventListener('click',()=>setMenu(nav.hidden));
 mobile.addEventListener('change',()=>setMenu(!mobile.matches));
 const brand=el('div','',{className:'vzp-brand'});brand.append(el('img','',{src:'/vetzimo-logo.webp',alt:'VetZimo',width:120,height:34}),el('span','Merkez',{className:'vzp-brand-tag'}));
 nav.append(brand,el('p','VetZimo Yönetim',{className:'center-kicker'}),...(department==='support'||department==='dealer'?[el('small',department==='support'?'Destek departmanı':'Bayi departmanı')]:[]));
 const groups=[
  // Başlıklar: günlük iş → bayiler → satış ve paketler → ödemeler → finans → iletişim → satış sitesi → uygulamalar → sistem.
  ['Panel',['genel','analiz']],
  ['Bayiler',['bayiler','ek-paket-yukle','basvurular','bilgi-talepleri','abonelikler','destek']],
  ['Paketler ve satış',['paketler','ek-paketler','evde-hizmet']],
  ['Ödemeler',['odemeler','odeme-kanallari','magaza-banka']],
  ['Finans ve raporlar',['muhasebe','satislar','tahsilatlar','raporlar']],
  ['İletişim ve bildirimler',['iletisim','bildirimler','merkez-iletisim','duyurular','reklam']],
  ['SMS ve WhatsApp Business',['sms-whatsapp']],
  ['Satış sitesi',['site','yasal','degisiklikler']],
  ['Uygulamalar ve entegrasyonlar',['uygulamalar','okc']],
  ['Sistem ve güvenlik',['saglik','tema','guvenlik','ekip','kayitlar','yedekleme','aktarim']],
  ['Diğer',[]]
 ];
 // Her sayfanın ne işe yaradığı başlığın altında görünür.
 const descriptions={genel:'Bugün müdahale etmeniz gerekenler, eksik kurulumlar ve temel göstergeler.',analiz:'Bayi, gelir ve kullanım eğilimleri.',
  bayiler:'Bayi hesapları, yetkiler, abonelik ve kullanım ayrıntıları.',basvurular:'Demo istekleri: değerlendirme, onay ve dönüşüm.','bilgi-talepleri':'Yıl Özeti\'nin sonundaki "Yenilikler hakkında bilgi" düğmesine basan bayi kullanıcıları. Arayıp bilgi verin ve "Arandı" olarak işaretleyin.',abonelikler:'Bayi paket dönemleri; atama, yenileme ve bitiş tarihleri.',destek:'Bayilerden gelen destek talepleri ve yanıtlar.',
  paketler:'Pet, Büyükbaş ve Pet + Büyükbaş paketlerinin özellik, modül, sınır ve fiyatları.','ek-paket-yukle':'Havale / elden ödeme sonrası bayiyi arayıp SMS, WhatsApp ve diğer ek paketleri bayinin hesabına yükleyin.','ek-paketler':'SMS, WhatsApp ve diğer sınırlı haklar için ek paketler; gizleme ve elle kredi.','evde-hizmet':'Evde hizmet paket şablonları.',
  odemeler:'Bayi ödeme bildirimleri ve onaylar.','odeme-kanallari':'PayTR kart ödemesi ayarı; abonelik ve ek paket siparişleri, havale onayı.','magaza-banka':'Havale/EFT ile satış için IBAN ve alıcı bilgisi.',
  muhasebe:'Tüm bayilerin kasa hareketleri.',satislar:'Bayilerin satışlarda aldığı ödemeler.',tahsilatlar:'Bayilerin ek tahsilatları.',raporlar:'Dönemsel mali özet.',
  iletisim:'Satış sitesindeki iletişim formundan gelen mesajlar; buradan yazdığınız yanıt kişiye e-posta ile gider.',bildirimler:'E-posta (SMTP) ve bildirim kanalları.','merkez-iletisim':'Merkezin SMS/WhatsApp hattı ve yöneticiye giden uyarılar.','sms-whatsapp':'VetZimo SMS (Netgsm API), merkez WhatsApp Business, SMS paketleri ve gönderim kaydı.',duyurular:'Bayi panelinde görünen duyurular.',reklam:'Bayi panelindeki tanıtım alanları.',
  site:'Satış sitesi sayfaları, metinler ve görseller.',yasal:'KVKK, gizlilik, kullanım şartları ve çerez metinleri.',degisiklikler:'Sürüm notları (Son değişiklikler).',
  uygulamalar:'Mobil/masaüstü uygulamalar, bildirim (push) anahtarları ve şablonlar.',okc:'Yazar kasa (ÖKC) entegrasyonları.',
  tema:'Yönetim paneli görünümü.',guvenlik:'Doğrulama, oturum ve güvenlik ayarları.',ekip:'Merkez ekip hesapları ve departmanlar.',kayitlar:'Yönetim işlem günlüğü.',saglik:'Sunucu kotaları, zamanlanmış görevler ve büyüyen klinikler.',yedekleme:'Klinik verisi yedeği.',aktarim:'Başka yazılımlardan klinik verisi içe aktarma.'};
 const assigned=groups.flatMap(([,keys])=>keys);
 // Sol menü yalnız bölümleri gösterir; bölümün sayfaları üstte sekme olarak açılır (aynı bağlantılar iki yerde tekrarlanmaz).
 const groupEntries=keys=>(keys.length?keys:tabs.map(([key])=>key).filter(key=>!assigned.includes(key))).filter(key=>tabs.some(entry=>entry[0]===key));
 for(const [label,keys] of groups){
  const entries=groupEntries(keys);
  if(!entries.length)continue;
  const item=el('a','',{href:url(entries.includes(tab[0])?tab[0]:entries[0]),className:'center-nav-item center-nav-section'});
  item.append(icon(GROUP_ICONS[label]||'dots','vzp-nav-ico'),el('span',label),el('small',String(entries.length),{className:'vzp-nav-count'}));
  if(entries.includes(tab[0])){item.classList.add('active');item.setAttribute('aria-current','true');}
  nav.append(item);
 }
 sidebar.append(menu,nav);
 const main=el('div','',{className:'center-main'}),top=el('header','',{className:'center-top'});
 const account=el('div','',{className:'center-toolbar'});
 const reauthUrl=url('guvenlik',{returnTab:tab[0]});
 account.append(commandPalette(tabs,url,groups));
 const who=session.identifier||session.name||'Merkez yöneticisi';
 const chip=el('span','',{className:'vzp-user'});chip.append(el('b',(String(session.name||who).trim()[0]||'M').toLocaleUpperCase('tr')),el('span',who));
 account.append(chip);
 if(session.reauthRequired) account.append(el('a','İşlemler için doğrula',{href:reauthUrl}));
 account.append(logoutButton());
 mountLanguageSelect(account);
 const titleBox=el('div','',{className:'center-title-box'});
 const crumbGroup=(groups.find(([,keys])=>keys.includes(tab[0]))||['Diğer'])[0];
 const crumb=el('p','',{className:'vzp-crumb'});crumb.append(el('span','VetZimo Merkez'),el('span',crumbGroup),el('span',tab[1]));
 titleBox.append(crumb,el('h2',tab[1],{className:'center-title'}),...(descriptions[tab[0]]?[el('p',descriptions[tab[0]],{className:'center-subtitle'})]:[]));
 top.append(titleBox,account);
 const content=el('section','',{className:'center-card'});
 const button=(text,fn)=>{
  const b=el('button',text,{type:'button',className:'secondary'});
  b.addEventListener('click',async()=>{
   b.disabled=true;status.textContent='';delete status.dataset.tone;
   try{await fn();}catch(error){status.dataset.tone='error';status.textContent=error.message;}
   finally{b.disabled=false;}
  });
  return b;
 };
 // Bulunulan grubun sayfaları üstte sekme olarak: sayfalar arası geçiş tek dokunuş.
 const currentGroup=groups.find(([,keys])=>keys.includes(tab[0]))||groups.find(([,keys])=>!keys.length);
 const groupKeys=currentGroup[1].length?currentGroup[1]:tabs.map(([key])=>key).filter(key=>!assigned.includes(key));
 const subtabs=el('nav','',{className:'center-subtabs'});
 subtabs.setAttribute('aria-label',currentGroup[0]);
 for(const key of groupKeys){const m=tabs.find(entry=>entry[0]===key);if(!m)continue;const a=el('a',m[1],{href:url(key)});if(key===tab[0])a.setAttribute('aria-current','page');subtabs.append(a);}
 if(currentGroup[0]==='Paketler ve satış'&&department==='owner')subtabs.append(el('a','Bayi web siteleri',{href:'/yonetim/web-siteleri'}));
 main.append(top,...(subtabs.children.length>1?[subtabs]:[]),content);
 // Bayi ödeme uyarıları (havale bildirimi, kartla ödeme): yalnız merkez yöneticisine ve bayi departmanına.
 const alertStrip=(category,label,fallback)=>fetch('/api/app/notifications?unread=1&category='+category,{credentials:'same-origin'}).then(r=>r.ok?r.json():null).then(d=>{
  const items=d?.items||[];if(!items.length)return;
  const strip=el('div','',{className:'center-alerts',role:'status'});
  strip.append(el('strong',label(items.length)));
  for(const i of items.slice(0,6)){
   const a=el('a',i.title+' · '+i.body,{href:i.href||fallback});
   a.addEventListener('click',()=>{fetch('/api/app/notifications',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-VeTNet-Scope':session.scopeId||''},body:JSON.stringify({action:'read',ids:[i.id]})}).catch(()=>{});});
   strip.append(a);
  }
  const done=el('button','Tümünü okundu say',{type:'button',className:'secondary'});
  done.addEventListener('click',async()=>{await fetch('/api/app/notifications',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-VeTNet-Scope':session.scopeId||''},body:JSON.stringify({action:'readAll',category})}).catch(()=>{});strip.remove();});
  strip.append(done);
  main.insertBefore(strip,content);
 }).catch(()=>{});
 if(department!=='support')alertStrip('payments',n=>'🔔 '+n+' ödeme uyarısı','/yonetim?tab=odeme-kanallari');
 if(department==='owner'||department==='support')alertStrip('support',n=>'✉️ '+n+' yeni mesaj / destek bildirimi','/yonetim?tab=iletisim');
 shell.append(sidebar,main);
 view.append(shell,status);
 function visitPackages(){
  const frame=el('iframe','',{className:'center-visit-frame',title:'Evde Hizmet Paket Yetkileri',src:'/yonetim/evde-hizmet?panel=1'});
  content.replaceChildren(frame);
  window.addEventListener('message',event=>{
    if(event.origin!==location.origin||event.source!==frame.contentWindow||event.data?.type!=='clinic-module-height')return;
    const height=Number(event.data.height);
    if(Number.isFinite(height)&&height>=100)frame.style.height=Math.min(50000,Math.ceil(height))+'px';
  });
 }
 const table=(headers,rows)=>{if(!rows.length)return el('p','Kayıt bulunamadı.',{className:'muted'});const wrap=el('div','',{className:'center-table-wrap'}),t=el('table','',{className:'center-table'}),head=t.createTHead().insertRow();for(const h of headers)head.append(el('th',h));const body=t.createTBody();for(const cells of rows){const row=body.insertRow();for(const value of cells){const td=row.insertCell();td.append(value instanceof Node?value:document.createTextNode(String(value??'—')));}}wrap.append(t);return wrap;};
 const labels={partners:'Toplam bayi',active:'Etkin bayi',team:'Etkin ekip üyeliği',
  subscriptions:'Geçerli abonelik',applications:'Yeni başvuru',support:'Açık destek talebi',receipts:'Bugünkü klinik tahsilatı'};
 const roleLabels={dealer:'Bayi yöneticisi',branch:'Şube yöneticisi',staff:'Personel',customer:'Hasta sahibi'};
 async function nativeApps(){
  const m=await import('./center-apps.js?v=3');
  await m.mountApps(content,{fetch:opsFetch,scope:session.scopeId,reauth:session.reauthRequired,tr:uiLabel});
 }
 const statuses={active:'Etkin',pending:'Beklemede',revoked:'Kapalı'};
 const moduleLabels={appointments:'Randevular',clients:'Müşteriler',patients:'Hastalar ve klinik kayıtlar',
  followups:'Aşı ve takip',sales:'Satışlar',collections:'Tahsilat (satış bakiyesine sonradan ödeme alma)',products:'Ürünler ve stok',expenses:'Muhasebe',
  reports:'Raporlar',messages:'Mesajlar ve şablonlar',support:'Destek',esmm:'e-SMM ayarları',
  overviewClients:'Genel bakış · Müşteri grafiği',overviewPatients:'Genel bakış · Hasta grafiği',
  vaccines:'Aşı kayıtları',shares:'Bildirimler',exam:'Muayene özetleri',lab:'Laboratuvar fotoğrafları',xray:'Röntgen fotoğrafları'};
 // Tahsilat izni kaydedilmemiş eski üyelik/paketlerde Satış veya Muhasebe izninden yüksek olanı kadardır (sunucuyla aynı kural).
 const collectionsLevel=m=>['write','read'].find(x=>[m?.sales,m?.expenses].includes(x))||'none';
 const number=new Intl.NumberFormat('tr-TR');
 async function overview(){
  const [ov,db]=await Promise.all([call('overview'),call('dashboard').catch(()=>({}))]);
  mountDashboard(content,{ov,db,url,number,currency,session,stages});
  // Platform kullanım göstergeleri (önceki ana sayfanın tüm kutuları): her biri ilgili sayfayı açar.
  const metrics=ov.metrics||{};
  const cards=el('div','',{className:'center-metrics vzp-metrics'});
  const destinations={partners:'bayiler',active:'bayiler',team:'bayiler',subscriptions:'abonelikler',applications:'basvurular',support:'destek',receipts:'muhasebe'};
  for(const [key,label] of Object.entries(labels)){
   const card=el('a','',{className:'center-metric',href:url(destinations[key])});
   card.append(el('small',label),el('strong',key==='receipts'?currency(metrics[key]):number.format(metrics[key]||0)));cards.append(card);
  }
  const box=el('section','',{className:'vzp-panel span-12'});
  const head=el('header','',{className:'vzp-panel-head'});const t=el('div');t.append(el('h3','Platform kullanımı'),el('p','Bayi, ekip, abonelik, başvuru, destek ve bugünkü klinik tahsilatı'));head.append(t);
  box.append(head,cards);
  content.querySelector('.vzp-dash')?.append(box);
 }
 const currency=cents=>new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'}).format(Number(cents)/100);
 const financeLabels={sales:'Satışta alınan ödeme',collections:'Ek tahsilat',sales_void:'Satış iptali',collections_void:'Tahsilat iptali',payments:'Tedarikçi ödemesi',payments_void:'Tedarikçi ödeme iptali',cash_adjust_income:'Kasa gelir düzeltmesi',cash_adjust_expense:'Kasa gider düzeltmesi',expenses:'Gelir / gider',purchases:'Ürün alışı'};
 function chart(title,points,tone){
  const esc=value=>String(value).replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[char]);
  const section=el('section');
  const plot=el('div');
  plot.innerHTML=waveChart(points,[['Başvuru',tone]],value=>number.format(value),esc,{label:title});
  section.append(el('h3',title),plot);
  return section;
 }
 async function finance(mode){
  const current=new Intl.DateTimeFormat('en-CA',{year:'numeric',month:'2-digit',timeZone:'Europe/Istanbul'}).formatToParts();
  const part=name=>current.find(item=>item.type===name).value;
  const month=params.get('month')||part('year')+'-'+part('month');
  const {totals,entries}=await call('finance?'+new URLSearchParams({month}));
  const monthPicker=makeForm([field('month','Ay',{type:'month',value:month,min:'2000-01',max:'2099-12'})],'Ayı göster',values=>{
   location.assign(url(tab[0],values));
  });
  const visible=row=>mode==='all'||mode==='summary'||(row.source_type===mode||row.source_type===mode+'_void');
  content.replaceChildren(monthPicker,table(['Hareket türü','İşlem adedi','Tutar'],totals.filter(visible)
   .map(row=>[financeLabels[row.source_type],row.quantity,currency(row.cents)])));
  if(mode!=='summary')content.append(el('h3','Son hareketler'),paginate(entries.filter(visible),rows=>table(
   ['Tarih','Bayi','Hareket türü','Tutar'],rows.map(row=>[row.entry_date,row.name,financeLabels[row.source_type],currency(row.amount_cents)]))));
 }
 async function analytics(){
  const m=await import('./center-analytics.js?v=4');
  await m.mountAnalytics(content,{call,el,status,openPartner:id=>detail(id)});
 }
 async function addonPackages(){
  const m=await import('./center-addons.js?v=6');await m.mountAddonAdmin(content,{call,el,status});
 }
 async function addonLoad(){
  const m=await import('./center-addons.js?v=6');await m.mountAddonLoad(content,{call,el,status,partner:params.get('partner')||''});
 }
 async function paymentChannels(){
  // Abonelik satışı: kart (TEB Sanal POS · 3D Pay Hosting) ve havale. Kart ödemesi bankanın API'sinden teyit edilince otomatik açılır.
  // TEB açık değilken eski PayTR ayarları kullanılır (geçiş dönemi); TEB açılınca yeni kart ödemelerinin tamamı TEB'den alınır.
  const [teb,{rows,gateway}]=await Promise.all([call('tebpos'),call('saas-orders')]);
  const labels={pending:'Ödeme bekleniyor',review:'Havale kontrolü',paid:'Ödendi',failed:'Başarısız',rejected:'Reddedildi',cancelled:'Bayi iptal etti'};
  const attemptLabels={open:'Bankada / dönüş bekleniyor',hold:'Banka teyidi bekleniyor',paid:'Tahsil edildi',declined:'Banka reddetti',expired:'Yarıda bırakıldı',
   dup:'Çift ödeme',voided:'Çift ödeme iptal edildi',refund:'İade gerekli',refunding:'İade sürüyor',refunded:'İade edildi'};
  const confirmButton=(text,sure,fn)=>{let armed=false;const b=button(text,async()=>{if(!armed){armed=true;b.textContent=sure;return;}await fn();});return b;};
  const attempts=r=>{
   if(!(r.attempts||[]).length)return '';
   const box=el('div','',{className:'center-package-actions'});
   for(const a of r.attempts.slice(0,4)){
    const line=el('small',(a.test?'TEST · ':'')+'TEB '+a.oid.slice(-8)+' · '+(attemptLabels[a.status]||a.status)+(a.auth_code?' · onay '+a.auth_code:'')+(a.note?' · '+a.note:''));
    box.append(line);
    if(['open','hold'].includes(a.status)&&a.launches>0)box.append(button('Bankadan sorgula',async()=>{const res=await call('teb-check',{oid:a.oid});status.textContent='Banka yanıtı: '+(attemptLabels[res.result]||res.result);await paymentChannels();}));
    if(a.status==='hold'&&r.status==='pending')box.append(confirmButton('TEB panelinde gördüm · onayla','Emin misiniz? Paketi aç',async()=>{await call('teb-approve',{oid:a.oid,verified:true});await paymentChannels();}));
    if(a.status==='refund'&&department==='owner')box.append(confirmButton('Çift ödemeyi iade et','Emin misiniz? '+currency(a.amount)+' iade et',async()=>{await call('teb-refund',{oid:a.oid,confirm:true});status.textContent='İade bankaya iletildi.';await paymentChannels();}));
   }
   return box;
  };
  const list=table(['Tarih','Bayi','Paket','Tutar','Yöntem','Durum','Dönem','İşlem'],rows.map(r=>[new Date(r.created_at*1000).toLocaleString('tr-TR'),r.partner_name||r.partner_id,r.plan_name+(r.period==='addon'?'':' · '+(r.period==='yearly'?'Yıllık':'Aylık')),currency(r.amount),
   r.method==='card'?((r.attempts||[]).length?'Kart · TEB':'Kredi kartı'):'EFT / Havale',labels[r.status]||r.status,r.starts_on?r.starts_on+' → '+r.ends_on:'—',
   r.method==='bank'&&['pending','review'].includes(r.status)?(()=>{const box=el('div','',{className:'center-package-actions'});
    if(r.reference)box.append(el('small','Ref: '+r.reference));
    box.append(button('Tutarı doğruladım · onayla',async()=>{await call('saas-orders',{id:r.id,action:'approved',verified:true});await paymentChannels()}),
     button('Reddet',async()=>{await call('saas-orders',{id:r.id,action:'rejected'});await paymentChannels()}));return box})():attempts(r)]));
  if(department==='dealer'){content.replaceChildren(el('h3','Havale ve kart siparişleri'),el('p','Havale ile ödenen siparişlerde tutarı bankada doğrulayıp onaylayın; onayla birlikte bayinin paket dönemi açılır veya ek paket kredisi tanımlanır. Kartla (TEB) ödemeler banka teyidiyle otomatik onaylanır.',{className:'muted'}),list);return;}
  // TEB ayar formu
  const enabled=el('label','Kartla ödemeyi aç (TEB Sanal POS)');enabled.prepend(el('input','',{type:'checkbox',name:'enabled',checked:teb.enabled}));
  const test=el('label','Test ortamı (gerçek para çekilmez)');test.prepend(el('input','',{type:'checkbox',name:'test',checked:teb.test}));
  const guide=el('ol','',{className:'center-guide'});
  for(const t of ['TEB’den sanal POS (3D Pay Hosting) üye işyeri bilgilerinizi alın: Mağaza No (Client ID) ve 3D Store Key.',
   'TEB sanal POS yönetim panelinde “API kullanıcısı” rolüyle ayrı bir kullanıcı oluşturun; bu kullanıcı adı ve şifresi ödemeyi bankadan teyit etmek ve çift ödemeyi iptal etmek için kullanılır.',
   'Aşağıdaki dönüş adresini TEB’e bildirin (başarılı ve başarısız dönüş aynı adrestir).',
   'Önce “Test ortamı” işaretliyken TEB’in test kartıyla bir deneme ödemesi yapın; sipariş “Ödendi” olunca test ortamını kapatıp canlı bilgileri girin.',
   'Kart bilgisi VetZimo’ya hiç gelmez; paket yalnız banka “tahsil edildi” dediğinde açılır.'])guide.append(el('li',t));
  const callback=el('p','',{className:'center-callback'});callback.append(el('strong','Dönüş adresi (okUrl / failUrl): '),el('code',teb.returnUrl));
  const state=el('p',gateway==='teb'?'✅ Kart ödemeleri TEB Sanal POS üzerinden alınıyor'+(teb.test?' (TEST ortamı)':'')+'.':gateway==='paytr'?'⚠️ TEB açık değil: kart ödemeleri geçici olarak eski PayTR ayarıyla alınıyor.':'⛔ Kartla ödeme kapalı.',{className:'muted'});
  const form=makeForm([enabled,test,field('clientId','Mağaza No (Client ID)',{required:false,value:teb.clientId,inputMode:'numeric',maxLength:20,autocomplete:'off'}),
   field('storeKey','3D Store Key (mağaza anahtarı)'+(teb.hasStoreKey?' · kayıtlı, değiştirmek için yazın':''),{required:false,type:'password',autocomplete:'new-password',maxLength:128}),
   field('apiUser','API kullanıcı adı',{required:false,value:teb.apiUser,autocomplete:'off',maxLength:64}),
   field('apiPass','API şifresi'+(teb.hasApiPass?' · kayıtlı, değiştirmek için yazın':''),{required:false,type:'password',autocomplete:'new-password',maxLength:128}),
   field('gate','3D ödeme adresi (boş bırakılırsa varsayılan)',{required:false,value:teb.gate,maxLength:200,autocomplete:'off'}),
   field('api','API adresi (boş bırakılırsa varsayılan)',{required:false,value:teb.api,maxLength:200,autocomplete:'off'})],'TEB ayarlarını kaydet',async values=>{
   const on=values.test==='on',def=teb.defaults[on?'test':'live'],other=teb.defaults[on?'live':'test'];
   // Test/canlı değiştirilince eski ortamın varsayılan adresi yeni ortama taşınmasın.
   const gate=!values.gate||values.gate===other.gate?def.gate:values.gate, api=!values.api||values.api===other.api?def.api:values.api;
   await call('tebpos',{enabled:values.enabled==='on',test:on,clientId:values.clientId,storeKey:values.storeKey,apiUser:values.apiUser,apiPass:values.apiPass,gate,api});
   status.textContent='TEB ayarları kaydedildi.';await paymentChannels();
  });
  // Eski PayTR (yalnız TEB kapalıyken kullanılır; bekleyen eski ödemelerin bildirimi her zaman işlenir)
  const legacy=el('details','',{className:'center-legacy-pay'});legacy.append(el('summary','Eski kart altyapısı (PayTR) · TEB açıkken kullanılmaz'));
  legacy.addEventListener('toggle',async()=>{if(!legacy.open||legacy.dataset.ready)return;legacy.dataset.ready='1';const cfg=await call('paytr');
   const pe=el('label','PayTR ile kartla ödeme (yalnız TEB kapalıyken)');pe.prepend(el('input','',{type:'checkbox',name:'enabled',checked:cfg.enabled}));
   const pt=el('label','Test modu (gerçek para çekilmez)');pt.prepend(el('input','',{type:'checkbox',name:'test',checked:cfg.test}));
   const cb=el('p','',{className:'center-callback'});cb.append(el('strong','PayTR bildirim URL: '),el('code',cfg.callback));
   legacy.append(cb,makeForm([pe,pt,field('merchantId','PayTR Mağaza No',{required:false,value:cfg.merchantId,inputMode:'numeric',maxLength:12}),
    field('key','Mağaza Parola (merchant_key)'+(cfg.hasKey?' · kayıtlı, değiştirmek için yazın':''),{required:false,type:'password',autocomplete:'off',maxLength:64}),
    field('salt','Mağaza Gizli Anahtar (merchant_salt)'+(cfg.hasSalt?' · kayıtlı, değiştirmek için yazın':''),{required:false,type:'password',autocomplete:'off',maxLength:64})],'PayTR ayarlarını kaydet',async values=>{
    await call('paytr',{enabled:values.enabled==='on',test:values.test==='on',merchantId:values.merchantId,key:values.key,salt:values.salt});
    status.textContent='PayTR ayarları kaydedildi.';await paymentChannels();
   }));
  });
  content.replaceChildren(el('h3','Kartla ödeme · TEB Sanal POS (3D Secure)'),state,guide,callback,form,
   el('p','Havale ile satış için "Mağaza Havale Ayarları" sekmesinden IBAN girin ve açın.',{className:'muted'}),legacy,
   el('h3','Abonelik ve ek paket siparişleri'),list);
 }
 async function centerContact(){
  const m=await import('./center-team.js?v=4');await m.mountCenterContact(content,{call,el});
 }
 async function smsWhatsApp(){
  const m=await import('./center-sms.js?v=9');await m.mountCenterSms(content,{call,el});
 }
 async function centerTeam(){
  const m=await import('./center-team.js?v=4');await m.mountCenterTeam(content,{call,el});
 }
 let paidOnlyKeys=[];
 async function plans(){
  const {plans:catalog,termFields,featureFields,gift={enabled:false,kind:'vsms',stats:{}},paidOnly=[],moduleFields={}}=await call('plans');opsFeatureFields=featureFields||{};paidOnlyKeys=paidOnly;
  const assign=plan=>{
    const picker=partnerPicker('Bayi');
    content.classList.remove('vzp-plain');
    content.replaceChildren(button('Paketlere dön',plans),el('h3',plan.name),
     el('p','Şube adıyla bağlı bayiyi bulabilirsiniz. Abonelik bayi hesabına uygulanır.'),
     makeForm([picker.wrapper],'Abonelik dönemini aç',values=>subscription(values.partner,plan.id)));
  };
  const remove=async plan=>{
   if(!confirm('“'+plan.name+'” paketi silinsin mi? Satış sitesinden ve paket listelerinden kalkar. Süren aboneliği olan paket silinemez.'))return;
   const result=await call('plans',{id:plan.id,delete:true});
   await plans();status.textContent='“'+(result.deleted||plan.name)+'” paketi silindi.';
  };
  mountPackages(content,{catalog,featureFields,moduleFields,termFields,gift,paidOnly,number,currency,call,status,url,reload:plans,
   onCreate:()=>editPackage({name:'',description:'',vat:'included',published:false,modules:{}},termFields),
   onEdit:(plan,focus)=>editPackage(plan,termFields,featureFields,focus),onAssign:assign,onDelete:remove});
 }
 function editPackage(plan,termFields,featureFields=opsFeatureFields,focus=''){
  const create=!plan.id;
  const terms=el('fieldset','',{className:'center-package-permissions'});
  terms.append(el('legend','Paket kapsamı'));
  for(const [key,[label,max]] of Object.entries(termFields)){
   terms.append(field('term_'+key,label,{required:false,maxLength:max===null?160:12,
    placeholder:max===null?'Destek açıklaması':['trial','discount'].includes(key)?'Sayı':'Sayı · sınırsız için 999999',
    value:plan.terms?.[key]==='unlimited'?'sınırsız':plan.terms?.[key]??''}));
  }
  const description=el('label','Satış sitesi açıklaması');
  description.append(el('textarea','',{name:'description',rows:3,maxLength:800,required:true,value:plan.description}));
  const features=el('label','Satış sitesinde gösterilecek özellikler (satır başına bir özellik)');
  features.append(el('textarea','',{name:'features',rows:5,maxLength:2500,value:(plan.features||[]).join('\n')}));
  const published=el('label','Satış sitesinde yayınla');
  published.prepend(el('input','',{type:'checkbox',name:'published',checked:plan.published!==false}));
  const vat=selectField('vat','KDV',[['included','Dahil'],['excluded','Hariç']]);
  vat.querySelector('select').value=plan.vat;
  const permissions=el('fieldset','',{className:'center-package-permissions'});
  permissions.append(el('legend','Bayi ve ekip modül sınırları'));
  const options=Object.keys(moduleLabels).filter(key=>!['vaccines','shares','exam','lab','xray'].includes(key));
  for(const key of options){
   const choice=selectField('module_'+key,moduleLabels[key],[['none','Kapalı'],['read','Görüntüleme'],['write','Görüntüleme ve düzenleme']]);
   choice.querySelector('select').value=plan.modules?.[key]||(!plan.modules?'write':'none');
   permissions.append(choice);
  }
  terms.append(el('p','Sınırlı paketlerde rakam yazın (ör. 300 hasta). Sınırsız için 999999 yazın; satış sitesinde ve bayi panelinde “Sınırsız” görünür. Sınır sunucuda uygulanır: sınıra ulaşan bayi yeni kayıt ekleyemez, mevcut kayıtları korunur.',{className:'muted'}));
  const rank=field('rank','Paket seviyesi (0 = en alt). Üst seviyeye kartla geçen bayinin kalan günleri yeni pakete aktarılır.',{type:'number',min:0,max:99,step:1,required:false,value:plan.rank??''});
  const caps=el('fieldset','',{className:'center-package-permissions center-package-caps'});
  caps.append(el('legend','Pakette açık özellikler'),el('p','İşaretlenmeyen özellik bu paketteki bayilerin menüsünde görünmez ve sunucu tarafından reddedilir. Bayi yöneticisi açık özellikleri şube yöneticisi ve personeline ayrıca verebilir.',{className:'muted'}));
  const capKeys=Object.keys(featureFields||{});
  const capTools=el('div','',{className:'actions'});
  const capAll=on=>()=>caps.querySelectorAll('input[type=checkbox]').forEach(x=>{x.checked=on});
  capTools.append(button('Tümünü aç',capAll(true)),button('Tümünü kapat',capAll(false)));
  caps.append(capTools);
  for(const key of capKeys){const row=el('label',featureFields[key],{className:'center-cap'});row.prepend(el('input','',{type:'checkbox',name:'cap_'+key,checked:plan.capabilities?plan.capabilities[key]!==false:true}));caps.append(row)}
  const price=key=>field(key,(key==='monthly'?'Aylık':'Yıllık')+' fiyat (₺, boşsa teklif)',{type:'number',min:0,max:9999999.99,step:'0.01',required:false,value:plan[key]==null?'':plan[key]/100});
  const giftAmount=field('giftSms','Bu pakete verilecek hediye SMS adedi (0 = hediye yok)',{type:'number',min:0,max:1000000,step:1,required:false,value:plan.giftSms??0});
  const giftText=field('giftText','Satış sitesinde görünecek hediye metni (boşsa “1.000 SMS hediye” gibi otomatik yazılır)',{required:false,maxLength:160,value:plan.giftText||'',placeholder:'Örn. Pakete özel 1.000 SMS hediye'});
  const giftNote=el('p','Hediye, hediye SMS genel anahtarı açıkken bu pakete açılan her yeni ücretli veya yönetici ataması dönemde bayinin hesabına bir kez yüklenir. Anahtar kapalıysa yeni dönemlere gitmez; daha önce verilenler bayide kalır. Demo dönemlerine hediye verilmez.',{className:'muted'});
  capabilityBoard(caps,paidOnlyKeys);
  const idField=create?[field('id','Paket kodu',{pattern:'[a-z0-9][a-z0-9-]{0,31}',maxLength:32})]:[];
  const nameField=field('name','Paket adı',{value:plan.name,maxLength:120});
  const priceM=price('monthly'),priceY=price('yearly');
  const form=makeForm([...idField,nameField,description,features,priceM,priceY,vat,published,rank,giftAmount,giftText,terms,caps,permissions],
   'Paketi kaydet',async values=>{
    const scope=Object.fromEntries(Object.entries(termFields).map(([key,[label,max]])=>{
     const value=values['term_'+key].trim();
     if(!value||max===null)return [key,value];
     const limitless=!['trial','discount'].includes(key);
     if(limitless&&value.toLocaleLowerCase('tr')==='sınırsız')return [key,'unlimited'];
     if(limitless&&/^\d+$/.test(value)&&Number(value)>=999999)return [key,'unlimited'];
     if(!/^\d+$/.test(value)||Number(value)>max)throw Error(label+' için '+(limitless?'0 ile '+max.toLocaleString('tr-TR')+' arasında bir sayı girin; sınırsız için 999999 yazın.':'geçerli bir sayı girin.'));
     return [key,Number(value)];
    }));
    await call('plans',{id:plan.id||values.id,create,terms:scope,name:values.name,description:values.description,features:values.features,
     published:values.published==='on',vat:values.vat,rank:values.rank===''?null:Number(values.rank),
     monthly:values.monthly===''?null:Math.round(Number(values.monthly)*100),
     yearly:values.yearly===''?null:Math.round(Number(values.yearly)*100),
     giftSms:values.giftSms===''?0:Number(values.giftSms),giftText:values.giftText||'',
     modules:Object.fromEntries(options.map(key=>[key,values['module_'+key]])),capabilities:Object.fromEntries(capKeys.map(key=>[key,values['cap_'+key]==='on']))});
    await plans();
    status.textContent='Paket kaydedildi.';
   });
  form.classList.add('center-package-form');
  const row=(...nodes)=>{const d=el('div','',{className:'vzp-row'});d.append(...nodes);return d;};
  const general=[...idField,nameField,description,features,row(published,rank)];
  if(plan.id==='ucretsiz')general.unshift(el('p','Bu paket ücretsiz demodur: buradaki tickler demo hesaplarında aynen uygulanır. Ödeme gerektiren entegrasyonlar (kilit simgeli) demoda görünür, ücretli sürümde çalışır.',{className:'vzp-note'}));
  const layout=packageEditorLayout(form,[
   ['genel','Genel ve satış sitesi','globe',general],
   ['fiyat','Fiyat','money',[row(priceM,priceY,vat)]],
   ['hediye','Hediye SMS','gift',[giftNote,row(giftAmount,giftText)]],
   ['kapsam','Kullanım sınırları','chart',[terms]],
   ['ozellik','Pakette açık özellikler','spark',[caps]],
   ['modul','Modül yetkileri','shield',[el('p','Yetki sınırları bu pakete bağlı etkin aboneliklere uygulanır. Personelin kendi rol izinleri de geçerlidir.',{className:'muted'}),permissions]]
  ],{title:plan.name||'Yeni paket',onBack:plans,focus});
  content.classList.add('vzp-plain');
  content.replaceChildren(layout);
 }
 async function subscriptions(){
  const {terms}=await call('subscriptions');
  content.replaceChildren(el('a','Paket atamak için bayi seçin',{href:url('bayiler')}),
   paginate(terms,rows=>table(['Bayi','Paket','Tür','Başlangıç','Bitiş','İşlem'],rows.map(term=>[
    term.name,term.plan_name,term.kind==='trial'?'Deneme':'Yönetici ataması',term.starts_on,term.ends_on,
    button('Dönemleri aç',()=>subscription(term.partner_id))]))));
 }
 function security(){
  const form=makeForm([
   field('password','Mevcut merkez yönetici şifresi',{type:'password',autocomplete:'current-password'}),
   field('otp','Yeni doğrulama kodu',{inputMode:'numeric',autocomplete:'one-time-code',pattern:'[0-9]{6}',maxLength:6})
  ],'Kimliği doğrula',async (values,form)=>{
   await call('reauth',values);
   form.reset();
   account.querySelector('a')?.remove();
   status.textContent='Kimliğiniz doğrulandı. Yönetim işlemlerini beş dakika boyunca yapabilirsiniz.';
  });
  const target=tabs.find(([key])=>key===params.get('returnTab'))||tabs[0];
  content.replaceChildren(el('h3','Kimliği yeniden doğrula'),el('p',
   'Telefonunuzdaki doğrulama uygulamasının yeni altı haneli kodunu kullanın. Girişte bir kod kullandıysanız uygulamada sonraki kodu bekleyin.'),form,
   el('a','Önceki bölüme dön',{href:url(target[0])}));
 }
 const managementFields={
  shop_bank:[['enabled','Havale ile satış'],['bankName','Banka adı'],['beneficiary','Alıcı adı (hesap sahibi)'],['iban','Türkiye IBAN'],['company','Şirket unvanı'],['taxOffice','Vergi dairesi'],['taxNo','Vergi / T.C. kimlik no'],['mersis','MERSİS no'],['address','Şirket adresi'],['phone','Şirket telefonu'],['email','Muhasebe e-postası'],['kep','KEP adresi']],
  payments:[['partner','Bayi'],['reference','Dekont / işlem referansı'],['amount','Tutar (₺)'],['note','Not'],['plan','Abonelik paketi'],['starts_on','Başlangıç'],['ends_on','Bitiş']],
  market:[['path','Satış sayfası yolu'],['title','Başlık'],['description','Arama sonucu açıklaması'],['keywords','Anahtar kelimeler'],['section_title','Ek bölüm başlığı'],['section_text','Ek bölüm metni'],['section_url','Ek bölüm HTTPS bağlantısı']],
  announcements:[['partner','Hedef bayi'],['title','Başlık'],['text','Duyuru']],
  ads:[['partner','Hedef bayi'],['title','Başlık'],['text','Reklam metni'],['url','HTTPS bağlantısı']],
  releases:[['title','Sürüm veya değişiklik başlığı'],['text','Değişiklik açıklaması']],
  okc:[['partner','Bayi'],['branch','Şube'],['brand','Marka'],['model','Model'],['serial','Seri numarası'],['note','Bağlantı notu']]
 };
 async function publicationImage(file){
  if(file.size>8000000||!['image/jpeg','image/png','image/webp'].includes(file.type))throw Error('En fazla 8 MB boyutunda JPEG, PNG veya WebP seçin.');
  const image=await createImageBitmap(file);
  try{
   const ratio=Math.min(1,1000/Math.max(image.width,image.height));
   const canvas=el('canvas','',{width:Math.max(1,Math.round(image.width*ratio)),height:Math.max(1,Math.round(image.height*ratio))});
   const context=canvas.getContext('2d');
   context.fillStyle='#fff';context.fillRect(0,0,canvas.width,canvas.height);
   context.drawImage(image,0,0,canvas.width,canvas.height);
   for(const quality of [.82,.65,.48,.32]){
    const encoded=canvas.toDataURL('image/jpeg',quality);
    if(encoded.length<=165000)return encoded;
   }
   throw Error('Görsel sıkıştırıldıktan sonra boyut sınırını aşıyor.');
  }finally{image.close();}
 }
 async function manage(kind,editing=null){
  const fields=managementFields[kind];
  const {rows}=await call(kind);
  const paymentPlans=kind==='payments'?(await call('plans')).plans:[];
  const names=await partnerNames([...rows.map(row=>row.partner),editing?.partner]);
  const optionalPartner=['announcements','ads'].includes(kind);
  let picker=null;
  const controls=fields.map(([name,label])=>{
   let control;
   if(name==='channel') control=selectField(name,label,[['sms','SMS'],['whatsapp','WhatsApp']]);
   else if(name==='enabled') control=selectField(name,label,[['no','Kapalı'],['yes','Açık']]);
   else if(name==='partner'){picker=partnerPicker(label,{empty:optionalPartner?'Tüm bayiler':'Bayi seçin',required:!optionalPartner});control=picker.wrapper;}
   else if(name==='plan') control=selectField(name,label,[['','Yalnız ödeme kaydı'],...paymentPlans.map(plan=>[plan.id,plan.name])]);
   else if(name==='starts_on'||name==='ends_on') control=field(name,label,{type:'date',required:false});
   else if(name==='branch') control=selectField(name,label,[['','Önce bayi seçin']]);
   else if(name==='brand') control=selectField(name,label,['Beko','Ingenico','Hugin','Paygo','inPOS'].map(brand=>[brand,brand]));
   else if(name==='section_text'){control=textArea(name,label,1500);control.querySelector('textarea').required=false;}
   else if(name==='text'||name==='description') control=textArea(name,label,kind==='releases'?1500:kind==='announcements'?1600:kind==='ads'?500:350);
   else control=field(name,label,{required:!['url','note','section_title','section_url','taxOffice','taxNo','mersis','address','phone','email','kep'].includes(name),value:editing?.[name]||(name==='path'?'/platform':'')});
   if(editing && name==='partner') picker.setValue(editing.partner||'');
   else if(editing && name!=='branch') control.querySelector('input,select,textarea').value=editing[name]??'';
   if(editing && name==='path') control.querySelector('input').readOnly=true;
   if(optionalPartner && ['title','text'].includes(name))control.querySelector('input,textarea').required=false;
   return control;
  });
  if(optionalPartner){
   const slot=selectField('slot','Yayın konumu',[
    ['1','Kutu 1'],['2','Kutu 2'],['3','Kutu 3'],...(kind==='announcements'?[['0','Üst duyuru']]:[])
   ]);
   slot.querySelector('select').value=String(editing?.slot??1);
   const active=field('active','Yayında',{type:'checkbox',required:false,checked:editing?.active??true});
   const image=field('imageFile','Görsel ekle',{type:'file',accept:'image/jpeg,image/png,image/webp',required:false});
   controls.push(slot,active,image,
    field('startLocal','Yayın başlangıcı · Türkiye saati',{type:'datetime-local',required:false,value:editing?.startLocal||''}),
    field('endLocal','Yayın bitişi · Türkiye saati',{type:'datetime-local',required:false,value:editing?.endLocal||''}));

   if(editing?.image)controls.push(field('removeImage','Mevcut görseli kaldır',{type:'checkbox',required:false}));
  }
  const form=makeForm(controls,'Kaydet',async values=>{
   if(optionalPartner){
    const {imageFile,removeImage,...publication}=values;
    values={...publication,slot:Number(values.slot),active:values.active==='on'};
    if(removeImage==='on')values.image='';
    if(imageFile?.size)values.image=await publicationImage(imageFile);
   }
   await call(kind,{...values,id:editing?.id||''});
   await manage(kind);
   status.textContent='Kayıt kaydedildi.';
  });
  if(kind==='okc'){
   const partner=form.elements.partner;
   const branch=form.elements.branch;
   const refresh=async()=>{
    const id=partner.value;
    branch.replaceChildren(el('option','Şube seçin',{value:''}));
    if(!id)return;
    const data=await call('partner?'+new URLSearchParams({id}));
    if(id!==partner.value)return;
    for(const item of data.branches)branch.append(el('option',item.name,{value:item.id}));
    if(id===editing?.partner)branch.value=editing.branch;
   };
   partner.addEventListener('change',()=>refresh().catch(error=>{status.textContent=error.message;}));
   await refresh();
  }
  const actions=row=>{
   const group=el('div','',{className:'center-toolbar'});
   const act=action=>async()=>{
    if(!confirm('İşlem uygulansın mı?'))return;
    await call(kind,{id:row.id,action});await manage(kind);
   };
   if(kind==='payments'){
    if(row.status==='pending')group.append(button('Dekontu incele',()=>{
     const verified=field('verified','Bankadaki başarılı işlemi ve tutarı kontrol ettim',{type:'checkbox',required:true});
     const amount=field('verifiedAmount','Dekonttaki tutar (₺)',{inputMode:'decimal'});
     content.replaceChildren(button('Ödemelere dön',()=>manage(kind)),el('h3',row.reference),
      el('p',(names.get(row.partner)||'Bayi')+' · '+row.amount+' ₺'),
      makeForm([amount,verified],row.plan?'Onayla ve abonelik dönemini aç':'Onayla',async values=>{
       await call(kind,{id:row.id,action:'approved',verified:values.verified==='on',verifiedAmount:values.verifiedAmount});
       await manage(kind);status.textContent='Ödeme incelemesi kaydedildi.';
      }));
    }),button('Reddet',act('rejected')));
   }else group.append(button('Düzenle',()=>manage(kind,row)),button('Sil',act('delete')));
   return group;
  };
  const extra=kind==='payments'?['Durum','İnceleyen']:optionalPartner?['Konum','Durum','Başlangıç','Bitiş','Görsel']:[];
  const entries=paginate(rows,page=>table([...fields.map(([,label])=>label),...extra,'İşlem'],page.map(row=>[
   ...fields.map(([key])=>key==='partner'?names.get(row.partner)||(row.partner?'Bayi bulunamadı':'Tüm bayiler'):row[key]),
   ...(kind==='payments'?[{pending:'Bekliyor',approved:'Onaylandı',rejected:'Reddedildi'}[row.status],row.reviewedBy]:optionalPartner?[row.slot===0?'Üst duyuru':'Kutu '+(row.slot??1),row.active===false?'Taslak':Number(row.startsAt)>Date.now()/1000?'Planlandı':'Yayında',row.startLocal||'Hemen',row.endLocal||'Süresiz',row.image?el('img','',{src:row.image,alt:'Yayın görseli',width:100}):'—']:[]),actions(row)
  ])));
  content.replaceChildren();
  if(optionalPartner){
   const summary=el('div','',{className:'center-metrics'});
   const slots=kind==='announcements'?[0,1,2,3]:[1,2,3];
   for(const slot of slots){
    const published=rows.filter(row=>(row.slot??1)===slot&&row.active!==false&&!(Number(row.startsAt)>Date.now()/1000));
    const card=el('section','',{className:'center-metric'});
    card.append(el('strong',slot===0?'Üst duyuru':'Kutu '+slot),el('small',published.length+' yayında'));
    if(!published.length)card.append(el('p','Boş'));
    for(const row of published){
     card.append(button((row.title||row.text||'Görsel yayın').slice(0,85),()=>manage(kind,row)),
      el('small',row.partner?(names.get(row.partner)||'Bayi'):'Tüm bayiler'));
    }
    summary.append(card);
   }
   content.append(summary);
  }

  if(kind==='payments')content.append(el('p','Banka dekontunu kontrol ederek onaylayın. Paket ve tarihler seçildiyse onayla birlikte abonelik dönemi oluşturulur.'));
  if(kind==='okc')content.append(el('p','Bayi ve şubeye göre cihaz envanteri. Mali işlem başlatmak için üreticinin etkin bağlantısı gerekir.'));
  content.append(entries,el('h3',editing?'Kaydı düzenle':'Yeni kayıt'),form);
  if(editing)content.append(button('Düzenlemeyi iptal et',()=>manage(kind)));
 }
 async function backup(importing){
  const picker=partnerPicker('Bayi');
  const partner=picker.wrapper;
  const branch=selectField('branch',importing?'Hedef şube':'Şube',[['','Önce bayi seçin']]);
  const select=branch.querySelector('select');
  const target=picker.select;
  const input=picker.input;
  const lookup=document.createDocumentFragment();
  let selectedBranches=[],branchSeq=0;
  function showBranches(){
   const prior=select.value;
   const query=input.value.trim().toLocaleLowerCase('tr');
   const matching=selectedBranches.filter(row=>row.name.toLocaleLowerCase('tr').includes(query));
   const choices=matching.length?matching:selectedBranches;
   select.replaceChildren(el('option',importing?'Şube seçin':'Tüm bayi',{value:''}));
   for(const item of choices)select.append(el('option',item.name,{value:item.id}));
   branch.hidden=selectedBranches.length===1;
   select.value=branch.hidden?selectedBranches[0].id:choices.some(row=>row.id===prior)?prior:(matching.length===1&&query?matching[0].id:'');
  }
  target.addEventListener('change',async()=>{
   const id=target.value,my=++branchSeq;
   selectedBranches=[];showBranches();
   if(!id)return;
   try{
    const data=await call('partner?'+new URLSearchParams({id}));
    if(my!==branchSeq)return;
    selectedBranches=(data.branches||[]).filter(row=>!importing||row.status!=='Pasif'&&!row.sharedWith);
    showBranches();
   }catch(error){status.textContent=error.message;}
  });
  if(!importing){
   content.replaceChildren(el('p','Bayi çalışma alanını veya seçilen şubenin kayıtlarını JSON olarak indirin. Ortak şubelerde paylaşılan veri alanı kullanılır.'),
    makeForm([lookup,partner,branch],'JSON yedeğini indir',async values=>{
     // Büyük klinik yedeği tarayıcıda ayrıştırılmadan doğrudan dosyaya yazılır.
     const response=await fetch('/api/cpanel-center/backup?'+new URLSearchParams({id:values.partner,branch:values.branch}),{headers:{'X-VeTNet-Scope':session.scopeId}});
     if(!response.ok){let message='Yedek alınamadı (HTTP '+response.status+').';try{message=(await response.json()).error||message;}catch{}throw Error(message);}
     const href=URL.createObjectURL(await response.blob());
     el('a','',{href,download:['VetZimo',values.partner,values.branch,'yedek.json'].filter(Boolean).join('-')}).click();
     setTimeout(()=>URL.revokeObjectURL(href),1000);
    }));
   return;
  }
  const upload=field('backup','VetZimo JSON yedeği veya aktarım parçaları',{type:'file',accept:'.json,application/json',multiple:true});
  const file=upload.querySelector('input');
  const result=el('div');
  const names={clients:'Müşteriler',patients:'Hastalar',suppliers:'Tedarikçiler',products:'Ürünler ve hizmetler',
   vaccineCatalog:'Aşı tanımları',followups:'Aşı kayıtları',stockLots:'Stok partileri',stockMoves:'Stok hareketleri',
   appointments:'Randevular',exams:'Muayeneler',sales:'Satışlar',collections:'Tahsilatlar'};
  const form=makeForm([lookup,partner,branch,upload],'Önizle',async values=>{
   result.replaceChildren();
   const files=[...file.files].sort((a,b)=>a.name.localeCompare(b.name,'tr',{numeric:true}));
   if(!files.length)throw Error('JSON dosyası seçin.');
   if(files.some(item=>item.size>15000000))throw Error('Her dosya en fazla 15 MB olabilir.');
   const parts=[];
   for(const item of files){
    let data;
    try{data=JSON.parse(await item.text());}catch{throw Error(item.name+': JSON okunamadı.');}
    parts.push({name:item.name,data});
   }
   if(parts.every(part=>part.data.format==='vetnet-kolayvet-v1')){
    if(!values.branch)throw Error('Hedef şubeyi seçin.');
    const path='external-import?'+new URLSearchParams({id:values.partner});
    const totals={};
    for(const part of parts)for(const [key,rows] of Object.entries(part.data.records||{}))totals[key]=(totals[key]||0)+(Array.isArray(rows)?rows.length:0);
    const first=await call(path,{data:parts[0].data,branch:values.branch,preview:true});
    result.append(el('p',parts.length+' parça dosya okundu. İlk parça doğrulandı; diğer parçalar sırayla doğrulanıp aktarılır. Aynı dosyalar tekrar yüklenirse kayıtlar yinelenmez.'),
     table(['Kayıt türü','Dosyalardaki kayıt'],Object.entries(totals).map(([key,count])=>[names[key]||key,count.toLocaleString('tr-TR')])));
    const progress=el('div');
    progress.setAttribute('role','status');
    const run=button(parts.length>1?'Tüm parçaları sırayla aktar':'Aktar veya güncelle',async()=>{
     run.disabled=true;
     const sum={};
     try{
      for(const [index,part] of parts.entries()){
       progress.textContent=(index+1)+' / '+parts.length+' · '+part.name+' aktarılıyor…';
       const payload={data:part.data,branch:values.branch};
       const preview=index===0&&first?first:await call(path,{...payload,preview:true});
       await call(path,{...payload,revision:preview.revision});
       for(const [key,row] of Object.entries(preview.counts))if(row.added||row.updated||row.unchanged){
        sum[key]??={added:0,updated:0,unchanged:0};
        for(const k of ['added','updated','unchanged'])sum[key][k]+=row[k];
       }
      }
      progress.replaceChildren(el('p','Aktarım tamamlandı.'),table(['Kayıt türü','Yeni','Güncellendi','Aynı'],
       Object.entries(sum).map(([key,row])=>[names[key]||key,row.added,row.updated,row.unchanged])));
     }catch(error){
      progress.textContent='Aktarım durdu: '+error.message+' Kaydedilen parçalar korunur; aynı dosyalarla tekrar başlatabilirsiniz.';
      run.disabled=false;
     }
    });
    result.append(run,progress);
    return;
   }
   if(parts.length!==1)throw Error('VetZimo yedeğini tek dosya olarak seçin.');
   const data=parts[0].data;
   const path='import?'+new URLSearchParams({id:values.partner});
   const {added}=await call(path,{backup:data,preview:true});
   result.append(el('p',added.clients+' yeni müşteri ve '+added.patients+' yeni hasta bulundu.'));
   if(added.clients+added.patients>0)result.append(button('İçe aktarmayı onayla',async()=>{
    const saved=await call(path,{backup:data});
    result.textContent=saved.added.clients+' müşteri ve '+saved.added.patients+' hasta eklendi.';
   }));
  });
  form.addEventListener('change',()=>result.replaceChildren());
  content.replaceChildren(el('p','VetZimo JSON yedeğini veya Kolayvet dışa aktarımından hazırlanmış VetZimo aktarım JSON dosyasını seçin.'),form,result);
 }
 async function list(){
  // Doğrudan bağlantı (?tab=bayiler&bayi=ID&bolum=...) ilk açılışta o bayinin merkezini açar.
  if(!hubOpened){hubOpened=true;const direct=params.get('bayi');if(direct&&/^[A-Za-z0-9_-]{1,80}$/.test(direct))return detail(direct,params.get('bolum')||'ozet');}
  hubClose();
  content.replaceChildren();
  const search=field('search','Bayi ara',{type:'search',required:false,maxLength:120}),results=el('div');
  const state=selectField('status','Bayi durumu',[['','Tümü'],['active','Etkin'],['closed','Kapalı']]);
  const filter=state.querySelector('select');
  const input=search.querySelector('input');
  const summary=el('p','',{className:'muted'});
  summary.setAttribute('role','status');
  let sequence=0,timer;
  async function draw(page=1){
   const request=++sequence;
   summary.textContent='Bayiler yükleniyor…';
   try {
    const data=await call('partners?'+new URLSearchParams({page,q:input.value.trim(),status:filter.value}));
    if(request!==sequence||!results.isConnected)return;
    results.replaceChildren(table(['Bayi','Şube','Kullanıcı','Müşteri','Hasta','Durum'],data.partners.map(p=>[
     button(p.name,()=>detail(p.id)),p.branches,p.users,p.clients,p.patients,Number(p.active)?'Etkin':'Kapalı'
    ])));
    summary.textContent=data.total===0?'Aramanıza uyan bayi yok.':data.total+' bayi · Sayfa '+data.page+' / '+data.pages;
    if(data.pages>1){
     const controls=el('nav','',{className:'center-toolbar'});
     controls.setAttribute('aria-label','Bayi liste sayfaları');
     const previous=button('Önceki sayfa',()=>draw(data.page-1));
     const next=button('Sonraki sayfa',()=>draw(data.page+1));
     previous.disabled=data.page<=1;
     next.disabled=data.page>=data.pages;
     controls.append(previous,next);results.append(controls);
    }
   } catch(error) {
    if(request!==sequence||!results.isConnected)return;
    summary.textContent=error.message;
    results.replaceChildren(button('Yeniden dene',()=>draw(page)));
   }
  }
  input.addEventListener('input',()=>{
   ++sequence;clearTimeout(timer);timer=setTimeout(()=>draw(),250);
  });
  filter.addEventListener('change',()=>{clearTimeout(timer);draw();});
  const controls=el('div','',{className:'center-columns'});controls.append(search,state);content.append(controls,summary,results);
  // Takip zamanı gelen bayi notları: tek dokunuşla ilgili Bayi Merkezi'nin Notlar bölümü açılır.
  call('partner-hub?due=1').then(({due})=>{
   if(!due?.length||!summary.isConnected)return;
   const strip=el('div','',{className:'center-alerts',role:'status'});
   strip.append(el('strong','⏰ Takip zamanı gelen '+due.length+' bayi notu'));
   for(const n of due.slice(0,8)){const b=el('button',n.name+' · '+String(n.body).slice(0,60),{type:'button',className:'secondary'});b.addEventListener('click',()=>detail(n.partner_id,'notlar').catch(e=>{status.textContent=e.message;}));strip.append(b);}
   controls.before(strip);
  }).catch(()=>{});
  const add=el('details');add.append(el('summary','+ Bayi oluştur'));
  let demoPlans=[];try{demoPlans=(await call('plans')).plans||[];}catch{}
  const demoPlan=selectField('plan','Demo paketi',demoPlans.filter(p=>p.id!=='ucretsiz').map(p=>[p.id,p.name]));
  const pro=demoPlans.find(p=>p.id==='pro');if(pro)demoPlan.querySelector('select').value='pro';
  add.append(makeForm([field('name','Bayi / klinik adı',{maxLength:160}),field('phone','Yetkili cep telefonu',{type:'tel'}),field('email','Bayi e-postası',{type:'email'}),
   demoPlan,field('demoDays','Demo süresi (gün) · 0 = demo başlatma, dönemi sonra tanımla',{type:'number',min:0,max:365,value:14}),
   el('p','Demo süresi girilirse bayi ilk girişinden itibaren üstte kalan gün ve son tarih uyarısını görür.',{className:'muted'})],'Bayi oluştur',async values=>{
   const result=await call('partners',{...values,demoDays:Number(values.demoDays||0)});partnersCache=null;await list();
   // Hoş geldin mesajı: kullanıcı adı + tek kullanımlık bağlantı (şifre belirleme ve VetZimo Kullanım Sözleşmesi imzası).
   const box=el('div','',{className:'center-welcome'});
   const text=el('textarea','',{rows:7,readOnly:true,value:result.welcome});
   const copy=button('Mesajı kopyala',async()=>{try{await navigator.clipboard.writeText(result.welcome);status.textContent='Mesaj kopyalandı.'}catch{text.select()}});
   const wa=el('a','WhatsApp ile gönder',{className:'button',target:'_blank',rel:'noopener',href:'https://wa.me/'+String(result.phone||'').replace(/\D/g,'')+'?text='+encodeURIComponent(result.welcome)});
   box.append(el('h3','Bayi oluşturuldu · hoş geldin mesajı'),el('p',result.mail==='accepted'?'Mesaj bayinin e-posta adresine gönderildi. Ayrıca WhatsApp veya SMS ile iletebilirsiniz.':'Bu mesajı yalnızca kimliği doğrulanan bayi yetkilisine iletin. Bağlantı 72 saat geçerlidir; sözleşme imzalanmadan hesap açılmaz.',{className:'muted'}),text,copy,wa);
   content.prepend(box);status.textContent='Bayi oluşturuldu.';
  }));content.append(add);await draw();
 }
 // ===== Bayi Merkezi: bir bayinin tüm işlemleri tek sayfada (üstte sabit bayi kartı + bölüm sekmeleri). =====
 const hubSections=[['ozet','Özet','📊'],['finans','Gelir · gider · kâr','📈'],['odemeler','Ödemeler ve tahsilatlar','💳'],['destek','Destek talepleri','🎧'],['islemler','Son işlemler','🕒'],['paketler','Aldığı paketler','🧾'],['paket','Paket ve süre','📦'],['ek-paket','Ek paket ve SMS','✉️'],['ekip','Ekip ve yetkiler','👥'],['demo','Demo geçmişi','🧪'],['notlar','Notlar','📝'],['hesap','Hesap durumu','🛡️']];
 let hubBar=null,hubOpened=false;
 const hubCss=()=>{
  if(document.getElementById('ph-css'))return;
  const st=document.createElement('style');st.id='ph-css';
  st.textContent=`.ph-bar{display:grid;gap:14px;margin:0 0 14px;padding:18px 20px;border-radius:18px;background:var(--admin-card,#fff);border:1px solid var(--admin-line,#d9e3dc);box-shadow:0 6px 22px rgba(15,40,30,.06);position:relative;overflow:hidden}
.ph-bar:before{content:"";position:absolute;inset:0 0 auto;height:4px;background:linear-gradient(90deg,var(--admin-brand,#215c45),color-mix(in srgb,var(--admin-brand,#215c45) 35%,#38bdf8))}
.ph-top{display:flex;flex-wrap:wrap;gap:14px;align-items:center;justify-content:space-between}
.ph-id{display:flex;gap:14px;align-items:center;min-width:0}
.ph-av{flex:none;width:54px;height:54px;border-radius:16px;display:grid;place-items:center;font:700 22px/1 inherit;color:#fff;background:linear-gradient(135deg,var(--admin-brand,#215c45),color-mix(in srgb,var(--admin-brand,#215c45) 55%,#0ea5e9))}
.ph-id h2{margin:0;font-size:clamp(18px,2.4vw,24px);line-height:1.2;overflow-wrap:anywhere}
.ph-meta{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
.ph-tag{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;background:color-mix(in srgb,var(--admin-ink,#142c25) 7%,transparent);color:var(--admin-ink,#142c25);white-space:nowrap}
.ph-tag.ok{background:color-mix(in srgb,#16a34a 14%,transparent);color:#15803d}.ph-tag.warn{background:color-mix(in srgb,#f59e0b 18%,transparent);color:#b45309}.ph-tag.bad{background:color-mix(in srgb,#dc2626 14%,transparent);color:#b91c1c}
.center-dark .ph-tag.ok{color:#86efac}.center-dark .ph-tag.warn{color:#fcd34d}.center-dark .ph-tag.bad{color:#fca5a5}
.ph-contact{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.ph-contact a,.ph-contact button{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:6px 12px;border-radius:10px;border:1px solid var(--admin-line,#d9e3dc);background:transparent;color:var(--admin-ink,#142c25);text-decoration:none;font:600 13px/1.2 inherit;cursor:pointer}
.ph-contact a:hover,.ph-contact button:hover{border-color:var(--admin-brand,#215c45)}
.ph-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:8px}
.ph-act{display:grid;gap:8px;padding:12px 14px;border-radius:12px;border:1px solid #f59e0b;background:#fffbeb;color:#78350f}.ph-act p{margin:0}.ph-act>button{justify-self:start;min-height:36px;padding:6px 14px;border-radius:10px;border:0;background:#d97706;color:#fff;font-weight:600;cursor:pointer}.ph-act>button:disabled{opacity:.6;cursor:wait}.ph-act-out{display:grid;gap:6px;font-size:13px}.ph-act-link{display:flex;gap:6px;flex-wrap:wrap}.ph-act-link input{flex:1 1 220px;min-width:0;padding:6px 8px;border-radius:8px;border:1px solid #d6d3d1;font:12px ui-monospace,monospace}.ph-act-link button{min-height:32px;padding:5px 12px;border-radius:8px;border:1px solid #d97706;background:#fff;color:#92400e;cursor:pointer}.ph-act-err{color:#b91c1c;font-weight:600}.center-dark .ph-act{background:#2a1d06;color:#fde68a;border-color:#b45309}.center-dark .ph-act-link input{background:#1c1917;color:#e7e5e4;border-color:#57534e}.center-dark .ph-act-link button{background:#1c1917;color:#fcd34d}.center-dark .ph-act-err{color:#fca5a5}
.ph-kpi{padding:10px 12px;border-radius:12px;border:1px solid var(--admin-line,#d9e3dc);min-width:0}
.ph-kpi b{display:block;font-size:20px;font-variant-numeric:tabular-nums;line-height:1.2;overflow-wrap:anywhere}.ph-kpi span{font-size:12px;color:var(--admin-muted,#4f645a)}
.ph-kpi.warn b{color:#b45309}.ph-kpi.bad b{color:#b91c1c}.center-dark .ph-kpi.warn b{color:#fcd34d}.center-dark .ph-kpi.bad b{color:#fca5a5}
.ph-nav{display:flex;flex-wrap:wrap;gap:6px;padding:2px 0 4px}
.ph-nav button{flex:none;display:inline-flex;align-items:center;gap:6px;min-height:38px;padding:7px 12px;border-radius:999px;border:1px solid var(--admin-line,#d9e3dc);background:transparent;color:var(--admin-ink,#142c25);font:600 13px/1 inherit;cursor:pointer;white-space:nowrap}
.ph-nav button[aria-current="true"]{background:var(--admin-brand,#215c45);border-color:var(--admin-brand,#215c45);color:var(--admin-card,#fff)}
.ph-nav button .n{min-width:18px;padding:1px 6px;border-radius:999px;font-size:11px;background:#dc2626;color:#fff}
.ph-sec-title{display:flex;flex-wrap:wrap;gap:8px;align-items:baseline;justify-content:space-between;margin:0 0 10px}.ph-sec-title h3{margin:0}
.ph-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:12px;margin:0 0 14px}
.ph-card{border:1px solid var(--admin-line,#d9e3dc);border-radius:14px;padding:14px 16px;min-width:0;background:var(--admin-card,#fff)}
.ph-card h4{margin:0 0 8px;font-size:15px}.ph-card p{margin:4px 0}
.ph-quick{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:8px;margin:0 0 14px}
.ph-quick button{display:grid;gap:3px;text-align:left;padding:12px 14px;border-radius:12px;border:1px solid var(--admin-line,#d9e3dc);background:color-mix(in srgb,var(--admin-brand,#215c45) 5%,var(--admin-card,#fff));color:var(--admin-ink,#142c25);cursor:pointer;font:inherit}
.ph-quick button b{font-size:14px}.ph-quick button small{color:var(--admin-muted,#4f645a)}.ph-quick button:hover{border-color:var(--admin-brand,#215c45)}
.ph-notes{display:grid;gap:8px;margin-top:12px}
.ph-note{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:start;padding:12px 14px;border-radius:12px;border:1px solid var(--admin-line,#d9e3dc);border-left:4px solid var(--admin-brand,#215c45)}
.ph-note.due{border-left-color:#f59e0b;background:color-mix(in srgb,#f59e0b 7%,transparent)}.ph-note.done{opacity:.6}.ph-note.done p{text-decoration:line-through}
.ph-note p{margin:0 0 4px;white-space:pre-wrap;overflow-wrap:anywhere}.ph-note small{color:var(--admin-muted,#4f645a)}
.ph-note-act{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
.ph-note-form{display:grid;grid-template-columns:minmax(0,1fr) 200px auto auto;gap:8px;align-items:end}
.ph-note-form textarea{min-height:44px;resize:vertical}.ph-note-form label{display:grid;gap:4px;font-size:13px}
.ph-tl{list-style:none;margin:0;padding:0 0 0 14px;border-left:2px solid var(--admin-line,#d9e3dc);display:grid;gap:10px}
.ph-tl li{position:relative}.ph-tl li:before{content:"";position:absolute;left:-21px;top:5px;width:12px;height:12px;border-radius:50%;background:var(--admin-brand,#215c45);border:2px solid var(--admin-card,#fff)}
.ph-tl small{color:var(--admin-muted,#4f645a)}
.ph-addon .ax-intro,.ph-addon .ax-search{display:none}
.ph-alert{position:relative;display:grid;gap:10px;padding:14px 16px 14px 20px;border-radius:14px;border:2px solid #f97316;background:linear-gradient(120deg,#fff7ed,#fee2e2);color:#7c2d12;box-shadow:0 8px 26px rgba(234,88,12,.18);overflow:hidden}
.ph-alert:before{content:"";position:absolute;inset:0 auto 0 0;width:6px;background:repeating-linear-gradient(-45deg,#ea580c 0 8px,#facc15 8px 16px)}
.ph-alert-head{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between}
.ph-alert-head strong{display:inline-flex;align-items:center;gap:8px;font-size:15px;letter-spacing:.02em;text-transform:uppercase}
.ph-alert-icon{display:inline-grid;place-items:center;width:30px;height:30px;border-radius:50%;background:#ea580c;color:#fff;font-size:16px;animation:ph-pulse 1.8s ease-in-out infinite}
@keyframes ph-pulse{0%,100%{box-shadow:0 0 0 0 rgba(234,88,12,.55)}50%{box-shadow:0 0 0 9px rgba(234,88,12,0)}}
@media(prefers-reduced-motion:reduce){.ph-alert-icon{animation:none}}
.ph-alert-item{padding:10px 12px;border-radius:10px;background:rgba(255,255,255,.72);border:1px solid rgba(234,88,12,.28)}
.ph-alert-item p{margin:0 0 4px;font-weight:600;white-space:pre-wrap;overflow-wrap:anywhere;color:#431407}.ph-alert-item small{color:#9a3412}
.ph-alert-act{display:flex;flex-wrap:wrap;gap:6px}.ph-alert-act button{min-height:32px;padding:5px 12px;border-radius:9px;border:1px solid #ea580c;background:#fff;color:#9a3412;font:600 12px/1 inherit;cursor:pointer}
.ph-alert-act button.primary{background:#ea580c;color:#fff}
.center-dark .ph-alert{background:linear-gradient(120deg,#431407,#450a0a);color:#fed7aa;border-color:#fb923c}.center-dark .ph-alert-item{background:rgba(0,0,0,.25);border-color:rgba(251,146,60,.35)}
.center-dark .ph-alert-item p{color:#ffedd5}.center-dark .ph-alert-item small{color:#fdba74}.center-dark .ph-alert-act button{background:transparent;color:#fed7aa}.center-dark .ph-alert-act button.primary{background:#ea580c;color:#fff}
.ph-chips{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.ph-chips button{min-height:34px;padding:6px 12px;border-radius:999px;border:1px solid var(--admin-line,#d9e3dc);background:transparent;color:var(--admin-ink,#142c25);font:600 13px/1 inherit;cursor:pointer}
.ph-chips button[aria-pressed="true"]{background:var(--admin-ink,#142c25);color:var(--admin-card,#fff);border-color:var(--admin-ink,#142c25)}
.ph-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:end;justify-content:space-between;margin:0 0 12px}.ph-toolbar label{display:grid;gap:4px;font-size:13px}
.ph-range{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:0 0 12px}.ph-range label{display:grid;gap:4px;font-size:13px}
.ph-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,160px),1fr));gap:10px;margin:0 0 14px}
.ph-stat{padding:12px 14px;border-radius:14px;border:1px solid var(--admin-line,#d9e3dc);background:var(--admin-card,#fff);min-width:0}
.ph-stat span{display:block;font-size:12px;color:var(--admin-muted,#4f645a)}.ph-stat b{display:block;margin:3px 0;font-size:clamp(17px,2vw,22px);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.ph-stat small{font-size:12px;color:var(--admin-muted,#4f645a)}.ph-stat small.up{color:#15803d}.ph-stat small.down{color:#b91c1c}
.ph-stat.inc{border-top:3px solid var(--ph-inc)}.ph-stat.exp{border-top:3px solid var(--ph-exp)}.ph-stat.net{border-top:3px solid var(--admin-brand,#215c45)}
.ph-stat b.neg{color:#b91c1c}.center-dark .ph-stat b.neg{color:#fca5a5}.center-dark .ph-stat small.up{color:#86efac}.center-dark .ph-stat small.down{color:#fca5a5}
.ph-bars{--ph-inc:#15803d;--ph-exp:#c2410c}.center-dark .ph-bars,.center-dark .ph-stats{--ph-inc:#4ade80;--ph-exp:#fb923c}
.ph-stats{--ph-inc:#15803d;--ph-exp:#c2410c}
.ph-chart{width:100%;height:auto;display:block}.ph-chart .g{stroke:var(--admin-line,#d9e3dc);stroke-width:1}.ph-chart text{fill:var(--admin-muted,#4f645a);font-size:11px}
.ph-chart .i{fill:var(--ph-inc)}.ph-chart .e{fill:var(--ph-exp)}.ph-chart rect.hit{fill:transparent}.ph-chart g.col:hover rect.hit{fill:color-mix(in srgb,var(--admin-ink,#142c25) 6%,transparent)}
.ph-legend{display:flex;flex-wrap:wrap;gap:14px;font-size:12px;color:var(--admin-muted,#4f645a);margin:4px 0 8px}.ph-legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:6px;vertical-align:-1px}
.ph-share{display:grid;gap:3px}.ph-share i{display:block;height:6px;border-radius:3px;background:var(--admin-brand,#215c45);min-width:2px}
.ph-seg{display:inline-flex;flex-wrap:wrap;gap:4px;padding:4px;border-radius:12px;background:color-mix(in srgb,var(--admin-ink,#142c25) 6%,transparent);margin:0 0 12px}
.ph-seg button{min-height:34px;padding:6px 12px;border-radius:9px;border:0;background:transparent;color:var(--admin-ink,#142c25);font:600 13px/1 inherit;cursor:pointer}.ph-seg button[aria-pressed="true"]{background:var(--admin-card,#fff);box-shadow:0 1px 4px rgba(0,0,0,.12)}
.ph-chip{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;background:color-mix(in srgb,var(--admin-ink,#142c25) 8%,transparent)}
.ph-chip.ok{background:color-mix(in srgb,#16a34a 15%,transparent);color:#15803d}.ph-chip.warn{background:color-mix(in srgb,#f59e0b 20%,transparent);color:#b45309}.ph-chip.bad{background:color-mix(in srgb,#dc2626 14%,transparent);color:#b91c1c}
.center-dark .ph-chip.ok{color:#86efac}.center-dark .ph-chip.warn{color:#fcd34d}.center-dark .ph-chip.bad{color:#fca5a5}
.ph-thread{display:grid;gap:8px;margin:8px 0 4px;padding:10px;border-radius:12px;background:color-mix(in srgb,var(--admin-ink,#142c25) 4%,transparent)}
.ph-msg{max-width:min(640px,92%);padding:9px 12px;border-radius:12px;border:1px solid var(--admin-line,#d9e3dc);background:var(--admin-card,#fff)}.ph-msg.me{justify-self:end;border-color:color-mix(in srgb,var(--admin-brand,#215c45) 40%,transparent)}
.ph-msg p{margin:4px 0 0;white-space:pre-wrap;overflow-wrap:anywhere}.ph-msg small{color:var(--admin-muted,#4f645a)}
.ph-ticket{border:1px solid var(--admin-line,#d9e3dc);border-radius:12px;padding:10px 12px;display:grid;gap:6px}
.ph-ticket-top{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between}.ph-ticket-top button.t{background:none;border:0;padding:0;font:700 15px/1.3 inherit;color:var(--admin-ink,#142c25);cursor:pointer;text-align:left}
.ph-ticket-meta{display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:12px;color:var(--admin-muted,#4f645a)}
.ph-day{margin:14px 0 6px;font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--admin-muted,#4f645a)}
.ph-act{display:grid;grid-template-columns:34px minmax(0,1fr) auto;gap:10px;align-items:center;padding:8px 10px;border-radius:10px;border:1px solid var(--admin-line,#d9e3dc);margin:0 0 6px}
.ph-act .ic{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;background:color-mix(in srgb,var(--admin-brand,#215c45) 10%,transparent)}
.ph-act b{display:block;font-size:14px;overflow-wrap:anywhere}.ph-act small{color:var(--admin-muted,#4f645a)}.ph-act time{font-size:12px;color:var(--admin-muted,#4f645a);white-space:nowrap;font-variant-numeric:tabular-nums}
.ph-note.pin{border-left-color:#ea580c;background:color-mix(in srgb,#f97316 8%,transparent)}.ph-note .pinb{display:inline-block;margin:0 0 4px;padding:1px 8px;border-radius:999px;background:#ea580c;color:#fff;font-size:11px;font-weight:700}
.ph-note>form{grid-column:1/-1}.ph-note-edit{display:grid;gap:8px}.ph-note-edit textarea{min-height:70px}
.ph-check{display:flex!important;gap:8px;align-items:center;font-size:13px}.ph-check input{width:18px;height:18px}
@media(max-width:640px){.ph-act{grid-template-columns:30px minmax(0,1fr)}.ph-act time{grid-column:2}.ph-alert{padding:12px 12px 12px 16px}}
.ph-empty{padding:18px;border:1px dashed var(--admin-line,#d9e3dc);border-radius:12px;text-align:center;color:var(--admin-muted,#4f645a)}
@media(max-width:640px){.ph-contact a,.ph-contact button{min-height:34px;padding:5px 10px;font-size:12px}.ph-nav{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:thin;margin:0 -2px}.ph-bar{padding:14px}.ph-note-form{grid-template-columns:1fr}.ph-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.ph-av{width:44px;height:44px;font-size:18px}}`;
  document.head.append(st);
 };
 const hubUrl=(id,section)=>{
  try{const u=new URL(location.href);if(id){u.searchParams.set('tab','bayiler');u.searchParams.set('bayi',id);u.searchParams.set('bolum',section);}else{u.searchParams.delete('bayi');u.searchParams.delete('bolum');}
   history.replaceState(history.state,'',u.pathname+u.search+u.hash);}catch{}
 };
 const hubClose=()=>{hubBar?.remove();hubBar=null;hubUrl('');};
 const dateTr=v=>{if(!v)return'—';const d=typeof v==='number'?new Date(v*1000):new Date(String(v).length===10?v+'T00:00:00':String(v).replace(' ','T'));return isNaN(d)?String(v):d.toLocaleDateString('tr-TR',{day:'numeric',month:'short',year:'numeric'});};
 const orderLabels={pending:'Ödeme bekleniyor',review:'Havale kontrolü',paid:'Ödendi',failed:'Başarısız',rejected:'Reddedildi',cancelled:'Bayi iptal etti'};

 const dateTimeTr=v=>{if(!v)return'—';const d=typeof v==='number'?new Date(v*1000):new Date(String(v).replace(' ','T'));return isNaN(d)?String(v):d.toLocaleString('tr-TR',{day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Istanbul'});};
 const hidePinned=new Set();
 let paySub='vetzimo',finState={period:'month',group:'',from:'',to:''};
 const moneyShort=c=>new Intl.NumberFormat('tr-TR',{notation:'compact',compactDisplay:'long',maximumFractionDigits:1}).format(Number(c)/100)+' ₺';
 const change=(cur,prev,invert=false)=>{if(prev===null||prev===undefined)return null;if(!prev)return cur?{text:'önceki dönemde hareket yok',tone:''}:null;const p=Math.round((cur-prev)*1000/Math.abs(prev))/10;return {text:(p>=0?'▲ %':'▼ %')+Math.abs(p).toLocaleString('tr-TR')+' önceki döneme göre',tone:(p>=0)!==invert?'up':'down'};};
 const bucketLabel=(key,group,long=false)=>{
  if(group==='year')return key;
  if(group==='month'){const [y,m]=key.split('-').map(Number);return new Date(y,m-1,1).toLocaleDateString('tr-TR',long?{month:'long',year:'numeric'}:{month:'short',year:'2-digit'});}
  const d=new Date(key+'T00:00:00');
  if(group==='week'){const e=new Date(d);e.setDate(e.getDate()+6);return long?d.toLocaleDateString('tr-TR',{day:'numeric',month:'short'})+' – '+e.toLocaleDateString('tr-TR',{day:'numeric',month:'short',year:'numeric'}):d.toLocaleDateString('tr-TR',{day:'numeric',month:'short'});}
  return d.toLocaleDateString('tr-TR',long?{day:'numeric',month:'long',year:'numeric',weekday:'short'}:{day:'numeric',month:'short'});
 };
 const groupNames={day:'günlük',week:'haftalık',month:'aylık',year:'yıllık'};
 // Gelir (yeşil) ve gider (turuncu) yan yana çubuklar; tek eksen, üzerine gelince dönem ayrıntısı.
 const financeChart=(series,group)=>{
  const W=760,H=250,L=62,R=10,T=12,B=30,n=Math.max(1,series.length);
  const max=Math.max(1,...series.map(r=>Math.max(r.income,r.expense)));
  const pow=Math.pow(10,Math.floor(Math.log10(max))),top=Math.ceil(max/pow/(max/pow>5?2:1))*pow*(max/pow>5?2:1);
  const y=v=>T+(H-T-B)*(1-v/top),slot=(W-L-R)/n,bw=Math.max(1.5,Math.min(16,(slot-4)/2));
  let g='';
  for(let i=0;i<=4;i++){const v=top*i/4,yy=y(v).toFixed(1);g+=`<line class="g" x1="${L}" x2="${W-R}" y1="${yy}" y2="${yy}"/><text x="${L-6}" y="${(+yy+4).toFixed(1)}" text-anchor="end">${moneyShort(v)}</text>`;}
  const every=Math.ceil(n/10);let bars='';
  series.forEach((r,i)=>{
   const cx=L+slot*i+slot/2,hi=Math.max(r.income?1:0,(H-B)-y(r.income)),he=Math.max(r.expense?1:0,(H-B)-y(r.expense));
   const tip=bucketLabel(r.key,group,true)+'\nGelir: '+currency(r.income)+'\nGider: '+currency(r.expense)+'\nNet: '+currency(r.income-r.expense);
   bars+=`<g class="col"><title>${tip}</title><rect class="hit" x="${(L+slot*i).toFixed(1)}" y="${T}" width="${slot.toFixed(1)}" height="${H-T-B}"/>`+
    `<rect class="i" x="${(cx-bw-1).toFixed(1)}" y="${(H-B-hi).toFixed(1)}" width="${bw.toFixed(1)}" height="${hi.toFixed(1)}" rx="${Math.min(3,bw/2).toFixed(1)}"/>`+
    `<rect class="e" x="${(cx+1).toFixed(1)}" y="${(H-B-he).toFixed(1)}" width="${bw.toFixed(1)}" height="${he.toFixed(1)}" rx="${Math.min(3,bw/2).toFixed(1)}"/></g>`;
   if(i%every===0)bars+=`<text x="${cx.toFixed(1)}" y="${H-10}" text-anchor="middle">${bucketLabel(r.key,group)}</text>`;
  });
  const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
  svg.setAttribute('viewBox',`0 0 ${W} ${H}`);svg.setAttribute('class','ph-chart');svg.setAttribute('role','img');
  svg.setAttribute('aria-label',(groupNames[group]||'')+' gelir ve gider grafiği');svg.innerHTML=g+`<line class="g" x1="${L}" x2="${W-R}" y1="${H-B}" y2="${H-B}"/>`+bars;
  return svg;
 };
 const csvDownload=(name,head,rows)=>{
  const esc=v=>{const t=String(v??'');return /[";\n]/.test(t)?'"'+t.replace(/"/g,'""')+'"':t;};
  const blob=new Blob(['﻿'+[head,...rows].map(r=>r.map(esc).join(';')).join('\n')],{type:'text/csv;charset=utf-8'});
  const a=el('a','',{href:URL.createObjectURL(blob),download:name});document.body.append(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove();},500);
 };
 const statCard=(label,value,cls='',sub=null,neg=false)=>{const c=el('div','',{className:'ph-stat'+(cls?' '+cls:'')});const b=el('b',value);if(neg)b.className='neg';c.append(el('span',label),b);if(sub)c.append(el('small',sub.text,{className:sub.tone||''}));return c;};
 // Kasa/muhasebe hareketleri: özet kartlar, grafik ve (tam görünümde) dönem, hareket türü ve şube kırılımları.
 const financeView=(f,full,branchNames)=>{
  const t=f.totals,p=f.previous,net=t.income-t.expense;
  const stats=el('div','',{className:'ph-stats'});
  stats.append(statCard('Gelir',currency(t.income),'inc',change(t.income,p?.income)),statCard('Gider',currency(t.expense),'exp',p?change(t.expense,p.expense,true):null),
   statCard('Net kâr',currency(net),'net',p?change(net,p.net):null,net<0),statCard('Kâr marjı',t.margin===null?'—':'%'+Number(t.margin).toLocaleString('tr-TR'),'',{text:t.margin===null?'gelir yok':net>=0?'kârlı':'zararda',tone:net>=0?'up':'down'}),
   statCard('İşlem sayısı',Number(t.count).toLocaleString('tr-TR')),statCard('Günlük ortalama gelir',currency(Math.round(t.income/Math.max(1,f.days)))));
  const caption=dateTr(f.from)+' – '+dateTr(f.to)+' · '+groupNames[f.group]+' kırılım';
  const chartCard=el('section','',{className:'ph-card ph-bars'});
  const legend=el('div','',{className:'ph-legend'});
  for(const [cls,label] of [['i','Gelir'],['e','Gider']]){const s=el('span');const i=el('i');i.style.background=cls==='i'?'var(--ph-inc)':'var(--ph-exp)';s.append(i,label);legend.append(s);}
  chartCard.append(el('h4','Gelir ve gider · '+caption),legend,t.count?financeChart(f.series,f.group):el('p','Bu dönemde kasa hareketi yok.',{className:'ph-empty'}));
  if(!full)return [stats,chartCard];
  const rows=[...f.series].reverse().filter(r=>r.income||r.expense);
  const periodTable=paginate(rows,page=>table(['Dönem','Gelir','Gider','Net','Marj'],page.map(r=>{const n=r.income-r.expense;return [bucketLabel(r.key,f.group,true),currency(r.income),currency(r.expense),currency(n),r.income?'%'+(Math.round(n*1000/r.income)/10).toLocaleString('tr-TR'):'—'];})));
  const totalMove=f.sources.reduce((a,r)=>a+r.income+r.expense,0)||1;
  const sourceTable=table(['Hareket türü','Gelir','Gider','Adet','Pay'],f.sources.map(r=>{const share=el('div','',{className:'ph-share'});const bar=el('i');bar.style.width=Math.round((r.income+r.expense)*100/totalMove)+'%';share.append(el('small','%'+Math.round((r.income+r.expense)*100/totalMove)),bar);return [r.label,currency(r.income),currency(r.expense),r.count,share];}));
  const branchTable=table(['Şube','Gelir','Gider','Net'],f.branches.map(r=>[branchNames.get(r.branch)||r.branch,currency(r.income),currency(r.expense),currency(r.income-r.expense)]));
  const exportBtn=button('⬇︎ Excel için indir (CSV)',()=>csvDownload('bayi-gelir-gider-'+f.from+'_'+f.to+'.csv',['Tarih','Şube','Hareket türü','Tutar (TL)'],f.entries.map(r=>[r.entry_date,branchNames.get(r.branch_id)||r.branch_id,financeLabels[r.source_type]||r.source_type,(r.amount_cents/100).toFixed(2).replace('.',',')])));
  const grid=el('div','',{className:'ph-grid'});
  const c1=el('section','',{className:'ph-card'});c1.append(el('h4','Hareket türlerine göre'),sourceTable);
  const c2=el('section','',{className:'ph-card'});c2.append(el('h4','Şubelere göre'),branchTable);
  grid.append(c1,c2);
  const periods=el('section','',{className:'ph-card'});periods.append(el('h4','Dönem dönem kârlılık ('+groupNames[f.group]+')'),rows.length?periodTable:el('p','Hareket yok.',{className:'ph-empty'}));
  const last=el('section','',{className:'ph-card'});
  last.append(el('div','',{className:'ph-sec-title'}),f.entries.length?paginate(f.entries,page=>table(['Tarih','Kayıt saati','Şube','Hareket türü','Tutar'],page.map(r=>[dateTr(r.entry_date),dateTimeTr(r.created),branchNames.get(r.branch_id)||r.branch_id,financeLabels[r.source_type]||r.source_type,currency(r.amount_cents)]))):el('p','Hareket yok.',{className:'ph-empty'}));
  last.firstChild.append(el('h4','Tüm hareketler ('+f.entries.length+(f.entries.length>=500?'+, en yeni 500':'')+')'),exportBtn);
  return [stats,chartCard,periods,grid,last];
 };
 const periodChips=(state,onChange)=>{
  const wrap=el('div','',{className:'ph-chips',role:'group'});wrap.setAttribute('aria-label','Dönem');
  for(const [key,label] of [['day','Bugün'],['week','Bu hafta'],['month','Bu ay'],['year','Bu yıl'],['all','Tüm zamanlar'],['custom','Tarih aralığı']]){
   const b=el('button',label,{type:'button'});b.setAttribute('aria-pressed',String(state.period===key));
   b.addEventListener('click',()=>{state.period=key;for(const x of wrap.children)x.setAttribute('aria-pressed',String(x===b));onChange(key);});wrap.append(b);
  }
  return wrap;
 };
 async function detail(id,section='ozet'){
  if(!hubSections.some(([key])=>key===section))section='ozet';
  // Başka sayfadan (Gelişmiş Panel, Abonelikler) açılırsa Bayiler sayfasındaki Bayi Merkezi'ne geçilir.
  if(tab[0]!=='bayiler'&&tabs.some(([key])=>key==='bayiler')){location.href=url('bayiler',{bayi:id,bolum:section});return;}
  hubCss();
  const q=new URLSearchParams({id});
  const [data,hub]=await Promise.all([call('partner?'+q),call('partner-hub?'+q).catch(error=>({error:error.message}))]);
  const p=data.partner,active=Boolean(Number(p.active));
  const cur=hub.current||null,left=typeof hub.daysLeft==='number'?hub.daysLeft:null;
  const notes=hub.notes||[],today=new Date().toLocaleDateString('sv-SE',{timeZone:'Europe/Istanbul'});
  const dueNotes=notes.filter(n=>!n.done&&n.remind_on&&n.remind_on<=today).length;
  const pinnedNotes=notes.filter(n=>n.pinned&&!n.done);
  const sections=hubSections.filter(([key])=>key!=='destek'||hub.canSupport);
  if(!sections.some(([key])=>key===section))section='ozet';
  // --- Sabit bayi kartı ---
  const bar=el('section','',{className:'ph-bar'});bar.setAttribute('aria-label','Bayi kartı');
  const topRow=el('div','',{className:'ph-top'});
  const idBox=el('div','',{className:'ph-id'});
  const meta=el('div','',{className:'ph-meta'});
  meta.append(el('span',p.code||'—',{className:'ph-tag',title:'Bayi kodu'}),el('span',active?'● Etkin':'● Kapalı',{className:'ph-tag '+(active?'ok':'bad')}));
  if(cur){
   const tone=left===null?'':left<0?'bad':left<=30?'warn':'ok';
   meta.append(el('span',(cur.kind==='trial'?'Deneme · ':'')+cur.plan_name,{className:'ph-tag'}),
    el('span',left===null?'':left<0?'Süresi doldu ('+dateTr(cur.ends_on)+')':left===0?'Bugün bitiyor':left+' gün kaldı · '+dateTr(cur.ends_on),{className:'ph-tag '+tone}));
  } else meta.append(el('span','Abonelik tanımlı değil',{className:'ph-tag warn'}));
  const nameBox=el('div');nameBox.style.minWidth='0';nameBox.append(el('h2',p.name),meta);
  idBox.append(el('div',(String(p.name||'B').trim()[0]||'B').toLocaleUpperCase('tr'),{className:'ph-av',ariaHidden:'true'}),nameBox);
  const contact=el('div','',{className:'ph-contact'});
  const back=el('button','← Bayi listesi',{type:'button'});back.addEventListener('click',()=>list().catch(e=>{status.textContent=e.message;}));
  contact.append(back);
  const digits=String(p.phone||'').replace(/\D/g,'');
  if(digits){
   const wa=digits.startsWith('0')?'90'+digits.slice(1):digits.length===10?'90'+digits:digits;
   contact.append(el('a','📞 '+p.phone,{href:'tel:'+digits}),el('a','💬 WhatsApp',{href:'https://wa.me/'+wa,target:'_blank',rel:'noopener'}));
  }
  if(p.email)contact.append(el('a','✉️ '+p.email,{href:'mailto:'+p.email}));
  topRow.append(idBox,contact);
  const counts=hub.counts||{branches:data.branches.length,team:0,customers:0,pending:0};
  const kpis=el('div','',{className:'ph-kpis'});
  const kpi=(value,label,tone='')=>{const k=el('div','',{className:'ph-kpi'+(tone?' '+tone:'')});k.append(el('b',String(value)),el('span',label));return k;};
  kpis.append(kpi(counts.branches,'Şube'),kpi(counts.team,'Ekip üyesi'),kpi(Number(counts.customers).toLocaleString('tr-TR'),'Hasta sahibi hesabı'),
   kpi(counts.pending,'Bekleyen üyelik',counts.pending?'warn':''),kpi(currency(hub.paidTotal||0),'Toplam ödeme'),
   kpi(hub.openOrders||0,'Bekleyen ödeme',hub.openOrders?'warn':''),kpi(dueNotes,'Hatırlatması gelen not',dueNotes?'bad':''));
  const nav=el('nav','',{className:'ph-nav'});nav.setAttribute('aria-label','Bayi bölümleri');
  const badges={odemeler:hub.openOrders||0,notlar:dueNotes+pinnedNotes.length,destek:hub.support?.open||0};
  for(const [key,label,icon] of sections){
   const b=el('button','',{type:'button'});b.dataset.section=key;
   b.append(el('span',icon,{ariaHidden:'true'}),el('span',label));
   if(badges[key])b.append(el('span',String(badges[key]),{className:'n'}));
   if(key===section)b.setAttribute('aria-current','true');
   b.addEventListener('click',async()=>{b.disabled=true;status.textContent='';delete status.dataset.tone;try{await detail(id,key);}catch(error){status.dataset.tone='error';status.textContent=error.message;}finally{b.disabled=false;}});
   nav.append(b);
  }
  // Özel notlar: bayi açılır açılmaz göze çarpan uyarı (bu oturumda gizlenebilir).
  if(pinnedNotes.length&&!hidePinned.has(id)){
   const alert=el('div','',{className:'ph-alert',role:'alert'});
   const head=el('div','',{className:'ph-alert-head'});
   const ttl=el('strong');ttl.append(el('span','!',{className:'ph-alert-icon',ariaHidden:'true'}),pinnedNotes.length>1?pinnedNotes.length+' özel not · dikkat':'Özel not · dikkat');
   const acts=el('div','',{className:'ph-alert-act'});
   const toNotes=el('button','Notları aç',{type:'button',className:'primary'});toNotes.addEventListener('click',()=>detail(id,'notlar').catch(e=>{status.textContent=e.message;}));
   const hide=el('button','Bu oturumda gizle',{type:'button'});hide.addEventListener('click',()=>{hidePinned.add(id);alert.remove();});
   acts.append(toNotes,hide);head.append(ttl,acts);alert.append(head);
   for(const n of pinnedNotes.slice(0,4)){const item=el('div','',{className:'ph-alert-item'});item.append(el('p',n.body),el('small','📅 '+dateTimeTr(n.created_at)+(n.actor?' · ✍️ '+n.actor:'')+(n.updated_at?' · düzenlendi '+dateTimeTr(n.updated_at):'')+(n.remind_on?' · ⏰ '+dateTr(n.remind_on):'')));alert.append(item);}
   if(pinnedNotes.length>4)alert.append(el('small','+'+(pinnedNotes.length-4)+' özel not daha · Notlar sekmesinde'));
   bar.append(topRow,alert,kpis,nav);
  } else bar.append(topRow,kpis,nav);
  if(hub.error)bar.append(el('p','Bayi özeti yüklenemedi: '+hub.error,{className:'muted'}));
  // Bayi yöneticisi aktivasyonu tamamlamadıysa: yeni 3 günlük bağlantı (eskiler iptal) SMS + e-posta ile; bağlantı kopyalanabilir.
  if((data.members||[]).some(m=>m.role==='dealer'&&m.status==='pending')){
   const act=el('div','',{className:'ph-act',role:'status'});
   const msg=el('p','Bayi yöneticisi hesabını henüz etkinleştirmedi. Bağlantı açılmadıysa veya süresi dolduysa yenisini gönderin; önceki bağlantılar geçersiz olur.');
   const out=el('div','',{className:'ph-act-out'});
   const send=el('button','🔁 Aktivasyon bağlantısını tekrar gönder',{type:'button',className:'primary'});
   send.addEventListener('click',async()=>{
    send.disabled=true;out.replaceChildren(el('span','Gönderiliyor…'));
    try{
     const r=await call('partner-reactivate',{partnerId:id});
     const lab={sent:'gönderildi',whatsapp:'WhatsApp ile gönderildi',failed:'gönderilemedi',off:'kanal kapalı'};
     out.replaceChildren(el('b','✓ Yeni bağlantı hazır (3 gün geçerli).'),el('span','SMS ('+(r.phone||'—')+'): '+(lab[r.sms]||r.sms)+' · E-posta: '+(lab[r.mail]||r.mail)));
     const link=el('input','',{type:'text',readOnly:true,value:r.url||'',ariaLabel:'Aktivasyon bağlantısı'});
     const copy=el('button','Bağlantıyı kopyala',{type:'button'});
     copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(link.value);copy.textContent='Kopyalandı ✓';}catch{link.select();}});
     const row=el('div','',{className:'ph-act-link'});row.append(link,copy);out.append(row);
    }catch(error){out.replaceChildren(el('span',error.message,{className:'ph-act-err'}));}
    finally{send.disabled=false;}
   });
   act.append(msg,send,out);topRow.after(act);
  }
  if(hubBar?.isConnected)hubBar.replaceWith(bar);else content.before(bar);
  hubBar=bar;
  hubUrl(id,section);
  content.replaceChildren(el('p','Yükleniyor…',{className:'muted'}));
  const title=(text,sub)=>{const t=el('div','',{className:'ph-sec-title'});t.append(el('h3',text));if(sub)t.append(el('span',sub,{className:'muted'}));return t;};
  const go=key=>()=>detail(id,key);
  // --- Bölümler ---
  if(section==='paket'){await subscription(id);return;}
  if(section==='ek-paket'){
   // Bayi zaten seçili: ek paket ekranındaki bayi arama kutusu bu bölümde gizlenir.
   const box=el('div','',{className:'ph-addon'});content.replaceChildren(title('Ek paket ve SMS yükle','SMS, WhatsApp, kullanıcı, şube ve depolama'),box);
   const m=await import('./center-addons.js?v=6');await m.mountAddonLoad(box,{call,el,status,partner:id});
   return;
  }
  if(section==='odemeler'){
   const seg=el('div','',{className:'ph-seg',role:'group'});seg.setAttribute('aria-label','Ödeme türü');
   for(const [key,label] of [['vetzimo','VetZimo’ya ödemeleri'],['tahsilat','Kliniğin tahsilatları'],['gider','Kliniğin ödemeleri ve giderleri']]){
    const b=el('button',label,{type:'button'});b.setAttribute('aria-pressed',String(paySub===key));b.addEventListener('click',()=>{paySub=key;detail(id,'odemeler').catch(e=>{status.textContent=e.message;});});seg.append(b);
   }
   if(paySub!=='vetzimo'){
    // Gelir-gider raporuyla aynı kural (sunucu PartnerHub::INCOME / EXPENSE): toplamlar iki ekranda birebir tutar.
    const inc=r=>(r.amount_cents>0&&!['purchases','payments_void','cash_adjust_expense'].includes(r.source_type))||['sales_void','collections_void','cash_adjust_income'].includes(r.source_type)?r.amount_cents:0;
    const exp=r=>(r.amount_cents<0&&!['sales_void','collections_void','cash_adjust_income'].includes(r.source_type))||['payments_void','cash_adjust_expense'].includes(r.source_type)?-r.amount_cents:0;
    const collectTypes=['sales','collections','sales_void','collections_void'];
    const st=finState,out=el('div');
    const names=new Map(data.branches.map(b=>[b.id,b.name]));
    const load=async()=>{
     if(st.period==='custom'&&(!st.from||!st.to)){out.replaceChildren(el('p','Tarih aralığını Gelir · gider sekmesinden seçin ya da başka bir dönem seçin.',{className:'ph-empty'}));return;}
     out.replaceChildren(el('p','Yükleniyor…',{className:'muted'}));
     const f=await call('partner-hub?'+new URLSearchParams({id,part:'finance',period:st.period,from:st.period==='custom'?st.from:'',to:st.period==='custom'?st.to:''}));
     const value=r=>paySub==='tahsilat'?inc(r):exp(r);
     const rows=f.entries.filter(r=>value(r)!==0&&(paySub!=='tahsilat'||collectTypes.includes(r.source_type)));
     const total=rows.reduce((a,r)=>a+value(r),0);
     const stats=el('div','',{className:'ph-stats'});
     stats.append(statCard(paySub==='tahsilat'?'Toplam tahsilat':'Toplam ödeme / gider',currency(Math.abs(total)),paySub==='tahsilat'?'inc':'exp'),statCard('Hareket sayısı',String(rows.length)),statCard('Ortalama',currency(rows.length?Math.round(Math.abs(total)/rows.length):0)),statCard('Dönem',dateTr(f.from)+' – '+dateTr(f.to)));
     out.replaceChildren(stats,rows.length?paginate(rows,page=>table(['Tarih','Kayıt saati','Şube','Hareket türü','Tutar'],page.map(r=>[dateTr(r.entry_date),dateTimeTr(r.created),names.get(r.branch_id)||r.branch_id,financeLabels[r.source_type]||r.source_type,currency(value(r))]))):el('p','Bu dönemde hareket yok.',{className:'ph-empty'}));
    };
    content.replaceChildren(title('Ödemeler ve tahsilatlar'),seg,periodChips(st,()=>load().catch(e=>{out.textContent=e.message;})),el('div','',{className:'ph-day'}),out);
    await load();return;
   }
   const orders=hub.orders||[],notices=hub.notices||[];
   const orderTable=orders.length?paginate(orders,rows=>table(['Tarih','Paket','Tutar','Yöntem','Durum','Dönem','İşlem'],rows.map(r=>[
    new Date(r.created_at*1000).toLocaleString('tr-TR'),r.plan_name+(r.period==='addon'?' · Ek paket':' · '+(r.period==='yearly'?'Yıllık':'Aylık')),currency(r.amount),
    r.method==='card'?'Kredi kartı':'EFT / Havale',orderLabels[r.status]||r.status,r.starts_on?r.starts_on+' → '+r.ends_on:'—',
    r.method==='bank'&&['pending','review'].includes(r.status)?(()=>{const box=el('div','',{className:'center-package-actions'});
     if(r.reference)box.append(el('small','Ref: '+r.reference));
     box.append(button('Tutarı doğruladım · onayla',async()=>{await call('saas-orders',{id:r.id,action:'approved',verified:true});await detail(id,'odemeler');status.textContent='Ödeme onaylandı.';}),
      button('Reddet',async()=>{if(!confirm('Bu ödeme reddedilsin mi?'))return;await call('saas-orders',{id:r.id,action:'rejected'});await detail(id,'odemeler');}));return box;})():r.reference?el('small','Ref: '+r.reference):'—'
   ]))):el('p','Bu bayinin kart veya havale siparişi yok.',{className:'ph-empty'});
   const noticeTable=notices.length?paginate(notices,rows=>table(['Kayıt','Referans','Tutar','Paket','Dönem','Not'],rows.map(r=>[
    dateTr(r.updated),r.reference||'—',r.amount?r.amount+' ₺':'—',r.plan||'—',r.starts_on?r.starts_on+' → '+(r.ends_on||''):'—',r.note||'—'
   ]))):el('p','Elle girilmiş ödeme bildirimi yok.',{className:'ph-empty'});
   content.replaceChildren(title('Ödemeler ve tahsilatlar'),seg,title('Kart ve havale siparişleri',orders.length+' kayıt · ödenen toplam '+currency(hub.paidTotal||0)),
    el('p','Havale siparişlerinde tutarı bankada doğrulayıp buradan onaylayın; onayla birlikte paket dönemi açılır veya ek paket kredisi tanımlanır. Kartla ödemeler otomatik onaylanır.',{className:'muted'}),orderTable,
    title('Elle girilen ödeme bildirimleri'),noticeTable,
    el('a','Tüm ödeme onaylarını aç →',{href:url('odemeler'),className:'button secondary'}));
   return;
  }
  if(section==='finans'){
   const st=finState,out=el('div');
   const groupSel=selectField('group','Kırılım',[['','Otomatik'],['day','Günlük'],['week','Haftalık'],['month','Aylık'],['year','Yıllık']]);
   groupSel.querySelector('select').value=st.group;
   const from=field('from','Başlangıç',{type:'date',required:false}),to=field('to','Bitiş',{type:'date',required:false});
   from.querySelector('input').value=st.from;to.querySelector('input').value=st.to;
   const range=el('div','',{className:'ph-range'});range.hidden=st.period!=='custom';
   const load=async()=>{
    if(st.period==='custom'&&(!st.from||!st.to)){out.replaceChildren(el('p','Başlangıç ve bitiş tarihlerini seçip “Raporu göster”e basın.',{className:'ph-empty'}));return;}
    out.replaceChildren(el('p','Rapor hazırlanıyor…',{className:'muted'}));
    try{const f=await call('partner-hub?'+new URLSearchParams({id,part:'finance',period:st.period,group:st.group,from:st.period==='custom'?st.from:'',to:st.period==='custom'?st.to:''}));out.replaceChildren(...financeView(f,true,new Map(data.branches.map(b=>[b.id,b.name]))));}
    catch(error){out.replaceChildren(el('p',error.message,{className:'ph-empty'}));}
   };
   range.append(from,to,button('Raporu göster',async()=>{st.from=from.querySelector('input').value;st.to=to.querySelector('input').value;await load();}));
   const chips=periodChips(st,key=>{range.hidden=key!=='custom';if(key!=='custom')load();else load();});
   groupSel.addEventListener('change',()=>{st.group=groupSel.querySelector('select').value;load();});
   const bar2=el('div','',{className:'ph-toolbar'});bar2.append(chips,groupSel);
   content.replaceChildren(title('Gelir · gider · kârlılık','kliniğin kasa ve muhasebe hareketleri'),bar2,range,out);
   await load();return;
  }
  if(section==='destek'){
   const r=await call('partner-hub?'+new URLSearchParams({id,part:'support'}));
   const tickets=r.tickets||[];
   const waiting=tickets.filter(t=>t.status==='Açık'&&t.last_side!=='Yönetim').length;
   const stats=el('div','',{className:'ph-stats'});
   stats.append(statCard('Toplam talep',String(r.total)),statCard('Açık talep',String(r.open),r.open?'exp':''),statCard('Yanıt bekleyen',String(waiting),waiting?'exp':''),statCard('Çözülen',String(r.total-r.open),'inc'));
   const search=field('q','Konu veya şube ara',{type:'search',required:false,maxLength:80});
   const state=selectField('state','Durum',[['','Tümü'],['Açık','Açık'],['Çözüldü','Çözüldü']]);
   const bar2=el('div','',{className:'ph-toolbar'});bar2.append(search,state);
   const listBox=el('div','',{className:'ph-notes'});
   const draw=()=>{
    const q=search.querySelector('input').value.trim().toLocaleLowerCase('tr'),s=state.querySelector('select').value;
    const rows=tickets.filter(t=>(!s||t.status===s)&&(!q||(t.subject+' '+t.branch_name).toLocaleLowerCase('tr').includes(q)));
    listBox.replaceChildren(rows.length?paginate(rows,page=>{const box=el('div','',{className:'ph-notes'});for(const t of page){
     const card=el('article','',{className:'ph-ticket'});const top=el('div','',{className:'ph-ticket-top'});
     const open=el('button',t.subject,{type:'button',className:'t'});open.setAttribute('aria-expanded','false');
     const st=el('span',t.status,{className:'ph-chip '+(t.status==='Açık'?(t.last_side!=='Yönetim'?'bad':'warn'):'ok')});
     top.append(open,st);
     const meta=el('div','',{className:'ph-ticket-meta'});
     meta.append(el('span','🏥 '+(t.branch_name||'—')),el('span','· '+t.department),el('span','· Öncelik: '+t.urgency),el('span','· 💬 '+t.replies+' mesaj'),el('span','· Son hareket: '+dateTimeTr(t.last_reply_at||t.updated_at)));
     if(t.status==='Açık'&&t.last_side!=='Yönetim')meta.append(el('span','Yanıt bekliyor',{className:'ph-chip bad'}));
     const thread=el('div','',{className:'ph-thread'});thread.hidden=true;
     open.addEventListener('click',async()=>{
      if(!thread.hidden){thread.hidden=true;open.setAttribute('aria-expanded','false');return;}
      thread.hidden=false;open.setAttribute('aria-expanded','true');thread.replaceChildren(el('p','Yazışma yükleniyor…',{className:'muted'}));
      try{const d=await call('partner-hub?'+new URLSearchParams({id,part:'ticket',ticket:t.id}));
       thread.replaceChildren(...d.replies.map(m=>{const b=el('div','',{className:'ph-msg'+(m.side==='Yönetim'?' me':'')});b.append(el('small',(m.side==='Yönetim'?'🎧 ':'🏥 ')+m.author+' · '+dateTimeTr(m.created_at)),el('p',m.body));return b;}),
        el('a','Destek sayfasında yanıtla →',{href:url('destek',{talep:t.id}),className:'button secondary'}));
      }catch(error){thread.replaceChildren(el('p',error.message,{className:'muted'}));}
     });
     card.append(top,meta,thread);box.append(card);
    }return box;}):el('p',tickets.length?'Filtreye uyan talep yok.':'Bu bayi henüz destek talebi açmadı.',{className:'ph-empty'}));
   };
   bar2.addEventListener('input',draw);bar2.addEventListener('change',draw);
   content.replaceChildren(title('Destek talepleri',r.total+' talep'),stats,bar2,listBox);draw();return;
  }
  if(section==='islemler'){
   const r=await call('partner-hub?'+new URLSearchParams({id,part:'activity'}));
   const icons={clinic:'🏥',usage:'⌨️',center:'🛡️',payment:'💳',support:'🎧',finance:'💰'};
   const kinds=[['','Tümü'],['clinic','Klinik işlemleri'],['center','Merkez işlemleri'],['payment','Ödemeler'],['support','Destek'],['finance','Kasa hareketleri']];
   const filter={k:''};const listBox=el('div');
   const chips=el('div','',{className:'ph-chips',role:'group'});
   const draw=()=>{
    const rows=r.rows.filter(x=>!filter.k||x.kind===filter.k||(filter.k==='clinic'&&x.kind==='usage'));
    listBox.replaceChildren(rows.length?paginate(rows,page=>{const box=el('div');let day='';for(const x of page){
     const d=x.at?new Date(x.at*1000).toLocaleDateString('tr-TR',{weekday:'long',day:'numeric',month:'long',year:'numeric',timeZone:'Europe/Istanbul'}):'Tarihsiz';
     if(d!==day){day=d;box.append(el('div',d,{className:'ph-day'}));}
     const row=el('div','',{className:'ph-act'});const txt=el('div');txt.append(el('b',x.title));if(x.who)txt.append(el('small',x.who));
     row.append(el('span',icons[x.kind]||'•',{className:'ic',ariaHidden:'true'}),txt,el('time',x.at?new Date(x.at*1000).toLocaleTimeString('tr-TR',{hour:'2-digit',minute:'2-digit',timeZone:'Europe/Istanbul'}):''));box.append(row);
    }return box;}):el('p','Bu filtrede işlem yok.',{className:'ph-empty'}));
   };
   for(const [k,label] of kinds){const b=el('button',label,{type:'button'});b.setAttribute('aria-pressed',String(k===''));b.addEventListener('click',()=>{filter.k=k;for(const x of chips.children)x.setAttribute('aria-pressed',String(x===b));draw();});chips.append(b);}
   content.replaceChildren(title('Son işlemler','klinik, merkez, ödeme, destek ve kasa hareketleri · en yeni üstte'),chips,el('div','',{className:'ph-day'}),listBox);draw();return;
  }
  if(section==='paketler'){
   const r=await call('partner-hub?'+new URLSearchParams({id,part:'packages'}));
   const paidSum=r.paid.reduce((a,x)=>a+x.amount,0),first=r.terms.length?r.terms[r.terms.length-1].starts_on:null;
   const stats=el('div','',{className:'ph-stats'});
   stats.append(statCard('Abonelik dönemi',String(r.terms.length)),statCard('Ödenen toplam',currency(paidSum),'inc'),statCard('İlk abonelik',first?dateTr(first):'—'),statCard('Ek paket yüklemesi',String(r.addons.length)));
   const stateLabel={current:['Geçerli','ok'],next:['Sıradaki','warn'],past:['Bitti','']};
   const terms=r.terms.length?paginate(r.terms,page=>table(['Paket','Tür','Başlangıç','Bitiş','Süre','Durum'],page.map(x=>[x.plan_name,x.kind==='trial'?'Deneme':'Ücretli',dateTr(x.starts_on),dateTr(x.ends_on),x.days+' gün',el('span',stateLabel[x.state][0],{className:'ph-chip '+stateLabel[x.state][1]})]))):el('p','Abonelik dönemi tanımlanmamış.',{className:'ph-empty'});
   const addons=r.addons.length?paginate(r.addons,page=>table(['Tarih ve saat','Ek paket','Miktar','Açıklama','İşlemi yapan'],page.map(x=>[dateTimeTr(x.created_at),x.label,(x.delta>0?'+':'')+Number(x.delta).toLocaleString('tr-TR'),x.reason||'—',x.actor||'—']))):el('p','Ek paket yüklemesi yok.',{className:'ph-empty'});
   const paid=r.paid.length?paginate(r.paid,page=>table(['Ödeme tarihi','Paket','Dönem','Tutar','Yöntem'],page.map(x=>[dateTimeTr(x.paid_at),x.plan_name,x.period==='addon'?'Ek paket':x.period==='yearly'?'Yıllık':'Aylık',currency(x.amount),x.method==='card'?'Kredi kartı':'EFT / Havale']))):el('p','Ödenmiş sipariş yok.',{className:'ph-empty'});
   content.replaceChildren(title('Aldığı paketler','abonelikler, ek paketler ve ödenmiş siparişler'),stats,title('Abonelik dönemleri'),terms,title('Ek paket ve SMS yüklemeleri'),addons,title('Ödenmiş siparişler'),paid,
    button('📦 Paket ata / süre uzat',()=>detail(id,'paket')));
   return;
  }
  if(section==='ekip'){
   const branches=selectField('branch','Şube',[['','Tüm şubeler'],...data.branches.map(b=>[b.id,b.name])]);
   const roles=selectField('role','Üyelik türü',[['','Tüm roller'],...Object.entries(roleLabels)]);
   const search=field('q','Ad veya telefon ara',{type:'search',required:false,maxLength:80});
   const filters=el('div','',{className:'center-columns'});filters.append(search,branches,roles);
   const results=el('div');
   const draw=()=>{
    const branch=branches.querySelector('select').value,role=roles.querySelector('select').value;
    const needle=search.querySelector('input').value.trim().toLocaleLowerCase('tr');
    const rows=data.members.filter(m=>(!branch||m.branch_id===branch)&&(!role||m.role===role)&&(!needle||String(m.name||'').toLocaleLowerCase('tr').includes(needle)||String(m.phone||'').includes(needle)));
    results.replaceChildren(rows.length?paginate(rows,page=>table(['Ad','Telefon','Rol','Şube','Durum','İzinler'],page.map(m=>[
     m.name,m.phone,roleLabels[m.role],data.branches.find(b=>b.id===m.branch_id)?.name,statuses[m.status],
     m.role!=='dealer'&&m.status!=='revoked'?button('Yetkileri düzenle',()=>permissions(id,m)):'—'
    ]))):el('p','Filtreye uyan üye yok.',{className:'ph-empty'}));
   };
   filters.addEventListener('change',draw);search.addEventListener('input',draw);
   content.replaceChildren(title('Şubeler',data.branches.length+' şube'),table(['Şube','Durum','Veri düzeni'],data.branches.map(b=>[b.name,b.status,b.sharedWith?'Ortak':'Bağımsız'])),
    title('Üyelikler ve yetkiler',data.members.length+' üyelik'),filters,results);
   draw();return;
  }
  if(section==='demo'){
   const info=hub.lead;
   if(!info){content.replaceChildren(title('Demo geçmişi'),el('p','Bu bayi bir demo başvurusundan açılmadı ya da başvuru kaydı silinmiş. Yeni başvurular için Demo İstekleri sayfasına bakın.',{className:'ph-empty'}),el('a','Demo isteklerini aç →',{href:url('basvurular'),className:'button secondary'}));return;}
   const l=info.lead,card=el('div','',{className:'ph-grid'});
   const c1=el('div','',{className:'ph-card'});c1.append(el('h4','Başvuru'),el('p','Ad: '+(l.name||'—')),el('p','Klinik: '+(l.clinic||'—')),el('p','Telefon: '+(l.phone||'—')),el('p','E-posta: '+(l.email||'—')),el('p','Tarih: '+dateTr(l.created_at)));
   const c2=el('div','',{className:'ph-card'});c2.append(el('h4','İlgi ve durum'),el('p','Aşama: '+(stages[l.stage]||l.stage||'—')),el('p','İstenen paket: '+(l.plan_id||'—')+(l.billing?' · '+(l.billing==='yearly'?'Yıllık':'Aylık'):'')),el('p','Kullandığı program: '+(l.current_program||'—')),...(l.message?[el('p','Mesaj: '+l.message)]:[]));
   card.append(c1,c2);
   const tl=el('ol','',{className:'ph-tl'});
   for(const h of info.history||[]){const li=el('li');li.append(el('b',stages[h.stage]||h.stage||'Not'),el('small',' · '+dateTr(h.created_at)+' · '+(h.actor||'')));if(h.note)li.append(el('p',h.note));tl.append(li);}
   content.replaceChildren(title('Demo geçmişi','başvurudan bayiliğe'),card,title('Değerlendirme adımları'),(info.history||[]).length?tl:el('p','Değerlendirme notu yok.',{className:'ph-empty'}));
   return;
  }
  if(section==='notlar'){
   const body=el('textarea','',{name:'body',rows:2,maxLength:2000,required:true,placeholder:'Görüşme notu, söz verilen işlem, hatırlatma…'});
   const remind=el('input','',{type:'date',name:'remindOn'});
   const pin=el('input','',{type:'checkbox',name:'pinned'});
   const form=el('form','',{className:'ph-note-form'});
   const l1=el('label','Not');l1.append(body);const l2=el('label','Hatırlatma tarihi (isteğe bağlı)');l2.append(remind);
   const l3=el('label','',{className:'ph-check'});l3.append(pin,el('span','⚠️ Özel not · bayi açılınca uyarı olarak göster'));
   const save=el('button','Notu ekle',{type:'submit'});
   form.append(l1,l2,l3,save);
   const listBox=el('div','',{className:'ph-notes'});
   const op=async(payload)=>{const r=await call('partner-note',{partnerId:id,...payload});render(r.notes);return r;};
   const render=rows=>{
    listBox.replaceChildren(...(rows.length?rows.map(n=>{
     const due=!n.done&&n.remind_on&&n.remind_on<=today;
     const row=el('div','',{className:'ph-note'+(n.done?' done':'')+(due?' due':'')+(n.pinned&&!n.done?' pin':'')});
     const txt=el('div');
     if(n.pinned)txt.append(el('span','⚠️ Özel not',{className:'pinb'}));
     txt.append(el('p',n.body),el('small','📅 '+dateTimeTr(n.created_at)+(n.actor?' · ✍️ '+n.actor:'')+(n.updated_at?' · ✏️ düzenlendi '+dateTimeTr(n.updated_at)+(n.editor?' ('+n.editor+')':''):'')+(n.remind_on?' · ⏰ '+dateTr(n.remind_on)+(due?' (zamanı geldi)':''):'')));
     const act=el('div','',{className:'ph-note-act'});
     const edit=()=>{
      const t=el('textarea','',{rows:3,maxLength:2000});t.value=n.body;
      const d=el('input','',{type:'date'});d.value=n.remind_on||'';
      const p=el('input','',{type:'checkbox'});p.checked=n.pinned;
      const f=el('form','',{className:'ph-note-edit'});
      const a=el('label','Notu düzelt');a.append(t);const b=el('label','Hatırlatma tarihi');b.append(d);const c=el('label','',{className:'ph-check'});c.append(p,el('span','⚠️ Özel not'));
      const btns=el('div','',{className:'ph-note-act'});const ok=el('button','Kaydet',{type:'submit'});const cancel=el('button','Vazgeç',{type:'button',className:'secondary'});
      cancel.addEventListener('click',()=>render(rows));btns.append(ok,cancel);f.append(a,b,c,btns);
      f.addEventListener('submit',async e=>{e.preventDefault();ok.disabled=true;try{await op({op:'edit',noteId:n.id,body:t.value,remindOn:d.value||null,pinned:p.checked});status.textContent='Not güncellendi.';}catch(error){status.dataset.tone='error';status.textContent=error.message;ok.disabled=false;}});
      row.replaceChildren(f);t.focus();
     };
     act.append(button('✏️ Düzenle',edit),
      button(n.pinned?'Özelden çıkar':'⚠️ Özel yap',async()=>{await op({op:n.pinned?'unpin':'pin',noteId:n.id});}),
      button(n.done?'Geri al':'Tamamlandı',async()=>{await op({op:n.done?'undo':'done',noteId:n.id});}),
      button('Sil',async()=>{if(!confirm('Not silinsin mi?'))return;await op({op:'delete',noteId:n.id});}));
     row.append(txt,act);return row;
    }):[el('p','Henüz not yok. Görüşmeleri, söz verilen işlemleri ve takip tarihlerini buraya yazın.',{className:'ph-empty'})]));
   };
   form.addEventListener('submit',async event=>{
    event.preventDefault();save.disabled=true;status.textContent='';delete status.dataset.tone;
    try{await op({op:'add',body:body.value,remindOn:remind.value||null,pinned:pin.checked});form.reset();status.textContent='Not eklendi.';}
    catch(error){status.dataset.tone='error';status.textContent=error.message;}finally{save.disabled=false;}
   });
   content.replaceChildren(title('Bayi notları','yalnız merkez görür · tarih ve saatle'),form,listBox);render(notes);
   return;
  }
  if(section==='hesap'){
   const ret=data.retention||{};
   const fmt=d=>d?new Date(d+'T00:00:00').toLocaleDateString('tr-TR',{day:'numeric',month:'long',year:'numeric'}):'';
   const retText={active:'Abonelik/demo '+fmt(ret.ends)+' tarihine kadar geçerli. Süre bitince giriş kapanır; veriler 30 gün saklanır, sonra otomatik silinir.',retention:'Süresi '+fmt(ret.ends)+' tarihinde doldu; giriş kapalı. Veriler '+fmt(ret.keepUntil)+' tarihine kadar saklanır ve bu tarihte otomatik silinir. Yeni dönem tanımlarsanız hesap kendiliğinden yeniden açılır.',
    'retention-over':'Saklama süresi '+fmt(ret.keepUntil)+' tarihinde doldu; veriler bir sonraki otomatik temizlikte silinecek. Hemen silmek için aşağıdaki alanı kullanabilirsiniz.',unmanaged:'Bu bayiye henüz abonelik tanımlanmadı.'}[ret.state]||'';
   const stateCard=el('div','',{className:'ph-card'});
   stateCard.append(el('h4','Giriş durumu: '+(active?'Etkin':'Kapalı')),el('p',active?'Bayinin ekibi ve hasta sahipleri giriş yapabilir. Kapatırsanız tüm açık oturumlar sonlanır.':'Bayi girişleri kapalı. Etkinleştirdiğinizde ekip yeniden giriş yapabilir.',{className:'muted'}),
    button(active?'Bayiyi kapat':'Bayiyi etkinleştir',async()=>{
     if(active&&!confirm('Bu bayinin aktif oturumları kapatılacak. Devam edilsin mi?'))return;
     await call('status',{partnerId:id,active:!active});await detail(id,'hesap');status.textContent=active?'Bayi kapatıldı.':'Bayi etkinleştirildi.';
    }));
   const signs=data.agreements||[];
   const agreementBox=el('section','',{className:'center-agreement'});
   agreementBox.append(el('h4','VetZimo Kullanım Sözleşmesi'),signs.length?table(['İmzalayan','Unvan','Tarih','Sürüm','IP','İmza'],signs.map(r=>[r.signer_name,r.signer_title||'—',new Date(r.signed_at*1000).toLocaleString('tr-TR'),'v'+r.version,r.ip||'—',el('img','',{src:r.signature,alt:'İmza',style:'max-height:48px;background:#fff;border-radius:6px'})])):el('p','Henüz imzalanmadı · bayi ilk girişte imzalamadan çalışma alanı açılmaz.',{className:'muted'}));
   content.replaceChildren(title('Hesap durumu'),stateCard,...(retText?[el('p',retText,{className:'center-retention'+(ret.state==='retention-over'?' is-over':'')})]:[]),agreementBox);
   // Tamamen silme (yalnız merkez yöneticisi; şifre + iki adımlı doğrulama + bayi adı).
   if(data.canPurge){
    const zone=el('section','',{className:'center-danger'});
    const open=button('Bayiyi ve tüm verilerini sil',async()=>{
     open.disabled=true;
     try{
      const sum=await call('partner-purge?'+new URLSearchParams({id}));
      const counts=el('ul');for(const [k,v] of Object.entries(sum.counts))counts.append(el('li',k+': '+Number(v).toLocaleString('tr-TR')));
      const name=field('confirmName','Onay için bayi adını birebir yazın: '+sum.partner.name,{maxLength:160});
      const pass=field('password','Yönetici şifreniz',{type:'password',autocomplete:'current-password'});
      const otp=field('otp','Doğrulama uygulamasındaki 6 haneli kod',{inputMode:'numeric',maxLength:6,autocomplete:'one-time-code'});
      const form=makeForm([name,pass,otp],'Kalıcı olarak sil',async values=>{
       const r=await call('partner-purge',{partnerId:id,...values});
       await list();
       status.textContent=r.name+' ve tüm verileri silindi ('+Number(r.rows).toLocaleString('tr-TR')+' kayıt).';
      });
      form.querySelector('button[type=submit]')?.classList.add('danger');
      zone.replaceChildren(el('h3','Bayiyi kalıcı olarak sil'),
       el('p','Bu işlem geri alınamaz. Bayi, tüm şubeleri, ekip ve hasta sahibi hesapları, klinik kayıtları, mesajları, web sitesi ve görselleri, ödemeleri ve abonelik geçmişi veritabanından silinir. '+sum.files),
       counts,form);
     }catch(e){status.textContent=e.message;open.disabled=false;}
    });
    open.classList.add('danger');
    zone.append(el('h3','Tehlikeli bölge'),el('p','Bayiyi ve şubelerine ait tüm verileri kalıcı olarak silmek için yönetici şifreniz ve iki adımlı doğrulama kodunuz istenir.'),open);
    content.append(zone);
   }
   return;
  }
  // Özet: hızlı işlemler + paket/ödeme/not özeti + gelir-gider raporu.
  const quick=el('div','',{className:'ph-quick'});
  const q1=(label,sub,key)=>{const b=el('button','',{type:'button'});b.append(el('b',label),el('small',sub));b.addEventListener('click',()=>detail(id,key).catch(e=>{status.textContent=e.message;}));return b;};
  quick.append(q1('📦 Paket ata / süre uzat','Dönem, yenileme, süreli üst paket denemesi','paket'),q1('✉️ Ek paket · SMS yükle','SMS, WhatsApp ve sınır artırımı','ek-paket'),
   q1('💳 Ödemeler ve tahsilatlar','Sipariş, havale onayı, kliniğin tahsilatları','odemeler'),q1('📈 Gelir · gider · kâr','Günlük, haftalık, aylık, yıllık rapor','finans'),
   ...(hub.canSupport?[q1('🎧 Destek talepleri',(hub.support?.open||0)+' açık · '+(hub.support?.total||0)+' toplam','destek')]:[]),q1('🕒 Son işlemler','Klinik, merkez ve ödeme hareketleri','islemler'),
   q1('🧾 Aldığı paketler','Abonelik dönemleri ve ek paketler','paketler'),q1('👥 Ekip ve yetkiler','Üyeler, roller, modül izinleri','ekip'),q1('📝 Not ekle','Özel not ve takip hatırlatması','notlar'));
  const grid=el('div','',{className:'ph-grid'});
  const planCard=el('div','',{className:'ph-card'});
  planCard.append(el('h4','📦 Paket'),cur?el('p',cur.plan_name+(cur.kind==='trial'?' (deneme)':'')):el('p','Geçerli abonelik bulunmuyor.'),
   ...(cur?[el('p',dateTr(cur.starts_on)+' → '+dateTr(cur.ends_on),{className:'muted'})]:[]));
  const payCard=el('div','',{className:'ph-card'});
  const lastOrders=(hub.orders||[]).slice(0,3);
  payCard.append(el('h4','💳 Son ödemeler'),...(lastOrders.length?lastOrders.map(o=>el('p',dateTr(o.created_at)+' · '+o.plan_name+' · '+currency(o.amount)+' · '+(orderLabels[o.status]||o.status))):[el('p','Henüz ödeme yok.',{className:'muted'})]));
  const noteCard=el('div','',{className:'ph-card'});
  const openNotes=notes.filter(n=>!n.done).slice(0,3);
  noteCard.append(el('h4','📝 Açık notlar'),...(openNotes.length?openNotes.map(n=>el('p',(n.pinned?'⚠️ ':'')+(n.remind_on?'⏰ '+dateTr(n.remind_on)+' · ':'')+String(n.body).slice(0,120)+' · '+dateTimeTr(n.created_at))):[el('p','Açık not yok.',{className:'muted'})]));
  grid.append(planCard,payCard,noteCard);
  const finance=el('section','');
  const finHead=el('div','',{className:'ph-sec-title'});finHead.append(el('h3','Bu ayın gelir · gider özeti'),button('Ayrıntılı rapor →',()=>detail(id,'finans')));
  finance.append(finHead,el('p','Yükleniyor…',{className:'muted'}));
  content.replaceChildren(title('Hızlı işlemler'),quick,grid,finance);
  try{const f=await call('partner-hub?'+new URLSearchParams({id,part:'finance',period:'month'}));finance.replaceChildren(finHead,...financeView(f,false));}
  catch(error){finance.replaceChildren(finHead,el('p',error.message,{className:'muted'}));}
 }
 function permissions(id,member){
  const keys=member.role==='customer'?['vaccines','appointments','shares','exam','lab','xray']:Object.keys(moduleLabels).filter(key=>!['vaccines','shares','exam','lab','xray'].includes(key));
  const choices=[['none','İzin yok'],['read','Görüntüleme']];
  if(member.role!=='customer')choices.push(['write','Görüntüleme ve düzenleme']);
  const grants=JSON.parse(member.modules||'{}');
  const selects=keys.map(key=>{
   const wrapper=selectField(key,moduleLabels[key],choices);
   const select=wrapper.querySelector('select');
   select.setAttribute('aria-label',moduleLabels[key]);select.value=grants[key]||(key==='collections'&&member.role!=='customer'?collectionsLevel(grants):'none');
   return select;
  });
  const form=makeForm([],'Yetkileri kaydet',async values=>{
   if(!confirm('Yeni yetkilerin uygulanması için üyenin açık oturumları kapatılacak. Devam edilsin mi?'))return;
   await call('permissions',{partnerId:id,membershipId:member.id,modules:values});
   await detail(id,'ekip');status.textContent='Üyelik yetkileri kaydedildi.';
  });
  form.prepend(table(['Modül','Erişim düzeyi'],keys.map((key,index)=>[moduleLabels[key],selects[index]])));
  content.replaceChildren(button('Bayiye dön',()=>detail(id,'ekip')),el('h3',member.name),el('p',roleLabels[member.role]),form);
 }
 const stages={new:'Yeni',contacted:'Görüşüldü',qualified:'Değerlendiriliyor',won:'Olumlu',lost:'Olumsuz'};
 function textArea(name,label,maxLength){
  const wrapper=el('label',label);
  wrapper.append(el('textarea','',{name,maxLength,required:true,rows:5}));
  return wrapper;
 }
 function selectField(name,label,options){
  const select=el('select','',{name});
  for(const [value,title] of options) select.append(el('option',title,{value}));
  const wrapper=el('label',label);
  wrapper.append(select);
  return wrapper;
 }
 async function health(){
  const data=await call('health');
  const levels={ok:'Uygun',warn:'Dikkat',bad:'Sorun'};
  const badge=level=>{const b=el('span',levels[level]||level);b.className='ops-health ops-health-'+level;return b;};
  const counts={ok:0,warn:0,bad:0};for(const row of data.checks)counts[row.level]=(counts[row.level]||0)+1;
  const summary=el('p',counts.bad?'Hemen ilgilenilmesi gereken sorunlar var.':counts.warn?'Sistem çalışıyor; dikkat gerektiren noktalar var.':'Tüm kontroller uygun.');
  summary.className='ops-health-summary ops-health-'+(counts.bad?'bad':counts.warn?'warn':'ok');
  const parts=[summary,table(['Durum','Kontrol','Değer','Öneri'],data.checks.map(row=>[badge(row.level),row.label,row.value,row.advice]))];
  if(data.clinics.length)parts.push(el('h3','Büyüyen klinikler'),table(['Klinik','Kayıt','Arşiv'],data.clinics.map(row=>[row.name,Number(row.records).toLocaleString('tr-TR'),row.archive?'Açık':'Gerekmiyor'])));
  if(data.outbound.length)parts.push(el('h3','Bu saatteki gönderimler'),table(['Gönderen','Kanal','Adet'],data.outbound.map(row=>[String(row.scope).slice(0,8),row.channel==='smtp'?'E-posta':'WhatsApp',row.sent])));
  try{
   const {errors}=await call('server-errors');
   parts.push(el('h3','Son sunucu hataları'));
   if(!errors.length)parts.push(el('p','Kayıtlı sunucu hatası yok.',{className:'muted'}));
   else parts.push(table(['Zaman','Kod','Adres','Hata','Yer'],errors.map(e=>[new Date(e.at*1000).toLocaleString('tr-TR'),e.ref,e.path,e.type+': '+e.message,e.where+' · PHP '+e.php])));
  }catch{}
  parts.push(button('Yenile',health));
  content.replaceChildren(...parts);
 }
 async function legalDocs(){
  const module=await import('./legal-admin.js?v=2');
  await module.mountLegalAdmin(content,{call,reauthUrl:url('guvenlik',{returnTab:'yasal'})});
 }
 async function marketEditor(){
  // Satış Sitesi Stüdyosu: sayfalar (canlı önizleme, SEO, ek bölüm), uygulama indirmeleri ve QR, otomatik demo.
  const module=await import('./center-market.js?v=12');
  await module.mountMarketStudio(content,{call,url,params});
 }
 async function notifications(){
  const settings=await call('notifications');
  const entry=(key,label,options={})=>field(key,label,{value:settings[key]??'',required:false,...options});
  // Tarayıcı, kayıtlı giriş şifresini SMTP parolası / belirteç alanına kendiliğinden yazmasın: alan tıklanana kadar salt okunur.
  const guarded=label=>{const input=label.querySelector('input');input.readOnly=true;input.setAttribute('data-lpignore','true');
   const open=()=>{input.readOnly=false;};input.addEventListener('focus',open,{once:true});input.addEventListener('pointerdown',open,{once:true});return label;};
  const check=(key,label)=>field(key,label,{type:'checkbox',required:false,checked:settings[key]===true});
  const port=selectField('port','SMTP portu',[['465','465 · TLS'],['587','587 · STARTTLS']]);
  port.querySelector('select').value=settings.port;
  const groups=el('div','',{className:'center-columns'});
  const card=(title,fields)=>{
   const section=el('section','',{className:'center-card'});
   section.append(el('h2',title),...fields);
   groups.append(section);
  };
  card('E-posta · SMTP',[
   check('smtpEnabled','Demo başvurularında e-posta gönder'),
   entry('admin','Yönetici bildirim alıcısı',{type:'email'}),
   entry('host','SMTP sunucusu',{placeholder:'mail.alanadiniz.com',autocomplete:'off'}),guarded(entry('username','SMTP kullanıcı adı (genellikle tam e-posta adresi)',{autocomplete:'off'})),
   entry('sender','Gönderen e-posta',{type:'email'}),port,
   guarded(entry('password',settings.hasPassword?'SMTP parolası · boş bırakılırsa korunur':'SMTP parolası',{type:'password',value:'',autocomplete:'new-password'})),
   check('clearPassword','Kayıtlı SMTP parolasını kaldır'),
   entry('hourlyLimit','Saatlik gönderim sınırı (0 = sınırsız)',{type:'number',min:0,max:999999,value:String(settings.hourlyLimit??'300')}),
   el('p','Hosting sağlayıcınızın saatlik e-posta kotasını yazın. Sınır dolarsa hatırlatmalar silinmez, bir sonraki saate ertelenir.',{className:'muted'})
  ]);
  const free=el('section','',{className:'center-card center-free'});
  free.append(el('h2','SMS ve WhatsApp · ücretsiz'),
   el('p','Yeni demo başvuruları, bayi ödemeleri ve abonelik hatırlatmaları VetZimo’nun kendi Android telefon hattından SMS ve WhatsApp olarak size gider. Netgsm, Meta API veya başka ücretli hizmet gerekmez.'),
   el('a','Numaramı ve gönderen telefon hattını ayarla',{href:url('merkez-iletisim'),className:'button'}));
  groups.prepend(free);
  card('İsteğe bağlı · WhatsApp Cloud API (ücretli olabilir)',[
   el('p','Yalnız kendi Meta geliştirici hesabınız varsa doldurun; telefon hattı varken gerekmez.',{className:'muted'}),
   check('waEnabled','Yeni demo başvurularını WhatsApp Cloud API ile de bildir'),
   entry('recipient','Alıcı numara (ülke koduyla, ör. 905…)',{placeholder:'905551234567',inputMode:'numeric',autocomplete:'off'}),
   entry('phoneId','Gönderen Phone Number ID',{inputMode:'numeric',autocomplete:'off'}),entry('apiVersion','Graph API sürümü',{placeholder:'v23.0',autocomplete:'off'}),
   entry('template','Onaylı, parametresiz şablon adı',{placeholder:'hello_world',autocomplete:'off'}),entry('language','Şablon dil kodu',{placeholder:'tr',autocomplete:'off'}),
   guarded(entry('token',settings.hasToken?'Erişim belirteci · boş bırakılırsa korunur':'Erişim belirteci',{type:'password',value:'',autocomplete:'new-password'})),
   check('clearToken','Kayıtlı belirteci kaldır')
  ]);
  const form=makeForm([groups],'Bildirim ayarlarını kaydet',async values=>{
   for(const key of ['smtpEnabled','waEnabled','clearPassword','clearToken']) values[key]=values[key]==='on';
   await call('notifications',values);
   await notifications();
   status.textContent='Bildirim ayarları kaydedildi.';
  });
  const test=(label,channel)=>button(label,async()=>{
   // Ekranda yazılı (henüz kaydedilmemiş) değerler test edilsin: önce kaydedilir, sonra test gönderilir.
   const values=Object.fromEntries(new FormData(form));
   for(const key of ['smtpEnabled','waEnabled','clearPassword','clearToken']) values[key]=values[key]==='on';
   await call('notifications',values);
   await call('notification-test',{channel});
   status.textContent='Test isteğini sağlayıcı kabul etti. Alıcıda teslimi kontrol edin.';
  });
  content.replaceChildren(form,test('SMTP test e-postası gönder','smtp'),test('WhatsApp Cloud API test şablonu gönder','whatsapp'));
 }
 async function theme(){
  const [current,mail]=await Promise.all([call('appearance'),call('mail-settings')]);
  const palette=selectField('palette','Varsayılan tema',sitePalettes.map(([key,label])=>[key,label]));
  palette.querySelector('select').value=current.palette||'prizma';
  const lock=selectField('lock','Kullanıcı tema seçimi',[['open','Kullanıcı seçebilir'],['locked','Merkez teması zorunlu']]);
  lock.querySelector('select').value=current.locked?'locked':'open';
  content.replaceChildren(el('h2','Tema ayarları'),makeForm([palette,lock],'Kaydet',async values=>{
   const saved=await call('appearance',{palette:values.palette==='default'?'':values.palette,locked:values.lock==='locked'});
   applyAppearance(saved);
   status.textContent='Tema ayarları kaydedildi.';
  }));
  const mailForm=makeForm([
   field('company','Şirket adı',{value:mail.company,maxLength:160,required:false}),
   field('email','İmza e-postası',{type:'email',value:mail.email,required:false}),
   field('phone','İmza telefonu',{type:'tel',value:mail.phone,maxLength:40,required:false}),
   field('admin','Yönetici bildirim adresi',{type:'email',value:mail.admin,required:false}),
   field('sender','Gönderen e-posta adresi',{type:'email',value:mail.sender,required:false})
  ],'E-posta ayarlarını kaydet',async values=>{
   await call('mail-settings',values);
   status.textContent='E-posta ayarları kaydedildi.';
  });
  // Genel bakış grafikleri: cihaz türüne göre bulanık (Grafiği göster ile açılır) ya da doğrudan açık.
  const blur=await call('chart-blur');
  const blurBox=(key,label)=>field('blur_'+key,label,{type:'checkbox',required:false,checked:blur[key]});
  const blurForm=makeForm([blurBox('mobile','Telefonda bulanık (iOS ve Android uygulaması dahil)'),blurBox('tablet','Tablette bulanık (iPad ve Android tablet uygulaması dahil)'),blurBox('desktop','Bilgisayarda bulanık (tarayıcı, Windows, Mac ve Linux uygulaması)')],'Grafik ayarını kaydet',async values=>{
   await call('chart-blur',{mobile:values.blur_mobile==='on',tablet:values.blur_tablet==='on',desktop:values.blur_desktop==='on'});
   status.textContent='Grafik bulanıklaştırma ayarı kaydedildi. Klinik ekranları bir sonraki açılışta yeni ayarı kullanır.';
  });
  content.append(el('h2','Genel bakış grafiklerinde bulanıklaştırma'),
   el('p','İşaretli cihazlarda müşteri, hasta ve satış grafikleri bulanık gelir; “Grafiği göster” ile açılır. İşareti kaldırılan cihazlarda grafikler doğrudan görünür. Telefon: 768 pikselden dar, tablet: 768–1199, bilgisayar: 1200 ve üzeri ekran.',{className:'muted'}),blurForm);
  content.append(el('h2','Demo e-posta imzası'),mailForm,
   el('a','SMTP ve WhatsApp ayarlarını aç',{href:url('bildirimler')}));
  let compact=false;
  try{compact=localStorage.getItem('vetnet-cpanel-compact')==='1';}catch{}
  const preference=field('compact','Kompakt görünüm',{type:'checkbox',required:false,checked:compact});
  preference.addEventListener('change',event=>{
   document.body.classList.toggle('center-compact',event.target.checked);
   try{localStorage.setItem('vetnet-cpanel-compact',event.target.checked?'1':'0');}catch{}
  });
  content.append(el('h2','Panel görünümü'),preference);
 }
 const leadKinds={demo:'Demo',trial:'Deneme',contact:'İletişim'};
 // Demo başvuruları: durum süzgeci (Tümü / Onaylı / Bekleyen / Olumsuz), tümünü seç, toplu onay / olumsuz / sil, satırda sil.
 const leadGroups=[['all','Tümü',()=>true],['pending','Bekleyen',l=>!['won','lost'].includes(l.stage)],['won','Onaylı',l=>l.stage==='won'],['lost','Onaylanmayan',l=>l.stage==='lost']];
 async function crm(state={}){
  const [{leads},{plans}]=await Promise.all([call('crm'),call('plans')]);
  const initial=params.get('stage');
  let group=state.group||(initial==='won'||initial==='lost'?initial:initial?'pending':'all');
  const picked=new Set((state.picked||[]).filter(id=>leads.some(l=>l.id===id)));
  const search=field('query','Klinik, telefon veya program ara',{type:'search',required:false});
  search.querySelector('input').value=state.term||'';
  const filter=selectField('stage','Görüşme aşaması',[['','Tümü'],...Object.entries(stages)]);
  const kinds=selectField('kind','Başvuru türü',[['','Tümü'],...Object.entries(leadKinds)]);
  const programs=selectField('program','Kullanılan program',[['','Tümü'],...Array.from(new Set(
   leads.map(lead=>lead.current_program).filter(Boolean))).sort((a,b)=>a.localeCompare(b,'tr')).map(name=>[name,name])]);
  if(Object.hasOwn(stages,initial)&&!state.group)filter.querySelector('select').value=initial;
  const controls=el('div','',{className:'center-columns'});controls.append(search,filter,kinds,programs);
  const chips=el('div','',{className:'vzct-chips vzlead-chips',role:'group'});chips.setAttribute('aria-label','Başvuru durumu');
  const drawChips=()=>{chips.replaceChildren(...leadGroups.map(([key,label,test])=>{
   const b=el('button','',{type:'button',className:'vzct-chip vzlead-chip is-'+key+(group===key?' is-active':'')});
   b.append(el('span',label),el('b',number.format(leads.filter(test).length)));
   b.setAttribute('aria-pressed',String(group===key));
   b.addEventListener('click',()=>{group=key;drawChips();draw();});return b;}));};
  const bar=el('div','',{className:'vzlead-bar'}),panel=el('div','',{className:'vzlead-panel'});panel.hidden=true;
  const results=el('div');
  let shown=[];
  const reload=()=>crm({group,term:search.querySelector('input').value});
  const run=async(op,ids,extra={})=>{
   const out={done:[],failed:[],deleted:0};
   const size=op==='approve'?25:200;
   for(let k=0;k<ids.length;k+=size){
    const r=await call('crm-bulk',{op,ids:ids.slice(k,k+size),...extra});
    out.done.push(...(r.done||[]));out.failed.push(...(r.failed||[]));out.deleted+=r.deleted||0;
   }
   await reload();
   const name=id=>leads.find(l=>l.id===id)?.clinic||id;
   const sent=d=>d.mail==='accepted'||['sent','whatsapp'].includes(d.sms);
   const missed=op==='approve'?out.done.filter(d=>!sent(d)&&d.link):[];
   const msg=op==='delete'?out.deleted+' başvuru silindi.':op==='reject'?out.done.length+' başvuru olumsuz olarak işaretlendi.':
    out.done.length+' başvuru onaylandı ve demo hesapları açıldı.'+(missed.length?' '+missed.length+' başvurunun bağlantısı e-posta/SMS ile iletilemedi; aşağıdaki bağlantıları elle iletin.':' Aktivasyon bağlantıları e-posta / SMS ile gönderildi.');
   if(missed.length){
    const box=el('div','',{className:'center-edit vzlead-links'});
    box.append(el('h3','Elle iletilecek aktivasyon bağlantıları (72 saat geçerli)'),table(['Klinik','Bağlantı'],missed.map(d=>[name(d.id),
     el('input','',{value:d.link,readOnly:true,ariaLabel:name(d.id)+' aktivasyon bağlantısı'})])));
    content.prepend(box);
   }
   status.dataset.tone=out.failed.length?'error':'';
   status.textContent=msg+(out.failed.length?' İşlenemeyen '+out.failed.length+': '+out.failed.slice(0,5).map(f=>name(f.id)+' ('+f.error+')').join('; ')+(out.failed.length>5?' …':''):'');
  };
  const ask=(text,label,danger,fn,fields=[])=>{
   panel.hidden=false;panel.className='vzlead-panel'+(danger?' is-danger':'');
   const yes=button(label,async()=>{
    const extra={};for(const f of fields){const input=f.querySelector('input,select');extra[input.name]=input.type==='checkbox'?input.checked:input.type==='number'?Number(input.value):input.value;}
    await fn(extra);});
   yes.className=danger?'vzlead-danger':'';
   const no=el('button','Vazgeç',{type:'button',className:'secondary'});no.addEventListener('click',()=>{panel.hidden=true;});
   const actions=el('div','',{className:'vzlead-panel-actions'});actions.append(yes,no);
   const grid=el('div','',{className:'vzlead-panel-grid'});grid.append(...fields);
   panel.replaceChildren(el('strong',text),...(fields.length?[grid]:[]),actions);
   yes.focus();
  };
  const approvable=ids=>ids.filter(id=>{const l=leads.find(x=>x.id===id);return l&&['demo','trial'].includes(l.kind)&&l.stage!=='won'&&l.stage!=='lost'&&l.phone;});
  const askApprove=ids=>{
   const ok=approvable(ids);
   if(!ok.length){status.dataset.tone='error';status.textContent='Seçilenler arasında onaylanabilecek bekleyen demo başvurusu yok.';return;}
   if(!plans.length){status.dataset.tone='error';status.textContent='Önce bir yazılım paketi tanımlayın.';return;}
   const plan=selectField('plan','Demo paketi',plans.map(item=>[item.id,item.name]));
   const days=field('days','Süre (gün)',{type:'number',min:1,max:90,value:14});
   const verified=field('verified','Başvuru sahiplerinin kimliğini doğruladım',{type:'checkbox',required:false});
   ask(ok.length+' başvuru onaylansın mı? Her biri için yeni demo hesabı açılır, aktivasyon bağlantısı e-posta ve SMS ile gider.'+
    (ok.length<ids.length?' Onaylanamayan '+(ids.length-ok.length)+' başvuru (onaylı, olumsuz, iletişim formu ya da telefonsuz) atlanır.':''),
    'Onayla ve demoları aç',false,async extra=>{
     if(!extra.verified)throw new Error('Kimlik doğrulama kutusunu işaretleyin.');
     await run('approve',ok,{plan:extra.plan,days:extra.days,verified:true});},[plan,days,verified]);
  };
  const askReject=ids=>ask(ids.length+' başvuru “Onaylanmayan” olarak işaretlensin mi? Demo hesabı açılmış olanlar değişmez.','Olumsuz işaretle',false,()=>run('reject',ids));
  const askDelete=ids=>ask(ids.length+' başvuru ve görüşme geçmişi kalıcı olarak silinsin mi? Açılmış demo / bayi hesapları silinmez. Bu işlem geri alınamaz.','Kalıcı olarak sil',true,()=>run('delete',ids));
  const drawBar=()=>{
   const visible=shown.map(l=>l.id),all=visible.length>0&&visible.every(id=>picked.has(id));
   const box=el('input','',{type:'checkbox',checked:all,className:'vzlead-check'});
   box.indeterminate=!all&&visible.some(id=>picked.has(id));box.setAttribute('aria-label','Listelenen tüm başvuruları seç');
   box.addEventListener('change',()=>{for(const id of visible)box.checked?picked.add(id):picked.delete(id);draw();});
   const label=el('label','',{className:'vzlead-all'});label.append(box,el('span','Tümünü seç ('+visible.length+')'));
   const count=el('span',picked.size?picked.size+' seçili':'Seçim yok',{className:'vzlead-count'+(picked.size?' is-on':'')});
   const ids=()=>[...picked];
   const approve=button('✓ Onayla',async()=>askApprove(ids())),reject=button('✕ Onaylama',async()=>askReject(ids())),
    del=button('🗑 Sil',async()=>askDelete(ids())),clear=el('button','Seçimi temizle',{type:'button',className:'vzlead-link'});
   approve.className='vzlead-ok';del.className='vzlead-danger';
   clear.addEventListener('click',()=>{picked.clear();panel.hidden=true;draw();});
   for(const b of [approve,reject,del])b.disabled=!picked.size;
   clear.hidden=!picked.size;
   const actions=el('div','',{className:'vzlead-actions'});actions.append(approve,reject,del,clear);
   bar.replaceChildren(label,count,actions);
  };
  const draw=()=>{
   const term=search.querySelector('input').value.trim().toLocaleLowerCase('tr-TR');
   const stage=filter.querySelector('select').value,kind=kinds.querySelector('select').value,program=programs.querySelector('select').value;
   const test=leadGroups.find(g=>g[0]===group)[2];
   shown=leads.filter(lead=>test(lead)&&(!stage||lead.stage===stage)&&(!kind||lead.kind===kind)&&
    (!program||lead.current_program===program)&&
    [lead.id,lead.clinic,lead.name,lead.email,lead.phone,lead.current_program].join(' ').toLocaleLowerCase('tr-TR').includes(term));
   drawBar();
   results.replaceChildren(el('p',shown.length+' eşleşen başvuru',{className:'muted'}),paginate(shown,rows=>{
    const wrap=table(['','Klinik','Başvuran','Tür','Mevcut program','Tarih','Durum','İşlem'],
     rows.map(lead=>{
      const box=el('input','',{type:'checkbox',checked:picked.has(lead.id),className:'vzlead-check'});
      box.setAttribute('aria-label',lead.clinic+' seç');
      box.addEventListener('change',()=>{box.checked?picked.add(lead.id):picked.delete(lead.id);drawBar();box.closest('tr')?.classList.toggle('is-picked',box.checked);});
      const who=el('div','',{className:'vzlead-who'});who.append(el('strong',lead.name),el('small',lead.phone||lead.email));
      const tone=lead.stage==='won'?'won':lead.stage==='lost'?'lost':'pending';
      const badge=el('span',stages[lead.stage]||lead.stage,{className:'vzlead-badge is-'+tone});
      const ops=el('div','',{className:'vzlead-row-ops'});
      const open=button('Aç',()=>leadDetail(lead.id));
      const del=button('Sil',async()=>askDelete([lead.id]));del.className='vzlead-danger vzlead-sm';open.classList.add('vzlead-sm');
      ops.append(open,del);
      return [box,lead.clinic,who,leadKinds[lead.kind]||lead.kind,lead.current_program||'—',String(lead.created_at||'').slice(0,16),badge,ops];
     }));
    wrap.querySelector('thead th')?.classList.add('vzlead-col-check');
    for(const tr of wrap.querySelectorAll('tbody tr'))if(tr.querySelector('input:checked'))tr.classList.add('is-picked');
    return wrap;
   }));
  };
  controls.addEventListener('input',draw);
  drawChips();
  content.replaceChildren(el('p','Son 200 başvuru · seçip toplu onaylayabilir, olumsuz işaretleyebilir ya da silebilirsiniz.',{className:'muted'}),chips,controls,bar,panel,results);draw();
 }
 async function leadDetail(id){
  const [{lead,history},{plans}]=await Promise.all([call('crm?'+new URLSearchParams({id})),call('plans')]);
  const version=String(history[0]?.id??'0');
  const stage=selectField('stage','Görüşme durumu',Object.entries(stages));
  stage.querySelector('select').value=lead.stage;
  const note=textArea('note','İç görüşme notu',1200);note.querySelector('textarea').required=false;
  const save=async values=>{
   const result=await call('crm',{...values,id,version});
   await leadDetail(id);
   status.textContent='Başvuru değerlendirmesi kaydedildi.';
   if(result.activation){
    const activation=el('div','',{className:'center-edit'});
    activation.append(el('h3','Demo hesabı açıldı'),el('p','Tek kullanımlık bağlantı 72 saat geçerlidir. Bağlantı şifre belirleme ve telefondan imzalanan kabul formunu (Kullanım Sözleşmesi) açar.'),
     el('input','',{value:new URL(result.activation,location.origin).href,readOnly:true,ariaLabel:'Demo aktivasyon bağlantısı'}));
    activation.append(el('p',({
     accepted:'Onay e-postasını SMTP sunucusu kabul etti.',
     failed:'Onay e-postası gönderilemedi. Bağlantıyı elle iletebilirsiniz.',
     disabled:'SMTP kapalı. Bağlantıyı elle iletebilirsiniz.'
    })[result.mail]||''));
    activation.append(el('p',({
     sent:'Aktivasyon bağlantısı başvuru sahibinin telefonuna SMS ile de gönderildi.',
     whatsapp:'SMS yolu ayarlı olmadığından bağlantı başvuru sahibine WhatsApp ile gönderildi.',
     failed:'SMS kuyruğa alınamadı. Bağlantıyı elle iletebilirsiniz.',
     off:'SMS gönderilmedi: merkez SMS yolu (Netgsm) ya da merkez telefon hattı ayarlı değil.'
    })[result.sms]||''));
    content.prepend(activation);
   }
  };
  content.replaceChildren(button('Başvurulara dön',()=>crm()),el('h2',lead.clinic),table(['Bilgi','Değer'],[
   ['Başvuran',lead.name],['E-posta',lead.email],['Telefon',lead.phone],['Tür',leadKinds[lead.kind]],
   ['Paket',plans.find(plan=>plan.id===lead.plan_id)?.name||lead.plan_id||'—'],
   ['Faturalama',lead.billing==='yearly'?'Yıllık':'Aylık'],['Kullanılan program',lead.current_program||'—'],
   ['Mesaj',lead.message||'—'],['Takip numarası',lead.id],['Başvuru zamanı',lead.created_at]
  ]),makeForm([stage,note],'Durumu ve notu kaydet',save));
  const trial=history.find(event=>event.trial_partner);
  if(trial)content.append(button('Açılan abonelik dönemini göster',()=>subscription(trial.trial_partner)));
  else if(['demo','trial'].includes(lead.kind)&&lead.stage!=='lost'&&lead.phone&&plans.length){
   const digits=value=>String(value??'').replace(/[^0-9]/g,'').slice(-10);
   const matching=digits(lead.phone).length===10?(await pickPartners({phone:digits(lead.phone)})).filter(partner=>Number(partner.active)):[];
   const target=selectField('target','Demo hesabı',[['new','Yeni demo hesabı aç'],...matching.map(item=>[item.id,item.name])]);
   const plan=selectField('plan','Demo paketi',plans.map(item=>[item.id,item.name]));
   if(plans.some(item=>item.id===lead.plan_id))plan.querySelector('select').value=lead.plan_id;
   const form=makeForm([target,plan,field('days','Süre (gün)',{type:'number',min:1,max:90,value:14}),
    field('verified','Başvuru sahibinin kimliğini doğruladım',{type:'checkbox',required:true})],
    'Onayla ve demoyu aç',({target,verified,...values})=>save({...values,partnerId:target,
     action:target==='new'?'demo':'trial',stage:'won',verified:verified==='on'}));
   content.prepend(el('h3','Demo onayı'),form);
  }
  content.append(el('h3','Başvuru geçmişi'),paginate(history,rows=>table(['Zaman','Yönetici','İşlem','İç not'],rows.map(row=>[
   row.created_at,row.actor,row.trial_partner?'Deneme başlatıldı':stages[row.stage],row.note||'—'
  ]))));
 }

 // İletişim Mesajları: satış sitesi formu → liste, ayrıntı, e-posta ile yanıt (altına şirket imzası otomatik eklenir).
 const contactStates={new:'Yeni',read:'Okundu',replied:'Yanıtlandı',archived:'Arşiv'};
 const contactTime=t=>t?new Date(t*1000).toLocaleString('tr-TR',{day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
 const contactBadge=state=>el('span',contactStates[state]||state,{className:'vzct-badge is-'+state});
 // Yıl Özeti › "Yenilikler hakkında bilgi almak için tıklayın" talepleri: bayi adı, kullanıcı, bayi telefonu, IP, tarih-saat.
 const infoStates={new:'Yeni',called:'Arandı',closed:'Kapandı'};
 async function infoRequests(filter={status:'new',q:'',page:1}){
  const data=await call('info-requests?'+new URLSearchParams(filter));
  const c=data.counts||{},all=Object.values(c).reduce((a,n)=>a+n,0);
  const chips=el('div','',{className:'vzct-chips',role:'tablist'});
  for(const [key,label] of [['new','Yeni ('+(c.new||0)+')'],['called','Arandı ('+(c.called||0)+')'],['closed','Kapandı ('+(c.closed||0)+')'],['','Tümü ('+all+')']]){
   const b=el('button',label,{type:'button',className:'vzct-chip'+(filter.status===key?' is-active':'')});
   b.setAttribute('aria-pressed',String(filter.status===key));
   b.addEventListener('click',()=>infoRequests({...filter,status:key,page:1}));chips.append(b);
  }
  const search=el('input','',{type:'search',placeholder:'Bayi, kullanıcı veya telefon ara',value:filter.q,className:'vzct-search'});
  search.setAttribute('aria-label','Bilgi taleplerinde ara');
  let timer;search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>infoRequests({...filter,q:search.value.trim(),page:1}),350);});
  const bar=el('div','',{className:'vzct-bar'});bar.append(chips,search);
  const msg=el('p','',{className:'muted',role:'status'});
  const act=async(fn,ok)=>{try{await fn();msg.textContent=ok;await infoRequests(filter);}catch(e){msg.textContent=e.message;}};
  const rows=(data.items||[]).map(r=>{
   const dealer=el('div','',{className:'vzir-who'});dealer.append(el('strong',r.dealer_name||'—'),el('small',(r.segment==='lv'?'Büyükbaş':'Kedi-köpek')+' · '+r.year+' Yıl Özeti'));
   const user=el('div','',{className:'vzir-who'});user.append(el('strong',r.user_name||r.username||'—'),el('small',(r.username&&r.username!==r.user_name?r.username+' · ':'')+({dealer:'Bayi yöneticisi',branch:'Şube yöneticisi',staff:'Personel'}[r.role]||r.role||'')));
   const tel=String(r.dealer_phone||'');
   const phone=tel?el('a',tel,{href:'tel:'+tel.replace(/[^\d+]/g,''),className:'vzir-tel'}):el('span','Kayıtlı değil',{className:'muted'});
   const status=el('div','',{className:'vzir-st'});status.append(el('span',infoStates[r.status]||r.status,{className:'vzct-badge is-'+(r.status==='new'?'new':r.status==='called'?'replied':'archived')}));
   if(r.called_at)status.append(el('small',contactTime(r.called_at)+(r.called_by?' · '+r.called_by:'')));
   if(r.note)status.append(el('small',r.note));
   const tools=el('div','',{className:'vzir-acts'});
   const note=el('input','',{type:'text',placeholder:'Görüşme notu',value:r.note||'',maxLength:500,className:'vzir-note'});note.setAttribute('aria-label','Görüşme notu');
   const called=el('button',r.status==='called'?'Notu kaydet':'Arandı',{type:'button',className:'primary'});
   called.addEventListener('click',()=>act(()=>call('info-request-status',{id:r.id,status:'called',note:note.value.trim()}),'Arandı olarak işaretlendi.'));
   const close=el('button',r.status==='closed'?'Yeniden aç':'Kapat',{type:'button'});
   close.addEventListener('click',()=>act(()=>call('info-request-status',{id:r.id,status:r.status==='closed'?'new':'closed',note:note.value.trim()}),'Durum güncellendi.'));
   tools.append(note,called,close);
   if(department==='owner'){const del=el('button','Sil',{type:'button',className:'danger'});del.addEventListener('click',()=>{if(confirm('Bu bilgi talebi silinsin mi?'))act(()=>call('info-request-delete',{id:r.id}),'Talep silindi.');});tools.append(del);}
   return [status,contactTime(r.created_at),dealer,user,phone,r.ip||'—',tools];
  });
  const parts=[bar,msg,table(['Durum','Tarih ve saat','Bayi','Kullanıcı','Bayi telefonu','IP','İşlem'],rows)];
  const pages=Math.max(1,Math.ceil((data.total||0)/(data.size||50)));
  if(pages>1){
   const nav=el('div','',{className:'vzir-pages'});
   const prev=el('button','‹ Önceki',{type:'button',disabled:filter.page<=1});prev.addEventListener('click',()=>infoRequests({...filter,page:filter.page-1}));
   const next=el('button','Sonraki ›',{type:'button',disabled:filter.page>=pages});next.addEventListener('click',()=>infoRequests({...filter,page:filter.page+1}));
   nav.append(prev,el('span',filter.page+' / '+pages),next);parts.push(nav);
  }
  content.replaceChildren(...parts);
  if(filter.q){search.focus();search.setSelectionRange(search.value.length,search.value.length);}
 }
 async function contactInbox(filter={status:'',q:''}){
  const open=new URLSearchParams(location.search).get('mesaj');
  if(open&&!contactInbox.opened){contactInbox.opened=true;return contactDetail(Number(open));}
  const data=await call('contact-messages?'+new URLSearchParams(filter));
  const chips=el('div','',{className:'vzct-chips',role:'tablist'});
  const total=Object.entries(data.counts).filter(([k])=>k!=='archived').reduce((a,[,n])=>a+n,0);
  for(const [key,label] of [['','Tümü ('+total+')'],['new','Yeni ('+(data.counts.new||0)+')'],['read','Okundu'],['replied','Yanıtlandı'],['archived','Arşiv']]){
   const b=el('button',label,{type:'button',className:'vzct-chip'+(filter.status===key?' is-active':'')});
   b.setAttribute('aria-pressed',String(filter.status===key));
   b.addEventListener('click',()=>contactInbox({...filter,status:key}));chips.append(b);
  }
  const search=el('input','',{type:'search',placeholder:'Ad, e-posta, konu veya klinik ara',value:filter.q,className:'vzct-search'});
  search.setAttribute('aria-label','Mesajlarda ara');
  let timer;search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>contactInbox({...filter,q:search.value.trim()}),350);});
  const bar=el('div','',{className:'vzct-bar'});bar.append(chips,search);
  const parts=[bar];
  if(!data.smtp)parts.push(el('p','E-posta (SMTP) ayarı kapalı: yanıtlar gönderilemez. Bildirim Merkezi’nden SMTP bilgilerini girin.',{className:'vzct-warn'}));
  parts.push(paginate(data.messages,rows=>table(['Durum','Tarih','Gönderen','Konu','Mesaj'],rows.map(m=>{
   const who=el('button','',{type:'button',className:'vzct-who'});who.append(el('strong',m.name),el('small',m.email+(m.company?' · '+m.company:'')));
   who.addEventListener('click',()=>contactDetail(m.id));
   return [contactBadge(m.status),contactTime(m.created_at),who,m.subject,m.preview];
  }))));
  content.replaceChildren(...parts);
  if(filter.q){search.focus();search.setSelectionRange(search.value.length,search.value.length);}
 }
 async function contactDetail(id){
  const {message:m,replies,signature}=await call('contact-message?'+new URLSearchParams({id}));
  const head=el('div','',{className:'vzct-head'});
  const back=button('← Mesajlara dön',()=>contactInbox());
  head.append(back,contactBadge(m.status));
  const card=el('article','',{className:'vzct-card'});
  const meta=el('dl','',{className:'vzct-meta'});
  for(const [k,v,href] of [['Gönderen',m.name],['E-posta',m.email,'mailto:'+m.email],['Telefon',m.phone,m.phone?'tel:'+m.phone.replace(/[^0-9+]/g,''):''],['Klinik / işletme',m.company],['Tarih',contactTime(m.created_at)]]){
   if(!v)continue;const dd=el('dd');dd.append(href?el('a',v,{href}):document.createTextNode(v));meta.append(el('dt',k),dd);
  }
  card.append(el('h3',m.subject),meta,el('div',m.message,{className:'vzct-body'}));
  const thread=el('div','',{className:'vzct-thread'});
  for(const r of replies){const item=el('article','',{className:'vzct-reply'});item.append(el('small','Yanıt · '+r.actor+' · '+contactTime(r.created_at)),el('div',r.body,{className:'vzct-body'}));thread.append(item);}
  const subject=field('subject','Konu',{value:'Re: '+m.subject,maxLength:200});
  const bodyLabel=el('label','Yanıtınız');const area=el('textarea','',{name:'body',rows:8,maxLength:8000,required:true,placeholder:'Merhaba '+m.name+',\n\n'});bodyLabel.append(area);
  const sig=el('div','',{className:'vzct-sig'});sig.append(el('small','E-postanın altına otomatik eklenecek imza (Yasal Metinler › Şirket bilgileri):'),el('pre',signature));
  const form=makeForm([subject,bodyLabel,sig],'Yanıtı e-posta ile gönder',async values=>{
   await call('contact-reply',{id:m.id,subject:values.subject,body:values.body});
   await contactDetail(m.id);status.textContent='Yanıt '+m.email+' adresine gönderildi.';
  });
  form.className='vzct-form';
  const actions=el('div','',{className:'vzct-actions'});
  const setState=(label,state,msg)=>button(label,async()=>{await call('contact-status',{id:m.id,status:state});status.textContent=msg;await contactInbox();});
  actions.append(m.status==='archived'?setState('Arşivden çıkar','read','Mesaj arşivden çıkarıldı.'):setState('Arşivle','archived','Mesaj arşive taşındı.'),
   setState('Okunmadı olarak işaretle','new','Mesaj okunmadı olarak işaretlendi.'));
  const del=el('button','Sil',{type:'button',className:'vzct-delete'});let armed=false;
  del.addEventListener('click',async()=>{if(!armed){armed=true;del.textContent='Kalıcı olarak silmek için tekrar tıklayın';return;}
   try{await call('contact-delete',{id:m.id});status.textContent='Mesaj silindi.';await contactInbox();}catch(e){status.dataset.tone='error';status.textContent=e.message;}});
  actions.append(del);
  content.replaceChildren(head,card,...(replies.length?[el('h3','Gönderilen yanıtlar'),thread]:[]),el('h3','Yanıt yaz'),form,actions);
  area.focus({preventScroll:true});
 }
 async function subscription(id,selectedPlan){
  const {terms,plans,day}=await call('subscription?'+new URLSearchParams({id}));
  // Süre seçilince bitiş tarihi kendiliğinden hesaplanır (varsayılan 1 yıl); elle seçimde bitiş başlangıçtan önce olamaz.
  const years=selectField('years','Abonelik süresi',[
   ['','Bitiş tarihini elle seç'],['m1','1 ay'],['m3','3 ay'],['m6','6 ay'],...Array.from({length:10},(_,i)=>[String(i+1),(i+1)+' yıl'])
  ]);
  years.querySelector('select').value='1';
  const start=field('starts_on','Başlangıç',{type:'date',value:day,required:true});
  const end=field('ends_on','Bitiş',{type:'date',required:true});
  const updateEnd=()=>{
   const value=start.querySelector('input').value;
   const choice=years.querySelector('select').value;
   const months=choice.startsWith('m')?Number(choice.slice(1)):Number(choice)*12;
   const input=end.querySelector('input');input.readOnly=Boolean(months);input.min=value||'';
   if(!value||!months)return;
   const [year,month,date]=value.split('-').map(Number);
   const total=month-1+months, ty=year+Math.floor(total/12), tm=total%12;
   const lastDay=new Date(Date.UTC(ty,tm+1,0)).getUTCDate();
   const target=new Date(Date.UTC(ty,tm,Math.min(date,lastDay)));
   target.setUTCDate(target.getUTCDate()-1);
   input.value=target.toISOString().slice(0,10);
  };
  start.addEventListener('input',updateEnd);start.addEventListener('change',updateEnd);years.addEventListener('change',updateEnd);updateEnd();
  const packageField=selectField('plan','Paket',plans.map(plan=>[plan.id,plan.name]));
  const defaultPlan=selectedPlan||terms.find(term=>term.kind!=='upgrade'&&term.status==='active')?.plan_id;
  if(defaultPlan)packageField.querySelector('select').value=defaultPlan;
  const kinds={assigned:'Yönetici ataması',trial:'Deneme (demo)',paid:'Ödeme',upgrade:'Süreli deneme paketi'};
  const liveUpgrade=terms.find(term=>term.kind==='upgrade'&&term.status!=='expired');
  // Süreli deneme paketi: seçilen paket N gün kullanılır, süre dolunca bayi kendi paketine kendiliğinden döner.
  const trialBox=el('section','',{className:'center-edit center-upgrade'});
  trialBox.append(el('h3','Süreli deneme paketi oluştur'),
   el('p','Bayi seçtiğiniz paketi yazdığınız gün kadar kullanır; süre dolunca otomatik olarak mevcut paketine geri döner. Kayıtları etkilenmez. Deneme, mevcut dönemin bitiş tarihini aşamaz.',{className:'muted'}));
  if(liveUpgrade){
   trialBox.append(el('p','Şu an: '+liveUpgrade.plan_name+' denemesi · '+liveUpgrade.starts_on+' → '+liveUpgrade.ends_on,{className:'center-upgrade-now'}),
    button('Denemeyi şimdi bitir',async()=>{await call('subscription-upgrade-end',{partnerId:id});await subscription(id);status.textContent='Süreli deneme bitirildi; bayi kendi paketine döndü.';}));
  }
  const rankOf=plan=>plan?(Number.isInteger(plan.rank)?plan.rank*1e9:Number(plan.yearly??(plan.monthly!=null?plan.monthly*12:0))||0):0;
  const baseTerm=terms.find(term=>term.kind!=='upgrade'&&term.status==='active');
  const upper=baseTerm?plans.filter(plan=>rankOf(plan)>rankOf(plans.find(item=>item.id===baseTerm.plan_id))):[];
  if(!baseTerm)trialBox.append(el('p','Bayinin etkin bir dönemi yok. Önce yukarıdan bir dönem tanımlayın; deneme bitince bu pakete dönülür.',{className:'muted'}));
  else if(!upper.length)trialBox.append(el('p','Bayi zaten en üst paketi ('+baseTerm.plan_name+') kullanıyor; denenecek üst paket yok.',{className:'muted'}));
  else trialBox.append(makeForm([selectField('plan','Denenecek üst paket (mevcut: '+baseTerm.plan_name+')',upper.map(plan=>[plan.id,plan.name])),
   field('days','Süre (gün)',{type:'number',min:1,max:365,value:14})],
   liveUpgrade?'Yeni denemeyi başlat (mevcut deneme biter)':'Süreli denemeyi başlat',async values=>{
    const r=await call('subscription-upgrade',{...values,days:Number(values.days),partnerId:id});await subscription(id);
    status.textContent=r.plan+' denemesi '+r.ends+' tarihine kadar tanımlandı; sonra '+r.returnsTo+' paketine dönülecek.';
   }));
  content.replaceChildren(button('Bayiye dön',()=>detail(id)),el('h3','Paket ve abonelik'),
   table(['Paket','Tür','Başlangıç','Bitiş','Durum'],terms.map(term=>[
    term.plan_name,kinds[term.kind]||term.kind,term.starts_on,term.ends_on,({active:'Etkin',expired:'Süresi doldu',scheduled:'Planlandı'})[term.status]
   ])),
   el('p','Yeni dönem kaydettiğinizde seçilen tarihlerle çakışan dönemler bu dönemle değiştirilir.',{className:'muted'}),
   makeForm([packageField,
    (()=>{const k=selectField('kind','Dönem türü',[['assigned','Yönetici ataması (gerçek kullanım)'],['trial','Deneme (demo)']]);
     k.append(el('small','Ücretsiz demodan üst pakete geçişte demo örnek verileri (bağlı tüm kayıtlarla) silinir; bayinin kendi girdiği kayıtlar korunur. Gerçek kullanım için "Yönetici ataması" seçin.',{className:'muted'}));return k;})(),
    years,start,end
   ],'Paketi ve dönemi kaydet',async ({years,...values})=>{
    if(!values.starts_on||!values.ends_on)throw new Error('Başlangıç ve bitiş tarihlerini seçin.');
    if(values.ends_on<values.starts_on)throw new Error('Bitiş tarihi ('+values.ends_on.split('-').reverse().join('.')+') başlangıçtan ('+values.starts_on.split('-').reverse().join('.')+') önce olamaz. Yılı kontrol edin.');
    await call('subscription',{...values,partnerId:id});await subscription(id);
    status.textContent='Abonelik dönemi kaydedildi.';
   }),
   trialBox
  );
 }
 const supportCall=(path='',body)=>opsFetch('/api/support'+path,body,session.scopeId);
 let supportOpened=false;
 async function support(){
  const wanted=params.get('talep');
  if(wanted&&!supportOpened&&/^[a-f0-9]{32}$/.test(wanted)){supportOpened=true;return supportDetail(wanted);}
  const {tickets}=await supportCall();
  const search=field('query','Konu, bayi veya şube ara',{type:'search',required:false});
  const filter=selectField('state','Talep durumu',[['','Tümü'],['Açık','Açık'],['Çözüldü','Çözüldü']]);
  const controls=el('div','',{className:'center-columns'});controls.append(search,filter);
  const results=el('div');
  const draw=()=>{
   const query=search.querySelector('input').value.trim().toLocaleLowerCase('tr-TR');
   const state=filter.querySelector('select').value;
   const shown=tickets.filter(ticket=>(!state||ticket.status===state)&&
    [ticket.subject,ticket.partner_name,ticket.branch_name].join(' ').toLocaleLowerCase('tr-TR').includes(query));
   results.replaceChildren(paginate(shown,rows=>table(['Talep','Bayi / Şube','Departman','Öncelik','Son yanıt','Durum'],
    rows.map(ticket=>[button(ticket.subject,()=>supportDetail(ticket.id)),
     [ticket.partner_name,ticket.branch_name].join(' · '),ticket.department,ticket.urgency,ticket.last_reply_at,ticket.status]))));
  };
  controls.addEventListener('input',draw);
  content.replaceChildren(controls,results);draw();
 }
 // Destek temsilcileri: yanıtlar seçilen ad ve küçük siluetle bayiye görünür. Seçim bilette ve bu tarayıcıda hatırlanır.
 const SUPPORT_AGENTS=[['Derya F.','f'],['Elif K.','f'],['Zeynep A.','f'],['Merve T.','f'],['Ayşe B.','f'],['Ahmet D.','m'],['Murat Ç.','m'],['Emre Y.','m'],['Burak S.','m'],['Kerem O.','m']];
 const agentGender=name=>(SUPPORT_AGENTS.find(([n])=>n===name)||[])[1]||'';
 const SILHOUETTE={f:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.2c-3.1 0-5.3 2.4-5.3 5.6 0 2.3.6 4.3-.8 6.2 1.3.6 2.7.8 4 .7A3.7 3.7 0 0 0 12 16a3.7 3.7 0 0 0 2.1-.3c1.3.1 2.7-.1 4-.7-1.4-1.9-.8-3.9-.8-6.2 0-3.2-2.2-5.6-5.3-5.6z"/><path d="M4.5 21c.6-3 3.6-4.6 7.5-4.6s6.9 1.6 7.5 4.6z"/></svg>',
  m:'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8.2" r="4.2"/><path d="M4 21c.7-3.4 3.9-5.2 8-5.2s7.3 1.8 8 5.2z"/></svg>',
  c:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V9l8-5 8 5v12h-5v-6H9v6z"/></svg>'};
 const avatar=(kind)=>{const a=el('span','',{className:'sp-avatar sp-'+kind});a.innerHTML=SILHOUETTE[kind]||SILHOUETTE.c;return a;};
 const roleTitle=department=>department==='Muhasebe'?'Muhasebe Uzmanı':department==='Satış'?'Müşteri Temsilcisi':'Teknik Destek Operatörü';
 const fmtDate=v=>{const d=new Date(String(v||'').replace(' ','T'));return isNaN(d)?String(v||''):d.toLocaleString('tr-TR',{day:'2-digit',month:'long',year:'numeric',hour:'2-digit',minute:'2-digit'});};
 async function supportDetail(id){
  const path='/'+encodeURIComponent(id);
  const {ticket,replies}=await supportCall(path);
  const head=el('div','',{className:'sp-head'});
  head.append(button('‹ Taleplere dön',support),el('h2',ticket.subject));
  const cards=el('div','',{className:'sp-cards'});
  for(const [label,value,tone] of [['Durum',ticket.status,ticket.status==='Açık'?'open':'done'],['Son yanıt',fmtDate(ticket.last_reply_at||ticket.updated_at),''],['Departman',ticket.department,''],['Öncelik',ticket.urgency,ticket.urgency==='Yüksek'?'hot':''],['Bayi / Şube',[ticket.partner_name,ticket.branch_name].filter(Boolean).join(' · '),'']]){
   const c=el('div','',{className:'sp-card'+(tone?' sp-'+tone:'')});c.append(el('small',label),el('strong',value||'—'));cards.append(c);
  }
  const thread=el('div','',{className:'sp-thread'});
  for(const reply of replies){
   const center=reply.side==='Yönetim';
   const g=center?(agentGender(reply.author)||'c'):'c';
   const msg=el('article','',{className:'sp-msg'+(center?' sp-center':' sp-dealer')});
   const top=el('header');
   const who=el('div','',{className:'sp-who'});
   who.append(el('strong',reply.author));
   if(center)who.append(el('span','Yetkili',{className:'sp-badge'}));
   who.append(el('time',fmtDate(reply.created_at)));
   top.append(avatar(center?g:'c'),who);
   const body=el('div','',{className:'sp-body'});body.textContent=reply.body;
   msg.append(top,body);
   for(const file of reply.files||[]) msg.append(el('a','📎 '+file.name+' · '+Math.ceil(file.size_bytes/1000)+' KB',{className:'button small',href:'/api/support'+path+'/attachment/'+encodeURIComponent(file.id),download:''}));
   thread.append(msg);
  }
  content.replaceChildren(head,cards,thread);
  if(ticket.status!=='Açık')return;
  const lastAgent=[...replies].reverse().find(r=>r.side==='Yönetim'&&agentGender(r.author))?.author;
  let saved='';try{saved=localStorage.getItem('vz-support-agent')||'';}catch{}
  const form=el('form','',{className:'sp-reply'});
  const pick=el('div','',{className:'sp-agents',role:'radiogroup'});pick.setAttribute('aria-label','Yanıtlayan');
  let agent=lastAgent||(agentGender(saved)?saved:SUPPORT_AGENTS[0][0]);
  const drawPick=()=>{pick.replaceChildren(...SUPPORT_AGENTS.map(([n,g])=>{const b=el('button','',{type:'button',className:'sp-agent'+(n===agent?' on':'')});b.setAttribute('aria-pressed',String(n===agent));b.append(avatar(g),el('span',n));b.addEventListener('click',()=>{agent=n;drawPick();sig();});return b;}));};
  const hint=el('p','',{className:'sp-hint'});
  const text=el('textarea','',{name:'body',maxLength:5000,required:true,rows:7,placeholder:'Yanıtınızı yazın…'});
  const sign=el('input','',{type:'checkbox',checked:true});const signLabel=el('label','',{className:'sp-check'});signLabel.append(sign,el('span','İmza ekle'));
  const preview=el('pre','',{className:'sp-sign'});
  const sig=()=>{preview.textContent='Saygılarımla\n'+agent+'\n'+roleTitle(ticket.department);preview.hidden=!sign.checked;hint.textContent=lastAgent&&agent!==lastAgent?'Bu talepte önceki yanıtlar '+lastAgent+' adıyla yazıldı; yanıtlayan değişecek.':'Yanıt bayiye “'+agent+' · Yetkili” olarak görünür.';};
  sign.addEventListener('change',sig);
  const firstName=ticket.partner_name||'';
  const quick=el('div','',{className:'sp-quick'});
  for(const [label,t] of [['Selamlama','Merhaba,\n\nTalebiniz için teşekkür ederiz. '],['İnceleniyor','Talebinizi teknik ekibimize ilettik ve inceliyoruz. Gelişme olduğunda bu talep üzerinden hemen bilgi vereceğiz.'],['Çözüldü','Bildirdiğiniz konu çözüldü. Sayfayı yenileyerek kontrol edebilirsiniz. Başka bir sorunuz olursa bu talebe yazmanız yeterli.'],['Ek bilgi iste','Konuyu hızla çözebilmemiz için ekran görüntüsü ve hatanın oluştuğu sayfa adını paylaşabilir misiniz?'],['Kapanış','Yardımcı olabileceğimiz farklı bir konu olursa iletmenizden mutluluk duyarız.']]){
   const b=button(label,()=>{text.value=(text.value?text.value.trimEnd()+'\n\n':'')+t;text.focus();});b.classList.add('small');quick.append(b);
  }
  const send=el('button','Yanıtı gönder',{type:'submit',className:'button primary'});
  const close=button('Talebi kapat',async()=>{if(!confirm('Talep kapatılsın mı?'))return;await supportCall(path,{action:'close'});await supportDetail(id);});
  const status=el('p','',{className:'sp-status',role:'status'});
  form.addEventListener('submit',async e=>{e.preventDefault();const body=text.value.trim();if(!body)return;send.disabled=true;
   try{try{localStorage.setItem('vz-support-agent',agent);}catch{}
    await supportCall(path,{body:sign.checked?body+'\n\n'+preview.textContent:body,agent});await supportDetail(id);}
   catch(err){status.textContent=err.message||'Gönderilemedi.';send.disabled=false;}});
  const actions=el('div','',{className:'sp-actions'});actions.append(send,close);
  form.append(el('h3','Yanıtla'),el('small','Yanıtlayan',{className:'sp-label'}),pick,hint,quick,text,signLabel,preview,actions,status);
  drawPick();sig();content.append(form);
 }
 async function audit(){const {events}=await call('audit');content.replaceChildren(el('h2','Son 100 yönetim işlemi'),paginate(events,rows=>table(['Tarih','İşlem','Hedef'],rows.map(e=>[e.created_at,e.action,e.target_id]))));}
 // Sayfa yüklenirken hata olursa boş ekran yerine mesaj, hata kodu ve yeniden deneme gösterilir.
 const runTab=async()=>{
  try{await tab[2]();}
  catch(error){
   const box=el('div','',{className:'center-load-error'});
   box.append(el('h3',tab[1]+' açılamadı'),el('p',error?.message||String(error)),
    el('p','Sorun sürerse Sistem ve güvenlik › Sistem Sağlığı sayfasındaki “Son sunucu hataları” listesinde ayrıntı görünür.',{className:'muted'}));
   const again=el('button','Yeniden dene',{type:'button'});again.addEventListener('click',()=>{content.replaceChildren(el('p','Yükleniyor…'));runTab();});
   box.append(again);content.replaceChildren(box);
  }
 };
 await runTab();
}
