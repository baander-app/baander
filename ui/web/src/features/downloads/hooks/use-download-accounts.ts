import { useEffect, useState } from 'react'
import { getDownloadBridge, type DownloadAccount } from '../services/download-bridge'

/** Accounts with a manifest or queued offline progress on this desktop. */
export function useDownloadAccounts() {
  const bridge = getDownloadBridge()
  const [accounts, setAccounts] = useState<DownloadAccount[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [reads, setReads] = useState(0)

  useEffect(() => {
    if (!bridge) return undefined
    let active = true
    bridge.accounts().then(
      found => {
        if (!active) return
        setAccounts(found)
        setError(null)
      },
      () => {
        if (active) setError('Could not read the accounts on this device. Try again.')
      },
    )
    return () => {
      active = false
    }
  }, [bridge, reads])

  return { accounts, error, refresh: () => setReads(count => count + 1) }
}
