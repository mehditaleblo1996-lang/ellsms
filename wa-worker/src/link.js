/** Linking a number: shows WhatsApp's QR codes through the request row and turns the scanned one into an account. */
import { AuthStore } from './authstore.js'
import { log } from './log.js'
import { WhatsAppClient } from './whatsapp.js'

export class Link {
  /** @param worker { store, db, config, adopt(accountId, client), release(accountId) } */
  constructor(worker, request, createClient = (auth, config, handlers) => new WhatsAppClient(auth, config, handlers)) {
    this.worker = worker
    this.store = worker.store
    this.id = Number(request.id)
    this.userId = Number(request.user_id)
    this.createClient = createClient
    this.done = false
  }

  async start() {
    this.auth = new AuthStore(this.worker.db, this.worker.config.key)
    await this.auth.load()
    this.client = this.createClient(this.auth, this.worker.config, {
      onQr: qr => this.move('qr', { qr }),
      onPairing: () => this.move('pairing'),
      onOpen: me => this.opened(me).catch(async error => {
        log.error(`link ${this.id}`, error)
        await this.fail('error', 'خطای داخلی هنگام ثبت شماره؛ دوباره تلاش کنید.')
      }),
      onClosed: () => {},
      onGone: code => this.fail('qr_timeout', code === 408 || code === undefined
        ? 'کد QR اسکن نشد و مهلت آن تمام شد؛ دوباره شروع کنید.'
        : `واتس‌اپ اتصال را نپذیرفت (${code})؛ چند دقیقه‌ی دیگر دوباره تلاش کنید.`),
      onReceipt: () => {},
      getPayload: async () => null,
    })
    await this.client.start()
  }

  async move(state, fields) {
    if (!this.done && !(await this.store.linkUpdate(this.id, state, fields))) await this.stop()
  }

  async fail(code, message) {
    if (this.done) return
    await this.store.linkUpdate(this.id, 'failed', { error_code: code, error: message })
    await this.stop()
  }

  /** Cancelled, expired or failed: nothing of it is kept, and a number that was just linked is unlinked again. */
  async stop() {
    if (this.done) return
    this.done = true
    if (this.client?.isOpen) await this.client.logout().catch(() => {})
    await this.client?.close()
  }

  async opened({ phone, name }) {
    if (this.done) return
    if (!(await this.store.linkOpen(this.id))) return this.stop()
    const limits = await this.store.userLimits(this.userId)
    if (await this.store.connectedCount(this.userId, phone) >= limits.maxAccounts) {
      return this.fail('max_accounts', 'به سقف تعداد شماره‌ی مجاز رسیده‌اید.')
    }
    // Linked again: the old session is closed first, on WhatsApp's side too.
    const existing = await this.store.accountByPhone(this.userId, phone)
    if (existing) await this.worker.release(Number(existing.id))
    const accountId = await this.store.accountLinked(this.userId, phone, name)
    await this.auth.attach(accountId)
    this.done = true
    this.worker.adopt(accountId, this.client)
    await this.store.linkUpdate(this.id, 'done', { account_id: accountId })
    log.info(`link ${this.id}: account ${accountId} connected`)
  }
}
