/**
 * S.NET WhatsApp Web Microservice (Baileys Engine)
 * Self-Hosted QR Code & Pairing Code WhatsApp Gateway for S.NET Manager
 * Production-Grade Stability Edition v3 — Full WhatsApp Web Client + Store + Auto-Repair
 */

const express = require('express');
const cors = require('cors');
const qrcode = require('qrcode');
const pino = require('pino');
const fs = require('fs');
const path = require('path');
const http = require('http');
const https = require('https');
const Baileys = require('@whiskeysockets/baileys');
const {
    default: makeWASocket,
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
    makeCacheableSignalKeyStore,
    makeInMemoryStore,
    Browsers,
    proto
} = Baileys;

// ── Global Process Exception Handlers (Anti-Crash) ──
process.on('uncaughtException', (err) => {
    console.error('>>> [WA-GATEWAY] [UNCAUGHT EXCEPTION]:', err?.message || err);
    if (err?.stack) console.error(err.stack);
});

process.on('unhandledRejection', (reason, promise) => {
    console.error('>>> [WA-GATEWAY] [UNHANDLED REJECTION]:', reason?.message || reason);
});

const app = express();
const PORT = process.env.PORT || 3000;
const AUTH_DIR = path.join(__dirname, 'auth_info_baileys');
const CONFIG_FILE = path.join(__dirname, 'gateway_config.json');
const STORE_FILE = path.join(__dirname, 'baileys_store.json');
const CHAT_FILE = path.join(__dirname, 'chat_history.json');
const PERSISTENT_MSG_FILE = path.join(__dirname, 'messages_cache.json');

app.use(cors());
app.use(express.json({ limit: '25mb' }));
app.use(express.urlencoded({ extended: true, limit: '25mb' }));

// Global State
let sock = null;
let currentQR = null;
let qrDataUrl = null;
let connectionStatus = 'disconnected'; // 'disconnected' | 'connecting' | 'scan_qr' | 'connected'
let connectedUser = null;
let reconnectAttempts = 0;
let isInitializing = false;
let lastConnectedAt = null;
let totalMessagesSent = 0;
let totalMessagesReceived = 0;

const logger = pino({ level: 'error' });

// ── Baileys In-Memory Store with Disk Persistence (Solusi Utama "Menunggu pesan ini...") ──
let store = null;
try {
    if (typeof makeInMemoryStore === 'function') {
        store = makeInMemoryStore({ logger });
        if (fs.existsSync(STORE_FILE)) {
            try {
                store.readFromFile(STORE_FILE);
                console.log('>>> [WA-GATEWAY] Baileys store dimuat dari:', STORE_FILE);
            } catch (e) {
                console.warn('>>> [WA-GATEWAY] Gagal load STORE_FILE:', e.message);
            }
        }
        // Auto-save store ke disk setiap 10 detik
        setInterval(() => {
            try {
                if (store) store.writeToFile(STORE_FILE);
            } catch (e) {}
        }, 10000);
    }
} catch (e) {
    console.warn('>>> [WA-GATEWAY] makeInMemoryStore init fallback:', e.message);
}

// ── Persistent Message & Retry Cache ──
let NodeCache = null;
try {
    NodeCache = require('node-cache');
} catch (e) {}

const messageStore = loadPersistentMessages();
let retryCache;
if (NodeCache) {
    retryCache = new NodeCache({ stdTTL: 3600, checkperiod: 120 });
    console.log('>>> [WA-GATEWAY] Menggunakan node-cache untuk msgRetryCounterCache.');
} else {
    const retryCountMap = new Map();
    retryCache = {
        get: (key) => retryCountMap.get(key),
        set: (key, val) => { retryCountMap.set(key, val); },
        del: (key) => { retryCountMap.delete(key); },
        has: (key) => retryCountMap.has(key),
        keys: () => Array.from(retryCountMap.keys()),
        flushAll: () => retryCountMap.clear()
    };
}

/**
 * Upload Pre-Keys ke WhatsApp Server (Solusi utama pencegah "Menunggu pesan ini...")
 */
async function ensurePreKeys() {
    try {
        if (sock && connectionStatus === 'connected' && typeof sock.uploadPreKeysToServerIfRequired === 'function') {
            await sock.uploadPreKeysToServerIfRequired();
            console.log('>>> [WA-GATEWAY] Pre-Keys sinkronisasi ke server WhatsApp: OK.');
        }
    } catch (e) {
        // Pre-key upload normal jika server masih memiliki cukup bundle kunci
    }
}

/**
 * Perbaiki sesi enkripsi untuk kontak tertentu (Hapus session key yang rusak/desync tanpa logout gateway)
 */
function repairSessionForContact(phone) {
    const clean = cleanPhoneNumber(phone);
    if (!clean) return { success: false, message: 'Nomor telepon tidak valid' };

    const conv = conversations[clean] || {};
    const jid = conv.jid || formatJid(clean);
    const jidClean = cleanPhoneNumber(jid);

    const patterns = [clean];
    if (jidClean && jidClean !== clean) {
        patterns.push(jidClean);
    }

    let deletedCount = 0;
    try {
        if (fs.existsSync(AUTH_DIR)) {
            const files = fs.readdirSync(AUTH_DIR);
            for (const file of files) {
                // Jaga creds.json dan app-state agar tidak logout
                if (file.startsWith('creds.json') || file.startsWith('app-state')) continue;

                const match = patterns.some(p => file.includes(p));
                if (match) {
                    try {
                        fs.unlinkSync(path.join(AUTH_DIR, file));
                        deletedCount++;
                        console.log(`>>> [WA-GATEWAY] Hapus stale session file: ${file}`);
                    } catch (e) {}
                }
            }
        }

        // Bersihkan cache retry yang tertahan untuk kontak ini
        try {
            if (retryCache && typeof retryCache.keys === 'function') {
                for (const k of retryCache.keys()) {
                    if (patterns.some(p => k.includes(p))) {
                        retryCache.del(k);
                    }
                }
            }
        } catch (_) {}

        // Upload pre-keys baru ke server WhatsApp
        ensurePreKeys().catch(() => {});
        return {
            success: true,
            deleted_files: deletedCount,
            message: `Sesi enkripsi untuk +${clean} berhasil direset (${deletedCount} berkas session dibersihkan). Kunci Signal akan diperbarui otomatis saat kirim pesan baru.`
        };
    } catch (err) {
        return { success: false, message: err?.message || String(err) };
    }
}

function loadPersistentMessages() {
    try {
        if (fs.existsSync(PERSISTENT_MSG_FILE)) {
            const raw = fs.readFileSync(PERSISTENT_MSG_FILE, 'utf8');
            const arr = JSON.parse(raw);
            return new Map(arr);
        }
    } catch (e) {}
    return new Map();
}

function savePersistentMessages() {
    try {
        const arr = Array.from(messageStore.entries()).slice(-1000);
        fs.writeFileSync(PERSISTENT_MSG_FILE, JSON.stringify(arr));
    } catch (e) {}
}

// ── Persistent WhatsApp Web Chat Conversations ──
let conversations = loadChatHistory();

function loadChatHistory() {
    try {
        if (fs.existsSync(CHAT_FILE)) {
            const raw = fs.readFileSync(CHAT_FILE, 'utf8');
            return JSON.parse(raw);
        }
    } catch (e) {
        console.warn('>>> [WA-GATEWAY] Gagal load chat_history:', e.message);
    }
    return {};
}

function saveChatHistory() {
    try {
        fs.writeFileSync(CHAT_FILE, JSON.stringify(conversations, null, 2));
    } catch (e) {
        console.warn('>>> [WA-GATEWAY] Gagal simpan chat_history:', e.message);
    }
}

function recordIncomingMessage(msgData) {
    const phone = cleanPhoneNumber(msgData.sender_phone);
    if (!phone) return;

    if (!conversations[phone]) {
        conversations[phone] = {
            phone: phone,
            jid: msgData.raw_jid || formatJid(phone),
            name: msgData.sender_name || ('+' + phone),
            unread_count: 0,
            last_message: msgData.text || `[${msgData.message_type}]`,
            last_time: msgData.timestamp,
            messages: []
        };
    }
    const conv = conversations[phone];
    if (msgData.raw_jid) {
        conv.jid = msgData.raw_jid;
    }
    if (msgData.sender_name && msgData.sender_name !== ('+' + phone)) {
        conv.name = msgData.sender_name;
    }
    conv.unread_count = (conv.unread_count || 0) + 1;
    conv.last_message = msgData.text || `[${msgData.message_type}]`;
    conv.last_time = msgData.timestamp;

    if (!Array.isArray(conv.messages)) {
        conv.messages = [];
    }

    const messageId = msgData.message_id || ('in_' + Date.now() + '_' + Math.random().toString(36).substr(2, 6));
    const alreadyExists = msgData.message_id && conv.messages.some(m => m.id === msgData.message_id);

    if (!alreadyExists) {
        conv.messages.push({
            id: messageId,
            direction: 'in',
            text: msgData.text,
            type: msgData.message_type,
            timestamp: msgData.timestamp,
            status: 'delivered'
        });
        if (conv.messages.length > 250) {
            conv.messages = conv.messages.slice(-250);
        }
    }
    saveChatHistory();
}

function recordOutgoingMessage(phone, text, messageId, type = 'text') {
    const rawPhone = cleanPhoneNumber(phone);
    if (!rawPhone) return;

    if (!conversations[rawPhone]) {
        conversations[rawPhone] = {
            phone: rawPhone,
            jid: formatJid(phone),
            name: '+' + rawPhone,
            unread_count: 0,
            last_message: text,
            last_time: new Date().toISOString(),
            messages: []
        };
    }
    const conv = conversations[rawPhone];
    conv.last_message = text;
    conv.last_time = new Date().toISOString();

    if (!Array.isArray(conv.messages)) {
        conv.messages = [];
    }

    const mId = messageId || ('out_' + Date.now() + '_' + Math.random().toString(36).substr(2, 6));
    const alreadyExists = messageId && conv.messages.some(m => m.id === messageId);

    if (!alreadyExists) {
        conv.messages.push({
            id: mId,
            direction: 'out',
            text: text,
            type: type,
            timestamp: new Date().toISOString(),
            status: 'sent'
        });
        if (conv.messages.length > 250) {
            conv.messages = conv.messages.slice(-250);
        }
    }
    saveChatHistory();
}

// Incoming messages store (circular buffer — max 500 messages)
const inboxMessages = [];
const MAX_INBOX = 500;

// Gateway config (forward group, webhook URL, etc.)
let gatewayConfig = loadGatewayConfig();

function loadGatewayConfig() {
    try {
        if (fs.existsSync(CONFIG_FILE)) {
            const raw = fs.readFileSync(CONFIG_FILE, 'utf8');
            return JSON.parse(raw);
        }
    } catch (e) {
        console.warn('>>> [WA-GATEWAY] Gagal membaca config file:', e.message);
    }
    return {
        forward_group_jid: '',
        forward_enabled: false,
        webhook_url: process.env.WEBHOOK_URL || 'http://127.0.0.1/webhooks/wa-inbox',
        webhook_enabled: true
    };
}

function saveGatewayConfig(cfg) {
    try {
        gatewayConfig = { ...gatewayConfig, ...cfg };
        fs.writeFileSync(CONFIG_FILE, JSON.stringify(gatewayConfig, null, 2));
    } catch (e) {
        console.error('>>> [WA-GATEWAY] Gagal menyimpan config:', e.message);
    }
}

/**
 * Sequential Message Queue with Anti-Spam Jitter
 */
class MessageQueue {
    constructor(delayMs = 1200) {
        this.queue = [];
        this.processing = false;
        this.delayMs = delayMs;
    }

    enqueue(task) {
        return new Promise((resolve, reject) => {
            this.queue.push({ task, resolve, reject });
            this.process();
        });
    }

    async process() {
        if (this.processing) return;
        this.processing = true;

        while (this.queue.length > 0) {
            const item = this.queue.shift();
            try {
                const res = await item.task();
                item.resolve(res);
            } catch (err) {
                item.reject(err);
            }

            if (this.queue.length > 0) {
                const jitter = Math.floor(Math.random() * 800);
                await new Promise((r) => setTimeout(r, this.delayMs + jitter));
            }
        }

        this.processing = false;
    }

    size() {
        return this.queue.length;
    }
}

const sendQueue = new MessageQueue(1200);

/**
 * Validasi folder autentikasi (HANYA validasi creds.json, JANGAN hapus pre-keys acak)
 */
function verifyAndRepairAuthDir() {
    try {
        if (!fs.existsSync(AUTH_DIR)) {
            fs.mkdirSync(AUTH_DIR, { recursive: true });
            return;
        }

        const credsPath = path.join(AUTH_DIR, 'creds.json');
        if (fs.existsSync(credsPath)) {
            const raw = fs.readFileSync(credsPath, 'utf8');
            if (!raw || raw.trim().length === 0) {
                console.warn('>>> [WA-GATEWAY] creds.json kosong, mereset file...');
                fs.unlinkSync(credsPath);
            } else {
                try {
                    JSON.parse(raw);
                } catch (pe) {
                    console.error('>>> [WA-GATEWAY] creds.json invalid. Mencadangkan file...', pe.message);
                    fs.renameSync(credsPath, path.join(AUTH_DIR, 'creds.json.corrupt_' + Date.now()));
                }
            }
        }
    } catch (e) {
        console.error('>>> [WA-GATEWAY] Error verifyAndRepairAuthDir:', e);
    }
}

/**
 * Hentikan socket lama dan lepaskan semua event listener secara bersih
 */
function destroySocket() {
    if (sock) {
        try {
            sock.ev.removeAllListeners();
            if (sock.ws && typeof sock.ws.close === 'function') {
                sock.ws.close();
            }
            if (typeof sock.end === 'function') {
                sock.end(undefined);
            }
        } catch (e) {
            // Ignore socket cleanup error
        }
        sock = null;
    }
}

/**
 * Extract text content from any message type
 */
function extractMessageText(msg) {
    if (!msg?.message) return '';
    let m = msg.message;

    // Unwrap wrappers secara rekursif (ephemeral, viewOnce, deviceSent, etc.)
    let depth = 0;
    while (m && depth < 5) {
        if (m.ephemeralMessage?.message) {
            m = m.ephemeralMessage.message;
        } else if (m.viewOnceMessage?.message) {
            m = m.viewOnceMessage.message;
        } else if (m.viewOnceMessageV2?.message) {
            m = m.viewOnceMessageV2.message;
        } else if (m.documentWithCaptionMessage?.message) {
            m = m.documentWithCaptionMessage.message;
        } else if (m.deviceSentMessage?.message) {
            m = m.deviceSentMessage.message;
        } else {
            break;
        }
        depth++;
    }

    if (!m) return '';

    return m.conversation
        || m.extendedTextMessage?.text
        || m.imageMessage?.caption
        || m.videoMessage?.caption
        || m.documentMessage?.caption
        || m.buttonsResponseMessage?.selectedDisplayText
        || m.listResponseMessage?.title
        || m.templateButtonReplyMessage?.selectedDisplayText
        || m.protocolMessage?.editedMessage?.conversation
        || m.protocolMessage?.editedMessage?.extendedTextMessage?.text
        || '';
}

/**
 * Get sender display name from message
 */
function getSenderName(msg) {
    return msg.pushName || msg.verifiedBizName || '';
}

/**
 * Get sender phone number from message
 */
function getSenderPhone(msg) {
    // WhatsApp bisa memakai ID samaran (@lid); Baileys 7 menaruh pasangannya di *Alt. Pilih yang berupa nomor telepon.
    const key = msg.key || {};
    const jid = key.remoteJid || '';
    const candidates = jid.endsWith('@g.us') ? [key.participant, key.participantAlt] : [jid, key.remoteJidAlt];
    const pn = candidates.find(j => String(j || '').endsWith('@s.whatsapp.net'));
    if (pn) {
        return pn.split('@')[0].split(':')[0];
    }
    if (jid.endsWith('@g.us')) {
        return (msg.key?.participant || '').split('@')[0];
    }
    return jid.split('@')[0];
}

/**
 * Forward message to technician group
 */
async function forwardToGroup(msg) {
    if (!gatewayConfig.forward_enabled || !gatewayConfig.forward_group_jid) return;
    if (!sock || connectionStatus !== 'connected') return;

    try {
        const senderPhone = getSenderPhone(msg);
        const senderName = getSenderName(msg);
        const text = extractMessageText(msg);
        const isFromGroup = (msg.key?.remoteJid || '').endsWith('@g.us');

        if (isFromGroup) return;
        if (msg.key?.fromMe) return;

        const timestamp = new Date().toLocaleString('id-ID', { timeZone: 'Asia/Jayapura' });

        let forwardText = `📩 *Pesan Masuk dari Pelanggan*\n`;
        forwardText += `━━━━━━━━━━━━━━━━━━\n`;
        forwardText += `👤 *Nama:* ${senderName || 'Tidak Diketahui'}\n`;
        forwardText += `📱 *Nomor:* +${senderPhone}\n`;
        forwardText += `🕐 *Waktu:* ${timestamp}\n`;
        forwardText += `━━━━━━━━━━━━━━━━━━\n`;

        if (text) {
            forwardText += `💬 *Pesan:*\n${text}\n`;
        }

        const m = msg.message;
        if (m?.imageMessage) forwardText += `📷 [Mengirim Gambar]\n`;
        else if (m?.videoMessage) forwardText += `🎥 [Mengirim Video]\n`;
        else if (m?.audioMessage) forwardText += `🎵 [Mengirim Audio/Voice Note]\n`;
        else if (m?.documentMessage) forwardText += `📄 [Mengirim Dokumen: ${m.documentMessage.fileName || 'file'}]\n`;
        else if (m?.stickerMessage) forwardText += `🎭 [Mengirim Sticker]\n`;
        else if (m?.locationMessage) forwardText += `📍 [Mengirim Lokasi]\n`;
        else if (m?.contactMessage || m?.contactsArrayMessage) forwardText += `👥 [Mengirim Kontak]\n`;

        if (!text && !m?.imageMessage && !m?.videoMessage && !m?.audioMessage && !m?.documentMessage) {
            forwardText += `💬 [Pesan media / sticker]\n`;
        }

        forwardText += `━━━━━━━━━━━━━━━━━━\n`;
        forwardText += `_Balas langsung ke nomor pelanggan._`;

        await sock.sendMessage(gatewayConfig.forward_group_jid, { text: forwardText });
        console.log(`>>> [WA-GATEWAY] ✅ Pesan dari +${senderPhone} diteruskan ke grup teknisi.`);
    } catch (err) {
        console.error('>>> [WA-GATEWAY] Gagal forward ke grup:', err?.message || err);
    }
}

/**
 * Send incoming message to PHP webhook
 */
async function notifyWebhook(msgData) {
    if (!gatewayConfig.webhook_enabled) return;
    const webhookUrl = gatewayConfig.webhook_url || process.env.WEBHOOK_URL || 'http://127.0.0.1/webhooks/wa-inbox';

    try {
        const url = new URL(webhookUrl);
        const body = JSON.stringify(msgData);
        // Bukan fetch: fetch mengabaikan header Host, padahal lewat 127.0.0.1 nginx memilih situs dari Host (WEBHOOK_HOST).
        const status = await new Promise((resolve, reject) => {
            const req = (url.protocol === 'https:' ? https : http).request(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Content-Length': Buffer.byteLength(body),
                    'X-Webhook-Token': process.env.WEBHOOK_TOKEN || '',
                    ...(url.hostname === '127.0.0.1' && process.env.WEBHOOK_HOST ? { Host: process.env.WEBHOOK_HOST } : {})
                },
                signal: AbortSignal.timeout(6000)
            }, (res) => {
                res.resume();
                res.on('end', () => resolve(res.statusCode));
                res.on('error', reject);
            });
            req.on('error', reject);
            req.end(body);
        });
        if (status >= 300) console.warn(`>>> [WA-GATEWAY] Webhook ditolak aplikasi: HTTP ${status}`);
    } catch (err) {
        console.warn('>>> [WA-GATEWAY] Webhook error (non-fatal):', err?.message);
    }
}

/**
 * Inisialisasi WhatsApp Socket (Baileys Engine)
 */
async function initWhatsApp() {
    if (isInitializing) {
        console.log('>>> [WA-GATEWAY] Inisialisasi sedang berlangsung, lewati panggilan ganda.');
        return;
    }
    isInitializing = true;

    try {
        destroySocket();
        verifyAndRepairAuthDir();

        const { state, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
        
        let waVersion = undefined;
        try {
            const vRes = await Promise.race([
                fetchLatestBaileysVersion(),
                new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), 3000))
            ]);
            if (vRes?.version) {
                waVersion = vRes.version;
                console.log('>>> [WA-GATEWAY] Menggunakan Baileys Version (Live):', waVersion.join('.'));
            }
        } catch (ve) {
            console.log('>>> [WA-GATEWAY] Menggunakan versi internal Baileys bawaan library.');
        }

        const socketConfig = {
            logger,
            printQRInTerminal: true,
            auth: {
                creds: state.creds,
                keys: makeCacheableSignalKeyStore(state.keys, logger),
            },
            msgRetryCounterCache: retryCache,
            getMessage: async (key) => {
                const targetId = key?.id;
                const targetJid = key?.remoteJid;
                if (!targetId) return undefined;

                // 1. Cek dari makeInMemoryStore resmi Baileys
                try {
                    if (store && targetJid) {
                        const msg = await store.loadMessage(targetJid, targetId);
                        if (msg?.message) return msg.message;
                    }
                } catch (e) {}

                // 2. Cek dari persistent messageStore Map internal
                if (messageStore.has(targetId)) {
                    return messageStore.get(targetId);
                }
                if (targetJid && messageStore.has(`${targetJid}:${targetId}`)) {
                    return messageStore.get(`${targetJid}:${targetId}`);
                }

                // 3. Cek dari percakapan WhatsApp Web lokal
                if (targetJid) {
                    const phone = cleanPhoneNumber(targetJid.split('@')[0]);
                    if (conversations[phone]?.messages) {
                        const found = conversations[phone].messages.find(m => m.id === targetId);
                        if (found?.text) {
                            return { conversation: found.text };
                        }
                    }
                }

                // 4. Cek global di seluruh percakapan
                for (const conv of Object.values(conversations)) {
                    if (Array.isArray(conv.messages)) {
                        const found = conv.messages.find(m => m.id === targetId);
                        if (found?.text) {
                            return { conversation: found.text };
                        }
                    }
                }

                // 5. Kembalikan undefined (PENTING: Jangan return {} karena memicu corrupt frame 'Menunggu pesan ini')
                return undefined;
            },
            browser: Browsers.ubuntu('Chrome'),
            connectTimeoutMs: 60000,
            defaultQueryTimeoutMs: 60000,
            keepAliveIntervalMs: 25000,
            retryRequestDelayMs: 250,
            emitOwnEvents: false,
            syncFullHistory: false,
            markOnlineOnConnect: true,
            generateHighQualityLinkPreview: false,
            patchMessageBeforeSending: (message) => {
                ensurePreKeys().catch(() => {});
                const requiresPatch = !!(
                    message.buttonsMessage ||
                    message.templateMessage ||
                    message.listMessage
                );
                if (requiresPatch) {
                    message = {
                        viewOnceMessage: {
                            message: {
                                messageContextInfo: {
                                    deviceListMetadataVersion: 2,
                                    deviceListMetadata: {},
                                },
                                ...message,
                            },
                        },
                    };
                }
                return message;
            }
        };

        if (waVersion) {
            socketConfig.version = waVersion;
        }

        sock = makeWASocket(socketConfig);

        // Bind Store ke event socket Baileys
        if (store) {
            try {
                store.bind(sock.ev);
            } catch (e) {
                console.warn('>>> [WA-GATEWAY] store.bind warning:', e.message);
            }
        }

        sock.ev.on('creds.update', saveCreds);

        // ── INCOMING MESSAGE HANDLER ──
        sock.ev.on('messages.upsert', async (m) => {
            if (!m.messages || !Array.isArray(m.messages)) return;

            for (const msg of m.messages) {
                // Simpan ke messageStore untuk mekanisme retry WhatsApp (anti "Menunggu pesan ini...")
                if (msg.key?.id && msg.message) {
                    messageStore.set(msg.key.id, msg.message);
                    if (msg.key.remoteJid) {
                        messageStore.set(`${msg.key.remoteJid}:${msg.key.id}`, msg.message);
                    }
                    if (messageStore.size > 2000) {
                        const oldest = messageStore.keys().next().value;
                        messageStore.delete(oldest);
                    }
                    savePersistentMessages();
                }

                // Abaikan broadcast status
                if (msg.key?.remoteJid === 'status@broadcast') continue;

                // Process pesan masuk
                const senderPhone = getSenderPhone(msg);
                const senderName = getSenderName(msg);
                const text = extractMessageText(msg);
                const isGroup = (msg.key?.remoteJid || '').endsWith('@g.us');
                const timestamp = msg.messageTimestamp
                    ? new Date(Number(msg.messageTimestamp) * 1000).toISOString()
                    : new Date().toISOString();

                let msgType = 'text';
                const mContent = msg.message;
                if (mContent?.imageMessage) msgType = 'image';
                else if (mContent?.videoMessage) msgType = 'video';
                else if (mContent?.audioMessage) msgType = 'audio';
                else if (mContent?.documentMessage) msgType = 'document';
                else if (mContent?.stickerMessage) msgType = 'sticker';
                else if (mContent?.locationMessage) msgType = 'location';
                else if (mContent?.contactMessage || mContent?.contactsArrayMessage) msgType = 'contact';

                const msgData = {
                    message_id: msg.key?.id || '',
                    sender_phone: senderPhone,
                    sender_name: senderName,
                    text: text,
                    message_type: msgType,
                    is_group: isGroup,
                    group_jid: isGroup ? msg.key?.remoteJid : '',
                    group_name: '',
                    timestamp: timestamp,
                    raw_jid: msg.key?.remoteJid || '',
                    participant: msg.key?.participant || '',
                    from_me: !!msg.key?.fromMe
                };

                // Jika pesan dari kita sendiri yang dikirim dari HP lain, rekam sebagai pesan keluar
                if (msg.key?.fromMe) {
                    const recipientPhone = cleanPhoneNumber(msg.key?.remoteJid || '');
                    if (recipientPhone && !isGroup) {
                        recordOutgoingMessage(recipientPhone, text || `[${msgType}]`, msg.key?.id, msgType);
                        // Hanya pesan yang diketik admin di HP (kiriman gateway tidak lewat sini: emitOwnEvents false).
                        // Aplikasi perlu tahu supaya asisten AI tidak ikut menjawab.
                        if (m.type === 'notify') notifyWebhook(msgData).catch(() => {});
                    }
                    continue;
                }

                // Simpan pesan gambar grup terbaru agar bisa diunduh (mis. foto barcode SN untuk asisten AI).
                if (isGroup && mContent?.imageMessage && msg.key?.id) {
                    recentImages.set(msg.key.id, msg);
                    if (recentImages.size > 100) recentImages.delete(recentImages.keys().next().value);
                }

                // Push ke inbox buffer
                inboxMessages.unshift(msgData);
                if (inboxMessages.length > MAX_INBOX) {
                    inboxMessages.pop();
                }

                totalMessagesReceived++;

                console.log(`>>> [WA-GATEWAY] 📩 Pesan masuk dari +${senderPhone} (${senderName}): ${text.substring(0, 80) || '[media]'}`);

                // Rekam ke percakapan WhatsApp Web
                if (!isGroup) {
                    recordIncomingMessage(msgData);
                }

                // Forward ke grup teknisi
                if (!isGroup) {
                    forwardToGroup(msg).catch(() => {});
                }

                // Kirim ke PHP Webhook
                notifyWebhook(msgData).catch(() => {});
            }
        });

        sock.ev.on('messages.update', (updates) => {
            for (const u of updates) {
                const s = u.update?.status;
                const sMap = { 0: 'ERROR', 1: 'PENDING', 2: 'SERVER_ACK (Terkirim)', 3: 'DELIVERED (Diterima)', 4: 'READ (Dibaca)', 5: 'PLAYED' };
                if (s !== undefined) {
                    console.log(`>>> [WA-GATEWAY] Status Pesan ID [${u.key?.id}]: ${sMap[s] || s}`);
                }
            }
        });

        sock.ev.on('connection.update', async (update) => {
            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                currentQR = qr;
                connectionStatus = 'scan_qr';
                try {
                    qrDataUrl = await qrcode.toDataURL(qr, { margin: 2, scale: 7 });
                } catch (e) {
                    console.error('Error generating QR data URL:', e);
                }
                console.log('>>> [WA-GATEWAY] QR Code siap di-scan di panel web.');
            }

            if (connection === 'close') {
                const statusCode = lastDisconnect?.error?.output?.statusCode;
                console.log(`>>> [WA-GATEWAY] Koneksi terputus (Status Code: ${statusCode}).`);

                connectionStatus = 'disconnected';
                connectedUser = null;
                currentQR = null;
                qrDataUrl = null;

                destroySocket();

                const isLoggedOut = statusCode === DisconnectReason.loggedOut;
                const isBadSession = statusCode === 401 || statusCode === 403 || statusCode === 411 || statusCode === 440;
                // Jika koneksi putus saat belum pernah terhubung / pairing gagal / statusCode 428 berulang, bersihkan auth agar barcode muncul fresh
                const isUnauthenticatedFailure = !lastConnectedAt && !connectedUser && (statusCode === 428 || statusCode === 408 || reconnectAttempts >= 2);

                if (isLoggedOut || isBadSession || isUnauthenticatedFailure) {
                    console.log(`>>> [WA-GATEWAY] Sesi tidak valid / perlu barcode baru (Status: ${statusCode || 'unknown'}, Attempts: ${reconnectAttempts}). Membersihkan auth folder...`);
                    cleanAuthDir();
                    reconnectAttempts = 0;
                    setTimeout(() => {
                        initWhatsApp();
                    }, 1500);
                } else {
                    reconnectAttempts++;
                    const delayMs = Math.min(reconnectAttempts * 2000, 20000);
                    console.log(`>>> [WA-GATEWAY] Reconnecting dalam ${delayMs / 1000}s (Percobaan #${reconnectAttempts})...`);
                    setTimeout(() => {
                        initWhatsApp();
                    }, delayMs);
                }
            } else if (connection === 'open') {
                reconnectAttempts = 0;
                connectionStatus = 'connected';
                currentQR = null;
                qrDataUrl = null;
                lastConnectedAt = new Date().toISOString();

                const user = sock.user;
                connectedUser = {
                    id: user?.id?.split(':')[0] || user?.id || '',
                    name: user?.name || user?.notify || 'S.NET Admin'
                };
                console.log(`>>> [WA-GATEWAY] BERHASIL TERHUBUNG! Nomor: +${connectedUser.id} (${connectedUser.name})`);

                // Pastikan Pre-Keys siap dan ter-upload (cegah 'Menunggu pesan ini...')
                setTimeout(ensurePreKeys, 2500);

                // Fetch grup setelah soket stabil (delay 4s agar handshake tidak terganggu)
                setTimeout(() => fetchGroupList(true).catch(() => {}), 4000);
            } else if (connection === 'connecting') {
                if (!currentQR && !qrDataUrl) {
                    connectionStatus = 'connecting';
                }
            }
        });

    } catch (err) {
        console.error('>>> [WA-GATEWAY] Error inisialisasi Baileys:', err?.message || err);
        connectionStatus = 'disconnected';
        setTimeout(() => {
            initWhatsApp();
        }, 5000);
    } finally {
        isInitializing = false;
    }
}

let cachedGroups = [];
let isFetchingGroups = false;
let lastGroupFetchTime = 0;

async function fetchGroupList(force = false) {
    const now = Date.now();
    // Gunakan cache jika baru diambil kurang dari 60 detik lalu dan tidak dipaksa
    if (!force && cachedGroups.length > 0 && (now - lastGroupFetchTime) < 60000) {
        return cachedGroups;
    }

    if (isFetchingGroups) return cachedGroups;
    if (!sock || connectionStatus !== 'connected') return cachedGroups;

    isFetchingGroups = true;
    try {
        const fetchPromise = sock.groupFetchAllParticipating();
        const timeoutPromise = new Promise((_, reject) =>
            setTimeout(() => reject(new Error('Timeout query grup WhatsApp (7s)')), 7000)
        );

        const groups = await Promise.race([fetchPromise, timeoutPromise]);
        if (groups && typeof groups === 'object') {
            cachedGroups = Object.values(groups).map(g => ({
                jid: g.id,
                subject: g.subject || '(Tanpa Nama)',
                participants: Array.isArray(g.participants) ? g.participants.length : 0,
                creation: g.creation || 0
            }));
            lastGroupFetchTime = Date.now();
            console.log(`>>> [WA-GATEWAY] Ditemukan ${cachedGroups.length} grup WhatsApp.`);
        }
    } catch (e) {
        console.warn('>>> [WA-GATEWAY] Catatan query grup:', e?.message || e);
    } finally {
        isFetchingGroups = false;
    }
    return cachedGroups;
}

function cleanAuthDir() {
    try {
        if (fs.existsSync(AUTH_DIR)) {
            fs.rmSync(AUTH_DIR, { recursive: true, force: true });
        }
        if (fs.existsSync(STORE_FILE)) {
            try { fs.unlinkSync(STORE_FILE); } catch (_) {}
        }
        if (fs.existsSync(PERSISTENT_MSG_FILE)) {
            try { fs.unlinkSync(PERSISTENT_MSG_FILE); } catch (_) {}
        }
        fs.mkdirSync(AUTH_DIR, { recursive: true });
    } catch (e) {
        console.error('Error removing auth directory:', e);
    }
}

function formatJid(phone) {
    if (!phone) return '';
    const str = String(phone).trim();
    if (str.includes('@')) return str;

    const clean = cleanPhoneNumber(str);
    // 1. Cek dari percakapan lokal jika ada JID asli yang tersimpan (misal @lid)
    if (conversations[clean]?.jid) {
        return conversations[clean].jid;
    }
    if (conversations[str]?.jid) {
        return conversations[str].jid;
    }
    // 2. Deteksi LID WhatsApp (Linked Device ID biasanya 15 digit angka yang bukan diawali 62)
    if (clean.length >= 15 && !clean.startsWith('62')) {
        return clean + '@lid';
    }
    // 3. Nomor standar internasional / Indonesia
    return clean + '@s.whatsapp.net';
}

function cleanPhoneNumber(phone) {
    if (!phone) return '';
    // Jika ada JID lengkap, ambil bagian username sebelum @
    let p = String(phone).trim();
    if (p.includes('@')) {
        p = p.split('@')[0];
    }
    let clean = p.replace(/\D/g, '');
    if (clean.startsWith('08')) {
        clean = '62' + clean.slice(1);
    } else if (clean.startsWith('8')) {
        clean = '62' + clean;
    }
    return clean;
}

// ── REST API ENDPOINTS ──

/**
 * GET /api/status - Cek status koneksi WhatsApp
 */
app.get('/api/status', (req, res) => {
    let effectiveStatus = connectionStatus;
    if (connectionStatus !== 'connected' && qrDataUrl) {
        effectiveStatus = 'scan_qr';
    }

    res.json({
        status: effectiveStatus,
        user: connectedUser,
        has_qr: !!qrDataUrl,
        queue_size: sendQueue.size(),
        reconnect_attempts: reconnectAttempts,
        last_connected_at: lastConnectedAt,
        total_sent: totalMessagesSent,
        total_received: totalMessagesReceived,
        inbox_count: inboxMessages.length,
        chats_count: Object.keys(conversations).length,
        forward_enabled: gatewayConfig.forward_enabled,
        forward_group_jid: gatewayConfig.forward_group_jid,
        timestamp: new Date().toISOString()
    });
});

/**
 * Helper untuk menunggu QR Code siap dengan Promise
 */
function waitForQr(timeoutMs = 4000) {
    return new Promise((resolve) => {
        if (qrDataUrl) return resolve(qrDataUrl);
        const startTime = Date.now();
        const checkInterval = setInterval(() => {
            if (qrDataUrl) {
                clearInterval(checkInterval);
                resolve(qrDataUrl);
            } else if (Date.now() - startTime >= timeoutMs) {
                clearInterval(checkInterval);
                resolve(null);
            }
        }, 200);
    });
}

/**
 * GET /api/qr - Ambil gambar QR Code
 */
app.get('/api/qr', async (req, res) => {
    if (connectionStatus === 'connected') {
        return res.json({
            status: 'connected',
            message: 'WhatsApp sudah terhubung',
            user: connectedUser
        });
    }

    const force = req.query.force === '1' || req.query.reset === '1';
    if (force) {
        console.log('>>> [WA-GATEWAY] Permintaan Force Reset QR dari web panel.');
        destroySocket();
        cleanAuthDir();
        connectionStatus = 'connecting';
        connectedUser = null;
        currentQR = null;
        qrDataUrl = null;
        reconnectAttempts = 0;
        await initWhatsApp();
        const freshQr = await waitForQr(5000);
        return res.json({
            status: freshQr ? 'scan_qr' : 'connecting',
            qr: freshQr,
            raw_qr: currentQR,
            message: freshQr ? 'QR Code baru berhasil dibuat.' : 'Sedang membuat QR Code baru, silakan tunggu 2-3 detik...'
        });
    }

    // Jika QR sudah siap di memory
    if (qrDataUrl) {
        return res.json({
            status: 'scan_qr',
            qr: qrDataUrl,
            raw_qr: currentQR
        });
    }

    // Jika socket belum di-init
    if (!sock && !isInitializing) {
        initWhatsApp();
    }

    // Tunggu sebentar (maks 3.5 detik) agar response pertama sudah bisa langsung bawa QR
    const awaitedQr = await waitForQr(3500);
    if (awaitedQr) {
        return res.json({
            status: 'scan_qr',
            qr: awaitedQr,
            raw_qr: currentQR
        });
    }

    res.json({
        status: connectionStatus === 'scan_qr' ? 'scan_qr' : connectionStatus,
        message: 'QR Code sedang dibuat, silakan muat ulang dalam 2-3 detik...',
        qr: null
    });
});

/**
 * POST /api/pairing-code - Tautkan WhatsApp via Nomor HP (Pairing Code)
 */
app.post('/api/pairing-code', async (req, res) => {
    try {
        const { phone } = req.body;
        if (!phone) {
            return res.status(400).json({ success: false, message: 'Nomor WhatsApp wajib diisi.' });
        }

        if (connectionStatus === 'connected') {
            return res.json({
                success: true,
                status: 'connected',
                message: 'WhatsApp sudah terhubung dengan nomor: +' + (connectedUser?.id || '')
            });
        }

        const rawPhone = cleanPhoneNumber(phone);
        if (rawPhone.length < 10) {
            return res.status(400).json({ success: false, message: 'Format nomor telepon tidak valid (minimal 10 digit).' });
        }

        console.log(`>>> [WA-GATEWAY] Memproses permintaan Pairing Code untuk nomor: ${rawPhone}...`);

        // Jika creds sudah registered di folder tapi gateway belum connected (sesi desync/rusak), bersihkan dulu
        const credsPath = path.join(AUTH_DIR, 'creds.json');
        let needsClean = false;
        if (fs.existsSync(credsPath)) {
            try {
                const credsData = JSON.parse(fs.readFileSync(credsPath, 'utf8'));
                if (credsData && credsData.registered && connectionStatus !== 'connected') {
                    needsClean = true;
                }
            } catch (_) {
                needsClean = true;
            }
        }

        if (needsClean || !sock) {
            console.log('>>> [WA-GATEWAY] Inisialisasi socket baru yang bersih untuk Pairing Code...');
            destroySocket();
            cleanAuthDir();
            connectionStatus = 'connecting';
            await initWhatsApp();
        }

        // Tunggu hingga WebSocket Baileys siap dan Noise handshake selesai
        let isReady = false;
        for (let i = 0; i < 20; i++) {
            if (sock && sock.ws && sock.ws.readyState === 1) {
                isReady = true;
                break;
            }
            await new Promise(r => setTimeout(r, 400));
        }

        if (!isReady || !sock) {
            // Re-init paksa
            destroySocket();
            cleanAuthDir();
            await initWhatsApp();
            await new Promise(r => setTimeout(r, 2500));
        }

        // Berikan buffer 1.8 detik setelah WS ready agar noise protocol handshake selesai
        await new Promise(r => setTimeout(r, 1800));

        if (!sock || typeof sock.requestPairingCode !== 'function') {
            throw new Error('Soket WhatsApp belum siap. Silakan klik tombol Dapatkan Kode sekali lagi.');
        }

        let code = null;
        let lastErr = null;

        // Coba request pairing code dengan mekanisme retry jika terjadi transient connection drop
        for (let attempt = 1; attempt <= 2; attempt++) {
            try {
                console.log(`>>> [WA-GATEWAY] Meminta Pairing Code ke WhatsApp (Percobaan #${attempt}) untuk ${rawPhone}...`);
                code = await sock.requestPairingCode(rawPhone);
                if (code) break;
            } catch (err) {
                lastErr = err;
                console.warn(`>>> [WA-GATEWAY] Percobaan #${attempt} gagal:`, err?.message || err);
                if (attempt < 2) {
                    await new Promise(r => setTimeout(r, 2500));
                }
            }
        }

        if (!code) {
            throw lastErr || new Error('Gagal mendapatkan respon kode dari WhatsApp.');
        }

        // Format kode 8 digit menjadi 4-4 (Contoh: ABCD-EFGH) untuk kemudahan membaca di HP
        const formattedCode = code.length === 8 ? `${code.slice(0, 4)}-${code.slice(4)}` : code;
        console.log(`>>> [WA-GATEWAY] ✅ KODE PAIRING BERHASIL DIBUAT: ${formattedCode}`);

        res.json({
            success: true,
            code: formattedCode,
            raw_code: code,
            phone: rawPhone,
            message: 'Kode pairing berhasil dibuat. Masukkan kode ini di WhatsApp HP Anda.'
        });
    } catch (err) {
        console.error('>>> [WA-GATEWAY] Error requesting pairing code:', err?.message || err);
        res.status(500).json({
            success: false,
            message: 'Gagal membuat kode pairing: ' + (err?.message || String(err))
        });
    }
});

/**
 * POST /api/send - Kirim pesan teks atau gambar
 */
app.post('/api/send', async (req, res) => {
    const { phone, message, image_url, image_base64, quoted_id, quoted_participant, quoted_text } = req.body;

    if (!phone || (!message && !image_url && !image_base64)) {
        return res.status(400).json({
            success: false,
            message: 'Nomor telepon dan pesan/gambar wajib diisi.'
        });
    }

    if (connectionStatus !== 'connected' || !sock) {
        return res.status(503).json({
            success: false,
            message: 'WhatsApp belum terhubung atau sedang menghubungkan ulang. Silakan periksa status gateway.'
        });
    }

    try {
        const result = await sendQueue.enqueue(async () => {
            if (connectionStatus !== 'connected' || !sock) {
                throw new Error('Koneksi WhatsApp terputus saat giliran pengiriman antrean.');
            }

            const rawPhone = cleanPhoneNumber(phone);
            let targetJid = formatJid(phone);

            let registered = null; // null = tidak bisa dicek, tetap coba kirim
            // Grup dan ID samaran (@lid) bukan nomor telepon, jadi tidak dicek.
            if (targetJid.endsWith('@s.whatsapp.net')) {
                try {
                    const onWaResults = await sock.onWhatsApp(rawPhone);
                    const found = Array.isArray(onWaResults) ? onWaResults.find(r => r.exists) : undefined;
                    registered = Array.isArray(onWaResults) ? !!found : null;
                    if (found) targetJid = found.jid;
                } catch (checkErr) {
                    console.warn('>>> [WA-GATEWAY] Cek nomor gagal:', checkErr?.message || checkErr);
                }
            }
            if (registered === false) {
                throw new Error('Nomor tidak terdaftar di WhatsApp.');
            }

            console.log(`>>> [WA-GATEWAY] Mengirim pesan ke ${targetJid}...`);
            // Pastikan pre-keys server WhatsApp siap sebelum kirim
            ensurePreKeys().catch(() => {});
            let sentMessage = null;

            if (image_url) {
                sentMessage = await sock.sendMessage(targetJid, {
                    image: { url: image_url },
                    caption: message || ''
                });
            } else if (image_base64) {
                const cleanBase64 = image_base64.replace(/^data:image\/\w+;base64,/, '');
                const buffer = Buffer.from(cleanBase64, 'base64');
                sentMessage = await sock.sendMessage(targetJid, {
                    image: buffer,
                    caption: message || ''
                });
            } else {
                // Balas dengan mengutip pesan asal (mis. pertanyaan ke asisten AI di grup).
                const options = quoted_id ? { quoted: {
                    key: { remoteJid: targetJid, id: String(quoted_id), fromMe: false, ...(quoted_participant ? { participant: String(quoted_participant) } : {}) },
                    message: { conversation: String(quoted_text || '') }
                } } : undefined;
                sentMessage = await sock.sendMessage(targetJid, { text: message }, options);
            }
            stopTyping(targetJid);

            console.log(`>>> [WA-GATEWAY] Sukses terkirim! Msg ID: ${sentMessage?.key?.id}`);

            if (sentMessage?.key?.id && sentMessage?.message) {
                messageStore.set(sentMessage.key.id, sentMessage.message);
                messageStore.set(`${targetJid}:${sentMessage.key.id}`, sentMessage.message);
                savePersistentMessages();
            }

            totalMessagesSent++;
            recordOutgoingMessage(rawPhone, message || '[Gambar]', sentMessage?.key?.id, image_url ? 'image' : 'text');
            return sentMessage;
        });

        res.json({
            success: true,
            message: 'Pesan berhasil dikirim ke WhatsApp',
            message_id: result?.key?.id || null,
            remaining_queue: sendQueue.size()
        });
    } catch (err) {
        console.error('Error sending message:', err?.stack || err, err?.data ?? '');
        res.status(500).json({
            success: false,
            message: 'Gagal mengirim pesan: ' + (err?.message || String(err))
        });
    }
});

// ── Unduh gambar pesan grup (foto label/barcode ONT untuk asisten AI) ──
const recentImages = new Map();

// Pembaca QR & barcode (zxing-wasm, WASM dimuat dari file lokal — tanpa CDN). Dimuat saat pertama dipakai.
let zxingReader = null;
function barcodeReader() {
    if (!zxingReader) {
        const zx = require('zxing-wasm/reader');
        const wasm = fs.readFileSync(path.resolve(path.dirname(require.resolve('zxing-wasm/reader')), '../../reader/zxing_reader.wasm'));
        zx.prepareZXingModule({ overrides: { wasmBinary: wasm.buffer.slice(wasm.byteOffset, wasm.byteOffset + wasm.byteLength) }, fireImmediately: true });
        zxingReader = zx;
    }
    return zxingReader;
}

/** Baca semua QR/barcode di gambar (JPEG/PNG). Gagal baca = daftar kosong, bukan error. */
async function decodeCodes(buffer) {
    try {
        const res = await barcodeReader().readBarcodes(new Uint8Array(buffer), { formats: [], tryHarder: true, tryRotate: true, tryInvert: true, maxNumberOfSymbols: 8 });
        return [...new Map(res.filter(r => r.text).map(r => [r.text, { format: r.format, text: r.text }])).values()];
    } catch (e) {
        console.warn('>>> [WA-GATEWAY] Gagal membaca barcode:', e?.message || e);
        return [];
    }
}

/** POST /api/media - { message_id } → { mimetype, base64, codes: [{format, text}] } (maks 5 MB, hanya 100 gambar grup terakhir) */
app.post('/api/media', async (req, res) => {
    const msg = recentImages.get(String(req.body.message_id || ''));
    if (!msg) return res.status(404).json({ success: false, message: 'Gambar tidak ditemukan (sudah lama atau bukan gambar grup).' });
    try {
        const buffer = await Baileys.downloadMediaMessage(msg, 'buffer', {}, { reuploadRequest: sock?.updateMediaMessage });
        if (buffer.length > 5 * 1024 * 1024) return res.status(413).json({ success: false, message: 'Gambar terlalu besar (maks 5 MB).' });
        res.json({ success: true, mimetype: msg.message?.imageMessage?.mimetype || 'image/jpeg', base64: buffer.toString('base64'), codes: await decodeCodes(buffer) });
    } catch (e) {
        res.status(500).json({ success: false, message: 'Gagal mengunduh gambar: ' + (e?.message || String(e)) });
    }
});

// ── Indikator "sedang mengetik…" (dipakai asisten AI saat menyiapkan jawaban) ──
const typingTimers = new Map();

function stopTyping(jid) {
    const t = typingTimers.get(jid);
    if (!t) return;
    clearInterval(t.interval);
    clearTimeout(t.timeout);
    typingTimers.delete(jid);
    if (sock && connectionStatus === 'connected') sock.sendPresenceUpdate('paused', jid).catch(() => {});
}

/**
 * POST /api/typing - { phone|jid, state: 'composing'|'paused', seconds }
 * WhatsApp mematikan status mengetik sendiri setelah ±10 dtk, jadi dikirim ulang tiap 8 dtk
 * sampai pesan berikutnya ke chat itu terkirim, state 'paused', atau batas waktu (maks 180 dtk).
 */
app.post('/api/typing', async (req, res) => {
    const target = String(req.body.jid || req.body.phone || '');
    if (!target) return res.status(400).json({ success: false, message: 'jid/phone wajib diisi.' });
    if (connectionStatus !== 'connected' || !sock) return res.status(503).json({ success: false, message: 'WhatsApp belum terhubung.' });

    const jid = formatJid(target);
    stopTyping(jid);
    if (req.body.state === 'paused') return res.json({ success: true, state: 'paused' });

    const seconds = Math.min(Math.max(parseInt(req.body.seconds) || 90, 5), 180);
    const ping = () => sock.sendPresenceUpdate('composing', jid).catch(() => {});
    try {
        await sock.presenceSubscribe(jid).catch(() => {});
        await ping();
        typingTimers.set(jid, { interval: setInterval(ping, 8000), timeout: setTimeout(() => stopTyping(jid), seconds * 1000) });
        res.json({ success: true, state: 'composing', seconds });
    } catch (e) {
        res.status(500).json({ success: false, message: e?.message || String(e) });
    }
});

/**
 * GET /api/messages - Pesan masuk raw buffer
 */
app.get('/api/messages', (req, res) => {
    const limit = Math.min(parseInt(req.query.limit) || 50, 200);
    const offset = parseInt(req.query.offset) || 0;
    const filterPhone = req.query.phone || '';

    let filtered = inboxMessages;
    if (filterPhone) {
        filtered = inboxMessages.filter(m => m.sender_phone.includes(filterPhone));
    }

    const sliced = filtered.slice(offset, offset + limit);

    res.json({
        success: true,
        total: filtered.length,
        offset: offset,
        limit: limit,
        messages: sliced
    });
});

// ── WHATSAPP WEB CONVERSATION API (LIVE CHAT) ──

/**
 * GET /api/chats - Ambil daftar percakapan aktif (WhatsApp Web style)
 */
app.get('/api/chats', (req, res) => {
    const list = Object.values(conversations).map(c => ({
        phone: c.phone,
        name: c.name || ('+' + c.phone),
        unread_count: c.unread_count || 0,
        last_message: c.last_message || '',
        last_time: c.last_time || new Date().toISOString(),
        total_messages: c.messages ? c.messages.length : 0
    })).sort((a, b) => new Date(b.last_time || 0) - new Date(a.last_time || 0));

    res.json({
        success: true,
        status: connectionStatus,
        user: connectedUser,
        chats: list
    });
});

/**
 * GET /api/chat/:phone - Ambil riwayat percakapan dengan nomor tertentu
 */
app.get('/api/chat/:phone', (req, res) => {
    const rawPhone = cleanPhoneNumber(req.params.phone);
    const conv = conversations[rawPhone] || {
        phone: rawPhone,
        name: '+' + rawPhone,
        unread_count: 0,
        last_message: '',
        last_time: new Date().toISOString(),
        messages: []
    };

    res.json({
        success: true,
        phone: rawPhone,
        name: conv.name,
        unread_count: conv.unread_count || 0,
        messages: conv.messages || []
    });
});

/**
 * POST /api/chat/read - Tandai percakapan sebagai telah dibaca
 */
app.post('/api/chat/read', (req, res) => {
    const rawPhone = cleanPhoneNumber(req.body.phone || '');
    if (conversations[rawPhone]) {
        conversations[rawPhone].unread_count = 0;
        saveChatHistory();
    }
    res.json({ success: true });
});

/**
 * POST /api/chat/send - Kirim pesan langsung dari antarmuka WhatsApp Web
 */
app.post('/api/chat/send', async (req, res) => {
    const { phone, message } = req.body;
    if (!phone || !message) {
        return res.status(400).json({ success: false, message: 'Nomor dan pesan wajib diisi.' });
    }

    if (connectionStatus !== 'connected' || !sock) {
        return res.status(503).json({ success: false, message: 'WhatsApp belum terhubung.' });
    }

    try {
        const rawPhone = cleanPhoneNumber(phone);
        const result = await sendQueue.enqueue(async () => {
            const targetJid = formatJid(phone);
            console.log(`>>> [WA-GATEWAY] 📤 Mengirim pesan chat ke [${targetJid}] (input phone: ${phone})`);
            const sentMessage = await sock.sendMessage(targetJid, { text: message });

            if (sentMessage?.key?.id && sentMessage?.message) {
                messageStore.set(sentMessage.key.id, sentMessage.message);
                messageStore.set(`${targetJid}:${sentMessage.key.id}`, sentMessage.message);
                savePersistentMessages();
            }

            totalMessagesSent++;
            recordOutgoingMessage(rawPhone, message, sentMessage?.key?.id, 'text');
            return sentMessage;
        });

        res.json({
            success: true,
            message: 'Pesan berhasil dikirim.',
            message_id: result?.key?.id || null,
            data: {
                id: result?.key?.id || ('out_' + Date.now()),
                direction: 'out',
                text: message,
                type: 'text',
                timestamp: new Date().toISOString(),
                status: 'sent'
            }
        });
    } catch (err) {
        res.status(500).json({ success: false, message: 'Gagal mengirim: ' + (err?.message || String(err)) });
    }
});

/**
 * POST /api/reply - Balas pesan (kompatibilitas modal lama)
 */
app.post('/api/reply', async (req, res) => {
    const { phone, message } = req.body;

    if (!phone || !message) {
        return res.status(400).json({ success: false, message: 'Nomor dan pesan wajib diisi.' });
    }

    if (connectionStatus !== 'connected' || !sock) {
        return res.status(503).json({ success: false, message: 'WhatsApp belum terhubung.' });
    }

    try {
        const rawPhone = cleanPhoneNumber(phone);
        const result = await sendQueue.enqueue(async () => {
            const targetJid = formatJid(phone);
            console.log(`>>> [WA-GATEWAY] 📤 Mengirim balasan ke [${targetJid}] (input phone: ${phone})`);
            const sentMessage = await sock.sendMessage(targetJid, { text: message });

            if (sentMessage?.key?.id && sentMessage?.message) {
                messageStore.set(sentMessage.key.id, sentMessage.message);
                messageStore.set(`${targetJid}:${sentMessage.key.id}`, sentMessage.message);
                savePersistentMessages();
            }

            totalMessagesSent++;
            recordOutgoingMessage(rawPhone, message, sentMessage?.key?.id, 'text');
            return sentMessage;
        });

        res.json({
            success: true,
            message: 'Balasan berhasil dikirim.',
            message_id: result?.key?.id || null
        });
    } catch (err) {
        res.status(500).json({
            success: false,
            message: 'Gagal mengirim balasan: ' + (err?.message || String(err))
        });
    }
});

/**
 * GET /api/groups - Daftar Grup WhatsApp (Fast Cache Non-blocking)
 */
app.get('/api/groups', async (req, res) => {
    if (connectionStatus !== 'connected' || !sock) {
        return res.json({
            success: false,
            groups: cachedGroups,
            message: 'WhatsApp belum terhubung.',
            current_forward_jid: gatewayConfig.forward_group_jid
        });
    }

    // Jika sudah ada cache, kembalikan langsung agar respon instan (<50ms)
    // dan perbarui cache di latar belakang
    if (cachedGroups.length > 0) {
        fetchGroupList(true).catch(() => {});
        return res.json({
            success: true,
            groups: cachedGroups,
            current_forward_jid: gatewayConfig.forward_group_jid
        });
    }

    // Jika cache masih kosong, tunggu maksimal 5 detik
    try {
        const groups = await fetchGroupList(true);
        res.json({
            success: true,
            groups: groups,
            current_forward_jid: gatewayConfig.forward_group_jid
        });
    } catch (err) {
        res.json({
            success: true,
            groups: cachedGroups,
            current_forward_jid: gatewayConfig.forward_group_jid
        });
    }
});

/**
 * POST /api/config - Simpan konfigurasi gateway
 */
app.post('/api/config', (req, res) => {
    const { forward_group_jid, forward_enabled, webhook_url, webhook_enabled } = req.body;

    const updates = {};
    if (forward_group_jid !== undefined) updates.forward_group_jid = String(forward_group_jid);
    if (forward_enabled !== undefined) updates.forward_enabled = !!forward_enabled;
    if (webhook_url !== undefined) updates.webhook_url = String(webhook_url);
    if (webhook_enabled !== undefined) updates.webhook_enabled = !!webhook_enabled;

    saveGatewayConfig(updates);

    res.json({
        success: true,
        message: 'Konfigurasi gateway berhasil disimpan.',
        config: gatewayConfig
    });
});

/**
 * GET /api/config - Ambil konfigurasi gateway
 */
app.get('/api/config', (req, res) => {
    res.json({
        success: true,
        config: gatewayConfig
    });
});

/**
 * POST /api/logout - Putus koneksi dan bersihkan sesi untuk scan ulang
 */
app.post('/api/logout', async (req, res) => {
    try {
        if (sock) {
            await sock.logout().catch(() => {});
        }
        destroySocket();
        cleanAuthDir();
        connectionStatus = 'disconnected';
        connectedUser = null;
        currentQR = null;
        qrDataUrl = null;

        setTimeout(initWhatsApp, 1500);

        res.json({
            success: true,
            message: 'Koneksi WhatsApp berhasil diputus dan sesi dibersihkan. Silakan tautkan ulang.'
        });
    } catch (err) {
        res.status(500).json({
            success: false,
            message: 'Gagal logout: ' + (err?.message || String(err))
        });
    }
});

/**
 * POST /api/restart - Restart engine socket tanpa menghapus sesi
 */
app.post('/api/restart', (req, res) => {
    try {
        destroySocket();
        connectionStatus = 'connecting';
        setTimeout(initWhatsApp, 1000);
        res.json({ success: true, message: 'Engine WhatsApp sedang direstart...' });
    } catch (err) {
        res.status(500).json({ success: false, message: err?.message || String(err) });
    }
});

/**
 * POST /api/reset - Reset bersih sesi dan cache (Solusi tuntas desync "Menunggu pesan ini...")
 */
app.post('/api/reset', (req, res) => {
    try {
        destroySocket();
        cleanAuthDir();
        connectionStatus = 'disconnected';
        connectedUser = null;
        currentQR = null;
        qrDataUrl = null;
        setTimeout(initWhatsApp, 1000);
        res.json({ success: true, message: 'Sesi WhatsApp berhasil direset bersih. Silakan tautkan ulang dengan scan QR baru.' });
    } catch (err) {
        res.status(500).json({ success: false, message: err?.message || String(err) });
    }
});

/**
 * POST /api/chat/repair-session - Reset sesi enkripsi untuk kontak tertentu (Solusi "Menunggu pesan ini...")
 */
app.post('/api/chat/repair-session', (req, res) => {
    const { phone } = req.body;
    if (!phone) {
        return res.status(400).json({ success: false, message: 'Nomor telepon wajib diisi.' });
    }
    const result = repairSessionForContact(phone);
    res.json(result);
});

// Periodik sync Pre-Keys setiap 10 menit
setInterval(() => {
    if (connectionStatus === 'connected' && sock) {
        ensurePreKeys().catch(() => {});
    }
}, 10 * 60 * 1000);

// Start server
app.listen(PORT, '127.0.0.1', () => {
    console.log(`====================================================`);
    console.log(`  S.NET WHATSAPP WEB ENGINE (BAILEYS) v3 RUNNING`);
    console.log(`  Listening on: http://127.0.0.1:${PORT}`);
    console.log(`  Features: Send + Full WhatsApp Web + Group Forward`);
    console.log(`====================================================`);
    initWhatsApp();
});
