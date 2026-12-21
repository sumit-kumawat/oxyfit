# OxyFit Manager — Experimental WhatsApp Web QR Bridge

This lightweight Node.js service connects directly to WhatsApp Web Multi-Device via `@whiskeysockets/baileys`, enabling real mobile QR code scanning (`WhatsApp -> Linked Devices -> Link a Device`), live linked account/phone display, and outbound message delivery per tenant.

## Setup & Start

```bash
cd whatsapp-bridge
npm install
npm start
```

By default it listens on `http://127.0.0.1:3001` (override with `WA_BRIDGE_PORT` and optional `WA_BRIDGE_TOKEN`). The PHP backend automatically detects `http://127.0.0.1:3001` (or `WA_BRIDGE_URL` / configured Gateway URL) without requiring manual URL entry in the UI.
