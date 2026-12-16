// Client de l'API REST du serveur LED Display (Laravel + Passport).
// Les commandes sont publiées sur MQTT par le serveur : la PWA ne parle pas MQTT directement.

const KEY = 'commande.session';

export const DEFAULT_SERVER = 'https://command.lha.run';

export function loadSession() {
  try { return JSON.parse(localStorage.getItem(KEY)) || null; } catch { return null; }
}
function saveSession(s) { localStorage.setItem(KEY, JSON.stringify(s)); }
export function clearSession() { localStorage.removeItem(KEY); }

export class ApiError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}

async function request(server, path, { method = 'GET', token, body } = {}) {
  const headers = { Accept: 'application/json' };
  if (body) headers['Content-Type'] = 'application/json';
  if (token) headers.Authorization = `Bearer ${token}`;
  let res;
  try {
    res = await fetch(server.replace(/\/+$/, '') + '/api' + path, {
      method, headers, body: body ? JSON.stringify(body) : undefined,
    });
  } catch {
    throw new ApiError(navigator.onLine ? 'Serveur injoignable.' : 'Pas de connexion réseau.', 0);
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.ok === false) {
    const firstError = data.errors && Object.values(data.errors)[0]?.[0];
    throw new ApiError(firstError || data.message || `Erreur ${res.status}`, res.status);
  }
  return data;
}

function deviceName() {
  const ua = navigator.userAgent;
  const os = /iPhone|iPad/.test(ua) ? 'iOS' : /Android/.test(ua) ? 'Android' : 'Web';
  return `PWA ${os}`;
}

export async function login(server, email, password) {
  const data = await request(server, '/auth/token', {
    method: 'POST', body: { email, password, device_name: deviceName() },
  });
  const session = { server, token: data.access_token, user: data.user };
  saveSession(session);
  return session;
}

export async function logout(session) {
  try { await request(session.server, '/auth/logout', { method: 'POST', token: session.token }); }
  finally { clearSession(); }
}

export async function listDevices(session) {
  const data = await request(session.server, '/me/devices', { token: session.token });
  return data.devices;
}

export async function sendCommand(session, deviceId, command, params = {}) {
  return request(session.server, `/me/devices/${deviceId}/commands`, {
    method: 'POST', token: session.token, body: { command, params },
  });
}
