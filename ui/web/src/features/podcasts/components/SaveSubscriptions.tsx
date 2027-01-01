import { Button } from '@/shared/components/ui/button'
import { useSaveSubscriptions, useSubscriptions } from '../api/hooks'
import { handFocusOn } from '../lib/hand-focus-on'

/** Saves the member's own subscriptions for another app, as long as there are any. */
export function SaveSubscriptions() {
  const save = useSaveSubscriptions()
  const subscriptions = useSubscriptions().data?.data.subscriptions ?? []
  if (subscriptions.length === 0) return null

  return <Button ref={handFocusOn} type="button" variant="secondary" onClick={save}>Save my subscriptions</Button>
}
