import { DEFAULT_SERVER, loadSession, login, logout, listDevices, sendCommand, clearSession, ApiError } from './api.js';

const $ = (s) => document.querySelector(s);
const REFRESH_MS = 10_000;
// Commandes à confirmer avant envoi (irréversibles ou à effet physique).
const CONFIRM = new Set(['shutdown', 'reboot', 'reboot_load', 'update', 'pulse', 'all_off', 'all_on']);

let session = loadSession();
let timer = null;

// ---------- service worker ----------
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => navigator.serviceWorker.register('./sw.js'));
}

// ---------- réseau ----------
function updateNet() {
  const el = $('#net');
  el.textContent = navigator.onLine ? 'en ligne' : 'hors ligne';
  el.className = 'pill ' + (navigator.onLine ? 'on' : 'off');
}
addEventListener('online', () => { updateNet(); refresh(); });
addEventListener('offline', updateNet);
updateNet();

// ---------- toast ----------
let toastTimer;
function toast(msg) {
  const t = $('#toast');
  t.textContent = msg; t.classList.add('show');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => t.classList.remove('show'), 3000);
}

// ---------- vues ----------
function show(view) {
  $('#login-view').hidden = view !== 'login';
  $('#devices-view').hidden = view !== 'devices';
  $('#logout').hidden = view !== 'devices';
}

function showLogin(msg = '') {
  stopPolling();
  show('login');
  const f = $('#login-form');
  f.server.value = session?.server || DEFAULT_SERVER;
  $('#login-error').textContent = msg;
}

$('#login-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = e.target, btn = f.querySelector('button');
  btn.disabled = true; $('#login-error').textContent = '';
  try {
    session = await login(f.server.value.trim(), f.email.value.trim(), f.password.value);
    f.password.value = '';
    startDevices();
  } catch (err) {
    $('#login-error').textContent = err.message;
  } finally { btn.disabled = false; }
});

$('#logout').addEventListener('click', async () => {
  if (session) await logout(session).catch(() => {});
  session = null; showLogin();
});
$('#refresh').addEventListener('click', () => refresh());

// ---------- appareils ----------
function startDevices() {
  show('devices');
  refresh();
  stopPolling();
  timer = setInterval(() => { if (document.visibilityState === 'visible') refresh(); }, REFRESH_MS);
}
function stopPolling() { clearInterval(timer); timer = null; }
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible' && timer) refresh();
});

async function refresh() {
  if (!session || !navigator.onLine) return;
  try {
    const devices = await listDevices(session);
    render(devices);
    $('#updated').textContent = 'Mis à jour à ' + new Date().toLocaleTimeString('fr-FR');
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      clearSession(); session = null; showLogin('Session expirée, reconnectez-vous.');
    } else {
      toast(err.message);
    }
  }
}

function el(tag, attrs = {}, ...children) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k.startsWith('on')) n.addEventListener(k.slice(2), v); else n.setAttribute(k, v);
  }
  n.append(...children.filter((c) => c != null));
  return n;
}

function statusLine(d) {
  const parts = [];
  const s = d.status || {};
  if (s.POWER) parts.push(`Alimentation : ${s.POWER}`);
  if (s.ENERGY?.Power != null) parts.push(`${s.ENERGY.Power} W`);
  if (s.state) parts.push(`État : ${s.state}`);
  for (const it of d.status_items || []) parts.push(`${it.label} : ${it.value}`);
  if (d.last_seen_at) parts.push('vu ' + new Date(d.last_seen_at).toLocaleString('fr-FR'));
  return parts.join(' · ');
}

function render(devices) {
  const root = $('#devices');
  root.replaceChildren();
  if (!devices.length) { root.append(el('p', { class: 'muted' }, 'Aucun appareil autorisé.')); return; }
  for (const d of devices) {
    const online = d.connectivity === 'online';
    const defs = d.capabilities?.commands || {};
    const cmds = el('div', { class: 'cmds' });
    for (const name of d.commands) {
      const def = defs[name] || { description: name, params: [] };
      cmds.append(el('button', {
        class: CONFIRM.has(name) ? 'ghost' : '',
        title: def.description,
        onclick: () => openCommand(d, name, def),
      }, def.description || name));
    }
    root.append(el('div', { class: 'card' },
      el('div', { class: 'row' },
        el('h3', {}, d.name),
        el('span', { class: 'pill ' + (online ? 'on' : 'off') }, online ? 'en ligne' : 'hors ligne')),
      el('div', { class: 'muted' }, statusLine(d)),
      cmds));
  }
}

// ---------- formulaire de commande ----------
function fieldFor(name, spec) {
  const label = name + (spec.required ? ' *' : '');
  let input;
  if (spec.enum) {
    input = el('select', { name });
    if (!spec.required) input.append(el('option', { value: '' }, '—'));
    for (const v of spec.enum) input.append(el('option', { value: v }, v));
    if (spec.default) input.value = spec.default;
  } else if (spec.format === 'color' || name === 'color' || name === 'background') {
    input = el('input', { name, type: 'color', value: '#ffffff' });
    // Couleur facultative : envoyée seulement si l'utilisateur l'a choisie.
    if (!spec.required) { input.dataset.untouched = '1'; input.addEventListener('input', () => delete input.dataset.untouched); }
  } else if (spec.type === 'integer') {
    input = el('input', { name, type: 'number', inputmode: 'numeric', step: '1' });
    if (spec.min != null) input.min = spec.min;
    if (spec.max != null) input.max = spec.max;
  } else if (name === 'text') {
    input = el('textarea', { name, rows: '3' });
    if (spec.max) input.maxLength = spec.max;
  } else {
    input = el('input', { name, type: name.endsWith('url') ? 'url' : 'text' });
    if (spec.max) input.maxLength = spec.max;
  }
  if (spec.required) input.required = true;
  input.dataset.type = spec.type || 'string';
  return el('label', {}, label, input);
}

function openCommand(device, name, def) {
  const params = Array.isArray(def.params) ? {} : (def.params || {});
  const hasParams = Object.keys(params).length > 0;
  if (!hasParams && !CONFIRM.has(name)) return run(device, name, {});

  $('#cmd-title').textContent = `${device.name} — ${def.description || name}`;
  const fields = $('#cmd-fields');
  fields.replaceChildren();
  if (CONFIRM.has(name)) fields.append(el('p', {}, 'Confirmer l\'envoi de cette commande ?'));
  for (const [p, spec] of Object.entries(params)) fields.append(fieldFor(p, spec));
  $('#cmd-ok').className = CONFIRM.has(name) ? 'danger' : '';

  const dlg = $('#cmd-dialog');
  dlg.onclose = () => {
    if (dlg.returnValue !== 'ok') return;
    const values = {};
    for (const input of fields.querySelectorAll('[name]')) {
      if (input.value === '' || input.dataset.untouched) continue;
      values[input.name] = input.dataset.type === 'integer' ? Number(input.value) : input.value;
    }
    run(device, name, values);
  };
  dlg.returnValue = '';
  dlg.showModal();
}

async function run(device, name, params) {
  try {
    const res = await sendCommand(session, device.id, name, params);
    toast(res.message || 'Commande envoyée.');
    setTimeout(refresh, 1500);
  } catch (err) {
    toast(err.message);
  }
}

// ---------- démarrage ----------
if (session?.token) startDevices(); else showLogin();
