import { useCallback, useEffect, useState } from 'react'
import { getDownloadBridge, sameAccount, type DownloadAccount } from '../services/download-bridge'

/** A transfer reports its progress several times a second; the folder's figures follow more slowly. */
const FOLDER_REFRESH_MS = 1_000

export interface LocalDownloads extends BaanderDownloadList {
  /** Whether the entries have been read; until then an empty list says nothing. */
  loaded: boolean
  error: string | null
}

const UNREAD: LocalDownloads = {
  folder: '',
  downloads: [],
  folderTotalBytes: 0,
  freeBytes: null,
  loaded: false,
  error: null,
}

/**
 * One account's entries in this desktop's manifest, kept current. A component that uses it for
 * several accounts takes a key per account.
 */
export function useLocalDownloads(account: DownloadAccount) {
  const bridge = getDownloadBridge()
  const [local, setLocal] = useState(UNREAD)
  const [reads, setReads] = useState(0)
  const refresh = useCallback(() => setReads(count => count + 1), [])

  useEffect(() => {
    if (!bridge) return undefined
    let active = true
    let changes = 0
    let timer: number | undefined

    const read = async () => {
      timer = undefined
      const changesBefore = changes
      try {
        const listed = await bridge.list(account)
        if (!active) return
        // The answer can be older than a change that was announced while it was made.
        setLocal(current => ({
          ...listed,
          downloads: changes === changesBefore ? listed.downloads : current.downloads,
          loaded: true,
          error: null,
        }))
      } catch {
        if (active) setLocal(current => ({ ...current, error: 'Could not read the downloads folder.' }))
      }
    }

    const stop = bridge.onChanged(change => {
      if (!sameAccount(change.account, account)) return
      changes += 1
      setLocal(current => ({ ...current, downloads: change.downloads, loaded: true }))
      timer ??= window.setTimeout(() => { read().catch(() => undefined) }, FOLDER_REFRESH_MS)
    })
    read().catch(() => undefined)
    return () => {
      active = false
      window.clearTimeout(timer)
      stop()
    }
  }, [account, bridge, reads])

  return { local, refresh }
}
