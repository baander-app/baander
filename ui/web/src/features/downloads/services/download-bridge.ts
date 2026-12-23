export type DownloadBridge = NonNullable<NonNullable<Window['BaanderElectron']>['downloads']>

export interface DownloadAccount {
  serverOrigin: string
  userId: string
}

export function getDownloadBridge(): DownloadBridge | undefined {
  if (typeof window === 'undefined') return undefined
  return window.BaanderElectron?.downloads
}

export function hasDownloadBridge(): boolean {
  return getDownloadBridge() !== undefined
}

function serverOrigin(): string {
  try {
    return new URL(window.__BAANDER_API_URL__ || window.location.origin).origin
  } catch {
    return window.location.origin
  }
}

export function downloadAccount(userId: string | null | undefined): DownloadAccount {
  return {
    serverOrigin: serverOrigin(),
    userId: userId && userId.trim() !== '' ? userId : 'local',
  }
}

export function sameAccount(left: DownloadAccount, right: DownloadAccount): boolean {
  return left.serverOrigin === right.serverOrigin && left.userId === right.userId
}

export function newRequestId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
    const random = Math.floor(Math.random() * 16)
    const value = character === 'x' ? random : (random & 0x3) | 0x8
    return value.toString(16)
  })
}
