import { loadConfig } from './config.js'
import { Database } from './db.js'
import { log, setLogLevel } from './log.js'
import { Worker } from './worker.js'

const config = loadConfig()
setLogLevel(config.logLevel)
const db = new Database(config.db)
const worker = new Worker(config, db)
for (const signal of ['SIGTERM', 'SIGINT']) process.on(signal, () => { worker.stopping = true })
// One number's stray rejection must not take every other number down.
process.on('unhandledRejection', error => log.error('unhandled rejection', error))

await worker.run()
await db.close()
process.exit()
