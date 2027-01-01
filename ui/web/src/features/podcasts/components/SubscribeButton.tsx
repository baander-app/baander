import { Button } from '@/shared/components/ui/button'
import { useSubscriptions } from '../api/hooks'
import { useStartSubscribing } from '../hooks/subscribing-context'
import { handFocusOn } from '../lib/hand-focus-on'
import { canSubscribe } from '../lib/subscriptions'

/** Opens the dialog for the address of a podcast. Who cannot subscribe has no such button. */
export function SubscribeButton() {
  const subscriptions = useSubscriptions().data?.data
  const start = useStartSubscribing()
  if (!start || !subscriptions || !canSubscribe(subscriptions)) return null

  return <Button ref={handFocusOn} type="button" onClick={event => start(event.currentTarget)}>Subscribe</Button>
}
