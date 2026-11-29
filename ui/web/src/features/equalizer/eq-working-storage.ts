import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import type { PersistStorage } from 'zustand/middleware'

let account: string | null = null

export function setEqStorageAccount(publicId: string | null) {
  account = publicId
}

/** The pre-account keys are read-only inputs to first-load recovery. */
export function createEqWorkingStorage<S>(): PersistStorage<S> | undefined {
  const storage = createSelectiveJSONStorage<S>()
  if (!storage) return undefined
  const scopedKey = (name: string) => `${name}:working:${account ?? 'anonymous'}`
  return {
    getItem(name) {
      const current = storage.getItem(scopedKey(name))
      return current ?? (account === null ? storage.getItem(name) : null)
    },
    setItem(name, value) {
      try {
        storage.setItem(scopedKey(name), value)
      } catch (error) {
        // The working copy is a cache. A refused write must allow the rest of the audio chain to apply.
        if (!(error instanceof DOMException) || !['QuotaExceededError', 'SecurityError'].includes(error.name)) throw error
      }
    },
    removeItem(name) {
      storage.removeItem(scopedKey(name))
    },
  }
}
