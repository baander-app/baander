import { useState } from 'react'

/**
 * Runs a party request and tracks it for its control: pending while it runs, failed when it
 * rejected. The returned promise always fulfils.
 */
export function usePendingAction() {
  const [pending, setPending] = useState(false)
  const [failed, setFailed] = useState(false)

  const run = async (action: () => Promise<void>): Promise<void> => {
    setPending(true)
    setFailed(false)
    try {
      await action()
    } catch {
      setFailed(true)
    } finally {
      setPending(false)
    }
  }

  return {
    pending,
    failed,
    run,
  }
}
