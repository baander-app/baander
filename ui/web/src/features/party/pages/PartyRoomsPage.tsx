import { useId, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import {
  deletePartyRoomDelete,
  deletePartyRoomMemberRemove,
  patchPartyRoomRename,
  postPartyRoomCreate,
  useGetPartyRoomMemberIndex,
  type PartyRoomMemberResource,
  type PartyRoomResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useTranslation } from '@/shared/i18n'
import { useClipboardCopy } from '@/shared/hooks/use-clipboard-copy'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useHostingPermission } from '../hooks/use-may-host'
import { usePartyRequest } from '../hooks/use-party-request'
import { usePartyRooms, useRereadPartyRooms } from '../hooks/use-party-rooms'
import { PARTY_INVITATIONS_ROUTE, partyRoomRoute } from '../party-route'
import { partyRoomLink } from '../party-state'

/** The longest room name the server accepts. */
const MAX_NAME_LENGTH = 100

const Page = styled.section`
  display: grid;
  align-content: start;
  gap: var(--space-lg);
  max-width: 40rem;
  padding: var(--space-lg);
`

const Header = styled.header`
  display: grid;
  gap: var(--space-xs);
`

const TitleRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);
`

const Title = styled.h1`
  margin: 0;
  ${textRole('title-lg')}
  color: var(--color-foreground);
`

const InvitationsLink = styled(Link)`
  text-decoration: none;
`

const Muted = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  margin: 0;
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const NameForm = styled.form`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

const NameField = styled(Input)`
  flex: 1;
  height: 2.5rem;
  ${textRole('body')}
`

const List = styled.ul`
  display: grid;
  gap: var(--space-md);
  margin: 0;
  padding: 0;
  list-style: none;
`

const Room = styled.li`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background: var(--color-card);
`

const RoomLine = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

const RoomText = styled.div`
  display: grid;
  flex: 1;
  min-width: 12rem;
`

const RoomName = styled(Link)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
`

const RoomState = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const People = styled.section`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

const PeopleLabel = styled.h3`
  margin: 0;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const PeopleList = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Person = styled.li`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  min-height: 2.5rem;
`

const PersonName = styled(ContentText)`
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

const LoadingRows = styled.div`
  display: grid;
  gap: var(--space-md);
`

const RowSkeleton = styled(Skeleton)`
  height: 6rem;
  border-radius: var(--radius-lg);
`

/** A name field with a button; it sends the trimmed name and keeps a failure's message. */
function RoomNameForm({ label, initialName = '', submit, submitLabel, pendingLabel, onCancel, onDone }: {
  label: string
  initialName?: string
  submit: (name: string) => Promise<void>
  submitLabel: string
  pendingLabel: string
  onCancel?: () => void
  onDone: () => void
}) {
  const { t } = useTranslation()
  const [name, setName] = useState(initialName)
  const request = usePartyRequest()
  const trimmed = name.trim()

  const send = (event: FormEvent) => {
    event.preventDefault()
    if (trimmed === '') {
      return
    }
    request.run(async () => {
      await submit(trimmed)
      onDone()
    })
  }

  return (
    <div>
      <NameForm onSubmit={send}>
        <NameField
          aria-label={label}
          placeholder={label}
          value={name}
          maxLength={MAX_NAME_LENGTH}
          onChange={event => setName(event.target.value)}
        />
        <Button type="submit" disabled={request.pending || trimmed === ''}>
          {request.pending ? pendingLabel : submitLabel}
        </Button>
        {onCancel !== undefined && (
          <Button type="button" variant="ghost" onClick={onCancel}>{t('party.rooms.cancel')}</Button>
        )}
      </NameForm>
      {request.failure !== null && <ErrorText role="alert">{request.failure}</ErrorText>}
    </div>
  )
}

function CreateRoom() {
  const { t } = useTranslation()
  const reread = useRereadPartyRooms()
  const [created, setCreated] = useState(0)

  return (
    <RoomNameForm
      key={created}
      label={t('party.rooms.nameLabel')}
      submit={async name => {
        await postPartyRoomCreate({ name })
        await reread()
      }}
      submitLabel={t('party.rooms.create')}
      pendingLabel={t('party.rooms.creating')}
      onDone={() => setCreated(count => count + 1)}
    />
  )
}

function RememberedPerson({ roomId, person, onForgotten }: {
  roomId: string
  person: PartyRoomMemberResource
  onForgotten: () => Promise<unknown>
}) {
  const { t } = useTranslation()
  const request = usePartyRequest()

  const forget = () => {
    request.run(async () => {
      await deletePartyRoomMemberRemove(roomId, person.userId)
      await onForgotten()
    })
  }

  return (
    <Person>
      <PersonName element="span" textRole="body" text={person.displayName} />
      <Button
        size="sm"
        variant="ghost"
        aria-label={t('party.rooms.people.forgetLabel', { name: person.displayName })}
        disabled={request.pending}
        onClick={forget}
      >
        {t('party.rooms.people.forget')}
      </Button>
      {request.failure !== null && <ErrorText role="alert">{request.failure}</ErrorText>}
    </Person>
  )
}

/** The people the room remembers: everyone invited to one of its parties joins the later ones from its link. */
function RememberedPeople({ roomId }: { roomId: string }) {
  const { t } = useTranslation()
  const labelId = useId()
  const people = useGetPartyRoomMemberIndex(roomId, {
    query: {
      retry: false,
    },
  })
  const reread = () => people.refetch()
  const rows = people.data?.data ?? []

  return (
    <People aria-labelledby={labelId}>
      <PeopleLabel id={labelId}>{t('party.rooms.people.title')}</PeopleLabel>
      {people.isPending && <Muted role="status">{t('party.rooms.people.loading')}</Muted>}
      {people.isError && (
        <div role="alert">
          <ErrorText>{t('party.rooms.people.failed')}</ErrorText>
          <Button variant="ghost" onClick={() => { reread().catch(() => undefined) }}>{t('party.entry.retry')}</Button>
        </div>
      )}
      {people.isSuccess && rows.length === 0 && <Muted>{t('party.rooms.people.empty')}</Muted>}
      {rows.length > 0 && (
        <PeopleList>
          {rows.map(person => (
            <RememberedPerson key={person.userId} roomId={roomId} person={person} onForgotten={reread} />
          ))}
        </PeopleList>
      )}
    </People>
  )
}

function DeleteRoom({ room, open, onOpenChange }: {
  room: PartyRoomResource
  open: boolean
  onOpenChange: (open: boolean) => void
}) {
  const { t } = useTranslation()
  const reread = useRereadPartyRooms()
  const request = usePartyRequest()

  const confirm = () => {
    request.run(async () => {
      await deletePartyRoomDelete(room.publicId)
      onOpenChange(false)
      await reread()
    })
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('party.rooms.deleteTitle', { name: room.name })}</DialogTitle>
          <DialogDescription>{t('party.rooms.deleteBody')}</DialogDescription>
        </DialogHeader>
        {request.failure !== null && <ErrorText role="alert">{request.failure}</ErrorText>}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t('party.rooms.cancel')}</Button>
          <Button variant="destructive" disabled={request.pending} onClick={confirm}>
            {request.pending ? t('party.rooms.deleting') : t('party.rooms.deleteConfirm')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function RoomRow({ room }: { room: PartyRoomResource }) {
  const { t } = useTranslation()
  const reread = useRereadPartyRooms()
  const [renaming, setRenaming] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const { state: copy, copy: copyText } = useClipboardCopy()
  const copyLink = () => copyText(partyRoomLink(room.publicId))

  return (
    <Room>
      {renaming
        ? (
            <RoomNameForm
              label={t('party.rooms.newName')}
              initialName={room.name}
              submit={async name => {
                await patchPartyRoomRename(room.publicId, { name })
                await reread()
              }}
              submitLabel={t('party.rooms.save')}
              pendingLabel={t('party.rooms.saving')}
              onCancel={() => setRenaming(false)}
              onDone={() => setRenaming(false)}
            />
          )
        : (
            <RoomLine>
              <RoomText>
                <RoomName to={partyRoomRoute(room.publicId)}>
                  <ContentText element="span" textRole="subtitle" text={room.name} />
                </RoomName>
                <RoomState>
                  {room.runningPartyId === null ? t('party.rooms.waiting') : t('party.rooms.running')}
                </RoomState>
              </RoomText>
              <Button
                size="sm"
                variant="secondary"
                aria-label={t('party.rooms.copyLabel', { name: room.name })}
                onClick={() => { copyLink().catch(() => undefined) }}
              >
                {copy === 'copied' ? t('party.rooms.copied') : t('party.rooms.copyLink')}
              </Button>
              <Button
                size="sm"
                variant="ghost"
                aria-label={t('party.rooms.renameLabel', { name: room.name })}
                onClick={() => setRenaming(true)}
              >
                {t('party.rooms.rename')}
              </Button>
              <Button
                size="sm"
                variant="ghost"
                aria-label={t('party.rooms.deleteLabel', { name: room.name })}
                onClick={() => setDeleting(true)}
              >
                {t('party.rooms.delete')}
              </Button>
            </RoomLine>
          )}
      {copy === 'failed' && <ErrorText role="alert">{t('party.rooms.copyFailed')}</ErrorText>}
      <RememberedPeople roomId={room.publicId} />
      <DeleteRoom room={room} open={deleting} onOpenChange={setDeleting} />
    </Room>
  )
}

/**
 * The party rooms the user owns. A user who may host parties creates them here; every owner
 * renames and deletes their rooms, copies a room's link, and forgets the people a room remembers.
 */
export function PartyRoomsPage() {
  const { t } = useTranslation()
  const permission = useHostingPermission()
  const { mayHost } = permission
  const rooms = usePartyRooms()
  const rows = rooms.data ?? []

  return (
    <Page>
      <Header>
        <TitleRow>
          <Title>{t('party.rooms.title')}</Title>
          <Button asChild size="sm" variant="secondary">
            <InvitationsLink to={PARTY_INVITATIONS_ROUTE}>{t('party.entry.invitations.title')}</InvitationsLink>
          </Button>
        </TitleRow>
        <Muted>{t('party.rooms.intro')}</Muted>
      </Header>

      {mayHost && <CreateRoom />}

      {permission.isError && (
        <div role="alert">
          <ErrorText>{t('party.rooms.permissionFailed')}</ErrorText>
          <Button variant="ghost" onClick={() => { permission.refetch().catch(() => undefined) }}>{t('party.entry.retry')}</Button>
        </div>
      )}

      {(rooms.isPending || (rows.length === 0 && permission.isPending)) && (
        <LoadingRows role="status" aria-busy="true" aria-label={t('party.rooms.loading')}>
          <RowSkeleton />
          <RowSkeleton />
        </LoadingRows>
      )}

      {rooms.isError && (
        <div role="alert">
          <ErrorText>{t('party.rooms.failed')}</ErrorText>
          <Button variant="ghost" onClick={() => { rooms.refetch().catch(() => undefined) }}>{t('party.entry.retry')}</Button>
        </div>
      )}

      {rooms.isSuccess && rows.length === 0 && !permission.isPending && !permission.isError && (
        <Muted>{mayHost ? t('party.rooms.empty') : t('party.entry.refusal.party_may_not_host')}</Muted>
      )}

      {rows.length > 0 && (
        <List>
          {rows.map(room => <RoomRow key={room.publicId} room={room} />)}
        </List>
      )}
    </Page>
  )
}
