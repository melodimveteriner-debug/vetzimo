import {interfaceLabels} from "./ui-labels.js?v=20261123-r64";

const languages=new Set(["en","es","de","ja","fr","pt","ru","it","nl","ko","id","zh","fa"]);
const selected=document.querySelector('meta[name="vetzimo-language"]')?.content;
const attributes=["aria-label","placeholder","title","alt","data-label"];
const preserve="script,style,textarea,code,pre,noscript,iframe,[contenteditable],.vetzimo-language,[data-ui-preserve]";
// Metin kutularının içeriği korunur, yalnız yer tutucu ve etiket öznitelikleri çevrilir.
const fields="textarea,iframe,[contenteditable]";
const clean=value=>value.trim().replace(/\s+/gu," ");

if (languages.has(selected)) {
  start(selected).catch(()=>{ /* A missing catalog leaves the original page usable. */ });
}

async function start(language) {
  // Sürüm sunucunun eklediği preload bağlantısından okunur (dosyalar bir yıl önbellekte; sabit sürüm yeni çevirileri gizler).
  const preload=document.querySelector('link[rel="preload"][href^="/ui-copy/'+language+'.json"]')?.getAttribute("href");
  const response=await fetch(preload||"/ui-copy/"+language+".json?v=r334",{credentials:"same-origin"});
  if (!response.ok) return;
  const published=await response.json();
  const labels=new Map(Object.entries(published));
  for (const [source,text] of Object.entries(interfaceLabels(language))) labels.set(source,text);
  const translated=new WeakMap(), translatedAttrs=new WeakMap();
  const claimed=new Set(labels.values());
  // Kalıplar: "{0} alt menüsü" gibi yer tutuculu anahtarlar değişen metinleri de çevirir.
  const escape=text=>text.replace(/[.*+?^${}()|[\]\\]/g,"\\$&");
  const patterns=[...labels.keys()].filter(key=>/\{\d\}/.test(key)).map(key=>({
    re:new RegExp("^"+escape(key).replace(/\\\{(\d)\\\}/g,"(?<p$1>.+?)")+"$","u"),
    text:labels.get(key),literal:key.replace(/\{\d\}/g,"").length,dotted:key.includes(" · "),counted:/^(?:\p{L}+ \{0\}|\{0\} \p{L}+)$/u.test(key),
  })).sort((a,b)=>b.literal-a.literal);
  const derived=new Map();
  const lookup=(key,depth=0)=>{
    const exact=labels.get(key);
    if (exact) return exact;
    // Çok uzun metinler (ör. bütün bir liste) kalıplarla çevrilmez: kalıp eşleştirmesi uzunlukla katlanarak yavaşlar.
    if (depth>3 || key.length>600 || !/\p{L}/u.test(key)) return null;
    if (derived.has(key)) return derived.get(key);
    const viaPatterns=list=>{
      for (const {re,text,counted} of list) {
        const match=key.match(re);
        if (!match) continue;
        // Çevrilemeyen küçük harfli bir parça cümlenin devamıdır; "Randevu {0}" gibi kısa kalıp ona uygulanmaz.
        let loose=false;
        const out=text.replace(/\{(\d)\}/g,(_,i)=>{
          const part=match.groups["p"+i] ?? "", done=lookup(part,depth+1);
          if (!done && /^\p{Ll}/u.test(part) && /\p{L}{3}/u.test(part)) loose=true;
          // "Aşı {0}" ve "{0} satış" gibi tek kelimelik kalıplar, sayı ya da çevrilebilen bir değer bekler.
          if (!done && counted && !/\p{Nd}/u.test(part)) loose=true;
          return done ?? part;
        });
        if (!loose) return out;
      }
      return null;
    };
    const joined=key.includes(" · ");
    let result=joined?viaPatterns(patterns.filter(item=>item.dotted)):null;
    // "Randevu silme · Görüntüleme" gibi birleşik metinler parça parça çevrilir.
    if (!result && joined) {
      const parts=key.split(" · "), out=parts.map(part=>lookup(part,depth+1) ?? part);
      if (out.some((part,i)=>part!==parts[i])) result=out.join(" · ");
    }
    if (!result) result=viaPatterns(joined?patterns.filter(item=>!item.dotted):patterns);
    // "İyi geceler," · "Tümünü göster →" · "İmza bekliyor (3)": ayraç, ok ve sayılar metnin dışında tutulup çekirdek çevrilir.
    if (!result) {
      const head=key.match(/^(?:[\s·•●○→←:,;–—+\-\uFE0F]|\p{Extended_Pictographic}|\p{Nd}+)+/u)?.[0] ?? "", tail=key.slice(head.length).match(/(?:\s*(?:[·•→←:,;.!?…–—\-]|\(\p{Nd}+\)|\p{Nd}+))+\s*$/u)?.[0] ?? "";
      const core=key.slice(head.length,key.length-tail.length);
      if ((head || tail) && /\p{L}/u.test(core)) { const done=lookup(core,depth+1); if (done) result=head+done+tail; }
    }
    // "Günlük su tüketimi (ml)": birimli etiketlerde ad ve parantez içi ayrı çevrilir.
    if (!result) {
      const unit=key.match(/^(.*\p{L}.*?)\s*\(([^()]{1,24})\)$/u);
      if (unit) { const name=lookup(unit[1],depth+1); if (name) result=name+" ("+(lookup(unit[2],depth+1) ?? unit[2])+")"; }
    }
    derived.set(key,result);
    return result;
  };
  const local=value=>{
    const key=clean(value);
    if (claimed.has(key) && !Object.hasOwn(published,key)) return value;
    const text=lookup(key);
    if (!text || text===key) return value;
    return value.replace(/\S(?:[\s\S]*\S)?/u,()=>text);
  };
  function element(node) {
    const previous=translatedAttrs.get(node) ?? new Map();
    for (const name of attributes) {
      const source=node.getAttribute(name);
      if (!source || previous.get(name)===source) continue;
      const text=local(source);
      if (source!==text) {
        previous.set(name,text);
        translatedAttrs.set(node,previous);
        node.setAttribute(name,text);
      }
    }
  }
  // Bağlantı/kalın içeren cümle bütün çevrilir: "Evet. <0>Abonelik</0>ndan …" (dillerde sözcük sırası farklıdır).
  // innerHTML kullanılmaz; çeviri yalnız metin + özgün satır içi öğelerin kopyalarıyla kurulur.
  const inline=/^(?:A|B|STRONG|EM|I|U|CODE|KBD|MARK|SMALL|SPAN)$/, richDone=new WeakSet();
  function rich(node) {
    if (richDone.has(node)) return true;
    const kids=[...node.childNodes];
    if (kids.length<2 || !kids.some(k=>k.nodeType===Node.ELEMENT_NODE) || !kids.some(k=>k.nodeType===Node.TEXT_NODE && /\p{L}/u.test(k.nodeValue))) return false;
    const parts=[]; let key="", n=0;
    for (const k of kids) {
      if (k.nodeType===Node.TEXT_NODE) { key+=k.nodeValue; continue; }
      if (k.nodeType!==Node.ELEMENT_NODE || !inline.test(k.tagName) || k.firstElementChild || k.matches(preserve)) return false;
      key+="<"+n+">"+k.textContent+"</"+n+">"; parts.push(k); n++;
    }
    key=clean(key);
    const text=labels.get(key);
    if (!text || text===key) return false;
    const out=document.createDocumentFragment(), re=/<(\d+)>([\s\S]*?)<\/\1>/g; let at=0, m;
    while ((m=re.exec(text))) {
      if (m.index>at) out.append(text.slice(at,m.index));
      const src=parts[+m[1]]; if (!src) return false;
      const copy=src.cloneNode(false); copy.textContent=m[2]; out.append(copy); at=re.lastIndex;
    }
    if (at<text.length) out.append(text.slice(at));
    richDone.add(node);
    // Baştaki/sondaki boşluk korunur (satır içi akış bozulmasın).
    const lead=/^\s/.test(kids[0].nodeValue ?? "")?" ":"", trail=/\s$/.test(kids.at(-1).nodeValue ?? "")?" ":"";
    node.replaceChildren(lead, out, trail);
    if (!node.hasAttribute("lang")) node.lang=language;
    return true;
  }
  function translate(node) {
    if (node.nodeType===Node.TEXT_NODE) {
      const parent=node.parentElement;
      if (!parent || translated.get(node)===node.nodeValue) return;
      const value=local(node.nodeValue);
      if (value!==node.nodeValue) {
        // Keep the original value when a native option has only display text.
        if (parent instanceof HTMLOptionElement && !parent.hasAttribute("value")) parent.value=parent.value;
        translated.set(node,value);
        node.nodeValue=value;
        if (parent.childNodes.length===1 && !parent.hasAttribute("lang") && /^(?:P|H[1-6]|TH|TD|LI|LABEL|SUMMARY|SPAN|BUTTON|STRONG|SMALL|A)$/.test(parent.tagName)) {
          parent.lang=language;
          if (language==="fa" && !parent.hasAttribute("dir")) parent.dir="auto";
        }
      }
    } else if (node.nodeType===Node.ELEMENT_NODE) element(node);
  }
  function walk(node) {
    const root=node.nodeType===Node.ELEMENT_NODE?node:node.parentElement;
    if (!root) return;
    if (root.closest(preserve)) {
      if (node.nodeType===Node.ELEMENT_NODE && node.matches(fields) && !node.parentElement?.closest(preserve)) element(node);
      return;
    }
    if (node.nodeType===Node.ELEMENT_NODE && rich(node)) { element(node); return; }
    if (node.parentElement && richDone.has(node.parentElement)) return;
    translate(node);
    if (node.nodeType!==Node.ELEMENT_NODE) return;
    const walker=document.createTreeWalker(node,NodeFilter.SHOW_ELEMENT|NodeFilter.SHOW_TEXT,{
      acceptNode:item=>{
        if (item.nodeType===Node.ELEMENT_NODE && rich(item)) { element(item); return NodeFilter.FILTER_REJECT; }
        if (item.nodeType!==Node.ELEMENT_NODE || !item.matches(preserve)) return NodeFilter.FILTER_ACCEPT;
        if (item.matches(fields)) element(item);
        return NodeFilter.FILTER_REJECT;
      },
    });
    while(walker.nextNode()) translate(walker.currentNode);
  }
  document.title=local(document.title);
  walk(document.body);
  document.documentElement.dataset.vetzimoCopy=language;
  // Kodla üretilen düz metinler (ör. metin kutusuna eklenen yorum) için.
  globalThis.vetzimoTranslate=text=>typeof text==="string"&&text?local(text):text;
  new MutationObserver(mutations=>{
    const pending=new Set();
    for (const mutation of mutations) {
      if (mutation.type==="characterData" || mutation.type==="attributes") pending.add(mutation.target);
      else for (const added of mutation.addedNodes) pending.add(added);
    }
    for (const changed of pending) if (changed.isConnected) walk(changed);
  }).observe(document.body,{childList:true,characterData:true,subtree:true,attributes:true,attributeFilter:attributes});
}
// Çizim içindeki metinler (data-fit = en fazla genişlik, SVG birimi) uzun dillerde kutudan taşmasın:
// önce yazı küçültülür (en çok %25), yine sığmazsa harf aralığıyla birlikte sıkıştırılır.
{
  const fit=()=>document.querySelectorAll("svg text[data-fit]").forEach(text=>{
    const max=Number(text.dataset.fit);
    if (!max || !text.getBBox) return;
    text.removeAttribute("textLength");
    text.removeAttribute("lengthAdjust");
    const base=Number(text.dataset.fitSize||text.getAttribute("font-size"))||0;
    if (base) { text.dataset.fitSize=String(base); text.setAttribute("font-size",String(base)); }
    let width=0;
    try { width=text.getBBox().width; } catch { return; }
    if (!width || width<=max) return;
    if (base) {
      const size=Math.max(base*0.75,Math.floor(base*max/width*10)/10);
      text.setAttribute("font-size",String(size));
      try { width=text.getBBox().width; } catch { return; }
    }
    if (width>max) { text.setAttribute("textLength",String(max)); text.setAttribute("lengthAdjust","spacingAndGlyphs"); }
  });
  fit();
  if (document.fonts?.ready) document.fonts.ready.then(fit);
  addEventListener("load",fit,{once:true});
}
