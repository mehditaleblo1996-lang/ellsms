/**
 * One connection to WhatsApp (Baileys), reduced to what the worker needs. Baileys reconnects by itself
 * after network problems; onGone fires only when that cannot help.
 */
import { stat } from 'node:fs/promises'
import path from 'node:path'
import makeWASocket, {
  DisconnectReason, fetchLatestWaWebVersion, generateMessageIDV2, isJidBroadcast, isJidGroup, isJidNewsletter,
  jidNormalizedUser, makeCacheableSignalKeyStore, proto,
} from 'baileys'
import { HttpsProxyAgent } from 'https-proxy-agent'
import { libraryLogger, log } from './log.js'

const MIME = {
  jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif',
  pdf: 'application/pdf', zip: 'application/zip', rar: 'application/vnd.rar', txt: 'text/plain', csv: 'text/csv',
  doc: 'application/msword', docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  xls: 'application/vnd.ms-excel', xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  ppt: 'application/vnd.ms-powerpoint', pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  mp3: 'audio/mpeg', mp4: 'video/mp4', ogg: 'audio/ogg',
}

/** WhatsApp refused a message; `code` is its error number. */
export class Rejected extends Error {
  constructor(code) {
    super(`WhatsApp rejected the message (${code})`)
    this.code = String(code)
  }
}

export class MediaMissing extends Error {}

/** The WhatsApp Web version to present: WhatsApp turns away clients that are too old. Asked at most twice a day. */
let version = { value: undefined, at: 0 }
async function currentVersion(agent) {
  if (Date.now() - version.at > 12 * 3600_000) {
    const latest = await fetchLatestWaWebVersion(agent ? { agent } : {})
    if (!latest.isLatest) log.warn('could not read the current WhatsApp Web version; using the library default')
    version = { value: latest.isLatest ? latest.version : undefined, at: Date.now() }
  }
  return version.value
}

/** Builds the message for one queue row. Throws MediaMissing when its file is gone or outside the media folder. */
export async function buildContent(message, mediaDir) {
  const text = message.content || ''
  if (!message.media_path) return { text, linkPreview: null }
  const root = path.resolve(mediaDir)
  const file = path.resolve(root, message.media_path)
  if (!file.startsWith(root + path.sep) || !(await stat(file).catch(() => null))?.isFile()) throw new MediaMissing(message.media_path)
  const extension = path.extname(file).slice(1).toLowerCase()
  const caption = text ? { caption: text } : {}
  // A webp picture is a sticker to WhatsApp, so it goes as a file.
  if (message.media_kind === 'photo' && extension !== 'webp') {
    return { image: { url: file }, mimetype: MIME[extension], ...caption }
  }
  return { document: { url: file }, mimetype: MIME[extension] ?? 'application/octet-stream', fileName: message.media_name || path.basename(file), ...caption }
}

export class WhatsAppClient {
  /**
   * @param auth AuthStore, loaded
   * @param handlers { onQr(text), onPairing(), onOpen({phone, name}), onClosed(), onGone(code), onReceipt(waMessageId, status), getPayload(waMessageId) }
   */
  constructor(auth, config, handlers) {
    this.auth = auth
    this.config = config
    this.handlers = handlers
    this.isOpen = false
    this.ended = false
    this.acks = new Map()
  }

  async start() {
    const agent = this.config.proxy ? new HttpsProxyAgent(this.config.proxy) : undefined
    const webVersion = await currentVersion(agent)
    if (this.ended) return
    const logger = libraryLogger('baileys')
    const sock = makeWASocket({
      auth: { creds: this.auth.creds, keys: makeCacheableSignalKeyStore(this.auth.keys, logger) },
      autoConnect: false,
      logger,
      browser: [this.config.deviceName, 'Chrome', '1.0.0'],
      // Stay "offline", so the customer's own phone keeps getting its notifications.
      markOnlineOnConnect: false,
      // Only the short initial sync: it carries the address book mapping that sending depends on. Chats in
      // it are decoded in memory and stored nowhere.
      syncFullHistory: false,
      shouldIgnoreJid: jid => !!(isJidGroup(jid) || isJidBroadcast(jid) || isJidNewsletter(jid)),
      getMessage: async key => {
        if (!key.fromMe || !key.id) return undefined
        const bytes = await this.handlers.getPayload(key.id)
        return bytes ? proto.Message.decode(bytes) : undefined
      },
      ...(webVersion ? { version: webVersion } : {}),
      ...(agent ? { agent, fetchAgent: agent, options: { agent } } : {}),
    })
    this.sock = sock
    const handle = work => value => Promise.resolve(work(value)).catch(error => log.error('WhatsApp event failed', error))
    sock.ev.on('creds.update', handle(() => this.auth.saveCreds()))
    sock.ev.on('connection.update', handle(update => this.#connection(update)))
    sock.ev.on('messages.update', handle(async updates => {
      for (const { key, update } of updates) {
        if (!key.fromMe || !key.id || !update.status) continue
        if (update.status >= proto.WebMessageInfo.Status.READ) await this.handlers.onReceipt(key.id, 'read')
        else if (update.status === proto.WebMessageInfo.Status.DELIVERY_ACK) await this.handlers.onReceipt(key.id, 'delivered')
      }
    }))
    // Baileys reports only refusals of a direct message; the server's plain "accepted" is read here.
    sock.ws.on('CB:ack,class:message', node => this.acks.get(node.attrs.id)?.(node.attrs.error))
    sock.connect().catch(() => {}) // the outcome arrives through connection.update
  }

  async #connection(update) {
    if (this.ended) return
    if (update.qr) await this.handlers.onQr(update.qr)
    if (update.isNewLogin) await this.handlers.onPairing()
    if (update.connection === 'open') {
      this.isOpen = true
      await this.handlers.onOpen({ phone: jidNormalizedUser(this.sock.user.id).split('@')[0], name: this.sock.user.name || this.sock.user.verifiedName || null })
    }
    if (update.connection === 'close') {
      this.isOpen = false
      const code = update.lastDisconnect?.error?.output?.statusCode
      const paired = !!this.auth.creds.me?.id
      const final = [DisconnectReason.loggedOut, DisconnectReason.forbidden, DisconnectReason.multideviceMismatch, DisconnectReason.connectionReplaced].includes(code)
      if (final || (!paired && code !== DisconnectReason.restartRequired)) await this.handlers.onGone(code)
      else await this.handlers.onClosed()
    }
  }

  /** The WhatsApp address of a phone number, or null when it has no WhatsApp. */
  async resolve(phone) {
    const found = await this.sock.onWhatsApp(phone)
    if (!Array.isArray(found)) throw new Error('number lookup returned nothing')
    return found.find(r => r.exists)?.jid ?? null
  }

  newMessageId() {
    return generateMessageIDV2(this.sock.user?.id)
  }

  /**
   * Sends one message and waits for WhatsApp to accept it. @returns {accepted, payload}: accepted is false
   * when no answer came in time (it may still go through). Throws Rejected when WhatsApp refused it.
   */
  async send(jid, content, messageId) {
    let timer
    const ack = new Promise(resolve => {
      timer = setTimeout(() => resolve({ timeout: true }), this.config.ackTimeoutMs)
      this.acks.set(messageId, error => resolve({ error }))
    })
    try {
      const full = await this.sock.sendMessage(jid, content, { messageId })
      const answer = await ack
      if (answer.error) throw new Rejected(answer.error)
      return { accepted: !answer.timeout, payload: Buffer.from(proto.Message.encode(full.message).finish()) }
    } finally {
      clearTimeout(timer)
      this.acks.delete(messageId)
    }
  }

  /** Until when WhatsApp stops this number from starting new chats, or null when it does not. */
  async restrictedUntil() {
    const lock = await this.sock.fetchAccountReachoutTimelock()
    return lock.isActive ? lock.timeEnforcementEnds ?? new Date(Date.now() + 24 * 3600_000) : null
  }

  /** Removes this device from the customer's WhatsApp, then closes. */
  async logout() {
    this.ended = true
    await this.sock.logout()
    // logout() returns once the request is written; closing at once could cut it off.
    await new Promise(resolve => setTimeout(resolve, 1500))
    await this.close()
  }

  async close() {
    this.ended = true
    this.isOpen = false
    await this.sock?.destroy().catch(() => {})
  }
}
