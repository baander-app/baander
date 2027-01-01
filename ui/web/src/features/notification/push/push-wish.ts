import { useSyncExternalStore } from 'react'

/** The accounts that want push messages in this browser. Signing out keeps them, so that the next sign-in subscribes again. */
const STORAGE_KEY = 'baander-push-accounts'
const listeners = new Set<() => void>()

function accounts(): string[] {
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]')

    return Array.isArray(stored) ? stored.filter(account => typeof account === 'string') : []
  } catch {
    return []
  }
}

export function wantsPush(account: string | null): boolean {
  return account !== null && accounts().includes(account)
}

export function setPushWish(account: string, wants: boolean): void {
  const others = accounts().filter(other => other !== account)
  localStorage.setItem(STORAGE_KEY, JSON.stringify(wants ? [...others, account] : others))
  listeners.forEach(listener => listener())
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener)
  window.addEventListener('storage', listener)

  return () => {
    listeners.delete(listener)
    window.removeEventListener('storage', listener)
  }
}

/** The wish of an account, which another tab can change as well. */
export function usePushWish(account: string | null): boolean {
  return useSyncExternalStore(subscribe, () => wantsPush(account))
}
