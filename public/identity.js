import {uiText,uiLanguage,uiLabel,mountLanguageSelect} from "./ui-locale.js?v=20261123-r64";
import {mountHomeCare} from "./homecare.js?v=20261211-r75";
import {healthEvents,mountHealthTimeline} from "./health-timeline.js";
import {petPortrait} from "./pet-portrait.js";
import {loadAppearance} from "./theme.js?v=2";
import {mountAccessLayout} from "./access-layout.js?v=20261127-r66";
import {paginate} from "./paged.js?v=2";
import {mountCenterSuite,opsFetch} from "./center-ops.js";
import {vaccineLabels} from "./vaccine-progress.js";
import {openSignDialog,openConsentViewer,consentStatus} from "./consent-sign.js?v=5";
const view=document.querySelector("#view");
const status=document.querySelector("#status");
const captchaBox=document.querySelector("#captcha");
const route=location.pathname;
const center=route==="/yonetim";
const params=new URLSearchParams(location.search);
const fragment=location.hash.slice(1).split("/");
if (fragment[1]) history.replaceState(null,"",location.pathname+location.search);
let config={}, challenge="", captchaLoading, previewReauth=false;
const roles={dealer:"Bayi yöneticisi",branch:"Şube yöneticisi",staff:"Personel",customer:"Hasta sahibi"};
const outcomes={active:"Hesap etkin.",sent:"SMS sağlayıcısı gönderimi kabul etti.",delivery_unknown:"SMS sonucu henüz doğrulanamadı.",provider_pending:"Üyelik beklemede. SMS sağlayıcısı kullanılabilir olduğunda tekrar deneyin.",credit_pending:"Üyelik beklemede. Bayi bakiyesi ve gönderim limitlerini kontrol edin.",quota_pending:"Üyelik beklemede. Gönderim kotası doldu.",wait:"Bir aktivasyon zaten beklemede. Beş dakika sonra yeniden deneyebilirsiniz."};
function el(tag,text="",properties={}) {
  const node=document.createElement(tag);
  node.textContent=text;
  Object.assign(node,properties);
  return node;
}

function heading(title,body="") {
  view.replaceChildren(el("h1",title,{id:"page-title"}));
  if (body) view.append(el("p",body,{className:"muted"}));
}

function link(text,href,className="") {
  return el("a",text,{href,className});
}

function field(name,title,properties={}) {
  const label=el("label",title);
  const input=el("input","",{name,required:true,...properties});
  label.append(input);
  return label;
}

function password(name,title,auto="current-password",required=true) {
  const label=el("label",title);
  const wrap=el("span","",{className:"inline"});
  const input=el("input","",{name,type:"password",autocomplete:auto,required,maxLength:128});
  if (auto==="new-password") input.minLength=6;
  const toggle=el("button",uiLabel("Göster"),{type:"button",className:"secondary"});
  toggle.addEventListener("click",()=>{
    input.type=input.type==="password"?"text":"password";
    toggle.textContent=uiLabel(input.type==="password"?"Göster":"Gizle");
  });
  wrap.append(input,toggle);
  label.append(wrap);
  return label;
}

function selectField(name,title,options,required=true) {
  const label=el("label",title);
  const select=el("select","",{name,required});
  select.append(...options.map(([value,text])=>el("option",text,{value})));
  label.append(select);
  return label;
}

function formButton(text) {
  return el("button",text,{type:"submit"});
}

function makeForm(fields,text,action) {
  const form=el("form");
  const button=formButton(text);
  form.append(...fields,button);
  form.addEventListener("submit",async event=>{
    event.preventDefault();
    status.textContent="";
    delete status.dataset.tone;
    button.disabled=true;
    try { await action(Object.fromEntries(new FormData(form)),form); }
    catch(error) {status.dataset.tone="error";status.textContent=error.message;}
    finally { button.disabled=false; }
  });
  return form;
}

function showCaptcha() {
  if (!config.captchaSiteKey || captchaLoading) return;
  captchaLoading=new Promise((resolve,reject)=>{
    const script=el("script","",{src:"https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit",async:true});
    script.onload=resolve;script.onerror=reject;
    document.head.append(script);
  }).then(()=>{
    window.turnstile.render(captchaBox,{sitekey:config.captchaSiteKey,action:"vetnet-auth",
      callback:token=>{challenge=token;},
      "expired-callback":()=>{challenge="";}});
  }).catch(()=>{status.textContent="Güvenlik doğrulaması yüklenemedi.";captchaLoading=null;});
}

async function api(path,body,scope="") {
  const headers=scope?{"X-VeTNeT-Scope":scope}:{};
  if (body) headers["Content-Type"]="application/json";
  const response=await fetch("/api/identity/"+path,body?{method:"POST",headers,body:JSON.stringify({...body,captcha:challenge})}:{headers});
  const result=await response.json();
  if (body && challenge) {challenge="";window.turnstile?.reset();}
  if (response.status===428) showCaptcha();
  if (!response.ok) throw Object.assign(Error(result.error||"İşlem tamamlanamadı."),{status:response.status,otpRequired:result.otpRequired===true});
  if (path==="session") previewReauth=result.previewReauth===true;
  return result;
}

function contact(clinic) {
  const note=el("section","",{className:"support"});
  note.append(el("h2","SMS almak istemiyor musunuz?"),el("p","SMS ile şifre oluşturma bağlantısı almak istemiyorsanız kliniğinizle iletişime geçebilirsiniz."));
  if (clinic?.phone && /^[+()\d -]{7,24}$/.test(clinic.phone)) {
    const p=el("p",clinic.name+" · ");
    p.append(link(clinic.phone,"tel:"+clinic.phone.replace(/[^+\d]/g,"")));
    note.append(p);
  }
  return note;
}

function previewAccounts(form) {
  const panel=el("section","",{className:"preview-guide","aria-label":"Örnek test hesapları"});
  panel.append(el("p","ÖZEL TEST ORTAMI",{className:"preview-label"}),el("h2","Örnek bir hesap seçin"),
    el("p","Hasta sahibi seçeneği örnek portalı açar. Diğer hesaplarda alanlar dolunca Giriş yap’a basın.",{className:"muted"}));
  const choices=center?[["center","Merkez yöneticisi"]]:[["dealer","Bayi yöneticisi"],["branch","Şube yöneticisi"],["staff","Personel"],["customer","Hasta sahibi"]];
  const buttons=el("div","",{className:"preview-choices"});
  for (const [role,label] of choices) {
    const button=el("button",label,{type:"button",className:"secondary"});
    button.addEventListener("click",async()=>{
      button.disabled=true;
      status.textContent="";
      try {
        const response=await fetch("/api/preview/accounts"+(center?"?center=1":""),{
          method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({role}),
        });
        const data=await response.json();
        if (!response.ok) throw Error(data.error||"Test hesabı hazırlanamadı.");
        const account=data.accounts.find(item=>item.role===role);
        form.elements[center?"email":"phone"].value=account.identifier;
        form.elements.password.value=data.password;
        if (center) form.elements.otp.value=data.otp||"";
        status.textContent=center&&!data.otp?"Yeni doğrulama kodu için 30 saniye bekleyip örnek hesabı yeniden seçin.":label+" hesabı hazır.";
        if (role==="customer") form.requestSubmit();
        else form.querySelector('button[type="submit"]').focus();
      } catch(error) {status.textContent=error.message;}
      finally {button.disabled=false;}
    });
    buttons.append(button);
  }
  panel.append(buttons,el("p","Örnek klinik ve hasta kayıtları kullanılır. Dış SMS ve e-posta gönderimi kapalıdır.",{className:"muted preview-note"}));
  const details=el("details","",{className:"preview-details"});
  details.append(el("summary","Örnek hesapla dene"),panel);
  return details;
}

const entryKind=center?"center":route==="/hasta-sahibi"?"owner":"phone";

function accessHeading(title,description,kicker) {
  mountAccessLayout(view,{kind:entryKind,appearance:config.appearance,clinic:center?null:config.clinic,captcha:captchaBox,allowLanguage:!fragment[1]});
  heading(title,description);
  view.prepend(el("span",kicker,{className:"access-form-kicker"}));
  status.textContent="";
  delete status.dataset.tone;
}

function phoneField() {
  const label=field("phone",uiText("phone"),{type:"tel",autocomplete:"username",placeholder:"5xx xxx xx xx",maxLength:24});
  const wrap=el("span","",{className:"access-phone"});
  const prefix=el("span","TR +90",{className:"access-phone-prefix"});
  prefix.setAttribute("aria-hidden","true");
  wrap.append(prefix,label.querySelector("input"));
  label.append(wrap);
  return label;
}

function login(mode="login") {
  const kind=center?"center":"phone";
  const activation=mode==="redeem"&&fragment[0]==="aktivasyon";
  const title=mode==="recover"?"Şifremi unuttum":mode==="redeem"?(activation?"Hesabınızı etkinleştirin":"Yeni şifre belirleyin"):
    uiText(center?"centerSignIn":entryKind==="owner"?"ownerSignIn":"clinicSignIn");
  const defaultDescription=mode==="recover"?(center?"Şifre yenileme bağlantısı istemek için hesap bilgilerinizi girin.":"Cep telefonu numaranızı yazın. Kayıtlı hesabınız varsa kliniğinizin hattından SMS ile şifre yenileme bağlantısı gelir."):
    mode==="redeem"?(activation?"İlk hesabınız için yeni şifre belirleyin. Hesabınız varsa mevcut şifrenizi kullanın.":"Hesabınız için yeni şifrenizi belirleyin."):
    center?"E-posta, şifre ve doğrulama kodunuzla devam edin.":
    (entryKind==="owner"?"Telefon numaranız ve şifrenizle kliniğinize bağlanın.":"Bayi, şube, personel ve hasta sahibi hesapları.");
  const description=(!center && mode==="login" && config.clinic?.name) || uiLabel(defaultDescription);
  accessHeading(uiLabel(title),description,uiLabel(center?"Merkez erişimi":entryKind==="owner"?"Hasta sahibi portalı":"Klinik erişimi"));
  view.querySelector("h1").lang=mode==="login"?uiLanguage:"tr";
  view.querySelector("h1").dir="auto";
  const username=center?field("email",uiText("email"),{type:"email",autocomplete:"username",placeholder:"ornek@klinik.com",maxLength:254}):phoneField();
  const otp=field("otp",uiText("otp"),{inputMode:"numeric",autocomplete:"one-time-code",pattern:"[0-9]{6}",maxLength:6});
  let fields=[username,password("password",uiText("password")),...(center?[otp]:[])];
  // Şifremi unuttum: yalnız telefon numarası (aynı numara başka hesapta yok; klinik adı/kodu sorulmaz).
  if (mode==="recover") fields=[username];
  if (mode==="redeem") {
    fields=[password("password",uiLabel("Yeni hesap şifresi"),"new-password",!activation)];
    if (activation) fields.push(password("currentPassword",uiLabel("Mevcut VetZimo hesabınızın şifresi"),"current-password",false));
    if (center) fields.push(otp);
  }
  let agreement=null;
  const form=makeForm(fields,mode==="recover"?uiLabel("Yenileme isteği gönder"):mode==="redeem"?uiLabel("Onayla"):uiText("signIn"),async (data,form)=>{
    if (mode==="redeem") data.token=fragment[1];
    if (agreement) data.agreement=agreement.value();
    if (!center && mode==="login") data.returnTo=new URLSearchParams(location.search).get("donus")||"";
    let result;
    try { result=await api(kind+"/"+mode,data); }
    catch(error) {
      if (center && mode==="login" && [401,422].includes(error.status)) {
        form.elements.otp.value="";
        form.elements.otp.focus();
        if (error.status===422) throw error;
        throw Error("Giriş doğrulanamadı. E-posta ve şifreyi kontrol edin, ardından uygulamadaki yeni kodu girin.");
      }
      if (!center && mode==="login" && error.otpRequired) {
        // Ekip hesabında iki adımlı doğrulama açık: kod alanı gösterilir, aynı formla tekrar gönderilir.
        if (!form.elements.otp) {
          const code=field("otp",uiLabel("Doğrulama kodu"),{inputMode:"numeric",autocomplete:"one-time-code",maxLength:9,required:true});
          code.append(el("small",uiLabel("Doğrulama uygulamasındaki 6 haneli kodu ya da bir kurtarma kodunu girin."),{className:"access-phone-hint"}));
          form.elements.password.closest("label").after(code);
        } else form.elements.otp.value="";
        form.elements.otp.focus();
        throw Error(uiLabel(error.message));
      }
      throw error;
    }
    if (mode==="recover") status.textContent=result.message;
    else if (mode==="redeem") { login();status.textContent="İşlem tamamlandı. Giriş yapabilirsiniz."; }
    else if (result.destination) {
      let redirect=result.destination;
      if (!center) {
        try {if (sessionStorage.getItem("vetnet-support-email-token") && redirect==="/clinic") redirect="/clinic#bildirim-epostasi";} catch {}
      }
      location.replace(redirect);
    }
    else status.textContent="Bu telefon için aktif kurum yetkisi bulunamadı. Bayi yöneticinize başvurun.";
  });
  view.append(form,status);
  // Bayi aktivasyonu: VetZimo Kullanım Sözleşmesi imzalanmadan hesap (deneme dahil) açılmaz.
  if (activation && !center) {
    fetch("/api/identity/phone/activation?token="+encodeURIComponent(fragment[1]||"")).then(r=>r.ok?r.json():null).then(async info=>{
      if (!info?.agreementRequired || !form.isConnected) return;
      const {agreementPanel}=await import("./agreement-ui.js?v=3");
      const submit=form.querySelector('[type="submit"]');
      if (submit) { if(!form.id) form.id="activationForm"; submit.setAttribute("form",form.id); }
      agreement=agreementPanel({agreement:info.agreement,tr:uiLabel,acceptButton:submit,acceptLabel:"Şifrenizi belirleyip “Onayla” dediğinizde sözleşme imzalanır ve hesabınız açılır.",onReject:()=>{
        agreement=null;
        view.replaceChildren(el("h1",uiLabel("Hesabınız açılmadı")),el("p",uiLabel("VetZimo Kullanım Sözleşmesi onaylanmadığı için bayi hesabınız (deneme dahil) açılmadı. Aynı bağlantıyla süresi dolmadan dilediğiniz zaman geri dönüp onaylayabilirsiniz.")),(()=>{const again=el("button",uiLabel("Sözleşmeyi yeniden incele"),{type:"button",className:"button"});again.addEventListener("click",()=>login("redeem"));return again})());
      }});
      form.after(agreement.node);
      if (submit) submit.textContent=uiLabel("Kabul ediyorum, imzala ve hesabımı aç");
    }).catch(()=>{});
  }
  if (!center && mode==="login") {
    const phone=form.elements.phone;
    const hint=el("small",uiLabel("Cep telefonu numaranız kullanıcı adınızdır."),{id:"phone-username-hint",className:"access-phone-hint"});
    username.append(hint);
    phone.setAttribute("aria-describedby",hint.id);
    // Hoş geldin akışında şifre oluşturduktan sonra gelinirse telefon hazır gelir; şifre alanına odaklanılır.
    const given=(params.get("telefon")||"").replace(/[^0-9]/g,"");
    if (/^05\d{9}$/.test(given) && !phone.value) { phone.value=given; form.elements.password?.focus({preventScroll:true}); }
    else if (matchMedia("(pointer:fine)").matches) phone.focus({preventScroll:true});
  }
  const links=el("div","",{className:"links"});
  if (mode==="login") {
    const reset=el("button",uiText("forgot"),{type:"button",className:"access-text-button"});
    reset.addEventListener("click",()=>{
      const identifier=form.elements[center?"email":"phone"].value;
      login("recover");
      const field=view.querySelector(center?'input[name="email"]':'input[name="phone"]');
      field.value=identifier;
      field.focus();
    });
    links.append(reset);
    if (center) links.append(link(uiLabel("Telefonla giriş"),"/app"));
    // Tek giriş: bayi, şube, personel ve hasta sahibi aynı ekrandan girer; ayrı "hasta sahibi girişi" bağlantısı yok.
  } else links.append(link(uiLabel("Girişe dön"),route+location.search));
  view.append(links);
  if (config.preview && mode==="login") view.append(previewAccounts(form));
  if (!center) {
    const help=el("details");
    help.append(el("summary","Aktivasyon yardımı"),el("p","İlk giriş için kliniğinizden tek kullanımlık aktivasyon bağlantısı alın."));
    view.append(help,contact(config.clinic));
  }
}

async function logout() {
  // Klinik önbelleği şifreli tutulur (anahtar yalnız oturumla gelir); çıkışta silinmez, sonraki giriş anında açılır.
  await api("logout",{});
  location.replace(center?"/yonetim":"/app");
}

function logoutButton() {
  const button=el("button",uiText("secureExit"),{type:"button",className:"secondary"});
  button.addEventListener("click",()=>logout().catch(error=>{status.textContent=error.message;}));
  return button;
}

const choiceStyle=`.ws-list{display:grid;gap:10px}.ws-item{display:grid;grid-template-columns:auto 1fr auto;gap:4px 12px;align-items:center;text-align:left;width:100%;padding:12px 14px;border:1px solid var(--line,#d9e1ea);border-radius:14px;background:var(--surface,#fff);color:inherit;font:inherit;cursor:pointer}
.ws-item:hover,.ws-item:focus-visible{border-color:var(--accent,#0f9f6e);box-shadow:0 0 0 3px rgba(15,159,110,.15)}.ws-item[aria-current="true"]{border-color:var(--accent,#0f9f6e)}
.ws-mark{grid-row:span 2;width:40px;height:40px;border-radius:12px;display:grid;place-items:center;font-weight:700;background:rgba(15,159,110,.12);color:var(--accent,#0f7a56)}
.ws-name{font-weight:700;min-width:0;overflow-wrap:anywhere}.ws-sub{grid-column:2;font-size:.86rem;opacity:.75;min-width:0}
.ws-badge{grid-row:span 2;font-size:.74rem;font-weight:600;padding:3px 9px;border-radius:999px;background:#dcfce7;color:#166534;white-space:nowrap}
label.ws-default{display:flex!important;flex-direction:row;gap:10px;align-items:flex-start;padding:12px 14px;border-radius:12px;background:rgba(15,159,110,.07);font-size:.92rem;font-weight:600;cursor:pointer}label.ws-default input[type=checkbox]{appearance:auto;-webkit-appearance:checkbox;margin:2px 0 0;padding:0;width:20px!important;height:20px!important;min-height:0!important;min-width:0;flex:none;box-shadow:none;accent-color:var(--accent,#0f9f6e)}
.ws-default small{display:block;opacity:.75;margin-top:2px;font-weight:400}`;

/** Birden çok klinikte (veya rolde) hesabı olanlar için çalışma alanı seçimi + "varsayılan klinik" tercihi. */
function workspacePicker(session,{onPicked,currentDisabled=false}={}) {
  if (!document.getElementById("ws-style")) document.head.append(el("style",choiceStyle,{id:"ws-style"}));
  const wrap=el("div","",{className:"stack"});
  const list=el("div","",{className:"ws-list"});
  const multi=session.members.length>1;
  const remember=el("input","",{type:"checkbox",checked:!!session.defaultId});
  const rememberLabel=el("label","",{className:"ws-default"});
  const rememberText=el("span",uiLabel("Seçtiğim kliniği varsayılan yap"));
  rememberText.append(el("small",uiLabel("Girişte sormadan bu kliniğin paneli açılır. İstediğiniz zaman \"Kurum değiştir\" ile değiştirebilirsiniz.")));
  rememberLabel.append(remember,rememberText);
  for (const member of session.members) {
    const button=el("button","",{type:"button",className:"ws-item"});
    const initials=(member.partner||"?").trim().split(/\s+/).slice(0,2).map(w=>w[0]).join("").toLocaleUpperCase("tr-TR");
    const name=el("span",member.partner,{className:"ws-name"}); name.setAttribute("data-ui-preserve","");
    button.append(el("span",initials,{className:"ws-mark","aria-hidden":"true"}),name);
    if (member.id===session.defaultId) button.append(el("span",uiLabel("Varsayılan"),{className:"ws-badge"}));
    else if (member.id===session.scopeId && currentDisabled) button.append(el("span",uiLabel("Şu an açık"),{className:"ws-badge"}));
    button.append(el("span",[member.branch,uiLabel(roles[member.role]||member.role)].filter(Boolean).join(" · "),{className:"ws-sub"}));
    if (member.id===session.scopeId && currentDisabled) button.setAttribute("aria-current","true");
    button.addEventListener("click",async()=>{
      list.querySelectorAll("button").forEach(b=>b.disabled=true);
      try {
        const body={membershipId:member.id};
        if (multi && remember.checked) body.default=true;
        else if (multi && session.defaultId) body.default=false;
        await api("select",body);
        onPicked(member);
      } catch(error) {status.textContent=error.message;list.querySelectorAll("button").forEach(b=>b.disabled=false);}
    });
    list.append(button);
  }
  wrap.append(list);
  if (multi) wrap.append(rememberLabel);
  return wrap;
}

// Oturum açıkken giriş adresi (/app: uygulama ve ana ekran kısayolunun açılış adresi) doğrudan panele geçer;
// her açılışta giriş formu gösterilmez. Birden çok klinik varsa ve varsayılan yoksa seçim ekranı açılır.
async function resumeSession() {
  let session;
  try { session=await api("session"); } catch { return false; }
  if (session.kind==="center") { location.replace("/yonetim"); return true; }
  if (session.active) { location.replace((session.active.role==="customer"?"/hasta-sahibi":"/clinic")+location.hash); return true; }
  if (session.members?.length) { await workspaceChoice(); return true; }
  return false;
}

async function workspaceChoice() {
  const session=await api("session");
  if (session.kind==="center") {location.replace("/yonetim");return;}
  accessHeading("Klinik seçin","Hesabınızın bağlı olduğu klinikler. Her klinikte size verilen yetkilerle çalışırsınız.","Çalışma alanı");
  if (!session.members.length) view.append(el("p","Aktif üyeliğiniz bulunmuyor. Kliniğinizle iletişime geçin."));
  else view.append(workspacePicker(session,{onPicked:member=>{
    let destination=member.role==="customer"?"/hasta-sahibi":"/clinic";
    try {if(destination==="/clinic"&&sessionStorage.getItem("vetnet-support-email-token"))destination="/clinic#bildirim-epostasi";} catch {}
    location.replace(destination);
  }}));
  view.append(status,el("div","",{className:"links"}));
  view.lastChild.append(logoutButton());
}

function group(title,rows) {
  const section=el("article");
  section.append(el("h2",title));
  if (!rows.length) section.append(el("p","Kayıt bulunmuyor.",{className:"muted"}));
  else {
    section.append(paginate(rows,visible=>{const list=el("ul");list.append(...visible.map(row=>el("li",row)));return list;}));
  }
  return section;
}

function dateText(value) {
  if (!value) return "—";
  const date=new Date(value+"T12:00:00Z");
  return Number.isNaN(date.valueOf())?"—":new Intl.DateTimeFormat((document.documentElement.lang||"tr"),{dateStyle:"medium",timeZone:"Europe/Istanbul"}).format(date);
}

function vaccinePortal(rows,names) {
  const section=el("article");
  section.append(el("h2","Aşı takvimim"),el("p","Yaklaşıyor durumu, önümüzdeki 7 gün içindeki aşıları gösterir.",{className:"muted"}));
  const filters=el("div","",{className:"identity-filters"});
  const stateFilter=selectField("vaccine-status","Durum",[["","Tümü"],...Object.entries(vaccineLabels)]);
  const petFilter=selectField("vaccine-pet","Hayvan",[["","Tümü"],...names]);
  filters.append(stateFilter,petFilter);
  const graph=el("div","",{className:"identity-metrics","aria-label":"Aşı durumlarına göre dağılım"});
  for (const [key,label] of Object.entries(vaccineLabels)) {
    const count=rows.filter(row=>row.status===key).length;
    const card=el("div","",{className:"identity-metric "+key});
    card.append(el("strong",String(count)),el("span",label),
      el("meter","",{min:0,max:Math.max(rows.length,1),value:count,ariaLabel:label+": "+count}));
    graph.append(card);
  }
  const results=el("div","",{className:"stack vaccine-portal-list"});
  function render() {
    const statusKey=stateFilter.querySelector("select").value, pet=petFilter.querySelector("select").value;
    const shown=rows.filter(row=>(!statusKey || row.status===statusKey) && (!pet || row.patient===pet));
    results.replaceChildren();
    if (!shown.length) results.append(el("p","Bu seçimde aşı kaydı yok.",{className:"muted"}));
    for (const row of shown) {
      const card=el("div","",{className:"vaccine-portal-row"});
      const detail=el("div");
      detail.append(el("h3",row.title),el("p",names.get(row.patient)||"",{className:"muted"}));
      const dates=el("div","",{className:"vaccine-dates"});
      dates.append(el("span","Planlanan: "+dateText(row.scheduledAt)),
        el("span",row.status==="done"&&!row.administeredAt?"Uygulama tarihi girilmemiş":"Uygulama: "+dateText(row.administeredAt)));
      card.append(detail,el("span",vaccineLabels[row.status],{className:"identity-pill "+row.status}),dates);
      results.append(card);
    }
  }
  filters.addEventListener("change",render);
  section.append(graph,filters,results);
  render();
  return section;
}

function mountOwnerNotifications(toolbar,scope) {
  const bell=el("button","Bildirimler",{type:"button",className:"owner-bell secondary"});
  bell.setAttribute("aria-haspopup","dialog");
  const dialog=el("dialog","",{className:"owner-inbox"});
  dialog.setAttribute("aria-label","Hasta sahibi bildirimleri");
  const heading=el("h2","Bildirimler");
  const close=el("button","Kapat",{type:"button",className:"secondary"});
  const sound=el("button","",{type:"button",className:"secondary"});
  const actions=el("div","",{className:"owner-inbox-actions"});
  const list=el("ul","",{className:"owner-inbox-list"});
  const badge=el("span","",{className:"owner-bell-count"});
  let items=[], seen=new Set(), audio, pending=false, enabled=true, busy=false;
  const seenKey="vetnet-owner-notification-tone:"+scope;
  try {
    enabled=localStorage.getItem("vetnet-owner-notification-sound")!=="off";
    seen=new Set(JSON.parse(sessionStorage.getItem(seenKey)||"[]"));
  } catch {}
  bell.append(badge);
  actions.append(sound,close);
  dialog.append(heading,actions,list);
  toolbar.append(bell,dialog);
  const setSound=()=>{
    sound.textContent=enabled?"Ses açık":"Ses kapalı";
    sound.setAttribute("aria-pressed",String(enabled));
  };
  setSound();
  const play=()=>{
    if (!enabled||!pending||audio?.state!=="running") return;
    pending=false;
    const start=audio.currentTime;
    for (const [offset,frequency] of [[0,660],[.13,880]]) {
      const tone=audio.createOscillator(),gain=audio.createGain();
      tone.frequency.value=frequency;
      tone.connect(gain).connect(audio.destination);
      gain.gain.setValueAtTime(.12,start+offset);
      gain.gain.exponentialRampToValueAtTime(.001,start+offset+.16);
      tone.start(start+offset);tone.stop(start+offset+.17);
    }
  };
  const unlock=async()=>{
    if (!enabled) return;
    try {
      const Audio=window.AudioContext||window.webkitAudioContext;
      if (!Audio) return;
      audio??=new Audio();
      await audio.resume();
      play();
    } catch {}
  };
  const render=()=>{
    const count=items.filter(row=>row.unread).length;
    badge.textContent=count?String(count):"";
    bell.classList.toggle("owner-bell-new",count>0);
    bell.setAttribute("aria-label",count?"Bildirimler · "+count+" yeni":"Bildirimler");
    if (!dialog.open) return;
    const focused=document.activeElement?.dataset.noticeId;
    list.replaceChildren();
    if (!items.length) list.append(el("li","Henüz bildirim yok."));
    for (const row of items) {
      const item=el("li","",{className:row.unread?"owner-notice-new":""});
      const target=link(row.title,row.url);
      target.dataset.noticeId=row.id;
      const time=new Date(row.time.replace(" ","T")+"Z");
      if (Number.isFinite(time.getTime())) item.append(target,el("small",new Intl.DateTimeFormat((document.documentElement.lang||"tr"),{dateStyle:"medium",timeStyle:"short"}).format(time)));
      else item.append(target);
      target.addEventListener("click",async event=>{
        if (event.metaKey||event.ctrlKey||event.shiftKey||event.altKey) return;
        event.preventDefault();
        if (row.unread) {
          try {await Promise.race([api("notifications",{id:row.id},scope),new Promise(resolve=>setTimeout(resolve,900))]);} catch {}
        }
        location.assign(target.href);
      });
      list.append(item);
      if (focused===row.id) target.focus({preventScroll:true});
    }
  };
  const refresh=async()=>{
    if (busy||document.hidden||!bell.isConnected) return;
    busy=true;
    try {
      const data=await api("notifications",undefined,scope);
      items=data.items??[];
      if (enabled&&items.some(row=>row.unread&&!seen.has(row.id))) {pending=true;play();}
      for (const row of items) seen.add(row.id);
      try {sessionStorage.setItem(seenKey,JSON.stringify([...seen].slice(-150)));} catch {}
      if (!items.some(row=>row.unread)) pending=false;
      render();
    } catch {} finally {busy=false;}
  };
  bell.addEventListener("click",()=>{void unlock();dialog.showModal();render();void refresh();});
  close.addEventListener("click",()=>dialog.close());
  sound.addEventListener("click",()=>{
    enabled=!enabled;
    if (enabled) pending=items.some(row=>row.unread);
    try {localStorage.setItem("vetnet-owner-notification-sound",enabled?"on":"off");} catch {}
    setSound();void unlock();
  });
  document.addEventListener("pointerdown",unlock,{once:true});
  document.addEventListener("visibilitychange",refresh);
  void refresh();
  setInterval(refresh,25000);
}

const OWNER_ICONS={
  overview:'<path d="M3 11l9-7 9 7"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
  visit:'<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M12 12v5M9.5 14.5h5"/>',
  homecare:'<path d="M12 21s-7-4.4-9.3-9A5.3 5.3 0 0 1 12 6.6 5.3 5.3 0 0 1 21.3 12C19 16.6 12 21 12 21z"/><path d="M7 12h3l1.5-2.5L14 15l1.5-3H18"/>',
  health:'<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4h6v3H9zM12 10v6M9 13h6"/>',
  appointments:'<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M8 3v4M16 3v4M3.5 10h17"/><path d="M8 14h3"/>',
  notifications:'<path d="M18 16V11a6 6 0 1 0-12 0v5l-2 2h16z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
  account:'<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
  consents:'<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M8.5 16c1.5-2 2.5-2 3.5 0s2 2 3.5 0"/>',
  phone:'<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/>',
  paw:'<ellipse cx="6.5" cy="9.5" rx="2" ry="2.6"/><ellipse cx="10.5" cy="6" rx="2" ry="2.6"/><ellipse cx="15" cy="6.5" rx="2" ry="2.6"/><ellipse cx="18.5" cy="10.5" rx="1.9" ry="2.4"/><path d="M12.5 12c-3 0-6 3.5-6 6 0 1.8 1.6 2.6 3.2 2 1.2-.4 2-.6 2.8-.6s1.6.2 2.8.6c1.6.6 3.2-.2 3.2-2 0-2.5-3-6-6-6z"/>',
  syringe:'<path d="M18 2l4 4M17 7l-9.5 9.5-3-3L14 4M15 5l4 4M7.5 16.5 3 21M10 11l2 2M12.5 8.5l2 2"/>',
  wallet:'<rect x="3" y="6" width="18" height="14" rx="2.5"/><path d="M3 10h18M16 15h2"/>',
  arrow:'<path d="M5 12h14M13 6l6 6-6 6"/>',
  listings:'<path d="M12 20s-6.5-4-8.4-8A4.7 4.7 0 0 1 12 7.2 4.7 4.7 0 0 1 20.4 12C18.5 16 12 20 12 20z"/><path d="M3 4h4M17 4h4M12 2v2"/>',
};
const ownerIcon=(name,size=20)=>`<svg aria-hidden="true" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${OWNER_ICONS[name]||""}</svg>`;

async function portal() {
  const [data,session]=await Promise.all([api("portal"),api("session")]);
  if (!document.querySelector('link[href^="/owner-portal.css"]')) document.head.append(Object.assign(document.createElement("link"),{rel:"stylesheet",href:"/owner-portal.css?v=8"}));
  document.documentElement.classList.add("owner-portal-page");
  const hour=new Date().getHours();
  const firstName=String(data.name||"").trim().split(/\s+/)[0]||data.name;
  view.replaceChildren();
  view.classList.add("owner-dashboard");
  const hero=el("header","",{className:"op-hero"});
  const heroText=el("div","",{className:"op-hero-text"});
  heroText.append(el("span",uiLabel("Hasta sahibi paneli"),{className:"op-eyebrow"}),
    (()=>{const h=el("h1","",{id:"page-title"});const nm=el("span",firstName);nm.setAttribute("data-ui-preserve","");h.append(el("span",uiLabel(hour<12?"Günaydın":hour<18?"İyi günler":"İyi akşamlar")),", ",nm," 👋");return h;})(),
    el("p",[data.clinic.partner,data.clinic.branch].filter(Boolean).join(" · "),{className:"op-hero-clinic"}));
  const heroActions=el("div","",{className:"op-hero-actions"});
  mountLanguageSelect(heroActions);
  if (data.clinic.phone) {
    const call=el("a","",{href:"tel:"+String(data.clinic.phone).replace(/\s/g,""),className:"op-call"});
    call.innerHTML=ownerIcon("phone",18)+"<span></span>";call.querySelector("span").textContent=uiLabel("Kliniği ara");
    heroActions.append(call);
  }
  hero.append(heroText,heroActions);
  const toolbar=el("nav","",{className:"owner-nav"});
  toolbar.setAttribute("aria-label",uiLabel("Hasta sahibi paneli"));
  const content=el("div","",{className:"owner-panels"});
  // Mobilde menü kaydırmalı şerit yerine 3 çizgili düğmeyle soldan açılan çekmecedir.
  const menuBar=el("div","",{className:"op-menubar"});
  const menuButton=el("button","",{type:"button",className:"op-burger"});
  menuButton.innerHTML='<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>';
  menuButton.setAttribute("aria-label",uiLabel("Menü"));
  menuButton.setAttribute("aria-expanded","false");
  menuButton.setAttribute("aria-controls","owner-nav");
  const menuTitle=el("strong","",{className:"op-menubar-title"});
  menuBar.append(menuButton,menuTitle);
  const backdrop=el("div","",{className:"op-nav-backdrop"});
  toolbar.id="owner-nav";
  const drawerHead=el("div","",{className:"op-drawer-head"});
  const drawerTitle=el("strong","",{});drawerTitle.textContent=uiLabel("Hasta sahibi paneli");
  const drawerClose=el("button","",{type:"button",className:"op-drawer-close"});
  drawerClose.innerHTML='<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  drawerClose.setAttribute("aria-label",uiLabel("Kapat"));
  drawerHead.append(drawerTitle,drawerClose);
  toolbar.append(drawerHead);
  const setDrawer=open=>{
    document.documentElement.classList.toggle("op-drawer-open",open);
    menuButton.setAttribute("aria-expanded",String(open));
    if (open) toolbar.querySelector("button[aria-current]")?.focus({preventScroll:true});
  };
  menuButton.addEventListener("click",()=>setDrawer(true));
  drawerClose.addEventListener("click",()=>{setDrawer(false);menuButton.focus();});
  backdrop.addEventListener("click",()=>setDrawer(false));
  document.addEventListener("keydown",event=>{if (event.key==="Escape"&&document.documentElement.classList.contains("op-drawer-open")) {setDrawer(false);menuButton.focus();}});
  view.append(hero,menuBar,toolbar,backdrop,content);
  const panels=new Map();
  let visitFrame, listingsLoad=null, listingsReady=null;
  function panel(key,label) {
    if (panels.has(key)) return panels.get(key).body;
    const body=el("div","",{className:"owner-panel",id:"owner-"+key});
    body.hidden=true;
    const button=el("button","",{type:"button",className:"secondary"});
    button.innerHTML=ownerIcon(key)+"<span></span>";
    button.querySelector("span").textContent=uiLabel(label);
    button.dataset.key=key;
    button.setAttribute("aria-controls",body.id);
    button.addEventListener("click",()=>{show(key);setDrawer(false);});
    toolbar.append(button);
    content.append(body);
    panels.set(key,{button,body});
    return body;
  }
  function show(key) {
    if (key==="visit"&&visitFrame&&!visitFrame.hasAttribute("src")) visitFrame.src=visitFrame.dataset.src;
    if (key==="listings"&&listingsLoad) { const go=listingsLoad; listingsLoad=null; listingsReady=go(); }
    for (const [id,{button,body}] of panels) {
      body.hidden=id!==key;
      if (id===key) { button.setAttribute("aria-current","page"); menuTitle.textContent=button.textContent; button.scrollIntoView?.({block:"nearest",inline:"center",behavior:"smooth"}); }
      else button.removeAttribute("aria-current");
    }
  }
  const overview=panel("overview",uiText("overview","Genel bakış"));
  if (session.scopeId) {
    const visit=panel("visit","Evde Hizmet");
    const query=new URLSearchParams({panel:"1"});
    const requested=params.get("talep");
    if (params.get("bildirim")==="visit"&&/^[a-f0-9]{32}$/.test(requested||"")) query.set("talep",requested);
    visitFrame=el("iframe","",{title:"Evde Hizmet başvuruları",className:"owner-visit-frame"});
    visitFrame.dataset.src="/hasta-sahibi/evde-hizmet?"+query;
    let observer;
    visitFrame.addEventListener("load",()=>{
      observer?.disconnect();
      const doc=visitFrame.contentDocument;
      const main=doc?.querySelector("body.visit-embedded main");
      if (!main) return;
      const styles=getComputedStyle(view);
      const accent=getComputedStyle(toolbar.querySelector("button")).getPropertyValue("color");
      const root=doc.documentElement;
      root.style.setProperty("--visit-ink",styles.color);
      if (accent) root.style.setProperty("--visit-accent",accent);
      const resize=()=>{visitFrame.style.height=Math.ceil(main.getBoundingClientRect().height+4)+"px";};
      observer=new ResizeObserver(resize);
      observer.observe(main);
      resize();
    });
    visit.append(visitFrame);
  }
  if(data.balanceCents!=null && Number.isSafeInteger(Number(data.balanceCents))){
    const value=Number(data.balanceCents);
    const amount=new Intl.NumberFormat(uiLanguage,{minimumFractionDigits:2,maximumFractionDigits:2}).format(Math.abs(value)/100);
    const balance=el("section","",{className:"owner-balance op-balance"+(value<0?" is-debt":"")});
    const bIcon=el("span","",{className:"op-balance-icon"});bIcon.innerHTML=ownerIcon("wallet",22);
    const bText=el("div");bText.append(el("h2",uiLabel("Bakiyem")),el("small",uiLabel(value<0?"Ödenmemiş tutar":value>0?"Hesabınızda alacak var":"Açık borcunuz yok")));
    balance.append(bIcon,bText,el("p",(value>0?"+":value<0?"−":"")+amount+" ₺"));
    overview.append(balance);
  }
  // Borç ödeme: kliniğin kendi PayTR mağazası (kart) veya IBAN'ı (havale). Borç yoksa ya da klinik açmadıysa yalnız bilgi gösterilir.
  if(session.scopeId&&data.balanceCents!=null&&Number(data.balanceCents)<0){
    const pay=el("div","",{className:"owner-pay-slot"});overview.append(pay);
    import("./owner-pay.js?v=3").then(m=>m.mountOwnerPay(pay,{scope:session.scopeId,tr:uiLabel})).catch(()=>{});
  }
  const names=new Map(data.pets.map(row=>[row.id,row.name]));
  const pets=el("section","",{className:"identity-card op-pets"});
  const petsHead=el("div","",{className:"op-section-head"});
  petsHead.append(el("h2",uiLabel("Dostlarım")),el("span",String(data.pets.length),{className:"op-count"}));
  pets.append(petsHead);
  const todayIso=new Date(Date.now()-new Date().getTimezoneOffset()*60000).toISOString().slice(0,10);
  const ageText=birth=>{if(!/^\d{4}-\d{2}-\d{2}$/.test(birth||""))return"";const b=new Date(birth+"T12:00:00"),n=new Date();let m=(n.getFullYear()-b.getFullYear())*12+n.getMonth()-b.getMonth();if(n.getDate()<b.getDate())m--;if(m<0)return"";return m<12?m+" "+uiLabel("aylık"):Math.floor(m/12)+" "+uiLabel("yaşında");};
  const nextVaccine=id=>(data.sections.vaccines?data.vaccines:[]).filter(v=>v.patient===id&&v.status!=="done").sort((a,b)=>String(a.scheduledAt).localeCompare(String(b.scheduledAt)))[0];
  const petGrid=el("div","",{className:"portal-pet-grid"});
  // İlan formu için aşı durumu: geciken aşı varsa "eksik", yapılmış aşı varsa "tam", hiç kayıt yoksa belirtilmez.
  const listingPet=row=>{const vs=(data.vaccines||[]).filter(v=>v.patient===row.id);return {...row,vaccinated:vs.some(v=>v.status==="late")?false:vs.some(v=>v.status==="done")?true:null};};
  for (const row of data.pets) {
    const portrait=petPortrait(row), card=el("article","",{className:"portal-pet op-pet"});
    card.dataset.species=row.species||"";
    if (portrait) { const ring=el("span","",{className:"op-pet-photo"}); ring.append(el("img","",{src:portrait.src,alt:portrait.label,loading:"lazy",width:84,height:84})); card.append(ring); }
    const label=el("div");
    const name=el("h3",row.name);
    name.setAttribute("data-ui-preserve","");
    label.append(name,el("p",[uiLabel(row.species),row.breed,ageText(row.birth)].filter(Boolean).join(" · ")));
    const chips=el("div","",{className:"op-chips"});
    if (row.sex) chips.append(el("span",(row.sex==="Dişi"?"♀ ":row.sex==="Erkek"?"♂ ":"")+uiLabel(row.sex),{className:"op-chip"}));
    const nv=nextVaccine(row.id);
    if (nv) chips.append(el("span","💉 "+nv.title+" · "+dateText(nv.scheduledAt),{className:"op-chip "+(nv.status==="late"?"is-late":nv.status==="soon"?"is-soon":"")}));
    else if (data.sections.vaccines) { const ok=el("span","",{className:"op-chip is-ok"}); ok.append("✓ ",el("span",uiLabel("Aşıları güncel"))); chips.append(ok); }
    if (chips.children.length) label.append(chips);
    if (portrait?.sample) label.append(el("small",uiLabel("Temsili görsel"),{className:"op-sample"}));
    // İlan Oluştur: tür seçimi (eş arıyor, kayıp, yuva arıyor) → bu dostun bilgileriyle dolu ilan formu.
    if (session.scopeId) {
      const ad=el("button","📢 "+uiLabel("İlan Oluştur"),{type:"button",className:"op-listing-btn"});
      ad.addEventListener("click",()=>{
        show("listings");
        (listingsReady||Promise.resolve(null)).then(api=>api?.create({choose:true,patient:listingPet(row)})).catch(()=>{});
      });
      label.append(ad);
    }
    card.append(label);
    petGrid.append(card);
  }
  pets.append(data.pets.length?petGrid:el("p",uiLabel("Bağlı hasta kaydı yok.")));
  overview.append(pets);
  // Aile fotoğrafları: küçük şerit (en fazla 3), klinik onayından sonra yayınlanır; izin varsa web sitesinde de.
  if (session.scopeId) import("./family-photos-owner.js?v=3").then(m=>m.mountFamilyOwner(overview,{scope:session.scopeId,tr:uiLabel})).catch(()=>{});
  // Doğum takip cetveli: dişi kedi/köpek için hasta sahibi çiftleşme tarihini girer, klinik kaydı da burada görünür.
  if (Array.isArray(data.pregnancies)) {
    const eligible=data.pets.filter(row=>["Kedi","Köpek"].includes(row.species)&&row.sex==="Dişi");
    if (eligible.length) import("./pregnancy-ui.js?v=12").then(({mountPregnancy})=>{
      for (const row of eligible) {
        const host=el("div","",{className:"owner-pregnancy"});
        const current=data.pregnancies.find(p=>p.patient===row.id)||null;
        if (current||session.scopeId) {
          if (eligible.length>1) host.append(el("h3",row.name,{className:"owner-pregnancy-name"}));
          const slot=el("div");host.append(slot);pets.append(host);
          mountPregnancy(slot,{patient:row,owner:true,tr:uiLabel,canWrite:!!session.scopeId,load:()=>current,photo:async kind=>(await api("pregnancy-photo?patient="+encodeURIComponent(row.id)+"&kind="+kind)).image||null,
            save:async body=>(await api("pregnancy",{...body,patient:row.id,name:row.name},session.scopeId)).pregnancy||null});
        }
      }
    }).catch(()=>{});
  }
  // İlanlar: sahiplendirme, kayıp, bulundu, çiftleştirme; hasta sahipleri kendi aralarında ilan verir ve tüm ilanları görür.
  if (session.scopeId) {
    const host=panel("listings","İlanlar");
    host.append(el("p",uiLabel("Yükleniyor…"),{className:"op-loading"}));
    listingsLoad=()=>import("./pet-listings.js?v=3").then(m=>m.mountListings(host,{mode:"owner",tr:uiLabel,pets:(data.pets||[]).map(listingPet),
      defaults:{contactName:data.name||"",contactPhone:data.contact?.phone||"",city:data.contact?.city||"",district:data.contact?.district||""},
      fetch:(url,init={})=>{const h=new Headers(init.headers);h.set("X-VeTNet-Scope",session.scopeId);return fetch(url,{credentials:"same-origin",...init,headers:h});},
      toast:msg=>{const t=el("div",msg,{className:"op-toast",role:"status"});document.body.append(t);setTimeout(()=>t.remove(),3200);}}))
      .catch(()=>{host.textContent=uiLabel("İlanlar yüklenemedi.");});
  }
  if (session.scopeId) mountOwnerConsents({overview,panel,show,names,scope:session.scopeId,ownerName:data.name});
  if (session.scopeId) mountCareCoach({panel,scope:session.scopeId});
  if (session.scopeId&&data.pets?.length) mountEmergencyCards({panel,pets:data.pets,scope:session.scopeId});
  if(data.homeCare===true&&names.size&&session.scopeId){
    const section=el("section","",{className:"identity-card"});
    const observations=el("div");
    section.append(el("h2",uiLabel("Evden Takip")),observations);
    panel("homecare","Evden takip").append(section);
    mountHomeCare(observations,{scope:session.scopeId,patients:names,patient:params.get("hasta")||"",record:params.get("kayit")||""});
  }
  const vaccineStatus={done:"Tamamlandı",late:"Gecikmiş",soon:"Yaklaşıyor",planned:"Planlandı"};
  const timelineEvents=healthEvents({
    exams:data.sections.exam?(data.exams??[]):[],
    appointments:data.sections.appointments?data.appointments:[],
    followups:data.sections.vaccines?data.vaccines.map(row=>({
      id:row.id,patient:row.patient,title:row.title,date:row.scheduledAt,
      done:row.administeredAt,status:vaccineStatus[row.status]??"",
    })):[],
  },names);
  if(names.size&&(data.sections.vaccines||data.sections.appointments||data.sections.exam)){
    const section=el("section","",{className:"identity-card"});
    const timeline=el("div");
    section.append(el("h2","Sağlık zaman çizelgesi"),timeline);
    mountHealthTimeline(timeline,timelineEvents,{patients:names});
    panel("health","Sağlık kayıtları").append(section);
  }
  if (data.sections.vaccines) panel("health","Sağlık kayıtları").append(vaccinePortal(data.vaccines,names));
  if (data.sections.appointments) {
    const section=el("section","",{className:"identity-card"});
    section.append(el("h2","Randevularım"));
    const change=new URLSearchParams(location.search).get("randevu");
    if (change==="guncellendi" || change==="iptal") {
      section.append(el("p",change==="guncellendi"?"Randevunuz güncellendi.":"Randevunuz iptal edildi.",{role:"status"}));
    }
    if (data.bookingUrl) section.append(el("a","Randevu al",{href:data.bookingUrl,className:"button secondary"}));
    const selected=params.get("bildirim")==="appointments"?params.get("kayit"):null;
    const rows=[...data.appointments].sort((a,b)=>Number(b.id===selected)-Number(a.id===selected)||(a.date+a.time).localeCompare(b.date+b.time));
    section.append(rows.length?paginate(rows,visible=>{
      const list=el("ul","",{className:"owner-appointments"});
      for (const row of visible) {
        const item=el("li","",{className:"owner-appointment"+(row.id===selected?" owner-current-record":""),id:"owner-record-"+row.id});
        const summary=el("div");
        summary.append(el("strong",[dateText(row.date),row.time].filter(Boolean).join(" · ")),
          el("span",[names.get(row.patient),row.service].filter(Boolean).join(" · ")));
        item.append(summary,el("span",row.status,{className:"owner-status"}));
        if (row.manageUrl) item.append(link("Değiştir veya iptal et",row.manageUrl));
        list.append(item);
      }
      return list;
    }):el("p","Randevu kaydı yok."));
    panel("appointments","Randevular").append(section);
  }
  if (data.sections.shares) {
    const messages=el("section","",{className:"identity-card"});
    messages.append(el("h2","Klinikten gelen mesajlar"));
    for (const row of data.shared.filter(item=>item.category==="notice")) {
      messages.append(el("p",row.summary,{id:"owner-record-"+row.record_id,className:row.record_id===params.get("kayit")?"owner-current-record":""}));
    }
    if (messages.children.length===1) messages.append(el("p","Henüz mesaj yok."));
    panel("health","Sağlık kayıtları").append(messages);
  }
  if(data.sections.exam||data.sections.lab||data.sections.xray){
    const section=el("section","",{className:"identity-card"});
    section.append(el("h2","Paylaşılan muayene ve tetkikler"));
    const titles={exam:"Muayene",lab:"Laboratuvar",xray:"Röntgen"};
    for(const row of data.shared.filter(item=>Object.hasOwn(titles,item.category))){
      section.append(el("h3",[titles[row.category],row.title,row.date].filter(Boolean).join(" · "),{id:"owner-record-"+row.record_id}),el("p",row.summary));
      if(row.photo){
        const image=el("img","",{src:row.photo,alt:titles[row.category],loading:"lazy"});
        image.style.maxWidth="100%";
        section.append(image);
      }
    }
    panel("health","Sağlık kayıtları").append(section);
  }
  if(data.sections.exam&&Array.isArray(data.exams)){
    const section=el("section","",{className:"identity-card"});
    section.append(el("h2","Muayenelerim"));
    if(!data.exams.length)section.append(el("p","Henüz muayene kaydı yok."));
    for(const exam of data.exams){
      const item=el("details");
      item.append(el("summary",[names.get(exam.patient),exam.title,exam.date].filter(Boolean).join(" · ")));
      for(const attachment of exam.attachments??[]){
        if(Array.isArray(attachment.rows)&&attachment.rows.length){
          // Yalnızca değer tablosu; klinik yorum hasta sahibine gösterilmez.
          const rows=attachment.rows.slice().sort((a,b)=>Number(Boolean(b.flag))-Number(Boolean(a.flag)));
          const wrap=el("div","",{className:"owner-lab-table"});
          wrap.append(el("h4",attachment.title));
          const table=el("table");
          const head=el("tr");
          for(const label of ["Parametre","Sonuç","Birim","Referans","Durum"])head.append(el("th",label));
          table.append(el("thead"),el("tbody"));
          table.tHead.append(head);
          for(const row of rows){
            const tr=el("tr","",{className:row.flag==="H"?"is-high":row.flag==="L"?"is-low":""});
            for(const value of [row.name,row.value,row.unit,row.ref])tr.append(el("td",value||""));
            tr.append(el("td",row.flag==="H"?"↑ Yüksek":row.flag==="L"?"↓ Düşük":"Normal"));
            table.tBodies[0].append(tr);
          }
          wrap.append(table);
          const plain=rows.filter(row=>row.plain).map(row=>row.plain);
          if(plain.length){
            const box=el("div","",{className:"owner-lab-plain"});
            box.append(el("strong",uiLabel("Sade dilde açıklama")));
            const list=el("ul");for(const text of plain)list.append(el("li",text));box.append(list);
            box.append(el("p",uiLabel("Bu açıklama genel bilgidir, teşhis değildir; sonucu hekiminiz değerlendirecektir."),{className:"muted"}));
            wrap.append(box);
          }
          item.append(wrap);
        }
        if(attachment.photo===false)continue;
        const control=el("button",attachment.title+" · Görseli aç",{type:"button",className:"secondary"});
        control.addEventListener("click",async()=>{
          control.disabled=true;
          try{
            const response=await fetch("/api/lab-files/"+encodeURIComponent(attachment.id));
            const result=await response.json();
            if(!response.ok||!result.photo)throw Error(result.error||"Görsel bulunamadı.");
            const image=el("img","",{src:result.photo,alt:attachment.title});
            image.style.maxWidth="100%";
            control.replaceWith(image);
          }catch(error){control.disabled=false;status.textContent=error.message;}
        });
        item.append(control);
      }
      section.append(item);
    }
    panel("health","Sağlık kayıtları").append(section);
  }
  const change=el("details","",{className:"identity-card"});
  change.append(el("summary","Şifremi değiştir"));
  const nextPassword=password("password","Yeni şifre (en az 12 karakter)","new-password");
  nextPassword.querySelector("input").minLength=12;
  change.append(makeForm([password("currentPassword","Mevcut şifre"),nextPassword],"Şifreyi değiştir",async data=>{
    await api("password/change",data);
    location.assign("/app");
  }));
  // Bildirim merkezi ve uygulama ayarları (bildirim tercihleri, cihazlar, biyometrik kilit, hesap silme)
  const inbox=panel("notifications","Bildirimler");
  let inboxReady=false;
  panels.get("notifications").button.addEventListener("click",()=>{if(inboxReady)return;inboxReady=true;import("./notification-hub.js?v=5").then(m=>m.mountNotificationHub(inbox,{tr:uiLabel,onSettings:()=>show("account")}));});
  const account=panel("account","Hesabım");
  account.append(change);
  const appSettings=el("section","",{className:"owner-app-settings"});
  account.append(appSettings);
  import("./settings-hub.js?v=16").then(async m=>{
    const ctx={tr:uiLabel,api:(p,i={})=>fetch(p,{credentials:"same-origin",...i}),scope:session.scopeId||""};
    const prefs=el("div"),devices=el("div");
    appSettings.append(el("h2",uiLabel("Uygulama bildirimleri")),prefs,el("h2",uiLabel("Cihazlarım ve hesap")),devices);
    m.notificationPrefs(prefs,ctx);m.devicesAndAccount(devices,ctx);
  });
  account.append(contact({name:data.clinic.branch||data.clinic.partner,phone:data.clinic.phone}));
  const links=el("div","",{className:"links"});
  if (session.members.length>1) links.append(link("Kurum değiştir","/app?kurum=1"));
  links.append(logoutButton());
  account.append(links);
  view.append(status);
  const result=new URLSearchParams(location.search).get("randevu");
  const opened=params.get("bildirim")==="ilanlar"?"listings":params.get("bildirim");
  show(panels.has(opened)?opened:params.get("bolum")==="bildirimler"?"notifications":result&&panels.has("appointments")?"appointments":"overview");
  if (params.get("bolum")==="bildirimler") panels.get("notifications").button.click();
  if (opened) document.getElementById("owner-record-"+params.get("kayit"))?.scrollIntoView({block:"center"});
  if (session.scopeId) mountOwnerNotifications(toolbar,session.scopeId);
  const bell=toolbar.querySelector(".owner-bell");
  if (bell) { const count=bell.querySelector(".owner-bell-count"); bell.textContent=""; bell.innerHTML=ownerIcon("notifications",20); bell.setAttribute("aria-label",uiLabel("Bildirimler")); if (count) bell.append(count); bell.classList.add("op-bell"); heroActions.prepend(bell); }
  overview.prepend(ownerSummary(data,panels,show,names));
}

/** Genel bakış üst bölümü: özet kartları, yaklaşanlar ve hızlı işlemler. */
function ownerSummary(data,panels,show,names) {
  const wrap=el("div","",{className:"op-summary"});
  const today=new Date(Date.now()-new Date().getTimezoneOffset()*60000).toISOString().slice(0,10);
  const appts=(data.sections.appointments?data.appointments:[]).filter(a=>a.date>=today&&!/İptal|Gelmedi/.test(a.status||"")).sort((a,b)=>(a.date+(a.time||"")).localeCompare(b.date+(b.time||"")));
  const vacs=(data.sections.vaccines?data.vaccines:[]).filter(v=>v.status!=="done").sort((a,b)=>String(a.scheduledAt).localeCompare(String(b.scheduledAt)));
  const late=vacs.filter(v=>v.status==="late").length;
  const stat=(icon,label,value,sub,key,tone="")=>{
    const b=el(key?"button":"div","",{className:"op-stat "+tone});
    if (key) { b.type="button"; b.addEventListener("click",()=>show(key)); }
    const i=el("span","",{className:"op-stat-icon"});i.innerHTML=ownerIcon(icon,22);
    const t=el("div");t.append(el("small",uiLabel(label)),el("strong",value),el("span",sub));
    b.append(i,t);
    return b;
  };
  const stats=el("div","",{className:"op-stats"});
  const a=appts[0];
  stats.append(
    stat("appointments","Sıradaki randevu",a?dateText(a.date)+(a.time?" · "+a.time:""):uiLabel("Planlı randevu yok"),a?[names.get(a.patient),a.service].filter(Boolean).join(" · "):uiLabel("Kliniğinizden kolayca randevu alın"),panels.has("appointments")?"appointments":"","tone-a"),
    stat("syringe","Aşı ve parazit",vacs[0]?dateText(vacs[0].scheduledAt):uiLabel("Hepsi güncel"),vacs[0]?[names.get(vacs[0].patient),vacs[0].title].filter(Boolean).join(" · ")+(late?" · "+late+" "+uiLabel("gecikmiş"):""):uiLabel("Yaklaşan uygulama yok"),panels.has("health")?"health":"",late?"tone-late":"tone-b"),
    stat("paw","Dostlarım",String(data.pets.length),uiLabel("Kayıtlı Dostunuz"),"","tone-c"));
  wrap.append(stats);
  const quick=el("div","",{className:"op-quick"});
  const action=(icon,label,fn,href)=>{const x=el(href?"a":"button","",{className:"op-action"});if(href)x.href=href;else{x.type="button";x.addEventListener("click",fn);}x.innerHTML=ownerIcon(icon,22)+"<span></span>";x.querySelector("span").textContent=uiLabel(label);quick.append(x);};
  if (data.bookingUrl) action("appointments","Randevu al",null,data.bookingUrl);
  else if (panels.has("appointments")) action("appointments","Randevularım",()=>show("appointments"));
  if (panels.has("visit")) action("visit","Evde Hizmet talep et",()=>show("visit"));
  if (panels.has("homecare")) action("homecare","Evden takip",()=>show("homecare"));
  if (panels.has("health")) action("health","Sağlık kayıtları",()=>show("health"));
  if (panels.has("consents")) action("consents","Onam formları",()=>show("consents"));
  if (data.clinic.phone) action("phone","Kliniği ara",null,"tel:"+String(data.clinic.phone).replace(/\s/g,""));
  wrap.append(el("h2",uiLabel("Hızlı işlemler"),{className:"op-h"}),quick);
  const upcoming=[...appts.slice(0,3).map(r=>({d:r.date,t:r.time,icon:"appointments",title:r.service||uiLabel("Randevu"),pet:names.get(r.patient),tag:uiLabel("Randevu")})),
    ...vacs.slice(0,4).map(v=>({d:v.scheduledAt,icon:"syringe",title:v.title,pet:names.get(v.patient),tag:uiLabel(v.status==="late"?"Gecikmiş":"Aşı"),late:v.status==="late"}))]
    .sort((x,y)=>String(x.d).localeCompare(String(y.d))).slice(0,5);
  if (upcoming.length) {
    const list=el("ol","",{className:"op-upcoming"});
    for (const u of upcoming) {
      const li=el("li","",{className:u.late?"is-late":""});
      const day=new Date(u.d+"T12:00:00");
      const cal=el("span","",{className:"op-date"});
      cal.append(el("b",String(day.getDate())),el("small",new Intl.DateTimeFormat(uiLanguage,{month:"short"}).format(day)));
      const txt=el("div");txt.append(el("strong",u.title),el("span",[u.pet,u.t].filter(Boolean).join(" · ")));
      li.append(cal,txt,el("em",u.tag));
      list.append(li);
    }
    wrap.append(el("h2",uiLabel("Yaklaşanlar"),{className:"op-h"}),list);
  }
  return wrap;
}

function reauth(centerAccount) {
  if (previewReauth) return el("p","Örnek hesap · Test doğrulaması otomatik",{className:"preview-label"});
  const detail=el("details");
  detail.append(el("summary","Kimliği yeniden doğrula"));
  const fields=[password("password","Mevcut şifre")];
  if (centerAccount) fields.push(field("otp","Yeni doğrulama kodu",{inputMode:"numeric",autocomplete:"one-time-code",pattern:"[0-9]{6}",maxLength:6}));
  detail.append(makeForm(fields,"Doğrula",async (data,form)=>{
    await api("reauth",data);
    form.reset();
    detail.open=false;
    status.textContent="Kimliğiniz doğrulandı. Yetkili işlemleri beş dakika boyunca yapabilirsiniz.";
  }));
  return detail;
}

function inviteCenterDealer(data) {
  const method=selectField("method","Aktivasyon yöntemi",[["sms","SMS bağlantısı"],["in-person","Yüz yüze kimlik doğrulaması"]]);
  const approval=field("verifiedInPerson","Kimliği yüz yüze doğruladım",{type:"checkbox",required:false});
  const select=method.querySelector("select");
  const sync=()=>{approval.hidden=select.value!=="in-person";};
  select.addEventListener("change",sync);
  sync();
  return makeForm([field("name","Ad ve soyad",{maxLength:160,required:false}),
    field("phone","Cep telefonu (+90)",{type:"tel",value:data.phone||"",maxLength:24}),method,approval,
    field("reopen","Kapalı üyeliği yeniden aç ve aktivasyon gönder",{type:"checkbox",required:false})],"Üyelik aç ve aktivasyonu başlat",async input=>{
    const result=await api("invite",{...input,role:"dealer",partnerId:data.partnerId,verifiedInPerson:input.verifiedInPerson==="on",reopen:input.reopen==="on",modules:{}});
    await centerManagement();
    if (result.link) status.replaceChildren("Bağlantıyı yalnızca kimliği doğrulanan kişiye iletin. ",link("Tek kullanımlık aktivasyon bağlantısı",result.link));
    else status.textContent=outcomes[result.status]||"İşlem kaydedildi.";
  });
}

const tl=cents=>new Intl.NumberFormat("tr-TR",{style:"currency",currency:"TRY"}).format(cents/100);

function centerCash(partner,branch) {
  const box=el("details");
  box.append(el("summary","Kasa özetini görüntüle"));
  const results=el("div");
  const read=async (range="month",start,end)=>{
    const query=new URLSearchParams({partner,view:"cash",range,...(branch?{branch}:{}),...(range==="custom"?{start,end}:{})});
    const data=await api("center-directory?"+query);
    box.querySelector('input[name="start"]').value=data.start;
    box.querySelector('input[name="end"]').value=data.end;
    results.replaceChildren(el("p",dateText(data.start)+" – "+dateText(data.end),{className:"muted"}));
    const metrics=el("div","",{className:"identity-metrics"});
    for (const [label,value] of [["Giriş",data.income],["Çıkış",data.expense],["Net",data.income-data.expense]]) {
      const card=el("div","",{className:"identity-metric"});
      card.append(el("strong",tl(value)),el("span",label));
      metrics.append(card);
    }
    results.append(metrics);
    if (!data.days.length) results.append(el("p","Bu aralıkta kasa hareketi yok.",{className:"muted"}));
    const scale=Math.max(1,...data.days.flatMap(row=>[row.income,row.expense]));
    for (const day of data.days) {
      const line=el("div","",{className:"cash-graph-row"});
      line.append(el("strong",data.monthly?day.date.slice(0,7):dateText(day.date)));
      for (const [label,value] of [["Giriş",day.income],["Çıkış",day.expense]]) {
        const cell=el("div");
        cell.append(el("span",label+" "+tl(value)),el("meter","",{min:0,max:scale,value,ariaLabel:label}));
        line.append(cell);
      }
      results.append(line);
    }
  };
  const range=selectField("range","Dönem",[["month","Bu ay"],["week","Bu hafta"],["year","Bu yıl"],["all","Tüm zamanlar"],["custom","Tarih aralığı"]]);
  const from=field("start","Başlangıç",{type:"date",required:false}), to=field("end","Bitiş",{type:"date",required:false});
  from.hidden=to.hidden=true;
  range.addEventListener("change",()=>{from.hidden=to.hidden=range.querySelector("select").value!=="custom";});
  box.append(makeForm([range,from,to],"Dönemi göster",data=>read(data.range,data.start,data.end)),results);
  box.addEventListener("toggle",()=>{if (box.open && !results.childElementCount) read().catch(error=>{status.textContent=error.message;});});
  return box;
}

function dealerEditor(session,organization=null) {
  const details=el("details");
  details.append(el("summary",organization?"Bayi bilgilerini düzenle":"Yeni bayi oluştur"));
  const keys=[["name","Bayi adı"],["code","Bayi kodu"],["email","E-posta"],["contact","Yetkili"],["phone","Telefon"],["city","İl"]];
  const fields=keys.map(([key,title])=>field(key,title,{value:organization?.[key]||"",required:["name","code","email"].includes(key),type:key==="email"?"email":key==="phone"?"tel":"text"}));
  fields.push(field("active","Bayi aktif",{type:"checkbox",checked:organization?Boolean(organization.active):true,required:false}));
  details.append(makeForm(fields,"Bayiyi kaydet",async input=>{
    const response=await fetch("/api/dealer/partners"+(organization?"/"+encodeURIComponent(organization.id):""),{
      method:"POST",headers:{"Content-Type":"application/json","X-VeTNet-Scope":session.scopeId},
      body:JSON.stringify({...input,active:input.active==="on"}),
    });
    const result=await response.json();
    if (!response.ok) throw Error(result.error||"Bayi kaydedilemedi.");
    location.assign("/yonetim?partner="+encodeURIComponent(result.id));
  }));
  return details;
}

async function centerDirectoryArea(area,partner,branch,permissions) {
  const query=new URLSearchParams({partner,...(branch?{branch}:{})});
  const data=await api("center-directory?"+query);
  const org=data.organization;
  const card=el("section","",{className:"center-card"});
  card.append(el("h3",org.name),el("p",[org.code,org.city,org.active?"Aktif":"Pasif"].filter(Boolean).join(" · "),{className:"muted"}));
  if (permissions.edit) card.append(dealerEditor(await api("session"),org));
  if (permissions.edit && org.active && !branch) {
    const invite=el("details");
    invite.append(el("summary","Bayi yöneticisini davet et"),inviteCenterDealer({partnerId:org.id,phone:org.phone}));
    card.append(invite);
  }
  const branches=selectField("center-branch","Kullanıcı listesi için şube",[["","Bütün şubeler"],...data.branches.map(row=>[row.id,row.name+(row.status==="Pasif"?" · Pasif":"")])]);
  const select=branches.querySelector("select");
  select.value=branch||"";
  select.addEventListener("change",()=>location.assign("/yonetim?tab=bayiler&partner="+encodeURIComponent(partner)+(select.value?"&branch="+encodeURIComponent(select.value):"")));
  card.append(branches,group("Kullanıcılar",data.members.map(row=>[row.name||row.phone,roles[row.role],data.branches.find(item=>item.id===row.branch_id)?.name,
    {active:"Aktif",pending:"Beklemede",revoked:"Kapalı"}[row.status]].filter(Boolean).join(" · "))));
  if (permissions.finance) card.append(centerCash(partner,branch));
  area.append(card);
}

const suiteUi={uiText,uiLabel,mountLanguageSelect,view,heading,el,field,selectField,makeForm,link,status,logoutButton,reauth,dealerEditor,directory:centerDirectoryArea,session:()=>api("session"),workspacePicker};

async function centerManagement() {
  const session=await api("session");
  if (session.kind!=="center") {login();return;}
  await mountCenterSuite(suiteUi,session);
}

async function centerEnrollment() {
  const token=fragment[1];
  const data=await opsFetch("/api/ops/enroll",{token,action:"view"});
  accessHeading("Yardımcı yönetici hesabı oluştur",data.email,"Merkez hesabı aktivasyonu");
  const code=el("p",data.secret,{className:"enroll-secret"});
  view.append(el("p","Doğrulama uygulamanıza bu kurulum anahtarını ekleyin. Zamana bağlı, 6 haneli kod kullanın."),code);
  view.append(makeForm([password("password","Yeni şifre","new-password"),
    field("otp","Doğrulama uygulaması kodu",{inputMode:"numeric",pattern:"[0-9]{6}",maxLength:6})],"Hesabı etkinleştir",async input=>{
    await opsFetch("/api/ops/enroll",{...input,token,action:"complete"});
    login();status.textContent="Hesap etkinleştirildi. Yeni doğrulama koduyla giriş yapın.";
  }),status);
}
if (route==="/iletisim") {
  if (fragment[0]==="dogrula" && fragment[1]) {
    try {sessionStorage.setItem("vetnet-support-email-token",fragment[1]);} catch {}
  }
  location.replace("/clinic#bildirim-epostasi");
} else try {
  const query=new URLSearchParams();
  for (const key of ["clinic","branch"]) if (params.has(key)) query.set(key,params.get(key));
  const [identityConfig,appearance]=await Promise.all([api("config?"+query),loadAppearance()]);
  config={...identityConfig,appearance};
  if (appearance.palette) document.body.dataset.identityPalette=appearance.palette;
  if (config.clinic?.logo && !center) {
    const logo=document.querySelector(".identity-brand img");
    logo.src=config.clinic.logo;
    logo.alt=config.clinic.name;
  }
  if (route==="/app" && fragment[0]==="bildirim-epostasi" && /^[a-f0-9]{64}$/.test(fragment[1]||"")) {
    try {
      sessionStorage.setItem("vetnet-support-email-token",fragment[1]);
      const session=await api("session");
      if(session.active?.role==="dealer")location.replace("/clinic#bildirim-epostasi");
      else login();
    } catch {login();}
  }
  else if (center && fragment[0]==="davet" && fragment[1]) await centerEnrollment();
  else if (route==="/hasta-sahibi") {
    try {await portal(); ownerLegalLink();} catch(error) {if(error.status===401) login();else throw error;}
  }
  else if (fragment[1] && ["aktivasyon","yenile"].includes(fragment[0])) login("redeem");
  else if (center) {
    try { await centerManagement(); } catch(error) {if (error.status===401) login();else throw error;}
  } else if (params.has("kurum")) {
    try { await workspaceChoice(); } catch { login(); }
  } else if (!(await resumeSession())) login();
} catch(error) {
  if (["/app","/yonetim","/hasta-sahibi","/merkez-giris"].includes(route) && !document.body.classList.contains("center-suite")) {
    accessHeading("VetZimo erişimi",error.message,"Hesap erişimi");
  } else heading("VetZimo erişimi",error.message);
  view.append(link("Giriş ekranı","/app"));
}
// Açılış kartı ilk görünüm hazır olana dek gizli durur; giriş/portal geldiğinde ekran kaymadan görünür.
document.body.classList.add("id-ready");

// Hasta sahibi portalı alt alanı: kliniğin "Yasal Metinler" sayfası portalın içinde (pencerede) açılır.
async function ownerLegalLink() {
  try {
    const r=await fetch("/api/legal-link",{cache:"no-store"});
    if (!r.ok) return;
    const {url}=await r.json();
    const foot=document.querySelector("main > footer, body > footer");
    if (!foot || !/^\/yasal\/[a-z0-9]{12}$/.test(url||"") || foot.querySelector("[data-legal]")) return;
    const a=Object.assign(document.createElement("a"),{href:url,textContent:uiLabel("Yasal Metinler")});
    a.dataset.legal="1";
    a.addEventListener("click",event=>{
      event.preventDefault();
      const d=document.createElement("dialog");
      d.className="owner-legal";
      d.style.cssText="width:min(1100px,96vw);height:min(90vh,980px);padding:0;border:0;border-radius:18px;overflow:hidden";
      const close=Object.assign(document.createElement("button"),{type:"button",textContent:"✕",ariaLabel:uiLabel("Kapat")});
      close.style.cssText="position:absolute;top:10px;right:10px;width:38px;height:38px;border-radius:50%;border:0;background:rgba(15,23,42,.75);color:#fff;cursor:pointer;z-index:1";
      const frame=Object.assign(document.createElement("iframe"),{src:url+"?panel=1",title:uiLabel("Yasal Metinler")});
      frame.style.cssText="width:100%;height:100%;border:0;display:block";
      close.addEventListener("click",()=>d.close());
      d.addEventListener("close",()=>d.remove());
      d.append(close,frame);document.body.append(d);d.showModal();
    });
    foot.append(" · ",a);
  } catch {}
}

// Dijital onam: klinik tarafından gönderilen formlar. Bekleyenler genel bakışta öne çıkar, imza bu sayfada atılır.
async function mountOwnerConsents({overview,panel,show,names,scope,ownerName}) {
  const request=async(url,body)=>{
    const response=await fetch(url,body?{method:"POST",headers:{"Content-Type":"application/json","X-VeTNeT-Scope":scope},body:JSON.stringify(body)}:{});
    const data=await response.json().catch(()=>({}));
    if (!response.ok) throw Object.assign(Error(data.error||uiLabel("İşlem tamamlanamadı.")),{status:response.status});
    return data;
  };
  let items;
  try { items=(await request("/api/consents")).items||[]; } catch { return; }
  if (!items.length) return;
  const section=el("section","",{className:"identity-card owner-consents"});
  const alert=el("section","",{className:"owner-consent-alert",role:"status"});
  const fmt=t=>t?new Intl.DateTimeFormat(uiLanguage,{dateStyle:"medium",timeStyle:"short"}).format(new Date(t*1000)):"";
  const open=async item=>{
    try {
      const full=await request("/api/consents?id="+encodeURIComponent(item.id));
      if (full.status==="pending") {
        const done=await openSignDialog({consent:full,tr:uiLabel,defaultName:ownerName||"",subtitle:names.get(full.patient)||"",
          submit:payload=>request("/api/consents",{action:"decide",id:full.id,...payload})});
        if (done) { Object.assign(item,done); draw(); }
      } else openConsentViewer({consent:full,tr:uiLabel,meta:{patient:names.get(full.patient)||"",owner:ownerName||""}});
    } catch (error) { alert.textContent=error.message; }
  };
  function draw() {
    const pending=items.filter(i=>i.status==="pending");
    alert.replaceChildren();
    alert.hidden=!pending.length;
    if (pending.length) {
      alert.append(el("strong",uiLabel("İmzanızı bekleyen onam formu var")+" ("+pending.length+")"));
      const go=el("button",uiLabel("Formu oku ve imzala"),{type:"button"});
      go.addEventListener("click",()=>{show("consents");open(pending[0]);});
      alert.append(go);
    }
    const list=el("ul","",{className:"owner-consent-list"});
    for (const item of items) {
      const row=el("li","",{className:"owner-consent"});
      row.dataset.status=item.status;
      const text=el("div");
      const title=el("strong",item.title);
      title.setAttribute("data-ui-preserve","");
      text.append(title,el("span",[names.get(item.patient),uiLabel(consentStatus[item.status]||item.status),fmt(item.decidedAt||item.createdAt)].filter(Boolean).join(" · ")));
      const action=el("button",uiLabel(item.status==="pending"?"Oku ve imzala":"Görüntüle"),{type:"button",className:item.status==="pending"?"":"secondary"});
      action.addEventListener("click",()=>open(item));
      row.append(text,action);
      list.append(row);
    }
    section.replaceChildren(el("h2",uiLabel("Onam formlarım")),el("p",uiLabel("Kliniğinizin hazırladığı onam formlarını okuyup elektronik olarak imzalayabilirsiniz."),{className:"muted"}),list);
  }
  draw();
  overview.prepend(alert);
  panel("consents","Onam formları").append(section);
  const wanted=new URLSearchParams(location.search).get("onam");
  const target=items.find(i=>i.id===wanted);
  if (target) { show("consents"); open(target); }
}

// Bakım koçu: kronik takip planındaki değerleri hasta sahibi girer; sınır dışı değer kliniğe uyarı olarak gider.
// Acil QR kartı: kayıp/acil durumda hayvanın alerji, kronik hastalık, ilaç ve iletişim bilgisini gösteren salt okunur bağlantı.
async function mountEmergencyCards({panel,pets,scope}) {
  const request=async body=>{
    const response=await fetch("/api/emergency-card"+(body?"":"?patient="+encodeURIComponent(pets[0].id)),body?{method:"POST",headers:{"Content-Type":"application/json","X-VeTNeT-Scope":scope},body:JSON.stringify(body)}:{});
    const data=await response.json().catch(()=>({}));
    if (!response.ok) throw Object.assign(Error(data.error||uiLabel("İşlem tamamlanamadı.")),{status:response.status});
    return data;
  };
  try { await request(); } catch (error) { if (error.status===403) return; }
  const section=el("section","",{className:"identity-card owner-sos"});
  section.append(el("h2",uiLabel("Acil durum QR kartı")),el("p",uiLabel("Hayvanınız kaybolursa veya başka bir klinikte acil müdahale gerekirse, QR kodu okutan kişi alerjileri, kronik hastalıkları, son ilaçları ve iletişim bilgilerini görür. Kartı istediğiniz zaman iptal edebilirsiniz."),{className:"muted"}));
  let qrSvg=null;
  for (const pet of pets) {
    const card=el("article","",{className:"owner-sos-pet"});
    const body=el("div","",{className:"owner-sos-body"});
    const draw=async data=>{
      body.replaceChildren();
      if (!data.active) {
        const label=el("label","",{className:"owner-sos-check"});const box=el("input","",{type:"checkbox",checked:true});label.append(box,document.createTextNode(" "+uiLabel("Adımı ve telefonumu kartta göster")));
        const make=el("button",uiLabel("Kart oluştur"),{type:"button",className:"button primary small"});
        make.addEventListener("click",()=>run({action:"create",patient:pet.id,showOwner:box.checked}));
        body.append(label,make);return;
      }
      if (!qrSvg) { try { qrSvg=(await import("./qr.js?v=1")).qrSvg; } catch { qrSvg=()=>""; } }
      const qr=el("div","",{className:"owner-sos-qr"});qr.innerHTML=qrSvg(data.url,{size:160,margin:2,label:uiLabel("Acil durum kartı")});
      const link=el("input","",{readOnly:true,value:data.url,className:"owner-sos-url"});link.setAttribute("aria-label",uiLabel("Kart bağlantısı"));
      const copy=el("button",uiLabel("Kopyala"),{type:"button",className:"button small"});
      copy.addEventListener("click",async()=>{try{await navigator.clipboard.writeText(data.url);copy.textContent=uiLabel("Kopyalandı");}catch{link.select();}});
      const open=el("a",uiLabel("Kartı aç"),{href:data.url,target:"_blank",rel:"noopener",className:"button small ghost"});
      const revoke=el("button",uiLabel("Kartı iptal et"),{type:"button",className:"button small danger"});
      revoke.addEventListener("click",()=>{if(!revoke.dataset.sure){revoke.dataset.sure="1";revoke.textContent=uiLabel("İptali onayla");return;}run({action:"revoke",patient:pet.id});});
      const acts=el("div","",{className:"owner-sos-acts"});acts.append(copy,open,revoke);
      body.append(qr,el("div","",{className:"owner-sos-side"}));body.lastChild.append(link,acts,el("small",uiLabel("Görüntülenme")+": "+data.views,{className:"muted"}));
    };
    const run=async payload=>{body.setAttribute("aria-busy","true");try{await draw(await request(payload));}catch(error){body.replaceChildren(el("p",error.message,{className:"form-error"}));}finally{body.removeAttribute("aria-busy");}};
    const show=el("button",uiLabel("Kartı göster"),{type:"button",className:"button small"});
    show.addEventListener("click",async()=>{show.remove();body.textContent=uiLabel("Yükleniyor…");try{const r=await fetch("/api/emergency-card?patient="+encodeURIComponent(pet.id));const d=await r.json().catch(()=>({}));if(!r.ok)throw Error(d.error||uiLabel("İşlem tamamlanamadı."));await draw(d);}catch(error){body.replaceChildren(el("p",error.message,{className:"form-error"}));}});
    card.append(el("h3",pet.name||""),show,body);section.append(card);
  }
  panel("health","Sağlık kayıtları").append(section);
}

async function mountCareCoach({panel,scope}) {
  const request=async body=>{
    const response=await fetch("/api/care-coach",body?{method:"POST",headers:{"Content-Type":"application/json","X-VeTNeT-Scope":scope},body:JSON.stringify(body)}:{});
    const data=await response.json().catch(()=>({}));
    if (!response.ok) throw Error(data.error||uiLabel("İşlem tamamlanamadı."));
    return data;
  };
  let plans;
  try { plans=(await request()).plans||[]; } catch { return; }
  if (!plans.length) return;
  const section=el("section","",{className:"identity-card care-coach"});
  section.append(el("h2",uiLabel("Bakım koçu")),el("p",uiLabel("Hekiminizin istediği değerleri buraya girin. Sınır dışı bir değer klinik ekibine hemen iletilir. Acil bir durumda beklemeden kliniği arayın."),{className:"muted"}));
  const fmt=t=>new Intl.DateTimeFormat(uiLanguage,{dateStyle:"medium",timeStyle:"short"}).format(new Date(t*1000));
  const render=()=>{
    section.querySelectorAll(".care-plan").forEach(node=>node.remove());
    for (const plan of plans) {
      const card=el("article","",{className:"care-plan"});
      card.append(el("h3",[plan.patientName,plan.title].filter(Boolean).join(" · ")));
      if (plan.ownerNote) card.append(el("p",plan.ownerNote,{className:"care-tip"}));
      const last={};
      for (const log of plan.logs.slice().reverse()) for (const [key,value] of Object.entries(log.values||{})) { last[key]=last[key]||[]; last[key].push(Number(value)); }
      const grid=el("div","",{className:"care-params"});
      const form=el("form","",{className:"care-form"});
      for (const param of plan.params) {
        const values=last[param.key]||[];
        const now=values.at(-1), before=values.at(-2);
        const out=param.max!=null&&now>param.max||param.min!=null&&now<param.min;
        const box=el("div","",{className:"care-param"+(out?" is-out":"")});
        box.append(el("span",param.label),el("strong",now==null?"—":String(now)+(param.unit&&!/^\d-\d+$/.test(param.unit)?" "+param.unit:"")));
        if (before!=null&&now!=null&&now!==before) box.append(el("small",(now>before?"↑ ":"↓ ")+uiLabel("önceki")+" "+before));
        const range=[param.min!=null?"≥ "+param.min:"",param.max!=null?"≤ "+param.max:""].filter(Boolean).join(" · ");
        if (range) box.append(el("small",uiLabel("Hedef")+": "+range));
        grid.append(box);
        const label=el("label","",{className:"care-input"});
        const input=el("input","",{type:"number",step:"any",inputMode:"decimal",name:param.key});
        label.append(el("span",param.label+(param.unit&&!/^\d+-\d+$/.test(param.unit)?" ("+param.unit+")":"")),input);
        form.append(label);
        if (param.key==="rr"||/nefes\/dk/.test(param.unit||"")) import("./breath-counter.js?v=1").then(({attachBreathButton})=>attachBreathButton(input,{pet:plan.patientName||""})).catch(()=>{/* sayaç yüklenemezse elle girilir */});
      }
      const note=el("textarea","",{name:"note",rows:2,maxLength:1000});
      const noteLabel=el("label","",{className:"care-input care-note"});noteLabel.append(el("span",uiLabel("Not (isteğe bağlı)")),note);
      const status=el("p","",{role:"status",className:"care-status"});
      const button=el("button",uiLabel("Kaydet ve kliniğe ilet"),{type:"submit"});
      form.append(noteLabel,button,status);
      form.addEventListener("submit",async event=>{
        event.preventDefault();button.disabled=true;status.textContent="";
        const values={};for (const param of plan.params){const v=form.elements[param.key].value.trim();if(v!=="")values[param.key]=v;}
        try {
          const result=await request({plan:plan.id,values,note:note.value});
          status.textContent=result.flags?.length?uiLabel("Kaydedildi. Sınır dışı değer klinik ekibine iletildi")+": "+result.flags.join(" · "):uiLabel("Kaydedildi, teşekkürler.");
          status.className="care-status "+(result.flags?.length?"is-warn":"is-ok");
          plans=(await request()).plans||plans;setTimeout(render,1600);
        } catch(error){status.textContent=error.message;status.className="care-status is-warn";}
        finally{button.disabled=false;}
      });
      card.append(grid,form);
      if (plan.logs.length) {
        const history=el("details");history.append(el("summary",uiLabel("Son kayıtlar")+" ("+plan.logs.length+")"));
        const list=el("ul");
        for (const log of plan.logs.slice(0,10)) list.append(el("li",fmt(log.at)+" · "+(log.source==="owner"?uiLabel("Siz"):uiLabel("Klinik"))+" · "+plan.params.filter(p=>log.values[p.key]!=null).map(p=>p.label+": "+log.values[p.key]).join(", ")+(log.note?" · "+log.note:"")));
        history.append(list);card.append(history);
      }
      section.append(card);
    }
  };
  render();
  panel("health","Sağlık kayıtları").prepend(section);
}
