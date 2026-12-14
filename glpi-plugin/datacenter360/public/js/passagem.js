/* NOC 360 — passagem de turno: carrega alertas e chamados do painel e gera o arquivo (HTML). */
(function () {
  var root = document.getElementById('noc-pass');
  if (!root) return;
  var SEV = { 5: ['Desastre', '#dc2626'], 4: ['Alta', '#ea580c'], 3: ['Média', '#d97706'], 2: ['Atenção', '#ca8a04'], 1: ['Informação', '#2563eb'], 0: ['—', '#64748b'] };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var pad = function (n) { return (n < 10 ? '0' : '') + n; };
  var fmt = function (d) { return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()); };
  var fromUnix = function (t) { return t ? fmt(new Date(t * 1000)) : '—'; };
  var fromStr = function (s) { return s ? fmt(new Date(String(s).replace(' ', 'T'))) : '—'; };
  var data = { alerts: [], tickets: [], amb: null };
  var files = [], MAXF = 5 * 1048576, MAXT = 15 * 1048576;
  var size = function (n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; };
  function renderFiles() {
    var tot = files.reduce(function (a, f) { return a + f.size; }, 0);
    root.querySelector('#p_files_info').textContent = files.length ? files.length + ' anexo(s) · ' + size(tot) : '';
    root.querySelector('#p_files_list').innerHTML = files.map(function (f, i) {
      var th = f.type.indexOf('image/') === 0 ? '<img src="' + f.url + '" style="width:44px;height:44px;object-fit:cover;border-radius:4px">' : '<i class="ti ti-file" style="font-size:28px"></i>';
      return '<div class="d-flex align-items-center gap-2 border rounded px-2 py-1">' + th + '<div class="small"><div class="fw-bold">' + esc(f.name) + '</div><div class="text-secondary">' + size(f.size) + '</div></div><a href="#" data-rmf="' + i + '" class="text-danger ms-1" title="Remover"><i class="ti ti-x"></i></a></div>';
    }).join('');
  }
  function addFiles(list) {
    var tot = files.reduce(function (a, f) { return a + f.size; }, 0), msgs = [];
    [].slice.call(list).forEach(function (f) {
      if (f.size > MAXF) { msgs.push(f.name + ' passa de 5 MB'); return; }
      if (tot + f.size > MAXT) { msgs.push(f.name + ' passa do total de 15 MB'); return; }
      tot += f.size;
      var fr = new FileReader();
      fr.onload = function () { files.push({ name: f.name, type: f.type || 'application/octet-stream', size: f.size, url: fr.result }); renderFiles(); };
      fr.readAsDataURL(f);
    });
    if (msgs.length) alert('Não anexado: ' + msgs.join('; ') + '.');
  }
  function filesHtml() {
    if (!files.length) return '';
    var imgs = files.filter(function (f) { return f.type.indexOf('image/') === 0; }), rest = files.filter(function (f) { return f.type.indexOf('image/') !== 0; });
    return '<h2>Anexos (' + files.length + ')</h2>' + imgs.map(function (f) { return '<figure><img src="' + f.url + '"><figcaption>' + esc(f.name) + '</figcaption></figure>'; }).join('') +
      (rest.length ? '<ul>' + rest.map(function (f) { return '<li>📎 <a download="' + esc(f.name) + '" href="' + f.url + '">' + esc(f.name) + '</a> (' + size(f.size) + ')</li>'; }).join('') + '</ul>' : '');
  }
  function ambColor(a, v) { return v > a.crit ? '#dc2626' : v >= a.warn ? '#d97706' : '#16a34a'; }
  function ambLabel(a, v) { return v > a.crit ? 'Crítica' : v >= a.warn ? 'Atenção' : 'Normal'; }
  function ambGeo(a, w, h) {
    var pts = a.series, vals = pts.map(function (p) { return p[1]; }), vmin = Math.min.apply(null, vals), vmax = Math.max.apply(null, vals);
    var span = Math.max(vmax - vmin, 2), mid = (vmax + vmin) / 2, lo = mid - span / 2 - span * 0.35, hi = mid + span / 2 + span * 0.35;
    if (vmax >= a.warn - 3) hi = Math.max(hi, a.warn + 1);          // perto do limite: mostra a linha de atenção
    if (vmax >= a.crit - 3) hi = Math.max(hi, a.crit + 1);
    lo = Math.floor(lo); hi = Math.ceil(hi);
    var g = { pts: pts, t0: a.from * 1000, t1: Date.now(), pl: 40, pr: 74, pt: 30, pb: 30, lo: lo, hi: hi, w: w, h: h, vmin: vmin, vmax: vmax };
    g.X = function (ms) { return g.pl + (ms - g.t0) / (g.t1 - g.t0) * (w - g.pl - g.pr); };
    g.Y = function (v) { return g.pt + (g.hi - v) / (g.hi - g.lo) * (h - g.pt - g.pb); };
    return g;
  }
  function ambPath(pts) {   // curva suave (Catmull-Rom → Bézier), sem exagero entre pontos próximos
    if (pts.length < 3) return 'M' + pts.map(function (p) { return p[0].toFixed(1) + ',' + p[1].toFixed(1); }).join(' L');
    var d = 'M' + pts[0][0].toFixed(1) + ',' + pts[0][1].toFixed(1);
    for (var i = 0; i < pts.length - 1; i++) {
      var p0 = pts[i - 1] || pts[i], p1 = pts[i], p2 = pts[i + 1], p3 = pts[i + 2] || p2, t = 0.18;
      d += ' C' + (p1[0] + (p2[0] - p0[0]) * t).toFixed(1) + ',' + (p1[1] + (p2[1] - p0[1]) * t).toFixed(1) + ' ' + (p2[0] - (p3[0] - p1[0]) * t).toFixed(1) + ',' + (p2[1] - (p3[1] - p1[1]) * t).toFixed(1) + ' ' + p2[0].toFixed(1) + ',' + p2[1].toFixed(1);
    }
    return d;
  }
  function ambSvg(a, w, h, light) {
    var tc = light ? '#475569' : '#94a3b8', gc = light ? '#cbd5e1' : '#94a3b8', ink = light ? '#0f172a' : '#e2e8f0', hole = light ? '#fff' : '#0b1220';
    var g = ambGeo(a, w, h), X = g.X, Y = g.Y, pts = g.pts, pl = g.pl, pr = g.pr, pt = g.pt, pb = g.pb, lo = g.lo, hi = g.hi, pw = w - pl - pr, ph = h - pt - pb;
    var step = Math.max(1, Math.ceil((hi - lo) / 4)), xy = pts.map(function (p) { return [X(p[0] * 1000), Y(p[1])]; });
    var last = pts[pts.length - 1], lx = xy[xy.length - 1][0], ly = xy[xy.length - 1][1], col = ambColor(a, last[1]), F = 'font-family:Arial,Helvetica,sans-serif';
    var o = '<svg class="amb-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + w + ' ' + h + '" width="100%" style="display:block;' + F + ';font-size:10.5px">' +
      '<defs><linearGradient id="ambg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0ea5e9" stop-opacity=".28"/><stop offset="1" stop-color="#0ea5e9" stop-opacity="0"/></linearGradient><clipPath id="ambc"><rect x="' + pl + '" y="' + pt + '" width="' + pw + '" height="' + ph + '"/></clipPath></defs>' +
      '<text x="' + pl + '" y="14" font-size="11" font-weight="700" fill="' + ink + '">Temperatura ambiente (°C)</text>' +
      '<text x="' + (w - pr) + '" y="14" font-size="9.5" text-anchor="end" fill="' + tc + '">média a cada 10 min · últimas 12 h</text>';
    // faixas de limite (acima de atenção e acima do crítico)
    o += '<g clip-path="url(#ambc)">';
    if (a.warn < hi) o += '<rect x="' + pl + '" y="' + pt + '" width="' + pw + '" height="' + Math.max(0, Y(a.warn) - pt).toFixed(1) + '" fill="#d97706" opacity=".08"/>';
    if (a.crit < hi) o += '<rect x="' + pl + '" y="' + pt + '" width="' + pw + '" height="' + Math.max(0, Y(a.crit) - pt).toFixed(1) + '" fill="#dc2626" opacity=".10"/>';
    o += '</g>';
    for (var v = Math.ceil(lo / step) * step; v <= hi; v += step) o += '<line x1="' + pl + '" x2="' + (w - pr) + '" y1="' + Y(v).toFixed(1) + '" y2="' + Y(v).toFixed(1) + '" stroke="' + gc + '" stroke-opacity=".55" stroke-width=".6"/><text x="' + (pl - 7) + '" y="' + (Y(v) + 3.5).toFixed(1) + '" text-anchor="end" fill="' + tc + '">' + v + '</text>';
    o += '<line x1="' + pl + '" x2="' + (w - pr) + '" y1="' + (h - pb) + '" y2="' + (h - pb) + '" stroke="' + tc + '" stroke-width=".9"/>';
    var th = new Date(g.t0); th.setMinutes(0, 0, 0); th = th.getTime() + 3600000; if (new Date(th).getHours() % 2) th += 3600000;
    for (var ms = th; ms < g.t1 - 2400000; ms += 7200000) { var d = new Date(ms); o += '<line x1="' + X(ms).toFixed(1) + '" x2="' + X(ms).toFixed(1) + '" y1="' + pt + '" y2="' + (h - pb + 4) + '" stroke="' + gc + '" stroke-opacity=".4" stroke-width=".6"/><text x="' + X(ms).toFixed(1) + '" y="' + (h - pb + 16) + '" text-anchor="middle" fill="' + tc + '">' + pad(d.getHours()) + 'h</text>'; }
    o += '<text x="' + X(g.t1).toFixed(1) + '" y="' + (h - pb + 16) + '" text-anchor="middle" fill="' + ink + '" font-weight="700">agora</text>';
    [[a.warn, '#d97706', 'Atenção'], [a.crit, '#dc2626', 'Crítico']].forEach(function (L) {
      if (L[0] >= lo && L[0] <= hi) o += '<line x1="' + pl + '" x2="' + (w - pr) + '" y1="' + Y(L[0]).toFixed(1) + '" y2="' + Y(L[0]).toFixed(1) + '" stroke="' + L[1] + '" stroke-dasharray="4 3" stroke-width="1"/><text x="' + (w - pr + 6) + '" y="' + (Y(L[0]) + 3.5).toFixed(1) + '" fill="' + L[1] + '" font-size="9.5" font-weight="700">' + L[2] + ' ' + L[0] + '°</text>';
    });
    var path = ambPath(xy);
    o += '<g clip-path="url(#ambc)"><path d="' + path + ' L' + lx.toFixed(1) + ',' + (h - pb) + ' L' + xy[0][0].toFixed(1) + ',' + (h - pb) + ' Z" fill="url(#ambg)"/><path d="' + path + '" fill="none" stroke="#0284c7" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"/></g>';
    if (g.vmax !== g.vmin) [['Máx', g.vmax, -9], ['Mín', g.vmin, 16]].forEach(function (m) {
      var p = pts.filter(function (q) { return q[1] === m[1]; })[0], px = X(p[0] * 1000), tx = Math.min(Math.max(px, pl + 34), w - pr - 34);
      o += '<circle cx="' + px.toFixed(1) + '" cy="' + Y(p[1]).toFixed(1) + '" r="3" fill="' + hole + '" stroke="#0284c7" stroke-width="1.6"/><text x="' + tx.toFixed(1) + '" y="' + (Y(p[1]) + m[2]).toFixed(1) + '" text-anchor="middle" fill="' + tc + '" font-size="9.5">' + m[0] + ' ' + p[1].toFixed(1).replace('.', ',') + '°</text>';
    });
    var lab = last[1].toFixed(1).replace('.', ',') + ' °C';
    o += '<line x1="' + lx.toFixed(1) + '" x2="' + lx.toFixed(1) + '" y1="' + pt + '" y2="' + (h - pb) + '" stroke="' + col + '" stroke-opacity=".35" stroke-dasharray="2 3"/>' +
      '<circle cx="' + lx.toFixed(1) + '" cy="' + ly.toFixed(1) + '" r="4.2" fill="' + col + '" stroke="' + hole + '" stroke-width="1.8"/>' +
      '<rect x="' + (lx + 8) + '" y="' + (ly - 9).toFixed(1) + '" rx="9" width="' + (pr - 12) + '" height="18" fill="' + col + '"/><text x="' + (lx + 8 + (pr - 12) / 2).toFixed(1) + '" y="' + (ly + 3.8).toFixed(1) + '" text-anchor="middle" fill="#fff" font-weight="700" font-size="10.5">' + lab + '</text>' +
      '<g class="amb-hover" style="display:none;pointer-events:none"><line class="amb-hl" y1="' + pt + '" y2="' + (h - pb) + '" stroke="#0284c7" stroke-opacity=".6"/><circle class="amb-hc" r="4" fill="#0284c7" stroke="' + hole + '" stroke-width="1.5"/><g class="amb-tip"><rect rx="5" width="104" height="38" fill="#0f172a" stroke="#334155"/><text class="amb-t1" x="8" y="15" fill="#fff" font-weight="700"></text><text class="amb-t2" x="8" y="30" fill="#94a3b8" font-size="10"></text></g></g></svg>';
    return o;
  }
  function ambBind(a) {
    var svg = root.querySelector('.amb-svg'); if (!svg) return;
    var g = ambGeo(a, 760, 250), hov = svg.querySelector('.amb-hover');
    svg.addEventListener('mousemove', function (e) {
      var r = svg.getBoundingClientRect(), x = (e.clientX - r.left) / r.width * g.w, best = null, bd = 1e9;
      g.pts.forEach(function (p) { var d = Math.abs(g.X(p[0] * 1000) - x); if (d < bd) { bd = d; best = p; } });
      if (!best || x < g.pl || x > g.w - g.pr) { hov.style.display = 'none'; return; }
      var px = g.X(best[0] * 1000), py = g.Y(best[1]), tx = Math.min(px + 10, g.w - g.pr - 104), ty = Math.max(py - 46, g.pt);
      hov.style.display = ''; hov.querySelector('.amb-hl').setAttribute('x1', px); hov.querySelector('.amb-hl').setAttribute('x2', px);
      hov.querySelector('.amb-hc').setAttribute('cx', px); hov.querySelector('.amb-hc').setAttribute('cy', py);
      hov.querySelector('.amb-tip').setAttribute('transform', 'translate(' + tx + ',' + ty + ')');
      hov.querySelector('.amb-t1').textContent = best[1].toFixed(1) + ' °C'; hov.querySelector('.amb-t2').textContent = fromUnix(best[0]);
    });
    svg.addEventListener('mouseleave', function () { hov.style.display = 'none'; });
  }
  function ambStats(a) {
    var v = a.series.map(function (p) { return p[1]; }), avg = v.reduce(function (x, y) { return x + y; }, 0) / v.length;
    return { now: a.temp, min: Math.min.apply(null, v), avg: avg, max: Math.max.apply(null, v) };
  }
  function ambHtml(a, w) {
    if (!a || !a.available || !a.series || !a.series.length) return null;
    var st = ambStats(a), now = a.temp != null ? a.temp : a.series[a.series.length - 1][1]; a.temp = now;
    var col = ambColor(a, now), when = a.clock ? fromUnix(a.clock) : '';
    var big = '<div style="border:1px solid ' + col + ';border-left:6px solid ' + col + ';border-radius:8px;padding:10px 16px;min-width:170px;text-align:center"><div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;font-weight:700">Temperatura atual</div>' +
      '<div style="font-size:40px;font-weight:800;line-height:1.1;color:' + col + '">' + now.toFixed(1) + ' °C</div><div style="font-weight:700;color:' + col + '">' + ambLabel(a, now) + '</div>' +
      (a.hum != null ? '<div style="font-size:12px;color:#94a3b8;margin-top:4px">Umidade ' + a.hum + '%</div>' : '') + (when ? '<div style="font-size:11px;color:#94a3b8">lida em ' + when + '</div>' : '') + '</div>';
    var tbl = '<div style="font-size:12px;color:#94a3b8;margin-top:6px">Mínima <b style="color:inherit">' + st.min.toFixed(1) + ' °C</b> · Média <b style="color:inherit">' + st.avg.toFixed(1) + ' °C</b> · Máxima <b style="color:inherit">' + st.max.toFixed(1) + ' °C</b> · limites: atenção ' + a.warn + ' °C, crítico ' + a.crit + ' °C</div>';
    return { svg: ambSvg(a, w, 250), big: big, tbl: tbl, txt: 'Atual <b>' + now.toFixed(1) + ' °C</b> (' + ambLabel(a, now) + ') · mínima <b>' + st.min.toFixed(1) + ' °C</b> · média <b>' + st.avg.toFixed(1) + ' °C</b> · máxima <b>' + st.max.toFixed(1) + ' °C</b>' + (a.hum != null ? ' · umidade <b>' + a.hum + '%</b>' : '') };
  }
  function ambBlock(r) { return '<div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">' + r.big + '<div style="flex:1;min-width:300px">' + r.svg + r.tbl + '</div></div>'; }
  function renderAmb() {
    var box = root.querySelector('#amb-chart'), r = ambHtml(data.amb, 760);
    if (!r) { box.textContent = data.amb && data.amb.available === false ? 'Sensor de temperatura não configurado no Zabbix.' : 'Sem leituras de temperatura nas últimas 12 horas.'; root.querySelector('#amb-stats').innerHTML = ''; return; }
    box.innerHTML = ambBlock(r); ambBind(data.amb); root.querySelector('#amb-stats').innerHTML = ''; root.querySelector('#amb-sub').textContent = data.amb.host;
  }
  function loadAmb() {
    fetch(root.dataset.amb, { cache: 'no-store', credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) { data.amb = j; renderAmb(); })
      .catch(function () { root.querySelector('#amb-chart').textContent = 'Não consegui ler a temperatura do Zabbix.'; });
  }
  var KEY = 'noc360_passagem_expurgo', ex = [];
  try { ex = JSON.parse(localStorage.getItem(KEY) || '[]') || []; } catch (e) { ex = []; }
  var low = function (s) { return String(s || '').toLowerCase(); };
  var grp = function (p) { return (p.groups || []).join(', '); };
  var hidden = function (p) { var h = low(p.host + ' ' + grp(p)); return ex.some(function (t) { return h.indexOf(low(t)) >= 0; }); };
  var SKEY = 'noc360_passagem_sev', sevOn = [5, 4, 3, 2, 1];
  try { var sv = JSON.parse(localStorage.getItem(SKEY) || 'null'); if (Array.isArray(sv)) sevOn = sv; } catch (e) {}
  var shown = function () { return data.alerts.filter(function (p) { return !hidden(p) && sevOn.indexOf(+p.severity) >= 0; }); };
  function sevUi() {
    root.querySelectorAll('.sev-chk').forEach(function (c) { c.checked = sevOn.indexOf(+c.value) >= 0; });
    root.querySelectorAll('[data-sevn]').forEach(function (e) { var n = data.alerts.filter(function (p) { return +p.severity === +e.dataset.sevn; }).length; e.textContent = '(' + n + ')'; });
  }
  function saveEx() { try { localStorage.setItem(KEY, JSON.stringify(ex)); } catch (e) {} render(); }
  function chips() {
    var c = root.querySelector('#ex-chips');
    c.innerHTML = ex.map(function (t, i) { return '<span class="badge bg-secondary-lt">' + esc(t) + ' <a href="#" data-rm="' + i + '" class="ms-1 text-reset" title="Mostrar de novo">×</a></span>'; }).join('');
    var n = data.alerts.filter(hidden).length;
    root.querySelector('#ex-info').textContent = ex.length && n ? n + ' alerta(s) oculto(s) neste filtro.' : '';
  }
  function addTerm(t) { t = String(t || '').trim(); if (t && ex.map(low).indexOf(low(t)) < 0) { ex.push(t); saveEx(); } }

  function render() {
    var ta = root.querySelector('#t-alerts tbody'), tt = root.querySelector('#t-tickets tbody');
    var vis = shown();
    ta.innerHTML = vis.length ? vis.map(function (p) {
      var s = SEV[p.severity] || SEV[0];
      return '<tr><td><span class="badge" style="background:' + s[1] + ';color:#fff">' + s[0] + '</span></td><td>' + esc(grp(p) || '—') + '</td><td>' + esc(p.host) + ' <a href="#" data-hide="' + esc(p.host) + '" class="text-secondary" title="Ocultar este host"><i class="ti ti-eye-off"></i></a></td><td>' + esc(p.name) + '</td><td>' + fromUnix(p.clock) + '</td><td>' + (p.ack ? 'Em tratamento (ACK)' : '<b>Sem ACK</b>') + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="text-secondary">Nenhum alerta em aberto.</td></tr>';
    tt.innerHTML = data.tickets.length ? data.tickets.map(function (t) {
      var late = t.due && t.due * 1000 < Date.now();
      return '<tr><td>#' + t.id + '</td><td>' + esc(t.name) + '</td><td>' + esc(t.client) + '</td><td>' + esc(t.status) + (t.pending ? ' (pendente)' : '') + '</td><td>' + fromStr(t.date) + '</td><td' + (late ? ' style="color:#dc2626;font-weight:700"' : '') + '>' + (t.due ? fromUnix(t.due) + (late ? ' · vencido' : '') : '—') + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="text-secondary">Nenhum chamado aberto.</td></tr>';
    root.querySelector('#n-alerts').textContent = vis.length;
    chips(); sevUi();
    root.querySelector('#n-tickets').textContent = data.tickets.length;
  }

  function load() {
    fetch(root.dataset.api, { cache: 'no-store', credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j || j.error || !j.ok) throw new Error((j && j.error) || 'resposta inválida');
      data.alerts = (j.problems || []).filter(function (p) { return !p.r_eventid; }).sort(function (a, b) { return b.clock - a.clock || b.severity - a.severity; });
      data.tickets = (j.tickets || []).slice().sort(function (a, b) { return (a.due || 9e12) - (b.due || 9e12); });
      render();
    }).catch(function (e) {
      root.querySelectorAll('tbody').forEach(function (b) { b.innerHTML = '<tr><td colspan="6" class="text-danger">Não consegui carregar do painel: ' + esc(e.message) + '</td></tr>'; });
    });
  }

  function val(id) { return root.querySelector('#' + id).value; }

  function ambReport(a) {
    if (!a || !a.available || !a.series || !a.series.length) return '<p class="mut">Sem leituras de temperatura no período.</p>';
    var st = ambStats(a), now = a.temp != null ? a.temp : a.series[a.series.length - 1][1]; a.temp = now;
    var col = ambColor(a, now);
    return '<div class="amb"><div class="ambk" style="border-color:' + col + '"><div class="kl">Atual</div><div class="kv" style="color:' + col + '">' + now.toFixed(1) + ' °C</div><div class="kb" style="color:' + col + '">' + ambLabel(a, now) + '</div>' +
      (a.hum != null ? '<div class="kl">Umidade ' + a.hum + '%</div>' : '') + '</div><div class="ambc">' + ambSvg(a, 640, 178, true) +
      '<div class="mut">Mín <b>' + st.min.toFixed(1) + '</b> · Média <b>' + st.avg.toFixed(1) + '</b> · Máx <b>' + st.max.toFixed(1) + ' °C</b> · limites: atenção ' + a.warn + ' / crítico ' + a.crit + ' °C · ' + esc(a.host || '') + '</div></div></div>';
  }

  function build() {
    var vis = shown(), now = Date.now(), logo = root.dataset.logo ? 'data:image/png;base64,' + root.dataset.logo : '', who = root.dataset.user || '';
    var bySev = {}; vis.forEach(function (p) { bySev[p.severity] = (bySev[p.severity] || 0) + 1; });
    var unack = vis.filter(function (p) { return !p.ack; }).length, crit = vis.filter(function (p) { return p.severity >= 4; }).length;
    var late = data.tickets.filter(function (t) { return t.due && t.due * 1000 < now; }).length, pend = data.tickets.filter(function (t) { return t.pending; }).length;
    var groups = [], done = 0, total = 0;
    root.querySelectorAll('.card-body .col-md-6').forEach(function (col) {
      var items = [];
      col.querySelectorAll('label').forEach(function (l) { var c = l.querySelector('input').checked; total++; if (c) done++; items.push('<li class="' + (c ? 'ok' : '') + '"><span class="bx">' + (c ? '✔' : '') + '</span>' + esc(l.textContent.trim()) + '</li>'); });
      if (items.length) groups.push('<div class="cg"><h4>' + esc(col.querySelector('.fw-bold').textContent) + '</h4><ul>' + items.join('') + '</ul></div>');
    });
    var amb = data.amb && data.amb.available && data.amb.series && data.amb.series.length ? data.amb : null, ambNow = amb ? (amb.temp != null ? amb.temp : amb.series[amb.series.length - 1][1]) : null;
    var sevChips = [5, 4, 3, 2, 1].filter(function (n) { return bySev[n]; }).map(function (n) { return '<span class="chip" style="background:' + SEV[n][1] + '">' + SEV[n][0] + ' ' + bySev[n] + '</span>'; }).join(' ') || '<span class="mut">nenhum</span>';
    var kpi = function (l, v, c, sub) { return '<div class="kpi" style="border-left-color:' + c + '"><div class="kl">' + l + '</div><div class="kv">' + v + '</div><div class="ks">' + (sub || '&nbsp;') + '</div></div>'; };
    var points = [];
    if (crit) points.push('<b>' + crit + '</b> alerta(s) Desastre/Alta em aberto' + (vis.filter(function (p) { return p.severity >= 4 && !p.ack; }).length ? ', <b>' + vis.filter(function (p) { return p.severity >= 4 && !p.ack; }).length + '</b> sem ACK' : ''));
    if (late) points.push('<b>' + late + '</b> chamado(s) com SLA vencido');
    if (pend) points.push('<b>' + pend + '</b> chamado(s) pendente(s) de terceiros ou cliente');
    if (amb && ambNow >= amb.warn) points.push('Temperatura do datacenter em <b>' + ambNow.toFixed(1) + ' °C</b> (' + ambLabel(amb, ambNow).toLowerCase() + ')');
    if (done < total) points.push('Checklist com <b>' + (total - done) + '</b> item(ns) sem conferência');
    var rowsA = vis.map(function (p) { var s = SEV[p.severity] || SEV[0]; return '<tr><td><span class="chip" style="background:' + s[1] + '">' + s[0] + '</span></td><td>' + esc(grp(p) || '—') + '</td><td>' + esc(p.host) + '</td><td>' + esc(p.name) + '</td><td class="nw">' + fromUnix(p.clock) + '</td><td class="nw">' + (p.ack ? 'Em tratamento' : '<b>Sem ACK</b>') + '</td></tr>'; }).join('') || '<tr><td colspan="6" class="mut">Nenhum alerta em aberto.</td></tr>';
    var rowsT = data.tickets.map(function (t) { var l = t.due && t.due * 1000 < now; return '<tr><td class="nw">#' + t.id + '</td><td>' + esc(t.name) + '</td><td>' + esc(t.client) + '</td><td>' + esc(t.status) + '</td><td class="nw">' + fromStr(t.date) + '</td><td class="nw"' + (l ? ' style="color:#dc2626;font-weight:700"' : '') + '>' + (t.due ? fromUnix(t.due) + (l ? ' · vencido' : '') : '—') + '</td></tr>'; }).join('') || '<tr><td colspan="6" class="mut">Nenhum chamado aberto.</td></tr>';
    var obs = val('p_obs').trim(), when = fmt(new Date()) + ' · ' + new Date().getFullYear();
    var css = '@page{size:A4;margin:0 0 15mm 0;@bottom-left{content:"Confidencial · NOC 360 · ' + esc(when).replace(/"/g, '') + (who ? ' · ' + esc(who).replace(/"/g, '') : '') + '";font:8px Arial;color:#64748b;margin-left:14mm}@bottom-right{content:"Página " counter(page) " de " counter(pages);font:8px Arial;color:#64748b;margin-right:14mm}}' +
      '*{box-sizing:border-box}body{margin:0;font:11px/1.45 Arial,Helvetica,sans-serif;color:#0f172a;-webkit-print-color-adjust:exact;print-color-adjust:exact}' +
      '.hd{position:fixed;top:0;left:0;right:0;height:22mm;background:#0f172a;color:#fff;display:flex;align-items:center;gap:12px;padding:0 14mm;border-bottom:3px solid #0ea5e9}.hd img{height:15mm;width:auto}' +
      '.hd .t{flex:1}.hd .t b{display:block;font-size:15px;letter-spacing:.02em}.hd .t span{font-size:10px;color:#94a3b8;text-transform:uppercase;letter-spacing:.08em}.hd .r{text-align:right;font-size:10px;color:#cbd5e1}' +
      'table.pg{width:100%;border-collapse:collapse}table.pg>thead td,table.pg>tfoot td{padding:0;border:0}.hs{height:27mm}.fs{height:2mm}.body{padding:0 14mm}' +
      'h2{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#0f172a;border-bottom:2px solid #0ea5e9;padding:0 0 3px;margin:16px 0 8px;page-break-after:avoid}h4{margin:0 0 3px;font-size:10.5px;color:#0369a1}' +
      '.meta{display:grid;grid-template-columns:repeat(4,1fr);gap:6px;margin-bottom:10px}.meta>div{border:1px solid #e2e8f0;border-radius:4px;padding:5px 8px;background:#f8fafc}.meta .l{font-size:8px;text-transform:uppercase;letter-spacing:.06em;color:#64748b}.meta .v{font-weight:700;font-size:11px}' +
      '.kpis{display:grid;grid-template-columns:repeat(5,1fr);gap:6px}.kpi{border:1px solid #e2e8f0;border-left:4px solid #0ea5e9;border-radius:4px;padding:6px 8px;background:#fff}.kl{font-size:8px;text-transform:uppercase;letter-spacing:.06em;color:#64748b;font-weight:700}.kv{font-size:20px;font-weight:800;line-height:1.15}.ks{font-size:9px;color:#475569}' +
      '.att{margin:8px 0 0;padding:6px 10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:4px;font-size:10.5px}.att ul{margin:3px 0 0;padding-left:16px}' +
      '.cl{display:grid;grid-template-columns:1fr 1fr;gap:6px 18px}.cg ul{list-style:none;margin:0;padding:0}.cg li{display:flex;gap:6px;padding:1.5px 0;font-size:10px}.bx{flex:none;width:11px;height:11px;border:1px solid #64748b;border-radius:2px;font-size:9px;line-height:10px;text-align:center;color:#fff}.cg li.ok .bx{background:#16a34a;border-color:#16a34a}' +
      '.prog{height:5px;background:#e2e8f0;border-radius:3px;margin:2px 0 8px}.prog i{display:block;height:5px;background:#16a34a;border-radius:3px}' +
      'table.t{width:100%;border-collapse:collapse;font-size:9.5px}table.t th{background:#0f172a;color:#fff;text-align:left;padding:4px 6px;font-size:8.5px;text-transform:uppercase;letter-spacing:.05em}table.t td{padding:3.5px 6px;border-bottom:1px solid #e2e8f0;vertical-align:top}table.t tr:nth-child(even) td{background:#f8fafc}table.t tr{page-break-inside:avoid}table.t thead{display:table-header-group}.nw{white-space:nowrap}' +
      '.chip{display:inline-block;color:#fff;border-radius:9px;padding:1px 7px;font-size:8.5px;font-weight:700}.mut{color:#64748b;font-size:9.5px}' +
      '.amb{display:flex;gap:10px;align-items:center}.ambk{flex:none;width:96px;border:1px solid;border-left-width:4px;border-radius:4px;padding:6px 8px;text-align:center}.ambk .kv{font-size:19px}.ambk .kb{font-weight:700;font-size:10px}.ambc{flex:1;min-width:0}.ambc svg{width:100%;height:auto}' +
      '.obs{border:1px solid #cbd5e1;border-radius:4px;min-height:60px;padding:7px 9px;white-space:pre-wrap;background:#fff}figure{margin:8px 0;page-break-inside:avoid}figure img{max-width:100%;max-height:420px;border:1px solid #cbd5e1}figcaption{font-size:9px;color:#64748b}' +
      '.sig{display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:34px;page-break-inside:avoid}.sig div{border-top:1px solid #0f172a;padding-top:3px;font-size:10px}';
    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><title>Passagem de turno — ' + esc(val('p_shift')) + '</title><style>' + css + '</style></head><body>' +
      '<div class="hd">' + (logo ? '<img src="' + logo + '" alt="OAK">' : '') + '<div class="t"><span>NOC 360</span><b>Passagem de turno</b></div><div class="r">' + esc(val('p_shift')) + '<br>Gerado em ' + fmt(new Date()) + '</div></div>' +
      '<table class="pg"><thead><tr><td><div class="hs"></div></td></tr></thead><tbody><tr><td><div class="body">' +
      '<div class="meta"><div><div class="l">Turno que encerra</div><div class="v">' + esc(val('p_shift')) + '</div></div><div><div class="l">Entrega</div><div class="v">' + esc(val('p_out') || '—') + '</div></div><div><div class="l">Assume</div><div class="v">' + esc(val('p_in') || '—') + '</div></div><div><div class="l">Plantonista</div><div class="v">' + esc(val('p_pl') || '—') + '</div></div></div>' +
      '<h2 style="margin-top:4px">Resumo</h2><div class="kpis">' +
      kpi('Chamados abertos', data.tickets.length, '#8b5cf6', pend + ' pendente(s)') + kpi('SLA vencido', late, late ? '#dc2626' : '#16a34a', 'chamados') +
      kpi('Alertas em aberto', vis.length, '#0ea5e9', sevChips) + kpi('Sem ACK', unack, unack ? '#dc2626' : '#16a34a', 'de ' + vis.length + ' alertas') +
      kpi('Temperatura', amb ? ambNow.toFixed(1) + ' °C' : '—', amb ? ambColor(amb, ambNow) : '#94a3b8', amb ? ambLabel(amb, ambNow) : 'sem leitura') + '</div>' +
      '<div class="att"><b>Pontos de atenção</b>' + (points.length ? '<ul><li>' + points.join('</li><li>') + '</li></ul>' : '<div>Sem pendências críticas registradas.</div>') + '</div>' +
      '<h2>Checklist de passagem · ' + done + ' de ' + total + ' conferidos</h2><div class="prog"><i style="width:' + (total ? Math.round(done / total * 100) : 0) + '%"></i></div><div class="cl">' + groups.join('') + '</div>' +
      '<h2>Temperatura do datacenter · últimas 12 horas</h2>' + ambReport(data.amb) +
      '<h2>Chamados abertos (' + data.tickets.length + ')</h2><table class="t"><thead><tr><th>#</th><th>Chamado</th><th>Cliente</th><th>Status</th><th>Aberto em</th><th>Prazo (SLA)</th></tr></thead><tbody>' + rowsT + '</tbody></table>' +
      '<h2>Alertas do Zabbix em aberto (' + vis.length + ')</h2><div class="mut" style="margin-bottom:4px">Severidades incluídas: ' + sevOn.slice().sort(function (a, b) { return b - a; }).map(function (n) { return SEV[n][0]; }).join(', ') + '.' + (ex.length ? ' Expurgados: ' + esc(ex.join(', ')) + '.' : '') + ' ' + (data.alerts.length - vis.length) + ' alerta(s) fora da passagem.</div>' +
      '<table class="t"><thead><tr><th>Severidade</th><th>Cliente / grupo</th><th>Host</th><th>Problema</th><th>Desde</th><th>Situação</th></tr></thead><tbody>' + rowsA + '</tbody></table>' +
      '<h2>Observações e pendências</h2><div class="obs">' + (obs ? esc(obs) : '<span class="mut">Sem observações.</span>') + '</div>' + filesHtml() +
      '<div class="sig"><div>Entrega: ' + esc(val('p_out')) + '</div><div>Assume: ' + esc(val('p_in')) + '</div></div>' +
      '</div></td></tr></tbody><tfoot><tr><td><div class="fs"></div></td></tr></tfoot></table></body></html>';
  }

  root.addEventListener('click', function (e) {
    var h = e.target.closest('[data-hide]'), r = e.target.closest('[data-rm]');
    if (h) { e.preventDefault(); addTerm(h.dataset.hide); }
    if (r) { e.preventDefault(); ex.splice(+r.dataset.rm, 1); saveEx(); }
  });
  root.querySelectorAll('.sev-chk').forEach(function (c) {
    c.addEventListener('change', function () {
      sevOn = [].slice.call(root.querySelectorAll('.sev-chk')).filter(function (x) { return x.checked; }).map(function (x) { return +x.value; });
      try { localStorage.setItem(SKEY, JSON.stringify(sevOn)); } catch (e) {}
      render();
    });
  });
  root.querySelector('#p_files').addEventListener('change', function (e) { addFiles(e.target.files); e.target.value = ''; });
  root.addEventListener('click', function (e) { var r = e.target.closest('[data-rmf]'); if (r) { e.preventDefault(); files.splice(+r.dataset.rmf, 1); renderFiles(); } });
  root.querySelector('#ex-add').addEventListener('click', function () { var i = root.querySelector('#ex-term'); addTerm(i.value); i.value = ''; });
  root.querySelector('#ex-term').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); root.querySelector('#ex-add').click(); } });
  root.querySelector('#pass-reload').addEventListener('click', function () { load(); loadAmb(); });
  root.querySelector('#pass-print').addEventListener('click', function () {
    var w = window.open('', '_blank'); if (!w) return; w.document.write(build()); w.document.close(); w.focus(); setTimeout(function () { w.print(); }, 300);
  });
  root.querySelector('#pass-save').addEventListener('click', function () {
    var d = new Date(), name = 'passagem-de-turno-' + d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + '-' + pad(d.getHours()) + pad(d.getMinutes()) + '.html';
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([build()], { type: 'text/html;charset=utf-8' })); a.download = name; document.body.appendChild(a); a.click(); a.remove();
  });
  load(); loadAmb();
})();
