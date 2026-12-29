/**
 * wa-worker tests. The runner, linking and session-store tests use a REAL database with the ELLSMS schema
 * (WA_TEST_DB_HOST / _NAME / _USER / _PASS, e.g. the integration-test database) and a fake WhatsApp
 * client; without it they are skipped.
 *
 *     cd wa-worker && npm ci && npm test
 */
import assert from 'node:assert/strict'
import { mkdtemp, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { after, before, beforeEach, describe, test } from 'node:test'
import { AuthStore } from '../src/authstore.js'
import { loadConfig } from '../src/config.js'
import { keyFromEnv, seal, unseal } from '../src/crypto.js'
import { Database } from '../src/db.js'
import { Link } from '../src/link.js'
import { setLogLevel } from '../src/log.js'
import { AccountRunner } from '../src/runner.js'
import { Store } from '../src/store.js'
import { MediaMissing, Rejected, buildContent } from '../src/whatsapp.js'
import { Worker } from '../src/worker.js'

setLogLevel('error')
const KEY = keyFromEnv({ SMS_GATEWAY_MASTER_KEY: 'test' })

describe('without a database', () => {
  test('sealing: round trip, wrong key, damage, key precedence', () => {
    const sealed = seal(KEY, 'سلام')
    assert.equal(unseal(KEY, sealed).toString(), 'سلام')
    assert.equal(unseal(keyFromEnv({ SMS_GATEWAY_MASTER_KEY: 'other' }), sealed), null)
    assert.equal(unseal(KEY, sealed.slice(0, -6) + 'AAAAAA'), null)
    assert.equal(unseal(KEY, null), null)
    assert.deepEqual(keyFromEnv({ WHATSAPP_SESSION_KEY: 'ab'.repeat(32), SMS_GATEWAY_MASTER_KEY: 'x' }), Buffer.from('ab'.repeat(32), 'hex'))
    assert.equal(keyFromEnv({}), null)
  })

  test('message content: text, picture, file, webp as a file, and nothing outside the media folder', async () => {
    const dir = await mkdtemp(path.join(tmpdir(), 'wa-media-'))
    for (const name of ['a.jpg', 'b.webp', 'c.pdf']) await writeFile(path.join(dir, name), 'x')
    const build = (media_path, media_kind, content = 'متن') => buildContent({ content, media_path, media_kind, media_name: 'نام.pdf' }, dir)
    assert.deepEqual(await build(null, null), { text: 'متن', linkPreview: null })
    assert.deepEqual(await build('a.jpg', 'photo'), { image: { url: path.join(dir, 'a.jpg') }, mimetype: 'image/jpeg', caption: 'متن' })
    assert.equal((await build('b.webp', 'photo')).document.url, path.join(dir, 'b.webp'))
    assert.deepEqual(await build('c.pdf', 'document', ''), { document: { url: path.join(dir, 'c.pdf') }, mimetype: 'application/pdf', fileName: 'نام.pdf' })
    await assert.rejects(build('missing.pdf', 'document'), MediaMissing)
    await assert.rejects(build('../../etc/passwd', 'document'), MediaMissing)
  })
})

/** Stands in for WhatsAppClient: `answers` maps a phone to what happens when a message is sent to it. */
class FakeClient {
  constructor(auth = null, handlers = null) {
    this.auth = auth
    this.handlers = handlers
    this.isOpen = true
    this.sent = []
    this.answers = {}
    this.loggedOut = false
    this.counter = 0
  }
  async start() {}
  async resolve(phone) {
    if (this.answers[phone] === 'lookup-error') throw new Error('timed out')
    return this.answers[phone] === 'absent' ? null : `${phone}@s.whatsapp.net`
  }
  newMessageId() { return `WA${process.pid}-${Date.now()}-${++this.counter}` }
  async send(jid, content, id) {
    const answer = this.answers[jid.split('@')[0]]
    if (answer instanceof Error) throw answer
    this.sent.push({ jid, content, id })
    return { accepted: answer !== 'silent', payload: Buffer.from('payload') }
  }
  async restrictedUntil() { return null }
  async logout() { this.loggedOut = true; this.isOpen = false }
  async close() { this.isOpen = false }
}

const host = process.env.WA_TEST_DB_HOST
describe('with a database', { skip: host ? false : 'WA_TEST_DB_HOST is not set' }, () => {
  const config = {
    ...loadConfig({}), key: KEY, mediaDir: '/nonexistent', pollMs: 5,
    db: { host, port: Number(process.env.WA_TEST_DB_PORT || 3306), database: process.env.WA_TEST_DB_NAME || 'ellsms_test', user: process.env.WA_TEST_DB_USER || 'ellsms_test', password: process.env.WA_TEST_DB_PASS || 'ellsms_test' },
  }
  let db, store, userId, accountId, client, runner

  const limits = { enabled: true, dailySend: 50, interval: 15, maxAccounts: 1 }
  const queue = async (phone, kind = 'notify', fields = {}) => {
    const campaign = (await db.pool.query('INSERT INTO ellsms_wa_campaigns SET ?', [{ user_id: userId, kind, content: `to ${phone}`, total: 1, created_at: store.now(), ...fields }]))[0].insertId
    return (await db.pool.query('INSERT INTO ellsms_wa_messages SET ?', [{ campaign_id: campaign, user_id: userId, phone, created_at: store.now() }]))[0].insertId
  }
  const message = id => db.one('SELECT * FROM ellsms_wa_messages WHERE id = ?', [id])
  const clean = async () => {
    for (const table of ['ellsms_wa_messages', 'ellsms_wa_campaigns', 'ellsms_wa_accounts', 'ellsms_wa_link_requests', 'ellsms_wa_user_settings']) {
      await db.run(`DELETE FROM ${table} WHERE user_id = ?`, [userId])
    }
    await db.run('DELETE FROM ellsms_wa_auth_keys WHERE account_id = ?', [accountId ?? 0])
  }

  before(() => {
    db = new Database(config.db)
    store = new Store(db, config)
    userId = 900000000 + Math.floor(Math.random() * 1e6)
  })
  after(async () => {
    await clean()
    await db.close()
  })
  beforeEach(async () => {
    await clean()
    accountId = await store.accountLinked(userId, '989120000001', 'Shop')
    await store.accountUpdate(accountId, { creds_enc: seal(KEY, '{}') })
    await db.run('INSERT INTO ellsms_wa_user_settings (user_id, enabled, max_accounts) VALUES (?, 1, 1)', [userId])
    client = new FakeClient()
    runner = new AccountRunner({ store, db, config, stopping: false, serviceOn: true }, accountId, client)
    runner.userId = userId
  })

  test('sends, records and counts a message; receipts raise it and never lower it', async () => {
    const id = await queue('989121111111')
    assert.equal(await runner.sendNext(limits), true)
    let row = await message(id)
    assert.deepEqual([row.status, row.account_id, row.wa_jid], ['sent', accountId, '989121111111@s.whatsapp.net'])
    assert.equal(client.sent[0].content.text, 'to 989121111111')
    assert.equal(await store.sentToday(accountId), 1)
    assert.equal((await store.payload(accountId, row.wa_message_id)).toString(), 'payload')

    const { onReceipt } = runner.handlers()
    await onReceipt(row.wa_message_id, 'read')
    await onReceipt(row.wa_message_id, 'delivered')
    row = await message(id)
    assert.equal(row.status, 'read')
    assert.ok(row.delivered_at && row.read_at)
  })

  test('pace: the interval between messages, a short gap for an OTP, and the daily limit', async () => {
    const first = await queue('989121111111')
    const second = await queue('989122222222')
    await runner.sendNext(limits)
    assert.equal(await runner.sendNext(limits), false, 'too soon')
    runner.lastSend = Date.now() - 4000
    assert.equal(await runner.sendNext(limits), false, 'the interval has not passed')
    const otp = await queue('989123333333', 'otp')
    assert.equal(await runner.sendNext(limits), true, 'an OTP does not wait for it')
    assert.deepEqual([(await message(first)).status, (await message(otp)).status, (await message(second)).status], ['sent', 'sent', 'queued'])
    runner.lastSend = 0
    assert.equal(await runner.sendNext({ ...limits, dailySend: 2 }), false, 'the daily limit is reached')
  })

  test('a number without WhatsApp, and a missing file, fail', async () => {
    client.answers['989121111111'] = 'absent'
    const absent = await queue('989121111111')
    await runner.sendNext(limits)
    runner.lastSend = 0
    const file = await queue('989122222222', 'notify', { media_path: 'u1/gone.pdf', media_kind: 'document' })
    await runner.sendNext(limits)
    assert.equal((await message(absent)).error_code, 'not_on_whatsapp')
    assert.equal((await message(file)).error_code, 'media_missing')
    assert.equal(await store.sentToday(accountId), 0)
  })

  test('a restriction stops the number and other messages stay queued', async () => {
    client.answers['989121111111'] = new Rejected(463)
    const refused = await queue('989121111111')
    const other = await queue('989122222222')
    await runner.sendNext(limits)
    assert.equal((await message(refused)).error_code, 'account_limited')
    assert.equal((await message(other)).status, 'queued')
    const account = await store.account(accountId)
    assert.equal(account.status, 'limited')
    assert.ok(account.limited_until > store.now())
    assert.equal(await store.clearExpiredLimit(accountId), false)
    await store.limitAccount(accountId, new Date(Date.now() - 1000), 'past')
    assert.equal(await store.clearExpiredLimit(accountId), true)
  })

  test('a failed lookup is tried again, a send cut off half way is not', async () => {
    client.answers['989121111111'] = 'lookup-error'
    const lookup = await queue('989121111111')
    for (const expected of ['queued', 'queued', 'failed']) {
      runner.lastSend = 0
      await runner.sendNext(limits)
      assert.equal((await message(lookup)).status, expected)
    }
    client.answers['989122222222'] = new Error('Connection Closed')
    const cut = await queue('989122222222')
    runner.lastSend = 0
    await runner.sendNext(limits)
    assert.deepEqual([(await message(cut)).status, (await message(cut)).error_code], ['failed', 'interrupted'])
  })

  test('without an answer from WhatsApp the message waits for a receipt', async () => {
    client.answers['989121111111'] = 'silent'
    const id = await queue('989121111111')
    await runner.sendNext(limits)
    const row = await message(id)
    assert.equal(row.status, 'sending')
    await runner.handlers().onReceipt(row.wa_message_id, 'delivered')
    assert.equal((await message(id)).status, 'delivered')
  })

  test('disconnecting logs out and wipes the session', async () => {
    await db.run("INSERT INTO ellsms_wa_auth_keys VALUES (?, 'session', 'a', 'x')", [accountId])
    await store.accountUpdate(accountId, { logout_requested: 1 })
    await runner.run()
    const account = await store.account(accountId)
    assert.ok(client.loggedOut)
    assert.deepEqual([account.status, account.creds_enc, account.loss_notified, account.connected], ['disconnected', null, 1, 0])
    assert.equal(await db.one('SELECT 1 FROM ellsms_wa_auth_keys WHERE account_id = ?', [accountId]), null)
  })

  test('a session ended from the phone is wiped and its owner is to be told; a taken-over one is kept', async () => {
    runner.gone = 440
    assert.equal(await runner.run(), 300_000)
    assert.notEqual((await store.account(accountId)).creds_enc, null)
    const again = new AccountRunner(runner.worker, accountId, new FakeClient())
    again.gone = 401
    await again.run()
    const account = await store.account(accountId)
    assert.deepEqual([account.status, account.creds_enc, account.loss_notified], ['disconnected', null, 0])
  })

  test('only linked numbers of enabled customers are kept connected', async () => {
    assert.ok((await store.accountsToRun(true)).includes(accountId))
    assert.ok(!(await store.accountsToRun(false)).includes(accountId))
    await db.run('UPDATE ellsms_wa_user_settings SET enabled = 0 WHERE user_id = ?', [userId])
    assert.ok(!(await store.accountsToRun(true)).includes(accountId))
    await store.accountUpdate(accountId, { logout_requested: 1 })
    assert.ok((await store.accountsToRun(false)).includes(accountId), 'a logout is still carried out')
  })

  test('the session store keeps binary keys, encrypted, through linking and a reload', async () => {
    const auth = new AuthStore(db, KEY)
    await auth.load()
    await auth.keys.set({ session: { 'a.0': Buffer.from([1, 2, 3]), gone: Buffer.from([9]) }, 'message-secret': { x: { secret: Buffer.from([1]) } } })
    await auth.keys.set({ session: { gone: null } })
    const attached = auth.attach(accountId)
    await auth.keys.set({ 'pre-key': { 7: { public: Buffer.from([4]), private: Buffer.from([5]) } }, session: { 'a.0': Buffer.from([8]) } })
    await attached
    const again = new AuthStore(db, KEY, accountId)
    assert.equal(await again.load(), true)
    assert.deepEqual(Buffer.from(again.creds.noiseKey.private), Buffer.from(auth.creds.noiseKey.private))
    assert.deepEqual(await again.keys.get('session', ['a.0', 'gone']), { 'a.0': Buffer.from([8]) })
    assert.deepEqual((await again.keys.get('pre-key', ['7']))['7'].private, Buffer.from([5]))
    const ids = []
    for await (const id of again.keys.listIds('session')) ids.push(id)
    assert.deepEqual(ids, ['a.0'])
    assert.equal(await db.one("SELECT 1 FROM ellsms_wa_auth_keys WHERE account_id = ? AND key_type = 'message-secret'", [accountId]), null)
    assert.equal(await new AuthStore(db, keyFromEnv({ SMS_GATEWAY_MASTER_KEY: 'changed' }), accountId).load(), false)
    again.close()
    await again.keys.set({ session: { late: Buffer.from([1]) } })
    assert.deepEqual(await new AuthStore(db, KEY, accountId).keys.get('session', ['late']), {}, 'nothing is written after it was closed')
  })

  describe('linking', () => {
    let worker, linkId, link, linked
    beforeEach(async () => {
      linkId = (await db.pool.query('INSERT INTO ellsms_wa_link_requests SET ?', [{ user_id: userId, created_at: store.now(), expires_at: store.now(300) }]))[0].insertId
      worker = { store, db, config, adopted: null, released: null, adopt(id) { this.adopted = id }, async release(id) { this.released = id } }
      link = new Link(worker, { id: linkId, user_id: userId }, (auth, _config, handlers) => (linked = new FakeClient(auth, handlers)))
      await link.start()
    })
    const request = () => db.one('SELECT * FROM ellsms_wa_link_requests WHERE id = ?', [linkId])

    test('shows the QR, then turns the scan into the account and replaces the old session', async () => {
      await linked.handlers.onQr('QR-1')
      assert.deepEqual([(await request()).state, (await request()).qr], ['qr', 'QR-1'])
      await linked.handlers.onPairing()
      assert.deepEqual([(await request()).state, (await request()).qr], ['pairing', null])
      await linked.handlers.onOpen({ phone: '989120000001', name: 'Shop' })
      assert.equal((await request()).state, 'done')
      assert.deepEqual([worker.released, worker.adopted], [accountId, accountId])
      assert.equal(await new AuthStore(db, KEY, accountId).load(), true)
    })

    test('a number over the limit is unlinked again', async () => {
      await linked.handlers.onOpen({ phone: '989129999999', name: null })
      assert.deepEqual([(await request()).state, (await request()).error_code], ['failed', 'max_accounts'])
      assert.ok(linked.loggedOut)
      assert.equal(await store.accountByPhone(userId, '989129999999'), null)
    })

    test('a cancelled attempt links nothing, and codes nobody scanned end it', async () => {
      await db.run("UPDATE ellsms_wa_link_requests SET state = 'expired' WHERE id = ?", [linkId])
      await linked.handlers.onOpen({ phone: '989120000001', name: null })
      assert.ok(linked.loggedOut)
      assert.equal(worker.adopted, null)
      await db.run("UPDATE ellsms_wa_link_requests SET state = 'qr' WHERE id = ?", [linkId])
      const second = new Link(worker, { id: linkId, user_id: userId }, (auth, _c, handlers) => (linked = new FakeClient(auth, handlers)))
      await second.start()
      await linked.handlers.onGone(408)
      assert.equal((await request()).error_code, 'qr_timeout')
    })
  })

  test('only one instance runs at a time', async () => {
    const first = await db.lock('wa-test-lock')
    assert.equal(await db.lock('wa-test-lock'), null)
    await first.end()
    const second = await db.lock('wa-test-lock')
    assert.ok(second)
    await second.end()
    assert.ok(new Worker(config, db))
  })
})
