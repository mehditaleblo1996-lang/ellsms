/**
 * A number's WhatsApp session in MySQL: the credentials in ellsms_wa_accounts.creds_enc and one row per
 * Signal key in ellsms_wa_auth_keys, all encrypted. While a number is being linked there is no account
 * yet, so the session lives in memory until attach().
 */
import { BufferJSON, initAuthCreds, proto } from 'baileys'
import { seal, unseal } from './crypto.js'

// Secrets of every message seen, for poll votes and similar add-ons. This service uses none of them,
// and keeping them would grow the table with each message the customer receives.
const DISCARDED = 'message-secret'

export class AuthStore {
  constructor(db, key, accountId = null) {
    this.db = db
    this.key = key
    this.accountId = accountId
    this.creds = null
    this.memory = new Map()
    this.changed = null
    this.closed = false
    this.keys = {
      get: (type, ids) => this.#get(type, ids),
      set: data => this.#set(data),
      listIds: type => this.#listIds(type),
    }
  }

  /** Loads the credentials (new ones while linking). @returns false when a stored session cannot be read */
  async load() {
    if (this.accountId === null) {
      this.creds = initAuthCreds()
      return true
    }
    const row = await this.db.one('SELECT creds_enc FROM ellsms_wa_accounts WHERE id = ?', [this.accountId])
    const plain = unseal(this.key, row?.creds_enc)
    if (plain === null) return false
    this.creds = JSON.parse(plain.toString(), BufferJSON.reviver)
    return true
  }

  async saveCreds() {
    if (this.accountId === null || this.closed) return
    await this.db.run('UPDATE ellsms_wa_accounts SET creds_enc = ? WHERE id = ? AND creds_enc IS NOT NULL',
      [this.#encode(this.creds), this.accountId])
  }

  /** Moves the session of a freshly linked number to its account; from here on every change is saved. */
  async attach(accountId) {
    this.changed = new Set()
    await this.db.transaction(async query => {
      await query('DELETE FROM ellsms_wa_auth_keys WHERE account_id = ?', [accountId])
      const rows = [...this.memory].map(([name, value]) => [accountId, ...JSON.parse(name), seal(this.key, value)])
      for (let i = 0; i < rows.length; i += 200) {
        await query('REPLACE INTO ellsms_wa_auth_keys (account_id, key_type, key_id, value_enc) VALUES ?', [rows.slice(i, i + 200)])
      }
      await query('UPDATE ellsms_wa_accounts SET creds_enc = ? WHERE id = ?', [this.#encode(this.creds), accountId])
    })
    this.accountId = accountId
    // What the connection changed while the copy ran.
    const late = {}
    for (const name of this.changed) {
      const [type, id] = JSON.parse(name)
      const value = this.memory.get(name)
      ;(late[type] ??= {})[id] = value === undefined ? null : JSON.parse(value, BufferJSON.reviver)
    }
    this.changed = null
    this.memory.clear()
    await this.#set(late)
    await this.saveCreds()
  }

  /** No more writes: the account was wiped or taken over by a new link. */
  close() {
    this.closed = true
  }

  #encode(value) {
    return seal(this.key, JSON.stringify(value, BufferJSON.replacer))
  }

  async #get(type, ids) {
    const found = {}
    if (ids.length === 0 || type === DISCARDED) return found
    const plain = new Map()
    if (this.accountId === null) {
      for (const id of ids) {
        const value = this.memory.get(JSON.stringify([type, id]))
        if (value !== undefined) plain.set(id, value)
      }
    } else {
      const rows = await this.db.all('SELECT key_id, value_enc FROM ellsms_wa_auth_keys WHERE account_id = ? AND key_type = ? AND key_id IN (?)',
        [this.accountId, type, ids])
      for (const row of rows) {
        const value = unseal(this.key, row.value_enc)
        if (value !== null) plain.set(row.key_id, value.toString())
      }
    }
    for (const [id, json] of plain) {
      const value = JSON.parse(json, BufferJSON.reviver)
      found[id] = type === 'app-state-sync-key' ? proto.Message.AppStateSyncKeyData.fromObject(value) : value
    }
    return found
  }

  async #set(data) {
    if (this.closed) return
    const rows = []
    for (const [type, entries] of Object.entries(data)) {
      if (type === DISCARDED) continue
      for (const [id, value] of Object.entries(entries ?? {})) {
        rows.push([type, id, value ? JSON.stringify(value, BufferJSON.replacer) : null])
      }
    }
    if (rows.length === 0) return
    if (this.accountId === null) {
      for (const [type, id, value] of rows) {
        const name = JSON.stringify([type, id])
        this.changed?.add(name)
        if (value === null) this.memory.delete(name)
        else this.memory.set(name, value)
      }
      return
    }
    const accountId = this.accountId
    const saved = rows.filter(r => r[2] !== null).map(r => [accountId, r[0], r[1], seal(this.key, r[2])])
    const removed = rows.filter(r => r[2] === null)
    await this.db.transaction(async query => {
      for (let i = 0; i < saved.length; i += 200) {
        await query('REPLACE INTO ellsms_wa_auth_keys (account_id, key_type, key_id, value_enc) VALUES ?', [saved.slice(i, i + 200)])
      }
      for (const [type, id] of removed) {
        await query('DELETE FROM ellsms_wa_auth_keys WHERE account_id = ? AND key_type = ? AND key_id = ?', [accountId, type, id])
      }
    })
  }

  async *#listIds(type) {
    if (type === DISCARDED) return
    if (this.accountId === null) {
      for (const name of [...this.memory.keys()]) {
        const [t, id] = JSON.parse(name)
        if (t === type) yield id
      }
      return
    }
    const rows = await this.db.all('SELECT key_id FROM ellsms_wa_auth_keys WHERE account_id = ? AND key_type = ?', [this.accountId, type])
    for (const row of rows) yield row.key_id
  }
}
