'use strict';

// Panel tarayıcıda çalışıyor, istekler nginx üzerinden /s/<sunucu>/ altına gidiyor.
const SERVERS = [
  { key: 'fpm', name: 'php-fpm', port: 8281 },
  { key: 'frankenphp', name: 'frankenphp', port: 8282 },
  { key: 'frankenphp-worker', name: 'frankenphp-worker', port: 8283 },
  { key: 'roadrunner', name: 'roadrunner', port: 8284 },
  { key: 'swoole', name: 'swoole', port: 8285 },
];

const checkpoint = (r) => (r.report?.checkpoints || [])[0];
const taskCount = (r) => r.output?.tasks ?? r.params?.tasks ?? 1;

const SCENARIOS = {
  io: {
    title: 'I/O bekleme',
    intro: 'Yavaş bir dış servise N istek. Sırayla gidince süreler toplanıyor, async yöntemlerde üst üste biniyor. ' +
      'Burada asıl bakılacak şey: beklerken CPU harcanıyor mu, her kütüphane belleğe ne ekliyor, istekler zaman çizelgesinde nasıl diziliyor.',
    params: [
      { key: 'requests', label: 'İstek sayısı', value: 5, min: 1, max: 50 },
      { key: 'ms', label: 'Her istek bekler (ms)', value: 500, min: 0, max: 5000 },
      { key: 'target', label: 'Hedef', type: 'select', options: [['local', 'Yerel yavaş API'], ['external', 'Dış adres (EXTERNAL_URL)']] },
    ],
    metrics: [
      { key: 'wall', label: 'Süre', unit: 'ms', get: (r) => r.report.wall_ms },
      { key: 'cpu', label: 'CPU', unit: 'ms', get: (r) => r.report.cpu.total_ms, hint: 'Beklerken harcanan CPU. Düşük olması iyi: process boşta uyuyor demek.' },
      { key: 'php', label: 'PHP bellek tepe', unit: 'B', get: (r) => r.report.memory.php_peak_extra_bytes, hint: 'Çalıştırma süresince PHP\'nin ayırdığı en fazla ek bellek (memory_get_peak_usage).' },
      { key: 'rss', label: 'RSS tepe', unit: 'KB', get: (r) => r.report.memory.rss_peak_kb, hint: 'Process\'in işletim sistemindeki en yüksek belleği. FrankenPHP\'de bütün thread\'ler tek process olduğu için büyük görünür.' },
    ],
  },
  idle: {
    title: 'Boşta bekleyen görev',
    intro: 'N görev aç, hepsi aynı anda beklesin. İş yok, sadece bekleme. Hepsi beklerken bellek ölçülüyor ve görev sayısına bölünüyor. ' +
      'Fiber ve coroutine binlerce açılabiliyor, thread ve process en fazla 64 ile sınırlı.',
    params: [
      { key: 'tasks', label: 'Görev sayısı', value: 1000, min: 1, max: 20000 },
      { key: 'ms', label: 'Her görev bekler (ms)', value: 300, min: 50, max: 5000 },
    ],
    metrics: [
      { key: 'phpPer', label: 'Görev başına PHP belleği', unit: 'B', get: (r) => checkpoint(r) && checkpoint(r).php_bytes / taskCount(r), hint: 'memory_get_usage() farkı. Thread ve fork\'ta işçilerin belleği ayrı olduğu için burada neredeyse sıfır.' },
      { key: 'osPer', label: 'Görev başına sistem belleği', unit: 'B', get: (r) => { const c = checkpoint(r); if (!c) return null; const kb = c.children ? c.children.pss_kb : c.rss_kb; return kb * 1024 / taskCount(r); }, hint: 'fork\'ta çocukların PSS toplamı, diğerlerinde process RSS artışı. Kalıcı worker\'larda önceki isteklerden kalan bellek tekrar kullanıldığı için düşük çıkabilir; ilk çalıştırmaya bakın.' },
      { key: 'tasks', label: 'Açılan görev', unit: '', get: (r) => r.output?.tasks },
      { key: 'cpu', label: 'CPU', unit: 'ms', get: (r) => r.report.cpu.total_ms },
    ],
  },
  cpu: {
    title: 'CPU',
    intro: 'Asal sayma işi N işçiye bölünüyor. Beklenecek bir şey yok, async burada işe yaramıyor. ' +
      '"Çekirdek" toplam CPU süresinin duvar saatine oranı: 4 işçide 4\'e yakınsa gerçekten paralel çalışmış.',
    params: [
      { key: 'limit', label: 'Üst sınır', value: 2000000, min: 1000, max: 20000000 },
      { key: 'workers', label: 'İşçi sayısı', value: 4, min: 1, max: 16 },
    ],
    metrics: [
      { key: 'wall', label: 'Süre', unit: 'ms', get: (r) => r.report.wall_ms },
      { key: 'cores', label: 'Kullanılan çekirdek', unit: 'x', get: (r) => r.report.cpu.cores },
      { key: 'cpu', label: 'Toplam CPU', unit: 'ms', get: (r) => r.report.cpu.total_ms, hint: 'Ana process + işçiler. Process açan yöntemlerde açılış maliyeti de buraya ekleniyor.' },
      { key: 'php', label: 'PHP bellek tepe', unit: 'B', get: (r) => r.report.memory.php_peak_extra_bytes },
    ],
  },
};

const state = {
  scenario: 'io',
  metric: { io: 'wall', idle: 'phpPer', cpu: 'wall' },
  methods: null,          // /api/methods cevabı
  results: {},            // "senaryo|sunucu|yöntem" → cevap
  selected: null,
  running: false,
};

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const resultKey = (scenario, server, method) => `${scenario}|${server}|${method}`;

// Tür gruplaması: yöntemler dört kutuda gösteriliyor
const METHOD_GROUPS = [
  { key: 'sync', name: 'Senkron', desc: 'Sırayla çalışır, her bekleme süreye eklenir. Referans.',
    keys: ['sync'] },
  { key: 'fiber', name: 'Fiber / event loop', desc: 'Tek process, tek çekirdek. Bekleyen işi askıya alıp diğerine geçer.',
    keys: ['fiber', 'reactphp', 'amphp', 'swoole-coroutine'] },
  { key: 'http', name: 'HTTP istemcileri', desc: 'İstekleri curl ile aynı anda gönderir, fiber kullanmaz.',
    keys: ['curl-multi', 'symfony-http-client', 'guzzle'] },
  { key: 'parallel', name: 'Thread / process', desc: 'Gerçek paralellik: iş birden çok çekirdeğe yayılır.',
    keys: null }, // geri kalan her şey
];

function groupMethods(methods) {
  const groups = METHOD_GROUPS.map((g) => ({ ...g, items: [] }));
  for (const m of methods) {
    const g = groups.find((x) => x.keys?.includes(m.key)) || groups[groups.length - 1];
    g.items.push(m);
  }
  return groups.filter((g) => g.items.length);
}

// ---------------------------------------------------------------- biçimlendirme

const nf = (digits) => new Intl.NumberFormat('tr-TR', { maximumFractionDigits: digits, minimumFractionDigits: 0 });

function format(value, unit) {
  if (value === null || value === undefined || Number.isNaN(value)) return '–';
  if (unit === 'B') return bytes(value);
  if (unit === 'KB') return bytes(value * 1024);
  if (unit === 'ms') return `${nf(value < 10 ? 1 : 0).format(value)} ms`;
  if (unit === 'x') return `${nf(2).format(value)}×`;
  return nf(0).format(value);
}

function bytes(b) {
  const abs = Math.abs(b);
  if (abs < 1024) return `${nf(0).format(b)} B`;
  if (abs < 1024 * 1024) return `${nf(1).format(b / 1024)} KB`;
  return `${nf(1).format(b / 1024 / 1024)} MB`;
}

// ---------------------------------------------------------------- sunucu kartları

function renderServers() {
  $('servers').innerHTML = SERVERS.map((s) => `
    <li id="srv-${s.key}">
      <strong><span class="dot" aria-hidden="true"></span>${esc(s.name)}</strong>
      <span class="meta">:${s.port} · bekleniyor</span>
    </li>`).join('');
}

async function pingAll() {
  await Promise.all(SERVERS.map(async (s) => {
    const el = $(`srv-${s.key}`);
    const started = performance.now();
    try {
      const res = await fetch(`/s/${s.key}/ping`, { signal: AbortSignal.timeout(1500), cache: 'no-store' });
      const p = await res.json();
      const ms = Math.round(performance.now() - started);
      el.className = 'up';
      el.querySelector('.meta').textContent = `${ms} ms · pid ${p.pid} · ${p.served}. istek · ${bytes((p.rss_kb || 0) * 1024)}`;
      el.title = 'Kalıcı worker\'larda istek sayacı artar, FPM ve klasik FrankenPHP\'de hep 1 kalır.';
    } catch {
      el.className = 'down';
      el.querySelector('.meta').textContent = 'cevap yok (meşgul ya da kapalı)';
    }
  }));
  setTimeout(pingAll, 2000);
}

// ---------------------------------------------------------------- form

function renderTabs() {
  $('tabs').innerHTML = Object.entries(SCENARIOS).map(([key, s]) =>
    `<button type="button" role="tab" data-scenario="${key}" aria-selected="${key === state.scenario}">${esc(s.title)}</button>`).join('');
}

function renderControls() {
  const s = SCENARIOS[state.scenario];
  $('intro').textContent = s.intro;

  $('params').innerHTML = s.params.map((p) => {
    if (p.type === 'select') {
      const external = state.methods?.external_target;
      return `<label>${esc(p.label)}<select name="${p.key}">${p.options.map(([v, t]) =>
        `<option value="${v}" ${v === 'external' && !external ? 'disabled' : ''}>${esc(t)}${v === 'external' && !external ? ' – tanımlı değil' : ''}</option>`).join('')}</select></label>`;
    }
    return `<label>${esc(p.label)}<input type="number" name="${p.key}" value="${p.value}" min="${p.min}" max="${p.max}"></label>`;
  }).join('');

  $('serverPick').innerHTML = SERVERS.map((srv) =>
    `<label><input type="checkbox" name="server" value="${srv.key}" checked>${esc(srv.name)}</label>`).join('');

  const methods = state.methods?.[state.scenario] || [];
  $('methodPick').innerHTML = groupMethods(methods).map((g) =>
    `<div class="group ${g.key}">
      <label class="group-name"><input type="checkbox" data-group="${g.key}" checked>${esc(g.name)}</label>
      <p class="group-desc">${esc(g.desc)}</p>
      ${g.items.map((m) =>
        `<label title="${esc(m.description)}"><input type="checkbox" name="method" value="${m.key}" data-in="${g.key}" checked>${esc(m.key)}</label>`).join('')}
    </div>`).join('');

  // Grup kutusu içindekileri topluca açıp kapatıyor, tek tek seçilince de durumu güncelleniyor
  $('methodPick').onchange = (e) => {
    const box = e.target;
    const pick = $('methodPick');
    if (box.dataset.group) {
      pick.querySelectorAll(`input[data-in="${box.dataset.group}"]`).forEach((i) => { i.checked = box.checked; });
      return;
    }
    const items = [...pick.querySelectorAll(`input[data-in="${box.dataset.in}"]`)];
    const head = pick.querySelector(`input[data-group="${box.dataset.in}"]`);
    const on = items.filter((i) => i.checked).length;
    head.checked = on === items.length;
    head.indeterminate = on > 0 && on < items.length;
  };
}

function formParams() {
  const form = $('controls');
  const params = new URLSearchParams();
  for (const p of SCENARIOS[state.scenario].params) params.set(p.key, form.elements[p.key].value);
  return params;
}

const checked = (name) => [...$('controls').querySelectorAll(`input[name="${name}"]:checked`)].map((i) => i.value);

// ---------------------------------------------------------------- çalıştırma

async function runOne(server, method, params) {
  const key = resultKey(state.scenario, server, method);
  state.results[key] = { running: true };
  renderMatrix();

  try {
    const res = await fetch(`/s/${server}/api/${state.scenario}/${method}?${params}`, { cache: 'no-store' });
    const text = await res.text();
    try {
      state.results[key] = JSON.parse(text);
    } catch {
      state.results[key] = { status: res.status, error: `JSON gelmedi: ${text.slice(0, 200)}` };
    }
  } catch (e) {
    state.results[key] = { status: 0, error: `İstek başarısız: ${e.message}` };
  }

  renderMatrix();
  if (state.selected === key) renderDetail();
}

async function runSelected(event) {
  event.preventDefault();
  if (state.running) return;

  const servers = checked('server');
  const methods = checked('method');
  const params = formParams();
  const total = servers.length * methods.length;
  let done = 0;

  state.running = true;
  $('runAll').disabled = true;

  // Sırayla: aynı anda çalışırlarsa birbirlerinin CPU ve RAM ölçümünü bozarlar
  for (const server of servers) {
    for (const method of methods) {
      $('progress').textContent = `${++done}/${total}: ${server} → ${method}`;
      await runOne(server, method, params);
    }
  }

  $('progress').textContent = `${total} çalıştırma bitti`;
  state.running = false;
  $('runAll').disabled = false;
}

// ---------------------------------------------------------------- matris

function currentMetric() {
  const s = SCENARIOS[state.scenario];
  return s.metrics.find((m) => m.key === state.metric[state.scenario]) || s.metrics[0];
}

function renderMetrics() {
  const s = SCENARIOS[state.scenario];
  const active = currentMetric();
  $('metrics').innerHTML = s.metrics.map((m) =>
    `<button type="button" role="radio" data-metric="${m.key}" aria-checked="${m.key === active.key}">${esc(m.label)}</button>`).join('');
  $('metricHint').textContent = active.hint || '';
}

function renderMatrix() {
  const methods = state.methods?.[state.scenario] || [];
  const metric = currentMetric();

  const value = (r) => {
    if (!r || r.running || r.status !== 200) return null;
    try { return metric.get(r); } catch { return null; }
  };

  // Çubuklar tablodaki en büyük değere göre ölçekleniyor
  let max = 0;
  for (const m of methods) for (const s of SERVERS) {
    const v = value(state.results[resultKey(state.scenario, s.key, m.key)]);
    if (v > max) max = v;
  }

  const cell = (server, method) => {
    const key = resultKey(state.scenario, server, method);
    const r = state.results[key];
    const sel = state.selected === key ? ' selected' : '';
    let cls = 'empty', text = 'çalıştır', width = 0, tip = '';

    if (r?.running) { cls = 'running'; text = 'çalışıyor…'; }
    else if (r && r.status === 501) { cls = 'na'; text = 'bu sunucuda yok'; tip = r.error; }
    else if (r && r.status !== 200) { cls = 'err'; text = `hata ${r.status}`; tip = r.error; }
    else if (r) {
      const v = value(r);
      cls = 'ok';
      text = format(v, metric.unit);
      width = max > 0 && v > 0 ? Math.max(2, (v / max) * 100) : 0;
    }

    return `<td class="${sel.trim()}" data-key="${key}" data-server="${server}" data-method="${method}" ${tip ? `data-tip="${esc(tip)}"` : ''}>
      <div class="cell ${cls}"><span class="value">${esc(text)}</span>${cls === 'ok' ? `<span class="track"><span class="fill" style="width:${width}%"></span></span>` : ''}</div></td>`;
  };

  $('matrix').innerHTML = `
    <thead><tr><th scope="col">yöntem</th>${SERVERS.map((s) => `<th scope="col">${esc(s.name)}</th>`).join('')}</tr></thead>
    <tbody>${methods.map((m) => `<tr><th scope="row" title="${esc(m.description)}">${esc(m.key)}</th>${SERVERS.map((s) => cell(s.key, m.key)).join('')}</tr>`).join('')}</tbody>`;
}

// ---------------------------------------------------------------- detay

function renderDetail() {
  const el = $('detail');
  const r = state.results[state.selected];
  if (!r || r.running) { el.hidden = true; return; }

  const [scenario, server, method] = state.selected.split('|');
  const info = (state.methods?.[scenario] || []).find((m) => m.key === method) || {};
  const rep = r.report;
  el.hidden = false;

  let html = `<div class="detail-head"><code>${esc(method)}</code><span>@ ${esc(r.server || server)}</span>
    <span class="desc">${esc(info.description)}</span></div>`;

  if (r.error) {
    html += `<div class="error-box"><strong>${r.status === 501 ? 'Bu sunucuda çalışmıyor' : 'Hata'}:</strong> ${esc(r.error)}</div>`;
  }

  if (rep) {
    html += tiles(scenario, r);
    html += `<div class="grid2">
      <div class="block timeline"><h3>Zaman çizelgesi</h3>${timeline(r)}</div>
      <div class="block"><h3>Akış (kodun yazdıkları)</h3>${logView(rep.log)}${notesView(rep.notes)}</div>
    </div>`;
    if (rep.checkpoints?.length) html += `<div class="block"><h3>Hepsi beklerken</h3>${checkpointsView(r)}</div>`;
    if (scenario === 'cpu' && r.output?.workers) html += `<div class="block"><h3>İşçiler</h3>${workersView(r)}</div>`;
    html += `<div class="block"><details ${scenario === 'io' ? 'open' : ''}><summary>Dönen çıktı (output)</summary><pre class="code">${esc(JSON.stringify(trimOutput(r.output), null, 2))}</pre></details></div>`;
    html += `<div class="block"><details><summary>Ham JSON cevabı</summary><pre class="code">${esc(JSON.stringify(r, null, 2))}</pre></details></div>`;
  }

  if (info.source) {
    html += `<div class="block"><h3>Kod <span class="hint">${esc(info.file)}</span></h3><pre class="code">${highlight(info.source)}</pre></div>`;
  }

  el.innerHTML = html;
}

function tiles(scenario, r) {
  const rep = r.report, mem = rep.memory, cpu = rep.cpu;
  const items = [
    ['Süre', format(rep.wall_ms, 'ms'), 'duvar saati'],
    ['CPU', format(cpu.total_ms, 'ms'), `kendisi ${format(cpu.self_ms, 'ms')} · çocuklar ${format(cpu.children_ms, 'ms')}`],
    ['Çekirdek', format(cpu.cores, 'x'), 'CPU / süre'],
    ['PHP bellek tepe', format(mem.php_peak_extra_bytes, 'B'), `öncesi ${format(mem.php_before_bytes, 'B')}`],
    ['RSS tepe', format(mem.rss_peak_kb, 'KB'), `öncesi ${format(mem.rss_before_kb, 'KB')}`],
    ['Thread', `${rep.threads.before} → ${rep.threads.after}`, 'process içindeki thread sayısı'],
  ];

  if (scenario === 'idle' && checkpoint(r)) {
    const s = SCENARIOS.idle.metrics;
    items.unshift(
      ['Görev', format(r.output?.tasks, ''), `${format(r.output?.finished, '')} tanesi bitti`],
      ['Görev başına PHP', format(s[0].get(r), 'B'), 'memory_get_usage farkı / görev'],
      ['Görev başına sistem', format(s[1].get(r), 'B'), checkpoint(r).children ? 'çocukların PSS toplamı / görev' : 'RSS farkı / görev'],
    );
  }
  if (scenario === 'cpu' && r.output) {
    items.unshift(['Asal sayısı', format(r.output.primes, ''), 'bütün işçiler aynı sonucu bulmalı']);
  }
  if (mem.child_max_rss_kb) {
    items.push(['En büyük çocuk', format(mem.child_max_rss_kb, 'KB'), 'getrusage ru_maxrss']);
  }

  return `<div class="tiles">${items.map(([label, num, sub]) =>
    `<div class="tile"><div class="label">${esc(label)}</div><div class="num">${esc(num)}</div><div class="sub">${esc(sub)}</div></div>`).join('')}</div>`;
}

function logView(log) {
  if (!log?.length) return '<p class="hint">Bu çalıştırma bir şey yazmadı.</p>';
  return `<pre class="console">${log.map((l) => `<span class="t">${esc(format(l.t, 'ms'))}</span>${esc(l.message)}`).join('\n')}</pre>`;
}

function notesView(notes) {
  const entries = Object.entries(notes || {});
  if (!entries.length) return '';
  return `<h3 style="margin-top:12px">Notlar</h3><table class="kv">${entries.map(([k, v]) =>
    `<tr><th>${esc(k)}</th><td>${esc(typeof v === 'object' ? JSON.stringify(v) : v)}</td></tr>`).join('')}</table>`;
}

function checkpointsView(r) {
  return `<table class="kv">${r.report.checkpoints.map((c) => `
    <tr><th>${esc(c.label)} <span class="hint">(${esc(format(c.t, 'ms'))})</span></th><td>
      PHP +${esc(format(c.php_bytes, 'B'))} · RSS +${esc(format(c.rss_kb, 'KB'))} · ${esc(c.threads)} thread
      ${c.children ? `<br>${c.children.count} çocuk: RSS toplamı ${esc(format(c.children.rss_kb, 'KB'))}, PSS toplamı ${esc(format(c.children.pss_kb, 'KB'))}` : ''}
    </td></tr>`).join('')}</table>`;
}

function workersView(r) {
  const parentPid = r.pid;
  return `<table class="kv"><tr><th>işçi</th><td>pid / tid · CPU · heap tepe · RSS</td></tr>${r.output.workers.map((w) => `
    <tr><th>${w.worker} <span class="hint">${w.pid === parentPid ? 'aynı process' : 'ayrı process'}</span></th>
    <td>${w.pid} / ${w.tid ?? '–'} · ${esc(format(w.cpu_ms, 'ms'))} · ${esc(format(w.heap_peak_bytes, 'B'))} · ${esc(format(w.rss_kb, 'KB'))}</td></tr>`).join('')}</table>`;
}

// I/O cevabında 50 istek olabilir, ilk üçü neye benzediğini göstermeye yeter
function trimOutput(output) {
  if (Array.isArray(output) && output.length > 3) return [...output.slice(0, 3), `… ${output.length - 3} tane daha`];
  return output;
}

// ---------------------------------------------------------------- zaman çizelgesi (SVG)

function timeline(r) {
  const rep = r.report;
  const total = Math.max(rep.wall_ms, 1);
  const spans = rep.spans || [];
  const maxLanes = 40;
  const lanes = [{ id: 'çalıştırma', from: 0, to: rep.wall_ms, whole: true }, ...spans.slice(0, maxLanes)];

  const W = 760, left = 92, right = 12, top = 8, laneH = 16, barH = 10;
  const plotW = W - left - right;
  // Ölçüm etiketleri ile eksen yazıları üst üste binmesin diye altta iki satırlık yer
  const H = top + lanes.length * laneH + (rep.checkpoints?.length ? 40 : 26);
  const x = (t) => left + (Math.min(Math.max(t, 0), total) / total) * plotW;

  const step = niceStep(total / 5);
  const ticks = [];
  for (let t = 0; t <= total + 0.0001; t += step) ticks.push(t);

  const kinds = new Set();
  const bars = lanes.map((s, i) => {
    const y = top + i * laneH;
    const other = !s.whole && s.pid !== undefined && s.pid !== r.pid;
    kinds.add(s.whole ? 'whole' : other ? 'other' : 'same');
    const x1 = x(s.from), w = Math.max(2, x(s.to) - x1);
    const tip = s.whole
      ? `Bütün çalıştırma: ${format(rep.wall_ms, 'ms')}`
      : `${s.id}: ${format(s.from, 'ms')} → ${format(s.to, 'ms')} (${format(s.to - s.from, 'ms')})` +
        (s.pid !== undefined ? `<br><span class="mono">pid ${s.pid} · tid ${s.tid ?? '–'} · CPU ${format(s.cpu_ms, 'ms')}</span>` : '');
    return `<g class="lane">
      <text x="${left - 6}" y="${y + barH}" text-anchor="end">${esc(s.id)}</text>
      <rect class="span ${other ? 'other' : ''}" x="${x1}" y="${y + 2}" width="${w}" height="${barH}" rx="2" ${s.whole ? 'opacity=".35"' : ''}></rect>
      <rect class="hit" x="${left}" y="${y}" width="${plotW}" height="${laneH}" data-tip="${esc(tip)}"></rect>
    </g>`;
  }).join('');

  const marks = (rep.checkpoints || []).map((c) => `<g class="checkpoint">
      <line x1="${x(c.t)}" x2="${x(c.t)}" y1="${top}" y2="${top + lanes.length * laneH}"></line>
      <text x="${Math.min(x(c.t) + 4, W - 120)}" y="${top + lanes.length * laneH + 12}">${esc(c.label)}</text></g>`).join('');

  const svg = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Zaman çizelgesi, toplam ${esc(format(total, 'ms'))}">
    <g class="grid">${ticks.map((t) => `<line x1="${x(t)}" x2="${x(t)}" y1="${top}" y2="${top + lanes.length * laneH}"></line>`).join('')}</g>
    ${bars}${marks}
    <g class="axis">${ticks.map((t) => `<text x="${x(t)}" y="${H - 2}" text-anchor="middle">${esc(format(t, 'ms'))}</text>`).join('')}</g>
  </svg>`;

  const legend = [];
  if (kinds.has('same')) legend.push('<span><i style="background:var(--span)"></i>aynı process</span>');
  if (kinds.has('other')) legend.push('<span><i style="background:var(--span-2)"></i>ayrı process</span>');
  if (rep.checkpoints?.length) legend.push('<span><i style="background:var(--mark)"></i>ölçüm anı</span>');
  const more = spans.length > maxLanes ? `<span>ilk ${maxLanes} satır gösteriliyor (${spans.length} toplam)</span>` : '';

  return svg + `<div class="legend">${legend.join('')}${more}</div>`;
}

function niceStep(raw) {
  const pow = 10 ** Math.floor(Math.log10(raw || 1));
  const n = raw / pow;
  return (n < 1.5 ? 1 : n < 3.5 ? 2 : n < 7.5 ? 5 : 10) * pow;
}

// ---------------------------------------------------------------- kod görünümü

// Sadece yorumları soluklaştırıyoruz, gerisi düz. "http://" gibi şeylere dokunmasın diye
// satır yorumu ancak satır başında ya da boşluktan sonra sayılıyor.
function highlight(source) {
  return esc(source)
    .replace(/\/\*[\s\S]*?\*\//g, (m) => `<span class="c">${m}</span>`)
    .replace(/(^|\s)(\/\/[^\n]*)/g, (m, pre, c) => `${pre}<span class="c">${c}</span>`);
}

// ---------------------------------------------------------------- olaylar

function showTip(target, event) {
  const tip = $('tooltip');
  const html = target?.dataset.tip;
  if (!html) { tip.hidden = true; return; }
  // data-tip'ler kendi ürettiğimiz, önceden kaçırılmış metin
  tip.innerHTML = html;
  tip.hidden = false;
  const pad = 12;
  const { innerWidth: vw } = window;
  let left = event.clientX + pad;
  if (left + tip.offsetWidth > vw - 8) left = event.clientX - tip.offsetWidth - pad;
  tip.style.left = `${Math.max(8, left)}px`;
  tip.style.top = `${event.clientY + pad}px`;
}

function bind() {
  $('tabs').addEventListener('click', (e) => {
    const b = e.target.closest('button[data-scenario]');
    if (!b) return;
    state.scenario = b.dataset.scenario;
    state.selected = null;
    renderTabs(); renderControls(); renderMetrics(); renderMatrix(); renderDetail();
  });

  $('metrics').addEventListener('click', (e) => {
    const b = e.target.closest('button[data-metric]');
    if (!b) return;
    state.metric[state.scenario] = b.dataset.metric;
    renderMetrics(); renderMatrix();
  });

  $('matrix').addEventListener('click', (e) => {
    const td = e.target.closest('td[data-key]');
    if (!td) return;
    state.selected = td.dataset.key;
    if (!state.results[td.dataset.key] && !state.running) {
      runOne(td.dataset.server, td.dataset.method, formParams()).then(renderDetail);
    }
    renderMatrix(); renderDetail();
    $('detail').scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  $('controls').addEventListener('submit', runSelected);
  $('clear').addEventListener('click', () => {
    for (const k of Object.keys(state.results)) if (k.startsWith(`${state.scenario}|`)) delete state.results[k];
    state.selected = null;
    renderMatrix(); renderDetail();
  });

  document.addEventListener('mousemove', (e) => showTip(e.target.closest('[data-tip]'), e));
}

async function loadMethods() {
  for (const s of SERVERS) {
    try {
      const res = await fetch(`/s/${s.key}/api/methods`, { cache: 'no-store' });
      if (res.ok) return res.json();
    } catch { /* sıradakini dene */ }
  }
  throw new Error('Hiçbir sunucu cevap vermedi');
}

async function init() {
  renderServers();
  renderTabs();
  bind();
  pingAll();
  try {
    state.methods = await loadMethods();
  } catch (e) {
    $('intro').textContent = `Yöntem listesi alınamadı: ${e.message}. Container'lar ayakta mı? (docker compose ps)`;
    return;
  }
  renderControls();
  renderMetrics();
  renderMatrix();
}

init();
