import { useCallback, useState } from 'react'
import { useTranslation } from '@/shared/i18n'
import { partyFailureMessage } from '../refusal-messages'

/**
 * Runs one party request of a control at a time, and keeps the message of its failure: the
 * refusal's own message, or that the request failed on the way.
 */
export function usePartyRequest() {
  const { t } = useTranslation()
  const [pending, setPending] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)

  const run = useCallback((action: () => Promise<void>) => {
    setPending(true)
    setFailure(null)
    action()
      .catch((error: unknown) => {
        setFailure(partyFailureMessage(error, t))
      })
      .finally(() => {
        setPending(false)
      })
  }, [t])

  const fail = useCallback((error: unknown) => {
    setFailure(partyFailureMessage(error, t))
  }, [t])

  return {
    pending,
    failure,
    run,
    fail,
  }
}
