import {opsFetch} from "./center-ops.js";
import {paginate} from "./paged.js?v=2";
import {saasTerms,termValue} from "./saas-market.js?v=4";
import {termDate,termStatus} from "./saas-subscription.js";

// VetZimo Mağaza: abonelik paketleri, kendi telefonunuzun SMS/WhatsApp paketleri, VetZimo SMS (kurumsal başlık) paketleri,
// ek kapasite ve siparişler ayrı sekmelerde. Ödeme: kredi/banka kartı (TEB Sanal POS, 3D Secure) ya da EFT/havale.
const money=value=>new Intl.NumberFormat("tr-TR",{style:"currency",currency:"TRY"}).format(value/100);
const unitMoney=value=>new Intl.NumberFormat("tr-TR",{style:"currency",currency:"TRY",minimumFractionDigits:2,maximumFractionDigits:3}).format(value/100);
const quantity=value=>new Intl.NumberFormat("tr-TR").format(value);
const labels={pending:"Ödeme bekleniyor",review:"Havale kontrolünde",paid:"Ödendi",failed:"Ödeme tamamlanmadı",rejected:"Reddedildi"};
const periodLabel={monthly:"Aylık",yearly:"Yıllık"};
const CAPACITY=["users","branches","patients","clients","storage","other"];
const MESSAGE_KINDS={sms:"SMS",whatsapp:"WhatsApp mesajı",vsms:"VetZimo SMS"};
const TABS=[
  ["abonelik","Abonelik paketleri","Tüm modüller tek pakette"],
  ["telefon","Kendi telefonunuzun paketleri","SMS ve WhatsApp"],
  ["vetzimo-sms","VetZimo SMS paketleri","Kurumsal başlıklı SMS"],
  ["kapasite","Ek kapasite","Kullanıcı, şube, depolama"],
  ["siparisler","Siparişlerim","Ödeme ve havale durumu"],
];
const ICON={
  abonelik:'<path d="M5 12.5 10 17 19 7"/><rect x="2.5" y="2.5" width="19" height="19" rx="5"/>',
  telefon:'<rect x="6.5" y="2.5" width="11" height="19" rx="2.6"/><path d="M10.5 18.2h3"/>',
  "vetzimo-sms":'<path d="M4 5.5h16v10H9.5L5 19.5v-4H4z"/><path d="M8 9.3h8M8 12h5"/>',
  kapasite:'<path d="M4 7.5 12 3l8 4.5-8 4.5z"/><path d="m4 12 8 4.5 8-4.5M4 16.5 12 21l8-4.5"/>',
  siparisler:'<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
  whatsapp:'<path d="M20 11.6a8 8 0 0 1-11.8 7L4 20l1.4-4A8 8 0 1 1 20 11.6Z"/><path d="M9 8.3c-.6 1.8 1.6 4.6 3.6 5l1.2-1.1 2 1.1"/>',
  shield:'<path d="M12 3 4.5 6v5.5c0 4.6 3.2 8 7.5 9.5 4.3-1.5 7.5-4.9 7.5-9.5V6z"/><path d="m8.8 12 2.2 2.2 4.4-4.5"/>',
  bank:'<path d="M3 9.5 12 4l9 5.5M5 10v7M9.5 10v7M14.5 10v7M19 10v7M3 20h18"/>',
  infinity:'<path d="M7.2 8.5a3.5 3.5 0 1 0 0 7c3.3 0 6.3-7 9.6-7a3.5 3.5 0 1 1 0 7c-3.3 0-6.3-7-9.6-7Z"/>',
  bolt:'<path d="M13 2.5 5 13.5h6.5L10.5 21.5 19 10h-6.5z"/>',
  check:'<path d="m5 12.5 4.5 4.5L19 7.5"/>',
  cross:'<path d="m7 7 10 10M17 7 7 17"/>',
  lock:'<rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/>',
};
const icon=(name,cls="vzs-ico")=>`<svg class="${cls}" viewBox="0 0 24 24" aria-hidden="true">${ICON[name]||ICON.abonelik}</svg>`;
const esc=s=>String(s??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[c]);
const reduced=()=>matchMedia("(prefers-reduced-motion: reduce)").matches;

function ensureStyles(){
  if (document.getElementById("vzs-style")) return;
  const link=document.createElement("link");
  link.id="vzs-style";link.rel="stylesheet";link.href="/store-shop.css?v=6";
  document.head.append(link);
}

export async function mountCreditShop(ui,{section=""}={}) {
  const {view,el,field,selectField,makeForm,link,status}=ui;
  ensureStyles();
  const data=await opsFetch("/api/saas/store");
  if (!view.isConnected) return;
  const div=(cls,html="")=>{const n=document.createElement("div");n.className=cls;if(html)n.innerHTML=html;return n;};
  const click=(label,action,primary=false,extra="")=>{const b=el("button",label,{type:"button",className:("button "+(primary?"primary ":"")+extra).trim()});b.addEventListener("click",action);return b;};
  const state=data.subscription;
  const current=state.current||state.terms.find(t=>t.status==="scheduled")||state.terms[0];
  const trial=state.current?.kind==="trial";
  const today=Date.parse(new Date(Date.now()+108e5).toISOString().slice(0,10));
  const daysLeft=current?Math.max(0,Math.round((Date.parse(current.ends_on)-today)/864e5)):0;
  const termDays=current?Math.max(1,Math.round((Date.parse(current.ends_on)-Date.parse(current.starts_on||current.ends_on))/864e5)):1;
  const methods=[...(data.card?[["card","Kredi / banka kartı (3D Secure)"]]:[]),...(data.bank?[["bank","EFT / Havale"]]:[])];
  const balances=data.addonBalances||{};
  const kinds=data.addonKinds||{};
  const addons=data.addons||[];
  const vz=data.vetzimoSms||{available:false,active:false};
  const currentPlan=data.plans.find(p=>p.name===current?.plan_name);
  const pendingOrders=data.orders.filter(o=>o.status==="pending"||o.status==="review").length;
  const teb=data.cardGateway!=="paytr";
  const noPay="Çevrim içi ödeme henüz açılmadı. Kart (TEB Sanal POS) ve havale bilgileri VetZimo yönetimi tarafından tanımlandığında buradan ödeyebilirsiniz.";
  const tellNoPay=()=>{status.textContent=noPay;status.scrollIntoView?.({block:"nearest"});};

  // ── Vitrin: hareketli renkli başlık + abonelik durumu + kalan krediler
  view.replaceChildren();
  const hero=div("vzs-hero");
  const left=div("vzs-hero-main");
  left.innerHTML=`<span class="vzs-eyebrow">${trial?"DENEME SÜRESİ":"VETZİMO MAĞAZA"}</span>
    <h1>${trial?"Deneme sürenizi kesintisiz bir aboneliğe çevirin.":"Kliniğinizi büyütecek her şey tek mağazada."}</h1>
    <p>${trial?"Girdiğiniz tüm kayıtlar korunur; pakete geçtiğiniz anda kaldığınız yerden devam edersiniz.":"Abonelik, kendi telefonunuzdan giden SMS ve WhatsApp paketleri, kurumsal başlıklı VetZimo SMS ve ek kapasite. Kartla anında ya da havaleyle."}</p>`;
  const trust=div("vzs-trust");
  trust.innerHTML=[["shield",teb?"3D Secure · TEB Sanal POS":"3D Secure · PayTR"],["bank","EFT / Havale"],["infinity","Ek krediler süresiz"],["bolt","Onayda anında tanımlanır"]]
    .map(([i,t])=>`<span>${icon(i)}${esc(t)}</span>`).join("")+(teb?`<span class="vzs-cards" aria-label="Kabul edilen kartlar">${["troy:TROY","mastercard:Mastercard","visa:Visa"].map(x=>{const[f,n]=x.split(":");return `<img src="/img/pay/${f}.svg" alt="${n}" width="40" height="20">`;}).join("")}</span>`:"")+`<a class="vzs-terms" href="/platform/yasal/odeme-kosullari" target="_blank" rel="noopener">${icon("shield")}${esc("Ödeme ve İade Koşulları")}</a>`;
  left.append(trust);
  const card=div("vzs-plan-card");
  const pct=current?Math.min(100,Math.max(3,Math.round(daysLeft/termDays*100))):0;
  card.innerHTML=`<div class="vzs-plan-top"><span class="vzs-chip">${esc(current?.plan_name||"Abonelik")}</span><small>${esc(termStatus[state.status]||"")}</small></div>
    <div class="vzs-plan-mid"><div class="vzs-ring" style="--p:${pct}"><div><strong>${current?quantity(daysLeft):"—"}</strong><small>gün kaldı</small></div></div>
    <p>${current?(state.status==="expired"?"Abonelik süreniz "+esc(termDate(current.ends_on))+" tarihinde sona erdi.":(trial?"Deneme süreniz ":"Aboneliğiniz ")+esc(termDate(current.ends_on))+" tarihine kadar geçerli."):"Abonelik dönemi henüz tanımlanmadı."}</p></div>`;
  const credits=div("vzs-credit-row");
  credits.innerHTML=[["telefon","Telefon SMS ek kredisi",balances.sms||0],["whatsapp","WhatsApp ek kredisi",balances.whatsapp||0],["vetzimo-sms","VetZimo SMS kredisi",balances.vsms||0]]
    .map(([i,t,v])=>`<div class="vzs-credit">${icon(i)}<span>${esc(t)}</span><strong data-count="${Number(v)||0}">0</strong></div>`).join("");
  card.append(credits);
  hero.append(div("vzs-blob a"),div("vzs-blob b"),div("vzs-blob c"),left,card);
  view.append(hero);
  if (section==="odeme-tamam") view.append(el("p","Ödemeniz alındı. Banka onayı birkaç saniye içinde gelir; paketiniz ya da krediniz otomatik tanımlanır ve aşağıda “Ödendi” olarak görünür.",{className:"vzs-alert ok",role:"status"}));
  if (section==="odeme-kontrol") view.append(el("p","Ödemeniz bankayla doğrulanıyor. Banka teyidi gelir gelmez paketiniz ya da krediniz otomatik tanımlanır; bu sayfayı kapatsanız bile işlem tamamlanır. Ödeme alınmamışsa paket açılmaz ve kartınızdan para çekilmez.",{className:"vzs-alert",role:"status"}));
  if (section==="odeme-hata") view.append(el("p","Ödeme tamamlanmadı. Kartınızdan para çekilmedi; tekrar deneyebilir veya havale seçebilirsiniz.",{className:"vzs-alert bad",role:"alert"}));
  if (!methods.length) view.append(el("p","Çevrim içi ödeme henüz açılmadı. Paket için destek talebi oluşturabilirsiniz.",{className:"vzs-alert"}));

  // ── Sekmeler
  const tabs=div("vzs-tabs");tabs.setAttribute("role","tablist");tabs.setAttribute("aria-label","Mağaza bölümleri");
  const panel=div("vzs-panel");panel.setAttribute("role","tabpanel");panel.tabIndex=-1;
  view.append(tabs,panel,link("Klinik paneline dön","#overview","button vzs-back"));
  const legacy={"ek-paket":"telefon","ek-paketler":"telefon",vetzimo:"vetzimo-sms","odeme-tamam":"siparisler","odeme-kontrol":"siparisler","odeme-hata":"abonelik"};
  let tab=TABS.some(([k])=>k===section)?section:legacy[section]||"abonelik";
  const drawTabs=()=>{
    tabs.replaceChildren(...TABS.map(([k,t,sub])=>{
      const b=document.createElement("button");
      b.type="button";b.setAttribute("role","tab");b.className="vzs-tab t-"+k+(k===tab?" on":"");
      b.setAttribute("aria-selected",String(k===tab));
      b.innerHTML=`<i>${icon(k)}</i><span><b>${esc(t)}</b><small>${esc(sub)}</small></span>${k==="siparisler"&&pendingOrders?`<em aria-label="${pendingOrders} bekleyen">${pendingOrders}</em>`:""}`;
      b.addEventListener("click",()=>show(k,true));
      return b;
    }));
  };
  const animate=()=>{panel.classList.remove("in");void panel.offsetWidth;panel.classList.add("in");};
  function show(k,focus=false,keepHash=false){
    tab=k;drawTabs();
    if (!keepHash) try{history.replaceState(null,"","#kredi-magazasi/"+k);}catch{}
    animate();
    panel.replaceChildren(...({abonelik:subscriptionTab,telefon:phoneTab,"vetzimo-sms":vetzimoTab,kapasite:capacityTab,siparisler:ordersTab}[k])());
    if (focus) {panel.focus({preventScroll:true});tabs.scrollIntoView?.({block:"nearest",behavior:reduced()?"auto":"smooth"});}
    countUp(panel);
  }

  // ── Ortak parçalar
  const steps=list=>div("vzs-steps",list.map(([t,d],i)=>`<div class="vzs-step" style="--i:${i}"><span>${i+1}</span><b>${esc(t)}</b><small>${esc(d)}</small></div>`).join(""));
  const sectionHead=(eyebrow,title,text)=>div("vzs-sec-head",`<span class="vzs-eyebrow">${esc(eyebrow)}</span><h2>${esc(title)}</h2><p>${esc(text)}</p>`);
  const groupTitle=(i,t,s)=>div("vzs-group-title",`<i>${icon(i)}</i><div><h3>${esc(t)}</h3><small>${esc(s)}</small></div>`);
  const locked=(title,text)=>{const b=div("vzs-locked",`<i>${icon("lock")}</i><div><b>${esc(title)}</b><p>${esc(text)}</p></div>`);b.append(click("Abonelik paketlerine git",()=>show("abonelik",true),true));return b;};
  function countUp(root){
    for (const n of root.querySelectorAll("[data-count]")) {
      const target=Number(n.dataset.count)||0;
      if (reduced()||target<1){n.textContent=quantity(target);continue;}
      const t0=performance.now();
      const step=t=>{const k=Math.min(1,(t-t0)/900);n.textContent=quantity(Math.round(target*(1-Math.pow(1-k,3))));if(k<1&&n.isConnected)requestAnimationFrame(step);};
      requestAnimationFrame(step);
    }
  }
  // Kredi paketi kartları: mesaj başı fiyat, tasarruf oranı, "En çok tercih edilen" / "En avantajlı" rozetleri.
  function creditCards(rows,kind,feats,buyable=true,why=""){
    const grid=div("vzs-grid");
    const sorted=[...rows].sort((a,b)=>a.quantity-b.quantity||a.amount-b.amount);
    const perMessage=Object.hasOwn(MESSAGE_KINDS,kind);
    const unit=r=>r.amount/Math.max(1,r.quantity);
    const worst=Math.max(...sorted.map(unit)),best=Math.min(...sorted.map(unit));
    const popular=perMessage&&sorted.length>=3?sorted[Math.floor((sorted.length-1)/2)].id:null;
    sorted.forEach((row,i)=>{
      const save=perMessage&&worst>0?Math.round((1-unit(row)/worst)*100):0;
      const isBest=perMessage&&sorted.length>1&&unit(row)===best&&row.id!==popular;
      const c=document.createElement("article");
      c.className="vzs-card k-"+kind+(row.id===popular?" is-popular":"")+(isBest?" is-best":"");
      c.style.setProperty("--i",String(i));
      const badge=row.id===popular?"En çok tercih edilen":isBest?"En avantajlı":"";
      c.innerHTML=`${badge?`<span class="vzs-badge">${esc(badge)}</span>`:""}
        <div class="vzs-card-icon">${icon(kind==="whatsapp"?"whatsapp":kind==="vsms"?"vetzimo-sms":kind==="sms"?"telefon":"kapasite")}</div>
        <h3>${esc(row.name)}</h3>
        ${perMessage||row.quantity>1?`<div class="vzs-qty"><strong>${quantity(row.quantity)}</strong><span>${esc(MESSAGE_KINDS[kind]||kinds[kind]||"")}</span></div>`:""}
        <div class="vzs-price"><strong>${money(row.price)}</strong><small>${row.vat==="excluded"?"+ KDV":"KDV dahil"}</small></div>
        ${perMessage?`<div class="vzs-unit">Mesaj başı <b>${unitMoney(unit(row))}</b>${save>0?` <em>%${save} tasarruf</em>`:""}</div>`:""}
        ${row.description?`<p>${esc(row.description)}</p>`:""}
        <ul>${feats.map(f=>`<li>${icon("check","vzs-tick")}${esc(f)}</li>`).join("")}</ul>`;
      const buy=click(buyable?"Satın Alın":"Yakında satışta",()=>{if(!buyable)return;if(!methods.length)return tellNoPay();addonCheckout(row);},true,"vzs-buy");
      buy.disabled=!buyable;
      c.append(buy);
      if (!buyable&&why) c.append(el("small",why,{className:"vzs-methods"}));
      else if (methods.length) c.append(el("small",methods.map(([,t])=>t).join(" · "),{className:"vzs-methods"}));
      grid.append(c);
    });
    return grid;
  }

  // ── 1. Abonelik paketleri
  let period="yearly";
  function subscriptionTab(){
    const toggle=div("vzs-period");toggle.setAttribute("role","group");toggle.setAttribute("aria-label","Ödeme dönemi");
    const grid=div("vzs-grid plans");
    // Yuvarlak özellik göstergesi: satış sitesindeki karşılaştırma tablosuyla aynı sayı (modüller + özellikler).
    const scoreRing=sc=>{const on=Number(sc?.on),all=Number(sc?.total);if(!(all>0)||!Number.isFinite(on))return "";const p=Math.round(Math.min(on,all)/all*100);return `<div class="vzs-pk-ring" style="--p:${p}"><b>${on}/${all}</b><small>özellik</small></div>`;};
    const draw=()=>{
      toggle.replaceChildren(...["monthly","yearly"].map(k=>{const b=click(periodLabel[k],()=>{period=k;draw();});b.setAttribute("aria-pressed",String(period===k));if(k==="yearly")b.insertAdjacentHTML("beforeend",'<em>avantajlı</em>');return b;}));
      // Ücretsiz paket zaten sistemde: mağazada gösterilmez. Fiyat gösterimi satış sitesiyle aynıdır (+ KDV / KDV dahil).
      const plans=data.plans.filter(p=>p.id!=="ucretsiz"&&!((p.rank??-1)===0&&p.monthly==null&&p.yearly==null));
      const priced=plans.filter(p=>p[period]!=null);
      const featured=priced.length>=3?priced[Math.floor((priced.length-1)/2)].id:null;
      grid.replaceChildren(...plans.map((row,i)=>{
        const mine=current?.plan_name===row.name&&!trial;
        const c=document.createElement("article");
        c.className="vzs-card plan"+(mine?" is-current":"")+(row.id===featured&&!mine?" is-popular":"");
        c.style.setProperty("--i",String(i));
        const base=row[period],amount=row.amounts?.[period];
        const monthlyEq=period==="yearly"&&base!=null?Math.round(base/12):null;
        const yearSave=row.monthly!=null&&row.yearly!=null&&row.monthly*12>row.yearly?Math.round((1-row.yearly/(row.monthly*12))*100):0;
        const feats=[];
        for (const key of ["users","branches","patients","storage","sms","whatsapp","support"]) if (Object.hasOwn(row.terms||{},key)) feats.push((saasTerms.find(([id])=>id===key)?.[1]||key)+" · "+termValue(row.terms[key]));
        for (const f of (row.features||[]).slice(0,6)) feats.push(f);
        c.innerHTML=`${mine?'<span class="vzs-badge cur">Mevcut paketiniz</span>':row.id===featured?'<span class="vzs-badge">En çok tercih edilen</span>':""}
          <div class="vzs-pk-top"><div class="vzs-card-icon">${icon("abonelik")}</div>${scoreRing(row.score)}</div><h3>${esc(row.name)}</h3>
          ${row.description?`<p>${esc(row.description)}</p>`:""}
          <div class="vzs-price big"><strong>${base!=null?money(base):"Teklif alın"}</strong><small>${base!=null?periodLabel[period]+" · "+(row.vat==="excluded"?"+ KDV":"KDV dahil"):"Fiyat için görüşün"}</small></div>
          <div class="vzs-unit">${monthlyEq!=null?`Aylık yalnızca <b>${money(monthlyEq)}</b>`:"&nbsp;"}${period==="yearly"&&yearSave>0?` <em>%${yearSave} tasarruf</em>`:""}</div>
          <ul>${feats.map(f=>`<li>${icon("check","vzs-tick")}${esc(f)}</li>`).join("")}</ul>`;
        if (amount!=null) {
          c.append(click(mine?"Süreyi uzatın":"Satın Alın",()=>{if(row.purchasable&&methods.length)checkout(row);else tellNoPay();},true,"vzs-buy"));
          if (methods.length) c.append(el("small",methods.map(([,t])=>t).join(" · "),{className:"vzs-methods"}));
        } else c.append(link("Teklif isteyin","#bayi-destek/new","button vzs-buy"));
        return c;
      }));
      if (!plans.length) grid.append(el("p","Şu anda satışta paket bulunmuyor.",{className:"suite-muted"}));
      // Son eklenen özellikler: satış sitesindeki "Son eklenen özellikler" tablosuyla aynı satırlar ve aynı kural (Commerce::highlights).
      const labels=plans.length?Object.keys(plans[0].highlights||{}):[];
      compare.hidden=!labels.length;
      if (labels.length) compare.innerHTML=`<table><caption><span class="vzs-new">Yeni</span> Son eklenen özellikler</caption><thead><tr><th scope="col">Özellik</th>${plans.map(p=>`<th scope="col"${current?.plan_name===p.name&&!trial?' class="vz"':""}>${esc(p.name)}</th>`).join("")}</tr></thead><tbody>${labels.map(l=>`<tr><th scope="row">${esc(l)}</th>${plans.map(p=>{const on=!!p.highlights?.[l];return `<td${current?.plan_name===p.name&&!trial?' class="vz"':""}>${icon(on?"check":"cross",on?"vzs-tick":"vzs-x")}<span class="sr">${on?"Evet":"Hayır"}</span></td>`;}).join("")}</tr>`).join("")}</tbody></table>`;
    };
    const compare=div("vzs-compare vzs-new-compare");compare.setAttribute("tabindex","0");compare.setAttribute("role","region");compare.setAttribute("aria-label","Son eklenen özellikler");
    draw();
    return [sectionHead("ABONELİK PAKETLERİ","Kliniğinize uygun paketi seçin","Hasta, aşı, randevu, stok, muhasebe, onam, web sitesi ve tüm modüller tek abonelikte. Yıllık ödemede daha avantajlı."),toggle,grid,compare];
  }
  function checkout(row){
    const amount=row.amounts?.[period],base=row[period];
    openCheckout(row.name+" · "+periodLabel[period],[
      ["Paket",row.name],["Dönem",periodLabel[period]],...(row.vat==="excluded"&&base!=null?[["Tutar",money(base)],["KDV (%20)",money(amount-base)]]:[])],
      amount,row.vat==="excluded"?"KDV dahil toplam":"KDV dahil",
      trial?"Ödeme onaylanınca deneme süreniz bugün sona erer ve yeni paketiniz bugünden başlar; tüm kayıtlarınız korunur.":"Mevcut ücretli döneminiz varsa yeni dönem onun bitiminden sonra başlar.",
      (m,requestId)=>opsFetch("/api/saas/store/order",{requestId,planId:row.id,period,method:m},data.scopeId),
      "abonelik","Siparişiniz oluşturuldu. Havale talimatı aşağıda, Siparişlerim sekmesinde.");
  }

  // ── 2. Kendi telefonunuzun paketleri (SMS + WhatsApp ek kredisi)
  function phoneTab(){
    const out=[sectionHead("KENDİ TELEFONUNUZUN PAKETLERİ","SMS ve WhatsApp kliniğinizin kendi numarasından","Mesajlar Telefon Bağlantısı ile kliniğinizin telefonundan gider. Abonelik paketinizdeki aylık hak bittiğinde gönderim durmaz; buradaki ek kredi kullanılır.")];
    const t=currentPlan?.terms||{};
    out.push(div("vzs-quota",[["telefon","Aylık SMS hakkı (paket)",Object.hasOwn(t,"sms")?esc(termValue(t.sms)):"—"],["telefon","SMS ek kredisi",`<span data-count="${balances.sms||0}">0</span>`],
      ["whatsapp","Aylık WhatsApp hakkı (paket)",Object.hasOwn(t,"whatsapp")?esc(termValue(t.whatsapp)):"—"],["whatsapp","WhatsApp ek kredisi",`<span data-count="${balances.whatsapp||0}">0</span>`]]
      .map(([i,l,v])=>`<div>${icon(i)}<small>${esc(l)}</small><strong>${v}</strong></div>`).join("")));
    out.push(steps([["Aylık hak kullanılır","Önce abonelik paketinizdeki aylık SMS / WhatsApp hakkı düşer."],["Bitince ek kredi devreye girer","Gönderim durmaz; ek krediden mesaj başına 1 düşer."],["Gönderilemezse iade","Telefondan çıkamayan mesajın kredisi geri yüklenir."]]));
    if (!addons.length) { out.push(locked("Ek paketler ücretli aboneliğe açıktır","Telefon SMS ve WhatsApp paketleri, aktif ücretli aboneliği olan kliniklerde satın alınabilir.")); return out; }
    const sms=addons.filter(r=>r.kind==="sms"),wa=addons.filter(r=>r.kind==="whatsapp");
    if (sms.length) out.push(groupTitle("telefon","SMS paketleri","Kliniğinizin SIM kartından giden SMS'ler için"),creditCards(sms,"sms",["Kliniğinizin kendi numarasından gider","Süresizdir, ay sonunda silinmez","Hatırlatma, toplu mesaj ve bağlantılarda"]));
    if (wa.length) out.push(groupTitle("whatsapp","WhatsApp paketleri","Kliniğinizin WhatsApp numarasından giden mesajlar için"),creditCards(wa,"whatsapp",["Kliniğinizin kendi WhatsApp numarasından","Süresizdir, ay sonunda silinmez","Onam, onay ve hatırlatma bağlantılarında"]));
    if (!sms.length&&!wa.length) out.push(el("p","Şu anda satışta telefon paketi bulunmuyor.",{className:"suite-muted"}));
    const acts=div("vzs-actions");acts.append(link("Telefon bağlantısı","#telefon-baglantisi","button"),link("Gönderim geçmişi","#bayi-mesajlari","button"));
    out.push(acts);
    return out;
  }

  // ── 3. VetZimo SMS paketleri (telefonsuz, kurumsal başlık)
  function vetzimoTab(){
    const out=[div("vzs-vz-hero",`<div><span class="vzs-eyebrow">VETZİMO SMS</span><h2>Telefon gerekmez. Kurumsal başlıkla, anında.</h2>
      <p>SMS'leriniz kliniğinizin telefonuna bağlı kalmadan VetZimo altyapısından, onaylı kurumsal başlıkla gider. Hatırlatmalar, onam ve onay bağlantıları ve toplu mesajlar aynı şablonlarla çalışır.</p></div>
      <div class="vzs-vz-stat"><small>Kalan VetZimo SMS krediniz</small><strong data-count="${balances.vsms||0}">0</strong>
      <span class="vzs-state${vz.active?" on":""}">${vz.active?"Etkin · SMS'leriniz VetZimo'dan gidiyor":vz.available?"Kapalı · Telefon Bağlantısı › Ayarlar'dan açın":"Hizmet hazırlanıyor"}</span></div>`)];
    const rows=[["Telefonun açık ve bağlı olması gerekir",true,false],["Kurumsal gönderici başlığı (numara yerine isim)",false,true],["Operatör iletim raporu (iletildi / iletilemedi)",false,true],["Toplu gönderimde telefon hız sınırı yok",false,true],["Aynı şablonlar ve bağlantılar",true,true],["Gönderilemeyen mesajın kredisi iade",true,true]];
    out.push(div("vzs-compare",`<table><caption>Kendi telefonunuz mu, VetZimo SMS mi?</caption><thead><tr><th scope="col"></th><th scope="col">Kendi telefonunuz</th><th scope="col" class="vz">VetZimo SMS</th></tr></thead><tbody>${rows.map(([t,a,b])=>`<tr><th scope="row">${esc(t)}</th><td>${icon(a?"check":"cross",a?"vzs-tick":"vzs-x")}<span class="sr">${a?"Evet":"Hayır"}</span></td><td class="vz">${icon(b?"check":"cross",b?"vzs-tick":"vzs-x")}<span class="sr">${b?"Evet":"Hayır"}</span></td></tr>`).join("")}</tbody></table>`));
    out.push(steps([["Paketi alın","Kart ya da havaleyle; onayda kredi anında tanımlanır."],["Ayarı açın","Telefon Bağlantısı › Ayarlar › “SMS'leri VetZimo'dan gönder”."],["Gönderin, izleyin","Gönderim geçmişi › VetZimo SMS sekmesinde kredi ve iletim durumu."]]));
    const acts=div("vzs-actions");acts.append(link("Gönderim ayarları","#telefon-baglantisi","button"),link("VetZimo SMS geçmişi","#bayi-mesajlari/vetzimo","button"));
    out.push(acts);
    if (!addons.length) { out.push(locked("VetZimo SMS paketleri ücretli aboneliğe açıktır","Aktif ücretli aboneliği olan klinikler VetZimo SMS paketi alabilir.")); return out; }
    const rowsV=addons.filter(r=>r.kind==="vsms");
    if (!rowsV.length) { out.push(el("p","Şu anda satışta VetZimo SMS paketi bulunmuyor.",{className:"suite-muted"})); return out; }
    out.push(groupTitle("vetzimo-sms","VetZimo SMS paketleri","1 kredi = 1 SMS (160 karakter; Türkçe karakterle 155, emoji ile 70 karakter)"));
    out.push(creditCards(rowsV,"vsms",["Telefon gerekmez, 7/24 gider","Onaylı kurumsal gönderici başlığı","İletim raporu ve otomatik iade","Süresizdir, ay sonunda silinmez"],vz.available,"VetZimo SMS altyapısı hazırlanıyor; kısa süre içinde satışa açılacak."));
    return out;
  }

  // ── 4. Ek kapasite
  function capacityTab(){
    const out=[sectionHead("EK KAPASİTE","Paketinizi değiştirmeden büyüyün","Ek kullanıcı, şube, kayıt ve depolama paket sınırınıza eklenir; sınırsız olan haklarda gerekmez.")];
    if (!addons.length) { out.push(locked("Ek kapasite ücretli aboneliğe açıktır","Aktif ücretli aboneliği olan klinikler ek kapasite alabilir.")); return out; }
    const have=CAPACITY.filter(k=>k!=="other"&&balances[k]>0);
    if (have.length) out.push(div("vzs-quota",have.map(k=>`<div>${icon("kapasite")}<small>${esc(kinds[k]||k)} (satın alınan)</small><strong>+<span data-count="${balances[k]}">0</span></strong></div>`).join("")));
    let any=false;
    for (const k of CAPACITY) {
      const rows=addons.filter(r=>r.kind===k);
      if (!rows.length) continue;
      any=true;
      out.push(groupTitle("kapasite",kinds[k]||k,k==="other"?"Kurulum, eğitim ve diğer hizmetler":"Paket sınırınıza eklenir"),creditCards(rows,k,k==="other"?["Uzman ekip tarafından","Uzaktan, randevulu"]:["Paket sınırınıza hemen eklenir","Süresizdir"]));
    }
    if (!any) out.push(el("p","Şu anda satışta ek kapasite paketi bulunmuyor.",{className:"suite-muted"}));
    return out;
  }
  function addonCheckout(row){
    const perMessage=Object.hasOwn(MESSAGE_KINDS,row.kind);
    openCheckout(row.name,[["Paket",row.name],["Adet",quantity(row.quantity)],...(perMessage?[["Mesaj başı",unitMoney(row.amount/Math.max(1,row.quantity))]]:[]),...(row.vat==="excluded"?[["Tutar",money(row.price)],["KDV (%20)",money(row.amount-row.price)]]:[])],
      row.amount,"KDV dahil toplam",
      row.kind==="vsms"?"Ödeme onaylanınca VetZimo SMS krediniz tanımlanır. Telefon Bağlantısı › Ayarlar'da “SMS'leri VetZimo'dan gönder” açık olduğunda kullanılır; süresizdir.":
        perMessage?"Kredi, aylık hakkınız bittiğinde kullanılır ve süresizdir.":"Satın aldığınız artış paket sınırınıza eklenir.",
      (m,requestId)=>opsFetch("/api/saas/store/addon",{requestId,packageId:row.id,method:m},data.scopeId),
      row.kind==="vsms"?"vetzimo-sms":perMessage?"telefon":"kapasite",
      "Ek paket siparişiniz oluşturuldu. Havale talimatı Siparişlerim sekmesinde; ödeme onaylanınca kredi tanımlanır.");
  }

  // Ödeme adımı: sipariş özeti + yöntem; kartta TEB'in 3D Secure ödeme sayfasına geçilir (eski kurulumda PayTR çerçevesi). Aynı adımda tekrar gönderim aynı siparişi döndürür (requestId).
  function openCheckout(title,lines,amount,amountNote,note,submit,back,doneText){
    const requestId=crypto.randomUUID();
    const box=div("vzs-checkout");
    const top=div("vzs-checkout-top");
    top.append(el("h2",title),click("← Paketlere dön",()=>show(back,true)));
    const summary=div("vzs-summary",`<h3>Sipariş özeti</h3><dl>${lines.map(([k,v])=>`<div><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join("")}</dl>
      <div class="vzs-total"><span>Ödenecek toplam</span><strong>${money(amount)}</strong><small>${esc(amountNote)}</small></div>`);
    const pay=div("vzs-pay");
    const form=makeForm([selectField("method","Ödeme yöntemi",methods)],"Güvenli ödemeye geç",async values=>{
      const r=await submit(values.method,requestId);
      if (r.method==="card"&&r.go&&/^\/api\/saas\/teb\/go\/[a-f0-9]{32}$/.test(r.go)) {
        pay.replaceChildren(el("p","TEB güvenli ödeme sayfasına yönlendiriliyorsunuz. Kart bilgileriniz VetZimo'ya gelmez; ödeme bankanın sayfasında 3D Secure ile yapılır.",{className:"suite-muted",role:"status"}));
        location.assign(r.go);
        return;
      }
      if (r.method==="card"&&r.status==="paid") { await mountCreditShop(ui,{section:"siparisler"});status.textContent="Bu siparişin ödemesi bankadan alınmış; paketiniz ya da krediniz tanımlandı. Tekrar ödeme alınmadı.";return; }
      if (r.method==="card"&&r.iframe) {
        const frame=el("iframe","",{src:r.iframe,className:"store-pay-frame",title:"PayTR güvenli ödeme",allow:"payment"});
        frame.setAttribute("scrolling","yes");
        pay.replaceChildren(el("p","Kart bilgileriniz VetZimo'ya gelmez; ödeme PayTR'nin güvenli sayfasında 3D Secure ile yapılır.",{className:"suite-muted"}),frame);
        return;
      }
      await mountCreditShop(ui,{section:"siparisler"});status.textContent=doneText;
    });
    pay.append(form,div("vzs-secure",`${icon("shield")}<span>SSL · 3D Secure · Kart bilgileriniz VetZimo'da saklanmaz</span>`),el("p",note,{className:"suite-muted"}));
    const grid=div("vzs-checkout-grid");grid.append(summary,pay);
    box.append(top,grid);
    animate();
    panel.replaceChildren(box);
    tabs.scrollIntoView?.({block:"start",behavior:reduced()?"auto":"smooth"});
    panel.focus({preventScroll:true});
  }

  // ── 5. Siparişlerim
  function ordersTab(){
    const out=[sectionHead("SİPARİŞLERİM","Ödeme ve havale durumu","Havaleyle ödediğiniz siparişte banka işlem referansını bildirin; yönetici onayından sonra paketiniz ya da krediniz tanımlanır.")];
    if (!data.orders.length) { out.push(el("p","Siparişleriniz bu alanda görünecek.",{className:"suite-muted"})); return out; }
    out.push(paginate(data.orders,visible=>{
      const list=div("vzs-orders");
      for (const row of visible) {
        const item=document.createElement("article");item.className="vzs-order s-"+row.status;item.dataset.orderId=row.id;item.tabIndex=-1;
        item.innerHTML=`<div class="vzs-order-top"><strong>${esc(row.plan_name)}${row.period==="addon"?"":" · "+esc(periodLabel[row.period]||"")}</strong><span class="vzs-pill">${esc(labels[row.status]||row.status)}</span></div>
          <div class="vzs-order-meta"><b>${money(row.amount)}</b><span>${row.method==="bank"?"EFT / Havale":"Kredi kartı"}</span><span>${new Date(row.created_at*1000).toLocaleDateString("tr-TR")}</span><span>Sipariş ${esc(String(row.id).slice(0,10).toUpperCase())}</span></div>
          ${row.status==="paid"&&row.starts_on?`<p>${esc(termDate(row.starts_on))} — ${esc(termDate(row.ends_on))}</p>`:""}`;
        if (row.method==="bank"&&row.status==="pending") {
          const box=div("store-instructions");
          box.append(el("p",row.instruction));
          box.append(makeForm([field("reference","Banka işlem referansı / dekont no",{maxLength:100})],"Ödeme bildirimi gönder",async values=>{
            await opsFetch("/api/saas/store/reference",{id:row.id,reference:values.reference},data.scopeId);
            await mountCreditShop(ui,{section:"siparisler"});status.textContent=row.period==="addon"?"Ödeme bildiriminiz alındı. Yönetici kontrolünden sonra ek paket krediniz tanımlanır.":"Ödeme bildiriminiz alındı. Yönetici kontrolünden sonra aboneliğiniz açılır.";
          }));
          item.append(box);
        }
        // Vazgeçilen sipariş: ödeme bekleyen / tamamlanmayan / reddedilen sipariş kaldırılabilir (havale bildirilmiş ya da ödenmiş olan kaldırılamaz).
        if (["pending","failed","rejected"].includes(row.status)) {
          const bar=div("vzs-order-cancel");
          const ask=click("🗑 Siparişi iptal et",()=>{ask.hidden=true;sure.hidden=false;sure.querySelector("button")?.focus();},false,"vzs-cancel");
          const sure=div("vzs-cancel-sure");sure.hidden=true;sure.setAttribute("role","group");sure.setAttribute("aria-label","Sipariş iptali onayı");
          const msg=el("span",row.status==="pending"&&row.method==="card"?"Sipariş kaldırılsın mı? Kart ödemesini bankada tamamladıysanız paketiniz yine de açılır.":"Sipariş listenizden kaldırılsın mı?");
          const yes=click("Evet, iptal et",async()=>{
            yes.disabled=true;
            try { await opsFetch("/api/saas/store/cancel",{id:row.id},data.scopeId); await mountCreditShop(ui,{section:"siparisler"});status.textContent="Sipariş iptal edildi ve listenizden kaldırıldı."; }
            catch(error){ yes.disabled=false;msg.textContent=error?.message||"Sipariş iptal edilemedi."; }
          },false,"vzs-cancel-yes");
          const no=click("Vazgeç",()=>{sure.hidden=true;ask.hidden=false;ask.focus();});
          sure.append(msg,yes,no);bar.append(ask,sure);item.append(bar);
        }
        list.append(item);
      }
      return list;
    },10));
    return out;
  }

  show(tab,false,true);countUp(hero);
  // Satış sitesindeki "Satın Alın" düğmesinden gelindiyse (#kredi-magazasi/paket-<kod>-<dönem>) seçilen paketin ödeme adımı doğrudan açılır.
  const wanted=/^paket-([a-z0-9][a-z0-9-]*?)-(monthly|yearly)$/.exec(section||"");
  if (wanted) {
    const row=data.plans.find(p=>p.id===wanted[1]);
    if (row) {
      const other=wanted[2]==="monthly"?"yearly":"monthly";
      period=row.amounts?.[wanted[2]]==null&&row.amounts?.[other]!=null?other:wanted[2];
      if (row.purchasable&&row.amounts?.[period]!=null&&methods.length) checkout(row);
      else { status.textContent=row.name+" paketinin fiyatı henüz tanımlanmadı. Paket için destek talebi oluşturabilirsiniz."; }
    }
  }
  // Ödeme dönüşünde sonucu sayfayı yeniden çizmeden, en fazla 1 dakika arka planda yoklar; onaylanınca bir kez günceller.
  if ((section==="odeme-tamam"||section==="odeme-kontrol")&&data.orders.some(o=>o.method==="card"&&o.status==="pending")) {
    const pend=new Set(data.orders.filter(o=>o.method==="card"&&o.status==="pending").map(o=>o.id));let tries=0;
    const check=async()=>{if(!view.isConnected||!/odeme-(tamam|kontrol)/.test(location.hash)||++tries>24)return;
      try{const d=await opsFetch("/api/saas/store");if((d.orders||[]).some(o=>pend.has(o.id)&&o.status!=="pending")){mountCreditShop(ui,{section});return;}}catch{}
      setTimeout(check,5000);};
    setTimeout(check,5000);
  }
}
