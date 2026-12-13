import { useEffect } from 'react'
import { toast } from 'sonner'
import styled from 'styled-components'
import type { PartyRoomResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePartyRooms } from '../hooks/use-party-rooms'
import {
  isOwnPartyNotice,
  isPartyRefusal,
  ownPartyNoticeMessage,
  partyRefusalMessage,
} from '../refusal-messages'
import { confirmPartySwitch, requestPartyEntry } from '../services/party-entry'
import { usePartyEntryStore, type PartyRoomChoice } from '../stores/party-entry-store'
import { usePartyStore } from '../stores/party-store'

/** Asks before a join or a start takes the user out of the party they are in. */
function PartySwitchPrompt() {
  const { t } = useTranslation()
  const pending = usePartyEntryStore(state => state.pendingSwitch)
  const dismiss = usePartyEntryStore(state => state.dismissSwitch)
  const joining = pending?.entry.action === 'join'

  return (
    <Dialog
      open={pending !== null}
      onOpenChange={open => {
        if (!open) {
          dismiss()
        }
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(joining ? 'party.entry.switch.joinTitle' : 'party.entry.switch.startTitle')}</DialogTitle>
          <DialogDescription>{t('party.entry.switch.body')}</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="ghost" onClick={dismiss}>{t('party.entry.switch.cancel')}</Button>
          <Button onClick={confirmPartySwitch}>
            {t(joining ? 'party.entry.switch.join' : 'party.entry.switch.start')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

const RoomList = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const RoomRow = styled.li`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  min-height: 3rem;
`

const RoomName = styled(ContentText)`
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

const ChoiceText = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ChoiceError = styled.p`
  margin: 0;
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

function RoomChoices({ choice, dismiss }: { choice: PartyRoomChoice; dismiss: () => void }) {
  const { t } = useTranslation()
  const rooms = usePartyRooms()

  // The tap on Start is the gesture the browser needs to start the party's playback here.
  const start = (room: PartyRoomResource) => {
    dismiss()
    requestPartyEntry({
      entry: {
        action: 'start',
        kind: choice.kind,
        item: choice.item,
        roomId: room.publicId,
      },
      onEntered: choice.onEntered,
      onFailed: choice.onFailed,
    })
  }

  if (rooms.isPending) {
    return <ChoiceText role="status">{t('party.rooms.start.loading')}</ChoiceText>
  }
  if (rooms.isError) {
    return (
      <div role="alert">
        <ChoiceError>{t('party.rooms.start.failed')}</ChoiceError>
        <Button variant="ghost" onClick={() => { rooms.refetch().catch(() => undefined) }}>
          {t('party.entry.retry')}
        </Button>
      </div>
    )
  }
  if (rooms.data.length === 0) {
    return <ChoiceText>{t('party.rooms.empty')}</ChoiceText>
  }
  return (
    <RoomList>
      {rooms.data.map(room => (
        <RoomRow key={room.publicId}>
          <RoomName element="span" textRole="body" text={room.name} />
          <Button
            size="sm"
            aria-label={t('party.rooms.start.startLabel', { name: room.name })}
            onClick={() => start(room)}
          >
            {t('party.rooms.start.start')}
          </Button>
        </RoomRow>
      ))}
    </RoomList>
  )
}

/**
 * Asks which of the user's rooms a party starts in. The room remembers who its parties invite, and
 * a room that already runs a party refuses the start with its reason.
 */
function PartyRoomChoicePrompt() {
  const { t } = useTranslation()
  const choice = usePartyEntryStore(state => state.roomChoice)
  const dismiss = usePartyEntryStore(state => state.dismissRoomChoice)

  return (
    <Dialog
      open={choice !== null}
      onOpenChange={open => {
        if (!open) {
          dismiss()
        }
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {t(choice?.kind === 'jam' ? 'party.rooms.start.jamTitle' : 'party.rooms.start.watchPartyTitle')}
          </DialogTitle>
          <DialogDescription>{t('party.rooms.start.body')}</DialogDescription>
        </DialogHeader>
        {choice !== null && <RoomChoices choice={choice} dismiss={dismiss} />}
        <DialogFooter>
          <Button variant="ghost" onClick={dismiss}>{t('party.rooms.start.cancel')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/**
 * Tells the user why their own part in a party ended, and what a party refused over the socket.
 * The other members hear of a removal from the party panel; an ended party opens its recap.
 */
function usePartyOwnNotices(): void {
  const { t } = useTranslation()

  useEffect(() => usePartyStore.subscribe((state, previous) => {
    const notice = state.notice
    if (notice !== null && notice !== previous.notice && isOwnPartyNotice(notice.notice)
      && notice.notice !== 'party_ended' && notice.notice !== 'party_ended_by_administrator') {
      toast.error(ownPartyNoticeMessage(notice.notice, t))
    }
    const refusal = state.refusal
    if (refusal !== null && refusal !== previous.refusal && isPartyRefusal(refusal.reason)) {
      toast.error(partyRefusalMessage(refusal.reason, t))
    }
  }), [t])
}

/** The prompts and notices that come with joining and starting parties, mounted once in the app shell. */
export function PartyEntryPrompts() {
  usePartyOwnNotices()
  return (
    <>
      <PartyRoomChoicePrompt />
      <PartySwitchPrompt />
    </>
  )
}
