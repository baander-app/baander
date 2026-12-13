import { useId, useState } from 'react'
import styled from 'styled-components'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { guardMutationCallbacks } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Skeleton } from '@/shared/components/ui/skeleton'
import type { PartyRoomResource } from '@/shared/api-client/gen/endpoints'
import { useAdminPartyRooms, useDeletePartyRoom } from '../../hooks/use-admin-party-rooms'

const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const Heading = styled.h2`
  margin: 0;
  ${textRole('title')}
  color: var(--color-foreground);
`

const Subtitle = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const RoomList = styled.ul`
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const RoomRow = styled.li`
  display: flex;
  align-items: center;
  gap: 1rem;
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 0.5rem 1rem;
`

const RoomText = styled.div`
  display: flex;
  flex: 1;
  min-width: 0;
  flex-direction: column;
`

const RoomName = styled(ContentText)`
  overflow-wrap: anywhere;
`

const Facts = styled.dl`
  display: flex;
  flex-wrap: wrap;
  gap: 0 1.5rem;
`

const Fact = styled.div`
  display: flex;
  gap: 0.5rem;
`

const FactLabel = styled.dt`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const FactValue = styled.dd`
  ${textRole('caption')}
  min-width: 0;
`

const RowPlaceholder = styled(Skeleton)`
  height: 3.5rem;
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
`

const MutedText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const FailureText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

function RoomItem({ room, onDelete }: { room: PartyRoomResource; onDelete: () => void }) {
  const { t } = useTranslation()
  return (
    <RoomRow>
      <RoomText>
        <RoomName textRole="body" text={room.name} />
        <Facts>
          <Fact>
            <FactLabel>{t('admin.parties.rooms.owner')}</FactLabel>
            <FactValue>
              <ContentText element="span" textRole="caption" text={room.ownerName} />
            </FactValue>
          </Fact>
          <Fact>
            <FactLabel>{t('admin.parties.rooms.party')}</FactLabel>
            <FactValue>
              {room.runningPartyId === null ? t('admin.parties.rooms.waiting') : t('admin.parties.rooms.running')}
            </FactValue>
          </Fact>
        </Facts>
      </RoomText>
      <Button
        variant="outline"
        size="sm"
        aria-label={t('admin.parties.rooms.delete.actionLabel', { name: room.name })}
        onClick={onDelete}
      >
        {t('admin.parties.rooms.delete.action')}
      </Button>
    </RoomRow>
  )
}

function DeleteRoomConfirmation({ room, onDone }: { room: PartyRoomResource; onDone: () => void }) {
  const { t } = useTranslation()
  const deleteRoom = useDeletePartyRoom()
  const failure = deleteRoom.error
    ? t('admin.parties.rooms.delete.failed', { reason: parseApiError(deleteRoom.error, t('admin.unknownError')).message })
    : null

  const confirm = () => {
    deleteRoom.mutate(room.publicId, guardMutationCallbacks({ onSuccess: onDone }))
  }

  return (
    <>
      <DialogHeader>
        <DialogTitle>{t('admin.parties.rooms.delete.title')}</DialogTitle>
        <ContentText textRole="body" element="p" text={room.name} />
        <DialogDescription>{t('admin.parties.rooms.delete.description')}</DialogDescription>
      </DialogHeader>
      {failure && <FailureText role="alert">{failure}</FailureText>}
      <DialogFooter>
        <Button variant="outline" onClick={onDone}>{t('common.cancel')}</Button>
        <Button variant="destructive" onClick={confirm} disabled={deleteRoom.isPending}>
          {deleteRoom.isPending ? t('admin.parties.rooms.delete.pending') : t('admin.parties.rooms.delete.confirm')}
        </Button>
      </DialogFooter>
    </>
  )
}

interface DeleteDialogState {
  room: PartyRoomResource
  open: boolean
}

/** Every party room with its owner and whether a party runs in it; a super admin deletes one after confirming. */
export function PartyRoomsSection() {
  const { t } = useTranslation()
  const headingId = useId()
  const rooms = useAdminPartyRooms()
  const [dialog, setDialog] = useState<DeleteDialogState | null>(null)

  const handleDialogOpenChange = (open: boolean) => {
    setDialog((current) => current && { ...current, open })
  }

  const close = () => handleDialogOpenChange(false)

  return (
    <Section aria-labelledby={headingId}>
      <div>
        <Heading id={headingId}>{t('admin.parties.rooms.title')}</Heading>
        <Subtitle>{t('admin.parties.rooms.subtitle')}</Subtitle>
      </div>

      {rooms.isPending ? (
        <RoomList aria-busy="true" aria-label={t('admin.parties.rooms.loading')}>
          <RowPlaceholder />
          <RowPlaceholder />
        </RoomList>
      ) : rooms.data === undefined ? (
        <div>
          <ErrorText role="alert">{t('admin.parties.rooms.loadFailed')}</ErrorText>
          <Button variant="ghost" onClick={() => rooms.refetch()} disabled={rooms.isFetching}>
            {t('common.retry')}
          </Button>
        </div>
      ) : rooms.data.length === 0 ? (
        <MutedText>{t('admin.parties.rooms.empty')}</MutedText>
      ) : (
        <RoomList>
          {rooms.data.map((room) => (
            <RoomItem
              key={room.publicId}
              room={room}
              onDelete={() => setDialog({ room, open: true })}
            />
          ))}
        </RoomList>
      )}

      <Dialog open={dialog?.open ?? false} onOpenChange={handleDialogOpenChange}>
        <DialogContent>
          {dialog !== null && (
            <DeleteRoomConfirmation key={dialog.room.publicId} room={dialog.room} onDone={close} />
          )}
        </DialogContent>
      </Dialog>
    </Section>
  )
}
