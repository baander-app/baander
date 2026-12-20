import { useEffect, useState } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Loader2, Radio, Trash2 } from 'lucide-react'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import {
  createCompanionPairingCode,
  listCompanions,
  revokeCompanion,
  type Companion,
  type CompanionPairingCode,
} from '../api/companion-api'

const Card = styled.div`
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const Title = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Hint = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Row = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  padding: 0.5rem 0.75rem;
`

const Name = styled(ContentText)`
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Code = styled.code`
  font-size: 1.25rem;
  letter-spacing: 0.12em;
  user-select: all;
`

const Spinner = styled(Loader2)`
  animation: spin 1s linear infinite;
  @keyframes spin { to { transform: rotate(360deg); } }
`

/** Lists paired casting companions, issues one-use pairing codes and revokes companions. */
export function CompanionPairing() {
  const [companions, setCompanions] = useState<Companion[]>([])
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [pairing, setPairing] = useState<CompanionPairingCode | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    listCompanions(controller.signal)
      .then(setCompanions)
      .catch(() => { if (!controller.signal.aborted) setError('Companions could not be loaded.') })
      .finally(() => { if (!controller.signal.aborted) setLoading(false) })
    return () => controller.abort()
  }, [])

  async function createCode() {
    setBusy(true)
    setError(null)
    try {
      setPairing(await createCompanionPairingCode())
    } catch {
      setError('A pairing code could not be created.')
    } finally {
      setBusy(false)
    }
  }

  async function unpair(companion: Companion) {
    setBusy(true)
    setError(null)
    try {
      await revokeCompanion(companion.id)
      setCompanions(current => current.filter(item => item.id !== companion.id))
    } catch {
      setError('The companion could not be unpaired.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card aria-label="Casting companions">
      <div>
        <Title>Playback companions</Title>
        <Hint>
          A companion on your home network casts to DLNA and Chromecast receivers. Pair it with a one-use code;
          the companion listens for your server and needs no open router port.
        </Hint>
      </div>
      {pairing ? (
        <div role="status">
          <Hint>Enter this code in the companion within ten minutes:</Hint>
          <Code>{pairing.code}</Code>
        </div>
      ) : null}
      <div>
        <Button type="button" size="sm" onClick={createCode} disabled={busy}>
          {busy ? <Spinner size={14} aria-hidden="true" /> : <Radio size={14} aria-hidden="true" />}
          Create pairing code
        </Button>
      </div>
      {loading ? (
        <Hint>Loading companions…</Hint>
      ) : companions.length === 0 ? (
        <Hint>No companion is paired.</Hint>
      ) : (
        companions.map(companion => (
          <Row key={companion.id}>
            <div style={{ minWidth: 0 }}>
              <Name textRole="body" text={companion.name} element="p" />
              <Hint>{companion.last_seen_at ? 'Connected recently' : 'Not connected yet'}</Hint>
            </div>
            <Button
              type="button"
              variant="ghost"
              size="icon"
              aria-label={`Unpair ${companion.name}`}
              onClick={() => { void unpair(companion) }}
              disabled={busy}
            >
              <Trash2 size={14} aria-hidden="true" />
            </Button>
          </Row>
        ))
      )}
      {error ? <Hint role="alert">{error}</Hint> : null}
    </Card>
  )
}
