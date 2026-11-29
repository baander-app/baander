import { defaultEqSettings, validateAudioPreferencePayload } from '@/features/settings/audio-preference-payload'
import type { VersionedEqSettings } from '@/features/settings/settings-actions'

export interface LegacyEqSource {
  bands: string | null
  processing: string | null
}

interface AcceptedRecovery {
  account: string
  key: string
  name: string
  payload: VersionedEqSettings
}

interface RecoveryRecord {
  source: LegacyEqSource
  dismissedBy: string[]
  accepted: AcceptedRecovery | null
  completed: boolean
}

export function readLegacyEqSource(): LegacyEqSource | null {
  const bands = localStorage.getItem('baander-eq-bands')
  const processing = localStorage.getItem('baander-eq-processing')
  return bands === null && processing === null ? null : { bands, processing }
}

function unpack(raw: string | null, latest: number): Record<string, unknown> {
  if (raw === null) return {}
  const envelope: unknown = JSON.parse(raw)
  if (typeof envelope !== 'object' || envelope === null || !('state' in envelope)
    || envelope.state === null || typeof envelope.state !== 'object' || Array.isArray(envelope.state)) {
    throw new Error('Unrecognized saved EQ settings.')
  }
  const version = 'version' in envelope ? envelope.version : 0
  if (typeof version !== 'number' || !Number.isInteger(version) || version < 0 || version > latest) {
    throw new Error('Unrecognized saved EQ version.')
  }
  return { ...envelope.state }
}

export function projectLegacyEq(source: LegacyEqSource): VersionedEqSettings {
  const bands = unpack(source.bands, 3)
  delete bands.showSystemPanel
  if (Array.isArray(bands.bands) && bands.bands.every(item => typeof item === 'number')) {
    bands.bands = bands.bands.map(gain => ({ gain, q: 0.7 }))
  }
  return validateAudioPreferencePayload({ ...defaultEqSettings(), ...bands, ...unpack(source.processing, 1) })
}

function openRecoveryDatabase(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('baander-eq-recovery', 1)
    request.onupgradeneeded = () => request.result.createObjectStore('snapshots')
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  })
}

/** The read and claim share one IndexedDB transaction across same-origin tabs. */
async function changeRecord(source: LegacyEqSource, change?: (record: RecoveryRecord) => void) {
  const database = await openRecoveryDatabase()
  try {
    return await new Promise<RecoveryRecord>((resolve, reject) => {
      const transaction = database.transaction('snapshots', 'readwrite')
      const store = transaction.objectStore('snapshots')
      const read = store.get('legacy')
      let record: RecoveryRecord
      read.onsuccess = () => {
        record = read.result ?? { source, dismissedBy: [], accepted: null, completed: false }
        try {
          change?.(record)
          if (change || !read.result) store.put(record, 'legacy')
        } catch (error) {
          transaction.abort()
          reject(error)
        }
      }
      transaction.oncomplete = () => resolve(record)
      transaction.onabort = () => reject(transaction.error ?? new Error('Recovery storage unavailable.'))
    })
  } finally {
    database.close()
  }
}

export async function recoveryFor(account: string, source: LegacyEqSource) {
  const record = await changeRecord(source)
  if (record.completed || record.dismissedBy.includes(account)) return null
  if (record.accepted && record.accepted.account !== account) return null
  return { source: record.source, accepted: record.accepted, payload: record.accepted?.payload ?? projectLegacyEq(record.source) }
}

export async function claimRecovery(account: string, source: LegacyEqSource, name: string) {
  const record = await changeRecord(source, current => {
    if (current.completed || current.dismissedBy.includes(account) || (current.accepted && current.accepted.account !== account)) {
      throw new Error('This recovery offer is no longer available.')
    }
    current.accepted ??= { account, key: crypto.randomUUID(), name, payload: projectLegacyEq(current.source) }
  })
  if (!record.accepted) throw new Error('Recovery could not be claimed.')
  return record.accepted
}

export async function finishRecovery(account: string, source: LegacyEqSource, key: string) {
  await changeRecord(source, record => {
    if (record.accepted?.account === account && record.accepted.key === key) record.completed = true
  })
}

/** A definitive server refusal created neither a receipt nor a profile. */
export async function releaseRefusedRecovery(account: string, source: LegacyEqSource, key: string) {
  await changeRecord(source, record => {
    if (!record.completed && record.accepted?.account === account && record.accepted.key === key) record.accepted = null
  })
}

export async function dismissRecovery(account: string, source: LegacyEqSource) {
  await changeRecord(source, record => {
    if (!record.accepted && !record.dismissedBy.includes(account)) record.dismissedBy.push(account)
  })
}
