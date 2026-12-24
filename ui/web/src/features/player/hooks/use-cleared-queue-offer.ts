import { useEffect } from 'react'
import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { usePlayerStore, type PlayerState } from '../stores/player-store'

/** Longer than the default, to leave the time to reach the button. */
const OFFER_DURATION_MS = 8000

const canUndo = ({ clearedQueue }: PlayerState) => clearedQueue?.stage === 'empty'

/** Says that the queue was cleared, with a button that puts it back, and takes that back once it is not possible. */
export function useClearedQueueOffer(): void {
  const { t } = useTranslation()

  useEffect(() => {
    let offer: string | number | undefined
    const withdraw = () => {
      if (offer !== undefined) toast.dismiss(offer)
      offer = undefined
    }
    const unsubscribe = usePlayerStore.subscribe((state, previous) => {
      if (canUndo(state) === canUndo(previous)) return
      withdraw()
      if (!canUndo(state)) return
      offer = toast.success(t('player.queueCleared'), {
        duration: OFFER_DURATION_MS,
        action: { label: t('common.undo'), onClick: () => usePlayerStore.getState().undoClearQueue() },
      })
    })
    return () => {
      unsubscribe()
      withdraw()
    }
  }, [t])
}
