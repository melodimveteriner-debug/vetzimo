/* VetZimo rapor grafikleri
 * Yatay çubuk, sütun, çizgi ve ısı haritası. HTML dizgisi döner; uygulama innerHTML ile basar.
 * Renkler report-charts.css içindeki --vzc-* değişkenlerinden gelir (açık/koyu tema ayrı).
 * Üzerine gelince / dokununca / klavye odağında ayrıntı kutusu gösterilir.
 */
(function () {
  "use strict";
  var esc0 = function (v) {
    return String(v == null ? "" : v).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  };
  var EMPTY = '<p class="chart-empty">Bu dönemde grafiğe yansıyan hareket yok.</p>';
  var TONES = { blue: "a", teal: "b", green: "b", coral: "c", orange: "c", gray: "p", violet: "v", a: "a", b: "b", c: "c", p: "p", v: "v" };
  var tone = function (t) { return TONES[t] || "v"; };
  var lang = function () { return document.documentElement.lang || "tr"; };
  var pct = function (v) {
    try { return new Intl.NumberFormat(lang(), { maximumFractionDigits: v < 10 ? 1 : 0 }).format(v) + "%"; }
    catch (e) { return Math.round(v) + "%"; }
  };
  var short = function (fmt, v) {
    var s = String(fmt(v));
    return s.replace(/[,.]00(?!\d)/, "");
  };
  function niceMax(v) {
    if (!(v > 0)) return 1;
    var p = Math.pow(10, Math.floor(Math.log10(v))), n = v / p;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p;
  }
  function scale(nums) {
    var hi = Math.max.apply(null, nums.concat([0])), lo = Math.min.apply(null, nums.concat([0]));
    var step = niceMax(((hi - lo) || 1) / 4);
    lo = Math.floor(lo / step) * step; hi = Math.ceil(hi / step) * step;
    if (hi === lo) hi = lo + step;
    var ticks = [];
    for (var v = lo; v <= hi + step / 2; v += step) ticks.push(v);
    return { lo: lo, hi: hi, ticks: ticks };
  }
  function tip(lines) { return esc0(lines.join("\n")); }

  /* Yatay çubuk: rows = [[etiket, değer, (ek açıklama)]] */
  function bars(rows, fmt, esc, opts) {
    opts = opts || {};
    esc = esc || esc0;
    rows = (rows || []).filter(function (r) { return Number.isFinite(Number(r[1])) && Number(r[1]) > 0; });
    if (!rows.length) return EMPTY;
    var limit = opts.max || 10, rest = rows.slice(limit), list = rows.slice(0, limit);
    if (rest.length && opts.other !== false) {
      list.push([(opts.otherLabel || "Diğer") + " (" + rest.length + ")", rest.reduce(function (s, r) { return s + Number(r[1]); }, 0), "", 1]);
    }
    var total = rows.reduce(function (s, r) { return s + Number(r[1]); }, 0);
    var top = Math.max.apply(null, list.map(function (r) { return Number(r[1]); }));
    var t = tone(opts.tone || "v");
    var html = list.map(function (r, i) {
      var v = Number(r[1]), w = Math.max(1.5, v / top * 100), share = total ? v / total * 100 : 0;
      var label = String(r[0]);
      var lines = [label, fmt(v) + (opts.share === false ? "" : " · " + pct(share))];
      if (r[2]) lines.push(String(r[2]));
      return '<li class="vzc-bar' + (r[3] ? " vzc-other" : "") + '" tabindex="0" data-vzc-tip="' + tip(lines) + '" aria-label="' + esc0(lines.join(" · ")) + '" style="--i:' + i + '">' +
        '<span class="vzc-bar-label" title="' + esc0(label) + '">' + esc(label) + "</span>" +
        '<span class="vzc-bar-track"><span class="vzc-bar-fill vzc-' + t + '" style="--w:' + w.toFixed(2) + '%"></span></span>' +
        '<span class="vzc-bar-value"><b>' + esc(fmt(v)) + "</b>" + (opts.share === false ? "" : "<small>" + esc(pct(share)) + "</small>") + "</span></li>";
    }).join("");
    var foot = opts.total === false ? "" : '<p class="vzc-foot"><span>' + esc(opts.totalLabel || "Toplam") + "</span><b>" + esc(fmt(total)) + "</b><span>" + esc(rows.length + " " + (opts.unit || "kalem")) + "</span></p>";
    return '<div class="vzc vzc-bars-wrap"><ol class="vzc-bars">' + html + "</ol>" + foot + "</div>";
  }

  /* Sütun grafiği: rows = [[etiket, s1, s2, ...]], series = [[ad, ton]] */
  function cols(rows, series, fmt, esc, opts) {
    opts = opts || {};
    esc = esc || esc0;
    rows = rows || [];
    if (!rows.length) return EMPTY;
    var nums = [];
    rows.forEach(function (r) { series.forEach(function (_, j) { var v = Number(r[j + 1]); if (Number.isFinite(v)) nums.push(v); }); });
    if (!nums.length || !nums.some(function (v) { return v !== 0; })) return EMPTY;
    var sc = scale(nums), hi = sc.hi, lo = sc.lo, ticks = sc.ticks;
    var span = hi - lo || 1, zero = (0 - lo) / span * 100;
    var n = rows.length, every = Math.max(1, Math.ceil(n / (opts.labels || 8)));
    var grid = ticks.map(function (v) {
      return '<span class="vzc-tick" style="bottom:' + ((v - lo) / span * 100).toFixed(2) + '%"><em>' + esc(short(fmt, v)) + "</em></span>";
    }).join("");
    var groups = rows.map(function (r, i) {
      var lines = [String(r[0])];
      series.forEach(function (s, j) { var v = Number(r[j + 1]); if (Number.isFinite(v)) lines.push(s[0] + ": " + fmt(v)); });
      if (opts.extra) { var ex = opts.extra(r, i); if (ex) lines = lines.concat(ex); }
      var b = series.map(function (s, j) {
        var v = Number(r[j + 1]);
        if (!Number.isFinite(v)) v = 0;
        var h = Math.abs(v) / span * 100, pos = v >= 0 ? zero : zero - h;
        return '<span class="vzc-col vzc-' + tone(s[1]) + (v < 0 ? " vzc-neg" : "") + '" style="bottom:' + pos.toFixed(2) + "%;height:" + Math.max(v ? .8 : 0, h).toFixed(2) + '%"></span>';
      }).join("");
      var show = i % every === 0 || (i === n - 1 && n - 1 - Math.floor((n - 1) / every) * every >= every / 2);
      return '<div class="vzc-group" tabindex="0" style="--i:' + i + '" data-vzc-tip="' + tip(lines) + '" aria-label="' + esc0(lines.join(" · ")) + '">' +
        '<span class="vzc-bars-in">' + b + "</span>" +
        (show ? '<span class="vzc-xl">' + esc(String(r[0]).length > 14 ? String(r[0]).slice(0, 13) + "…" : r[0]) + "</span>" : "") + "</div>";
    }).join("");
    var legend = series.length > 1 || opts.legend ? '<div class="vzc-legend">' + series.map(function (s) {
      var sum = rows.reduce(function (a, r) { var v = Number(r[series.indexOf(s) + 1]); return a + (Number.isFinite(v) ? v : 0); }, 0);
      return '<span><i class="vzc-' + tone(s[1]) + '"></i>' + esc(s[0]) + (opts.sums === false ? "" : " <b>" + esc(fmt(sum)) + "</b>") + "</span>";
    }).join("") + "</div>" : "";
    var dense = n > 40 ? " vzc-dense" : n > 18 ? " vzc-mid" : "";
    return '<div class="vzc vzc-cols-wrap' + dense + '" role="group" aria-label="' + esc0(opts.label || series.map(function (s) { return s[0]; }).join(", ")) + '">' + legend +
      '<div class="vzc-plot" style="--zero:' + zero.toFixed(2) + '%"><div class="vzc-grid">' + grid + '</div><div class="vzc-groups" style="--n:' + n + ';--s:' + series.length + '">' + groups + "</div></div></div>";
  }

  /* Çizgi grafiği (birikimli/karşılaştırma): rows = [[etiket, s1, s2...]], series = [[ad, ton, kesikli]] */
  function line(rows, series, fmt, esc, opts) {
    opts = opts || {};
    esc = esc || esc0;
    rows = rows || [];
    if (rows.length < 2) return cols(rows, series, fmt, esc, opts);
    var nums = [];
    rows.forEach(function (r) { series.forEach(function (_, j) { var v = Number(r[j + 1]); if (Number.isFinite(v)) nums.push(v); }); });
    if (!nums.length || !nums.some(function (v) { return v !== 0; })) return EMPTY;
    var sc = scale(nums), hi = sc.hi, lo = sc.lo, ticks = sc.ticks;
    var span = hi - lo || 1, n = rows.length, zero = (0 - lo) / span * 100;
    var X = function (i) { return i / (n - 1) * 1000; }, Y = function (v) { return 300 - (v - lo) / span * 300; };
    var paths = series.map(function (s, j) {
      var pts = [];
      rows.forEach(function (r, i) { var v = Number(r[j + 1]); if (Number.isFinite(v)) pts.push(X(i).toFixed(1) + "," + Y(v).toFixed(1)); });
      if (!pts.length) return "";
      var d = "M" + pts.join("L"), lastX = pts[pts.length - 1].split(",")[0], firstX = pts[0].split(",")[0], base = Y(Math.min(Math.max(lo, 0), hi)).toFixed(1);
      var area = j === 0 && !s[2] ? '<path class="vzc-area vzc-' + tone(s[1]) + '" d="' + d + "L" + lastX + "," + base + "L" + firstX + "," + base + 'Z"/>' : "";
      return area + '<path class="vzc-line vzc-' + tone(s[1]) + (s[2] ? " vzc-dash" : "") + '" d="' + d + '"/>';
    }).join("");
    var grid = ticks.map(function (v) {
      return '<span class="vzc-tick" style="bottom:' + ((v - lo) / span * 100).toFixed(2) + '%"><em>' + esc(short(fmt, v)) + "</em></span>";
    }).join("");
    var every = Math.max(1, Math.ceil(n / (opts.labels || 7)));
    var hits = rows.map(function (r, i) {
      var lines = [String(r[0])];
      series.forEach(function (s, j) { var v = Number(r[j + 1]); if (Number.isFinite(v)) lines.push(s[0] + ": " + fmt(v)); });
      if (opts.extra) { var ex = opts.extra(r, i); if (ex) lines = lines.concat(ex); }
      var dots = series.map(function (s, j) {
        var v = Number(r[j + 1]);
        return Number.isFinite(v) ? '<i class="vzc-dot vzc-' + tone(s[1]) + '" style="bottom:' + ((v - lo) / span * 100).toFixed(2) + '%"></i>' : "";
      }).join("");
      var show = i === n - 1 || (i % every === 0 && n - 1 - i >= every * 0.6);
      return '<div class="vzc-hit" tabindex="0" data-vzc-tip="' + tip(lines) + '" aria-label="' + esc0(lines.join(" · ")) + '" style="left:' + (i / (n - 1) * 100).toFixed(3) + '%">' + dots +
        (show ? '<span class="vzc-xl' + (i === 0 ? " vzc-first" : i === n - 1 ? " vzc-last" : "") + '">' + esc(r[0]) + "</span>" : "") + "</div>";
    }).join("");
    var legend = '<div class="vzc-legend">' + series.map(function (s, j) {
      var last = null;
      for (var i = n - 1; i >= 0; i--) { var v = Number(rows[i][j + 1]); if (Number.isFinite(v)) { last = v; break; } }
      return '<span><i class="vzc-' + tone(s[1]) + (s[2] ? " vzc-dash" : "") + '"></i>' + esc(s[0]) + (last == null ? "" : " <b>" + esc(fmt(last)) + "</b>") + "</span>";
    }).join("") + "</div>";
    return '<div class="vzc vzc-line-wrap" role="group" aria-label="' + esc0(opts.label || series.map(function (s) { return s[0]; }).join(", ")) + '">' + legend +
      '<div class="vzc-plot" style="--zero:' + zero.toFixed(2) + '%"><div class="vzc-grid">' + grid + '</div><svg class="vzc-svg" viewBox="0 0 1000 300" preserveAspectRatio="none" aria-hidden="true">' + paths + '</svg><div class="vzc-hits">' + hits + "</div></div></div>";
  }

  /* Isı haritası: grid[r][c] = değer; rowLabels, colLabels */
  function heat(grid, rowLabels, colLabels, fmt, esc, opts) {
    opts = opts || {};
    esc = esc || esc0;
    var max = 0;
    grid.forEach(function (r) { r.forEach(function (v) { if (v > max) max = v; }); });
    if (!max) return EMPTY;
    var cells = grid.map(function (r, i) {
      return '<span class="vzc-hl">' + esc(rowLabels[i]) + "</span>" + r.map(function (v, j) {
        var lv = v ? Math.min(5, 1 + Math.floor(v / max * 4.999)) : 0;
        var lines = [rowLabels[i] + " · " + colLabels[j], fmt(v)];
        if (opts.extra) { var ex = opts.extra(i, j, v); if (ex) lines = lines.concat(ex); }
        return '<span class="vzc-cell vzc-l' + lv + '" tabindex="' + (v ? 0 : -1) + '" data-vzc-tip="' + tip(lines) + '" aria-label="' + esc0(lines.join(" · ")) + '"></span>';
      }).join("");
    }).join("");
    var head = '<span></span>' + colLabels.map(function (c, j) {
      return '<span class="vzc-hc">' + (j % (opts.every || 1) === 0 ? esc(c) : "") + "</span>";
    }).join("");
    var scale = '<div class="vzc-scale"><span>' + esc(opts.low || "Az") + '</span><i class="vzc-l1"></i><i class="vzc-l2"></i><i class="vzc-l3"></i><i class="vzc-l4"></i><i class="vzc-l5"></i><span>' + esc(opts.high || "Yoğun") + "</span></div>";
    return '<div class="vzc vzc-heat-wrap"><div class="vzc-heat-scroll"><div class="vzc-heat" style="--c:' + colLabels.length + '">' + head + cells + "</div></div>" + scale + "</div>";
  }

  /* Küçük gösterge kutuları: [[başlık, değer, alt yazı, ton]] */
  function kpis(list, esc) {
    esc = esc || esc0;
    return '<div class="vzc-kpis">' + list.map(function (k) {
      return '<div class="vzc-kpi vzc-k-' + tone(k[3] || "v") + '"><small>' + esc(k[0]) + "</small><strong>" + esc(k[1]) + "</strong>" + (k[2] ? "<span>" + esc(k[2]) + "</span>" : "") + "</div>";
    }).join("") + "</div>";
  }

  /* Kısa içgörü cümleleri */
  function notes(list, esc) {
    esc = esc || esc0;
    list = (list || []).filter(Boolean);
    if (!list.length) return "";
    return '<ul class="vzc-notes">' + list.map(function (n) {
      return Array.isArray(n) ? "<li><span>" + esc(n[0]) + "</span> <b>" + esc(n[1]) + "</b>" + (n[2] ? " <small>" + esc(n[2]) + "</small>" : "") + "</li>" : "<li>" + esc(n) + "</li>";
    }).join("") + "</ul>";
  }

  /* Ayrıntı kutusu (tek, paylaşılan) */
  var box = null, cur = null;
  function show(el, x, y) {
    var t = el.getAttribute("data-vzc-tip");
    if (!t) return;
    if (!box) {
      box = document.createElement("div");
      box.className = "vzc-tip";
      box.setAttribute("role", "tooltip");
      document.body.appendChild(box);
    }
    var parts = t.split("\n");
    box.innerHTML = "<b>" + esc0(parts[0]) + "</b>" + parts.slice(1).map(function (p) { return "<span>" + esc0(p) + "</span>"; }).join("");
    box.hidden = false;
    cur = el;
    var r = box.getBoundingClientRect(), W = window.innerWidth, H = window.innerHeight;
    if (x == null) { var e = el.getBoundingClientRect(); x = e.left + e.width / 2; y = e.top; }
    var left = Math.min(W - r.width - 8, Math.max(8, x - r.width / 2)), top = y - r.height - 12;
    if (top < 8) top = Math.min(H - r.height - 8, y + 18);
    box.style.left = left + "px";
    box.style.top = top + "px";
  }
  function hide() { if (box) box.hidden = true; cur = null; }
  function find(t) { return t && t.closest ? t.closest("[data-vzc-tip]") : null; }
  document.addEventListener("pointermove", function (e) {
    var el = find(e.target);
    if (el) show(el, e.clientX, e.clientY); else if (cur) hide();
  }, { passive: true });
  document.addEventListener("pointerdown", function (e) {
    var el = find(e.target);
    if (el) show(el, e.clientX, e.clientY); else hide();
  }, { passive: true });
  document.addEventListener("focusin", function (e) { var el = find(e.target); if (el) show(el); else hide(); });
  document.addEventListener("scroll", hide, { passive: true, capture: true });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") hide(); });

  window.vzc = { bars: bars, cols: cols, line: line, heat: heat, kpis: kpis, notes: notes, pct: pct };
})();
