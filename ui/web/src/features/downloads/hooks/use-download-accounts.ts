import { useCallback, useEffect, useState } from 'react'
import { getDownloadBridge, type DownloadAccount } from '../services/download-bridge'

/** Accounts with a manifest or queued offline progress on this desktop. */
export function useDownloadAccounts() {
  const bridge = getDownloadBridge()
  const [accounts, setAccounts] = useState<DownloadAccount[] | null>(null)
  const [error, setError] = useState<string | null>(null)

  const refresh = useCallback(async () => {
    if (!bridge) {
      setAccounts([])
      return
    }
    try {
      const found = await bridge.accounts()
      setAccounts(found)
      setError(null)
    } catch {
      setError('Could not read the accounts on this device. Try again.')
    }
  }, [bridge])

  useEffect(() => {
    if (!bridge) return undefined
    let active = true
    Promise.resolve(bridge.accounts()).then(found => {
      if (!active) return
      setAccounts(found)
      setError(null)
    }).catch(() => {
      if (active) setError('Could not read the accounts on this device. Try again.')
    })
    return () => {
      active = false
    }
  }, [bridge])

  return { accounts, error, refresh }
}
