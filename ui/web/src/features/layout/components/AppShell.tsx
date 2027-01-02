import { NotificationReader } from '@/features/notification/components/NotificationReader'
import styled from 'styled-components'
import { useState, useCallback, useLayoutEffect } from 'react'
import { Outlet, useLocation } from 'react-router-dom'
import { Sidebar } from './Sidebar'
import { SkipNavigation } from './SkipNavigation'
import { SidebarEditor } from './SidebarEditor'
import { ContextPanel } from './ContextPanel'
import { SpotlightOverlay } from './SpotlightOverlay'
import { LyricsFullscreenOverlay } from './LyricsFullscreenOverlay'
import { ErrorBoundary } from '@/shared/components/ErrorBoundary'
import { MainArea } from '@/shared/components/page-layout'
import { useAudioPlayback } from '@/features/player/hooks/use-audio-playback'
import { useRadioAudio } from '@/features/radio/hooks/use-radio-audio'
import { useMediaSession } from '@/shared/hooks/use-media-session'
import { PlaybackSessionRuntime } from '@/features/session/components/PlaybackSessionRuntime'
import { VideoPlaybackRuntime } from '@/features/catalog/components/VideoPlaybackRuntime'
import { PartyRuntime } from '@/features/party/components/PartyRuntime'
import { useReaderHands } from '@/features/reader/stores/open-reader-store'
import { useContextPanelSelection } from '../hooks/use-context-panel-selection'
import { useFocusBehindReader } from '../hooks/use-focus-behind-reader'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { useClearedQueueOffer } from '@/features/player/hooks/use-cleared-queue-offer'
import { useElectronPlaybackIpc } from '@/shared/hooks/use-electron-playback-ipc'
import { useMediaShortcuts } from '../hooks/use-media-shortcuts'
import { useMediaTypeExit, useOfferedMediaTypes, useRememberedMediaTypes } from '../hooks/use-offered-media-types'
import { KeyboardShortcutsHelp } from '@/shared/components/keyboard-shortcuts-help'
import { MediatorDevPanel } from '@/shared/components/mediator-dev-panel'
import { TitleBar } from './TitleBar'
import { BookCorrectionProvider } from '@/features/audiobooks/components/corrections/BookCorrectionProvider'
import { PodcastCorrectionProvider } from '@/features/podcasts/components/corrections/PodcastCorrectionProvider'
import { MovieActionProvider } from '@/features/movies/components/MovieActionProvider'
import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { mediaAt, useMediaModeStore } from '../stores/media-mode-store'

const Shell = styled.div`
  display: flex;
  height: 100vh;
  flex-direction: column;
  background-color: var(--color-background);
`

const ShellRow = styled.div`
  position: relative;
  display: flex;
  flex: 1;
  min-height: 0;
`

export function AppShell() {
  const [helpOpen, setHelpOpen] = useState(false)
  const { pathname } = useLocation()
  const offeredMedia = useOfferedMediaTypes()

  useLayoutEffect(() => {
    const media = mediaAt(pathname)
    if (media) useMediaModeStore.getState().setActiveMedia(media)
  }, [pathname])

  useRememberedMediaTypes()
  useMediaTypeExit()
  useAudioPlayback()
  useRadioAudio()
  useMediaSession()
  useContextPanelSelection()
  useFocusBehindReader()
  useClearedQueueOffer()

  const readerHands = useReaderHands()
  const toggleHelp = useCallback(() => setHelpOpen((o) => !o), [])

  useMediaShortcuts()

  useElectronPlaybackIpc()

  useKeyboardShortcuts({
    onToggleHelp: toggleHelp,
    offeredMedia,
  })

  return (
    <NotificationReader>
      <MovieActionProvider>
        <Shell>
          <SkipNavigation />
          <PlaybackSessionRuntime />
          <VideoPlaybackRuntime />
          <PartyRuntime />
          {window.BaanderElectron && <TitleBar />}
          <BookCorrectionProvider>
            <PodcastCorrectionProvider>
              <ShellRow>
                <Sidebar />
                <MainArea>
                  <ErrorBoundary>
                    <Outlet />
                  </ErrorBoundary>
                </MainArea>
                <ContextPanel />
              </ShellRow>
            </PodcastCorrectionProvider>
          </BookCorrectionProvider>
          <NowPlayingBar />
          <SidebarEditor />
          <LyricsFullscreenOverlay />
          <SpotlightOverlay />
          <KeyboardShortcutsHelp open={helpOpen} onOpenChange={setHelpOpen} reader={readerHands} />
          <MediatorDevPanel />
        </Shell>
      </MovieActionProvider>
    </NotificationReader>
  )
}
