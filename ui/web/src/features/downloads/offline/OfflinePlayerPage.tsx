import { useEffect, useMemo, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ErrorBanner } from '@/shared/components/error-banner'
import { textRole } from '@/shared/theme'
import { DownloadsFrame } from '../components/DownloadsFrame'
import { getDownloadBridge, sameAccount, type DownloadAccount } from '../services/download-bridge'
import { OfflinePlayer } from './OfflinePlayer'

const Page = styled.main`
  display: grid;
  gap: var(--space-lg);
  padding: var(--space-lg);
  align-content: start;
`

const Heading = styled.h1`
  ${textRole('title')}
`

const LinkText = styled(Link)`
  ${textRole('body-sm')}
  color: var(--color-accent-text);
`

function accountFromParams(server: string | null, user: string | null): DownloadAccount | null {
  if (!server || !user) return null
  try {
    const url = new URL(server)
    if ((url.protocol !== 'http:' && url.protocol !== 'https:') || url.origin !== server) return null
    return { serverOrigin: url.origin, userId: user }
  } catch {
    return null
  }
}

type PlayerLoad =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; account: DownloadAccount; entry: BaanderDownloadEntry; media: BaanderDownloadMedia }

export function OfflinePlayerPage() {
  if (!getDownloadBridge()) return null
  return (
    <DownloadsFrame>
      <OfflinePlayerRoute />
    </DownloadsFrame>
  )
}

function OfflinePlayerRoute() {
  const bridge = getDownloadBridge()
  const { downloadId = '' } = useParams<{ downloadId: string }>()
  const [searchParams] = useSearchParams()
  const server = searchParams.get('server')
  const user = searchParams.get('user')
  const requested = useMemo(() => accountFromParams(server, user), [server, user])
  const invalid = !bridge || downloadId === ''
  const [state, setState] = useState<PlayerLoad>(() => invalid
    ? { status: 'error', message: 'This download cannot be opened.' }
    : { status: 'loading' })

  useEffect(() => {
    if (invalid) return undefined
    let active = true
    const load = async () => {
      try {
        const candidates: DownloadAccount[] = []
        if (requested !== null) candidates.push(requested)
        for (const account of await bridge.accounts()) {
          if (!candidates.some(item => sameAccount(item, account))) candidates.push(account)
        }
        for (const account of candidates) {
          const listed = await bridge.list(account)
          const entry = listed.downloads.find(item => item.downloadId === downloadId)
          if (!entry) continue
          const media = await bridge.readTracks(account, downloadId)
          if (!media) break
          if (active) setState({ status: 'ready', account, entry, media })
          return
        }
        if (active) setState({ status: 'error', message: 'This download is not available on this device.' })
      } catch {
        if (active) setState({ status: 'error', message: 'This download could not be opened.' })
      }
    }
    load().catch(() => undefined)
    return () => {
      active = false
    }
  }, [bridge, downloadId, invalid, requested])

  if (state.status === 'loading') {
    return (
      <Page>
        <Heading>Download</Heading>
        <Skeleton style={{ height: '12rem' }} />
      </Page>
    )
  }
  if (state.status === 'error') {
    return (
      <Page>
        <Heading>Download</Heading>
        <ErrorBanner message={state.message} />
        <LinkText to="/downloads">Back to downloads</LinkText>
      </Page>
    )
  }
  return <OfflinePlayer account={state.account} entry={state.entry} media={state.media} />
}
