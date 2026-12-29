/** A small MySQL layer: a pool for queries and transactions, and one connection that holds the instance lock. */
import mysql from 'mysql2/promise'

export class Database {
  constructor(options) {
    this.options = { ...options, charset: 'utf8mb4', dateStrings: true, supportBigNumbers: true }
    this.pool = mysql.createPool({ ...this.options, connectionLimit: 10, enableKeepAlive: true })
  }

  async all(sql, params = []) {
    return (await this.pool.query(sql, params))[0]
  }

  async one(sql, params = []) {
    return (await this.all(sql, params))[0] ?? null
  }

  /** Runs a write. @returns the number of rows it matched and changed */
  async run(sql, params = []) {
    return (await this.pool.query(sql, params))[0].affectedRows
  }

  async transaction(work) {
    const connection = await this.pool.getConnection()
    try {
      await connection.beginTransaction()
      const result = await work((sql, params = []) => connection.query(sql, params))
      await connection.commit()
      return result
    } catch (error) {
      await connection.rollback().catch(() => {})
      throw error
    } finally {
      connection.release()
    }
  }

  /**
   * Takes the named lock on its own connection, or returns null while another instance holds it.
   * WhatsApp closes a session opened twice, so only the instance holding the lock may connect.
   */
  async lock(name) {
    const connection = await mysql.createConnection(this.options)
    const [rows] = await connection.query('SELECT GET_LOCK(?, 0) AS held', [name])
    if (Number(rows[0].held) === 1) return connection
    await connection.end()
    return null
  }

  async close() {
    await this.pool.end()
  }
}
