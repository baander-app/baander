import { useCallback, useEffect, useId, useRef } from 'react'
import { useParams } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import styled from 'styled-components'
import {
  getGetPartyRoomPreviewQueryKey,
  useGetPartyRoomPreview,
  useGetPartyRoomRecaps,
  type GetPartyRoomPreview200,
  type PartyLinkPreviewResource,
  type PartyRoomPastPartyResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { PartyMemberHome } from '../components/PartyMemberHome'
import {
  NamedLine,
  PartyLinkFailed,
  PartyLinkLoading,
  PartyStanding,
} from '../components/PartyLinkStanding'
import {
  LinkActions,
  LinkBody,
  LinkError,
  LinkHeader,
  LinkMuted,
  LinkPage,
  LinkText,
} from '../components/party-link-styles'
import { useMayHostParties } from '../hooks/use-may-host'
import { usePartyRooms } from '../hooks/use-party-rooms'
import { useRequestLapse, useStandingNotices } from '../hooks/use-party-standing'
import { openPartyView } from '../services/party-view'
import { usePartyViewStore } from '../stores/party-view-store'

const RoomTitle = styled(ContentText)`
  margin: 0;
  color: var(--color-foreground);
`

const RoomParty = styled.div`
  display: grid;
  gap: var(--space-lg);
  min-width: 0;
`

const PartyHeading = styled.h2`
  margin: 0;
  ${textRole('subtitle')}
  color: var(--color-foreground);
`

const Past = styled.section`
  display: grid;
  gap: var(--space-sm);
  min-width: 0;
`

const PastLabel = styled.h2`
  margin: 0;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const PastList = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const PastRow = styled.li`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  min-height: 3rem;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
`

const PastText = styled.div`
  display: grid;
  flex: 1;
  min-width: 0;
`

const PastKind = styled.span`
  ${textRole('body')}
  color: var(--color-foreground);
`

const PastWhen = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

/** Reads the room again whenever the window takes focus, so a party that started meanwhile shows at once. */
function useRereadOnFocus(reread: () => Promise<unknown>): void {
  useEffect(() => {
    const focused = () => {
      reread().catch(() => undefined)
    }
    window.addEventListener('focus', focused)
    return () => window.removeEventListener('focus', focused)
  }, [reread])
}

/** Whether the signed-in user owns the room; only a user who may host starts parties in it. */
function useStartsPartiesIn(roomId: string): boolean {
  const mayHost = useMayHostParties()
  const rooms = usePartyRooms(mayHost)
  return mayHost && (rooms.data?.some(room => room.publicId === roomId) ?? false)
}

function PastParty({ party }: { party: PartyRoomPastPartyResource }) {
  const { t } = useTranslation()
  const interfaceLanguage = useInterfaceLanguage()
  const ended = new Intl.DateTimeFormat(interfaceLanguage, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(party.endedAt))

  const showRecap = () => {
    usePartyViewStore.getState().showRecap({
      sessionId: party.publicId,
      endedByAdministrator: party.endedByAdministrator,
    })
    openPartyView()
  }

  return (
    <PastRow>
      <PastText>
        <PastKind>{t(`party.kind.${party.kind}`)}</PastKind>
        <PastWhen>{t('party.rooms.link.pastEnded', { date: ended })}</PastWhen>
      </PastText>
      <Button size="sm" variant="secondary" onClick={showRecap}>{t('party.entry.showRecap')}</Button>
    </PastRow>
  )
}

/**
 * The room's ended parties whose recap the user reads, the latest first. They are read again when
 * the room's party changes, since a party that ended joins them; nothing shows while there are none.
 */
function PastParties({ roomId, runningPartyId }: { roomId: string; runningPartyId: string | null }) {
  const { t } = useTranslation()
  const labelId = useId()
  const recaps = useGetPartyRoomRecaps(roomId, {
    query: {
      retry: false,
    },
  })
  const { refetch } = recaps
  const shownParty = useRef(runningPartyId)

  useEffect(() => {
    if (shownParty.current !== runningPartyId) {
      shownParty.current = runningPartyId
      refetch().catch(() => undefined)
    }
  }, [runningPartyId, refetch])

  if (recaps.isError) {
    return (
      <Past role="alert">
        <LinkError>{t('party.rooms.link.pastFailed')}</LinkError>
        <LinkActions>
          <Button variant="ghost" onClick={() => { refetch().catch(() => undefined) }}>{t('party.entry.retry')}</Button>
        </LinkActions>
      </Past>
    )
  }
  const parties = recaps.data?.data ?? []
  if (parties.length === 0) {
    return null
  }
  return (
    <Past aria-labelledby={labelId}>
      <PastLabel id={labelId}>{t('party.rooms.link.past')}</PastLabel>
      <PastList>
        {parties.map(party => <PastParty key={party.publicId} party={party} />)}
      </PastList>
    </Past>
  )
}

function WaitingRoom({ roomId }: { roomId: string }) {
  const { t } = useTranslation()
  const owner = useStartsPartiesIn(roomId)
  return (
    <LinkBody>
      <LinkText>{t('party.rooms.link.waiting')}</LinkText>
      {owner && <LinkMuted>{t('party.rooms.link.ownerHint')}</LinkMuted>}
    </LinkBody>
  )
}

interface RunningPartyProps {
  party: PartyLinkPreviewResource
  reread: () => Promise<unknown>
  show: (preview: PartyLinkPreviewResource) => void
}

function RunningParty({ party, reread, show }: RunningPartyProps) {
  const { t } = useTranslation()
  return (
    <>
      <LinkHeader>
        <PartyHeading>{t(`party.kind.${party.kind}`)}</PartyHeading>
        {party.hostDisplayName === null
          ? <LinkMuted>{t('party.entry.noHost')}</LinkMuted>
          : <NamedLine muted text={t('party.entry.hostedBy', { name: party.hostDisplayName })} />}
      </LinkHeader>
      <PartyStanding preview={party} reread={reread} show={show} />
    </>
  )
}

function PartyRoom({ roomId }: { roomId: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const preview = useGetPartyRoomPreview(roomId, {
    query: {
      retry: false,
    },
  })
  const room = preview.data?.data
  useDocumentTitle(room?.name)
  const party = room?.party ?? null

  const reread = useCallback(() => queryClient.invalidateQueries({
    queryKey: getGetPartyRoomPreviewQueryKey(roomId),
  }), [queryClient, roomId])

  // Where the user stands with the room's party changed by their own request: the room shows it.
  const show = useCallback((next: PartyLinkPreviewResource) => {
    queryClient.setQueryData<GetPartyRoomPreview200>(getGetPartyRoomPreviewQueryKey(roomId), current => (
      current?.data === undefined ? current : { data: { ...current.data, party: next } }
    ))
  }, [queryClient, roomId])

  useRereadOnFocus(reread)
  useStandingNotices(party?.publicId ?? null, reread)
  useRequestLapse(party?.status === 'requested' ? party.requestExpiresAt : null, reread)

  if (preview.isPending) {
    return <PartyLinkLoading />
  }
  if (preview.isError || room === undefined) {
    return <PartyLinkFailed error={preview.error} notFound={t('party.rooms.link.notFound')} retry={() => { preview.refetch().catch(() => undefined) }} />
  }
  if (party?.status === 'member') {
    return <PartyMemberHome publicId={party.publicId} kind={party.kind} />
  }

  return (
    <LinkPage>
      <LinkHeader>
        <RoomTitle element="h1" textRole="title-lg" text={room.name} />
        <NamedLine muted text={t('party.rooms.link.ownedBy', { name: room.ownerName })} />
      </LinkHeader>
      <RoomParty aria-live="polite">
        {party === null
          ? <WaitingRoom roomId={roomId} />
          : <RunningParty party={party} reread={reread} show={show} />}
      </RoomParty>
      <PastParties roomId={roomId} runningPartyId={party?.publicId ?? null} />
    </LinkPage>
  )
}

/**
 * A party room's permanent link. It names the room and its owner and, while no party runs, waits
 * for the next one: the room is read again every few seconds while the page is visible, and when
 * the window takes focus. While a party runs, the page offers what that party's own link offers
 * the user, and a member gets the party itself. The room's past parties open their recaps.
 */
export function PartyRoomPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  return <PartyRoom key={publicId} roomId={publicId} />
}
