import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { useSubscriptions } from '../api/hooks'
import { canSubscribe } from '../lib/subscriptions'
import { SubscribeButton } from './SubscribeButton'

const Empty = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm) var(--space-md);
`

/** What a page without podcasts says: how the first one gets there, as far as the member can do something about it. */
export function NoPodcasts() {
  const isAdmin = useIsAdmin()
  const subscriptions = useSubscriptions().data?.data

  if (!subscriptions) return <PageMessage role="status">No podcasts yet.</PageMessage>
  if (canSubscribe(subscriptions)) {
    return (
      <Empty>
        <PageMessage role="status">No podcasts yet. Subscribe to a podcast with its address.</PageMessage>
        <SubscribeButton />
      </Empty>
    )
  }
  if (subscriptions.libraries.length > 0) {
    return <PageMessage role="status">No podcasts yet. Your account may not subscribe to podcasts.</PageMessage>
  }
  if (isAdmin) {
    return (
      <Empty>
        <PageMessage role="status">No podcasts yet. Subscribing needs a podcast library that Bånder keeps itself.</PageMessage>
        <TextLink to="/admin/library">Create a library</TextLink>
      </Empty>
    )
  }

  return <PageMessage role="status">No podcasts yet. An administrator can create a podcast library that Bånder keeps itself.</PageMessage>
}
