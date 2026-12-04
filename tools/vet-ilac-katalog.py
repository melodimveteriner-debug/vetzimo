#!/usr/bin/env python3
"""Tarım ve Orman Bakanlığı ruhsatlı veteriner ilaç listesi + Ürün Özellikleri Özeti (ÜÖÖ) metinlerinden VetZimo katalog verisi üretir.

Kullanım:  python3 -I tools/vet-ilac-katalog.py <liste.json> <txt klasörü> <çıktı.json.gz>
- liste.json: hbs.tarbil.gov.tr/Receipt/SearchProduct sonuç tablosundan çıkarılan satırlar (ad, yollar, şekil, grup, ATCvet, türler, etkin maddeler, ruhsat sahibi, ÜÖÖ kimliği).
- txt klasörü: her ÜÖÖ PDF'inin `pdftotext -enc UTF-8` çıktısı (<urunId>.txt). PDF'ler saklanmaz.
Otomatik okunan sayılar (arınma, doz, konsantrasyon) her zaman özgün bölüm metniyle birlikte saklanır; ekranda "prospektüsle doğrulayın" notuyla gösterilir.
"""
import gzip, hashlib, json, os, re, sys, unicodedata

SP_WORDS = [
    (r"s[ıi]ğ[ıi]r\w*|inek\w*|buza[ğg][ıi]\w*|dana\w*|d[üu]ve\w*|tosun\w*|boğa\w*", "sigir"),
    (r"manda\w*", "manda"),
    (r"koyun\w*|kuzu\w*|ko[çc]\b|ko[çc]lar\w*", "koyun"),
    (r"ke[çc]i\w*|o[ğg]lak\w*|teke\w*", "keci"),
    (r"tavuk\w*|pili[çc]\w*|hindi\w*|kanatl[ıi]\w*|kaz\b|ördek\w*|bıldırcın\w*|yumurtac\w*|broyler\w*|damızlık tavuk\w*", "kanatli"),
    (r"\bat\b|atlar\w*|tay\b|taylar\w*|e[şs]ek\w*|kat[ıi]r\w*|equid\w*", "at"),
    (r"domuz\w*", "domuz"),
    (r"kedi\w*|k[öo]pek\w*|tav[şs]an\w*|bal[ıi]k\w*|ar[ıi]\b|ar[ıi]lar\w*|deve\w*", "diger"),
]
SP_RE = re.compile("|".join(f"(?P<g{i}>{p})" for i, (p, _) in enumerate(SP_WORDS)), re.I)
FOOD = {"sigir", "manda", "koyun", "keci"}
NUM = r"(\d+(?:[.,]\d+)?|s[ıi]f[ıi]r)"
WD_RE = re.compile(NUM + r"\s*(?:(?:-|–|ila|veya)\s*" + NUM + r"\s*)?(g[üu]n|saat|sa\b|sağım|sa[ğg][ıi]m|hafta)", re.I)
MEAT_RE = re.compile(r"\bet(i|ler|leri|te)?\b|sakatat|kesim|kesime|yenilebilir doku|doku", re.I)
MILK_RE = re.compile(r"s[üu]t", re.I)
EGG_RE = re.compile(r"yumurta", re.I)
HONEY_RE = re.compile(r"\bbal\b", re.I)
TREAT_RE = re.compile(r"\s*(?:\([^)]{0,30}\)\s*)?(?:uygula|tedavi|(?:s[üu]re\s*(?:ile|yle)|s[üu]reyle|boyunca)\s+(?:[a-zçğıöşü]+\s+){0,3}(?:uygula|tedavi|g[üu]nde|veril|kullan|devam)|kadar\s+uygula|ara\s*ile|arayla|aral[ıi]kla|ara\s*ara)", re.I)
NEG_RE = re.compile(r"kullan[ıi]lmaz|kullan[ıi]lmamal[ıi]|uygulanmaz|uygulanmamal[ıi]|kullan[ıi]m[ıi] uygun de[ğg]il|izin verilmez", re.I)

ROUTE_WORDS = [
    (r"kas\s*i[çc]i|intramusk|(?-i:\b(?:I\.M\.|i\.m\.|IM)(?![A-Za-zçğıöşü]))", "IM"),
    (r"deri\s*alt[ıi]|subkutan|(?-i:\b(?:S\.C\.|s\.c\.|SC|SK)(?![A-Za-zçğıöşü]))", "SC"),
    (r"damar\s*i[çc]i|intraven|(?-i:\b(?:I\.V\.|i\.v\.|IV)(?![A-Za-zçğıöşü]))", "IV"),
    (r"a[ğg][ıi]z\s*yolu|a[ğg][ıi]zdan|\boral\b|per\s*os|i[çc]me\s*suyu|yem\w*\s*(ile|ilave|kar[ıi][şs])|yeme kat", "PO"),
    (r"meme\s*i[çc]i|intramamm|meme\s*ba[şs][ıi]\w*\s*kanal", "IMM"),
    (r"intrauterin|uterus\s*i[çc]i|rahim\s*i[çc]i", "Intrauterin"),
    (r"intravajinal|vajina", "Intravajinal"),
    (r"pour[\s-]*on|s[ıi]rta\s*d[öo]k|s[ıi]rt\s*[çc]izgisi\w*\s*(boyunca)?\s*d[öo]k", "Pour-on"),
    (r"spot[\s-]*on", "Spot-on"),
    (r"deri\s*i[çc]i|intradermal", "ID"),
    (r"intraperiton|periton\s*i[çc]i", "IP"),
    (r"eklem\s*i[çc]i|intraartik", "Intraartiküler"),
    (r"burun\s*i[çc]i|intranaz|nazal", "Intranazal"),
    (r"g[öo]z\w*\s*(damla|i[çc]i)|\bokül|konjonktiv", "Göz"),
    (r"kulak\w*\s*(damla|i[çc]i)|\botik\b|kulak kanal", "Kulak"),
    (r"banyo|dald[ıi]rma|y[ıi]kama|s[ıi]vama|p[üu]sk[üu]rt|sprey|haricen|topikal|cilt [üu]zerine|deriye|yara [üu]zerine|lokal olarak", "Topikal"),
]
ROUTE_RE = [(re.compile(p, re.I), c) for p, c in ROUTE_WORDS]
SITE_ROUTE = {"enjeksiyon": [], "oral": ["PO"], "intramammaryel": ["IMM"], "meme içi": ["IMM"], "intrauterin": ["Intrauterin"], "topikal": ["Topikal"],
              "kutanöz": ["Topikal"], "dermal": ["Topikal"], "pour-on": ["Pour-on"], "spot-on": ["Spot-on"], "intravajinal": ["Intravajinal"], "oküler": ["Göz"],
              "otik": ["Kulak"], "nazal": ["Intranazal"], "intramüsküler": ["IM"], "subkutan": ["SC"], "intravenöz": ["IV"]}

HEADS = [("1", r"VETER[İI]NER\s+TIBB[İI]\s+[ÜU]R[ÜU]N[ÜU]N\s+[İI]SM[İI]|[ÜU]R[ÜU]N[ÜU]N\s+ADI|[İI]SM[İI]"),
         ("2", r"KAL[İI]TAT[İI]F"), ("3", r"FARMAS[ÖO]T[İI]K\s+[ŞS]EK[İI]L"), ("4", r"KL[İI]N[İI]K\s+[ÖO]ZELL"),
         ("4.1", r"Hedef"), ("4.2", r"(Her\s+bir\s+hedef\s+t[üu]r\s+i[çc]in\s+)?[Kk]ullan[ıi]m\s+(alan|endikasyon|yeri|amac)|Endikasyon"), ("4.3", r"Kontrendikasyon|Kontraendikasyon"),
         ("4.4", r"(Her\s+bir\s+hedef\s+t[üu]r\s+i[çc]in\s+)?[Öö]zel\s+uyar"), ("4.5", r"Kullan[ıi]m[ıa]\s+ili[şs]kin|Kullan[ıi]mla\s+ilgili|[Öö]zel\s+[öo]nlem"),
         ("4.6", r"[İi]stenmeyen|Advers|Yan\s+etki"), ("4.7", r"Gebelik|Laktasyon"), ("4.8", r"[Ee]tkile[şs]im"),
         ("4.9", r"Doz|Kullan[ıi]m\s+miktar|Uygulama\s+(miktar|yolu|[şs]ekli)"), ("4.10", r"Doz\s+a[şs][ıi]m"), ("4.11", r"[Aa]r[ıi]nma|[Bb]ekleme\s+s[üu]re|[Kk]al[ıi]nt[ıi]"),
         ("5", r"FARMAKOLOJ"), ("6", r"FARMAS[ÖO]T[İI]K\s+[ÖO]ZELL"), ("6.1", r"Yard[ıi]mc[ıi]"), ("6.2", r"Ge[çc]imsiz"), ("6.3", r"Raf"),
         ("6.4", r"(Muhafaza|Saklama|Depolama)"), ("6.5", r"(Birincil|[İi][çc])\s+ambalaj|Ambalaj"), ("6.6", r"(Kullan[ıi]lm[ıi][şs]|[İi]mha|Arta)"),
         ("7", r"PAZARLAMA\s+[İI]ZN[İI]\s+SAH|RUHSAT\s+SAH"), ("8", r"PAZARLAMA\s+[İI]ZN[İI]\s+(NUMARASI|NO)|RUHSAT\s+(NUMARASI|NO)"),
         ("9", r"(PAZARLAMA\s+[İI]ZN[İI]N[İI]N|RUHSAT)\w*\s+[İI]LK"), ("10", r"METN[İI]N|METİN|METIN|REV[İI]ZYON|DE[ĞG][İI][ŞS][İI]KL[İI]K\s+TAR")]


def norm(s):
    return unicodedata.normalize("NFC", s or "")


def clean(s, limit=6000):
    s = re.sub(r"[ \t ]+", " ", s)
    s = re.sub(r"\n\s*\n+", "\n", s)
    s = re.sub(r"(?m)^\s*\d+\s*$", "", s)  # tek başına sayfa numaraları
    s = re.sub(r"\n{2,}", "\n", s).strip()
    # Satır içi kırılmaları birleştir: küçük harf / virgülle devam eden satırlar
    lines = s.split("\n")
    out = []
    for ln in lines:
        ln = ln.strip()
        if out and ln and (re.match(r"^[a-zçğıöşü(,;]", ln) or re.search(r"[,;a-zçğıöşü–-]$", out[-1]) and not re.match(r"^(\d|[-•●▪*]|[A-ZÇĞİÖŞÜ][a-zçğıöşü]+\s*:)", ln)):
            out[-1] += " " + ln
        else:
            out.append(ln)
    s = "\n".join(x for x in out if x)
    return s[:limit].strip()


def sections(txt):
    """ÜÖÖ bölümlerini sırayla bulur. Prospektüs/kullanma talimatı kısmı kesilir."""
    t = norm(txt).replace("\f", "\n")
    cut = re.search(r"\n\s*(PROSPEKT[ÜU]S|KULLANMA\s+TAL[İI]MATI|ETİKET\s+B[İI]LG[İI]LER[İI])\s*\n", t[800:])
    if cut:
        t = t[:800 + cut.start()]
    pos = 0
    found = []
    for num, pat in HEADS:
        n = re.escape(num) + (r"\.?" if "." not in num else r"\.?")
        rx = re.compile(r"(?m)^\s*" + n + r"(?!\d)\s*[\.\-:)]?\s*[^\n]{0,60}?(" + pat + r")", re.I)
        m = rx.search(t, pos)
        if m and m.start() - pos < 40000:
            found.append((num, m.start(), m.end()))
            pos = m.end()
    out = {}
    for i, (num, s, e) in enumerate(found):
        end = found[i + 1][1] if i + 1 < len(found) else len(t)
        body = t[e:end]
        body = re.sub(r"^[^\n]*\n", lambda mm: "" if len(mm.group(0)) < 120 else mm.group(0), body, count=1)  # başlığın kalan kısmı
        out[num] = body
    return out


TITLE_HEADS = [  # numarasız / eski prospektüs biçimi: satır başı başlıkları (özelden genele sıra)
    ("4.10", r"doz\s*a[şs][ıi]m|zehirlenme|antidot"), ("4.11", r"(ila[çc]\s+)?kal[ıi]nt[ıi]|ar[ıi]nma|bekleme\s+s[üu]re"),
    ("6.2", r"ge[çc]imsizlik"), ("6.3", r"raf\s+[öo]mr"), ("6.4", r"saklama|muhafaza|depolama"), ("6.5", r"(ticari\s+)?takdim|ambalaj"),
    ("4.1", r"hedef\s+t[üu]r"), ("4.3", r"kontr[ae]?\s*endikasyon"), ("4.6", r"yan\s+etki|istenmeyen|advers"), ("4.7", r"gebelik|laktasyon"),
    ("4.8", r"(ila[çc]|di[ğg]er)\w*\s+etkile[şs]im|etkile[şs]im"), ("4.9", r"kullan[ıi]m\s+(şekli|[şs]ekli|miktar|dozu)|doz(u|aj|lam)|uygulama\s+(şekli|[şs]ekli|yolu|miktar)"),
    ("4.2", r"kullan[ıi]m\s+(saha|alan|yeri|amac)|endikasyon"), ("4.4", r"[öo]zel\s+uyar|uyar[ıi]lar"), ("4.5", r"dikkat\s+edilecek|[öo]zel\s+(husus|[öo]nlem)|[öo]nlemler"),
    ("2", r"bile[şs]im|kalitatif|form[üu]l"), ("3", r"farmas[öo]tik\s+[şs]ek")]


def sections_by_title(t):
    pos = []
    for m in re.finditer(r"(?m)^[ \t]*(?:\d+(?:\.\d+)*\.?\s*)?([^\n]{2,90})$", t):
        line = m.group(1).strip()
        if len(line) > 90 or len(line) < 3:
            continue
        upper = sum(1 for c in line if c.isupper()) >= 0.6 * max(1, sum(1 for c in line if c.isalpha()))
        if not (upper or line.endswith(":") or len(line) < 60):
            continue
        low = line.lower().replace("İ".lower(), "i")
        for key, pat in TITLE_HEADS:
            if re.match(r"(" + pat + r")", low, re.I) or (upper and re.search(pat, low, re.I) and len(line) < 70):
                pos.append((m.start(), m.end(), key))
                break
    out = {}
    pos.sort()
    for i, (st, en, key) in enumerate(pos):
        end = pos[i + 1][0] if i + 1 < len(pos) else len(t)
        body = t[en:end].strip()
        if key not in out and body:
            out[key] = body
    return out


def species_in(text):
    res = []
    for m in SP_RE.finditer(text):
        for i, (_, code) in enumerate(SP_WORDS):
            if m.group(f"g{i}"):
                res.append((m.start(), m.end(), code))
                break
    return res


def val_hours(a, b, unit):
    def f(x):
        if x is None:
            return None
        if re.match(r"s[ıi]f[ıi]r", x, re.I):
            return 0.0
        return float(x.replace(",", "."))
    v = max(x for x in (f(a), f(b)) if x is not None)
    u = unit.lower()
    if u.startswith("g"):
        return int(round(v * 24))
    if u.startswith("haf"):
        return int(round(v * 7 * 24))
    if u.startswith("sa") and ("ğ" in u or "g" in u[1:]) and "saat" not in u:
        return int(round(v * 12))  # sağım = 12 saat
    return int(round(v))


def withdrawal(text, targets):
    """4.11 metninden tür bazında et/süt arınması (saat). Döner: {tür: {meat, milk, meatAll, milkAll, milkBanned}}.
    Aynı tür için birden çok değer (yol/süre bağımlı) varsa en uzunu önerilir, hepsi *All listesinde tutulur."""
    t = re.sub(r"\s+", " ", text)
    t = re.sub(r"(\d)\s*\.\s*(\d)", r"\1,\2", t)
    t = re.sub(r"[“”\"'’‘]+\s*(\d+)\s*[“”\"'’‘]+", r"\1", t)
    t = re.sub(r"(\d+)\s*\(\s*s[ıi]f[ıi]r\s*\)", r"\1", t, flags=re.I)
    t = re.sub(r"s[ıi]f[ıi]r\s*\(?\s*0\s*\)?", "0", t, flags=re.I)
    t = re.sub(r"\(\s*(\d+)\s*\)\s*(g[üu]n|saat)", r"\1 \2", t, flags=re.I)
    # "sığırlar 92, koyun ve keçiler 45 gün" / "tavuklar 5, hindiler 12, buzağılar 7 gün": birimsiz sayı sonraki birimi alır
    rx_unitless = re.compile(r"(\d+(?:,\d+)?)(?=\s*,\s*[A-Za-zÇĞİÖŞÜçğıöşü][A-Za-zÇĞİÖŞÜçğıöşü ]{0,45}?\s(\d+(?:,\d+)?)\s*(g[üu]n|saat)\b)(?!\s*(?:g[üu]n|saat|sa[ğg][ıi]m|hafta|mg|ml|kg|%))")
    for _ in range(6):
        t2 = rx_unitless.sub(lambda mm: mm.group(1) + " " + mm.group(3), t)
        if t2 == t:
            break
        t = t2
    sentences = [s.strip() for s in re.split(r"(?<=[.;])\s+(?=[A-ZÇĞİÖŞÜ0-9\"“])|\s(?=(?:[A-ZÇĞİÖŞÜ][a-zçğıöşü]+(?:lar|ler)?\s*:))", t) if s.strip()]
    res = {}
    last_sp = None
    last_kind = None

    def put(sps, kinds, h):
        for sp in sps:
            if sp not in FOOD:
                continue
            d = res.setdefault(sp, {})
            for kind in kinds:
                if kind not in ("meat", "milk"):
                    continue
                d[kind] = max(d.get(kind, -1), h)
                al = d.setdefault(kind + "All", [])
                if h not in al:
                    al.append(h)

    def kinds_near(seg_before, seg_after):
        """Önce: et/sakatat/süt/yumurta/bal (kesim fiili önceki cümleciğe aittir); sonra: hepsi. En yakın anahtar kazanır, önce gelen hafif öncelikli."""
        cand = []
        for rx, k, both in ((MILK_RE, "milk", True), (re.compile(r"\bet(i|ler|leri|te)?\b|sakatat|yenilebilir doku", re.I), "meat", True),
                            (re.compile(r"kesim", re.I), "meat", False), (EGG_RE, "egg", True), (HONEY_RE, "honey", True)):
            if both:
                for mm in rx.finditer(seg_before):
                    cand.append((len(seg_before) - mm.end(), k, "b"))
            for mm in rx.finditer(seg_after):
                cand.append((mm.start() * 1.3 + 2, k, "a"))
        if not cand:
            return []
        # "Et, süt ve yumurta için" / "et ve süt için": liste hâlindeki türlerin hepsi
        KW = r"(?:\bet(?:i|ler)?\b|sakatat|s[üu]t(?:[üu]|ler)?\b|yumurta\w*|\bbal\b)"
        LIST = KW + r"(?:\s*(?:,|/|\bve\b|\bile\b)\s*" + KW + r")+"
        for seg, tail in ((seg_before[-70:], True), (seg_after[:70], False)):
            mm = None
            for x in re.finditer(LIST, seg, re.I):
                mm = x if tail else (mm or x)
            if mm and ((tail and len(seg) - mm.end() < 30) or (not tail and mm.start() < 30)):
                ks = []
                if re.search(r"\bet|sakatat", mm.group(0), re.I): ks.append("meat")
                if re.search(r"s[üu]t", mm.group(0), re.I): ks.append("milk")
                if ks:
                    return ks
        cand.sort()
        best = cand[0]
        out = [best[1]]
        # "et ve süt için 0 gün" / "süt ve et": iki tür birlikte
        for c in cand[1:]:
            if c[2] == best[2] and abs(c[0] - best[0]) <= 14 and c[1] not in out and c[1] in ("meat", "milk") and best[1] in ("meat", "milk"):
                seg = seg_before if best[2] == "b" else seg_after
                if re.search(r"(\bet\b|sakatat)(?:\s*(?:,|/|\bve\b|\bile\b)\s*|\s+)(?:sakatat\s*(?:,|/|\bve\b)?\s*)?s[üu]t|s[üu]t(?:\s*(?:,|/|\bve\b|\bile\b)\s*|\s+)(?:\bet\b|sakatat)", seg, re.I):
                    out.append(c[1])
        return out

    for s in sentences:
        nums = [m for m in WD_RE.finditer(s) if not TREAT_RE.match(s, m.end()) and not re.search(r"\(\s*$", s[max(0, m.start() - 3):m.start()])]
        sps = species_in(s)
        if not nums:
            if MILK_RE.search(s) and NEG_RE.search(s) and not re.search(r"yumurta", s, re.I) and re.search(r"t[üu]ketim|insan|sa[ğg]mal|laktasyon|s[üu]t veren|s[üu]t[üu] i[çc]in|s[üu]t [üu]ret", s, re.I):
                who = [c for _, _, c in sps if c in FOOD] or [x for x in targets if x in FOOD]
                for sp in who:
                    res.setdefault(sp, {})["milkBanned"] = True
            if sps:
                last_sp = [c for _, _, c in sps]
            continue
        first = nums[0].start()
        before_mode = any(st < first for st, _, _ in sps)
        pending = []
        prev_end = 0
        sent_kind = None
        milk_set = False
        for i, m in enumerate(nums):
            nxt = nums[i + 1].start() if i + 1 < len(nums) else len(s)
            seg_before = s[prev_end:m.start()]
            seg_after = s[m.end():nxt]
            if before_mode:
                cand = [c for st, en, c in sps if prev_end <= st < m.start()]
                if not cand and len(seg_before) > 25:
                    cand = [c for st, en, c in sps if m.end() <= st < nxt]
            else:
                cand = [c for st, en, c in sps if m.end() <= st < nxt]
            if cand:
                last_sp = cand
            who = last_sp or [x for x in targets if x in FOOD]
            unit = m.group(3).lower()
            if re.match(r"sa[ğg][ıi]m", unit) or re.match(r"\s*\(\s*\d+\s*sa[ğg][ıi]m", seg_after, re.I):
                kinds = ["milk"]
            else:
                kinds = kinds_near(seg_before, seg_after)
            h = val_hours(m.group(1), m.group(2), m.group(3))
            if re.match(r"\s*\(\s*\d+\s*sa[ğg][ıi]m", seg_after, re.I) and unit.startswith("sa") and "ğ" not in unit:
                pass
            if not kinds:
                pending.append((list(who), h))
            else:
                sent_kind = sent_kind or kinds
                for pw, ph in pending:
                    put(pw, kinds, ph)
                pending = []
                put(who, kinds, h)
                last_kind = kinds
                milk_set = milk_set or "milk" in kinds
            prev_end = m.end()
            # "7 gün (14 sağım)" aynı süreyi iki kez saymasın
        for pw, ph in pending:
            if sent_kind or last_kind:
                put(pw, sent_kind or last_kind, ph)
            elif not MILK_RE.search(t) and not re.search(r"\bet\b|sakatat|kesim|yumurta|\bbal\b", t, re.I):
                put(pw, ["meat", "milk"], ph)  # "Sıfır (0) gündür." gibi türsüz/kapsamlı ifade
        if not milk_set and MILK_RE.search(s) and re.search(r"kullan[ıi]lmaz|kullan[ıi]lmamal|uygulanmaz|uygulanmamal", s, re.I) and re.search(r"t[üu]ketim|insan|sa[ğg]mal|laktasyon|s[üu]t veren", s, re.I):
            who = [c for _, _, c in sps if c in FOOD] or [x for x in targets if x in FOOD]
            for sp in who:
                res.setdefault(sp, {})["milkBanned"] = True
    for sp in list(res):
        for k in ("meatAll", "milkAll"):
            if k in res[sp]:
                res[sp][k] = sorted(res[sp][k])
                if len(res[sp][k]) < 2:
                    del res[sp][k]
        if "meat" not in res[sp] and "milk" not in res[sp] and not res[sp].get("milkBanned") and not res[sp].get("foodBanned"):
            del res[sp]
    return res


def target_species(*texts):
    out = []
    for t in texts:
        for _, _, c in species_in(t or ""):
            if c not in out:
                out.append(c)
    return out


def routes_of(text, site):
    out = []
    for rx, c in ROUTE_RE:
        if rx.search(text or "") and c not in out:
            out.append(c)
    for w in re.split(r"\s*,\s*", (site or "").lower()):
        for k, v in SITE_ROUTE.items():
            if k in w:
                for c in v:
                    if c not in out:
                        out.append(c)
    return out


DOSE_MGKG = re.compile(r"(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila|ile)\s*(\d+(?:[.,]\d+)?)\s*)?(mg|µg|μg|mcg|g|IU|IÜ|İU|UI|ünite|ü)\s*(?:[a-zçğıöşü ]{0,40}?)?\s*/\s*kg", re.I)
DOSE_MGKG2 = re.compile(r"(?:kg\s*(?:canl[ıi]\s*a[ğg][ıi]rl[ıi][ğg][ıi]?|v[üu]cut\s*a[ğg][ıi]rl[ıi][ğg][ıi]?|c\.?\s*a\.?|v\.?\s*a\.?)?\s*(?:ba[şs][ıi]na|i[çc]in)\s*)(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila)\s*(\d+(?:[.,]\d+)?)\s*)?(mg|µg|μg|mcg|IU|IÜ|İU)\b", re.I)
DOSE_ML_PER = re.compile(r"(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila)\s*(\d+(?:[.,]\d+)?)\s*)?(ml|mL|cc|g|gr|tablet|bolus)\s*(?:\w+\s*){0,2}?(?:/|her|ba[şs][ıi]na)?\s*(\d+(?:[.,]\d+)?)\s*kg", re.I)
DOSE_PER_KG_ML = re.compile(r"(?:her\s*)?(\d+(?:[.,]\d+)?)\s*kg\s*(?:canl[ıi]\s*|v[üu]cut\s*)?(?:a[ğg][ıi]rl[ıi][ğg][ıi]?[na]?\s*|c\.?\s*a\.?\s*)?(?:i[çc]in|ba[şs][ıi]na)?\s*(?:g[üu]nde\s*|tek\s*doz\s*(?:olarak\s*)?|toplam\s*|yakla[şs][ıi]k\s*)?(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila)\s*(\d+(?:[.,]\d+)?)\s*)?(ml|mL|cc|g|gr|tablet|bolus)", re.I)
DOSE_ML_KG = re.compile(r"(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila)\s*(\d+(?:[.,]\d+)?)\s*)?(ml|mL)\s*/\s*kg", re.I)
FIXED = re.compile(r"(?:hayvan\s*ba[şs][ıi]na|ba[şs]\s*ba[şs][ıi]na|her\s*(?:bir\s*)?(?:meme|lob|hayvan)\w*\s*(?:i[çc]in|e|a)?)\s*(\d+(?:[.,]\d+)?)\s*(?:(?:-|–|ila)\s*(\d+(?:[.,]\d+)?)\s*)?(ml|mL|g|tablet|bolus|doz|t[üu]p|enjekt[öo]r|ş[ıi]r[ıi]nga|adet)", re.I)


def f2(x):
    return None if x is None else float(x.replace(",", "."))


def doses(text, targets):
    """4.9'dan doz satırları: [{sp, mgkg:[a,b], unit, mlkg:[a,b], fixed:[a,b,unit], text}]"""
    t = re.sub(r"\s+", " ", text)
    t = re.sub(r"(\d)\s*\.\s*(\d)", r"\1,\2", t)
    sents = [s.strip() for s in re.split(r"(?<=[.;:])\s+(?=[A-ZÇĞİÖŞÜ•●▪-])|\s(?=[•●▪]\s)", t) if s.strip()]
    out = []
    ctx = None
    for s in sents:
        sp = [c for _, _, c in species_in(s)]
        if sp:
            ctx = sp
        e = {}
        m = DOSE_MGKG.search(s) or DOSE_MGKG2.search(s)
        if m:
            u = m.group(3)
            u = "µg" if u.lower() in ("µg", "μg", "mcg") else ("IU" if u.upper() in ("IU", "IÜ", "İU", "UI") or u.lower().startswith("ü") else u.lower())
            e["mgkg"] = [f2(m.group(1)), f2(m.group(2)) or f2(m.group(1))]
            e["unit"] = u
        m = DOSE_ML_KG.search(s)
        if m:
            e["mlkg"] = [f2(m.group(1)), f2(m.group(2)) or f2(m.group(1))]
        else:
            m = DOSE_PER_KG_ML.search(s)
            if m and f2(m.group(1)):
                kg = f2(m.group(1)); a = f2(m.group(2)); b = f2(m.group(3)) or a
                if m.group(4).lower() in ("ml", "cc"):
                    e["mlkg"] = [a / kg, b / kg]
                else:
                    e["perkg"] = [a / kg, b / kg, m.group(4).lower()]
            else:
                m = DOSE_ML_PER.search(s)
                if m and f2(m.group(4)):
                    kg = f2(m.group(4)); a = f2(m.group(1)); b = f2(m.group(2)) or a
                    if kg >= 1 and m.group(3).lower() in ("ml", "cc"):
                        e["mlkg"] = [a / kg, b / kg]
                    elif kg >= 1:
                        e["perkg"] = [a / kg, b / kg, m.group(3).lower()]
        m = FIXED.search(s)
        if m:
            e["fixed"] = [f2(m.group(1)), f2(m.group(2)) or f2(m.group(1)), m.group(3).lower()]
        if e:
            for k in ("mlkg", "perkg"):
                if k in e:
                    e[k] = [round(e[k][0], 5), round(e[k][1], 5)] + e[k][2:]
            sp_list = ctx or [x for x in targets if x in FOOD] or targets[:3]
            e["sp"] = list(dict.fromkeys(sp_list))
            # Dozun hangi etken maddeye ait olduğu (çok etkenli ürünlerde mL hesabı yalnız eşleşen etkenle yapılır)
            am = re.search(r"(\d+(?:[.,]\d+)?)\s*(?:mg|µg|IU)\s+([A-Za-zÇĞİÖŞÜçğıöşü][\wçğıöşü\- ]{2,40}?)\s*/\s*kg", s)
            if am:
                e["active"] = am.group(2).strip()
            e["text"] = s[:400]
            out.append(e)
    return out[:12]


COMP_LINE = re.compile(r"^(.{2,90}?)[\s\.…·_:–-]{1,40}(\d+(?:[.,]\d+)?(?:\s*[x×]\s*10\s*\^?\s*\d+)?)\s*(mg|g|µg|μg|mcg|IU|IÜ|İU|I\.U\.|ünite|ml|mL|%|milyon\s*IU|MIU)\b", re.I)


def composition(text):
    t = text
    per = None
    mm = re.search(r"(?:her|1)\s*(ml|mL|tablet|bolus|g|gram|kapsül|t[üu]p|enjekt[öo]r|ş[ıi]r[ıi]nga|doz|pipet|flakon|kg|litre|L)\b(?:['’]?\s*(?:de|da|te|ta|'de|'da|içinde|ihtiva))?", t, re.I)
    if mm:
        per = mm.group(1).lower().replace("gram", "g").replace("litre", "l")
    if re.search(r"100\s*(ml|mL)\b", t) and not per:
        per = "100 ml"
    act = []
    in_help = False
    prev = ""
    lines = []
    for ln in t.split("\n"):
        ln = ln.strip()
        if re.fullmatch(r"\d+(?:[.,]\d+)?\s*(mg|g|µg|μg|mcg|IU|IÜ|İU|ml|mL|%)\.?", ln, re.I) and prev and not re.search(r"\d\s*(mg|g|IU|ml)\b", prev, re.I):
            lines[-1] = prev + " " + ln
            prev = ""
            continue
        lines.append(ln)
        prev = ln
    for ln in lines:
        if re.search(r"yard[ıi]mc[ıi]|koruyucu|eksipiyan|excipient", ln, re.I):
            in_help = True
        if re.search(r"(aktif|etkin)\s*madde", ln, re.I):
            in_help = False
        if in_help:
            continue
        m = COMP_LINE.search(ln.strip())
        if m:
            name = re.sub(r"[\s\.…·_:–-]+$", "", m.group(1)).strip(" .:-")
            if len(name) < 2 or re.search(r"^(her|1)\s|\bher\b|\bml\b|şişe|i[çc]eren|[;]|toplam|^\d", name, re.I):
                continue
            act.append({"name": name[:80], "amount": m.group(2).replace(" ", ""), "unit": m.group(3)})
    return per, act[:8]


def packaging(text):
    vals = []
    t = re.sub(r"\s+", " ", text)
    for m in re.finditer(r"((?:\d+(?:[.,]\d+)?\s*(?:,|ve|veya|/|-)\s*)*\d+(?:[.,]\d+)?)\s*(ml|mL|L|lt|litre|g|gr|kg|tablet|bolus|doz|t[üu]p|enjekt[öo]r|ş[ıi]r[ıi]nga|pipet|kapsül|adet|flakon)\b", t, re.I):
        unit = m.group(2).lower().replace("gr", "g").replace("litre", "l").replace("lt", "l")
        for n in re.findall(r"\d+(?:[.,]\d+)?", m.group(1)):
            v = f"{n} {unit}"
            if v not in vals:
                vals.append(v)
    return vals[:12]


def flags(sec, targets):
    txt = " ".join(re.sub(r"\s+", " ", sec.get(k, "")) for k in ("4.3", "4.7", "4.11"))
    out = {}
    for s in re.split(r"(?<=[.;])\s+", txt):
        if not NEG_RE.search(s):
            continue
        if re.search(r"g[ıi]da\s+de[ğg]eri\s+olan|g[ıi]da\s+[üu]retimi\s+amac|g[ıi]da\s+amac[ıi]yla\s+yeti[şs]tiril|insan\s+t[üu]ketimine\s+sunulan\s+(?:et|hayvan)", s, re.I) and not species_in(s):
            for sp in FOOD:
                out.setdefault(sp, {})["foodBanned"] = True
            continue
        sps = [c for _, _, c in species_in(s) if c in FOOD] or [x for x in targets if x in FOOD]
        if re.search(r"gebe|gebelik", s, re.I) and not re.search(r"gebelikte\s+kullan[ıi]labilir|g[üu]venli", s, re.I):
            for sp in sps:
                out.setdefault(sp, {})["pregnantBanned"] = True
        if re.search(r"laktasyon|sa[ğg]mal|s[üu]t[üu]\s+insan|s[üu]t[üu]\s+t[üu]ketim|s[üu]t[üu]n[üu]n\s+insan|s[üu]t\s+[üu]reten|s[üu]t\s+veren", s, re.I):
            for sp in sps:
                out.setdefault(sp, {})["milkBanned"] = True
    return out


def main(liste, txtdir, outp):
    L = json.load(open(liste, encoding="utf-8"))
    items = []
    stats = {"toplam": 0, "uoo": 0, "arinma": 0, "doz": 0, "yol": 0, "bilesim": 0}
    seen_ids = set()
    for o in L:
        stats["toplam"] += 1
        name = norm(o["name"]).strip()
        rid = o["uid"] or ("x" + hashlib.sha1((name + "|" + o["holder"] + "|" + o["form"]).encode()).hexdigest()[:23])
        if rid in seen_ids: rid = (rid[:33] + "-" + str(len(seen_ids)))[:40]
        seen_ids.add(rid)
        site_sp = target_species(o["species"])
        it = {"id": rid[:40], "name": name, "form": norm(o["form"]), "routesSite": norm(o["routes"]), "group": norm(o["group"]), "atc": o["atc"].strip(),
              "speciesSite": norm(o["species"]), "actives": norm(o["actives"]), "holder": norm(o["holder"]), "sp": site_sp, "spc": False}
        path = os.path.join(txtdir, (o["uid"] or "-") + ".txt")
        if o["uid"] and os.path.exists(path) and os.path.getsize(path) > 200:
            raw = open(path, encoding="utf-8", errors="replace").read()
            sec = sections(raw)
            if len(sec) < 8 or "4.11" not in sec or "4.9" not in sec:
                alt = sections_by_title(norm(raw).replace("\f", "\n"))
                for k2, v2 in alt.items():
                    if k2 not in sec or len(sec[k2].strip()) < 3:
                        sec[k2] = v2
            if len(sec) >= 4:
                stats["uoo"] += 1
                it["spc"] = True
                targets = site_sp or target_species(sec.get("4.1", ""))
                for k in target_species(sec.get("4.1", "")):
                    if k not in targets:
                        targets.append(k)
                it["sp"] = targets
                keep = {"2": "comp", "3": "formText", "4.1": "target", "4.2": "indication", "4.3": "contra", "4.4": "warnSpecies", "4.5": "warnUse", "4.6": "adverse",
                        "4.7": "pregnancy", "4.8": "interaction", "4.9": "dosage", "4.10": "overdose", "4.11": "withdrawal", "6.2": "incompat", "6.3": "shelf",
                        "6.4": "storage", "6.5": "package", "8": "license", "10": "revised"}
                txt = {}
                for k, v in keep.items():
                    if k in sec:
                        c = clean(sec[k], 9000 if k in ("4.9", "4.11") else 5000)
                        if c and not re.fullmatch(r"(yok|bulunmamaktad[ıi]r|bilinmemektedir|uygulanamaz|-)\.?", c, re.I):
                            txt[v] = c
                it["txt"] = txt
                wd = withdrawal(sec.get("4.11", ""), targets)
                fl = flags(sec, targets)
                for sp, f in fl.items():
                    wd.setdefault(sp, {}).update({k: v for k, v in f.items() if k not in wd.get(sp, {})})
                if wd:
                    it["wd"] = wd
                    if any("meat" in v or "milk" in v for v in wd.values()):
                        stats["arinma"] += 1
                ds = doses(sec.get("4.9", ""), targets)
                if ds:
                    it["dose"] = ds
                    stats["doz"] += 1
                per, act = composition(sec.get("2", ""))
                if act:
                    it["comp"] = {"per": per, "items": act}
                    stats["bilesim"] += 1
                pk = packaging(sec.get("6.5", ""))
                if pk:
                    it["pack"] = pk
                it["routes"] = routes_of(sec.get("4.9", "") + " " + sec.get("2", "")[:0], o["routes"])
            else:
                it["routes"] = routes_of("", o["routes"])
        else:
            it["routes"] = routes_of("", o["routes"])
        if it["routes"]:
            stats["yol"] += 1
        items.append(it)
    ver = hashlib.sha1(json.dumps(items, ensure_ascii=False, sort_keys=True).encode()).hexdigest()[:12]
    data = {"version": ver, "source": "T.C. Tarım ve Orman Bakanlığı – Ruhsatlı Veteriner İlaçları (hbs.tarbil.gov.tr) ve Ürün Özellikleri Özetleri",
            "items": items}
    with gzip.open(outp, "wt", encoding="utf-8", compresslevel=9) as f:
        json.dump(data, f, ensure_ascii=False, separators=(",", ":"))
    print(json.dumps(stats, ensure_ascii=False), ver, os.path.getsize(outp))


if __name__ == "__main__":
    main(*sys.argv[1:4])
