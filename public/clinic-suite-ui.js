import {clinicFetch} from "./access.js?v=20261127-r66";
import {mountClinicAccounts} from "./clinic-accounts-ui.js?v=r82";
import {mountTemplates} from "./clinic-tools-ui.js?v=3";
import {mountCreditShop} from "./center-shop.js?v=14";
import {opsFetch} from "./center-ops.js";
import {mountReleaseHistory} from "./release-history.js?v=2";

function el(tag,text="",properties={}) {
  const node=document.createElement(tag);
  node.textContent=text;
  Object.assign(node,properties);
  return node;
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
  const toggle=el("button","Göster",{type:"button",className:"secondary"});
  toggle.addEventListener("click",()=>{
    input.type=input.type==="password"?"text":"password";
    toggle.textContent=input.type==="password"?"Göster":"Gizle";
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


function workspaceUi(root) {
  const view=el("div","",{className:"suite-content"});
  const status=el("p","",{className:"suite-status",role:"status"});
  root.replaceChildren(status,view);
  function heading(title,description="") {
    const header=el("header","",{className:"suite-heading"});
    header.append(el("div","KLİNİK ÇALIŞMA ALANI",{className:"eyebrow"}),el("h1",title));
    if (description) header.append(el("p",description));
    view.replaceChildren(header);
  }
  async function api(path,body) {
    const response=await clinicFetch("/api/identity/"+path,body===undefined?{}:{
      method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(body),
    });
    const result=await response.json();
    if (!response.ok) throw Error(result.error||"İşlem tamamlanamadı.");
    return result;
  }
  function makeForm(fields,text,action) {
    const form=el("form","",{className:"suite-form"});
    const submit=formButton(text);
    submit.className="button primary";
    const errorLine=el("p","",{className:"suite-form-error",role:"alert"});
    form.append(...fields,submit,errorLine);
    form.addEventListener("submit",async event=>{
      event.preventDefault();
      if (submit.disabled) return;
      errorLine.textContent="";
      status.textContent="";
      submit.disabled=true;
      try {await action(Object.fromEntries(new FormData(form)),form);}
      catch(error) {errorLine.textContent=error.message;}
      finally {submit.disabled=false;}
    });
    return form;
  }
  function reauth(preview) {
    if (preview) return el("p","Test hesabı · Kimlik doğrulaması etkin",{className:"suite-muted"});
    const details=el("details","",{className:"suite-reauth"});
    const input=password("password","Mevcut şifre");
    details.append(el("summary","Kimliği yeniden doğrula"),makeForm([input],"Doğrula",async(values,form)=>{
      await api("reauth",values);
      form.reset();
      details.open=false;
      status.textContent="Kimliğiniz doğrulandı. Hassas işlemler beş dakika boyunca kullanılabilir.";
    }));
    return details;
  }
  return {view,heading,el,field,selectField,makeForm,link,status,api,reauth};
}

export async function mountClinicSuite(root,page,{id,ref,branch,preview,scope}) {
  const ui=workspaceUi(root);
  const {view,heading,status,api,reauth,makeForm}=ui;
  status.textContent="Yükleniyor…";
  const loading=status.firstChild;
  try {
    if (page==="personel-plani") {
      const {mountStaffPlan}=await import("./staff-plan.js?v=r69");
      await mountStaffPlan(ui,scope);
    } else if (page==="cikti-sablonlari") {
      const params=new URLSearchParams();
      if (["patient","client","vaccine","sale","exam","stay","surgery","purchase"].includes(id) && ref) params.set(id,ref);
      await mountTemplates(ui,params,{branch,preview,scope});
    } else if (page==="hesaplayicilar") {
      const {mountCalculators}=await import("./clinic-calculators.js?v=1");
      mountCalculators(ui,{weight:id==="kilo"&&/^[0-9]+([.,][0-9]+)?$/.test(ref||"")?ref:""});
    } else if (page==="merkezi-hesaplar") {
      await mountClinicAccounts(ui,new URLSearchParams(ref&&id==="musteri"?{customer:ref}:{}));
    } else if (page==="kredi-magazasi") await mountCreditShop(ui,{section:id});
    else if (page==="son-degisiklikler") {
      heading("Son Değişiklikler","VetZimo sürüm notları ve paket güncellemeleri");
      const target=el("section");
      view.append(target);
      await mountReleaseHistory(target);
    } else if (page==="bildirim-epostasi") {
      let token=id||"";
      try {token=token||sessionStorage.getItem("vetnet-support-email-token")||"";} catch {}
      if (token) {
        try {
          await opsFetch("/api/ops/contact/verify",{token},scope);
          status.textContent="Bildirim e-postası doğrulandı.";
        } catch(error) {
          status.textContent=error.message;
        } finally {
          if(id)history.replaceState(null,"","#bildirim-epostasi");
          try {sessionStorage.removeItem("vetnet-support-email-token");} catch {}
        }
      }
      const contact=await opsFetch("/api/ops/contact");
      heading("E-posta ayarları","Bildirim adresinizi doğrulayın; hangi e-postaların anında, günlük özet olarak veya hiç gelmeyeceğini seçin.");
      view.append(reauth(preview));
      if(contact.smtpEnabled===false)view.append(el("p","Doğrulama bağlantısı için merkez yönetiminde SMTP bağlantısını etkinleştirin.",{className:"suite-muted"}));
      if (contact.email) view.append(el("p","Doğrulanmış adres · "+contact.email));
      if (contact.pending_email) view.append(el("p","Doğrulama bekleniyor · "+contact.pending_email,{className:"suite-muted"}));
      view.append(makeForm([field("email","E-posta adresi",{type:"email",maxLength:254})],"Doğrulama bağlantısını gönder",async input=>{
        const result=await opsFetch("/api/ops/contact",input,scope);
        status.textContent=result.status==="accepted"?"Doğrulama bağlantısı e-postaya gönderildi.":"E-posta gönderilemedi. Sağlayıcı ayarını kontrol edin.";
      }));
      // E-posta ayarları: hangi klinik e-postalarının anında / günlük özet / hiç gelmeyeceği (yalnız bayi yöneticisi).
      const prefsTarget=el("section","",{className:"suite-mail-prefs"});
      prefsTarget.style.marginTop="22px";
      view.append(prefsTarget);
      try {
        const {mountMailPrefs}=await import("./mail-prefs-ui.js?v=1");
        await mountMailPrefs(prefsTarget,opsFetch,scope);
      } catch(error) {
        prefsTarget.append(el("p",error.message,{className:"suite-muted"}));
      }
    } else if (page==="kurum-sec") {
      // Birden çok klinikte hesabı olan: tüm klinikler listelenir; her klinikte o kliniğin verdiği yetkilerle çalışılır.
      const session=await api("session");
      heading("Klinik değiştir","Hesabınızın bağlı olduğu klinikler. Her klinikte size verilen yetkilerle çalışırsınız.");
      if (!document.getElementById("ws-style")) document.head.append(el("style",`.ws-list{display:grid;gap:10px;max-width:640px}.ws-item{display:grid;grid-template-columns:auto 1fr auto;gap:4px 12px;align-items:center;text-align:left;width:100%;padding:12px 14px;border:1px solid var(--line,#d9e1ea);border-radius:14px;background:var(--surface,#fff);color:inherit;font:inherit;cursor:pointer}.ws-item:hover:not(:disabled){border-color:var(--accent,#0f9f6e)}.ws-item[aria-current="true"]{border-color:var(--accent,#0f9f6e);cursor:default}.ws-mark{grid-row:span 2;width:40px;height:40px;border-radius:12px;display:grid;place-items:center;font-weight:700;background:rgba(15,159,110,.12);color:var(--accent,#0f7a56)}.ws-name{font-weight:700;min-width:0;overflow-wrap:anywhere}.ws-sub{grid-column:2;font-size:.86rem;opacity:.75}.ws-badge{grid-row:span 2;font-size:.74rem;font-weight:600;padding:3px 9px;border-radius:999px;background:#dcfce7;color:#166534;white-space:nowrap}.ws-default{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border-radius:12px;background:rgba(15,159,110,.07);font-size:.92rem;max-width:640px;margin-top:12px}.ws-default input{margin-top:3px;width:18px;height:18px;flex:none}.ws-default small{display:block;opacity:.75;margin-top:2px}.ws-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:10px}`,{id:"ws-style"}));
      const roleNames={dealer:"Bayi yöneticisi",branch:"Şube yöneticisi",staff:"Personel",customer:"Hasta sahibi"};
      const list=el("div","",{className:"ws-list"});
      const remember=el("input","",{type:"checkbox",checked:!!session.defaultId});
      const rememberLabel=el("label","",{className:"ws-default"});
      const rememberText=el("span","Seçtiğim kliniği varsayılan yap");
      rememberText.append(el("small","Girişte sormadan bu kliniğin paneli açılır."));
      rememberLabel.append(remember,rememberText);
      const go=async(member,body)=>{
        await api("select",body);
        if (member.id===session.scopeId) { status.textContent=body.default?"Varsayılan klinik kaydedildi.":"Varsayılan klinik kaldırıldı; girişte klinik seçme ekranı açılır."; return false; }
        let hash="";
        try {if(sessionStorage.getItem("vetnet-support-email-token"))hash="#bildirim-epostasi";} catch {}
        location.assign(member.role==="customer"?"/hasta-sahibi":location.pathname+hash);
        return true;
      };
      for (const member of session.members) {
        const current=member.id===session.scopeId;
        const button=el("button","",{type:"button",className:"ws-item"});
        const initials=(member.partner||"?").trim().split(/\s+/).slice(0,2).map(w=>w[0]).join("").toLocaleUpperCase("tr-TR");
        const name=el("span",member.partner,{className:"ws-name"}); name.setAttribute("data-ui-preserve","");
        button.append(el("span",initials,{className:"ws-mark"}),name);
        const badges=[member.id===session.defaultId?"Varsayılan":"",current?"Şu an açık":""].filter(Boolean).join(" · ");
        if (badges) button.append(el("span",badges,{className:"ws-badge"}));
        button.append(el("span",[member.branch,roleNames[member.role]||member.role].filter(Boolean).join(" · "),{className:"ws-sub"}));
        if (current) { button.setAttribute("aria-current","true"); button.disabled=true; }
        button.addEventListener("click",async()=>{
          list.querySelectorAll("button").forEach(b=>b.disabled=true);
          try {
            const body={membershipId:member.id};
            if (remember.checked) body.default=true; else if (session.defaultId) body.default=false;
            await go(member,body);
          } catch(error) {status.textContent=error.message;list.querySelectorAll("button").forEach(b=>b.disabled=b.getAttribute("aria-current")==="true");}
        });
        list.append(button);
      }
      view.append(list);
      if (session.members.length>1) {
        // Şu an açık kliniği varsayılan yapmak/kaldırmak için ayrıca klinik değiştirmek gerekmez.
        const save=el("button","Bu tercihi kaydet",{type:"button",className:"button"});
        save.addEventListener("click",async()=>{
          save.disabled=true;
          const me=session.members.find(m=>m.id===session.scopeId);
          try { if (me) { await go(me,{membershipId:me.id,default:remember.checked}); session.defaultId=remember.checked?me.id:null; } }
          catch(error){status.textContent=error.message;}
          save.disabled=false;
        });
        const acts=el("div","",{className:"ws-actions"}); acts.append(save);
        view.append(rememberLabel,el("p","İşaretleyip başka bir kliniğe tıklarsanız o klinik varsayılan olur. \"Bu tercihi kaydet\" şu an açık kliniği varsayılan yapar (işaret kaldırılırsa varsayılan silinir).",{className:"suite-muted"}),acts);
      }
    }
    if (status.firstChild===loading) status.textContent="";
  } catch(error) {status.textContent=error.message;}
}
