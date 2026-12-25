import { useCallback } from 'react'
import { useParams } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import {
  getGetPartySessionPreviewQueryKey,
  useGetPartySessionPreview,
  type GetPartySessionPreview200,
  type PartyLinkPreviewResource,
} from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { PartyMemberHome } from '../components/PartyMemberHome'
import {
  NamedLine,
  PartyLinkFailed,
  PartyLinkLoading,
  PartyStanding,
} from '../components/PartyLinkStanding'
import { LinkHeader, LinkMuted, LinkPage, LinkTitle } from '../components/party-link-styles'
import { useRequestLapse, useStandingNotices } from '../hooks/use-party-standing'

function PartyLink({ publicId }: { publicId: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const preview = useGetPartySessionPreview(publicId, {
    query: {
      retry: false,
      // The user may have answered in the list of invitations since the link was last open.
      gcTime: 0,
    },
  })
  const data = preview.data?.data

  const reread = useCallback(() => queryClient.invalidateQueries({
    queryKey: getGetPartySessionPreviewQueryKey(publicId),
  }), [queryClient, publicId])

  const show = useCallback((next: PartyLinkPreviewResource) => {
    queryClient.setQueryData<GetPartySessionPreview200>(getGetPartySessionPreviewQueryKey(publicId), { data: next })
  }, [queryClient, publicId])

  useStandingNotices(publicId, reread)
  useRequestLapse(data?.status === 'requested' ? data.requestExpiresAt : null, reread)

  if (preview.isPending) {
    return <PartyLinkLoading />
  }
  if (preview.isError || data === undefined) {
    return <PartyLinkFailed error={preview.error} retry={() => { preview.refetch().catch(() => undefined) }} />
  }
  if (data.status === 'member') {
    return <PartyMemberHome publicId={data.publicId} kind={data.kind} />
  }

  return (
    <LinkPage>
      <LinkHeader>
        <LinkTitle>{t(`party.kind.${data.kind}`)}</LinkTitle>
        {data.hostDisplayName === null
          ? <LinkMuted>{t('party.entry.noHost')}</LinkMuted>
          : <NamedLine muted text={t('party.entry.hostedBy', { name: data.hostDisplayName })} />}
      </LinkHeader>
      <PartyStanding preview={data} reread={reread} show={show} />
    </LinkPage>
  )
}

/**
 * The party's link. It shows anyone signed in the host's name and the party's kind, and what they
 * can do from where they stand: join with an invitation, ask to join and wait for the host's
 * answer, read why they are kept out, or see that the party ended. A member gets the party itself.
 */
export function PartyLinkPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  return <PartyLink key={publicId} publicId={publicId} />
}
