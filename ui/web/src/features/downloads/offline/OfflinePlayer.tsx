import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import styled from 'styled-components'
import { Link } from 'react-router-dom'
import {
  ListVideo,
  Pause,
  Play,
  RotateCcw,
  RotateCw,
  Settings2,
  ChevronLeft,
} from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { CinemaButton } from '@/features/catalog/components/CinemaControls'
import { CinemaSettings } from '@/features/catalog/components/CinemaSettings'
import { CinemaTimeline } from '@/features/catalog/components/CinemaTimeline'
import { createSubtitleRenderer, subtitleTrackLabel } from '@/features/catalog/hooks/subtitle-renderer'
import { assertTimingOffset, type VideoPresentationCommands } from '@/features/catalog/hooks/video-presentation'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { getDownloadBridge, type DownloadAccount } from '../services/download-bridge'
import {
  applyOfflineAudioTrack,
  defaultOfflineAudioIndex,
  offlinePlaybackInformation,
  offlineSubtitleIndex,
} from './offline-media'

/** A report leaves the player when the position has moved this far, in either direction. */
const REPORT_EVERY_SECONDS = 30

const Player = styled.main`
  display: grid;
  gap: var(--space-md);
  padding: var(--space-lg);
  align-content: start;
  background-color: var(--color-background);
`

const Header = styled.header`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-md);
`

const Back = styled(Link)`
  display: inline-flex;
  align-items: center;
  gap: var(--space-xs);
  ${textRole('body-sm')}
  color: var(--color-accent-text);
`

const Heading = styled.h1`
  ${textRole('title')}
`

const Stage = styled.section`
  position: relative;
  display: grid;
  gap: var(--space-sm);
`

const Video = styled.video`
  display: block;
  width: 100%;
  max-height: 70vh;
  background: black;
  border-radius: var(--radius-lg);
`

const Readout = styled.div`
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-sm);
  ${textRole('timecode')}
`

const Console = styled.div`
  display: grid;
  gap: var(--space-sm);
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
`

const Controls = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
`

const Panel = styled.section`
  display: grid;
  gap: var(--space-sm);
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background-color: var(--color-popover);
`

const Notice = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const ChapterList = styled.div`
  display: grid;
  gap: var(--space-xs);
`

interface OfflinePlayerProps {
  account: DownloadAccount
  entry: BaanderDownloadEntry
  media: BaanderDownloadMedia
}

/** Plays one finished offline file through the video element and the cinema controls. */
export function OfflinePlayer({ account, entry, media }: OfflinePlayerProps) {
  const bridge = getDownloadBridge()
  const videoRef = useRef<HTMLVideoElement>(null)
  const subtitleRenderer = useRef<ReturnType<typeof createSubtitleRenderer> | null>(null)
  const lastReportedAt = useRef(0)
  const positionRestored = useRef(false)
  const [time, setTime] = useState(0)
  const [duration, setDuration] = useState(0)
  const [buffered, setBuffered] = useState(0)
  const [paused, setPaused] = useState(true)
  const [ended, setEnded] = useState(false)
  const [panel, setPanel] = useState<'settings' | 'chapters' | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [audioIndex, setAudioIndex] = useState<number | null>(() => defaultOfflineAudioIndex(media.audioTracks))
  const audioIndexRef = useRef(audioIndex)
  const subtitleKeyRef = useRef<string>('off')
  const information = useMemo(() => offlinePlaybackInformation(media), [media])

  const reportProgress = useCallback((action: 'pause' | 'end', positionSeconds: number) => {
    if (!bridge || entry.titleKind === undefined || entry.titleId === undefined) return
    const position = Number.isFinite(positionSeconds) ? Math.max(0, positionSeconds) : 0
    Promise.resolve(bridge.enqueueProgress(account, {
      videoPublicId: entry.videoPublicId,
      titleKind: entry.titleKind,
      titleId: entry.titleId,
      positionSeconds: position,
      action,
      reportedAt: new Date().toISOString(),
    })).catch(() => undefined)
  }, [account, bridge, entry.titleId, entry.titleKind, entry.videoPublicId])

  const commands = useMemo<VideoPresentationCommands>(() => ({
    setQuality: async () => {},
    setSubtitle: (id) => {
      const renderer = subtitleRenderer.current
      const index = offlineSubtitleIndex(id)
      const selected = index >= 0 ? information.subtitleTracks[index] : undefined
      if (!renderer || !selected) {
        subtitleRenderer.current?.selectLocal(null, '', information.subtitleTracks)
        subtitleKeyRef.current = 'off'
        useVideoPresentation.getState().publish({ subtitle: 'off' })
        return
      }
      renderer.selectLocal(selected, media.subtitleTracks[index]?.cues ?? 'WEBVTT\n\n', information.subtitleTracks)
      subtitleKeyRef.current = id
      useVideoPresentation.getState().publish({ subtitle: id })
    },
    setSubtitleOffset: (ms) => {
      try {
        assertTimingOffset(ms)
      } catch (reason) {
        setError(reason instanceof Error ? reason.message : 'Subtitle timing could not be changed.')
        return
      }
      subtitleRenderer.current?.setClock(0, ms)
      useVideoPresentation.getState().publish({ subtitleOffsetMs: ms })
    },
    setSubtitleAppearance: (size, background) => {
      subtitleRenderer.current?.setAppearance(size, background)
      useVideoPresentation.getState().publish({ subtitleSize: size, subtitleBackground: background })
    },
    setAudio: async (index, offsetMs) => {
      const next = index === null ? defaultOfflineAudioIndex(media.audioTracks) : index
      if (next !== null && videoRef.current) applyOfflineAudioTrack(videoRef.current, next)
      audioIndexRef.current = next
      setAudioIndex(next)
      useVideoPresentation.getState().publish({
        audioStreamIndex: next,
        audioOffsetMs: offsetMs,
        pendingAudio: null,
      })
    },
  }), [information.subtitleTracks, media.audioTracks, media.subtitleTracks])

  useEffect(() => {
    const video = videoRef.current
    if (!video) return undefined
    const renderer = createSubtitleRenderer(video, (reason) => {
      setError(reason instanceof Error ? reason.message : 'Subtitles could not be shown.')
    })
    subtitleRenderer.current = renderer
    return () => {
      if (subtitleRenderer.current === renderer) subtitleRenderer.current = null
      renderer.dispose()
    }
  }, [])

  useEffect(() => {
    useVideoPresentation.getState().select(entry.downloadId)
    useVideoPresentation.getState().publish({
      commands,
      controlsAvailable: true,
      subtitles: information.subtitleTracks.map(track => ({
        id: track.key,
        label: subtitleTrackLabel(track),
      })),
      subtitle: 'off',
      subtitleOffsetMs: 0,
      subtitleSize: 'normal',
      subtitleBackground: true,
      audioStreamIndex: audioIndexRef.current,
      audioOffsetMs: 0,
      pendingAudio: null,
      quality: 'auto',
      pendingQuality: null,
      currentQuality: null,
      qualityLimits: {},
      sourceQualityAvailable: false,
    })
    return () => {
      useVideoPresentation.getState().select('')
    }
  }, [commands, entry.downloadId, information.subtitleTracks])

  useEffect(() => {
    const video = videoRef.current
    if (!video) return undefined
    if (audioIndexRef.current !== null) applyOfflineAudioTrack(video, audioIndexRef.current)

    const updateTime = () => {
      const position = Number.isFinite(video.currentTime) ? video.currentTime : 0
      setTime(position)
      if (!video.paused && !video.ended && Math.abs(position - lastReportedAt.current) >= REPORT_EVERY_SECONDS) {
        lastReportedAt.current = position
        reportProgress('pause', position)
      }
    }
    const updateDuration = () => {
      setDuration(Number.isFinite(video.duration) ? video.duration : 0)
      if (audioIndexRef.current !== null) applyOfflineAudioTrack(video, audioIndexRef.current)
    }
    let restoring = false
    const restorePosition = () => {
      updateDuration()
      if (positionRestored.current || media.resumePosition === null) return
      if (!(media.resumePosition < video.duration)) return
      positionRestored.current = true
      restoring = true
      video.currentTime = media.resumePosition
      setTime(media.resumePosition)
    }
    const updateBuffered = () => {
      if (video.buffered.length > 0) setBuffered(video.buffered.end(video.buffered.length - 1))
    }
    const onPlay = () => {
      setPaused(false)
      setEnded(false)
      lastReportedAt.current = Number.isFinite(video.currentTime) ? video.currentTime : 0
    }
    const onPause = () => {
      setPaused(true)
      if (!video.ended) reportProgress('pause', video.currentTime)
    }
    const onEnded = () => {
      setPaused(true)
      setEnded(true)
      const end = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : video.currentTime
      reportProgress('end', end)
    }
    const onSeeked = () => {
      const position = Number.isFinite(video.currentTime) ? video.currentTime : 0
      setTime(position)
      setEnded(false)
      if (restoring) {
        // Where the player itself starts is no news, and could hide a later position from another device.
        restoring = false
      } else if (video.paused) {
        reportProgress('pause', position)
      }
    }
    const onError = () => setError('The offline file could not be played.')
    if (video.error) onError()

    video.addEventListener('timeupdate', updateTime)
    video.addEventListener('durationchange', updateDuration)
    video.addEventListener('loadedmetadata', restorePosition)
    video.addEventListener('progress', updateBuffered)
    video.addEventListener('play', onPlay)
    video.addEventListener('pause', onPause)
    video.addEventListener('ended', onEnded)
    video.addEventListener('seeked', onSeeked)
    video.addEventListener('error', onError)
    return () => {
      video.removeEventListener('timeupdate', updateTime)
      video.removeEventListener('durationchange', updateDuration)
      video.removeEventListener('loadedmetadata', restorePosition)
      video.removeEventListener('progress', updateBuffered)
      video.removeEventListener('play', onPlay)
      video.removeEventListener('pause', onPause)
      video.removeEventListener('ended', onEnded)
      video.removeEventListener('seeked', onSeeked)
      video.removeEventListener('error', onError)
    }
  }, [media.resumePosition, reportProgress])

  // A layout effect ends before React takes the element out of the page, which pauses it.
  useLayoutEffect(() => {
    const video = videoRef.current
    if (!video) return undefined
    const reportLeaving = () => {
      if (!video.paused && !video.ended) reportProgress('pause', video.currentTime)
    }
    window.addEventListener('pagehide', reportLeaving)
    return () => {
      window.removeEventListener('pagehide', reportLeaving)
      reportLeaving()
    }
  }, [reportProgress])

  const chapter = information.chapters.find(item => time >= item.start && time < item.end)

  const seekTo = (position: number) => {
    const video = videoRef.current
    if (!video) return
    const maximum = duration > 0 ? duration : position
    const next = Math.max(0, Math.min(maximum, position))
    try {
      video.currentTime = next
    } catch {
      // The element refuses seeking until metadata is available.
    }
    setTime(next)
    if (ended) setEnded(false)
  }

  const togglePlayback = () => {
    const video = videoRef.current
    if (!video) return
    if (paused || ended) {
      const playing = video.play()
      if (playing !== undefined) {
        playing.catch(() => setError('The offline file could not be played.'))
      }
    } else {
      video.pause()
    }
  }

  return (
    <Player>
      <Header>
        <Back to="/downloads"><ChevronLeft size={16} aria-hidden="true" />Back to downloads</Back>
        <Heading>{entry.title}</Heading>
      </Header>
      <Stage>
        <Video ref={videoRef} src={media.url} playsInline preload="metadata" aria-label={`Offline video ${entry.title}`} />
        {error ? <ErrorText role="alert">{error}</ErrorText> : null}
      </Stage>
      <Console>
        <Readout>
          <ContentText text={chapter?.title ?? entry.title} textRole="body-sm" element="span" />
          <span>{formatVideoTime(time)} / {formatVideoTime(duration)}</span>
        </Readout>
        <CinemaTimeline
          videoId={entry.downloadId}
          time={time}
          duration={duration}
          buffered={buffered}
          disabled={duration <= 0}
          information={information}
          previewUrl={null}
          onSeek={seekTo}
        />
        <Controls>
          <CinemaButton label="Back 10 seconds" onClick={() => seekTo(time - 10)}>
            <RotateCcw size={20} />
          </CinemaButton>
          <CinemaButton label={paused || ended ? 'Play' : 'Pause'} onClick={togglePlayback}>
            {paused || ended ? <Play size={22} /> : <Pause size={22} />}
          </CinemaButton>
          <CinemaButton label="Forward 10 seconds" onClick={() => seekTo(time + 10)}>
            <RotateCw size={20} />
          </CinemaButton>
          <CinemaButton
            label="Chapters"
            aria-expanded={panel === 'chapters'}
            onClick={() => setPanel(panel === 'chapters' ? null : 'chapters')}
          >
            <ListVideo size={20} />
          </CinemaButton>
          <CinemaButton
            label="Settings"
            aria-expanded={panel === 'settings'}
            onClick={() => setPanel(panel === 'settings' ? null : 'settings')}
          >
            <Settings2 size={20} />
          </CinemaButton>
        </Controls>
        {panel === 'chapters' ? (
          <Panel aria-label="Chapters">
            <ChapterList>
              {information.chapters.length > 0 ? information.chapters.map(item => (
                <Button
                  key={`${item.start}-${item.title}`}
                  variant="ghost"
                  aria-current={time >= item.start && time < item.end ? 'true' : undefined}
                  onClick={() => seekTo(item.start)}
                >
                  {formatVideoTime(item.start)} · {item.title}
                </Button>
              )) : <Notice>No chapters are available for this download.</Notice>}
            </ChapterList>
          </Panel>
        ) : null}
        {panel === 'settings' ? (
          <Panel aria-label="Settings">
            <CinemaSettings information={information} local />
          </Panel>
        ) : null}
        {audioIndex === null && media.audioTracks.length > 0 ? (
          <Notice>Audio tracks are not exposed by this video element.</Notice>
        ) : null}
      </Console>
    </Player>
  )
}
