/** AES-256-GCM sealing of sessions at rest. Format: "v1:" + base64(nonce[12] | ciphertext | tag[16]). */
import { createCipheriv, createDecipheriv, createHash, randomBytes } from 'node:crypto'

const KEY_PREFIX = 'ellsms-whatsapp-session-v1|'

/** WHATSAPP_SESSION_KEY (64 hex characters) when set, otherwise a key derived from SMS_GATEWAY_MASTER_KEY; null without either. */
export function keyFromEnv(env = process.env) {
  const own = (env.WHATSAPP_SESSION_KEY || '').trim()
  if (/^[0-9a-f]{64}$/i.test(own)) return Buffer.from(own, 'hex')
  const secret = own || (env.SMS_GATEWAY_MASTER_KEY || '').trim()
  return secret ? createHash('sha256').update(KEY_PREFIX + secret).digest() : null
}

export function seal(key, plain) {
  const nonce = randomBytes(12)
  const cipher = createCipheriv('aes-256-gcm', key, nonce)
  const body = Buffer.concat([cipher.update(plain), cipher.final()])
  return 'v1:' + Buffer.concat([nonce, body, cipher.getAuthTag()]).toString('base64')
}

/** The plain Buffer, or null for a wrong key or a damaged value. */
export function unseal(key, sealed) {
  if (typeof sealed !== 'string' || !sealed.startsWith('v1:')) return null
  const raw = Buffer.from(sealed.slice(3), 'base64')
  if (raw.length < 28) return null
  try {
    const decipher = createDecipheriv('aes-256-gcm', key, raw.subarray(0, 12))
    decipher.setAuthTag(raw.subarray(-16))
    return Buffer.concat([decipher.update(raw.subarray(12, -16)), decipher.final()])
  } catch {
    return null
  }
}
