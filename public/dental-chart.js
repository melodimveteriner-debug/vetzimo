// Görsel diş şeması: kedi (30) ve köpek (42) dişi, Modified Triadan numaralama. Gerçek ağız görseli üzerinde her diş
// kendi şekliyle tıklanabilir; durum renkleri, diş tipi görünümü, açılışta tanıtım görseli (büyür, 2 sn durur, küçülür).
// Veri biçimi önceki şemayla aynıdır: {"108":"Kırık", ...}. Diş sınırları görsellerden otomatik çıkarıldı.
const GEO = {"cat":{"w":760,"h":1120,"teeth":{"201":{"d":"M392 7 L408 7 L415 10 L424 16 L428 24 L426 35 L411 68 L407 71 L401 71 L396 69 L392 63 L383 24 L383 17 L385 13Z","c":[404,35]},"202":{"d":"M472 18 L479 27 L479 37 L460 69 L452 75 L444 75 L439 61 L437 21 L442 15 L446 13 L457 13Z","c":[456,41]},"203":{"d":"M503 27 L511 30 L525 40 L527 44 L527 54 L503 88 L494 92 L487 92 L484 83 L484 73 L488 35 L493 28Z","c":[503,57]},"204":{"d":"M573 7 L581 8 L590 15 L601 31 L614 55 L629 96 L634 130 L634 142 L631 153 L607 200 L602 205 L584 207 L560 115 L566 16 L568 11Z","c":[594,109]},"206":{"d":"M611 202 L628 201 L636 207 L646 231 L646 244 L642 250 L638 252 L628 251 L620 246 L604 232 L602 228 L602 216Z","c":[625,226]},"207":{"d":"M645 261 L654 260 L658 262 L666 271 L678 293 L680 325 L676 334 L671 337 L665 337 L660 335 L621 311 L621 303 L640 264Z","c":[653,300]},"208":{"d":"M667 346 L677 346 L686 353 L691 359 L723 412 L714 488 L709 494 L706 495 L697 493 L646 464 L615 411 L615 404 L618 395 L660 351Z","c":[674,420]},"209":{"d":"M694 503 L704 505 L712 521 L714 533 L712 553 L707 558 L703 559 L697 558 L668 538 L664 532 L665 527 L670 519Z","c":[692,531]},"101":{"d":"M358 7 L366 10 L370 14 L372 21 L362 61 L359 67 L348 68 L342 65 L327 27 L327 19 L337 8Z","c":[350,34]},"102":{"d":"M310 12 L315 15 L319 21 L316 65 L313 72 L299 72 L296 69 L280 40 L278 34 L278 26 L280 22 L287 16 L301 12Z","c":[301,40]},"103":{"d":"M251 26 L263 26 L269 33 L273 88 L270 92 L262 91 L255 87 L232 55 L230 44 L234 35Z","c":[254,56]},"104":{"d":"M184 7 L189 14 L189 44 L184 148 L179 177 L171 197 L158 198 L146 188 L127 146 L124 129 L125 111 L130 88 L141 59 L156 31 L165 18 L173 10 L179 7Z","c":[160,106]},"106":{"d":"M142 195 L147 198 L154 207 L156 217 L154 228 L131 246 L119 247 L114 242 L112 231 L117 209 L126 199 L132 196Z","c":[133,221]},"107":{"d":"M114 259 L119 262 L122 266 L137 302 L138 310 L136 314 L97 335 L90 336 L83 332 L80 324 L79 303 L81 291 L98 263 L107 259Z","c":[106,299]},"108":{"d":"M92 344 L98 347 L138 386 L143 393 L145 405 L113 460 L62 491 L53 492 L47 487 L44 477 L38 425 L38 409 L71 355 L81 346 L85 344Z","c":[86,417]},"109":{"d":"M64 499 L72 502 L92 521 L93 532 L60 556 L52 557 L48 554 L45 548 L44 532 L49 509 L59 500Z","c":[65,528]},"301":{"d":"M406 1047 L411 1051 L425 1083 L426 1092 L423 1096 L416 1100 L400 1102 L389 1099 L385 1095 L385 1089 L392 1057 L400 1048Z","c":[405,1078]},"302":{"d":"M439 1040 L444 1040 L449 1043 L469 1075 L469 1084 L464 1089 L451 1095 L438 1093 L435 1091 L433 1087 L434 1050 L435 1044Z","c":[448,1070]},"303":{"d":"M476 1026 L485 1027 L510 1059 L510 1065 L507 1071 L504 1074 L490 1081 L479 1080 L473 1074 L470 1040 L472 1029Z","c":[487,1056]},"304":{"d":"M549 924 L558 932 L568 956 L574 982 L573 1008 L569 1023 L562 1037 L555 1047 L543 1058 L539 1060 L527 1061 L515 1052 L509 1039 L509 1020 L537 931 L542 925Z","c":[543,998]},"307":{"d":"M615 867 L619 874 L619 883 L616 899 L610 911 L586 930 L576 931 L572 929 L570 925 L571 881 L577 876 L606 866Z","c":[593,897]},"308":{"d":"M626 766 L635 768 L642 773 L647 783 L656 810 L652 833 L644 848 L634 858 L628 858 L624 856 L588 821 L588 815 L609 778 L618 769Z","c":[625,812]},"309":{"d":"M661 637 L666 639 L676 651 L691 697 L693 718 L690 731 L679 753 L672 760 L664 764 L623 760 L614 755 L605 747 L601 733 L601 725 L613 694 L634 654 L648 640 L652 638Z","c":[650,707]},"401":{"d":"M363 1049 L367 1053 L371 1061 L377 1087 L377 1095 L374 1099 L364 1102 L344 1099 L337 1094 L336 1087 L349 1050Z","c":[357,1078]},"402":{"d":"M320 1041 L324 1044 L327 1053 L329 1087 L325 1093 L318 1095 L308 1095 L297 1089 L293 1085 L293 1075 L309 1044 L316 1041Z","c":[313,1071]},"403":{"d":"M285 1027 L287 1029 L290 1041 L288 1075 L286 1079 L283 1081 L268 1081 L252 1068 L251 1058 L276 1028Z","c":[274,1057]},"404":{"d":"M211 924 L218 924 L224 930 L246 1017 L246 1048 L236 1059 L230 1062 L224 1062 L217 1059 L206 1049 L198 1038 L193 1028 L187 1009 L186 986 L191 963 L197 945 L204 931Z","c":[216,998]},"407":{"d":"M146 864 L155 864 L185 875 L190 880 L191 921 L186 928 L173 925 L155 911 L145 898 L142 881 L142 869Z","c":[168,894]},"408":{"d":"M133 764 L147 773 L171 813 L171 818 L166 825 L134 853 L127 853 L122 850 L117 844 L107 826 L104 814 L104 807 L115 774 L122 767Z","c":[134,809]},"409":{"d":"M99 635 L103 635 L112 640 L125 653 L146 695 L155 725 L155 731 L149 751 L135 758 L104 760 L91 759 L80 750 L71 733 L66 719 L65 711 L67 694 L82 651 L92 638Z","c":[108,705]}}},"dog":{"w":661,"h":1159,"teeth":{"201":{"d":"M391 17 L391 27 L374 52 L345 50 L336 30 L330 7 L365 7 L387 13Z","c":[361,27]},"202":{"d":"M396 20 L411 20 L423 24 L433 30 L438 35 L441 41 L441 46 L430 56 L421 60 L411 61 L394 53Z","c":[415,40]},"203":{"d":"M452 46 L463 51 L482 71 L482 76 L442 101 L440 101 L435 98 L431 91 L434 74 L440 54 L444 46Z","c":[453,73]},"204":{"d":"M511 55 L523 65 L537 90 L545 112 L551 143 L547 154 L535 169 L527 176 L519 180 L502 181 L497 180 L486 161 L485 140 L496 72 L507 55Z","c":[516,124]},"205":{"d":"M557 186 L564 195 L563 228 L526 235 L522 234 L518 230 L517 216 L524 201 L538 188 L546 183 L550 183Z","c":[542,211]},"206":{"d":"M558 236 L563 236 L572 240 L582 253 L584 274 L580 286 L574 291 L567 291 L538 278 L532 272 L532 258 L552 239Z","c":[560,264]},"207":{"d":"M604 309 L607 332 L603 343 L597 347 L592 347 L545 335 L541 329 L539 313 L549 299 L578 292 L588 292 L597 299Z","c":[575,319]},"208":{"d":"M555 357 L583 349 L604 348 L613 353 L622 362 L639 389 L641 415 L638 433 L634 442 L621 460 L617 462 L611 462 L558 438 L529 410 L527 406 L527 394 L529 384 L541 369Z","c":[588,402]},"209":{"d":"M558 456 L562 454 L576 454 L616 465 L628 477 L632 487 L630 506 L624 518 L615 525 L607 526 L594 522 L574 513 L554 490 L549 481 L549 473 L554 460Z","c":[592,488]},"210":{"d":"M560 521 L576 516 L598 526 L609 535 L614 544 L613 552 L605 566 L593 575 L580 577 L564 564 L557 553 L555 546Z","c":[583,546]},"101":{"d":"M329 7 L329 11 L320 39 L315 47 L283 48 L275 38 L267 21 L267 17 L270 13 L282 9 L309 6Z","c":[298,26]},"102":{"d":"M266 17 L265 32 L261 53 L251 63 L241 63 L219 45 L219 37 L222 32 L237 22 L252 17Z","c":[245,39]},"103":{"d":"M217 45 L222 65 L221 82 L209 87 L202 87 L168 71 L168 65 L209 45Z","c":[200,67]},"104":{"d":"M153 54 L166 65 L174 139 L174 161 L172 167 L160 179 L140 179 L111 156 L111 135 L118 104 L129 77 L136 65 L146 56Z","c":[145,122]},"105":{"d":"M102 188 L109 184 L118 185 L132 199 L143 215 L142 227 L139 230 L131 233 L120 233 L101 231 L98 229 L95 224 L97 194Z","c":[117,211]},"106":{"d":"M101 236 L107 239 L127 257 L129 262 L128 274 L94 292 L86 292 L79 285 L76 272 L79 252 L84 244 L95 237Z","c":[100,265]},"107":{"d":"M114 305 L120 316 L118 331 L115 335 L68 348 L64 348 L57 343 L52 329 L55 311 L65 296 L71 293 L80 292Z","c":[84,320]},"108":{"d":"M117 369 L130 385 L133 400 L132 408 L95 444 L49 463 L39 462 L28 449 L21 435 L19 425 L19 411 L23 390 L39 362 L49 352 L53 350 L67 349 L80 351 L104 360Z","c":[71,404]},"109":{"d":"M108 464 L112 480 L99 506 L88 514 L58 527 L45 527 L37 523 L29 507 L29 490 L31 482 L37 472 L44 466 L90 454 L101 457Z","c":[69,490]},"110":{"d":"M84 520 L102 540 L104 545 L104 552 L96 565 L79 578 L63 579 L50 564 L46 551 L46 544 L62 526 L80 520Z","c":[75,550]},"301":{"d":"M350 1101 L354 1104 L365 1130 L364 1144 L347 1148 L330 1148 L330 1140 L341 1102Z","c":[348,1128]},"302":{"d":"M380 1098 L385 1101 L400 1128 L400 1137 L383 1144 L370 1144 L367 1141 L367 1127 L373 1098Z","c":[382,1124]},"303":{"d":"M416 1089 L442 1119 L442 1122 L420 1136 L404 1137 L404 1094 L407 1089Z","c":[418,1115]},"304":{"d":"M447 1028 L461 1026 L480 1037 L484 1043 L494 1074 L493 1123 L484 1149 L480 1152 L475 1152 L472 1149 L455 1122 L431 1064 L433 1040Z","c":[466,1082]},"305":{"d":"M468 996 L477 993 L482 993 L506 1003 L508 1005 L510 1017 L510 1025 L503 1034 L496 1036 L486 1034 L467 1010 L465 1001Z","c":[489,1013]},"306":{"d":"M498 948 L510 950 L529 956 L535 962 L537 966 L537 973 L533 984 L525 991 L512 991 L492 988 L485 983 L487 962Z","c":[511,971]},"307":{"d":"M519 886 L530 886 L542 892 L551 918 L551 923 L545 942 L539 949 L535 951 L529 951 L517 945 L506 934 L501 924 L504 912 L516 888Z","c":[527,919]},"308":{"d":"M571 825 L579 830 L582 837 L584 848 L584 869 L583 873 L568 896 L562 899 L556 899 L545 890 L531 868 L527 859 L528 849 L539 839 L547 834 L565 826Z","c":[558,861]},"309":{"d":"M598 745 L606 758 L610 777 L606 810 L604 817 L601 821 L593 825 L585 825 L535 807 L531 804 L531 794 L538 777 L549 760 L563 746 L583 739 L591 739Z","c":[575,784]},"310":{"d":"M605 691 L609 700 L609 707 L606 726 L600 736 L593 737 L560 729 L559 714 L564 698 L572 687 L586 683 L595 683Z","c":[585,710]},"311":{"d":"M572 635 L576 633 L585 634 L592 638 L598 645 L606 664 L606 671 L601 680 L591 680 L569 675 L564 672 L564 660 L568 641Z","c":[584,658]},"401":{"d":"M307 1102 L313 1102 L321 1113 L328 1137 L328 1143 L325 1148 L315 1149 L297 1145 L294 1131Z","c":[311,1129]},"402":{"d":"M274 1099 L281 1098 L286 1105 L293 1131 L295 1145 L274 1144 L256 1137 L258 1130Z","c":[277,1125]},"403":{"d":"M239 1086 L246 1086 L253 1093 L254 1096 L253 1137 L235 1135 L221 1127 L219 1122 L218 1114Z","c":[239,1113]},"404":{"d":"M203 1027 L216 1034 L221 1043 L223 1060 L184 1146 L181 1150 L173 1151 L168 1145 L163 1129 L160 1112 L161 1076 L166 1055 L174 1040 L195 1028Z","c":[188,1082]},"405":{"d":"M186 997 L189 1001 L191 1008 L190 1012 L168 1035 L156 1038 L146 1027 L148 1007 L153 1002 L175 994Z","c":[167,1015]},"406":{"d":"M161 950 L163 952 L172 975 L171 983 L168 986 L156 991 L132 991 L125 984 L119 971 L120 965 L123 960 L127 957 L152 950Z","c":[146,972]},"407":{"d":"M140 888 L154 913 L156 928 L142 945 L126 952 L117 948 L112 943 L109 936 L107 920 L114 896 L117 891 L128 887Z","c":[130,919]},"408":{"d":"M85 826 L92 826 L116 839 L128 850 L131 859 L131 865 L127 872 L110 892 L99 899 L92 898 L83 888 L75 868 L73 856 L75 832Z","c":[99,861]},"409":{"d":"M77 739 L98 748 L108 760 L116 774 L116 791 L113 799 L74 827 L64 828 L58 826 L52 808 L50 785 L51 764 L57 751 L65 741Z","c":[80,783]},"410":{"d":"M87 687 L95 698 L99 711 L100 728 L98 730 L60 738 L56 734 L52 725 L49 710 L49 703 L51 697 L58 687 L65 683Z","c":[74,711]},"411":{"d":"M83 633 L90 642 L96 662 L96 673 L89 676 L59 681 L56 678 L52 669 L52 664 L59 649 L73 635Z","c":[75,659]}}}};
const ASSET = '/dental/';
const TYPE_COLOR = {i: '#818cf8', c: '#22d3ee', p: '#facc15', m: '#fb7185'};
const TYPE_NAME = {i: 'Kesici diş', c: 'Köpek dişi', p: 'Küçük azı', m: 'Azı dişi'};
const QUAD = {1: 'Sağ üst', 2: 'Sol üst', 3: 'Sol alt', 4: 'Sağ alt'};

/** Triadan numarasından diş tipi (kedi: üst 06-08, alt 07-08 küçük azı). */
export function toothType(n, cat) {
  const t = n % 100;
  if (t <= 3) return 'i';
  if (t === 4) return 'c';
  return t <= 8 ? 'p' : 'm';
}

export function toothInfo(n, cat, t) {
  const q = Math.floor(n / 100), k = toothType(n, cat), u = n % 100;
  const carn = (q < 3 && u === 8) || (q > 2 && u === 9);
  return t(QUAD[q]) + ' · ' + t(TYPE_NAME[k]) + (carn ? ' · ' + t('Karnasiyel diş') : '');
}

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Açılış: tanıtım görseli küçükten büyür, ekranın ortasında 2 sn durur, küçülerek kaybolur; küçülürken altındaki
 *  diş sayfası ortaya çıkar (onReveal). Dokununca / Esc ile atlanır. */
export function playIntro(t, onReveal = () => {}) {
  return new Promise(done => {
    const d = document.createElement('dialog');
    d.className = 'vzd-intro';
    d.innerHTML = `<img src="${ASSET}intro.webp" alt="${esc(t('Kedi ve köpek diş formülü'))}" decoding="async"><span class="vzd-intro-skip">${esc(t('Geçmek için dokunun'))}</span>`;
    document.body.append(d);
    let ended = false;
    let revealed = false;
    const reveal = () => { if (!revealed) { revealed = true; onReveal(); } };
    const end = () => { if (ended) return; ended = true; reveal(); d.close(); d.remove(); done(); };
    d.addEventListener('click', end);
    d.addEventListener('cancel', e => { e.preventDefault(); end(); });
    d.showModal();
    const img = d.querySelector('img');
    const run = () => {
      if (ended) return;
      if (reduced()) { img.style.opacity = '1'; setTimeout(end, 1200); return; }
      const a = img.animate([
        // Aşama başına yumuşatma: 0,7 sn büyüme · 2 sn ortada bekleme · 0,6 sn küçülerek kaybolma
        {transform: 'scale(.12) rotate(-6deg)', opacity: 0, offset: 0, easing: 'cubic-bezier(.2,.8,.2,1)'},
        {transform: 'scale(1.04) rotate(.6deg)', opacity: 1, offset: .2, easing: 'ease-out'},
        {transform: 'scale(1)', opacity: 1, offset: .24},
        {transform: 'scale(1)', opacity: 1, offset: .83, easing: 'cubic-bezier(.55,0,.8,.3)'},
        {transform: 'scale(.1) rotate(4deg)', opacity: 0, offset: 1},
      ], {duration: 3500, fill: 'forwards'});
      // Perde diş sayfasını örter; görsel küçülürken saydamlaşır ve sayfa ortaya çıkar
      d.animate([{opacity: 1, offset: 0}, {opacity: 1, offset: .83, easing: 'ease-in'}, {opacity: 0, offset: 1}], {pseudoElement: '::before', duration: 3500, fill: 'forwards'});
      setTimeout(reveal, 3500 * .8);
      a.onfinish = end;
    };
    img.complete ? run() : (img.onload = run, img.onerror = end, setTimeout(() => { if (!img.complete) end(); }, 2500));
  });
}

/**
 * Şemayı açar. opts: {data, species, locked, note, statuses:[[ad,renk]], t, dialog(title,html), button(label,attrs,icon,cls), onApply(data,note), intro}
 */
export async function openDentalChart(opts) {
  const {t, statuses} = opts;
  const cat = opts.species === 'Kedi';
  const sp = cat ? 'cat' : 'dog', geo = GEO[sp];
  const data = {...opts.data};
  let mode = statuses[0][0], view = 'status';
  const S = geo.h / 1100, pad = Math.round(64 * S), W = geo.w + pad * 2, H = geo.h + pad * 2;
  // Numara etiketleri: ark merkezinden dışarı doğru, dişin dışına
  const keys = Object.keys(geo.teeth).map(Number).sort((a, b) => a - b);
  const centre = up => {
    const ys = keys.filter(k => (k < 300) === up).map(k => geo.teeth[k].c[1]);
    return [geo.w / 2, ys.reduce((s, y) => s + y, 0) / ys.length];
  };
  const cu = centre(true), cl = centre(false);
  const label = k => {
    const [x, y] = geo.teeth[k].c, [cx, cy] = k < 300 ? cu : cl;
    let dx = x - cx, dy = y - cy;
    // Arka dişler (iki çene arasındaki boşluğa bakanlar) yatay olarak dışa yazılır: üst ve alt numaralar çakışmaz
    if ((k < 300 && dy > 0) || (k > 300 && dy < 0)) dy = 0;
    const L = Math.hypot(dx, dy) || 1; dx /= L; dy /= L;
    const ty = toothType(k, cat), off = (ty === 'c' ? 60 : ty === 'm' || (k % 100 === 8 && k < 300) ? 66 : 52) * S;
    return [Math.round(x + dx * off + pad), Math.round(y + dy * off + pad)];
  };
  const svg = `<svg class="vzd-svg" viewBox="0 0 ${W} ${H}" role="group" aria-label="${esc(t(cat ? 'Kedi diş şeması' : 'Köpek diş şeması'))}">
    <defs><filter id="vzdGlow" x="-30%" y="-30%" width="160%" height="160%"><feGaussianBlur stdDeviation="3.2" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter></defs>
    <image href="${ASSET}${sp}.webp" x="${pad}" y="${pad}" width="${geo.w}" height="${geo.h}" preserveAspectRatio="none"/>
    <g transform="translate(${pad} ${pad})">${keys.map((k, i) => `<path class="vzd-tooth" data-tooth="${k}" data-type="${toothType(k, cat)}" d="${geo.teeth[k].d}" style="--i:${i}" tabindex="${opts.locked ? -1 : 0}" role="button" aria-label="${k}"/>`).join('')}</g>
    ${keys.map(k => { const [x, y] = label(k); return `<g class="vzd-num" data-num="${k}" transform="translate(${x} ${y}) scale(${S.toFixed(3)})"><rect x="-26" y="-16" width="52" height="32" rx="16"/><text y="5">${k}</text></g>`; }).join('')}
    <text class="vzd-jaw" x="${W / 2}" y="${cu[1] + pad + 10}">${esc(t('Üst çene'))}</text>
    <text class="vzd-jaw" x="${W / 2}" y="${cl[1] + pad + 40}">${esc(t('Alt çene'))}</text>
  </svg>`;
  const legend = Object.entries(TYPE_NAME).map(([k, n]) => `<span class="vzd-type" style="--c:${TYPE_COLOR[k]}"><i></i>${esc(t(n))} <b data-type-count="${k}"></b></span>`).join('');
  const modes = opts.locked ? '' : `<div class="vzd-modes" role="radiogroup" aria-label="${esc(t('İşaretlenecek durum'))}">${statuses.map(([k, c], i) => `<button type="button" role="radio" aria-checked="${i ? 'false' : 'true'}" class="vzd-mode" data-mode="${esc(k)}" style="--c:${c}"><i></i><span>${esc(t(k))}</span><b data-count="${esc(k)}"></b></button>`).join('')}</div>`;
  const d = opts.dialog('Diş şeması', `<div class="vzd" data-species="${sp}">
    <div class="vzd-stage"><div class="vzd-top"><div class="vzd-badge"><span class="vzd-ico">${cat ? '🐱' : '🐶'}</span><div><strong>${esc(t(cat ? 'Kedi' : 'Köpek'))} · ${cat ? 30 : 42} ${esc(t('diş'))}</strong><small>${esc(cat ? '2 × (I 3/3 · C 1/1 · P 3/2 · M 1/1) = 30' : '2 × (I 3/3 · C 1/1 · P 4/4 · M 2/3) = 42')}</small></div></div>
      <div class="vzd-views" role="tablist"><button type="button" role="tab" aria-selected="true" data-view="status">${esc(t('Durumlar'))}</button><button type="button" role="tab" aria-selected="false" data-view="type">${esc(t('Diş tipleri'))}</button></div></div>
      ${svg}<div class="vzd-tip" hidden></div></div>
    <aside class="vzd-side">
      ${opts.locked ? '' : `<p class="vzd-hint">${esc(t('Durumu seçin, sonra görsel üzerindeki dişe dokunun. Aynı duruma tekrar dokunmak dişi sağlam yapar.'))}</p>`}
      ${modes}
      <div class="vzd-legend">${legend}</div>
      <div class="vzd-health"><div class="vzd-ring"><svg viewBox="0 0 42 42"><circle cx="21" cy="21" r="17"/><circle class="vzd-ring-v" cx="21" cy="21" r="17"/></svg><b></b></div><div><strong>${esc(t('Sağlam diş'))}</strong><small class="vzd-health-t"></small></div></div>
      <div class="vzd-sum" aria-live="polite"></div>
      <label class="vzd-note">${esc(t('Diş muayenesi notu'))}<textarea rows="3"${opts.locked ? ' disabled' : ''}>${esc(opts.note)}</textarea></label>
      <div class="form-actions">${opts.locked ? '' : opts.button('Uygula', 'data-vzd-ok', 'check', 'primary') + opts.button('Tümünü sağlam yap', 'data-vzd-clear', '', 'ghost')}${opts.button(opts.locked ? 'Kapat' : 'Vazgeç', 'value="close"', '', 'ghost')}</div>
    </aside></div>`);
  d.classList.add('vzd-dialog');
  // Tanıtım, hazırlanmış diş sayfasının üstünde oynar; sayfanın giriş animasyonu görsel küçülürken başlar
  if (opts.intro !== false) {
    const root = d.querySelector('.vzd'); root.classList.add('vzd-wait');
    playIntro(t, () => root.classList.remove('vzd-wait'));
  }
  const color = s => (statuses.find(([k]) => k === s) || [])[1] || '';
  const tip = d.querySelector('.vzd-tip'), stage = d.querySelector('.vzd-stage');
  const paint = () => {
    d.querySelector('.vzd').dataset.view = view;
    d.querySelectorAll('.vzd-tooth').forEach(p => {
      const k = p.dataset.tooth, s = data[k] || '';
      p.classList.toggle('on', !!s);
      p.style.setProperty('--c', view === 'type' ? TYPE_COLOR[p.dataset.type] : color(s) || 'transparent');
      p.setAttribute('aria-label', k + ' · ' + toothInfo(+k, cat, t) + ' · ' + t(s || 'Sağlam'));
      p.setAttribute('aria-pressed', String(!!s));
    });
    d.querySelectorAll('.vzd-num').forEach(g => { const s = data[g.dataset.num]; g.classList.toggle('on', !!s); g.style.setProperty('--c', color(s) || ''); });
    d.querySelectorAll('[data-count]').forEach(b => { const n = Object.values(data).filter(v => v === b.dataset.count).length; b.textContent = n || ''; });
    d.querySelectorAll('[data-type-count]').forEach(b => { b.textContent = keys.filter(k => toothType(k, cat) === b.dataset.typeCount).length; });
    const marked = keys.filter(k => data[k]).length, ok = keys.length - marked;
    d.querySelector('.vzd-health b').textContent = ok;
    d.querySelector('.vzd-health-t').textContent = t('{n} / {t} diş sağlam').replace('{n}', ok).replace('{t}', keys.length);
    d.querySelector('.vzd-ring-v').style.strokeDasharray = `${(ok / keys.length) * 106.8} 106.8`;
    const list = keys.filter(k => data[k]);
    d.querySelector('.vzd-sum').innerHTML = list.length ? list.map(k => `<button type="button" class="vzd-chip" data-focus="${k}" style="--c:${color(data[k])}"><b>${k}</b>${esc(t(data[k]))}</button>`).join('') : `<span class="vzd-empty">✓ ${esc(t('Tüm dişler sağlam işaretli.'))}</span>`;
  };
  paint();
  const setTooth = k => {
    if (opts.locked) return;
    data[k] === mode ? delete data[k] : (data[k] = mode);
    if (view === 'type') { view = 'status'; d.querySelectorAll('[data-view]').forEach(x => x.setAttribute('aria-selected', String(x.dataset.view === view))); }
    paint();
    const p = d.querySelector(`.vzd-tooth[data-tooth="${k}"]`);
    p?.animate?.([{transform: 'scale(1)'}, {transform: 'scale(1.18)'}, {transform: 'scale(1)'}], {duration: 420, easing: 'cubic-bezier(.3,1.6,.5,1)'});
  };
  d.querySelectorAll('[data-mode]').forEach(b => b.addEventListener('click', () => { mode = b.dataset.mode; d.querySelectorAll('[data-mode]').forEach(x => x.setAttribute('aria-checked', String(x === b))); }));
  d.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => { view = b.dataset.view; d.querySelectorAll('[data-view]').forEach(x => x.setAttribute('aria-selected', String(x === b))); paint(); }));
  d.querySelector('.vzd-svg').addEventListener('click', e => { const el = e.target.closest('[data-tooth],[data-num]'); if (el) setTooth(el.dataset.tooth || el.dataset.num); });
  d.querySelector('.vzd-svg').addEventListener('keydown', e => { const el = e.target.closest('[data-tooth]'); if (el && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); setTooth(el.dataset.tooth); } });
  const show = (el, x, y) => {
    const k = el.dataset.tooth || el.dataset.num, s = data[k];
    tip.innerHTML = `<b>${k}</b> ${esc(toothInfo(+k, cat, t))}<span style="--c:${color(s) || '#22c55e'}">${esc(t(s || 'Sağlam'))}</span>`;
    tip.hidden = false;
    const r = stage.getBoundingClientRect();
    tip.style.left = Math.min(Math.max(8, x - r.left + 14), r.width - tip.offsetWidth - 8) + 'px';
    tip.style.top = Math.max(8, y - r.top - tip.offsetHeight - 12) + 'px';
    d.querySelectorAll('.hot').forEach(n => n.classList.remove('hot'));
    d.querySelectorAll(`[data-tooth="${k}"],[data-num="${k}"]`).forEach(n => n.classList.add('hot'));
  };
  d.querySelector('.vzd-svg').addEventListener('pointermove', e => { const el = e.target.closest('[data-tooth],[data-num]'); el ? show(el, e.clientX, e.clientY) : (tip.hidden = true, d.querySelectorAll('.hot').forEach(n => n.classList.remove('hot'))); });
  d.querySelector('.vzd-svg').addEventListener('pointerleave', () => { tip.hidden = true; d.querySelectorAll('.hot').forEach(n => n.classList.remove('hot')); });
  d.querySelector('.vzd-svg').addEventListener('focusin', e => { const el = e.target.closest('[data-tooth]'); if (el) { const r = el.getBoundingClientRect(); show(el, r.right, r.top); } });
  d.querySelector('.vzd-sum').addEventListener('click', e => {
    const b = e.target.closest('[data-focus]'); if (!b) return;
    const p = d.querySelector(`.vzd-tooth[data-tooth="${b.dataset.focus}"]`);
    p?.scrollIntoView?.({block: 'center', behavior: reduced() ? 'auto' : 'smooth'});
    p?.animate?.([{filter: 'brightness(1)'}, {filter: 'brightness(1.8)'}, {filter: 'brightness(1)'}], {duration: 900, iterations: 2});
  });
  d.querySelector('[data-vzd-clear]')?.addEventListener('click', () => { for (const k of Object.keys(data)) delete data[k]; paint(); });
  d.querySelector('[data-vzd-ok]')?.addEventListener('click', () => { opts.onApply({...data}, d.querySelector('.vzd-note textarea').value.trim()); d.close(); });
  return d;
}
