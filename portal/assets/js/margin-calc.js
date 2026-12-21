/* Rumus margin & net profit per proyek — PT Candaka Tiga Utama.
   Satu-satunya sumber rumus di browser (kalkulator lengkap & panel di halaman proyek).
   Harus identik dengan margin_calc() di app/margin.php. */
(function () {
  'use strict';
  function pnum(v) { var n = parseFloat(String(v).replace(',', '.')); return isNaN(n) ? 0 : n; }
  /* ---------- Rumus per proyek ---------- */
  function ctuCalc(i) {
    var r = i.ppn / 100, S = i.jual;
    var net = i.jualMode === 'in' ? S / (1 + r) : S;
    var ppnOut = net * r, total = net + ppnOut, inc = i.costMode === 'in';
    var cost = 0, ppnIn = 0, hpp = 0, cashOut = 0;
    i.rows.forEach(function (x, k) {
      var a = Number(x.a) || 0, n = a, p = 0;
      if (x.f) { if (inc) { n = a / (1 + r); p = a - n; } else { p = a * r; } }
      cost += n; ppnIn += p; cashOut += n + p; if (k === 0) hpp = n;
    });
    var gp = net - hpp, ebt = net - cost, kon = i.jenis === 'k';
    var scheme = kon ? 'final' : i.scheme, t = (kon ? pnum(i.kRate) : i.rate) / 100;
    var pph = scheme === 'badan' ? Math.max(0, ebt) * t : net * t;
    var np = ebt - pph, wh = net * (kon ? t : i.wh / 100), m = i.target / 100;
    var pem = !!i.pem, pn = pem ? -ppnIn : ppnOut - ppnIn;
    var cashIn = (pem ? net : total) - wh;
    var setor = pem ? 0 : Math.max(0, ppnOut - ppnIn);
    var held = pem ? ppnIn : Math.max(0, ppnIn - ppnOut);
    var saldo = cashIn - cashOut - setor;
    var pphLeft = kon ? 0 : scheme === 'badan' ? pph - wh : pph;
    var den = 1 - t - m;
    var need = den > 0 ? (scheme === 'badan' ? cost * (1 - t) / den : cost / den) : null;
    var pct = function (a, b) { return b ? a / b * 100 : null; };
    return {
      net: net, ppnOut: ppnOut, total: total, cost: cost, ppnIn: ppnIn, hpp: hpp, cashOut: cashOut,
      gp: gp, gm: pct(gp, net), ebt: ebt, ebtm: pct(ebt, net), markup: pct(ebt, cost),
      kon: kon, scheme: scheme, t: t, pph: pph, np: np, npm: pct(np, net), wh: wh, pem: pem, pn: pn,
      ppnByClient: pem ? ppnOut : 0, cashIn: cashIn, setor: setor, held: held,
      restMasa: pem ? held : 0, restAkhir: pem ? 0 : held, saldo: saldo,
      ret: cashOut ? Math.min(100, Math.max(0, (cashIn - setor) / cashOut * 100)) : null,
      pphLeft: pphLeft, fin: saldo + held - pphLeft,
      need: need, needIncl: need !== null ? need * (1 + r) : null
    };
  }
  window.ctuCalc = ctuCalc;
})();
