/** One-line logs on stdout, and the same logger in the shape Baileys expects (only its warnings and errors). */
const LEVELS = { trace: 10, debug: 20, info: 30, warn: 40, error: 50 }
let threshold = LEVELS.info

export function setLogLevel(level) {
  threshold = LEVELS[level] ?? LEVELS.info
}

function write(level, message) {
  if (LEVELS[level] >= threshold) console.log(`${new Date().toISOString()} ${level.toUpperCase()} ${message}`)
}

export const log = {
  debug: m => write('debug', m),
  info: m => write('info', m),
  warn: m => write('warn', m),
  error: (m, err) => write('error', err ? `${m}: ${err.stack || err}` : m),
}

/** Baileys' logger. Only the text is written, never its data objects: they hold numbers, messages and keys. */
export function libraryLogger(name) {
  const line = level => (data, message) => write(level, `${name}: ${typeof data === 'string' ? data : message || ''}`)
  const quiet = () => {}
  const logger = {
    level: 'warn', trace: quiet, debug: quiet, info: quiet, warn: line('debug'), error: line('warn'),
    child: () => logger,
  }
  return logger
}
