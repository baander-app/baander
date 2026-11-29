import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useEqOutputsStore } from '../stores/eq-outputs-store'

type Bindings = Record<string, string>
const memory = new Map<string, Bindings>()

function storageKey(): string | null {
  const account = useAuthStore.getState().user?.publicId
  const device = useEqOutputsStore.getState().devicePublicId
  return account && device ? `baander-output-bindings:${account}:${device}` : null
}

function readBindings(): Bindings {
  const key = storageKey()
  if (!key) return {}
  try {
    const value: unknown = JSON.parse(localStorage.getItem(key) ?? '{}')
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      const bindings = Object.fromEntries(Object.entries(value).filter(([, sink]) => typeof sink === 'string')) as Bindings
      memory.set(key, bindings)
      return bindings
    }
  } catch { /* Storage denial leaves this installation's bindings in memory. */ }
  return memory.get(key) ?? {}
}

export function outputSinkId(outputKey: string): string | undefined {
  return readBindings()[outputKey]
}

export function outputKeyForSink(sinkId: string): string | undefined {
  return Object.entries(readBindings()).find(([, sink]) => sink === sinkId)?.[0]
}

export function bindOutputSink(outputKey: string, sinkId: string): void {
  const key = storageKey()
  if (!key) return
  const bindings = Object.fromEntries(Object.entries(readBindings()).filter(([, sink]) => sink !== sinkId))
  bindings[outputKey] = sinkId
  memory.set(key, bindings)
  try {
    localStorage.setItem(key, JSON.stringify(bindings))
  } catch { /* Memory still supports recognition for this listening session. */ }
}

export function rememberManualOutput(output: { key: string; label: string } | null): void {
  const key = storageKey()
  if (!key) return
  try {
    if (output) localStorage.setItem(`${key}:manual`, JSON.stringify(output))
    else localStorage.removeItem(`${key}:manual`)
  } catch { /* Manual selection still works until this session ends. */ }
}

export function rememberedManualOutput(): { key: string; label: string } | null {
  const key = storageKey()
  if (!key) return null
  try {
    const value: unknown = JSON.parse(localStorage.getItem(`${key}:manual`) ?? 'null')
    if (value && typeof value === 'object' && 'key' in value && 'label' in value
      && typeof value.key === 'string' && typeof value.label === 'string') {
      return { key: value.key, label: value.label }
    }
  } catch { /* A missing or damaged selection needs a fresh listener choice. */ }
  return null
}

export function rememberPhysicalOutput(output: { key: string; sinkId: string; label: string } | null): void {
  const key = storageKey()
  if (!key) return
  try {
    if (output) localStorage.setItem(`${key}:physical`, JSON.stringify(output))
    else localStorage.removeItem(`${key}:physical`)
  } catch { /* Routing still works without durable restoration. */ }
}

export function rememberedPhysicalOutput(): { key: string; sinkId: string; label: string } | null {
  const key = storageKey()
  if (!key) return null
  try {
    const value: unknown = JSON.parse(localStorage.getItem(`${key}:physical`) ?? 'null')
    if (value && typeof value === 'object' && 'key' in value && 'sinkId' in value && 'label' in value
      && typeof value.key === 'string' && typeof value.sinkId === 'string' && typeof value.label === 'string') {
      return { key: value.key, sinkId: value.sinkId, label: value.label }
    }
  } catch { /* A fresh listener choice is needed for an unreadable selection. */ }
  return null
}
