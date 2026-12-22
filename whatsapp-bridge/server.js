'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const url = require('url');
const pino = require('pino');
const QRCode = require('qrcode');
const {
  default: makeWASocket,
  useMultiFileAuthState,
  DisconnectReason,
  fetchLatestBaileysVersion,
  Browsers
} = require('@whiskeysockets/baileys');

const PORT = parseInt(process.env.WA_BRIDGE_PORT || '3001', 10);
// Bind loopback by default (same-server PHP). Set WA_BRIDGE_HOST=0.0.0.0 in containers / remote hosts.
const HOST = process.env.WA_BRIDGE_HOST || '127.0.0.1';
const BRIDGE_TOKEN = process.env.WA_BRIDGE_TOKEN || '';
const SESSIONS_DIR = path.join(__dirname, 'sessions');

if (!fs.existsSync(SESSIONS_DIR)) {
  fs.mkdirSync(SESSIONS_DIR, { recursive: true });
}

// Per-institution active WhatsApp Web sessions
const sessions = new Map();

function sanitizeTenant(id) {
  return String(id || 'inst_default').replace(/[^a-zA-Z0-9_-]/g, '_') || 'inst_default';
}

function getSessionRecord(tenantId) {
  const key = sanitizeTenant(tenantId);
  if (!sessions.has(key)) {
    sessions.set(key, {
      tenantId: key,
      sock: null,
      status: 'disconnected',
      qr: '',
      qrDataUrl: '',
      device: '',
      accountName: '',
      phone: '',
      lastError: '',
      starting: false
    });
  }
  return sessions.get(key);
}

async function startSession(tenantId) {
  const rec = getSessionRecord(tenantId);
  if (rec.sock && (rec.status === 'connected' || rec.qrDataUrl || rec.starting)) {
    return rec;
  }
  rec.starting = true;
  rec.lastError = '';

  const authDir = path.join(SESSIONS_DIR, rec.tenantId);
  if (!fs.existsSync(authDir)) {
    fs.mkdirSync(authDir, { recursive: true });
  }

  try {
    const { state, saveCreds } = await useMultiFileAuthState(authDir);
    const { version } = await fetchLatestBaileysVersion().catch(() => ({ version: [2, 3000, 1015901307] }));

    const sock = makeWASocket({
      version,
      auth: state,
      logger: pino({ level: 'silent' }),
      browser: Browsers.macOS('OxyFit Manager'),
      printQRInTerminal: false,
      syncFullHistory: false
    });

    rec.sock = sock;
    rec.status = 'awaiting_qr_scan';

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async (update) => {
      const { connection, lastDisconnect, qr } = update;

      if (qr) {
        rec.qr = qr;
        rec.status = 'awaiting_qr_scan';
        try {
          rec.qrDataUrl = await QRCode.toDataURL(qr, { width: 260, margin: 1 });
        } catch (e) {
          rec.qrDataUrl = '';
        }
      }

      if (connection === 'open') {
        rec.status = 'connected';
        rec.qr = '';
        rec.qrDataUrl = '';
        rec.starting = false;
        const jid = sock.user?.id || '';
        const rawPhone = jid.split('@')[0].split(':')[0];
        rec.phone = rawPhone ? (rawPhone.startsWith('+') ? rawPhone : `+${rawPhone}`) : '';
        rec.accountName = sock.user?.name || 'WhatsApp Linked Account';
        rec.device = 'WhatsApp Web Multi-Device';
        rec.lastError = '';
      }

      if (connection === 'close') {
        rec.starting = false;
        const statusCode = lastDisconnect?.error?.output?.statusCode;
        const shouldReconnect = statusCode !== DisconnectReason.loggedOut;
        rec.qr = '';
        rec.qrDataUrl = '';
        rec.status = 'disconnected';
        rec.sock = null;

        if (statusCode === DisconnectReason.loggedOut) {
          fs.rmSync(authDir, { recursive: true, force: true });
          rec.phone = '';
          rec.accountName = '';
          rec.device = '';
        } else if (shouldReconnect) {
          setTimeout(() => {
            startSession(rec.tenantId).catch(() => {});
          }, 2000);
        }
      }
    });
  } catch (err) {
    rec.starting = false;
    rec.status = 'disconnected';
    rec.lastError = err.message || String(err);
  }

  return rec;
}

function parseBody(req) {
  return new Promise((resolve) => {
    let raw = '';
    req.on('data', (chunk) => {
      raw += chunk;
      if (raw.length > 2 * 1024 * 1024) raw = raw.slice(0, 2 * 1024 * 1024);
    });
    req.on('end', () => {
      try { resolve(raw ? JSON.parse(raw) : {}); } catch (e) { resolve({}); }
    });
  });
}

function sendJson(res, statusCode, payload) {
  res.writeHead(statusCode, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(payload));
}

const server = http.createServer(async (req, res) => {
  const parsed = url.parse(req.url || '/', true);
  const pathname = parsed.pathname || '/';

  if (BRIDGE_TOKEN) {
    const auth = String(req.headers.authorization || '');
    const apiKey = String(req.headers['x-api-key'] || '');
    const ok = auth === `Bearer ${BRIDGE_TOKEN}` || (apiKey && apiKey === BRIDGE_TOKEN);
    if (!ok) {
      return sendJson(res, 401, { success: false, error: 'Unauthorized bridge token.' });
    }
  }

  const tenantId = parsed.query.institutionId || req.headers['x-institution-id'] || 'inst_default';

  if (req.method === 'GET' && pathname === '/health') {
    return sendJson(res, 200, { success: true, status: 'ok', activeSessions: sessions.size });
  }

  if (req.method === 'GET' && pathname === '/qr') {
    const rec = await startSession(tenantId);
    // Wait up to 6 seconds for initial QR or open connection if still starting
    const start = Date.now();
    while (rec.status !== 'connected' && !rec.qrDataUrl && !rec.lastError && Date.now() - start < 6000) {
      await new Promise((r) => setTimeout(r, 250));
    }
    return sendJson(res, rec.lastError ? 500 : 200, {
      success: !rec.lastError,
      connected: rec.status === 'connected',
      status: rec.status,
      qr: rec.qrDataUrl || rec.qr || '',
      dataUrl: rec.qrDataUrl || '',
      device: rec.device,
      accountName: rec.accountName,
      phone: rec.phone,
      error: rec.lastError || undefined
    });
  }

  if (req.method === 'GET' && pathname === '/status') {
    const rec = getSessionRecord(tenantId);
    return sendJson(res, 200, {
      success: true,
      connected: rec.status === 'connected',
      status: rec.status,
      device: rec.device,
      accountName: rec.accountName,
      phone: rec.phone,
      hasQr: Boolean(rec.qrDataUrl)
    });
  }

  if (req.method === 'POST' && pathname === '/send') {
    const body = await parseBody(req);
    const rec = getSessionRecord(body.institutionId || tenantId);
    if (!rec.sock || rec.status !== 'connected') {
      return sendJson(res, 400, { success: false, error: 'WhatsApp Web session is not connected.' });
    }
    const digits = String(body.to || '').replace(/\D+/g, '');
    if (digits.length < 10 || !body.message) {
      return sendJson(res, 400, { success: false, error: 'Valid recipient phone and message are required.' });
    }
    try {
      const jid = `${digits}@s.whatsapp.net`;
      const result = await rec.sock.sendMessage(jid, { text: String(body.message) });
      const messageId = result?.key?.id || `waweb_${Date.now()}`;
      return sendJson(res, 200, {
        success: true,
        id: messageId,
        messageId
      });
    } catch (err) {
      return sendJson(res, 500, { success: false, error: err.message || 'Send failed.' });
    }
  }

  if (req.method === 'POST' && pathname === '/logout') {
    const body = await parseBody(req);
    const key = sanitizeTenant(body.institutionId || tenantId);
    const rec = getSessionRecord(key);
    try {
      if (rec.sock) await rec.sock.logout().catch(() => {});
    } finally {
      const authDir = path.join(SESSIONS_DIR, key);
      fs.rmSync(authDir, { recursive: true, force: true });
      sessions.delete(key);
    }
    return sendJson(res, 200, { success: true, status: 'disconnected' });
  }

  return sendJson(res, 404, { success: false, error: 'Not found.' });
});

server.listen(PORT, HOST, () => {
  console.log(`OXYFIT WhatsApp Web Multi-Device Bridge listening on http://${HOST}:${PORT}`);
  if (HOST !== '127.0.0.1' && HOST !== 'localhost' && HOST !== '::1' && !BRIDGE_TOKEN) {
    console.warn('WARNING: Bridge is exposed beyond localhost without WA_BRIDGE_TOKEN. Set WA_BRIDGE_TOKEN and terminate HTTPS in front of it.');
  }
});
