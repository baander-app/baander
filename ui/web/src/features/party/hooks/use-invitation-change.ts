import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { getGetPartyInvitationIndexQueryKey } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { partyRefusal, partyRefusalMessage } from '../refusal-messages'

/**
 * Runs the host's changes to the invitations of a party, and keeps the message of a failure: the
 * refusal's own message, or the given one. The change is pending until the list of invitations has
 * been read again, also after a refusal, since the invited person may have joined meanwhile.
 */
export function useInvitationChange(sessionId: string) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [pending, setPending] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)

  const run = async (change: () => Promise<void>, failed: string): Promise<void> => {
    setPending(true)
    setFailure(null)
    try {
      await change()
    } catch (error) {
      const refusal = partyRefusal(error)
      setFailure(refusal === null ? failed : partyRefusalMessage(refusal, t))
    }
    await queryClient.invalidateQueries({ queryKey: getGetPartyInvitationIndexQueryKey(sessionId) })
    setPending(false)
  }

  return {
    pending,
    failure,
    run,
  }
}
