import { useEffect, useId, useState } from 'react'
import styled from 'styled-components'
import { useGetPartyPeopleSearch, type PartyPersonResource, type PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { partyLink, partyMembers } from '../party-state'
import { inviteToParty } from '../services/party-actions'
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

type InviteStatus = 'pending' | 'invited' | 'failed'

interface PersonRowProps {
  sessionId: string
  person: PartyPersonResource
  inParty: boolean
}

function PersonRow({ sessionId, person, inParty }: PersonRowProps) {
  const { t } = useTranslation()
  const [status, setStatus] = useState<InviteStatus | null>(null)

  const invite = async () => {
    setStatus('pending')
    try {
      await inviteToParty(sessionId, person.userId)
      setStatus('invited')
    } catch {
      setStatus('failed')
    }
  }

  return (
    <ItemRow>
      <ItemText>
        <ItemName element="span" textRole="body-sm" text={person.displayName} />
        {status === 'failed' && <ErrorText role="alert">{t('party.invite.failed', { name: person.displayName })}</ErrorText>}
      </ItemText>
      {inParty ? (
        <Muted>{t('party.invite.inParty')}</Muted>
      ) : (
        <Button
          size="xs"
          variant="outline"
          disabled={status === 'pending' || status === 'invited'}
          onClick={invite}
        >
          {status === 'invited' ? t('party.invite.invited') : t('party.invite.invite')}
        </Button>
      )}
    </ItemRow>
  )
}

function PeopleSearch({ party }: { party: PartySessionResource }) {
  const { t } = useTranslation()
  const inputId = useId()
  const [query, setQuery] = useState('')
  const settled = useDebounced(query.trim())
  const searching = settled.length >= MIN_QUERY_LENGTH
  const people = useGetPartyPeopleSearch({ q: settled }, { query: { enabled: searching } })
  const members = new Set(partyMembers(party).map(member => member.userId))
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
              sessionId={party.publicId}
              person={person}
              inParty={members.has(person.userId)}
            />
          ))}
        </ItemList>
      )}
    </>
  )
}

interface PartyInviteProps {
  party: PartySessionResource
  /** Only the host invites by name; every member can pass the link on. */
  isHost: boolean
}

/** The party link to copy, and for the host a search of people to invite by name. */
export function PartyInvite({ party, isHost }: PartyInviteProps) {
  const { t } = useTranslation()
  const linkId = useId()
  const [copy, setCopy] = useState<'copied' | 'failed' | null>(null)
  const link = partyLink(party.publicId)

  const copyLink = async () => {
    try {
      await navigator.clipboard.writeText(link)
      setCopy('copied')
    } catch {
      setCopy('failed')
    }
  }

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
      {isHost && <PeopleSearch party={party} />}
    </PanelSection>
  )
}
