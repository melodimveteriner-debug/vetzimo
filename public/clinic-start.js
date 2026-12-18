// Açılış koruması: panel 25 sn içinde çizilmezse "yükleniyor"da beklemek yerine sebep ve "Tekrar dene" gösterilir.
const startErrors=[];
addEventListener("error",e=>startErrors.push(e.message||String(e.error||"")));
addEventListener("unhandledrejection",e=>startErrors.push(e.reason?.message||String(e.reason||"")));
const showStartError=(text)=>{
  const main=document.getElementById("main");
  if(!main)return;
  const message=document.createElement("p");
  message.setAttribute("role","alert");
  message.textContent=text;
  const detail=document.createElement("small");
  detail.textContent=startErrors.filter(Boolean).slice(-3).join(" · ");
  const retry=document.createElement("button");
  retry.type="button";
  retry.className="button primary";
  retry.textContent="Tekrar dene";
  retry.addEventListener("click",()=>location.reload());
  main.replaceChildren(message,detail,retry);
};
try {
  await import("./app.js?v=20261218-r382");
  setTimeout(()=>{
    const main=document.getElementById("main");
    if(main&&/Klinik paneli yükleniyor/.test(main.textContent||"")&&!document.querySelector("#nav .nav-item"))showStartError("Klinik paneli açılamadı. Sayfayı yenileyerek tekrar deneyin.");
  },25000);
  // Süre bitimi ve demo işleri: panel açıldıktan sonra, beklemeden (saatte en fazla bir kez çalışır).
  setTimeout(()=>{fetch("/api/lifecycle-tick",{method:"POST",keepalive:true,credentials:"same-origin"}).catch(()=>{});},8000);
} catch (error) {
  console.error("Klinik paneli başlatılamadı.",error);
  startErrors.push(error?.message||String(error));
  showStartError("Klinik paneli başlatılamadı. Sayfayı yenileyerek tekrar deneyin.");
}
// Kesilen tablo hücresinin tamamı üzerine gelince görünsün (yazı yan sütuna binmez, ipucu olarak okunur).
addEventListener("mouseover",e=>{const td=e.target instanceof Element?e.target.closest("td"):null;if(td&&!td.title&&td.scrollWidth>td.clientWidth+1)td.title=td.textContent.replace(/\s+/g," ").trim()},{passive:true});
