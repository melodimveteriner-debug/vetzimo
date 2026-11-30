// Laboratuvar fişi OCR ayrıştırıcısı: sentetik, gürültülü OCR çıktılarıyla (gerçek hasta verisi yok).
// Bulanık etiket, kayıp ondalık, "<" işareti, alt satırdaki aralık, çok sütunlu şerit ve kimlik denetimi sınanır.
import assert from "node:assert/strict";
import { mergeLabPasses, cleanLabLine } from "../public/lab-report.js";

const rows = text => Object.fromEntries(text.split("\n").filter(Boolean).map(line => {
  const c = line.split("|").map(x => x.trim()); return [c[6], c];
}));

// 1) Bulanık etiketler
for (const [raw, want] of [["HOT    41.2", "HCT"], ["MCHO    33.1", "MCHC"], ["RDWV-CV 0141", "RDW-CV"], ["Montf 0.52", "MON#"],
  ["Lymif 2.10", "LYM#"], ["NeJ% 0.551", "NEU%"], ["WBO 9.40", "WBC"], ["GPI -PS 55", "GPT"], ["MPY 9.9", "MPV"]])
  assert.ok(cleanLabLine(raw).startsWith(want), `${raw} → ${want}: ${cleanLabLine(raw)}`);
assert.equal(cleanLabLine("Yas: 10Y"), "Yas: 10Y", "hasta bilgisi etiket sanılmamalı");

// 2) İki sütunlu hemogram şeridi, üç okuma (biri hatalı)
const strip = [
  `Hasta: deneme    Modu    Sonuc    Birim    Ref. Aral.
Tur: Kedi    WBC    9.40    10^9/L    5.50- 19.50    MCH    15.2    pg    12.5-17.5
Neu#    5.10    10^9/L    2.50- 12.50    MCHC    33.1    g/dL    30.0-36.0
Lym#    2.90    10^9/    1.50- 7.00    RDW-CV    0141    0108-0.172
Neu%    0.543    0.430- 0.850    PLT    310    10^9    300-800
Lym%    0.309    0.090- 0.400    PDW    15.1    120-17.5
RBC    8.20    1012L    5.00- 10.00    P-LCC    62    10^9/L    25-148
HGB    12.5    g/dL    8.0-15.0    P-LCR    0.200    0115-0.550
HCT    41.2    %    30.0- 45.0
MCV    50.2    fL    39.0-55.0`,
  `Tur: Kedi    WBO    9.40    10*9/.    5.50-19.50    MGH    15.2    pg    12.5- 17.5
Neut    5.10    10^9/L    2.50- 12.50    MCHO    33.1    g/dL    30.0- 36.0
Lymif    2.90    10^9/L    1.50- 7.00    RDWV-CV    0.141    0.108- 0.172
NeJ%    0.543    0.430- 0.850    PLT    310    10^9/L    300-800
Lym%    0.309    0.090- 0.400    PDV    15.1    12.0-17.5
RBC    8.20    10^12/L    5.00- 8.50    P-LCC    52    10^9/L    25-148
HGB    12.5    g/dL    8.0- 15.0    P-LCR    0.200    0.115- 0.550
HOT    41.2    %    30.0- 45.0
MCV    50.2    EL    39.0- 55.0`,
  `WBC    9.40    10^9/L    5.50-17.50    MCH    15.2    pg    12.5-17.5
Neu#    5.10    10^9/L    2.50-12.50    MCHC    33.1    g/dL    30.0-36.0
Lym    2.90    10^9/L    1.50-7.00    RDW-CV    0 141    0.108-0.172
Neu    0.543    0.430-0.850    PLT    310    10^9/L    300-800
Lym%    0.309    0.090-0.400    PDW    15.1    12.0-17.5
RBC    8.20    10^12/L    5.00-10.00    P-LCC    52    10^9/L    25-148
HGB    12.5    g/dL    8.0-15.0    P-LCR    0.200    0.115-0.550
HCT    41.2    %    30.0-45.0
MCV    50.2    fL    39.0-55.0`];
const hemo = rows(mergeLabPasses(strip));
const expect = {WBC:["9.40","5.50","19.50"],"NEU#":["5.10","2.50","12.50"],"LYM#":["2.90","1.50","7.00"],"NEU%":["0.543","0.430","0.850"],
  "LYM%":["0.309","0.090","0.400"],RBC:["8.20","5.00","10.00"],HGB:["12.5","8.0","15.0"],HCT:["41.2","30.0","45.0"],MCV:["50.2","39.0","55.0"],
  MCH:["15.2","12.5","17.5"],MCHC:["33.1","30.0","36.0"],"RDW-CV":["0.141","0.108","0.172"],PLT:["310","300","800"],PDW:["15.1","12.0","17.5"],
  "P-LCC":["62","25","148"],"P-LCR":["0.200","0.115","0.550"]};
for (const [code, [v, lo, hi]] of Object.entries(expect)) {
  assert.ok(hemo[code], `${code} okunmadı`);
  assert.deepEqual([hemo[code][1], hemo[code][3], hemo[code][4]], [v, lo, hi], code);
}
// P-LCC: iki okuma "52" dedi, kimlik (P-LCR × PLT = 62) doğru adayı seçmeli
assert.equal(hemo["P-LCC"][1], "62");
assert.equal(hemo.MCV[2], "fL"); assert.equal(hemo.RBC[2], "10^12/L"); assert.equal(hemo.WBC[2], "10^9/L");
assert.ok(Object.keys(hemo).indexOf("WBC") < Object.keys(hemo).indexOf("RBC"), "çok sütunlu fiş panel sırasında");

// 3) Biyokimya fişi: aralık alt satırda, "=" işareti harf sanılmış, "<" işareti, parantez "C" okunmuş
const bio = [
  `ALB-PS    E    3.1g/dl
C    2.6-4.0)
TP -PS    = 6.0g/d1
8    ( 5.0-7.2)
TBIL-PS < 0.2mg/dl
( 0.1- 0.5)
GGT-PS    u    12U/1
(    5-    14)
GPT-PS =    61U/
17-    78)`,
  `ALB-PS    3.1 g/dl
( 2.6-    4.0)
TP    -PS    H    6.0 g/dl
5.0-    7.2)
TBIL-PS    <    0.2 mg/dl
0.1-0.5)
GGT_-PS    12 U/L
5-    14)
GPI -PS    61 U/1
( 17-    78)`];
const b = rows(mergeLabPasses(bio));
assert.deepEqual([b.ALB[1], b.ALB[3], b.ALB[4], b.ALB[2]], ["3.1", "2.6", "4.0", "g/dL"]);
assert.deepEqual([b.TP[1], b.TP[3], b.TP[4], b.TP[5]], ["6.0", "5.0", "7.2", ""], "çöp 'H' yüksek işareti sayılmamalı");
assert.deepEqual([b.TBIL[1], b.TBIL[3], b.TBIL[4]], ["<0.2", "0.1", "0.5"]);
assert.deepEqual([b.GGT[1], b.GGT[3], b.GGT[4], b.GGT[2]], ["12", "5", "14", "U/L"]);
assert.deepEqual([b.ALT[1], b.ALT[3], b.ALT[4]], ["61", "17", "78"]);
assert.deepEqual(Object.keys(b), ["ALB", "TP", "TBIL", "GGT", "ALT"], "tek sütunlu fişte fiş sırası korunur");

// 4) Akla yatkın olmayan referans üst sınırı "?" (kontrol et) ile işaretlenir
const odd = rows(mergeLabPasses(["MPV    10.1    fL    7.6-43", "MPV    10.1    fL    7.6-43"]));
assert.equal(odd.MPV[7], "?");
console.log("lab-report: tamam");
