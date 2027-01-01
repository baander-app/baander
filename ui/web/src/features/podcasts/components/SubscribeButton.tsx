import { useRef, useState } from 'react'
import { Button } from '@/shared/components/ui/button'
import { pageHeading } from '@/shared/hooks/use-corrections'
import { useSubscriptions } from '../api/hooks'
import { canSubscribe } from '../lib/subscriptions'
import { SubscribeDialog } from './SubscribeDialog'

/** Opens the dialog for the address of a podcast. Who cannot subscribe has no such button. */
export function SubscribeButton() {
  const subscriptions = useSubscriptions().data?.data
  const [isOpen, setIsOpen] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  if (!subscriptions || !canSubscribe(subscriptions)) return null

  return (
    <>
      <Button ref={button} type="button" onClick={() => setIsOpen(true)}>Subscribe</Button>
      {isOpen && (
        <SubscribeDialog
          libraries={subscriptions.libraries}
          onClose={() => setIsOpen(false)}
          // The button is gone once the show is open.
          restoreFocus={() => (button.current ?? pageHeading())?.focus()}
        />
      )}
    </>
  )
}
