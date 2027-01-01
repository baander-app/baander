import { useState, type ReactNode } from 'react'
import { pageHeading } from '@/shared/hooks/use-corrections'
import { useSubscriptions } from '../api/hooks'
import { SubscribingContext } from '../hooks/subscribing-context'
import { canSubscribe } from '../lib/subscriptions'
import { SubscribeDialog } from './SubscribeDialog'

/**
 * Holds the dialog for subscribing beside the page. The button on an empty page goes with the first show, which a list
 * can bring at any moment, and the dialog stays open with what is in it.
 */
export function SubscribingProvider({ children }: { children: ReactNode }) {
  const subscriptions = useSubscriptions().data?.data
  const [opener, setOpener] = useState<HTMLButtonElement | null>(null)

  return (
    <SubscribingContext value={setOpener}>
      {children}
      {opener && subscriptions && canSubscribe(subscriptions) && (
        <SubscribeDialog
          libraries={subscriptions.libraries}
          onClose={() => setOpener(null)}
          restoreFocus={() => (opener.isConnected ? opener : pageHeading())?.focus()}
        />
      )}
    </SubscribingContext>
  )
}
