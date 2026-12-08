/* GSE Vault single-page app */
'use strict';

const BASE = document.body.dataset.base;
const SITE = document.body.dataset.site;
const CONTACT = document.body.dataset.contact;
const S = { me: null, csrf: '', limits: {}, base: '' };

// ------------------------------------------------------------ helpers
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const main = () => $('#main');

function fmtBytes(b) {
  b = +b || 0;
  if (b >= 1073741824) return (b / 1073741824).toFixed(b >= 10737418240 ? 0 : 1) + ' GB';
  if (b >= 1048576) return (b / 1048576).toFixed(b >= 104857600 ? 0 : 1) + ' MB';
  return Math.max(b ? 1 : 0, Math.ceil(b / 1024)) + ' KB';
}
const fmtDate = ts => new Date(ts * 1000).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
const fmtDay = ts => new Date(ts * 1000).toLocaleDateString([], { dateStyle: 'medium' });
function toLocalInput(ts) {
  const d = new Date(ts * 1000), p = n => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}
const fromLocalInput = v => v ? Math.floor(new Date(v).getTime() / 1000) : Math.floor(Date.now() / 1000);
function hoursLeft(ts) {
  const s = ts - Date.now() / 1000;
  if (s <= 0) return 'expiring';
  return s >= 3600 ? Math.floor(s / 3600) + ' h left' : Math.max(1, Math.floor(s / 60)) + ' min left';
}
function slugify(t) {
  let s = String(t).toLowerCase().trim().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss');
  s = s.normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 48).replace(/-+$/, '');
  return s || 'production';
}

async function api(path, { method = 'GET', body = null, query = null } = {}, retried = false) {
  let url = BASE + '/api/' + path;
  if (query) url += '?' + new URLSearchParams(Object.entries(query).filter(([, v]) => v !== null && v !== undefined && v !== ''));
  const opt = { method, headers: { 'X-CSRF-Token': S.csrf }, credentials: 'same-origin' };
  if (body !== null) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
  let r, data;
  try { r = await fetch(url, opt); data = await r.json(); }
  catch { throw Object.assign(new Error('Could not reach the server. Please try again.'), { data: {} }); }
  if (!data.ok) {
    if (data.code === 'csrf' && data.csrf && !retried) { S.csrf = data.csrf; return api(path, { method, body, query }, true); }
    if (r.status === 401 && path !== 'login' && S.me) { S.me = null; route(); }
    throw Object.assign(new Error(data.error || 'Something went wrong.'), { data, status: r.status });
  }
  return data;
}

function uploadFile(path, file, query, onProgress, retried = false) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', BASE + '/api/' + path + '?' + new URLSearchParams(Object.entries(query || {}).filter(([, v]) => v)));
    xhr.setRequestHeader('X-CSRF-Token', S.csrf);
    xhr.upload.onprogress = e => e.lengthComputable && onProgress && onProgress(e.loaded / e.total);
    xhr.onload = () => {
      let d; try { d = JSON.parse(xhr.responseText); } catch { d = { ok: false, error: xhr.status === 413 ? 'The file is too large.' : 'Server error (' + xhr.status + ')' }; }
      if (d.code === 'csrf' && d.csrf && !retried) { S.csrf = d.csrf; return resolve(uploadFile(path, file, query, onProgress, true)); }
      d.ok ? resolve(d) : reject(new Error(d.error || 'Upload failed'));
    };
    xhr.onerror = () => reject(new Error('Network error during upload.'));
    const fd = new FormData(); fd.append('file', file);
    xhr.send(fd);
  });
}

let toastTimer;
function toast(msg, bad = false) {
  let t = $('.toast');
  if (!t) { t = document.createElement('div'); t.className = 'toast'; t.setAttribute('role', 'status'); document.body.append(t); }
  t.textContent = msg; t.classList.toggle('bad', bad); t.hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => t.hidden = true, bad ? 6000 : 3000);
}

function dialog({ title, html = '', ok = 'OK', cancel = 'Cancel', danger = false, input = null }) {
  return new Promise(resolve => {
    const back = document.createElement('div');
    back.className = 'modal-back';
    back.innerHTML = `<div class="card modal" role="dialog" aria-modal="true"><h2>${esc(title)}</h2><div class="stack">${html}</div>
      ${input ? `<label class="field" style="margin-top:12px">${esc(input.label)}<input type="text" id="dlgInput" value="${esc(input.value || '')}"></label>` : ''}
      <div class="actions"><button class="btn ${danger ? 'danger' : ''}" data-ok>${esc(ok)}</button>${cancel ? `<button class="btn secondary" data-cancel>${esc(cancel)}</button>` : ''}</div></div>`;
    const close = v => { back.remove(); document.removeEventListener('keydown', onKey); resolve(v); };
    const onKey = e => { if (e.key === 'Escape') close(null); if (e.key === 'Enter' && input) close($('#dlgInput', back).value.trim()); };
    back.addEventListener('click', e => {
      if (e.target === back || e.target.closest('[data-cancel]')) close(input ? null : false);
      if (e.target.closest('[data-ok]')) close(input ? $('#dlgInput', back).value.trim() : true);
    });
    document.addEventListener('keydown', onKey);
    document.body.append(back);
    (input ? $('#dlgInput', back) : $('[data-ok]', back)).focus();
  });
}

async function copyText(text, btn) {
  try { await navigator.clipboard.writeText(text); }
  catch {
    const ta = document.createElement('textarea'); ta.value = text; document.body.append(ta); ta.select();
    try { document.execCommand('copy'); } catch {} ta.remove();
  }
  if (btn) { const o = btn.textContent; btn.textContent = 'Copied!'; setTimeout(() => btn.textContent = o, 1200); }
}

function formBusy(form, busy) { $$('button, input, select, textarea', form).forEach(el => el.disabled = busy); }

// ------------------------------------------------------------ pixel sprites
const SPRITES = {
  heart: { p: { r: '#ff5d73', d: '#c23a52', w: '#ffffff' }, a: ['.rr...rr.', 'rwrr.rrrr', 'rwrrrrrrr', 'rrrrrrrrr', '.rrrrrrd.', '..rrrrd..', '...rrd...', '....d....'] },
  star: { p: { y: '#ffc93c', o: '#e89a00' }, a: ['....y....', '....y....', '...yyy...', 'yyyyyyyyy', '.yyyyyyo.', '..yyyyo..', '..yy.yo..', '.yy...oo.', '.y.....o.'] },
  coin: { p: { y: '#ffc93c', o: '#e89a00', w: '#fff6d0' }, a: ['..yyyy..', '.yywyyy.', 'yywyyoyy', 'yywyyoyy', 'yywyyoyy', 'yyyyyoyy', '.yyyyoy.', '..yyyy..'] },
  floppy: { p: { k: '#2b2340', b: '#4f6bff', s: '#d9dee8', w: '#ffffff' }, a: ['kkkkkkkkk.', 'kbsssssbkk', 'kbsssskbbk', 'kbsssssbbk', 'kbbbbbbbbk', 'kbwwwwwwbk', 'kbwkkkkwbk', 'kbwwwwwwbk', 'kbwkkkkwbk', 'kkkkkkkkkk'] },
  rocket: { p: { k: '#2b2340', w: '#ffffff', r: '#ff5d73', b: '#6cc4ff', o: '#ff8a3d', y: '#ffc93c' }, a: ['....k....', '...kwk...', '..kwwwk..', '..kwwwk..', '.kwwbwwk.', '.kwbbbwk.', '.kwwbwwk.', '.kwwwwwk.', '.kwwwwwk.', 'kkrwwwrkk', 'krrwwwrrk', 'kr.kkk.rk', '...oyo...', '....o....'] },
  joystick: { p: { k: '#2b2340', r: '#ff5d73', w: '#ffd0d8', d: '#5b5470' }, a: ['...rr.....', '..rrrr....', '..rwrr....', '...rr.....', '....k.....', '....k.....', '....k.....', '..kkkkk.r.', '.kddddddk.', 'kddddddddk', 'kddddddddk', '.kkkkkkkk.'] },
  buddy: { p: { p: '#6c5ce7', l: '#a79cf7', w: '#ffffff', k: '#2b2340', c: '#ff9ab0' }, a: ['....pppp....', '..pppppppp..', '.pplppppppp.', '.plpppppppp.', 'ppwwppppwwpp', 'ppwkppppwkpp', 'pppppppppppp', 'ppcpkkkkpcpp', 'pppppkkppppp', 'pppppppppppp', 'pp.pp..pp.pp'] },
  vault: { p: { k: '#2b2340', o: '#ff8a3d', g: '#ffe0b8', y: '#ffc93c' }, a: ['kkkkkkkkkkkk', 'kooooooooook', 'kokkkkkkkkok', 'kokggggggkok', 'kokgkkkkgkok', 'kokgkyykgkok', 'kokgkyykgkok', 'kokgkkkkgkok', 'kokggggggkok', 'kokkkkkkkkok', 'kooooooooook', 'kkkkkkkkkkkk'] },
};
const spriteCache = {};
function sprite(name, scale = 1) {
  const key = name + scale;
  if (spriteCache[key]) return spriteCache[key];
  const s = SPRITES[name], w = s.a[0].length, hgt = s.a.length;
  const c = document.createElement('canvas'); c.width = w * scale; c.height = hgt * scale;
  const g = c.getContext('2d');
  s.a.forEach((row, y) => [...row].forEach((ch, x) => { if (s.p[ch]) { g.fillStyle = s.p[ch]; g.fillRect(x * scale, y * scale, scale, scale); } }));
  return spriteCache[key] = c.toDataURL();
}
function spawnSprites() {
  const box = $('#sprites');
  const names = ['heart', 'star', 'coin', 'floppy', 'rocket', 'joystick', 'buddy', 'star', 'heart', 'coin', 'rocket', 'floppy'];
  const n = innerWidth < 600 ? 7 : 12;
  for (let i = 0; i < n; i++) {
    const img = new Image(), name = names[i % names.length], s = SPRITES[name];
    const px = 3 + Math.floor(Math.random() * 3);
    img.src = sprite(name);
    img.width = s.a[0].length * px; img.height = s.a.length * px;
    img.style.left = (Math.random() * 94) + 'vw';
    img.style.top = (8 + Math.random() * 88) + 'vh';
    img.style.setProperty('--dur', (34 + Math.random() * 30) + 's');
    img.style.setProperty('--delay', (-Math.random() * 40) + 's');
    img.style.setProperty('--dx', (20 + Math.random() * 50) + 'px');
    box.append(img);
  }
  $('#brandIcon').src = sprite('vault', 3);
}

// ------------------------------------------------------------ charts
const SERIES = ['--s1', '--s2', '--s3', '--s4', '--s5', '--s6', '--s7', '--s8'];
let tipEl;
function showTip(e, html) {
  if (!tipEl) { tipEl = document.createElement('div'); tipEl.className = 'tip'; document.body.append(tipEl); }
  tipEl.innerHTML = html; tipEl.hidden = false;
  const x = Math.min(e.clientX + 14, innerWidth - tipEl.offsetWidth - 8), y = Math.min(e.clientY + 14, innerHeight - tipEl.offsetHeight - 8);
  tipEl.style.left = x + 'px'; tipEl.style.top = y + 'px';
}
const hideTip = () => tipEl && (tipEl.hidden = true);

/** SVG paths of a ring (viewBox 0 0 110 110). Items: {value, color (CSS var name), i (data-i)}; zero values are skipped. */
function ringPaths(items) {
  items = items.filter(it => it.value > 0);
  const total = items.reduce((a, i) => a + i.value, 0);
  const R = 50, r = 31, cx = 55, cy = 55;
  if (!total) return `<circle cx="${cx}" cy="${cy}" r="${(R + r) / 2}" fill="none" stroke="var(--line)" stroke-width="${R - r}"/>`;
  if (items.length === 1) {
    return `<path data-i="${items[0].i}" fill="var(${items[0].color})" fill-rule="evenodd" d="M${cx - R},${cy}a${R},${R} 0 1,0 ${2 * R},0a${R},${R} 0 1,0 ${-2 * R},0zM${cx - r},${cy}a${r},${r} 0 1,1 ${2 * r},0a${r},${r} 0 1,1 ${-2 * r},0z"/>`;
  }
  let a0 = -Math.PI / 2, paths = '';
  items.forEach(it => {
    const a1 = a0 + it.value / total * Math.PI * 2, large = a1 - a0 > Math.PI ? 1 : 0;
    const p = (rad, a) => `${(cx + rad * Math.cos(a)).toFixed(2)},${(cy + rad * Math.sin(a)).toFixed(2)}`;
    paths += `<path data-i="${it.i}" fill="var(${it.color})" stroke="var(--card)" stroke-width="1.5" stroke-linejoin="round"
      d="M${p(R, a0)}A${R},${R} 0 ${large},1 ${p(R, a1)}L${p(r, a1)}A${r},${r} 0 ${large},0 ${p(r, a0)}Z"/>`;
    a0 = a1;
  });
  return paths;
}

/** Admin: two rings (storage and production count) with one shared legend. Each user keeps one color in both rings. */
function userRings(el, users) {
  let items = users.filter(u => u.usage > 0 || u.prods > 0).sort((a, b) => b.usage - a.usage || b.prods - a.prods);
  if (items.length > 8) {
    const rest = items.slice(7);
    items = items.slice(0, 7).concat([{ label: `Other (${rest.length})`, usage: rest.reduce((a, u) => a + u.usage, 0), prods: rest.reduce((a, u) => a + u.prods, 0), other: true }]);
  }
  items = items.map((u, i) => ({ ...u, i, color: u.other ? '--s-other' : SERIES[i] }));
  const totUsage = items.reduce((a, u) => a + u.usage, 0), totProds = items.reduce((a, u) => a + u.prods, 0);
  const ring = (key, title, center, centerLabel) => `<figure class="ring"><figcaption>${title}</figcaption>
    <div class="donut" data-key="${key}" role="img" aria-label="${title}: ${esc(center)} ${centerLabel}">
      <svg viewBox="0 0 110 110">${ringPaths(items.map(u => ({ ...u, value: u[key] })))}</svg>
      <div class="center"><div><b class="${center.length > 4 ? 'long' : ''}">${esc(center)}</b><span>${centerLabel}</span></div></div></div></figure>`;
  const legend = items.length
    ? items.map(u => `<li data-i="${u.i}"><span class="sw" style="background:var(${u.color})"></span><span class="lname" title="${esc(u.label)}">${esc(u.label)}</span><span class="lval">${fmtBytes(u.usage)}</span><span class="lval lcount">${u.prods}</span></li>`).join('')
    : '<li class="muted">No uploads yet</li>';
  el.innerHTML = `<div class="rings">${ring('usage', 'Storage', fmtBytes(totUsage), 'used')}${ring('prods', 'Productions', String(totProds), 'prods')}
    <ul class="legend">${items.length ? '<li class="lhead"><span class="sw"></span><span class="lname">User</span><span class="lval">Size</span><span class="lval lcount">Prods</span></li>' : ''}${legend}</ul></div>`;
  const hot = (i, e, key) => {
    $$('.donut', el).forEach(dn => {
      dn.classList.toggle('hovering', i !== null);
      $$('path', dn).forEach(p => p.classList.toggle('hot', p.dataset.i === String(i)));
    });
    $$('.legend li', el).forEach(li => li.classList.toggle('hot', li.dataset.i === String(i)));
    const u = items[i];
    if (u && e) {
      const pct = (v, t) => t ? Math.round(v / t * 100) + '%' : '–';
      showTip(e, `<b>${esc(u.label)}</b><br>${key === 'prods' ? `${u.prods} production${u.prods === 1 ? '' : 's'} · ${pct(u.prods, totProds)}` : `${fmtBytes(u.usage)} · ${pct(u.usage, totUsage)}`}`);
    } else hideTip();
  };
  $$('.donut path', el).forEach(p => {
    const key = p.closest('.donut').dataset.key;
    p.addEventListener('mousemove', e => hot(p.dataset.i, e, key)); p.addEventListener('mouseleave', () => hot(null));
  });
  $$('.legend li[data-i]', el).forEach(li => { li.addEventListener('mouseenter', () => hot(li.dataset.i)); li.addEventListener('mouseleave', () => hot(null)); });
}

/** Donut: one slice per item (sized by value), center shows a count. More than 7 items fold into "Other". */
function donut(el, items, center, centerLabel, emptyText) {
  items = items.filter(i => i.value > 0).sort((a, b) => b.value - a.value);
  if (items.length > 8) {
    const rest = items.slice(7);
    items = items.slice(0, 7).concat([{ label: `Other (${rest.length})`, value: rest.reduce((a, i) => a + i.value, 0), other: true }]);
  }
  const total = items.reduce((a, i) => a + i.value, 0);
  const paths = ringPaths(items.map((it, i) => ({ ...it, i, color: it.other ? '--s-other' : SERIES[i] })));
  const legend = items.length
    ? items.map((it, i) => `<li data-i="${i}"><span class="sw" style="background:var(${it.other ? '--s-other' : SERIES[i]})"></span><span class="lname" title="${esc(it.label)}">${esc(it.label)}</span><span class="lval">${fmtBytes(it.value)}</span></li>`).join('')
    : `<li class="muted">${esc(emptyText)}</li>`;
  el.innerHTML = `<div class="donut-wrap"><div class="donut" role="img" aria-label="${esc(centerLabel)}: ${center}; total ${fmtBytes(total)}">
      <svg viewBox="0 0 110 110">${paths}</svg><div class="center"><div><b>${center}</b><span>${esc(centerLabel)}</span></div></div></div>
      <ul class="legend">${legend}</ul></div>`;
  const dn = $('.donut', el);
  const hot = (i, e) => {
    dn.classList.toggle('hovering', i !== null);
    $$('path', dn).forEach(p => p.classList.toggle('hot', p.dataset.i === String(i)));
    $$('.legend li', el).forEach(li => li.classList.toggle('hot', li.dataset.i === String(i)));
    if (i !== null && e && items[i]) showTip(e, `<b>${esc(items[i].label)}</b><br>${fmtBytes(items[i].value)} · ${Math.round(items[i].value / total * 100)}%`);
    else hideTip();
  };
  $$('path', dn).forEach(p => { p.addEventListener('mousemove', e => hot(p.dataset.i, e)); p.addEventListener('mouseleave', () => hot(null)); });
  $$('.legend li[data-i]', el).forEach(li => { li.addEventListener('mouseenter', () => hot(li.dataset.i)); li.addEventListener('mouseleave', () => hot(null)); });
}

function meter(used, cap, otherUsed = 0, labels = {}) {
  const pct = cap > 0 ? Math.min(100, used / cap * 100) : 0;
  const opct = cap > 0 ? Math.min(100 - pct, otherUsed / cap * 100) : 0;
  const cls = pct >= 95 ? 'full' : pct >= 80 ? 'warn' : '';
  return `<div class="meter ${cls}" role="meter" aria-valuemin="0" aria-valuemax="${cap}" aria-valuenow="${used}" aria-label="${esc(labels.aria || 'Usage')}">
      <div class="m-used" style="width:${pct}%"></div>${otherUsed ? `<div class="m-other" style="width:${opct}%"></div>` : ''}</div>
    <div class="meter-label"><span><b>${fmtBytes(used)}</b> ${esc(labels.used || 'used')}${labels.extra || ''}</span><span>${esc(labels.of || 'of')} <b>${fmtBytes(cap)}</b> · ${pct < 1 && used > 0 ? '<1' : Math.round(pct)}%</span></div>`;
}

// ------------------------------------------------------------ routing
function parseHash() {
  const parts = location.hash.replace(/^#\/?/, '').split('/').filter(Boolean);
  return { name: parts[0] || '', arg: parts[1] || '' };
}

function setTerritory(user) {
  const bar = $('#territory');
  document.body.classList.toggle('territory', !!user);
  bar.hidden = !user;
  if (user) bar.innerHTML = `<span>⚠ You are managing <u>${esc(user.name || user.username)}</u>'s productions</span><a href="#/admin">← Back to the admin panel</a>`;
}

function renderNav() {
  const r = parseHash().name;
  const nav = $('#nav');
  if (!S.me) { nav.innerHTML = ''; return; }
  nav.innerHTML = `<a href="#/" class="${r === '' ? 'on' : ''}">My productions</a>
    ${S.me.role === 'admin' ? `<a href="#/admin" class="${r === 'admin' || r === 'u' ? 'on' : ''}">Admin</a>` : ''}
    <a href="#/account" class="${r === 'account' ? 'on' : ''}">Account</a>
    <button type="button" id="logoutBtn">Log out</button>`;
  $('#logoutBtn').onclick = async () => { await api('logout', { method: 'POST', body: {} }).catch(() => {}); S.me = null; location.hash = '#/'; route(); };
}

async function route() {
  const { name, arg } = parseHash();
  setTerritory(null);
  hideTip();
  // public routes (links from emails)
  if (name === 'welcome') return renderSetPassword('invite', arg);
  if (name === 'reset') return renderSetPassword('reset', arg);
  if (name === 'confirm-email') return renderConfirmEmail(arg);
  if (!S.me) { renderNav(); return renderLogin(); }
  renderNav();
  if (name === 'admin' && S.me.role === 'admin') return renderAdmin();
  if (name === 'u' && arg && S.me.role === 'admin' && arg !== S.me.username) return renderUserPage(arg);
  if (name === 'account') return renderAccount();
  return renderUserPage(null);
}
addEventListener('hashchange', route);

// ------------------------------------------------------------ auth views
/** After the API accepted the password, submit the form for real (the server just redirects back).
 *  Browser password managers only reliably offer to save on a genuine form submission. */
function handOff(form, msg) {
  try { if (msg) sessionStorage.setItem('gsev_toast', msg); } catch {}
  formBusy(form, false);
  form.method = 'post'; form.action = BASE + '/';
  form.submit();
}

function renderLogin() {
  main().innerHTML = `<div class="auth"><div class="card">
    <div class="hello"><img src="${sprite('buddy', 4)}" alt=""><div><div class="eyebrow">Welcome back</div><h1 style="margin:4px 0 0">Log in</h1></div></div>
    <form id="loginForm" class="stack">
      <label class="field">Username or email<input type="text" name="login" autocomplete="username" required autofocus></label>
      <label class="field">Password<input type="password" name="password" autocomplete="current-password" required></label>
      <label class="check"><input type="checkbox" name="remember" checked> Stay logged in on this device</label>
      <div class="actions" style="margin-top:6px"><button class="btn">Log in</button><button type="button" class="linklike" id="forgotLink">Forgot your password?</button></div>
      <div class="status-line bad" id="loginMsg"></div>
    </form>
    <form id="forgotForm" class="stack" hidden>
      <p class="muted" style="margin:0">Enter your username or email. If an account exists, you'll get an email with a link to choose a new password.</p>
      <label class="field">Username or email<input type="text" name="login" required></label>
      <div class="actions" style="margin-top:6px"><button class="btn">Send reset link</button><button type="button" class="linklike" id="backLogin">Back to login</button></div>
      <div class="status-line" id="forgotMsg"></div>
    </form></div>
    <p class="muted small" style="text-align:center">${esc(SITE)} hosts games and other web productions. Accounts are created by invitation.<br>We only store what you upload and what you need to log in.</p></div>`;
  const lf = $('#loginForm'), ff = $('#forgotForm');
  pwEyes(lf);
  $('#forgotLink').onclick = () => { lf.hidden = true; ff.hidden = false; ff.login.value = lf.login.value; ff.login.focus(); };
  $('#backLogin').onclick = () => { ff.hidden = true; lf.hidden = false; };
  lf.onsubmit = async e => {
    e.preventDefault(); formBusy(lf, true); $('#loginMsg').textContent = '';
    try {
      const d = await api('login', { method: 'POST', body: { login: lf.login.value, password: lf.password.value, remember: lf.remember.checked } });
      handOff(lf);
    } catch (err) { $('#loginMsg').textContent = err.message; formBusy(lf, false); lf.password.select(); }
  };
  ff.onsubmit = async e => {
    e.preventDefault(); formBusy(ff, true);
    try { await api('forgot', { method: 'POST', body: { login: ff.login.value } }); $('#forgotMsg').className = 'status-line ok'; $('#forgotMsg').textContent = 'If that account exists, an email is on its way. Check your inbox.'; }
    catch (err) { $('#forgotMsg').className = 'status-line bad'; $('#forgotMsg').textContent = err.message; formBusy(ff, false); }
  };
}

async function renderSetPassword(type, token) {
  renderNav();
  main().innerHTML = '<p class="muted">Checking your link…</p>';
  let info;
  try { info = await api('token', { query: { type, t: token } }); }
  catch (err) {
    main().innerHTML = `<div class="auth"><div class="card"><h1>Oops</h1><p>${esc(err.message)}</p><p>${type === 'reset' ? 'You can request a new link on the login page.' : `Please ask ${esc(CONTACT)} for a new invitation.`}</p><a class="btn" href="#/">Go to login</a></div></div>`;
    return;
  }
  const TERMS = 'I promise to play fair: I respect copyright, the law and other people. No stolen content, no hate or harassment, no malware, nothing illegal.';
  main().innerHTML = `<div class="auth"><div class="card">
    <div class="hello"><img src="${sprite(type === 'invite' ? 'rocket' : 'floppy', 4)}" alt=""><div><div class="eyebrow">${type === 'invite' ? 'Welcome aboard' : 'New password'}</div>
    <h1 style="margin:4px 0 0">Hi ${esc(info.name)}!</h1></div></div>
    <p>${type === 'invite' ? 'Choose a password to get started.' : 'Choose a new password for your account.'}</p>
    <form id="pwForm" class="stack">
      <label class="field">Username<input type="text" name="username" autocomplete="username" value="${esc(info.username)}" readonly></label>
      <label class="field">Password<input type="password" name="pw" autocomplete="new-password" required autofocus></label>
      <label class="field">Repeat password<input type="password" name="pw2" autocomplete="new-password" required></label>
      ${info.needs_terms ? `<label class="check terms"><input type="checkbox" name="terms"><span>${TERMS}</span></label>` : ''}
      <div class="actions"><button class="btn">${type === 'invite' ? 'Let\'s go!' : 'Save password'}</button></div>
      <div class="status-line bad" id="pwMsg"></div>
    </form></div></div>`;
  const f = $('#pwForm');
  pwChecklist(f.pw);
  pwEyes(f);
  goWhenValid($('button.btn', f), f.pw, f.pw2, f.terms);
  f.onsubmit = async e => {
    e.preventDefault();
    if (!pwOk(f.pw.value)) { $('#pwMsg').textContent = 'Your password does not meet all the rules yet.'; return; }
    if (f.pw.value !== f.pw2.value) { $('#pwMsg').textContent = 'The two passwords are not the same.'; return; }
    if (f.terms && !f.terms.checked) { $('#pwMsg').textContent = 'Please tick the box to promise to play fair.'; return; }
    formBusy(f, true);
    try {
      const d = await api('set-password', { method: 'POST', body: { type, token, password: f.pw.value, terms: !!f.terms?.checked } });
      handOff(f, 'Password saved. Welcome!');
    } catch (err) { $('#pwMsg').textContent = err.message; formBusy(f, false); }
  };
}

async function renderConfirmEmail(token) {
  renderNav();
  main().innerHTML = '<p class="muted">Confirming…</p>';
  try {
    const d = await api('confirm-email', { method: 'POST', body: { token } });
    if (S.me) S.me.email = d.email;
    main().innerHTML = `<div class="auth"><div class="card"><div class="hello"><img src="${sprite('heart', 5)}" alt=""><h1>Confirmed!</h1></div>
      <p>Your email address is now <b>${esc(d.email)}</b>.</p><a class="btn" href="#/">Continue</a></div></div>`;
  } catch (err) {
    main().innerHTML = `<div class="auth"><div class="card"><h1>Oops</h1><p>${esc(err.message)}</p><a class="btn" href="#/">Continue</a></div></div>`;
  }
}

// ------------------------------------------------------------ user page
async function renderUserPage(username) {
  main().innerHTML = '<p class="muted">Loading…</p>';
  let d;
  try { d = await api('dashboard', { query: { user: username } }); }
  catch (err) { main().innerHTML = `<div class="card"><p>${esc(err.message)}</p><a href="#/">Back</a></div>`; return; }
  const owner = d.user, isOther = owner.username !== S.me.username;
  if (isOther) setTerritory(owner);
  const ctx = { owner, isOther, data: d, reload: () => renderUserPage(username) };

  main().innerHTML = `
    <div class="eyebrow">${isOther ? 'User territory' : 'Your vault'}</div>
    <h1>${isOther ? esc(owner.name || owner.username) + '\'s productions' : 'Hello, ' + esc(S.me.name || S.me.username) + '!'}</h1>
    <p class="muted" style="margin-top:0">${isOther ? `Username <b>${esc(owner.username)}</b> · ${esc(owner.email)}` : 'Drop a game or any other HTML production below to put it online.'}</p>
    <section class="stats">
      <div class="card"><h2>Productions by size</h2><div id="chart"></div></div>
      <div class="card"><h2>Storage</h2>
        <div class="bignums"><div class="bignum"><b>${d.prods.length}</b><span>production${d.prods.length === 1 ? '' : 's'} online</span></div>
        <div class="bignum"><b>${fmtBytes(d.usage)}</b><span>total size</span></div></div>
        ${meter(d.usage, owner.quota, 0, { aria: 'Storage used vs quota', of: 'quota' })}
        ${d.trash.length ? `<p class="muted small" style="margin-bottom:0">Deleted productions waiting for removal don't count toward the quota.</p>` : ''}
      </div>
    </section>
    <section class="card" id="uploadCard"></section>
    <section class="card"><div class="card-head"><h2>${isOther ? 'Productions' : 'Your productions'}</h2></div><div id="prodList"></div></section>`;

  donut($('#chart'), d.prods.map(p => ({ label: p.title, value: p.bytes })), d.prods.length, d.prods.length === 1 ? 'prod' : 'prods', 'Nothing uploaded yet');
  renderUploadZone(ctx);
  renderProdList(ctx);
}

function renderUploadZone(ctx) {
  const card = $('#uploadCard');
  card.innerHTML = `<h2>New production</h2>
    <div class="dropzone" id="dz" tabindex="0" role="button" aria-label="Upload a ZIP or HTML file">
      <img class="dz-icon" src="${sprite('floppy', 5)}" alt="">
      <strong>Drop your .zip or .html here</strong>
      <span class="muted small">or click to choose a file · ZIP up to ${fmtBytes(S.limits.zip)}, HTML up to ${fmtBytes(S.limits.html)}</span>
    </div>
    <input type="file" id="dzFile" accept=".zip,.html,.htm" hidden>
    <div id="dzProgress" hidden style="margin-top:14px"><div class="progress"><div></div></div><div class="muted small" style="margin-top:4px">Uploading & checking…</div></div>`;
  wireDropzone($('#dz'), $('#dzFile'), async file => {
    const st = await stageFile(ctx, file, null);
    if (st) openProdForm(ctx, null, st);
  });
}

function wireDropzone(dz, input, onFile) {
  dz.onclick = () => input.click();
  dz.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } };
  ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, e => { e.preventDefault(); dz.classList.add('over'); }));
  ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, e => { e.preventDefault(); dz.classList.remove('over'); }));
  dz.addEventListener('drop', e => {
    const f = e.dataTransfer.files[0];
    if (!f) return;
    if (e.dataTransfer.items && e.dataTransfer.items[0]?.webkitGetAsEntry?.()?.isDirectory) return toast('Please zip the folder first, then drop the .zip file.', true);
    onFile(f);
  });
  input.onchange = () => { if (input.files[0]) onFile(input.files[0]); input.value = ''; };
}

async function stageFile(ctx, file, replacingProd) {
  if (!/\.(zip|html?)$/i.test(file.name)) return toast('Please choose a .zip or an .html file.', true);
  const prog = replacingProd ? $('#rpProgress') : $('#dzProgress');
  prog.hidden = false; $('.progress > div', prog).style.width = '0';
  try {
    const d = await uploadFile('stage', file, { user: ctx.isOther ? ctx.owner.username : '', replacing: replacingProd ? replacingProd.slug : '' },
      p => $('.progress > div', prog).style.width = (p * 100) + '%');
    prog.hidden = true;
    return d.stage;
  } catch (err) {
    prog.hidden = true;
    toast(err.message, true);
    return null;
  }
}

const CREDIT_TYPES = ['Code', 'Graphics', 'Music', 'Text', 'Testing', 'Idea', 'Help'];

function creditRow(type = 'Code', names = '') {
  const custom = type !== '' && !CREDIT_TYPES.includes(type);
  return `<div class="credit-row">
    <select class="c-sel" aria-label="Credit type" ${custom ? 'hidden' : ''}>${CREDIT_TYPES.map(t => `<option ${t === type ? 'selected' : ''}>${esc(t)}</option>`).join('')}
      <option value="__other" ${custom ? 'selected' : ''}>Other (type your own)…</option></select>
    <input type="text" class="c-custom" maxlength="40" placeholder="Your credit type" value="${custom ? esc(type) : ''}" aria-label="Custom credit type" ${custom ? '' : 'hidden'}>
    <input type="text" class="c-names" maxlength="120" placeholder="Names, pets, AI, whatever…" value="${esc(names)}" aria-label="Names">
    <button type="button" class="btn go sm c-save" hidden>Save</button>
    <button type="button" class="btn ghost sm c-del" aria-label="Remove credit">✕</button></div>`;
}

const creditType = r => $('.c-sel', r).value === '__other' ? $('.c-custom', r).value.trim() : $('.c-sel', r).value;
const readCredits = () => $$('#credits .credit-row').map(r => ({ type: creditType(r), names: $('.c-names', r).value.trim() })).filter(c => c.names);

/** Password rules, mirrored on the server. */
const PW_RULES = [
  [p => p.length >= 12, 'at least 12 characters'],
  [p => /[a-z]/.test(p), 'a lower-case letter'],
  [p => /[A-Z]/.test(p), 'an upper-case letter'],
  [p => /[0-9]/.test(p), 'a digit'],
  [p => /[^A-Za-z0-9]/.test(p), 'a symbol like ! ? # or space'],
];
const pwOk = p => PW_RULES.every(([t]) => t(p));
function pwChecklist(input) {
  const box = document.createElement('ul');
  box.className = 'pw-rules';
  const draw = () => box.innerHTML = PW_RULES.map(([t, l]) => `<li class="${t(input.value) ? 'ok' : ''}">${t(input.value) ? '✓' : '○'} ${l}</li>`).join('');
  input.addEventListener('input', draw);
  draw();
  input.closest('label').after(box);
}

/** Turns the submit button green once the password meets the rules, both entries match and the optional checkbox is ticked. */
function goWhenValid(btn, pw, pw2, box) {
  const upd = () => btn.classList.toggle('go', pwOk(pw.value) && pw.value === pw2.value && (!box || box.checked));
  pw.addEventListener('input', upd); pw2.addEventListener('input', upd); box?.addEventListener('change', upd);
}

const EYE = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="3" fill="currentColor"/></svg>';
const EYE_OFF = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="3" fill="currentColor"/><path d="M3 3l18 18" stroke="currentColor" stroke-width="2.4"/></svg>';
/** Adds a show/hide eye to every password field of a form. Fields flip back to hidden on submit so the browser still sees a password field. */
function pwEyes(form) {
  const inputs = $$('input[type=password]', form);
  inputs.forEach(input => {
    const wrap = document.createElement('span');
    wrap.className = 'pw-wrap';
    input.before(wrap);
    const btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'pw-eye'; btn.innerHTML = EYE;
    btn.setAttribute('aria-label', 'Show password'); btn.setAttribute('aria-pressed', 'false');
    btn.onclick = e => {
      e.preventDefault();
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? EYE_OFF : EYE;
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.setAttribute('aria-pressed', String(show));
    };
    wrap.append(input, btn);
  });
  form.addEventListener('submit', () => inputs.forEach(i => {
    i.type = 'password';
    const b = i.nextElementSibling; b.innerHTML = EYE; b.setAttribute('aria-label', 'Show password'); b.setAttribute('aria-pressed', 'false');
  }));
}

function stageSummary(st) {
  return `<div class="file-summary"><img src="${sprite(st.kind === 'zip' ? 'floppy' : 'star', 3)}" alt="" width="30" height="30">
    <div style="flex:1;min-width:0"><div class="fname">${esc(st.source_name)}</div>
    <div class="muted small">${st.files} file${st.files === 1 ? '' : 's'} · ${fmtBytes(st.bytes)} · ${st.entry ? 'starts with <code>' + esc(st.entry) + '</code>' : 'no HTML page inside – a page listing your files will be generated'}</div></div></div>`;
}

/** The production form: for a new upload (stage) or for editing an existing production (prod). */
function openProdForm(ctx, prod, stage) {
  const card = $('#uploadCard');
  const editing = !!prod;
  let currentStage = stage;
  let slugTouched = editing;
  const user = ctx.owner.username;
  const credits = editing && prod.credits.length ? prod.credits : [{ type: 'Code', names: '' }];
  // publication: new → "now"; live → keep its date; scheduled → its date
  const pubMode = !editing ? 'now' : (prod.scheduled ? 'date' : 'keep');

  card.innerHTML = `<div class="card-head"><h2>${editing ? 'Edit production' : 'New production'}</h2></div>
    <form id="prodForm" class="stack" novalidate>
      <div id="fileBox">${currentStage ? stageSummary(currentStage) : ''}</div>
      ${editing ? `<div><div class="muted small" id="curFile">Current files: <b>${esc(prod.source_name || '–')}</b> · ${prod.files} files · ${fmtBytes(prod.bytes)}</div>
        <div class="dropzone compact" id="rpDz" tabindex="0" role="button" style="margin-top:8px"><strong>Replace the files</strong><span class="muted small">Drop a new .zip or .html here (optional). The URL stays the same.</span></div>
        <input type="file" id="rpFile" accept=".zip,.html,.htm" hidden>
        <div id="rpProgress" hidden style="margin-top:8px"><div class="progress"><div></div></div></div></div>` : ''}
      <label class="field">Title<input type="text" name="title" maxlength="100" required value="${esc(editing ? prod.title : stage.title_guess)}"></label>
      <div>
        <label class="field">Handle <span class="hint">(the folder name in the URL)</span><input type="text" name="slug" maxlength="63" required autocapitalize="off" spellcheck="false"
          value="${esc(editing ? prod.slug : stage.suggested_slug)}"></label>
        <div class="status-line" id="slugMsg"></div>
        ${editing ? `<div class="warning-box" id="slugWarn" hidden>⚠ Changing the handle changes the URL. Existing links to this production will stop working. We recommend keeping <b>${esc(prod.slug)}</b>.</div>` : ''}
      </div>
      <div><div class="field" style="font-weight:600;font-size:14px;color:var(--ink-2)">Credits <span class="muted" style="font-weight:400">(optional)</span></div>
        <div id="credits">${credits.map(c => creditRow(c.type, c.names)).join('')}</div>
        <button type="button" class="btn secondary sm" id="addCredit">+ Add credit</button></div>
      <div><div class="field" style="font-weight:600;font-size:14px;color:var(--ink-2)">Publication date</div>
        <div class="seg" role="radiogroup" aria-label="Publication date">
          ${editing && !prod.scheduled
            ? `<label><input type="radio" name="pubmode" value="keep" ${pubMode === 'keep' ? 'checked' : ''}><span>Online since ${esc(fmtDay(prod.publish_at))}</span></label>`
            : `<label><input type="radio" name="pubmode" value="now" ${pubMode === 'now' ? 'checked' : ''}><span>Now</span></label>`}
          <label><input type="radio" name="pubmode" value="date" ${pubMode === 'date' ? 'checked' : ''}><span>Pick a date</span></label>
        </div>
        <div id="pubDate" ${pubMode === 'date' ? '' : 'hidden'}>
          <input type="datetime-local" name="publish" value="${toLocalInput(editing ? prod.publish_at : Math.floor(Date.now() / 1000) + 86400)}" aria-label="Publication date and time">
          <div class="muted small" style="margin-top:4px">A date in the future means a timed release: until then, visitors see a "coming soon" page.</div>
        </div></div>
      <label class="field">Notes <span class="hint">(internal, only you${ctx.isOther || S.me.role !== 'admin' ? ' and the admin' : ''} can see them)</span>
        <textarea name="notes" maxlength="2000" placeholder="Anything you want to remember about this production">${esc(editing ? prod.notes : '')}</textarea></label>
      <div><div class="field" style="font-weight:600;font-size:14px;color:var(--ink-2)">Production URL</div>
        <div class="url-line"><code id="urlField"></code><button type="button" class="btn secondary sm" id="copyUrl">Copy</button></div>
        ${editing && prod.scheduled ? `<div class="muted small" style="margin-top:6px">Preview before release: <a href="${esc(prod.preview_url)}" target="_blank" rel="noopener">secret preview link</a></div>` : ''}
      </div>
      <div class="actions"><button class="btn go" type="submit" id="saveBtn">Save</button><button class="btn secondary" type="button" id="cancelBtn">Cancel</button></div>
      <div class="status-line bad" id="formMsg"></div>
    </form>`;
  card.scrollIntoView({ behavior: 'smooth', block: 'start' });

  const f = $('#prodForm');
  const urlFor = s => `${S.base}/${user}/${s}/`;
  let slugOk = true, checkTimer = null, checkSeq = 0;

  async function checkSlug() {
    const s = f.slug.value.trim().toLowerCase();
    $('#urlField').textContent = urlFor(s || '…');
    if (editing) $('#slugWarn').hidden = s === prod.slug;
    const msg = $('#slugMsg');
    if (!/^[a-z0-9][a-z0-9-]{0,62}$/.test(s)) { slugOk = false; msg.className = 'status-line bad'; msg.textContent = 'Use a–z, 0–9 and "-" only.'; return; }
    const seq = ++checkSeq;
    try {
      const d = await api('slug', { query: { user, slug: s, except: editing ? prod.slug : '' } });
      if (seq !== checkSeq) return;
      if (d.available) { slugOk = true; msg.className = 'status-line ok'; msg.textContent = editing && s === prod.slug ? '' : '✓ available'; }
      else if (!slugTouched) { f.slug.value = d.suggestion; checkSlug(); }
      else { slugOk = false; msg.className = 'status-line bad'; msg.innerHTML = `You already use this handle. <button type="button" class="linklike" id="useSug">Use “${esc(d.suggestion)}”</button>`; $('#useSug').onclick = () => { f.slug.value = d.suggestion; checkSlug(); }; }
    } catch {}
  }
  const queueCheck = () => { clearTimeout(checkTimer); checkTimer = setTimeout(checkSlug, 250); $('#urlField').textContent = urlFor(f.slug.value.trim().toLowerCase() || '…'); };
  f.title.addEventListener('input', () => { if (!slugTouched) { f.slug.value = slugify(f.title.value); queueCheck(); } });
  f.slug.addEventListener('input', () => { slugTouched = true; f.slug.value = f.slug.value.toLowerCase().replace(/[^a-z0-9-]/g, '-'); queueCheck(); });
  checkSlug();

  $('#copyUrl').onclick = e => copyText($('#urlField').textContent, e.target);
  // ---- credits: the "+ Add credit" button always sits at the end of the last row
  const creditsBox = $('#credits'), addBtn = $('#addCredit');
  const placeAddBtn = () => { const last = $('.credit-row:last-child', creditsBox); last ? last.append(addBtn) : creditsBox.after(addBtn); };
  placeAddBtn();
  const markDirty = row => { if (editing) $('.c-save', row).hidden = false; };
  addBtn.onclick = () => {
    creditsBox.insertAdjacentHTML('beforeend', creditRow());
    placeAddBtn();
    $('.credit-row:last-child .c-sel', creditsBox).focus();
  };
  creditsBox.addEventListener('change', e => {
    const row = e.target.closest('.credit-row');
    if (e.target.matches('.c-sel') && e.target.value === '__other') {
      e.target.hidden = true;
      $('.c-custom', row).hidden = false;
      $('.c-custom', row).focus();
    }
    markDirty(row);
  });
  creditsBox.addEventListener('input', e => markDirty(e.target.closest('.credit-row')));
  creditsBox.addEventListener('focusout', e => {
    // an emptied custom type falls back to the drop-down
    if (e.target.matches('.c-custom') && !e.target.value.trim()) {
      const row = e.target.closest('.credit-row'), sel = $('.c-sel', row);
      e.target.hidden = true; sel.hidden = false; sel.value = CREDIT_TYPES[0];
    }
  });
  creditsBox.addEventListener('click', async e => {
    const row = e.target.closest('.credit-row');
    if (e.target.closest('.c-del')) {
      // removing a filled credit of an existing production is saved right away
      const wasSaved = editing && $('.c-names', row).value.trim() !== '';
      row.remove();
      if (!$('.credit-row', creditsBox)) creditsBox.insertAdjacentHTML('beforeend', creditRow());
      placeAddBtn();
      if (wasSaved) saveCredits(null);
    }
    if (e.target.closest('.c-save')) saveCredits(e.target.closest('.c-save'));
  });
  async function saveCredits(btn) {
    if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
    try {
      const d = await api('prods/credits', { method: 'POST', body: { user, slug: prod.slug, credits: readCredits() } });
      prod.credits = d.credits;
      $$('.c-save', creditsBox).forEach(b => { b.hidden = true; b.disabled = false; b.textContent = 'Save'; });
      toast('Credits saved.');
    } catch (err) {
      toast(err.message, true);
      if (btn) { btn.disabled = false; btn.textContent = 'Save'; }
    }
  }

  // ---- publication date
  $$('[name=pubmode]', f).forEach(r => r.addEventListener('change', () => { $('#pubDate').hidden = f.pubmode.value !== 'date'; }));

  if (editing) {
    wireDropzone($('#rpDz'), $('#rpFile'), async file => {
      const st = await stageFile(ctx, file, prod);
      if (!st) return;
      if (currentStage) api('stage/discard', { method: 'POST', body: { stage: currentStage.id, user } }).catch(() => {});
      currentStage = st;
      $('#fileBox').innerHTML = stageSummary(st) + '<div class="muted small" style="margin-top:4px">These files replace the current ones when you save.</div>';
    });
  }

  $('#cancelBtn').onclick = () => {
    if (currentStage) api('stage/discard', { method: 'POST', body: { stage: currentStage.id, user } }).catch(() => {});
    renderUploadZone(ctx);
  };

  f.onsubmit = async e => {
    e.preventDefault();
    const msg = $('#formMsg'); msg.textContent = '';
    const title = f.title.value.trim(), slug = f.slug.value.trim().toLowerCase();
    if (!title) { msg.textContent = 'Please give your production a title.'; f.title.focus(); return; }
    if (!slugOk) { msg.textContent = 'Please choose a valid, unused handle.'; f.slug.focus(); return; }
    if (editing && slug !== prod.slug) {
      const go = await dialog({ title: 'Change the URL?', danger: true, ok: 'Yes, change it',
        html: `<p>The production will move to<br><code>${esc(urlFor(slug))}</code></p><p><b>Existing links to <code>${esc(urlFor(prod.slug))}</code> will stop working.</b></p>` });
      if (!go) return;
    }
    const body = {
      user, title, slug, stage: currentStage ? currentStage.id : '', original_slug: editing ? prod.slug : '',
      credits: readCredits(),
      publish_at: f.pubmode.value === 'now' ? 'now' : f.pubmode.value === 'keep' ? prod.publish_at : fromLocalInput(f.publish.value),
      notes: f.notes.value,
    };
    if (f.pubmode.value === 'date' && !f.publish.value) { msg.textContent = 'Please pick a publication date.'; f.publish.focus(); return; }
    formBusy(f, true);
    try {
      const d = await api('prods/save', { method: 'POST', body });
      toast(editing ? 'Saved!' : (d.prod.scheduled ? 'Saved! It goes online on ' + fmtDate(d.prod.publish_at) + '.' : 'Your production is live! 🎉'));
      ctx.reload();
    } catch (err) {
      formBusy(f, false);
      msg.textContent = err.message;
      if (err.data?.suggestion) { f.slug.value = err.data.suggestion; checkSlug(); }
    }
  };
}

function renderProdList(ctx) {
  const { prods, trash } = ctx.data;
  const el = $('#prodList');
  if (!prods.length && !trash.length) {
    el.innerHTML = `<div class="empty"><img src="${sprite('buddy', 5)}" alt="">Nothing here yet. Your first production is just one drop away!</div>`;
    return;
  }
  const live = prods.map(p => `<div class="prod" data-slug="${esc(p.slug)}">
      <div><div class="ptitle">${esc(p.title)}</div>
        <a class="purl" href="${esc(p.scheduled ? p.preview_url : p.url)}" target="_blank" rel="noopener">${esc(p.url)}</a>
        <div class="pmeta">${p.scheduled ? `<span class="badge scheduled">Scheduled</span><span>online ${fmtDate(p.publish_at)}</span>` : `<span class="badge live">Live</span><span>since ${fmtDay(p.publish_at)}</span>`}
          <span>${fmtBytes(p.bytes)}</span><span>${p.files} file${p.files === 1 ? '' : 's'}</span>${p.notes ? `<span title="${esc(p.notes)}">📝 note</span>` : ''}</div></div>
      <div class="pbtns"><button class="btn secondary sm" data-act="copy">Copy link</button><button class="btn secondary sm" data-act="edit">Edit</button><button class="btn secondary sm" data-act="delete">Delete</button></div></div>`).join('');
  const dead = trash.map(p => `<div class="prod deleted" data-trash="${esc(p.trash_id)}">
      <div><div class="ptitle">${esc(p.title)}</div><span class="purl">${esc(p.url)}</span>
        <div class="pmeta"><span class="badge deleted">Deleted</span><span>removed for good in ${hoursLeft(p.expires_at)}</span></div></div>
      <div class="pbtns"><button class="btn sm" data-act="undo">Undo delete</button></div></div>`).join('');
  el.innerHTML = live + dead;

  el.onclick = async e => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    const row = b.closest('.prod');
    const user = ctx.owner.username;
    if (b.dataset.act === 'copy') return copyText(prods.find(p => p.slug === row.dataset.slug).url, b);
    if (b.dataset.act === 'edit') return openProdForm(ctx, prods.find(p => p.slug === row.dataset.slug), null);
    if (b.dataset.act === 'delete') {
      const p = prods.find(x => x.slug === row.dataset.slug);
      const ok = await dialog({ title: `Delete “${p.title}”?`, danger: true, ok: 'Delete',
        html: `<p><b>Existing links to this production stop working right away.</b></p><p class="muted">You can undo this for 24 hours. After that, it's gone for good.</p>` });
      if (!ok) return;
      try { await api('prods/delete', { method: 'POST', body: { user, slug: p.slug } }); toast('Deleted. You can still undo this for 24 hours.'); ctx.reload(); }
      catch (err) { toast(err.message, true); }
    }
    if (b.dataset.act === 'undo') {
      const tid = row.dataset.trash;
      let slug = '';
      for (;;) {
        try { await api('prods/undo', { method: 'POST', body: { user, trash_id: tid, slug } }); toast('Restored!'); ctx.reload(); return; }
        catch (err) {
          if (!err.data?.conflict) return toast(err.message, true);
          const v = await dialog({ title: 'Choose a new handle', ok: 'Restore', html: `<p>${esc(err.message)}</p>`, input: { label: 'New handle', value: err.data.suggestion } });
          if (!v) return;
          slug = v.toLowerCase();
        }
      }
    }
  };
}

// ------------------------------------------------------------ account
function renderAccount() {
  const me = S.me;
  main().innerHTML = `<div class="eyebrow">Account</div><h1>Your account</h1>
    <p class="muted" style="margin-top:0">Username <b>${esc(me.username)}</b>${me.role === 'admin' ? ' · <span class="badge admin">admin</span>' : ''}</p>
    <div class="grid2">
      <section class="card"><h2>Email</h2>
        <p style="margin-top:0">Current address: <b>${esc(me.email)}</b></p>
        ${me.pending_email ? `<div class="warning-box" style="margin-bottom:12px">Waiting for confirmation of <b>${esc(me.pending_email)}</b>. Check that inbox for the link.</div>` : ''}
        <form id="emailForm" class="stack">
          <label class="field">New email address<input type="email" name="email" autocomplete="email" required></label>
          <label class="field">Your password<input type="password" name="password" autocomplete="current-password" required></label>
          <div class="actions"><button class="btn">Change email</button></div>
          <p class="muted small" style="margin:0">We'll send a confirmation link to the new address. Your old address gets a notice too.</p>
          <div class="status-line" id="emailMsg"></div></form></section>
      <section class="card"><h2>Password</h2>
        <form id="passForm" class="stack">
          <input type="text" name="username" autocomplete="username" value="${esc(me.username)}" style="display:none">
          <label class="field">Current password<input type="password" name="current" autocomplete="current-password" required></label>
          <label class="field">New password<input type="password" name="pw" autocomplete="new-password" required></label>
          <label class="field">Repeat new password<input type="password" name="pw2" autocomplete="new-password" required></label>
          <div class="actions"><button class="btn">Change password</button></div>
          <div class="status-line" id="passMsg"></div></form></section>
      <section class="card"><h2>Greeting name</h2>
        <form id="nameForm" class="stack"><label class="field">How should we greet you? <span class="hint">(used in emails; your username stays <b>${esc(me.username)}</b>)</span><input type="text" name="name" maxlength="60" value="${esc(me.name)}" placeholder="${esc(me.username)}"></label>
          <div class="actions"><button class="btn secondary">Save name</button></div></form></section>
      <section class="card"><h2>Devices</h2>
        <p style="margin-top:0">Logged in somewhere you shouldn't be? This logs you out everywhere, including here.</p>
        <button class="btn secondary" id="logoutAll">Log out on all devices</button></section>
    </div>`;
  const ef = $('#emailForm'), pf = $('#passForm'), nf = $('#nameForm');
  pwChecklist(pf.pw);
  pwEyes(ef); pwEyes(pf);
  goWhenValid($('button.btn', pf), pf.pw, pf.pw2);
  const say = (id, t, ok) => { const m = $(id); m.className = 'status-line ' + (ok ? 'ok' : 'bad'); m.textContent = t; };
  ef.onsubmit = async e => {
    e.preventDefault(); formBusy(ef, true);
    try { const d = await api('account/email', { method: 'POST', body: { email: ef.email.value, password: ef.password.value } }); S.me.pending_email = d.pending_email; renderAccount(); toast('Check your new inbox for the confirmation link.'); }
    catch (err) { say('#emailMsg', err.message); formBusy(ef, false); }
  };
  pf.onsubmit = async e => {
    e.preventDefault();
    if (!pwOk(pf.pw.value)) return say('#passMsg', 'The new password does not meet all the rules yet.');
    if (pf.pw.value !== pf.pw2.value) return say('#passMsg', 'The two new passwords are not the same.');
    formBusy(pf, true);
    try { await api('account/password', { method: 'POST', body: { current: pf.current.value, password: pf.pw.value } }); pf.reset(); pf.pw.dispatchEvent(new Event('input')); say('#passMsg', '✓ Password changed. Other devices have been logged out.', true); }
    catch (err) { say('#passMsg', err.message); }
    formBusy(pf, false);
  };
  nf.onsubmit = async e => {
    e.preventDefault();
    try { await api('account/name', { method: 'POST', body: { name: nf.name.value } }); S.me.name = nf.name.value.trim(); toast('Saved!'); }
    catch (err) { toast(err.message, true); }
  };
  $('#logoutAll').onclick = async () => {
    if (!await dialog({ title: 'Log out everywhere?', ok: 'Log out everywhere', html: '<p>You will need to log in again on every device.</p>' })) return;
    await api('logout', { method: 'POST', body: { everywhere: true } }).catch(() => {});
    S.me = null; location.hash = '#/'; route();
  };
}

// ------------------------------------------------------------ admin
async function renderAdmin() {
  main().innerHTML = '<p class="muted">Loading…</p>';
  let d;
  try { d = await api('admin/overview'); } catch (err) { main().innerHTML = `<div class="card">${esc(err.message)}</div>`; return; }
  const users = d.users, active = users.filter(u => u.status !== 'deleted');
  const totalProds = active.reduce((a, u) => a + u.prods, 0);
  const disk = d.disk;
  const cap = disk.vault_bytes + disk.disk_free;
  const st = d.settings;

  main().innerHTML = `
    <div class="motto"><q>With great power comes great responsibility.</q></div>
    <section class="stats">
      <div class="card"><h2>Users at a glance</h2><div id="aChart"></div></div>
      <div class="card"><h2>Server disk</h2>
        <div class="bignums"><div class="bignum"><b>${active.length}</b><span>user${active.length === 1 ? '' : 's'}</span></div><div class="bignum"><b>${totalProds}</b><span>productions</span></div></div>
        ${meter(disk.vault_bytes, cap, 0, { aria: 'Vault usage vs free disk space', used: 'in productions', of: 'vault + free disk' })}
        <p class="muted small" style="margin-bottom:0">Free on disk: <b>${fmtBytes(disk.disk_free)}</b> of ${fmtBytes(disk.disk_total)} · backups ${fmtBytes(disk.backup_bytes)} · trash ${fmtBytes(disk.trash_bytes)}</p>
      </div>
    </section>

    <section class="card"><div class="card-head"><h2>Users</h2></div>
      <div class="tbl"><table><thead><tr><th>User</th><th>Status</th><th>Prods</th><th>Usage / quota (MB)</th><th></th></tr></thead><tbody id="uRows"></tbody></table></div>
    </section>

    <div class="grid2">
      <section class="card"><h2>Add a user</h2>
        <form id="addUser" class="stack">
          <div class="row"><label class="field">Username <span class="hint">(part of the URL)</span><input type="text" name="username" required pattern="[a-z0-9][a-z0-9\\-]{1,31}" autocapitalize="off" spellcheck="false"></label>
            <label class="field">Greeting name <span class="hint">(optional, e.g. "Anna")</span><input type="text" name="name" maxlength="60"></label></div>
          <label class="field">Email<input type="email" name="email" required></label>
          <div class="row"><label class="field">Role<select name="role"><option value="user">User</option><option value="admin">Admin</option></select></label>
            <label class="field">Quota (MB)<input type="number" name="quota" min="1" step="1" value="${d.default_quota / 1048576}"></label></div>
          <div class="actions"><button class="btn">Create & send invitation</button></div>
          <p class="muted small" style="margin:0">The user gets an email from you with a link to set their password (valid 7 days).</p>
          <div class="status-line bad" id="addMsg"></div>
        </form></section>

      <section class="card"><h2>Settings</h2>
        <form id="setForm" class="stack">
          <label class="check"><input type="checkbox" name="bcc" ${st.bcc_admin ? 'checked' : ''}> BCC me on all user emails, including upload notifications</label>
          <p class="muted small" style="margin:0">Copies go to ${esc(d.copy_email)}. Emails with password links are never copied.</p>
          <h3>Backups</h3>
          <div class="row"><label class="field">Every … days <span class="hint">(0 = off)</span><input type="number" name="interval" min="0" max="365" value="${st.backup_interval_days}"></label>
            <label class="field">Keep the last<input type="number" name="keep" min="1" max="30" value="${st.backup_keep}"></label></div>
          <div class="actions"><button class="btn">Save settings</button><button type="button" class="btn secondary" id="backupNow">Back up now</button></div>
          <p class="muted small" style="margin:0">Last backup: ${st.last_backup ? fmtDate(st.last_backup) : 'never'}${st.backup_interval_days && st.last_backup ? ' · next around ' + fmtDate(st.last_backup + st.backup_interval_days * 86400) : ''}</p>
          <div>${d.backups.length ? `<ul class="legend" style="margin-top:6px">${d.backups.map(b => `<li><span class="lname"><a href="${BASE}/api/admin/backup?file=${encodeURIComponent(b.file)}">${esc(b.file)}</a></span><span class="lval">${fmtBytes(b.bytes)}</span></li>`).join('')}</ul>` : '<span class="muted small">No backups yet.</span>'}</div>
        </form></section>
    </div>`;

  userRings($('#aChart'), active.map(u => ({ label: u.name ? `${u.name} (${u.username})` : u.username, usage: u.usage, prods: u.prods })));

  $('#uRows').innerHTML = users.map(u => {
    const del = u.status === 'deleted', isMe = u.username === S.me.username;
    return `<tr data-u="${esc(u.username)}" class="${del ? 'is-deleted' : ''}">
      <td><div class="uname"><b>${esc(u.name || u.username)}</b> ${u.role === 'admin' ? '<span class="badge admin">admin</span>' : ''}</div>
        <div class="muted small">${esc(u.username)} · ${esc(u.email)}</div></td>
      <td class="nowrap">${del ? `<span class="badge deleted">deleted</span><div class="muted small">restorable until ${fmtDay(u.restore_until)}</div>` : `<span class="badge ${u.status === 'active' ? 'live' : u.status}">${esc(u.status)}</span>`}</td>
      <td>${u.prods}</td>
      <td class="nowrap">${del ? '' : `${fmtBytes(u.usage)} / <input type="number" class="quota-input" min="1" step="1" value="${Math.round(u.quota / 1048576)}" data-quota aria-label="Quota in MB">
        <div class="mini-meter"><div style="width:${Math.min(100, u.usage / u.quota * 100)}%"></div></div>`}</td>
      <td class="nowrap keep" style="text-align:right">${del ? `<button class="btn sm" data-a="undo">Undo delete</button>` : `
        ${isMe ? '<a class="btn secondary sm" href="#/">My page</a>' : `<a class="btn secondary sm" href="#/u/${esc(u.username)}">Manage</a>`}
        ${u.status === 'invited' ? '<button class="btn ghost sm" data-a="invite">Resend invite</button>' : ''}
        ${!isMe && u.status === 'active' ? '<button class="btn ghost sm" data-a="suspend">Suspend</button>' : ''}
        ${u.status === 'suspended' ? '<button class="btn ghost sm" data-a="activate">Reactivate</button>' : ''}
        ${!isMe ? '<button class="btn ghost sm" data-a="delete">Delete</button>' : ''}`}</td></tr>`;
  }).join('');

  const tb = $('#uRows');
  tb.addEventListener('change', async e => {
    if (!e.target.matches('[data-quota]')) return;
    const u = e.target.closest('tr').dataset.u;
    try { await api('admin/users/update', { method: 'POST', body: { username: u, quota_mb: e.target.value } }); toast(`Quota for ${u} set to ${e.target.value} MB.`); }
    catch (err) { toast(err.message, true); }
  });
  tb.addEventListener('click', async e => {
    const b = e.target.closest('[data-a]'); if (!b) return;
    const u = b.closest('tr').dataset.u, user = users.find(x => x.username === u);
    try {
      if (b.dataset.a === 'invite') { await api('admin/users/invite', { method: 'POST', body: { username: u } }); toast('Invitation sent again.'); return; }
      if (b.dataset.a === 'suspend') {
        if (!await dialog({ title: `Suspend ${u}?`, ok: 'Suspend', html: '<p>They can no longer log in. Their productions stay online.</p>' })) return;
        await api('admin/users/update', { method: 'POST', body: { username: u, status: 'suspended' } });
      }
      if (b.dataset.a === 'activate') await api('admin/users/update', { method: 'POST', body: { username: u, status: 'active' } });
      if (b.dataset.a === 'delete') {
        if (!await dialog({ title: `Delete ${u}?`, danger: true, ok: 'Delete user',
          html: `<p>This takes <b>all ${user.prods} production${user.prods === 1 ? '' : 's'}</b> of ${esc(u)} offline. Existing links stop working.</p><p class="muted">You can undo this for 30 days.</p>` })) return;
        await api('admin/users/delete', { method: 'POST', body: { username: u } });
      }
      if (b.dataset.a === 'undo') await api('admin/users/undo', { method: 'POST', body: { username: u } });
      renderAdmin();
    } catch (err) { toast(err.message, true); }
  });

  const af = $('#addUser');
  af.onsubmit = async e => {
    e.preventDefault(); formBusy(af, true); $('#addMsg').textContent = '';
    try {
      await api('admin/users/create', { method: 'POST', body: { username: af.username.value.trim().toLowerCase(), name: af.name.value, email: af.email.value, role: af.role.value, quota_mb: af.quota.value } });
      toast('User created – invitation sent!'); renderAdmin();
    } catch (err) { $('#addMsg').textContent = err.message; formBusy(af, false); }
  };
  const sf = $('#setForm');
  sf.onsubmit = async e => {
    e.preventDefault();
    try { await api('admin/settings', { method: 'POST', body: { bcc_admin: sf.bcc.checked, backup_interval_days: sf.interval.value, backup_keep: sf.keep.value } }); toast('Settings saved.'); renderAdmin(); }
    catch (err) { toast(err.message, true); }
  };
  $('#backupNow').onclick = async e => {
    e.target.disabled = true; e.target.textContent = 'Backing up…';
    try { const r = await api('admin/backup', { method: 'POST', body: {} }); toast('Backup done: ' + fmtBytes(r.backup.bytes)); renderAdmin(); }
    catch (err) { toast(err.message, true); e.target.disabled = false; e.target.textContent = 'Back up now'; }
  };
}

// ------------------------------------------------------------ boot
(async function boot() {
  spawnSprites();
  try {
    const d = await api('me');
    S.me = d.user; S.csrf = d.csrf; S.limits = d.limits; S.base = d.base;
  } catch (err) { main().innerHTML = `<div class="card">${esc(err.message)}</div>`; return; }
  route();
  try { const m = sessionStorage.getItem('gsev_toast'); if (m) { sessionStorage.removeItem('gsev_toast'); toast(m); } } catch {}
})();
