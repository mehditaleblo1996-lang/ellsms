/** Environment configuration of the wa-worker container (docs/whatsapp-service.md). */
import { keyFromEnv } from './crypto.js'

export const VERSION = '1.0.0'

const text = (env, name, fallback = '') => (env[name] || '').trim() || fallback
const number = (env, name, fallback) => {
  const value = Number(text(env, name, String(fallback)))
  return Number.isFinite(value) && value > 0 ? value : fallback
}

export function loadConfig(env = process.env) {
  return {
    key: keyFromEnv(env),
    db: {
      host: text(env, 'BACKEND_DB_HOST', 'localhost'),
      port: number(env, 'BACKEND_DB_PORT', 3306),
      database: text(env, 'BACKEND_DB_NAME'),
      user: text(env, 'BACKEND_DB_USER'),
      password: env.BACKEND_DB_PASS || '',
    },
    proxy: text(env, 'WHATSAPP_PROXY'),
    deviceName: text(env, 'WHATSAPP_DEVICE_NAME', 'ELLSMS Panel'),
    mediaDir: text(env, 'WA_MEDIA_DIR', '/data/media'),
    timezone: text(env, 'APP_TIMEZONE', 'Asia/Tehran'),
    logLevel: text(env, 'WA_LOG_LEVEL', 'info').toLowerCase(),
    pollMs: 1000,
    ackTimeoutMs: 30_000,
    // How long a sent message's content is kept so a recipient's device can ask for it again.
    payloadHours: 72,
  }
}
