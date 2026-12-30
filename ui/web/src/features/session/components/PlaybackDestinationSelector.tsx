import { LoaderCircle, Monitor, TriangleAlert } from 'lucide-react'
import styled, { keyframes } from 'styled-components'
import { useId, useState, type ReactNode } from 'react'
import { Button } from '@/shared/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/shared/components/ui/dropdown-menu'
import { usePlaybackSession } from '../hooks/use-playback-session'
import { showNativeReceiver } from '../services/native-receiver'
import { castPlaybackMedia, sendCastCommand, stopCast, supportsCastSender } from '../services/cast-sender'
import { useCastSenderStore } from '../stores/cast-sender-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useNativeReceiverStore } from '../stores/native-receiver-store'
import { canOverrideHold, isAnotherDeviceLost, UNCONFIRMED_PLAYBACK_REFUSAL } from '../services/playback-status'
import { textRole } from '@/shared/theme'

const DestinationMenu = styled(DropdownMenuContent)`
  min-width: 16rem;
  box-shadow: none;
`
const Control = styled(Button).attrs({ variant: 'ghost' })`
  gap: 0.25rem;
  max-width: 12rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`
const Status = styled.p`
  max-width: 20rem;
  margin: 0.5rem;
  color: var(--color-muted-foreground);
  ${textRole('caption')}
`

const rotate = keyframes`
  to { transform: rotate(360deg); }
`
const TransferSpinner = styled(LoaderCircle)`
  animation: ${rotate} 900ms linear infinite;
  @media (prefers-reduced-motion: reduce) { animation: none; }
`
const CompactStatus = styled.span`
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
`

interface PlaybackDestinationSelectorProps {
  compact?: boolean
  /** Entries of the player that holds this menu, at its end. */
  children?: ReactNode
}

export function PlaybackDestinationSelector({ compact = false, children }: PlaybackDestinationSelectorProps) {
  const { snapshot, endpoint, connected, error, localRecovery, transfer, reconcile, override, retry } = usePlaybackSession()
  const statusId = useId()
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)
  const [sendRefused, setSendRefused] = useState(false)
  const active = snapshot?.destinations.find(destination => destination.incarnationId === snapshot.activeIncarnationId)
  const available = snapshot?.destinations.filter(destination => destination.available) ?? []
  const uncertain = snapshot?.transfer?.state === 'uncertain'
  const unconfirmed = isAnotherDeviceLost(snapshot, endpoint?.incarnationId)
  const overridable = canOverrideHold(snapshot) && (unconfirmed || !!snapshot?.transfer)
  const recoveryMessage = localRecovery?.status === 'recovered' && (snapshot?.activeIncarnationId || snapshot?.transfer)
    ? null : localRecovery?.message
  const recovering = localRecovery?.status === 'recovering'
  // The refusal for a device that does not answer ends with its hold.
  const refusal = sendRefused && !snapshot?.transfer && !recovering && !unconfirmed && failure !== UNCONFIRMED_PLAYBACK_REFUSAL ? failure : null
  const nativeSupported = useNativeReceiverStore(state => state.supported)
  const nativeAvailable = useNativeReceiverStore(state => state.available)
  const nativeWireless = useNativeReceiverStore(state => state.wireless)
  const nativeKind = useNativeReceiverStore(state => state.targetKind)
  const nativePaused = useNativeReceiverStore(state => state.paused)
  const castConnected = useCastSenderStore(state => state.connected)
  const castReceiverName = useCastSenderStore(state => state.receiverName)
  const castError = useCastSenderStore(state => state.error)
  const castSupported = supportsCastSender()
  const progress = recovering ? 'Recovering local playback…' : unconfirmed ? `${active?.name ?? 'The other device'} does not answer.` : uncertain ? 'Playback at the destination is uncertain.' : snapshot?.transfer ? 'Transferring playback…' : refusal
  const perform = async (action: () => Promise<void>): Promise<boolean> => {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      return true
    } catch (reason) {
      setFailure(reason instanceof Error ? reason.message : 'Playback destination could not change.')
      return false
    } finally { setBusy(false) }
  }
  // Choosing a destination closes the menu, so the control says why the destination refused until the menu opens again.
  const send = async (incarnationId: string) => {
    setSendRefused(!(await perform(() => transfer(incarnationId))))
  }
  const openMenu = (next: boolean) => {
    setOpen(next)
    if (next) setSendRefused(false)
  }
  // The menu stays open until the server has answered, so a refusal appears where the listener pressed.
  const playHereAnyway = async () => {
    if (await perform(override)) setOpen(false)
  }
  const overrideConsequence = 'Play here anyway ends its hold; if it is still playing, it continues until it reconnects.'
  const castCurrent = async () => {
    if (!snapshot?.media || snapshot.media.kind === 'spoken') return
    const media = { mediaKind: snapshot.media.kind, mediaPublicId: snapshot.media.publicId }
    const destinationId = snapshot.destinations.find(destination => destination.incarnationId === endpoint?.incarnationId)?.destinationId
      ?? snapshot.destinations.find(destination => destination.destinationId === snapshot.selectedDestinationId)?.destinationId
      ?? snapshot.destinations[0]?.destinationId
    if (!destinationId) {
      setFailure('Cast needs a registered playback destination.')
      return
    }
    if (await perform(() => castPlaybackMedia({
      destinationId,
      ...media,
      position: snapshot.position,
      paused: snapshot.desiredState === 'paused',
    }))) {
      usePlayerStore.getState().runtimeActions.setIsPlaying(false)
    }
  }
  return (
    <DropdownMenu open={open} onOpenChange={openMenu}>
      <DropdownMenuTrigger asChild>
        <Control type="button" size={compact ? 'icon-xs' : 'xs'} aria-label="Playback destination" aria-describedby={compact && progress ? statusId : undefined} title={progress ?? (active?.available ? `Playing on ${active.name}` : 'Choose playback destination')}>
          {uncertain || unconfirmed || refusal ? <TriangleAlert size={14} aria-hidden="true" /> : (snapshot?.transfer || recovering) ? <TransferSpinner size={14} aria-hidden="true" /> : <Monitor size={14} aria-hidden="true" />}
          {!compact && (recovering ? 'Recovering…' : snapshot?.transfer ? (uncertain ? 'Playback uncertain' : 'Transferring…') : refusal ?? (active?.available ? active.name : 'This browser'))}
        </Control>
      </DropdownMenuTrigger>
      {compact && progress ? <CompactStatus id={statusId} role="status">{progress}</CompactStatus> : null}
      <DestinationMenu align="end">
        <DropdownMenuLabel>Playback destination</DropdownMenuLabel>
        {available.map(destination => {
          const local = destination.incarnationId === endpoint?.incarnationId
          const incompatible = snapshot?.media && !destination.capabilities.includes(snapshot.media.kind)
          const reason = incompatible ? 'Media not supported' : null
          const selected = destination.incarnationId === snapshot?.activeIncarnationId
          return (
            <DropdownMenuItem key={destination.destinationId}
              disabled={!connected || busy || recovering || unconfirmed || !!snapshot?.transfer || !!reason || selected}
              onSelect={() => { if (destination.incarnationId) send(destination.incarnationId) }}>
              {local ? 'This browser' : destination.name}{selected ? ' — Active' : ''}{reason ? ` — ${reason}` : ''}
            </DropdownMenuItem>
          )
        })}
        {!available.length ? <DropdownMenuItem disabled>This browser — Connecting…</DropdownMenuItem> : null}
        {nativeSupported ? (
          <>
            <DropdownMenuSeparator />
            <DropdownMenuItem disabled={busy || !nativeAvailable || !snapshot?.media} onSelect={() => { if (!showNativeReceiver()) setFailure('No AirPlay receiver is available right now.') }}>
              AirPlay…
            </DropdownMenuItem>
            {nativeWireless ? (
              <Status role="status">{nativePaused ? 'Paused' : 'Playing'} over AirPlay{nativeKind === 'video' ? ' (video)' : ''}. This browser’s sound processing and volume do not apply to the receiver.</Status>
            ) : (
              <Status>Open the system AirPlay picker for the current {nativeKind === 'video' ? 'video' : 'music'}.</Status>
            )}
          </>
        ) : null}
        {castSupported || castConnected ? (
          <>
            <DropdownMenuSeparator />
            {castConnected ? (
              <>
                <DropdownMenuItem onSelect={() => { sendCastCommand({ type: 'stop' }); stopCast() }}>Stop casting</DropdownMenuItem>
                <Status role="status">Playing on {castReceiverName ?? 'Cast receiver'} over Cast. This browser’s sound processing and volume do not apply to the receiver.</Status>
              </>
            ) : (
              <>
                <DropdownMenuItem disabled={busy || !snapshot?.media || snapshot.media.kind === 'spoken' || !connected} onSelect={() => { void castCurrent() }}>Cast…</DropdownMenuItem>
                <Status>{snapshot?.media?.kind === 'spoken' ? 'A Chromecast receiver plays no books or episodes.' : `Send the current ${snapshot?.media?.kind === 'video' ? 'video' : 'music'} to a Chromecast receiver.`}</Status>
              </>
            )}
          </>
        ) : null}
        {castError ? <Status role="alert">{castError}</Status> : null}
        {active?.available && active.incarnationId !== endpoint?.incarnationId && endpoint ? (
          <>
            <DropdownMenuSeparator />
            <DropdownMenuItem disabled={!connected || busy || recovering || unconfirmed || !!snapshot?.transfer} onSelect={() => { send(endpoint.incarnationId) }}>
              Return playback to this browser
            </DropdownMenuItem>
            <Status>Sound processing and volume depend on the destination. This browser’s EQ does not apply remotely.</Status>
          </>
        ) : null}
        {uncertain ? (
          <>
            <Status role="status">
              The destination has not confirmed it stopped. Playback here remains paused until it is safe to resume.
              {overridable ? ` It is unavailable. ${overrideConsequence}` : null}
            </Status>
            <DropdownMenuItem disabled={!connected || busy} onSelect={() => { perform(reconcile) }}>Check destination stopped</DropdownMenuItem>
          </>
        ) : unconfirmed ? (
          <Status role="status">
            {active?.name ?? 'The other device'} does not answer. It may still be playing.
            {overridable ? ` ${overrideConsequence}` : null}
          </Status>
        ) : null}
        {overridable ? (
          <DropdownMenuItem disabled={!connected || busy || recovering} onSelect={event => { event.preventDefault(); playHereAnyway() }}>
            Play here anyway
          </DropdownMenuItem>
        ) : null}
        {!connected ? <Status role="status">Connection lost. Remote playback may still be active.</Status> : null}
        {recoveryMessage ? <Status role={localRecovery?.status === 'unavailable' ? 'alert' : 'status'}>{recoveryMessage}</Status> : null}
        {localRecovery?.status === 'retryable' && !error ? <DropdownMenuItem disabled={busy} onSelect={() => { perform(retry) }}>Retry local recovery</DropdownMenuItem> : null}
        {error ? <DropdownMenuItem disabled={busy} onSelect={() => { perform(retry) }}>{connected ? 'Check playback request' : 'Retry playback connection'}</DropdownMenuItem> : null}
        {failure || error ? <Status role="alert">{failure ?? error}</Status> : null}
        {children ? (
          <>
            <DropdownMenuSeparator />
            {children}
          </>
        ) : null}
      </DestinationMenu>
    </DropdownMenu>
  )
}
