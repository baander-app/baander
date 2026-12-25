import { useState } from 'react'
import { isAxiosError } from 'axios'
import styled from 'styled-components'
import {
  deletePartyJoinRequestCancel,
  postPartyJoinRequestAsk,
  type PartyLinkPreviewResource,
  type PartyLinkPreviewResourceBarSource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { ContentText } from '@/shared/typography'
import { usePartyRequest } from '../hooks/use-party-request'
import {
  LinkActions,
  LinkBody,
  LinkError,
  LinkHeader,
  LinkMuted,
  LinkPage,
  LinkText,
} from './party-link-styles'
import { partyRefusalMessage, type PartyRefusalCode } from '../refusal-messages'
import { declineInvitation } from '../services/party-actions'
import { requestPartyEntry } from '../services/party-entry'
import { openPartyView } from '../services/party-view'
import { usePartyViewStore } from '../stores/party-view-store'

const TitleSkeleton = styled(Skeleton)`
  width: 10rem;
  height: 2.25rem;
`

const LineSkeleton = styled(Skeleton)`
  width: 14rem;
  height: 1.5rem;
`

const ButtonSkeleton = styled(Skeleton)`
  width: 7rem;
  height: 2.25rem;
  border-radius: var(--radius-md);
`

const BAR_REFUSALS: Record<NonNullable<PartyLinkPreviewResourceBarSource>, PartyRefusalCode> = {
  declined_by_host: 'party_join_declined',
  removed_by_host: 'party_removed_by_host',
  removed_by_administrator: 'party_removed_by_administrator',
}

/** A line of interface text that carries a person's name, with the script rules the name needs. */
export function NamedLine({ text, muted = false }: { text: string; muted?: boolean }) {
  const interfaceLanguage = useInterfaceLanguage()
  const Line = muted ? LinkMuted : LinkText
  return <Line><ContentText element="span" textRole="body" language={interfaceLanguage} text={text} /></Line>
}

export interface PartyStandingProps {
  preview: PartyLinkPreviewResource
  /** Reads where the user stands again, after a request changed it. */
  reread: () => Promise<unknown>
  show: (preview: PartyLinkPreviewResource) => void
}

function InvitedStanding({ preview, reread, show }: PartyStandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run, fail } = usePartyRequest()
  const [answer, setAnswer] = useState<'join' | 'decline'>('join')

  // The tap on Join is the gesture the browser needs to start the party's playback here.
  const join = () => {
    setAnswer('join')
    run(() => requestPartyEntry({
      entry: {
        action: 'join',
        partyId: preview.publicId,
      },
      onEntered: () => show({
        ...preview,
        status: 'member',
      }),
      onFailed: fail,
    }))
  }

  const decline = () => {
    setAnswer('decline')
    run(async () => {
      await declineInvitation(preview.publicId)
      await reread()
    })
  }

  return (
    <LinkBody>
      <LinkText>{t(preview.invitation === 'declined' ? 'party.entry.declined' : 'party.entry.invited')}</LinkText>
      <LinkActions>
        <Button disabled={pending} onClick={join}>
          {pending && answer === 'join' ? t('party.entry.joining') : t('party.entry.join')}
        </Button>
        {preview.invitation === 'open' && (
          <Button variant="ghost" disabled={pending} onClick={decline}>
            {pending && answer === 'decline' ? t('party.entry.declining') : t('party.entry.decline')}
          </Button>
        )}
      </LinkActions>
      {failure !== null && <LinkError role="alert">{failure}</LinkError>}
    </LinkBody>
  )
}

function CanAskStanding({ preview, show }: PartyStandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run } = usePartyRequest()

  const ask = () => {
    run(async () => {
      const asked = (await postPartyJoinRequestAsk(preview.publicId)).data
      if (asked !== undefined) {
        show(asked)
      }
    })
  }

  return (
    <LinkBody>
      <LinkText>{t('party.entry.canAsk')}</LinkText>
      <LinkActions>
        <Button disabled={pending} onClick={ask}>{pending ? t('party.entry.asking') : t('party.entry.ask')}</Button>
      </LinkActions>
      {failure !== null && <LinkError role="alert">{failure}</LinkError>}
    </LinkBody>
  )
}

function RequestedStanding({ preview, reread }: PartyStandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run } = usePartyRequest()

  const cancel = () => {
    run(async () => {
      await deletePartyJoinRequestCancel(preview.publicId)
      await reread()
    })
  }

  return (
    <LinkBody role="status">
      {preview.hostDisplayName === null
        ? <LinkText>{t('party.entry.waitingForHost')}</LinkText>
        : <NamedLine text={t('party.entry.waitingFor', { name: preview.hostDisplayName })} />}
      <LinkMuted>{t('party.entry.waitingHint')}</LinkMuted>
      <LinkActions>
        <Button variant="ghost" disabled={pending} onClick={cancel}>
          {pending ? t('party.entry.cancelling') : t('party.entry.cancelRequest')}
        </Button>
      </LinkActions>
      {failure !== null && <LinkError role="alert">{failure}</LinkError>}
    </LinkBody>
  )
}

function EndedStanding({ preview }: PartyStandingProps) {
  const { t } = useTranslation()

  const showRecap = () => {
    usePartyViewStore.getState().showRecap({
      sessionId: preview.publicId,
      endedByAdministrator: preview.endedByAdministrator,
    })
    openPartyView()
  }

  return (
    <LinkBody>
      <LinkText>{t(preview.endedByAdministrator ? 'party.entry.endedByAdministrator' : 'party.entry.ended')}</LinkText>
      {preview.recap && (
        <LinkActions>
          <Button variant="secondary" onClick={showRecap}>{t('party.entry.showRecap')}</Button>
        </LinkActions>
      )}
    </LinkBody>
  )
}

function BarredStanding({ preview }: PartyStandingProps) {
  const { t } = useTranslation()
  const refusal = BAR_REFUSALS[preview.barSource ?? 'declined_by_host']
  return (
    <LinkBody>
      <LinkText role="status">{partyRefusalMessage(refusal, t)}</LinkText>
    </LinkBody>
  )
}

/**
 * What a party's link offers the user from where they stand: join with an invitation or decline it, ask to
 * join and wait for the host's answer, read why they are kept out, or see that the party ended.
 * A member gets the party itself, which the page renders instead.
 */
export function PartyStanding(props: PartyStandingProps) {
  switch (props.preview.status) {
    case 'invited':
      return <InvitedStanding {...props} />
    case 'can_ask':
      return <CanAskStanding {...props} />
    case 'requested':
      return <RequestedStanding {...props} />
    case 'barred':
      return <BarredStanding {...props} />
    case 'ended':
      return <EndedStanding {...props} />
    case 'member':
      return null
  }
}

export function PartyLinkLoading() {
  const { t } = useTranslation()
  return (
    <LinkPage role="status" aria-busy="true" aria-label={t('party.entry.loading')}>
      <LinkHeader>
        <TitleSkeleton />
        <LineSkeleton />
      </LinkHeader>
      <ButtonSkeleton />
    </LinkPage>
  )
}

/** A link that leads nowhere says so (`notFound` replaces the party link's wording); any other failure offers to read it again. */
export function PartyLinkFailed({ error, notFound, retry }: { error: unknown; notFound?: string; retry: () => void }) {
  const { t } = useTranslation()
  const missing = isAxiosError(error) && error.response?.status === 404
  return (
    <LinkPage>
      <LinkBody role="alert">
        <LinkError>{missing ? notFound ?? t('party.entry.notFound') : t('party.entry.loadFailed')}</LinkError>
        {!missing && (
          <LinkActions>
            <Button variant="ghost" onClick={retry}>{t('party.entry.retry')}</Button>
          </LinkActions>
        )}
      </LinkBody>
    </LinkPage>
  )
}
