import { useRef, useState } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { textRole } from '@/shared/theme'
import { saveFile } from '@/shared/utils/save-file'
import type { EqProfile } from '../stores/eq-profiles-store'
import { exportApoCorrection, exportBaanderProfile, importEqProfile, PROFILE_FILE_MAX_BYTES, type ImportedEqProfile } from '../profile-exchange'

interface ProfileExchangeControlsProps {
  profile: EqProfile | null
  onImport: (profile: ImportedEqProfile) => Promise<void>
  disabled?: boolean
}

const Controls = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
  align-items: center;
`

const Message = styled.p`
  ${textRole('body')}
  width: 100%;
  margin: 0;
`

export function ProfileExchangeControls({ profile, onImport, disabled = false }: ProfileExchangeControlsProps) {
  const input = useRef<HTMLInputElement>(null)
  const [pending, setPending] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function importFile(file: File): Promise<void> {
    const owner = captureOwnership()
    setPending(true)
    setError(null)
    try {
      if (file.size > PROFILE_FILE_MAX_BYTES) throw new Error('Profile file exceeds 64 KiB.')
      const text = await file.text()
      if (!isCurrentOwnership(owner)) return
      const imported = importEqProfile(text, file.name.replace(/\.[^.]+$/, ''))
      await onImport(imported)
    } catch (cause) {
      if (isCurrentOwnership(owner)) setError(cause instanceof Error ? cause.message : 'The profile could not be imported.')
    } finally {
      setPending(false)
    }
  }

  function exportProfile(format: 'baander' | 'apo'): void {
    if (!profile) return
    setError(null)
    try {
      const text = format === 'baander' ? exportBaanderProfile(profile) : exportApoCorrection(profile)
      const type = format === 'baander' ? 'application/json' : 'text/plain'
      saveFile(new Blob([text], { type }), `${profile.name}.${format === 'baander' ? 'json' : 'txt'}`)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The profile could not be exported.')
    }
  }

  return (
    <Controls>
      <input
        ref={input}
        type="file"
        accept=".json,.txt,application/json,text/plain"
        aria-label="Profile file"
        hidden
        onChange={(event) => {
          const file = event.target.files?.[0]
          event.target.value = ''
          if (file) importFile(file).catch(() => setError('The profile could not be imported.'))
        }}
      />
      <Button variant="outline" disabled={disabled || pending} onClick={() => input.current?.click()}>
        {pending ? 'Importing…' : 'Import profile'}
      </Button>
      <Button variant="outline" disabled={disabled || !profile} onClick={() => exportProfile('baander')}>
        Export Bånder
      </Button>
      <Button variant="outline" disabled={disabled || !profile} onClick={() => exportProfile('apo')}>
        Export correction
      </Button>
      {error && <Message role="alert">{error}</Message>}
    </Controls>
  )
}
