/**
 * One linked number: keeps it connected, sends its owner's queued messages one at a time with the
 * owner's pace and daily limit, and stops it as soon as WhatsApp signals a restriction.
 */
import { AuthStore } from './authstore.js'
import { log } from './log.js'
import { MediaMissing, Rejected, WhatsAppClient, buildContent } from './whatsapp.js'

const HOUR = 3600_000
const OTP_GAP = 3000
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))

const GONE = {
  401: ['disconnected', 'اتصال از طرف گوشی یا واتس‌اپ قطع شد — دوباره QR را اسکن کنید.'],
  403: ['error', 'واتس‌اپ این شماره را مسدود کرده است.'],
  411: ['error', 'واتس‌اپ این نشست را نپذیرفت — دوباره QR را اسکن کنید.'],
}

export class AccountRunner {
  /** @param worker { store, db, config, stopping, serviceOn } @param client an open client taken over from linking */
  constructor(worker, accountId, client = null) {
    this.worker = worker
    this.store = worker.store
    this.config = worker.config
    this.id = accountId
    this.client = client
    this.gone = null
    this.lastSend = 0
    this.gap = 0
    this.limits = { at: 0, value: null }
    this.stopped = false
  }

  handlers() {
    return {
      onQr: () => {},
      onPairing: () => {},
      onOpen: async () => {
        log.info(`account ${this.id}: connected`)
        await this.store.accountUpdate(this.id, { connected: 1, connected_at: this.store.now() })
      },
      onClosed: () => this.store.accountUpdate(this.id, { connected: 0 }),
      onGone: code => { this.gone = code ?? 0 },
      onReceipt: (waMessageId, status) => this.store.messageReached({ accountId: this.id, waMessageId }, status),
      getPayload: waMessageId => this.store.payload(this.id, waMessageId),
    }
  }

  /** @returns milliseconds before the number may be started again (0 = whenever it is wanted) */
  async run() {
    try {
      const account = await this.store.account(this.id)
      if (!account?.creds_enc) return 0
      this.userId = Number(account.user_id)
      if (this.client === null && !(await this.connect())) {
        await this.store.accountGone(this.id, 'error', 'نشست ذخیره‌شده خوانده نشد (کلید رمزنگاری تغییر کرده؟) — دوباره QR را اسکن کنید.', false)
        return 0
      }
      return await this.loop()
    } catch (error) {
      log.error(`account ${this.id}: stopped`, error)
      return 15_000
    } finally {
      this.client?.auth?.close()
      await this.client?.close()
      await this.store.accountUpdate(this.id, { connected: 0 }).catch(() => {})
    }
  }

  async connect() {
    const auth = new AuthStore(this.worker.db, this.config.key, this.id)
    if (!(await auth.load())) return false
    this.client = new WhatsAppClient(auth, this.config, this.handlers())
    await this.client.start()
    return true
  }

  async loop() {
    const startedAt = Date.now()
    while (!this.worker.stopping && !this.stopped) {
      const account = await this.store.account(this.id)
      if (!account?.creds_enc) return 0
      if (this.gone !== null) return this.ended(account)
      if (Number(account.logout_requested) === 1) {
        if (this.client.isOpen || Date.now() - startedAt > 30_000) return this.logout()
      } else {
        const limits = await this.ownerLimits()
        if (!this.worker.serviceOn || !limits.enabled) return 0
        if (account.status === 'limited') await this.store.clearExpiredLimit(this.id)
        else if (this.client.isOpen && await this.sendNext(limits)) continue
      }
      await sleep(this.config.pollMs)
    }
    return 0
  }

  async ownerLimits() {
    if (Date.now() - this.limits.at > 20_000) this.limits = { at: Date.now(), value: await this.store.userLimits(this.userId) }
    return this.limits.value
  }

  async ended(account) {
    const known = GONE[this.gone]
    if (known === undefined) {
      // 440: another connection uses this session. Both would keep closing each other, so leave it for a while.
      log.warn(`account ${this.id}: closed by WhatsApp (${this.gone}), trying again in 5 minutes`)
      return 300_000
    }
    log.warn(`account ${this.id}: session ended by WhatsApp (${this.gone})`)
    this.client.auth?.close()
    await this.store.accountGone(this.id, known[0], known[1], Number(account.logout_requested) === 1)
    return 0
  }

  async logout() {
    const reached = this.client.isOpen
    this.client.auth?.close()
    if (reached) await this.client.logout().catch(error => log.warn(`account ${this.id}: logout failed (${error.message})`))
    await this.store.accountGone(this.id, 'disconnected',
      reached ? null : 'اتصال برقرار نبود؛ این دستگاه را از «دستگاه‌های متصل» در واتس‌اپ گوشی هم حذف کنید.', true)
    log.info(`account ${this.id}: logged out`)
    return 0
  }

  /** @returns whether a message was taken from the queue */
  async sendNext(limits) {
    // An OTP waits only a short fixed gap, anything else the owner's interval plus some randomness.
    const since = Date.now() - this.lastSend
    if (since < OTP_GAP) return false
    if (since < this.gap && !(await this.store.hasQueuedOtp(this.id, this.userId))) return false
    if (await this.store.sentToday(this.id) >= limits.dailySend) return false
    const message = await this.store.claimMessage(this.id, this.userId)
    if (message === null) return false
    this.lastSend = Date.now()
    this.gap = limits.interval * 1000 * (1 + Math.random() * 0.3)
    await this.deliver(message)
    return true
  }

  async deliver(message) {
    const { id, phone } = message
    let handedOver = false
    try {
      const content = await buildContent(message, this.config.mediaDir)
      const jid = await this.store.knownAddress(this.id, phone) ?? await this.client.resolve(phone)
      if (jid === null) return await this.store.messageFailed(id, 'not_on_whatsapp')
      const waMessageId = this.client.newMessageId()
      await this.store.messageAddressed(id, jid, waMessageId)
      handedOver = true
      const { accepted, payload } = await this.client.send(jid, content, waMessageId)
      await this.store.savePayload(id, payload)
      await this.store.countSent(this.id)
      if (accepted) {
        await this.store.messageReached({ id }, 'sent')
        log.info(`account ${this.id}: message ${id} sent`)
      } else {
        // Left in 'sending': a receipt still completes it, otherwise the panel fails it as interrupted.
        log.warn(`account ${this.id}: message ${id} was not confirmed by WhatsApp in time`)
      }
    } catch (error) {
      await this.failed(message, error, handedOver)
    }
  }

  async failed(message, error, handedOver) {
    const { id } = message
    if (error instanceof MediaMissing) return this.store.messageFailed(id, 'media_missing')
    if (error instanceof Rejected) {
      if (error.code === '463') {
        const until = await this.client.restrictedUntil().catch(() => null)
        await this.store.messageFailed(id, 'account_limited')
        return this.pause(until ?? new Date(Date.now() + HOUR / 4), 'واتس‌اپ شروع گفتگوی جدید را برای این شماره موقتاً محدود کرده است.')
      }
      await this.store.messageFailed(id, error.code === '429' ? 'rate_limited' : 'rejected', error.message)
      if (error.code === '429') await this.pause(new Date(Date.now() + HOUR), 'واتس‌اپ به‌خاطر تعداد زیاد درخواست، توقف موقت خواست.')
      return
    }
    const status = error?.output?.statusCode ?? error?.data
    if (status === 429 && !handedOver) {
      await this.store.messageRequeue(id, 'rate limited')
      return this.pause(new Date(Date.now() + HOUR), 'واتس‌اپ به‌خاطر تعداد زیاد درخواست، توقف موقت خواست.')
    }
    log.warn(`account ${this.id}: message ${id} failed (${error?.message ?? error})`)
    if (handedOver) {
      // It may have left before the error, and sending it again could deliver it twice.
      return this.store.messageFailed(id, 'interrupted', String(error?.message ?? error))
    }
    return message.attempts < 3 ? this.store.messageRequeue(id, String(error?.message ?? error)) : this.store.messageFailed(id, 'error', String(error?.message ?? error))
  }

  async pause(until, reason) {
    log.warn(`account ${this.id}: paused until ${this.store.at(until)}`)
    await this.store.limitAccount(this.id, until, reason)
  }
}
