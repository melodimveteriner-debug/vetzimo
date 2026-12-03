// Gebelik gelişim görselleri (zigottan yeni doğana 12 evre): türe özgü gerçekçi çizimler, /pregnancy/<tür>-<evre>.webp.
// 0 döllenme … 10 doğuma hazır fetüs, 11 yeni doğan. Manda için sığır görselleri kullanılır.
const KEY = {"Kedi": "kedi", "Köpek": "kopek", "Sığır": "sigir", "Manda": "sigir", "Koyun": "koyun", "Keçi": "keci",
  sigir: "sigir", manda: "sigir", koyun: "koyun", keci: "keci"};
const src = (species, i) => "/pregnancy/" + (KEY[species] || "kopek") + "-" + Math.max(0, Math.min(11, i | 0)) + ".webp?v=1";

/** Aşama görseli (img etiketi). i: 0–11; size: piksel. */
export function devArt(i, species, size = 32, {pulse = false} = {}) {
  return `<img class="pa-img${pulse ? " pa-pulse" : ""}" src="${src(species, i)}" width="${size}" height="${size}" alt="" loading="lazy" decoding="async" draggable="false">`;
}

/** Yeni doğan yavru (yuva ve doğum anı). */
export function newbornArt(species, k = 0) {
  return `<img class="pa-img pa-newborn" src="${src(species, 11)}" width="32" height="32" alt="" loading="lazy" decoding="async" draggable="false"${k % 2 ? ' style="transform:scaleX(-1)"' : ""}>`;
}
