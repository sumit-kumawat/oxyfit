# OxyFit Manager — Experimental WhatsApp Web QR Bridge

This lightweight Node.js service connects directly to WhatsApp Web Multi-Device via `@whiskeysockets/baileys`, enabling real mobile QR code scanning (`WhatsApp -> Linked Devices -> Link a Device`), live linked account/phone display, and outbound message delivery per tenant.

> **Unofficial automation.** This bridge drives WhatsApp Web the way a browser extension would. It is not an official Meta API and carries a non-zero account ban risk — link a dedicated number, not your primary business line. For guaranteed delivery at scale use the Official Cloud API or an Approved BSP instead.

## Quick start (bridge on the same server as PHP)

```bash
cd whatsapp-bridge
npm install
npm start
```

By default it listens on `http://127.0.0.1:3001`. The PHP backend auto-detects it — no URL entry is needed in the UI.

## Production / remote / Docker deployment

The bridge can run on any host as long as the PHP app can reach it. The PHP backend resolves the bridge URL in this order:

1. **Gateway / QR Bridge URL** saved in *Admin → Settings → WhatsApp* (must be a loopback `http://` URL or a public **HTTPS** endpoint; private/local IPs and `localhost` over the public internet are rejected).
2. `WA_BRIDGE_URL` environment variable on the PHP host (full base URL, e.g. `https://wa-bridge.yourdomain.com`).
3. `WA_BRIDGE_HOST` + `WA_BRIDGE_PORT` (+ optional `WA_BRIDGE_SCHEME=https`) environment variables on the PHP host.
4. Default `http://127.0.0.1:3001`.

### Bridge environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `WA_BRIDGE_HOST` | `127.0.0.1` | Bind address. Set `0.0.0.0` inside a container or on a dedicated remote host so the PHP server can reach it. |
| `WA_BRIDGE_PORT` | `3001` | Listening port. |
| `WA_BRIDGE_TOKEN` | *(empty)* | Shared secret. When set, every request must send `Authorization: Bearer <token>` (or `X-API-Key: <token>`). Enter the same value in *Bridge API Token* in the UI. |

### Example: remote host behind HTTPS (nginx / Caddy)

On the bridge host:

```bash
WA_BRIDGE_HOST=0.0.0.0 WA_BRIDGE_PORT=3001 WA_BRIDGE_TOKEN='a-long-random-secret' npm start
```

Put a TLS-terminating reverse proxy in front of it (nginx example):

```nginx
location / {
    proxy_pass http://127.0.0.1:3001;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_read_timeout 60s;
}
```

Then either set `WA_BRIDGE_URL=https://wa-bridge.yourdomain.com` on the PHP host, or save `https://wa-bridge.yourdomain.com` in *Gateway / QR Bridge URL* and the token in *Bridge API Token*.

### Docker / PaaS notes

- Set `WA_BRIDGE_HOST=0.0.0.0` and expose port `3001`.
- Mount a persistent volume at `/app/sessions` (or the path matching `SESSIONS_DIR`) so linked WhatsApp credentials survive redeploys. Sessions are per tenant (`sessions/<institutionId>/`) and are never committed or shipped in the deploy zip.
- Always set `WA_BRIDGE_TOKEN` when the port is reachable from outside the host, and terminate TLS at the proxy/load balancer. The browser never talks to the bridge directly — the PHP backend does.

## HTTP API (called by the PHP backend)

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/health` | Liveness check. |
| `GET` | `/qr?institutionId=<id>` | Start (or reuse) a tenant session and return the current QR (`dataUrl` / `qr`), `connected`, and linked account info. |
| `GET` | `/status?institutionId=<id>` | Session status (`disconnected`, `awaiting_qr_scan`, `connected`), device/account/phone. |
| `POST` | `/send` | Send a text message. Body: `{"institutionId","to","message"}`. Returns `{success, id, messageId}`. |
| `POST` | `/logout` | Unlink WhatsApp and delete the tenant's stored session. |

## Architecture reference

The multi-tenant QR/session API shape (session statuses such as `ready`, `qrCode` data URL, `messageId`) is intentionally compatible with open-source WhatsApp gateways such as [OpenWA](https://github.com/rmyndharis/OpenWA). This bundled bridge is the supported default because it exposes the compact `/qr`, `/status`, `/send`, `/logout` endpoints the PHP backend expects; any gateway you put behind the *Gateway / QR Bridge URL* field must provide the same endpoints (or be fronted by a small adapter).

## Troubleshooting

- **"WhatsApp Web QR Bridge is not reachable"** — confirm the bridge process is running, the URL/port matches, and the PHP host can reach it (firewall / container networking). For a remote bridge make sure it binds `0.0.0.0` and uses HTTPS.
- **HTTP 401** — `WA_BRIDGE_TOKEN` is set on the bridge but the *Bridge API Token* in the UI is blank or different.
- **QR expires** — click **Generate QR Code** again; WhatsApp rotates the QR every ~20–60 seconds.
