// Telefon Bağlantısı: SMS kliniğin kendi SIM kartından (Android telefon ajanı), WhatsApp kliniğin kendi numarasından
// (yarı otomatik "aç ve gönder" ya da bilgisayardaki ajanda WhatsApp Web ile otomatik). Ücretli sağlayıcı gerekmez.
const h=(tag,attrs={},...kids)=>{const n=document.createElement(tag);for(const[k,v]of Object.entries(attrs||{})){if(v==null||v===false)continue;if(k==="class")n.className=v;else if(k==="text")n.textContent=v;else if(k.startsWith("on"))n.addEventListener(k.slice(2),v);else if(v===true)n.setAttribute(k,"");else n.setAttribute(k,v)}for(const c of kids.flat())c!=null&&c!==false&&n.append(c);return n};
const fill=(el,...kids)=>el.replaceChildren(...kids.flat().filter(k=>k!=null&&k!==false));
const GAP={killed:"Android Termux'u kapattı",reboot:"Telefon yeniden başladı",frozen:"Android uygulamayı uyuttu",network:"İnternet yoktu",hang:"Uygulama takıldı, yeniden başlatıldı"};
const hm=ts=>{const d=new Date(ts*1000);return String(d.getHours()).padStart(2,"0")+":"+String(d.getMinutes()).padStart(2,"0")};
const dur=(s,tr)=>s<3600?Math.max(1,Math.round(s/60))+" "+tr("dk"):Math.floor(s/3600)+" "+tr("sa")+(Math.round(s%3600/60)?" "+Math.round(s%3600/60)+" "+tr("dk"):"");
const gapText=(g,tr)=>new Date(g.from*1000).toLocaleDateString("tr-TR",{day:"2-digit",month:"2-digit"})+" "+hm(g.from)+"–"+hm(g.to)+" ("+dur(g.to-g.from,tr)+") · "+tr(GAP[g.kind]||g.kind);
const ago=(ts,tr)=>{if(!ts)return tr("hiç");const s=Math.max(0,Date.now()/1000-ts|0);return s<60?tr("az önce"):s<3600?Math.round(s/60)+" "+tr("dk önce"):s<86400?Math.round(s/3600)+" "+tr("sa önce"):new Date(ts*1000).toLocaleDateString("tr-TR")};
const when=ts=>new Date(ts*1000).toLocaleString("tr-TR",{day:"numeric",month:"short",hour:"2-digit",minute:"2-digit"});

export function mountPhoneGateway(root,api){
 const tr=api.tr||(s=>s),toast=api.toast||(()=>{});
 const css="/phone-gateway.css?v=7";if(!document.querySelector(`link[href="${css}"]`))document.head.append(h("link",{rel:"stylesheet",href:css}));
 const get=async()=>{const r=await api.fetch("/api/phone");const d=await r.json();if(!r.ok)throw Error(d.error||tr("İşlem tamamlanamadı."));return d};
 const post=async body=>{const r=await api.fetch("/api/phone",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(body)});const d=await r.json();if(!r.ok)throw Error(d.error||tr("İşlem tamamlanamadı."));return d};
 let data=null,tab="kurulum",code=null,filter="all",timer=0;
 let paid=null,notice=null;import("./agent-access.js?v=1").then(m=>{notice=m.paidNotice;return m.agentAccess()}).then(a=>{paid=a.paid;if(data)draw()}).catch(()=>{});
 root.classList.add("pgw-root");
 // Tanıtım metni veri yüklenince (draw) güncellenir; ilk çizimde veri henüz yoktur.
 const intro=h("p",{class:"pgw-muted",text:tr("Hatırlatma, toplu mesaj ve sohbet yanıtları kliniğin kendi telefon numarasından gider. Ücretli SMS veya WhatsApp sağlayıcısı gerekmez.")});
 const introText=()=>{if(data)intro.textContent=data.vetzimo&&data.vetzimo.available?tr("SMS'ler (onam, onay, şifre, davet, hatırlatma, toplu mesaj) VetZimo SMS ile kurumsal başlıkla gider. İsterseniz Ayarlar'dan SMS'leri kliniğin kendi telefonundan (Termux) gönderebilirsiniz; WhatsApp kliniğin kendi numarasından gider."):tr("Hatırlatma, toplu mesaj ve sohbet yanıtları kliniğin kendi telefon numarasından gider. Ücretli SMS veya WhatsApp sağlayıcısı gerekmez.")};
 const strip=h("div",{class:"pgw-strip"}),tabs=h("div",{class:"pgw-tabs",role:"tablist"}),body=h("div",{class:"pgw-body"});
 fill(root,h("header",{class:"pgw-head"},h("div",{},h("h2",{text:tr("Telefon Bağlantısı")}),intro)),strip,tabs,body);
 const netMsg=e=>e instanceof TypeError||/failed to fetch|networkerror|load failed/i.test(e?.message||"")?tr("Sunucuya ulaşılamadı. İnternet bağlantınızı kontrol edip tekrar deneyin."):e.message;
 const act=async(payload,ok)=>{try{data=await post(payload);ok&&toast(ok);draw()}catch(e){toast(netMsg(e))}};

 function drawStrip(){
  const s=data.settings,online=data.devices.filter(d=>d.online).length,wa=data.whatsappAgent;
  const pill=(cls,text)=>h("span",{class:"pgw-pill "+cls,text});
  fill(strip,
   data.vetzimo&&data.vetzimo.active?pill(data.vetzimo.credits>0?"ok":"bad",tr("SMS: VetZimo'dan")+" · "+tr("kredi")+" "+((data.vetzimo.credits||0)+(data.vetzimo.reserved||0))):
   s.sms?pill(online?"ok":data.devices.length?"warn":"bad",online?tr("SMS: telefon bağlı")+" ("+online+")":data.devices.length?tr("SMS: telefon çevrimdışı"):tr("SMS: telefon bağlanmadı")):pill("",tr("SMS: kapalı")),
   s.whatsapp==="off"?pill("",tr("WhatsApp: kapalı")):s.whatsapp==="assist"?pill("ok",tr("WhatsApp: yarı otomatik")):
    pill(wa.state==="ready"?"ok":"warn",tr("WhatsApp: otomatik")+" · "+tr({ready:"bilgisayar bağlı",qr:"QR bekleniyor",closed:"pencere kapalı",offline:"bilgisayar çevrimdışı",error:"hata","":"ajan bağlanmadı",off:"WhatsApp bağlanmadı"}[wa.state]??wa.state)),
   data.quietNow?pill("warn",tr("Gönderim saati dışında: hatırlatmalar sırada bekliyor")):null,
   ...["sms","whatsapp"].map(c=>{const k=data.counts[c];return k?pill("",(c==="sms"?"SMS":"WhatsApp")+" · "+tr("bugün")+" "+k.sentToday+" · "+tr("bekleyen")+" "+k.queued+(k.failedToday?" · "+tr("hatalı")+" "+k.failedToday:"")):null}),
   autoPill(pill),scanPill(pill));
 }
 // Otomatik hatırlatma taraması (randevu, aşı, doğum günü): son tarama ve sonucu. Telefon hattı ve VetZimo SMS yolunda aynı tarama çalışır.
 function scanPill(pill){
  const r=data.reminderScan;
  if(!r||!r.at)return null;
  const min=Math.max(0,Math.round((Date.now()/1000-r.at)/60)),ago=min<1?tr("az önce"):min+" "+tr("dk önce");
  if(r.error)return pill("bad",tr("Hatırlatma taraması tamamlanamadı")+" · "+ago);
  const parts=[tr("Hatırlatma taraması")+" · "+ago,tr("yaklaşan")+" "+r.due,tr("yeni kuyruğa")+" "+r.queued];
  // Daha önce işlenmiş hatırlatmaların gerçek durumu: gönderildi, kuyrukta bekliyor, kapandı (iptal, geçersiz numara, tekrar).
  if("sent" in r){
   if(r.sent)parts.push(tr("gönderilmiş")+" "+r.sent);
   if(r.waiting)parts.push(tr("kuyrukta bekliyor")+" "+r.waiting);
   if(r.closed)parts.push(tr("kapanmış")+" "+r.closed);
  }else parts.push(tr("zaten sırada")+" "+r.already);
  if(r.credit)parts.push(tr("kredi bekliyor")+" "+r.credit);
  if(r.rejected)parts.push(tr("gönderilemez")+" "+r.rejected);
  // Teknik hata (sunucu/veritabanı): hatırlatma kapanmaz, sonraki taramada yeniden denenir; neden destek için görünür.
  if(r.failed)parts.push(tr("teknik hata, yeniden denenecek")+" "+r.failed+(r.why?" ("+r.why+")":""));
  return pill(r.credit||r.failed||min>20?"warn":"ok",parts.join(" · "));
 }
 // Otomatik gönderimin (hatırlatma, toplu mesaj, KVKK kampanyası) en son ne zaman çalıştığı: zamanlanmış görev ya da açık uygulama.
 function autoPill(pill){
  const a=data.autoRun||{},last=Math.max(a.pump||0,a.cron||0);
  if(!last)return null;
  const min=Math.max(0,Math.round((Date.now()/1000-last)/60));
  return pill(min<=15?"ok":"warn",tr("Otomatik gönderim")+" · "+(min<1?tr("az önce çalıştı"):min+" "+tr("dk önce çalıştı")));
 }
 function drawTabs(){
  const items=[["kurulum","Kurulum"],["ayarlar","Ayarlar"],["kuyruk","Gönderim kuyruğu"]];
  fill(tabs,...items.map(([k,l])=>h("button",{type:"button",role:"tab","aria-selected":String(tab===k),class:tab===k?"on":"",onclick:()=>{tab=k;draw()}},tr(l),k==="kuyruk"&&waiting()?h("b",{text:String(waiting())}):null)));
 }
 const waiting=()=>data.outbox.filter(o=>o.channel==="whatsapp"&&o.status==="queued"&&data.settings.whatsapp==="assist").length;

 function setup(){
  if(paid===false&&notice)return[notice(tr)];
  const cmd=code?`curl -fsSL "${data.server}/telefon-ajani.sh?kod=${code.code}" | bash -s ${code.code}`:"";
  const copyBtn=h("button",{type:"button",class:"pgw-btn",text:tr("Kopyala"),onclick:async e=>{try{await navigator.clipboard.writeText(cmd);e.target.textContent=tr("Kopyalandı")}catch{}}});
  const devices=data.devices.map(d=>h("article",{class:"pgw-device "+(d.online?"on":"off")},
   h("div",{},h("strong",{text:d.name||tr("Android telefon")}),h("span",{class:"pgw-muted",text:(d.online?tr("Çevrimiçi"):tr("Son görülme")+": "+ago(d.lastSeen,tr))+(d.battery!=null?" · 🔋 %"+d.battery:"")+(d.version?" · v"+d.version:"")})),
   d.error?h("p",{class:"pgw-err",text:d.error}):null,
   !d.online&&d.lastSeen?h("p",{class:"pgw-offline",text:tr("Telefon bu süredir sunucuya ulaşmıyor; pil ve sürüm son bağlantıdaki değerlerdir. SMS gönderilmemesi bunun sonucudur, nedeni değildir.")}):null,
   d.gaps&&d.gaps.length?h("details",{class:"pgw-gaps"},h("summary",{text:tr("Son kopma")+": "+gapText(d.gaps[0],tr)}),h("ul",{},...d.gaps.map(g=>h("li",{text:gapText(g,tr)})))):null,
   data.canManage?h("button",{type:"button",class:"pgw-btn danger",text:tr("Bağlantıyı kaldır"),onclick:()=>{if(confirm(tr("Bu telefonun bağlantısı kaldırılsın mı?")))act({action:"revoke",id:d.id},tr("Telefon bağlantısı kaldırıldı."))}}):null));
  return [
   h("section",{class:"pgw-card"},h("h3",{},"📱 "+tr("SMS için Android telefon")),
    h("p",{class:"pgw-muted",text:tr("Kliniğin hattının takılı olduğu Android telefona küçük bir ajan kurulur. SMS'ler bu hattan gider, gelen SMS'ler Sohbet'e düşer. Telefon şarjda ve internete bağlı kalmalıdır.")}),
    devices.length?h("div",{class:"pgw-devices"},devices):h("p",{class:"pgw-muted",text:tr("Henüz telefon bağlanmadı.")}),
    data.canManage?h("ol",{class:"pgw-steps"},
     h("li",{},tr("Telefona F-Droid'den şu üç uygulamayı kurun: Termux, Termux:API, Termux:Boot (Google Play sürümleri eskidir).")),
     h("li",{},tr("Termux'u açın, aşağıdaki komutu yapıştırıp Enter'a basın. Android SMS izni sorarsa izin verin.")),
     code?h("div",{class:"pgw-cmd"},h("code",{text:cmd}),copyBtn):h("button",{type:"button",class:"pgw-btn dark",text:tr("Eşleştirme kodu oluştur"),onclick:async()=>{try{code=await post({action:"pair"});draw()}catch(e){toast(netMsg(e))}}}),
     code?h("p",{class:"pgw-muted",text:tr("Kod 30 dakika geçerlidir")+": "+code.code}):null,
     h("li",{},tr("Ayarlar › Pil bölümünden Termux ve Termux:API için pil optimizasyonunu kapatın; Termux:Boot uygulamasını bir kez açın (telefon yeniden başlayınca ajan kendiliğinden açılır)."))):h("p",{class:"pgw-muted",text:tr("Telefon eklemek için klinik yöneticisi yetkisi gerekir.")})),
    devices.length?h("details",{class:"pgw-keep",open:data.devices.some(d=>!d.online||(d.gaps||[]).length)},h("summary",{text:"🔋 "+tr("Telefon bağlantısı kopuyorsa (bir kez yapılır)")}),
     h("ol",{class:"pgw-steps"},
      h("li",{},tr("Ayarlar › Uygulamalar › Termux › Pil: 'Kısıtlama yok' (ya da 'Arka planda çalışmaya izin ver') seçin. Aynısını Termux:API ve Termux:Boot için yapın.")),
      h("li",{},tr("TECNO/Infinix/itel: Phone Master › Otomatik başlatma yönetimi'nde Termux, Termux:API, Termux:Boot açık olsun; Ayarlar › Pil › Uygulama başlatma (ya da Güç tasarrufu) listesinde 'Elle yönet' seçip üç anahtarı açın.")),
      h("li",{},tr("Xiaomi/Redmi: Güvenlik › Otomatik başlatma açık, Pil tasarrufu 'Kısıtlama yok'. Samsung: Pil › Arka plan kullanım sınırları › 'Asla uyku moduna geçmeyen uygulamalar'a Termux'u ekleyin. Huawei/Honor: Uygulama başlatma › Termux › 'Elle yönet', üç anahtar açık.")),
      h("li",{},tr("Son uygulamalar ekranında Termux'u aşağı çekip kilitleyin (asma kilit simgesi) ve 'Temizle' ile kapatmayın. Termux bildirimindeki 'Exit' düğmesine basmayın.")),
      h("li",{},tr("Wi-Fi ayarlarında 'Uykuda Wi-Fi'yi açık tut: Her zaman' seçin; mobil veri açık kalsın. Güç tasarrufu / Ultra güç tasarrufu modunu kapatın.")),
      h("li",{},tr("Bundan sonra kopma olursa burada nedeni ve saati görünür: 'Android uygulamayı uyuttu' veya 'kapattı' ise yukarıdaki pil ayarları uygulanmamıştır; 'internet' ise telefonun bağlantısını kontrol edin.")))):null,
   h("section",{class:"pgw-card"},h("h3",{},"💬 "+tr("WhatsApp kliniğin kendi numarasından")),
    h("p",{},h("b",{text:tr("Yarı otomatik")+": "}),tr("Mesaj hazır metniyle WhatsApp'ta açılır, personel tek dokunuşla gönderir. Android ajanı bildirim gösterir; bilgisayardan da Gönderim kuyruğu sekmesindeki düğmeyle açılır. Hiçbir hesap riski yoktur.")),
    h("p",{},h("b",{text:tr("Otomatik")+": "}),tr("Klinik bilgisayarındaki VetZimo ajanı (Bakanlık Köprüsü ile aynı program) kliniğin WhatsApp numarasına QR kodla bağlı cihaz olarak bağlanır ve mesajları kendisi gönderir, gelen mesajları Sohbet'e aktarır.")),
    h("p",{class:"pgw-muted"},tr("Ajan kurulu değilse Bakanlık Köprüsü sayfasından indirip eşleştirin; ardından ajan panelinde (http://127.0.0.1:5199) \"WhatsApp'ı bağla\" düğmesiyle QR kodunu okutun."),
     " ",h("a",{href:"#bakanlik-koprusu",text:tr("Bakanlık Köprüsü sayfası")})),
    h("p",{class:"pgw-muted",text:tr("Bilgisayar ajanı durumu")+": "+(data.whatsappAgent.lastSeen?tr({ready:"WhatsApp bağlı",qr:"QR kodu bekleniyor",closed:"WhatsApp penceresi kapalı",offline:"çevrimdışı",error:"hata",off:"WhatsApp bağlanmadı"}[data.whatsappAgent.state]??data.whatsappAgent.state)+" · "+ago(data.whatsappAgent.lastSeen,tr):tr("henüz bağlanmadı"))}))];
 }

 // SMS parça tahmini (sunucudaki SmsProvider::plan ile aynı kurallar): sadeleştirme açıksa önce Türkçe karakterler düzleştirilir.
 const TR_MAP={"ç":"c","Ç":"C","ğ":"g","Ğ":"G","ı":"i","İ":"I","ö":"o","Ö":"O","ş":"s","Ş":"S","ü":"u","Ü":"U","â":"a","î":"i","û":"u"};
 const GSM="@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà",GSM_EXT="^{}\\[~]|",TR_SHIFT="ŞşĞğıİç€";
 function smsParts(text,ascii){
  if(ascii)text=text.replace(/[çÇğĞıİöÖşŞüÜâîû]/g,c=>TR_MAP[c]);
  let len=0,mode="DEFAULT";
  for(const c of text){if(GSM.includes(c))len++;else if(GSM_EXT.includes(c))len+=2;else if(TR_SHIFT.includes(c)){len+=2;if(mode!=="UNICODE")mode="TURKISH"}else mode="UNICODE"}
  if(mode==="UNICODE"){const u=text.length;return{len:u,parts:u<=70?1:Math.ceil(u/67),mode}}
  const[one,multi]=mode==="TURKISH"?[155,150]:[160,153];
  return{len,parts:len<=one?1:Math.ceil(len/multi),mode};
 }
 const section=(icon,title,sub,...kids)=>h("section",{class:"pgw-sec"},h("header",{class:"pgw-sec-head"},h("span",{class:"pgw-sec-ico","aria-hidden":"true",text:icon}),h("div",{},h("h3",{text:tr(title)}),sub?h("p",{class:"pgw-muted",text:tr(sub)}):null)),...kids);
 function settings(){
  const s=data.settings,dis=!data.canManage,v=data.vetzimo||{};
  const vzOk=!!(v.available||(s.smsViaSet&&s.smsVia==="vetzimo"));
  const num=(val,min,max)=>h("input",{type:"number",min:String(min),max:String(max),value:String(val),disabled:dis,inputmode:"numeric"});
  const f={sms:h("input",{type:"checkbox",checked:s.sms,disabled:dis}),simSlot:h("select",{disabled:dis},...[["","Varsayılan SIM"],["0","SIM 1"],["1","SIM 2"]].map(([v,l])=>h("option",{value:v,selected:s.simSlot===v,text:tr(l)}))),
   smsInterval:num(s.smsInterval,60,3600),smsPerDay:num(s.smsPerDay,1,50000),waInterval:num(s.waInterval,30,3600),waPerDay:num(s.waPerDay,1,400),
   sendStart:h("input",{type:"time",value:s.sendStart,disabled:dis}),sendHours:num(s.sendHours,1,16),both:h("input",{type:"checkbox",checked:s.both,disabled:dis}),ascii:h("input",{type:"checkbox",checked:s.smsAscii!==false,disabled:dis}),risk:h("input",{type:"checkbox",checked:s.waRiskAccepted,disabled:dis}),apps:h("input",{type:"checkbox",checked:!!s.apps,disabled:dis})};
  let via=vzOk&&s.smsVia==="vetzimo"?"vetzimo":"phone",mode=s.whatsapp;
  const field=(label,input,hint,cls)=>h("label",{class:"pgw-field"+(cls?" "+cls:"")},h("span",{text:tr(label)}),input,hint?h("small",{class:"pgw-muted",text:tr(hint)}):null);
  const plan=h("div",{class:"pgw-plan","aria-live":"polite"});
  const perDayHint=h("small",{class:"pgw-muted"});
  const calc=()=>{
   const hours=Math.max(1,+f.sendHours.value||1),start=f.sendStart.value||"10:00",[hh,mm]=start.split(":").map(Number),endMin=(hh*60+mm+hours*60)%1440;
   const end=String(Math.floor(endMin/60)).padStart(2,"0")+":"+String(endMin%60).padStart(2,"0");
   const cap=(iv,day,sms)=>Math.min(day,Math.floor(hours*3600/Math.max(1,iv)),sms?hours*58:Infinity);
   const perDay=+f.smsPerDay.value||0,smsCap=via==="vetzimo"?perDay:cap(+f.smsInterval.value,Math.min(perDay,1000),!0),waCap=cap(+f.waInterval.value,+f.waPerDay.value,!1);
   perDayHint.textContent=via==="vetzimo"?tr("VetZimo SMS: 1–50.000. Bu sınır yalnız toplu mesajlar içindir; KVKK onay kampanyası kendi günlük gönderim sayısıyla gider. Randevu ve aşı hatırlatmaları bu sınıra takılmaz, onay formu ve şifre SMS'leri her saatte hemen gider. Her SMS parçası kredinizden düşer."):tr("Telefon hattı: en çok 1.000; Android sınırı ve bekleme süresi ayrıca uygulanır.");
   const warn=[];
   if(via==="phone"&&+f.smsInterval.value<60)warn.push(tr("SMS arası 60 saniyeden kısa olamaz: Android 30 dakikada 30'dan fazla SMS'te gönderimi durdurup onay ister."));
   if(via==="phone"&&perDay>1000)warn.push(tr("Telefon hattında günde en fazla 1.000 SMS gönderilir."));
   if(hh<8||hh*60+mm+hours*60>21*60)warn.push(tr("Önerilen gönderim aralığı 08:00–21:00'dır; gece mesajları şikâyet ve engellenme riskini artırır."));
   if(mode==="auto"&&+f.waInterval.value<90)warn.push(tr("WhatsApp için 90 saniyenin altı önerilmez; yeni numaralarda ilk hafta günde 20-50 mesajla başlayın."));
   fill(plan,h("b",{text:tr("Her gün")+" "+start+"–"+end+" "+tr("arası gönderilir.")}),
    h("span",{text:"SMS: "+(via==="vetzimo"?tr("VetZimo hattından, beklemeden; günde en çok")+" "+smsCap.toLocaleString("tr-TR"):tr("telefondan, ortalama")+" "+f.smsInterval.value+" "+tr("sn arayla (±%20 rastgele), günde en çok")+" "+smsCap)}),
    mode!=="off"?h("span",{text:"WhatsApp: "+(mode==="auto"?tr("ortalama")+" "+f.waInterval.value+" "+tr("sn arayla (±%20 rastgele), günde en çok")+" "+waCap:tr("yarı otomatik, personel gönderir"))}):null,
    h("span",{class:"pgw-muted",text:tr("Deneme, onam/onay bağlantısı, şifre ve sohbet yanıtları bu saatleri ve günlük sınırı beklemeden gider.")}),
    ...warn.map(w=>h("span",{class:"pgw-warnline",text:"⚠ "+w})));
  };
  // SMS yolu: iki seçenekli kart (VetZimo / kliniğin telefonu); seçime göre ilgili ayarlar görünür.
  const vzPanel=h("div",{class:"pgw-sub"},
   h("div",{class:"pgw-credit"},h("span",{class:"pgw-credit-num",text:((v.credits||0)+(v.reserved||0)).toLocaleString("tr-TR")}),h("span",{},h("b",{text:tr("VetZimo SMS krediniz")}),v.reserved?h("small",{class:"pgw-muted",text:v.reserved+" "+tr("kredi sıradaki SMS'ler için ayrıldı")}):null),
    v.shop?h("a",{class:"pgw-btn",href:"#kredi-magazasi/vetzimo-sms",text:tr("VetZimo SMS paketi al")}):null),
   (v.credits||v.reserved)?null:h("p",{class:"pgw-warnline",text:"⚠ "+(data.devices.length&&s.sms?tr("Kredi yok: kredi yüklenene kadar SMS'ler telefon hattından gider."):tr("Kredi yok: SMS'ler gönderilmez."))}),
   !v.available?h("p",{class:"pgw-warnline",text:"⚠ "+tr("VetZimo SMS hizmeti şu an kapalı; SMS'ler telefon hattından gider.")}):null,
   h("p",{class:"pgw-muted",text:tr("Hatırlatma, toplu mesaj, onam ve onay bağlantıları, şifre, davet ve deneme mesajları kurumsal VetZimo başlığıyla gider. Her SMS parçası kredinizden düşer; gönderilemeyen mesajın kredisi iade edilir. Gelen SMS'ler telefon bağlıysa Sohbet'e düşmeye devam eder.")}),
   h("label",{class:"pgw-check"},f.sms,h("span",{text:tr("Kredi biterse SMS'leri kliniğin telefonundan göndermeye devam et")})));
  const phonePanel=h("div",{class:"pgw-sub"},
   h("div",{class:"pgw-grid pgw-grid-2"},field("SIM kartı",f.simSlot),field("İki SMS arası bekleme (sn, en az 60)",f.smsInterval,"Önerilen 75 sn: Android'in 30 dakikada 30 SMS sınırının altında kalır.")),
   h("p",{class:"pgw-muted",text:tr("SMS'ler kliniğin telefonundaki SIM karttan (Termux) gider; operatör tarifenize göre ücretlendirilir, VetZimo kredisi düşmez.")}));
  const choice=(val,icon,title,desc,disabled)=>h("label",{class:"pgw-choice"},h("input",{type:"radio",name:"pgw-via",value:val,checked:via===val,disabled:dis||disabled,onchange:()=>{via=val;sync()}}),
   h("span",{class:"pgw-choice-ico","aria-hidden":"true",text:icon}),h("span",{},h("b",{text:tr(title)}),h("small",{text:tr(desc)})));
  const sync=()=>{vzPanel.hidden=via!=="vetzimo";phonePanel.hidden=via!=="phone";calc()};
  Object.values(f).forEach(i=>i.addEventListener("input",calc));
  const riskBox=h("div",{class:"pgw-risk",hidden:mode!=="auto"},h("p",{},h("b",{text:"⚠ "+tr("Otomatik WhatsApp hakkında")}),h("br"),
    tr("WhatsApp, resmi olmayan otomatik gönderimi kullanım koşullarında yasaklar ve çok mesaj gönderen numaraları geçici ya da kalıcı olarak kısıtlayabilir. Riski azaltmak için mesajlar yalnızca izni olan müşterilere, günlük sınırla ve ayarladığınız aralıkla rastgele beklemelerle gönderilir. Kampanya ve toplu tanıtım için kullanmayın.")),
   h("label",{class:"pgw-check"},f.risk,h("span",{text:tr("Okudum; numaramın kısıtlanma riskini kabul ediyorum.")})));
  const waGrid=h("div",{class:"pgw-grid pgw-grid-2",hidden:mode!=="auto"},field("İki mesaj arası bekleme (sn, en az 30)",f.waInterval,"Önerilen 120 sn (saatte yaklaşık 30 mesaj)."),field("Günde en fazla WhatsApp",f.waPerDay,"Yeni numarada ilk hafta 20-50 ile başlayın."));
  const modes=h("div",{class:"pgw-modes"},...[["off","Kapalı","Hatırlatmalar WhatsApp'tan gönderilmez."],["assist","Yarı otomatik","Personel tek dokunuşla gönderir. Önerilen."],["auto","Otomatik","Bilgisayardaki ajan gönderir. Risk onayı gerekir."]]
   .map(([val,l,d])=>h("label",{class:"pgw-mode"},h("input",{type:"radio",name:"pgwa",value:val,checked:mode===val,disabled:dis,onchange:()=>{mode=val;riskBox.hidden=val!=="auto";waGrid.hidden=val!=="auto";calc()}}),h("span",{},h("b",{text:tr(l)}),h("small",{text:tr(d)})))));
  sync();
  return [h("form",{class:"pgw-card pgw-settings",onsubmit:e=>{e.preventDefault();
    const perDay=+f.smsPerDay.value;
    if(!(perDay>=1&&perDay<=50000)){toast(tr("Günde en fazla SMS 1 ile 50.000 arasında olmalı."));f.smsPerDay.focus();return}
    act({action:"settings",sms:via==="phone"?true:f.sms.checked,simSlot:f.simSlot.value,smsInterval:+f.smsInterval.value,smsPerDay:perDay,
    whatsapp:mode,waRiskAccepted:f.risk.checked,waInterval:+f.waInterval.value,waPerDay:+f.waPerDay.value,sendStart:f.sendStart.value,sendHours:+f.sendHours.value,both:f.both.checked,smsAscii:f.ascii.checked,apps:f.apps.checked,smsVia:via},tr("Ayarlar kaydedildi."))}},
   h("p",{class:"pgw-link"},h("span",{text:tr("Hangi mesajların (aşı, randevu, kontrol, doğum günü, borç) otomatik gideceğini ve kaç saat önce gideceğini seçmek için:")})," ",h("a",{class:"pgw-btn",href:"#hatirlaticilar",text:tr("Otomatik SMS ve WhatsApp")})),
   section("⏰","Gönderim saatleri ve günlük sınır","Hatırlatma ve toplu mesajlar yalnız bu saatlerde gider; sınır VetZimo SMS'leri ve telefon hattı için ortaktır.",
    h("div",{class:"pgw-grid pgw-grid-3"},field("Her gün başlangıç saati",f.sendStart),field("Kaç saat boyunca gönderilsin",f.sendHours,"Bitmeyen mesajlar ertesi gün aynı saatte devam eder."),h("label",{class:"pgw-field"},h("span",{text:tr("Günde en fazla SMS")}),f.smsPerDay,perDayHint))),
   section("✉️","SMS gönderim yolu","SMS'lerin hangi hattan gideceğini seçin.",
    h("div",{class:"pgw-choices"},choice("vetzimo","🏢","VetZimo SMS","Kurumsal başlık, telefon gerekmez, krediyle çalışır.",!vzOk),choice("phone","📱","Kliniğin telefonu","SIM karttan gider, VetZimo kredisi düşmez.")),
    vzPanel,phonePanel,
    h("label",{class:"pgw-check pgw-check-box"},f.ascii,h("span",{},h("b",{text:tr("Türkçe karakterleri sadeleştir")}),h("small",{class:"pgw-muted",text:" (ş→s, ğ→g, ı→i) · "+tr("Önerilen: kapalı. Kapalıyken mesaj Türkçe karakterlerle gider ve VetZimo SMS'te 155 karakterlik tek SMS'e sığar (ş, ğ, ı, İ, ç 2 karakter sayılır). Açarsanız 160 karaktere sığar ama yazım bozulur.")})))),
   section("💬","WhatsApp","Hatırlatmaların WhatsApp'tan nasıl gideceğini seçin.",modes,riskBox,waGrid,
    h("label",{class:"pgw-check"},f.both,h("span",{text:tr("Hatırlatmaları SMS ve WhatsApp'tan aynı anda gönder (müşterinin iki kanalda da izni varsa)")}))),
   section("📥","Instagram, Facebook, Telegram ve WhatsApp mesajları","Telefona gelen uygulama mesajları Sohbet'e aktarılır.",
    h("label",{class:"pgw-check"},f.apps,h("span",{text:tr("Uygulama mesajlarını Sohbet'e aktar (API ve ücret gerekmez)")})),
    h("details",{class:"pgw-more"},h("summary",{text:tr("Nasıl çalışır?")}),
     h("ol",{class:"pgw-steps"},...["Bu telefonda klinik hesaplarınızla Instagram, Facebook Messenger, Telegram ve WhatsApp (Business) uygulamaları açık olsun.","Telefonda Ayarlar › Bildirimler › Bildirim erişimi bölümünden Termux:API'ye izin verin.","Gelen mesajlar bildirimden okunur ve Sohbet'e düşer. Yanıtınız telefonda \"Kopyala ve aç\" bildirimi olarak çıkar: dokunun, sohbete yapıştırıp gönderin. WhatsApp'ta numara biliniyorsa yanıt yukarıdaki WhatsApp ayarıyla gider."].map(x=>h("li",{text:tr(x)}))),
     h("p",{class:"pgw-muted",text:tr("Yalnızca bildirimi gelen yazılı mesajlar aktarılır; fotoğraf, sesli mesaj ve uygulama açıkken okunan mesajlar aktarılmaz.")}))),
   plan,
   h("p",{class:"pgw-muted",text:tr("Not: Bilgilendirme amaçlı hatırlatmalar için izin gerekmez; kampanya ve tanıtım iletileri için müşterinin onayı (İYS) gerekir. Sistem yalnızca SMS/WhatsApp izni \"Var\" olan müşterilere gönderir.")}),
   data.canManage?h("div",{class:"pgw-actions pgw-save"},h("button",{class:"pgw-btn dark",text:tr("Ayarları kaydet")})):h("p",{class:"pgw-muted",text:tr("Ayarları yalnızca klinik yöneticisi değiştirebilir.")})),
   testForm()];
 }
 function testForm(){
  const ch=h("select",{},h("option",{value:"sms",text:"SMS"}),h("option",{value:"whatsapp",text:"WhatsApp"})),phone=h("input",{type:"tel",inputmode:"tel",autocomplete:"tel",placeholder:"05XX XXX XX XX",maxlength:"14",value:data.ownPhone||"",required:!0}),text=h("input",{value:tr("VetZimo deneme mesajı"),maxlength:"300",required:!0});
  // Sitedeki müşteri numaralarıyla aynı biçim: 05XX XXX XX XX (+90, 90, 0090 veya başında 0 olmadan yazılsa da)
  phone.addEventListener("input",()=>{let d=phone.value.replace(/\D/g,"").replace(/^0+/,"");if(/^90/.test(d)&&(d[2]==="5"||d.length>10))d=d.slice(2);d=d.slice(0,10);
   phone.value=d?("0"+d).replace(/^(\d{4})(\d{0,3})(\d{0,2})(\d{0,2}).*$/,(m,a,b,c,e)=>[a,b,c,e].filter(Boolean).join(" ")):""});
  const paired=data.devices.length>0,s=data.settings;
  const vz=data.vetzimo&&data.vetzimo.active;
  const hint=vz?(data.vetzimo.credits?"":tr("VetZimo SMS krediniz yok: SMS paketi alın.")):!paired?tr("Henüz telefon bağlanmadı: önce Kurulum sekmesinden telefonu eşleştirin."):!s.sms?tr("SMS gönderimi kapalı: yukarıda “Kliniğin telefonu” seçeneğini seçip Ayarları kaydet'e basın."):"";
  const cost=h("p",{class:"pgw-cost"});
  const upd=()=>{const isSms=ch.value==="sms",p=smsParts(text.value,s.smsAscii!==false);
   fill(cost,isSms?h("span",{text:p.len+" "+tr("karakter")+" · "+p.parts+" "+tr("SMS parçası")}):h("span",{text:tr("WhatsApp mesajı SMS kredisinden düşmez.")}),
    isSms&&vz?h("b",{text:" · "+tr("VetZimo kredinizden")+" "+p.parts+" "+tr("kredi düşer")}):isSms?h("span",{class:"pgw-muted",text:" · "+tr("telefon hattından gider, VetZimo kredisi düşmez")}):null)};
  ch.addEventListener("change",upd);text.addEventListener("input",upd);upd();
  return h("form",{class:"pgw-card pgw-test",onsubmit:e=>{e.preventDefault();
    const d=phone.value.replace(/\D/g,"").replace(/^(0090|090|90|0)(?=5\d{9}$)/,"");
    if(!/^5\d{9}$/.test(d)){toast(tr("Telefon numarası 05XX XXX XX XX biçiminde, 0 ile birlikte 11 hane olmalı."));phone.focus();return}
    act({action:"test",channel:ch.value,phone:phone.value,text:text.value},tr("Deneme mesajı kuyruğa eklendi."))}},
   h("header",{class:"pgw-sec-head"},h("span",{class:"pgw-sec-ico","aria-hidden":"true",text:"🧪"}),h("div",{},h("h3",{text:tr("Deneme mesajı")}),h("p",{class:"pgw-muted",text:tr("Ayarların çalıştığını görmek için kendinize bir mesaj gönderin. Deneme SMS'i de VetZimo kredinizden düşer.")}))),
   hint?h("p",{class:"pgw-warnline",text:"⚠ "+hint}):null,
   h("div",{class:"pgw-test-row"},h("label",{class:"pgw-field"},h("span",{text:tr("Kanal")}),ch),h("label",{class:"pgw-field"},h("span",{text:tr("Telefon")}),phone),h("label",{class:"pgw-field"},h("span",{text:tr("Metin")}),text),
    h("button",{class:"pgw-btn dark",text:tr("Gönder")})),cost);
 }
 function queue(){
  const label={queued:"Bekliyor",claimed:"Gönderiliyor",sent:"Gönderildi",failed:"Gönderilemedi",unknown:"Belirsiz",cancelled:"İptal",expired:"Süresi geçti"};
  const source={reminder:"Hatırlatma",bulk:"Toplu mesaj",inbox:"Sohbet",test:"Deneme",manual:"Elle"};
  const rows=data.outbox.filter(o=>filter==="all"||(filter==="wait"?["queued","claimed"].includes(o.status):filter==="problem"?["failed","unknown","expired"].includes(o.status):o.channel===filter));
  const assist=data.settings.whatsapp==="assist"?data.outbox.filter(o=>o.channel==="whatsapp"&&o.status==="queued"):[];
  return [
   assist.length?h("section",{class:"pgw-card pgw-assist"},h("h3",{text:"💬 "+tr("Gönderilmeyi bekleyen WhatsApp mesajları")}),
    h("p",{class:"pgw-muted",text:tr("Düğmeye basınca WhatsApp hazır metinle açılır; Gönder'e dokunmanız yeterli.")}),
    ...assist.slice(0,30).map(o=>h("div",{class:"pgw-row"},h("div",{},h("b",{text:o.phone}),h("p",{text:o.body})),
     h("a",{class:"pgw-btn dark",href:o.link,target:"_blank",rel:"noopener",text:tr("Aç ve gönder"),onclick:()=>setTimeout(()=>act({action:"opened",id:o.id}),400)})))):null,
   h("div",{class:"pgw-filter"},...[["all","Tümü"],["wait","Bekleyen"],["problem","Sorunlu"],["sms","SMS"],["whatsapp","WhatsApp"]].map(([k,l])=>h("button",{type:"button",class:filter===k?"on":"",onclick:()=>{filter=k;draw()},text:tr(l)}))),
   rows.length?h("div",{class:"pgw-table-wrap"},h("table",{class:"pgw-table"},h("thead",{},h("tr",{},...["Zaman","Kanal","Alıcı","Mesaj","Kaynak","Durum",""].map(t=>h("th",{text:tr(t)})))),
    h("tbody",{},...rows.map(o=>h("tr",{},h("td",{text:when(o.at)}),h("td",{text:o.channel==="sms"?(o.via==="netgsm"?"SMS · VetZimo"+(o.units>1?" ("+o.units+")":""):"SMS"):o.channel==="whatsapp"?"WhatsApp":tr("Uygulama yanıtı")}),h("td",{text:o.channel==="app"?({whatsapp:"WhatsApp",instagram:"Instagram",facebook:"Facebook",telegram:"Telegram",messenger:"Messenger"}[o.phone]||o.phone):o.phone}),h("td",{class:"pgw-msg",text:o.body,title:o.body}),
     h("td",{text:tr(source[o.source]||o.source)}),h("td",{},h("span",{class:"pgw-st "+o.status,text:tr(label[o.status]||o.status)+(o.dlr==="DELIVERED"?" · "+tr("iletildi"):o.dlr==="NOT_DELIVERED"?" · "+tr("iletilmedi"):"")}),o.error?h("small",{class:"pgw-err",text:o.error}):null),
     h("td",{class:"pgw-row-actions"},o.status==="queued"?h("button",{type:"button",class:"pgw-link",text:tr("İptal"),onclick:()=>act({action:"cancel",id:o.id})}):null,
      o.status==="expired"?h("button",{type:"button",class:"pgw-link",text:tr("Yeniden dene"),onclick:()=>act({action:"retry",id:o.id})}):null,
      o.status==="failed"?h("button",{type:"button",class:"pgw-link",text:tr("Yeniden dene"),onclick:()=>{if(confirm(tr("Telefon bu mesajı gönderilemedi olarak bildirdi; yine de alıcıya ulaşmış olabilir. Alıcıya gelmediğini kontrol ettiyseniz devam edin. Yeniden gönderilsin mi?")))act({action:"retry",id:o.id,checked:!0})}}):null,
      o.status==="unknown"?h("button",{type:"button",class:"pgw-link",text:tr("Yeniden dene"),onclick:()=>{if(confirm(tr("Bu mesajın alıcıya ulaşıp ulaşmadığı bilinmiyor. Yeniden gönderilirse iki kez gidebilir. Devam edilsin mi?")))act({action:"retry",id:o.id,checked:!0})}}):null,
      o.link?h("a",{class:"pgw-link",href:o.link,target:"_blank",rel:"noopener",text:tr("Aç ve gönder"),onclick:()=>setTimeout(()=>act({action:"opened",id:o.id}),400)}):null)))))):h("p",{class:"pgw-muted pgw-empty",text:tr("Kayıt yok.")})];
 }
 function draw(){if(!data)return;introText();drawStrip();drawTabs();fill(body,...(tab==="kurulum"?setup():tab==="ayarlar"?settings():queue()))}
 // Anlık bağlantı kopmasında (fetch TypeError) ekrandaki bilgi korunur; küçük bir not gösterilip sonraki turda yeniden denenir.
 let offline=null;
 let sig="";
 // Arka plan yoklaması ekranı yalnız veri gerçekten değiştiyse yeniden çizer (sayfa kendiliğinden yenilenmiş gibi görünmez).
 async function load(){try{const d=await get(),s=JSON.stringify(d);offline?.remove();offline=null;if(data&&s===sig)return;data=d;sig=s;draw()}catch(e){
  const net=e instanceof TypeError||/fetch|network|load failed/i.test(e.message||"");
  const msg=net?tr("Sunucuya şu an ulaşılamadı; internet bağlantısı kontrol ediliyor ve 15 saniye içinde yeniden denenecek."):e.message;
  if(data&&net){if(!offline){offline=h("p",{class:"pgw-warnline",role:"status"});body.before(offline)}offline.textContent="⚠ "+msg;return}
  fill(body,h("p",{class:"pgw-err",text:msg}))}}
 const loop=()=>{if(!root.isConnected)return;if(!document.hidden&&tab!=="ayarlar"&&!root.querySelector("form :focus"))load();timer=setTimeout(loop,15000)};
 load();timer=setTimeout(loop,15000);
 return()=>clearTimeout(timer);
}
