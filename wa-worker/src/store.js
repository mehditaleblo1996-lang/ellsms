/**
 * Every SQL statement the worker runs against the ellsms_wa_* tables
 * (db/migrations/2027_01_10_whatsapp_service.sql), apart from the session itself (authstore.js). The
 * panel (app/WhatsApp.php) owns money and webhooks; the worker only moves rows between states and keeps
 * the per-number counters.
 */
import { seal, unseal } from './crypto.js'

const LIVE_CAMPAIGN = "c.status IN ('queued','running')"
const RANK = { sending: 0, sent: 1, delivered: 2, read: 3 }

export class Store {
  constructor(db, config) {
    this.db = db
    this.key = config.key
    this.payloadHours = config.payloadHours
    this.clock = new Intl.DateTimeFormat('sv-SE', {
      timeZone: config.timezone, year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    })
  }

  // ---- time: 'YYYY-MM-DD HH:MM:SS' in the app's zone, like the panel writes it ----
  at(date) {
    return this.clock.format(date).replace(',', '')
  }

  now(deltaSeconds = 0) {
    return this.at(new Date(Date.now() + deltaSeconds * 1000))
  }

  // ---- settings and limits (same rules as wa_user_config() on the panel side) ----
  async setting(name, fallback) {
    const row = await this.db.one('SELECT svalue FROM ellsms_settings WHERE skey = ?', [name])
    return row?.svalue === null || row?.svalue === undefined || row.svalue === '' ? fallback : String(row.svalue)
  }

  async settingInt(name, fallback) {
    const value = await this.setting(name, '')
    return /^\d+$/.test(value) ? Number(value) : fallback
  }

  async serviceEnabled() {
    return (await this.setting('wa_enabled', '0')) === '1'
  }

  async userLimits(userId) {
    const row = await this.db.one('SELECT * FROM ellsms_wa_user_settings WHERE user_id = ?', [userId])
    const meta = await this.db.one('SELECT is_admin FROM ellsms_meta WHERE user_id = ?', [userId])
    const admin = Number(meta?.is_admin ?? 0) === 1
    const maxAccounts = row?.max_accounts ?? await this.settingInt('wa_default_max_accounts', 1)
    return {
      enabled: admin || Number(row?.enabled ?? 0) === 1,
      maxAccounts: admin ? Math.max(10, maxAccounts) : maxAccounts,
      dailySend: row?.daily_send_limit ?? await this.settingInt('wa_default_daily_send', 50),
      interval: Math.max(3, row?.min_interval_seconds ?? await this.settingInt('wa_default_interval', 15)),
    }
  }

  async heartbeat(version, connected, note) {
    await this.db.run(
      `INSERT INTO ellsms_wa_worker_status (id, last_seen_at, crypto_ready, version, connected_accounts, note) VALUES (1,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE last_seen_at = VALUES(last_seen_at), crypto_ready = VALUES(crypto_ready), version = VALUES(version),
         connected_accounts = VALUES(connected_accounts), note = VALUES(note)`,
      [this.now(), this.key ? 1 : 0, version, connected, note?.slice(0, 255) ?? null])
  }

  /** After a restart no connection exists and no linking attempt can go on. */
  async resetAfterRestart() {
    await this.db.run('UPDATE ellsms_wa_accounts SET connected = 0 WHERE connected = 1')
    await this.db.run("UPDATE ellsms_wa_link_requests SET state = 'failed', qr = NULL, error_code = 'interrupted', error = ?, updated_at = ? WHERE state IN ('qr','pairing')",
      ['سرویس واتس‌اپ دوباره راه‌اندازی شد؛ از ابتدا شروع کنید.', this.now()])
  }

  // ---- linking ----
  async newLinks() {
    return this.db.all("SELECT id, user_id FROM ellsms_wa_link_requests WHERE state = 'requested' AND expires_at > ? ORDER BY id LIMIT 10", [this.now()])
  }

  async linkOpen(id) {
    return await this.db.one("SELECT id FROM ellsms_wa_link_requests WHERE id = ? AND state IN ('requested','qr','pairing') AND expires_at > ?", [id, this.now()]) !== null
  }

  /** Moves a linking attempt that is still open. @returns false once it was cancelled or has expired */
  async linkUpdate(id, state, fields = {}) {
    const set = { qr: null, ...fields, state, updated_at: this.now() }
    return await this.db.run("UPDATE ellsms_wa_link_requests SET ? WHERE id = ? AND state IN ('requested','qr','pairing')", [set, id]) === 1
  }

  async connectedCount(userId, exceptPhone) {
    const row = await this.db.one("SELECT COUNT(*) AS n FROM ellsms_wa_accounts WHERE user_id = ? AND phone <> ? AND status IN ('active','limited') AND logout_requested = 0", [userId, exceptPhone])
    return Number(row.n)
  }

  async accountByPhone(userId, phone) {
    return this.db.one('SELECT * FROM ellsms_wa_accounts WHERE user_id = ? AND phone = ?', [userId, phone])
  }

  async accountLinked(userId, phone, name) {
    const now = this.now()
    await this.db.run(
      `INSERT INTO ellsms_wa_accounts (user_id, phone, display_name, status, connected, connected_at, created_at, updated_at) VALUES (?,?,?,'active',1,?,?,?)
       ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), status = 'active', connected = 1, connected_at = VALUES(connected_at), limited_until = NULL,
         last_error = NULL, logout_requested = 0, loss_notified = 0, disconnected_at = NULL, updated_at = VALUES(updated_at)`,
      [userId, phone, name?.slice(0, 190) || null, now, now, now])
    return Number((await this.accountByPhone(userId, phone)).id)
  }

  // ---- accounts ----
  async account(id) {
    return this.db.one('SELECT * FROM ellsms_wa_accounts WHERE id = ?', [id])
  }

  async accountUpdate(id, fields) {
    await this.db.run('UPDATE ellsms_wa_accounts SET ? WHERE id = ?', [{ ...fields, updated_at: this.now() }, id])
  }

  /**
   * Numbers that should be connected: every linked number of an enabled customer while the service is on
   * (an OTP must not wait for a connection, and WhatsApp drops devices that stay away), plus the ones to log out.
   */
  async accountsToRun(serviceOn) {
    const rows = await this.db.all(
      `SELECT a.id FROM ellsms_wa_accounts a
         LEFT JOIN ellsms_wa_user_settings s ON s.user_id = a.user_id
         LEFT JOIN ellsms_meta m ON m.user_id = a.user_id
       WHERE a.creds_enc IS NOT NULL AND (a.logout_requested = 1
          OR (? = 1 AND a.status IN ('active','limited') AND (s.enabled = 1 OR m.is_admin = 1)))
       ORDER BY a.last_action_at DESC, a.id`, [serviceOn ? 1 : 0])
    return rows.map(r => Number(r.id))
  }

  async sentToday(id) {
    const today = this.now().slice(0, 10)
    await this.db.run('UPDATE ellsms_wa_accounts SET counter_date = ?, sent_today = 0 WHERE id = ? AND (counter_date IS NULL OR counter_date <> ?)', [today, id, today])
    return Number((await this.db.one('SELECT sent_today FROM ellsms_wa_accounts WHERE id = ?', [id]))?.sent_today ?? 0)
  }

  async countSent(id) {
    await this.db.run('UPDATE ellsms_wa_accounts SET sent_today = sent_today + 1, last_action_at = ? WHERE id = ?', [this.now(), id])
  }

  async limitAccount(id, until, reason) {
    await this.accountUpdate(id, { status: 'limited', limited_until: this.at(until), last_error: reason.slice(0, 500) })
  }

  async clearExpiredLimit(id) {
    return await this.db.run("UPDATE ellsms_wa_accounts SET status = 'active', limited_until = NULL, last_error = NULL WHERE id = ? AND status = 'limited' AND (limited_until IS NULL OR limited_until <= ?)", [id, this.now()]) === 1
  }

  /** The session is over: wipe it. `asked` = the customer or an admin requested it, so nobody needs a notice. */
  async accountGone(id, status, reason, asked) {
    await this.accountUpdate(id, {
      status, creds_enc: null, connected: 0, logout_requested: 0, last_error: reason?.slice(0, 500) ?? null,
      loss_notified: asked ? 1 : 0, disconnected_at: this.now(),
    })
    await this.db.run('DELETE FROM ellsms_wa_auth_keys WHERE account_id = ?', [id])
  }

  // ---- messages ----
  async claimMessage(accountId, userId) {
    const row = await this.db.one(
      `SELECT m.id, m.phone, m.campaign_id, m.attempts, c.kind, c.content, c.media_path, c.media_kind, c.media_name
         FROM ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id
        WHERE m.user_id = ? AND m.status = 'queued' AND ${LIVE_CAMPAIGN} AND (c.account_id IS NULL OR c.account_id = ?)
        ORDER BY (c.kind = 'otp') DESC, m.id LIMIT 1`, [userId, accountId])
    if (!row) return null
    const now = this.now()
    const claimed = await this.db.run(
      "UPDATE ellsms_wa_messages SET status = 'sending', account_id = ?, claimed_at = ?, attempts = attempts + 1, updated_at = ? WHERE id = ? AND status = 'queued'",
      [accountId, now, now, row.id])
    if (claimed !== 1) return null
    await this.db.run("UPDATE ellsms_wa_campaigns SET status = 'running' WHERE id = ? AND status = 'queued'", [row.campaign_id])
    return { ...row, attempts: Number(row.attempts) + 1 }
  }

  async hasQueuedOtp(accountId, userId) {
    return await this.db.one(
      `SELECT 1 AS x FROM ellsms_wa_messages m JOIN ellsms_wa_campaigns c ON c.id = m.campaign_id
        WHERE m.user_id = ? AND m.status = 'queued' AND c.kind = 'otp' AND ${LIVE_CAMPAIGN} AND (c.account_id IS NULL OR c.account_id = ?) LIMIT 1`,
      [userId, accountId]) !== null
  }

  /** The WhatsApp address this number already received a message at, so it is not looked up again. */
  async knownAddress(accountId, phone) {
    const row = await this.db.one(
      "SELECT wa_jid FROM ellsms_wa_messages WHERE account_id = ? AND phone = ? AND wa_jid IS NOT NULL AND status IN ('delivered','read') ORDER BY id DESC LIMIT 1", [accountId, phone])
    return row?.wa_jid ?? null
  }

  /** Written before the send, so that a receipt arriving first still finds its message. */
  async messageAddressed(id, jid, waMessageId) {
    await this.db.run('UPDATE ellsms_wa_messages SET wa_jid = ?, wa_message_id = ? WHERE id = ?', [jid, waMessageId, id])
  }

  /** Raises a message to sent / delivered / read; it never goes back, and a failed or cancelled one stays as it is. */
  async messageReached(where, status) {
    const lower = Object.keys(RANK).filter(s => RANK[s] < RANK[status])
    const now = this.now()
    const [condition, params] = 'id' in where ? ['id = ?', [where.id]] : ['account_id = ? AND wa_message_id = ?', [where.accountId, where.waMessageId]]
    return await this.db.run(
      `UPDATE ellsms_wa_messages SET status = ?, sent_at = COALESCE(sent_at, ?), delivered_at = IF(?, COALESCE(delivered_at, ?), delivered_at),
         read_at = IF(?, ?, read_at), error_code = NULL, error = NULL, updated_at = ? WHERE ${condition} AND status IN (?)`,
      [status, now, RANK[status] >= 2, now, status === 'read', now, now, ...params, lower]) === 1
  }

  async messageFailed(id, code, error = null) {
    await this.db.run("UPDATE ellsms_wa_messages SET status = 'failed', error_code = ?, error = ?, updated_at = ? WHERE id = ? AND status = 'sending'",
      [code, error?.slice(0, 500) ?? null, this.now(), id])
  }

  async messageRequeue(id, error = null) {
    await this.db.run("UPDATE ellsms_wa_messages SET status = 'queued', account_id = NULL, claimed_at = NULL, error = ?, updated_at = ? WHERE id = ? AND status = 'sending'",
      [error?.slice(0, 500) ?? null, this.now(), id])
  }

  // ---- what was sent, for a recipient's device that could not read it and asks again ----
  async savePayload(id, bytes) {
    await this.db.run('UPDATE ellsms_wa_messages SET payload_enc = ? WHERE id = ?', [seal(this.key, bytes), id])
  }

  async payload(accountId, waMessageId) {
    const row = await this.db.one('SELECT payload_enc FROM ellsms_wa_messages WHERE account_id = ? AND wa_message_id = ?', [accountId, waMessageId])
    return row ? unseal(this.key, row.payload_enc) : null
  }

  async prunePayloads() {
    return this.db.run('UPDATE ellsms_wa_messages SET payload_enc = NULL WHERE sent_at < ? AND sent_at > ? AND payload_enc IS NOT NULL',
      [this.now(-this.payloadHours * 3600), this.now(-30 * 86400)])
  }
}
