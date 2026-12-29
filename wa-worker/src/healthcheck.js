/** Docker health check: the heartbeat this worker writes every 15 seconds is recent. */
import { loadConfig } from './config.js'
import { Database } from './db.js'
import { Store } from './store.js'

const config = loadConfig()
const db = new Database(config.db)
const row = await db.one('SELECT last_seen_at FROM ellsms_wa_worker_status WHERE id = 1').catch(() => null)
process.exit(row && row.last_seen_at >= new Store(db, config).now(-90) ? 0 : 1)
