import { useEffect, useId, useState } from 'react'
import styled from 'styled-components'
import {
  useGetPartyInvitationIndex,
  useGetPartyPeopleSearch,
  type PartyInvitationResource,
  type PartyPersonResource,
  type PartySessionResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { useTranslation } from '@/shared/i18n'
import { useClipboardCopy } from '@/shared/hooks/use-clipboard-copy'
import { textRole } from '@/shared/theme'
import { useInvitationChange } from '../hooks/use-invitation-change'
import { partyLink, partyMembers } from '../party-state'
import { inviteToParty } from '../services/party-actions'
import { PartyInvitedPeople } from './PartyInvitedPeople'
import {
  ErrorText,
  ItemList,
  ItemName,
  ItemRow,
  ItemText,
  Muted,
  PanelSection,
  SectionLabel,
} from './party-styles'

/** The search asks the server once typing pauses this long. */
const SEARCH_DELAY_MS = 250
/** The server finds nobody for a shorter query. */
const MIN_QUERY_LENGTH = 2

const LinkRow = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

const LinkField = styled(Input)`
  flex: 1;
  min-width: 0;
`

const FieldLabel = styled.label`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

function useDebounced(value: string): string {
  const [settled, setSettled] = useState(value)
  useEffect(() => {
    const timer = window.setTimeout(() => setSettled(value), SEARCH_DELAY_MS)
    return () => window.clearTimeout(timer)
  }, [value])
  return settled
}

interface PersonRowProps {
  sessionId: string
  person: PartyPersonResource
  inParty: boolean
  /** Whether the person holds an invitation they have not declined. */
  invited: boolean
}

function PersonRow({ sessionId, person, inParty, invited }: PersonRowProps) {
  const { t } = useTranslation()
  const { pending, failure, run } = useInvitationChange(sessionId)

  const invite = () => run(
    () => inviteToParty(sessionId, person.userId),
    t('party.invite.failed', { name: person.displayName }),
  )

  return (
    <ItemRow>
      <ItemText>
        <ItemName element="span" textRole="body-sm" text={person.displayName} />
        {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}
      </ItemText>
      {inParty ? (
        <Muted>{t('party.invite.inParty')}</Muted>
      ) : (
        <Button
          size="xs"
          variant="outline"
          disabled={pending || invited}
          onClick={invite}
        >
          {invited ? t('party.invite.invited') : t('party.invite.invite')}
        </Button>
      )}
    </ItemRow>
  )
}

interface PeopleSearchProps {
  sessionId: string
  memberIds: ReadonlySet<string | undefined>
  invitations: PartyInvitationResource[]
}

function PeopleSearch({ sessionId, memberIds, invitations }: PeopleSearchProps) {
  const { t } = useTranslation()
  const inputId = useId()
  const [query, setQuery] = useState('')
  const settled = useDebounced(query.trim())
  const searching = settled.length >= MIN_QUERY_LENGTH
  const people = useGetPartyPeopleSearch({ q: settled }, { query: { enabled: searching } })
  const invitedIds = new Set(invitations
    .filter(invitation => invitation.declinedAt === null)
    .map(invitation => invitation.userId))
  const found = people.data?.data ?? []

  return (
    <>
      <FieldLabel htmlFor={inputId}>{t('party.invite.search')}</FieldLabel>
      <Input
        id={inputId}
        type="search"
        autoComplete="off"
        value={query}
        onChange={event => setQuery(event.target.value)}
      />
      {!searching && <Muted>{t('party.invite.searchHint')}</Muted>}
      {searching && people.isPending && <Muted role="status">{t('party.invite.searching')}</Muted>}
      {searching && people.isError && <ErrorText role="alert">{t('party.invite.searchFailed')}</ErrorText>}
      {searching && people.isSuccess && found.length === 0 && <Muted>{t('party.invite.noMatches')}</Muted>}
      {searching && found.length > 0 && (
        <ItemList aria-label={t('party.invite.search')}>
          {found.map(person => (
            <PersonRow
              key={person.userId}
              sessionId={sessionId}
              person={person}
              inParty={memberIds.has(person.userId)}
              invited={invitedIds.has(person.userId)}
            />
          ))}
        </ItemList>
      )}
    </>
  )
}

/** The host's search for people to invite, over the list of those who were invited and are not in the party. */
function HostInvitations({ party }: { party: PartySessionResource }) {
  const { t } = useTranslation()
  const sent = useGetPartyInvitationIndex(party.publicId)
  const invitations = sent.data?.data ?? []
  const memberIds = new Set(partyMembers(party).map(member => member.userId))
  // The socket tells of a join before the list is read again.
  const awaited = invitations.filter(invitation => !invitation.inParty && !memberIds.has(invitation.userId))

  return (
    <>
      <PeopleSearch sessionId={party.publicId} memberIds={memberIds} invitations={awaited} />
      <PartyInvitedPeople sessionId={party.publicId} invitations={awaited} />
      {sent.isError && (
        <div role="alert">
          <ErrorText>{t('party.invite.sentFailed')}</ErrorText>
          <Button size="xs" variant="ghost" onClick={() => sent.refetch()}>{t('party.entry.retry')}</Button>
        </div>
      )}
    </>
  )
}

interface PartyInviteProps {
  party: PartySessionResource
  /** Only the host invites by name; every member can pass the link on. */
  isHost: boolean
}

/** The party link to copy, and for the host a search of people to invite by name and the people invited. */
export function PartyInvite({ party, isHost }: PartyInviteProps) {
  const { t } = useTranslation()
  const linkId = useId()
  const { state: copy, copy: copyText } = useClipboardCopy()
  const link = partyLink(party.publicId)

  const copyLink = () => copyText(link)

  return (
    <PanelSection aria-label={t('party.invite.title')}>
      <SectionLabel>{t('party.invite.title')}</SectionLabel>
      <FieldLabel htmlFor={linkId}>{t('party.invite.link')}</FieldLabel>
      <LinkRow>
        <LinkField id={linkId} readOnly value={link} onFocus={event => event.currentTarget.select()} />
        <Button size="sm" variant="outline" onClick={copyLink}>
          {copy === 'copied' ? t('party.invite.copied') : t('party.invite.copy')}
        </Button>
      </LinkRow>
      {copy === 'failed' && <ErrorText role="alert">{t('party.invite.copyFailed')}</ErrorText>}
      {isHost && <HostInvitations party={party} />}
    </PanelSection>
  )
}
