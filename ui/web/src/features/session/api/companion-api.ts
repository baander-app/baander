import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

export interface Companion {
  id: string
  name: string
  device_id: string
  created_at: string
  last_seen_at: string | null
}

export interface CompanionPairingCode {
  code: string
  expiresAt: string
}

export async function listCompanions(signal?: AbortSignal): Promise<Companion[]> {
  const response = await AXIOS_INSTANCE.get<{ data: Companion[] }>('/api/companions', { signal })
  return response.data.data
}

export async function createCompanionPairingCode(signal?: AbortSignal): Promise<CompanionPairingCode> {
  const response = await AXIOS_INSTANCE.post<{ data: CompanionPairingCode }>('/api/companions/pairing-codes', undefined, { signal })
  return response.data.data
}

export async function revokeCompanion(companionId: string, signal?: AbortSignal): Promise<void> {
  await AXIOS_INSTANCE.delete(`/api/companions/${encodeURIComponent(companionId)}`, { signal })
}
