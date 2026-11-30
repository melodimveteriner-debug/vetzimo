const aliases={
  WBC:"WBC",RBC:"RBC",HGB:"HGB",HCT:"HCT",PLT:"PLT",MCV:"MCV",MCH:"MCH",MCHC:"MCHC",
  "RDW-CV":"RDW-CV","RDW-SD":"RDW-SD","RDW%":"RDW-CV",RDWA:"RDW-SD",MPV:"MPV",PDW:"PDW",PCT:"PCT",
  "P-LCC":"P-LCC","P-LCR":"P-LCR",PLCC:"P-LCC",PLCR:"P-LCR","P-LCR%":"P-LCR",HGB:"HGB",HB:"HGB",
  NEU:"NEU",LYM:"LYM",MON:"MON",EOS:"EOS",BAS:"BAS",
  GLU:"GLU",ALB:"ALB",TP:"TP",GLOB:"GLOB",ALP:"ALP",ALT:"ALT",GPT:"ALT",AST:"AST",GOT:"AST",
  GGT:"GGT",BUN:"BUN",CRE:"CRE",CREA:"CRE",TBIL:"TBIL",IBIL:"TBIL",CA:"Ca",IP:"P",P:"P",
  NA:"Na",K:"K",CL:"Cl","ALB/GLOB":"A/G","BUN/CRE":"BUN/CRE",
  GLUCOSE:"GLU",UREA:"UREA",SDMA:"SDMA",DBIL:"DBIL",CHOL:"CHOL",TG:"TG",TRIG:"TG",AMY:"AMY",AMYL:"AMY",LIP:"LIP",LIPA:"LIP",CK:"CK",CPK:"CK",LDH:"LDH",MG:"Mg",
  FRU:"FRU",NH3:"NH3",CRP:"CRP",T4:"T4",TT4:"T4",RETIC:"RETIC",GRAN:"NEU",LYMPH:"LYM",MONO:"MON",
  PH:"pH",PCO2:"pCO2",PO2:"pO2",HCO3:"HCO3","HCO3-":"HCO3",CHCO3:"HCO3",TCO2:"TCO2",BE:"BE","BE(B)":"BE","BE(ECF)":"BE",BEECF:"BE",BEB:"BE",
  LAC:"LAC",LACT:"LAC",ICA:"iCa","CA++":"iCa",AG:"AG",SO2:"sO2",
};
const differential=new Set(["NEU","LYM","MON","EOS","BAS"]);
const markers=/^(?:HIGH|LOW|YÜKSEK|DÜŞÜK|[HLYD#*↑↓])(?=\s|[<=>]|$)/iu;
const codes=Object.keys(aliases).sort((a,b)=>b.length-a.length).map(code=>code.replace(/[.*+?^${}()|[\]\\/]/g,"\\$&")).join("|");
const analyte=new RegExp(`(?<![\\p{L}\\d/])(${codes})(?:\\s*([#%]))?(?:\\s*[-=]\\s*PS)?(?![\\p{L}\\d/])`,"giu");
const resultNumber="[+-]?\\d+(?:[.,]\\s*\\d+)?";
const resultPattern=new RegExp(`^([<=>≤≥])?\\s*(${resultNumber})(?![\\d.,])`);
const rangePattern=new RegExp(`(?:^|[\\s(\\[])(${resultNumber})\\s*[-–—−:]\\s*(${resultNumber})(?=$|[\\s)\\]])`);
const unitPattern=/^(?:%|(?:[×x]\s*)?10\s*[\^*°⁹¹²A]?\s*(?:12|9|6|3)?\s*\/\s*[a-zµμ1|]+|[a-zµμ]+\s*\/\s*[a-zµμ1|]*|f[lL]|pg|mmHg|kPa|m[lL]\/?[lL])(?=$|\s|\()/i;
const tidy=value=>value.replace(/([.,])\s+(?=\d)/g,"$1").trim();
const n=value=>Number(value.replace(",","."));
const flags={H:"H",HIGH:"H",Y:"H",YÜKSEK:"H","↑":"H",L:"L",LOW:"L",D:"L",DÜŞÜK:"L","↓":"L","#":"#","*":"*"};

function readFragment(fragment) {
  let tail=fragment.tail.trim().replace(/^[:|.]\s*/,"")
    .replace(/(\d):(\d)/g,"$1.$2")
    .replace(/^(?:[^\d\sHL<>≤≥↑↓#*(]|1(?=\s{2}))\s+(?=[<>≤≥]?\s*[\d.]+\s*(?![-–—−]\s*\d))/,"")
    .replace(/^[|.\s\-]+(?=[<=>])/,"").replace(/^[^\d<=>HL#*↑↓]+(?=[<=>]\s*\d)/,"");
  let mark=tail.match(markers)?.[0];
  if(mark) tail=tail.slice(mark.length).trim();
  const result=tail.match(resultPattern);
  if(!result) {
    if(!mark && !/\d/.test(tail)) return null;
    return {...fragment,value:"",operator:"",unit:"",min:"",max:"",mark:flags[mark?.toUpperCase()]||""};
  }
  tail=tail.slice(result[0].length).trim();
  const after=tail.match(markers)?.[0];
  if(after && !mark) mark=after;
  if(after) tail=tail.slice(after.length).trim();
  tail=tail.replace(/^[|.,;'"]+\s*/,"").replace(/^[^\w%µμ(\[]+\s*/,"");
  const value=tidy(result[2]);
  const operator=result[1]==="="? "":result[1]||"";
  const range=tail.match(rangePattern);
  const [min,max]=range ? [tidy(range[1]),tidy(range[2])] : ["",""];
  const unit=(tail.match(unitPattern)?.[0]||"").replace(/\s/g,"").replace(/\|/g,"l");
  if(!unit && !range && !mark && !operator && !["A/G","BUN/CRE","GLOB","pH","BE","AG"].includes(fragment.code)) return null;
  // Alt > üst ise (kayıp ondalık nokta) burada atılmaz; mergeLabPasses onarıp denetler.
  return {...fragment,value,operator,unit,min,max,mark:flags[mark?.toUpperCase()]||""};
}

// ── OCR metni temizliği: benzer harfler, cihaz ekleri (-PS), bozuk etiketler
const fuzzyCodes=Object.keys(aliases).filter(code=>code.length>=3 && /^[A-Z]/.test(code));
const diffBase=["NEU","LYM","MON","EOS","BAS"];
const lookPairs=["0O","0D","0Q","OC","OD","1I","1L","IL","IT","5S","8B","6G","CG","VW","VY","UV","HN","MN","EF","9G"];
const look=new Set(lookPairs.flatMap(([x,y])=>[x+y,y+x]));
function distance(a,b){
  const m=a.length,n=b.length,d=Array.from({length:m+1},(_,i)=>[i,...Array(n).fill(0)]);
  for(let j=1;j<=n;j++)d[0][j]=j;
  for(let i=1;i<=m;i++)for(let j=1;j<=n;j++){
    const sub=a[i-1]===b[j-1]?0:(look.has(a[i-1]+b[j-1])?0.6:1);
    d[i][j]=Math.min(d[i-1][j]+1,d[i][j-1]+1,d[i-1][j-1]+sub);
  }
  return d[m][n];
}
function fixLabel(token){
  const raw=token.replace(/[:.;,]+$/,""), up=raw.toUpperCase();
  if(!/^[A-Z]/.test(up) || up.length<3 || up.length>8) return null;
  if(aliases[up] || aliases[up.replace(/[#%]$/,"")]) return null;
  // Lökosit alt grupları: Neut / Lymif / Montf / EOs!! / NeJ% → NEU# · NEU%
  const head=up.slice(0,3);
  for(const base of diffBase){
    if(distance(head,base)<=1 && (head[0]===base[0] || distance(head,base)<1)){
      const rest=up.slice(3);
      if(rest.length>3 || /[A-Z]{3}/.test(rest)) break;
      return base+(rest.includes("%")||/^[96]$/.test(rest)?"%":rest?"#":"");
    }
  }
  const clean=up.replace(/VV/g,"W");
  let best=null,score=9,second=9;
  for(const code of fuzzyCodes){
    if(Math.abs(code.length-clean.length)>1 || (code[0]!==clean[0] && !look.has(code[0]+clean[0]))) continue;
    const d=distance(clean,code)+(code.length===clean.length?0:0.5);
    if(d<score){second=score;score=d;best=code;} else if(d<second) second=d;
  }
  const limit=clean.length>=5?1.6:1;
  return best && score<=limit && second-score>=0.3 ? best : null;
}
export function cleanLabLine(line){
  let text=String(line||"").normalize("NFKC").replace(/[（｛]/g,"(").replace(/[）｝]/g,")")
    .replace(/[\s_]*\d?[-_~]+\s*P\s*S\b/g,"");                               // ALB-PS, ALP--PS, GGT_-PS
  text=text.replace(/^[Cc{\[]\s+(?=\d)/,"( ");                                 // "C 2.6-4.0)" → "( 2.6-4.0)"
  const parts=text.split(/(\s+)/);
  for(let i=0;i<parts.length;i+=2){
    const next=parts.slice(i+1).find(part=>part.trim());
    if(!next || !/^(?:[<>=≤≥]|[\d.,]|[=IEe|:]$)/.test(next)) continue;
    const fixed=fixLabel(parts[i]);
    if(fixed) parts[i]=fixed;
  }
  return parts.join("");
}

export function readLabReport(text) {
  const chunks=[], seen=new Set();
  let pending=null;
  for (const [index,raw] of String(text||"").split(/\r?\n/).entries()) {
    const line=cleanLabLine(raw).replace(/[⇧⬆▲]/g,"↑").replace(/[⇩⬇▼]/g,"↓").trim();
    if(!line) continue;
    const hits=[...line.matchAll(analyte)].filter(hit=>hit[1].length>1 || /^(?:[<=>]|\d)/.test(line.slice(hit.index+hit[0].length).trim()));
    if(!hits.length) {
      if(pending && index-pending.index<=4 && (/^[<=>≤≥({\[\d]/.test(line) || /^[^\d]{1,6}[<=>]\s*\d/.test(line))) {
        const value=line.replace(/^\{/,"(").replace(/^[^\d<=>]{1,6}(?=[<=>]\s*\d)/,"");
        const before=readFragment(pending);
        if (!before?.value || /^[[(]/.test(value) || (!before.min && rangePattern.test(" "+value.replace(/(\d)\s*-\s+(?=\d)/,"$1-")))) pending.tail+=" "+value;
      }
      continue;
    }
    for (const [i,hit] of hits.entries()) {
      const canonical=aliases[hit[1].toUpperCase()];
      let suffix=hit[2]||"";
      if(!suffix && differential.has(canonical) && seen.has(canonical+"#")) suffix="%";
      const code=differential.has(canonical)?canonical+(suffix==="%"?"%":"#"):canonical;
      const flag=suffix==="#"&&!differential.has(canonical)?"# ":"";
      seen.add(code);
      pending={code,name:flag?hit[0].replace(/#$/,"").trim():hit[0].trim(),index,tail:flag+line.slice(hit.index+hit[0].length,hits[i+1]?.index).trim()};
      chunks.push(pending);
    }
  }
  return chunks.flatMap(chunk=>{
    const row=readFragment(chunk);
    return row?[row]:[];
  });
}

// ── Sayı onarımı: harf-rakam karışıklığı, kayıp ondalık nokta
const digitLook={O:"0",o:"0",D:"0",Q:"0",C:"0",G:"6",b:"6",l:"1",I:"1","|":"1",i:"1",S:"5",s:"5",B:"8",Z:"2",z:"2"};
function cleanNumber(value){
  let v=String(value||"").replace(/\s/g,"").replace(",",".");
  if(/[A-Za-z|]/.test(v) && /\d/.test(v)) v=v.replace(/[A-Za-z|]/g,c=>digitLook[c]??c);
  if(!/^[+-]?\d+(?:\.\d+)?$/.test(v)) return value;
  if(/^0\d/.test(v) && !v.includes(".")) v="0."+v.slice(1);          // 051 → 0.51, 0132 → 0.132
  return v;
}
const decimals=value=>(String(value).split(".")[1]||"").length;
function withDecimals(value,places){
  if(!places || String(value).includes(".") || String(value).length<=places) return value;
  return value.slice(0,-places)+"."+value.slice(-places);
}
function repairRow(row){
  let {value,min,max}=row;
  value=cleanNumber(value); min=cleanNumber(min); max=cleanNumber(max);
  if(min && max){
    if(n(min)>n(max) && decimals(max) && !min.includes(".")) min=withDecimals(min,decimals(max));     // 120-17.5 → 12.0
    if(n(min)>n(max)) [min,max]=["",""];
    else if(decimals(min) && !max.includes(".") && n(withDecimals(max,decimals(min)))>n(min)) max=withDecimals(max,decimals(min)); // 0.00-150 → 1.50
    else if(decimals(max) && !min.includes(".") && min.length>decimals(max) && n(min)>0) min=withDecimals(min,decimals(max));
  }
  if(value && min && max && !value.includes(".") && decimals(max)) {
    const fixed=withDecimals(value,decimals(max));
    if(n(value)>n(max)*4 && n(fixed)>=n(min)/4 && n(fixed)<=n(max)*4) value=fixed;                      // 420 (3.20-12.30) → 4.20
  }
  return {...row,value,min,max,unit:canonicalUnit(row.unit,row.code)};
}
// ── Birim: bozuk yazımı bilinen birime yaklaştır
const units=["10^9/L","10^12/L","g/dL","g/L","mg/dL","mmol/L","µmol/L","U/L","fL","pg","%","mL/L","mEq/L","mmHg","ng/mL","µg/dL","mg/L","kPa"];
const defaultUnit={WBC:"10^9/L","NEU#":"10^9/L","LYM#":"10^9/L","MON#":"10^9/L","EOS#":"10^9/L","BAS#":"10^9/L",PLT:"10^9/L","P-LCC":"10^9/L",
  RBC:"10^12/L",MCV:"fL",MPV:"fL","RDW-SD":"fL",MCH:"pg"};
function canonicalUnit(unit,code){
  let u=String(unit||"").trim();
  if(!u) return "";
  if(/^10\D{0,2}9\b|^109\/|^10[^\d]?9\//.test(u) || /^10.?9.?\/?L?$/.test(u)) return "10^9/L";
  if(/^10\D{0,2}12/.test(u)) return "10^12/L";
  const key=u.toLowerCase().replace(/[1|i]$/,"l").replace(/(?<=m)9(?=\/)/,"g").replace(/'/g,"/").replace(/^u\//,"u/");
  let best="",score=9;
  for(const known of units){const d=distance(key.toUpperCase(),known.toLowerCase().toUpperCase()); if(d<score){score=d;best=known;}}
  if(best && score<=Math.max(1,best.length/4)) return best;
  return u;
}
// ── Hematoloji kimlikleri: okumalar arasında çelişki varsa doğru adayı seçmeye yarar
const identities=[
  ["MCV",v=>v.HCT&&v.RBC?v.HCT/v.RBC*10:NaN],["MCH",v=>v.HGB&&v.RBC?v.HGB/v.RBC*10:NaN],["MCHC",v=>v.HGB&&v.HCT?v.HGB/v.HCT*100:NaN],
  ["HCT",v=>v.MCV&&v.RBC?v.MCV*v.RBC/10:NaN],["RBC",v=>v.HCT&&v.MCV?v.HCT/v.MCV*10:NaN],["HGB",v=>v.MCH&&v.RBC?v.MCH*v.RBC/10:NaN],
  ...["NEU","LYM","MON","EOS","BAS"].flatMap(c=>[[c+"#",v=>v.WBC&&v[c+"%"]?v.WBC*(v[c+"%"]>1?v[c+"%"]/100:v[c+"%"]):NaN],
    [c+"%",v=>v.WBC&&v[c+"#"]?v[c+"#"]/v.WBC*(v.__pct?100:1):NaN]]),
  ["P-LCC",v=>v.PLT&&v["P-LCR"]?v.PLT*(v["P-LCR"]>1?v["P-LCR"]/100:v["P-LCR"]):NaN],["P-LCR",v=>v.PLT&&v["P-LCC"]?v["P-LCC"]/v.PLT*(v.__plcrPct?100:1):NaN],
  ["PLT",v=>v["P-LCC"]&&v["P-LCR"]?v["P-LCC"]/(v["P-LCR"]>1?v["P-LCR"]/100:v["P-LCR"]):NaN],
  ["GLOB",v=>v.TP&&v.ALB?v.TP-v.ALB:NaN],
];

// Kedi-köpek analizörlerinde tipik referans üst sınırları: okunan üst sınır bunun 2,5 katından uzaksa "?" (kontrol et)
const typicalHigh={WBC:19.5,RBC:10,MCV:77,MCH:25,PLT:800,MPV:14.1,"RDW-SD":46,"P-LCC":150};
const typicalHighUnit={HGB:["g/dL",19.5],MCHC:["g/dL",38]};
function rangeSuspicious(code,max,unit){
  const t=typicalHigh[code] ?? (typicalHighUnit[code]&&typicalHighUnit[code][0]===unit?typicalHighUnit[code][1]:undefined);
  return t!==undefined && max!=="" && (n(max)>t*2.5 || n(max)<t/2.5);
}

export function mergeLabPasses(texts) {
  const groups=new Map(), order=[];
  let multiColumn=false;
  for (const [passIndex,text] of texts.entries()) {
    const pass=new Map(), lines=new Set();
    for (const row of readLabReport(text).map(repairRow)) {
      if(lines.has(row.index)) multiColumn=true; else lines.add(row.index);
      const old=pass.get(row.code);
      if(!old || (!old.value && row.value) || (row.min && !old.min && row.value===old.value)) pass.set(row.code,{...row,pass:passIndex});
    }
    for (const row of pass.values()) {
      if(!groups.has(row.code)) { groups.set(row.code,[]); order.push(row.code); }
      groups.get(row.code).push(row);
    }
  }
  const vote=(rows,field)=>{
    const tally=new Map();
    rows.forEach((row,i)=>{const key=row[field]; if(key==="" || key==null) return; const t=tally.get(key)||{key,count:0,first:i}; t.count+=1+(row.pass===0?0.01:0); tally.set(key,t);});
    return [...tally.values()].sort((a,b)=>b.count-a.count||a.first-b.first);
  };
  const result=new Map();
  for (const code of order) {
    const rows=groups.get(code);
    const values=vote(rows.map(r=>({...r,full:r.value?r.operator+r.value:""})),"full");
    const ranges=vote(rows.map(r=>({...r,range:r.min&&r.max?r.min+"–"+r.max:""})),"range");
    const unitsVoted=vote(rows.filter(r=>units.includes(r.unit)),"unit");
    const marks=vote(rows,"mark");
    result.set(code,{rows,values,ranges,unit:unitsVoted[0]?.key||defaultUnit[code]||vote(rows,"unit")[0]?.key||"",mark:marks[0]?.key||"",
      name:rows[0].name,choice:values[0]?.key||"",range:ranges[0]?.key||""});
  }
  // Kimlik denetimi: tutarsız seçimleri alternatif adaylarla düzelt
  const numeric=()=>{const v={}; for(const [code,r] of result){const x=n(String(r.choice).replace(/^[<>=≤≥]/,"")); if(Number.isFinite(x)&&r.choice) v[code]=x;}
    v.__pct=["NEU%","LYM%"].some(c=>v[c]>1); v.__plcrPct=v["P-LCR"]>1; return v;};
  const agrees=(a,b)=>Number.isFinite(a)&&Number.isFinite(b)&&Math.abs(a-b)<=Math.max(Math.abs(b)*0.03,0.015);
  const checked=new Map();
  for(let round=0;round<2;round++){
    for(const [code,predict] of identities){
      const r=result.get(code); if(!r) continue;
      const expected=predict(numeric()); if(!Number.isFinite(expected)) continue;
      if(agrees(n(String(r.choice).replace(/^[<>=≤≥]/,"")),expected)){checked.set(code,"ok");continue;}
      const alt=r.values.find(c=>agrees(n(String(c.key).replace(/^[<>=≤≥]/,"")),expected));
      if(alt){r.choice=alt.key; checked.set(code,"fixed");} else if(!checked.has(code)) checked.set(code,"conflict");
    }
  }
  const panelOrder=["WBC","NEU#","LYM#","MON#","EOS#","BAS#","NEU%","LYM%","MON%","EOS%","BAS%","RBC","HGB","HCT","MCV","MCH","MCHC","RDW-CV","RDW-SD",
    "PLT","MPV","PDW","PCT","P-LCC","P-LCR","RETIC","TP","ALB","GLOB","A/G","ALT","AST","ALP","GGT","TBIL","DBIL","BUN","UREA","CRE","BUN/CRE","SDMA","GLU",
    "CHOL","TG","AMY","LIP","CK","LDH","Ca","P","Mg","Na","K","Cl"];
  // Çok sütunlu fişte (hemogram şeridi) standart panel sırası; tek sütunda fişteki sıra korunur
  const rank=code=>{const i=multiColumn?panelOrder.indexOf(code):-1; return i<0?panelOrder.length+order.indexOf(code):i;};
  return [...result.entries()].sort((a,b)=>rank(a[0])-rank(b[0])).map(([code,r])=>{
    const upper=String(r.name).toUpperCase().replace(/[#%]$/,"");
    const name=aliases[upper] && (aliases[upper]===code || aliases[upper]+code.slice(-1)===code) && !/[a-z]/.test(r.name.slice(1)) ? r.name : code;
    const value=n(String(r.choice).replace(/^[<>=≤≥]/,""));
    const [lo,hi]=r.range?r.range.split("–").map(n):[NaN,NaN];
    const markVotes=r.rows.filter(row=>row.mark===r.mark).length;
    // "fL" → "L" gibi birim kırıntısı düşük/yüksek işareti sanılmasın: işaret değerle çelişiyorsa ya da tek okumadaysa atılır
    if(r.mark==="L" && (markVotes<2 || value>=lo)) r.mark="";
    if(r.mark==="H" && (markVotes<2 || value<=hi)) r.mark="";
    const top=r.values.find(c=>c.key===r.choice), [min,max]=r.range?r.range.split("–"):["",""];
    const unanimous=top && top.count>=Math.min(2,texts.length) && r.values.filter(c=>c.key!==r.choice).every(c=>c.count<top.count/2);
    const rangeOk=!r.range || (r.ranges[0].count>=Math.min(2,texts.length) && r.ranges.slice(1).every(c=>c.count<r.ranges[0].count));
    const status=checked.get(code);
    const verify=!r.choice || status==="conflict" || rangeSuspicious(code,max,r.unit) || (status!=="ok" && status!=="fixed" && (!unanimous || !rangeOk)) || !r.range || r.mark==="#";
    return [name,r.choice,r.unit,min,max,r.mark,code,verify?"?":""].join(" | ");
  }).join("\n");
}
