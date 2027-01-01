/**
 * The account for which this browser asked for push messages. The service worker compares it with the sign-in
 * before it shows a text, and it can read IndexedDB but no local storage.
 */

import { within } from '@/shared/utils/time-limit'

const DB_NAME = 'baander-push'
const DB_VERSION = 1
const STORE_NAME = 'push'
const RECORD_ID = 'subscribed-account'
/** Pages read and write it while they hold the lock of push messages, which a silent database would keep. */
const ANSWER_LIMIT_MS = 3_000

interface AccountRecord {
  id: string
  account: string
}

function openDb(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(DB_NAME, DB_VERSION)
    request.onupgradeneeded = () => {
      request.result.createObjectStore(STORE_NAME, { keyPath: 'id' })
    }
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  })
}

/** Runs one request in a transaction of its own, and answers its result once the transaction is complete. */
async function inStore<T>(mode: IDBTransactionMode, work: (store: IDBObjectStore) => IDBRequest<T>): Promise<T> {
  const db = await openDb()
  try {
    return await new Promise<T>((resolve, reject) => {
      const transaction = db.transaction(STORE_NAME, mode)
      const request = work(transaction.objectStore(STORE_NAME))
      transaction.oncomplete = () => resolve(request.result)
      transaction.onabort = () => reject(transaction.error)
      transaction.onerror = () => reject(transaction.error)
    })
  } finally {
    db.close()
  }
}

export async function readSubscribedAccount(): Promise<string | null> {
  const record = await within(ANSWER_LIMIT_MS, inStore<AccountRecord | undefined>('readonly', store => store.get(RECORD_ID)))

  return record?.account ?? null
}

export async function rememberSubscribedAccount(account: string): Promise<void> {
  await within(ANSWER_LIMIT_MS, inStore('readwrite', store => store.put({ id: RECORD_ID, account } satisfies AccountRecord)))
}

export async function forgetSubscribedAccount(): Promise<void> {
  await within(ANSWER_LIMIT_MS, inStore('readwrite', store => store.delete(RECORD_ID)))
}
