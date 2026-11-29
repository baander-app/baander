import { useEffect, useState } from 'react'
import { isAxiosError } from 'axios'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { Button } from '@/shared/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { validateAudioPreferencePayload } from '@/features/settings/audio-preference-payload'
import {
  claimRecovery,
  dismissRecovery,
  finishRecovery,
  readLegacyEqSource,
  recoveryFor,
  releaseRefusedRecovery,
  type LegacyEqSource,
} from '../eq-recovery'

export function EqRecoveryPrompt({ userPublicId }: { userPublicId: string }) {
  const [source, setSource] = useState<LegacyEqSource | null>(null)
  const [name, setName] = useState('Recovered browser EQ')
  const [message, setMessage] = useState('')
  const [saving, setSaving] = useState(false)
  const [claimed, setClaimed] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    const owner = captureOwnership()
    const current = () => !controller.signal.aborted && isCurrentOwnership(owner)
    async function compare() {
      const legacy = readLegacyEqSource()
      if (!legacy) return
      const candidate = await recoveryFor(userPublicId, legacy)
      if (!candidate || !current()) return
      if (!candidate.accepted) {
        try {
          const response = await AXIOS_INSTANCE.get('/api/user/audio-preferences/', { signal: controller.signal })
          if (!current()) return
          const remote = validateAudioPreferencePayload(response.data.data.payload)
          if (JSON.stringify(remote) === JSON.stringify(candidate.payload)) {
            await dismissRecovery(userPublicId, legacy)
            return
          }
        } catch (error) {
          if (!isAxiosError(error) || error.response?.status !== 404) throw error
        }
      }
      if (!current()) return
      setName(candidate.accepted?.name ?? 'Recovered browser EQ')
      setClaimed(Boolean(candidate.accepted))
      setSource(candidate.source)
      setMessage('')
    }
    compare().catch(() => {
      if (current()) setMessage('Could not check your saved browser EQ. Your local settings are still available.')
    })
    return () => controller.abort()
  }, [attempt, userPublicId])

  async function save() {
    if (!source || !name.trim() || saving) return
    const owner = captureOwnership()
    setSaving(true)
    setMessage('')
    try {
      const claim = await claimRecovery(userPublicId, source, name.trim())
      if (!isCurrentOwnership(owner)) return
      setClaimed(true)
      setName(claim.name)
      try {
        await AXIOS_INSTANCE.post('/api/user/eq-profiles/', {
          name: claim.name,
          icon: 'custom',
          payload: claim.payload,
          recoveryKey: claim.key,
        })
      } catch (error) {
        if (!isCurrentOwnership(owner)) return
        const reason = isAxiosError(error) ? error.response?.data?.error?.details?.reason : undefined
        if (reason !== 'eq_recovery_deleted') {
          if (reason === 'eq_profile_name_conflict' || reason === 'eq_profile_limit') {
            await releaseRefusedRecovery(userPublicId, source, claim.key)
            if (isCurrentOwnership(owner)) setClaimed(false)
          }
          throw error
        }
      }
      await finishRecovery(userPublicId, source, claim.key)
      if (isCurrentOwnership(owner)) setSource(null)
    } catch (error) {
      if (isCurrentOwnership(owner)) {
        setMessage(parseApiError(error, 'Could not save this profile. Your browser settings are still available.').message)
      }
    } finally {
      if (isCurrentOwnership(owner)) setSaving(false)
    }
  }

  async function discard() {
    if (!source) return
    const owner = captureOwnership()
    try {
      await dismissRecovery(userPublicId, source)
      if (isCurrentOwnership(owner)) setSource(null)
    } catch {
      if (isCurrentOwnership(owner)) setMessage('Could not record your choice. You can try again.')
    }
  }

  if (!source && !message) return null
  return (
    <Dialog open onOpenChange={open => {
      if (!open && !saving) {
        setSource(null)
        setMessage('')
      }
    }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Recover browser EQ settings</DialogTitle>
          <DialogDescription>Save the EQ settings from this browser as a named profile on your account.</DialogDescription>
        </DialogHeader>
        {source && (
          <label>
            Profile name
            <Input value={name} onChange={event => setName(event.target.value)} maxLength={255} disabled={saving || claimed} />
          </label>
        )}
        {message && <p role="status">{message}</p>}
        <DialogFooter>
          {source && !claimed && <Button variant="ghost" disabled={saving} onClick={discard}>Discard recovery offer</Button>}
          <Button variant="outline" disabled={saving} onClick={() => { setSource(null); setMessage('') }}>Later</Button>
          {source
            ? <Button disabled={saving || !name.trim()} onClick={save}>Save profile</Button>
            : <Button onClick={() => setAttempt(previous => previous + 1)}>Retry</Button>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
