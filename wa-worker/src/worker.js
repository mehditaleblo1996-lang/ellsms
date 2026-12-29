/**
 * The main loop: heartbeat, linking requests, and one AccountRunner per number that should be connected.
 * Exactly one instance works at a time (a MySQL lock); a second one waits until the first is gone.
 */
import { VERSION } from './config.js'
import { Link } from './link.js'
import { log } from './log.js'
import { AccountRunner } from './runner.js'
import { Store } from './store.js'

const LOCK = 'ellsms-wa-worker'
const STARTS_PER_PASS = 5 // after a restart, numbers reconnect gradually
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))

export class Worker {
  constructor(config, db) {
    this.config = config
    this.db = db
    this.store = new Store(db, config)
    this.runners = new Map() // account id => { runner, finished }
    this.restAt = new Map() // account id => not before
    this.links = new Map()
    this.stopping = false
    this.serviceOn = false
    this.last = { heartbeat: 0, schedule: 0, prune: 0 }
  }

  get note() {
    return this.config.key ? null : 'WHATSAPP_SESSION_KEY / SMS_GATEWAY_MASTER_KEY not set'
  }

  async run() {
    log.info(`wa-worker ${VERSION} starting (key: ${this.config.key ? 'set' : 'missing'}, proxy: ${this.config.proxy ? 'yes' : 'no'})`)
    const lock = await this.takeLock()
    if (!lock) return
    lock.on('error', () => {
      // The lock went with its connection, so another instance may start: stop using the sessions.
      log.error('lost the database connection holding the instance lock, restarting')
      process.exitCode = 1
      this.stopping = true
    })
    let ready = false
    while (!this.stopping) {
      try {
        if (!ready) {
          await this.store.resetAfterRestart()
          ready = true
        }
        await this.pass(lock)
      } catch (error) {
        log.error('main loop pass failed', error)
        await sleep(2000)
      }
      await sleep(this.config.pollMs)
    }
    await this.shutdown()
    await lock.end().catch(() => {})
  }

  async takeLock() {
    let waiting = false
    while (!this.stopping) {
      try {
        const lock = await this.db.lock(LOCK)
        if (lock) return lock
        if (!waiting) log.info('another instance is running, waiting for it to stop')
        waiting = true
      } catch (error) {
        log.warn(`database not reachable yet (${error.message})`)
      }
      await sleep(3000)
    }
    return null
  }

  due(name, everyMs) {
    if (Date.now() - this.last[name] < everyMs) return false
    this.last[name] = Date.now()
    return true
  }

  async pass(lock) {
    if (this.due('heartbeat', 15_000)) {
      await lock.query('SELECT 1') // keeps the lock's connection alive
      const connected = [...this.runners.values()].filter(r => r.runner.client?.isOpen).length
      await this.store.heartbeat(VERSION, connected, this.note)
    }
    if (!this.config.key) return
    if (this.due('prune', 3600_000)) await this.store.prunePayloads()
    if (this.due('schedule', 3000)) {
      this.serviceOn = await this.store.serviceEnabled()
      await this.startRunners()
      for (const [id, link] of this.links) {
        if (!link.done && !(await this.store.linkOpen(id))) await link.stop()
        if (link.done) this.links.delete(id)
      }
    }
    if (this.serviceOn) {
      for (const request of await this.store.newLinks()) {
        const id = Number(request.id)
        if (this.links.has(id)) continue
        const link = new Link(this, request)
        this.links.set(id, link)
        link.start().catch(error => {
          log.error(`link ${id}`, error)
          return link.fail('error', 'اتصال به واتس‌اپ برقرار نشد؛ دوباره تلاش کنید.')
        }).catch(error => log.error(`link ${id}`, error))
      }
    }
  }

  async startRunners() {
    let started = 0
    for (const id of await this.store.accountsToRun(this.serviceOn)) {
      if (this.runners.has(id) || (this.restAt.get(id) ?? 0) > Date.now()) continue
      if (++started > STARTS_PER_PASS) break
      this.launch(new AccountRunner(this, id))
    }
  }

  launch(runner) {
    const finished = runner.run().then(rest => {
      if (rest > 0) this.restAt.set(runner.id, Date.now() + rest)
      else this.restAt.delete(runner.id)
      if (this.runners.get(runner.id)?.runner === runner) this.runners.delete(runner.id)
    })
    this.runners.set(runner.id, { runner, finished })
  }

  /** Continues a freshly linked number on the connection it was linked with. */
  adopt(accountId, client) {
    const runner = new AccountRunner(this, accountId, client)
    client.handlers = runner.handlers()
    this.restAt.delete(accountId)
    this.launch(runner)
  }

  /** Ends the number's current session, if any, so that a new link can replace it. */
  async release(accountId) {
    const current = this.runners.get(accountId)
    if (!current) return
    const { runner } = current
    runner.stopped = true
    runner.client?.auth?.close()
    if (runner.client?.isOpen) await runner.client.logout().catch(() => {})
    await current.finished
  }

  async shutdown() {
    log.info(`stopping: ${this.runners.size} number(s)`)
    await Promise.all([...this.links.values()].filter(l => !l.done).map(l => l.fail('interrupted', 'سرویس واتس‌اپ دوباره راه‌اندازی شد؛ از ابتدا شروع کنید.').catch(() => {})))
    await Promise.all([...this.runners.values()].map(r => r.finished))
  }
}
