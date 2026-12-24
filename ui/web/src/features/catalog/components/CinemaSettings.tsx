import styled from 'styled-components'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue
} from '@/shared/components/ui/select'
import { useVideoPresentation } from '../stores/video-presentation-store'
import type {
  VideoPlaybackInformation,
  VideoAudioTrack,
  VideoQualityChoice
} from '../hooks/use-video-playback-information'
import { CinemaTiming } from './CinemaControls'
import { textRole } from '@/shared/theme'

const Settings = styled.section`
  display: grid;
  gap: var(--space-md);
  label {
    display: grid;
    gap: var(--space-sm);
    ${textRole('label')}
  }
  p {
    margin: 0;
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`

const languageNames = new Intl.DisplayNames(['en'], { type: 'language' })
const languageCodes: Record<string, string> = {
  eng: 'en',
  dan: 'da',
  deu: 'de',
  ger: 'de',
  fra: 'fr',
  fre: 'fr',
  spa: 'es',
  ita: 'it',
  por: 'pt',
  nld: 'nl',
  dut: 'nl',
  swe: 'sv',
  nor: 'no',
  fin: 'fi',
  jpn: 'ja',
  kor: 'ko',
  zho: 'zh',
  chi: 'zh',
  ara: 'ar',
  hin: 'hi',
  pol: 'pl',
  rus: 'ru',
  ukr: 'uk'
}

function audioTrackLabel(track: VideoAudioTrack) {
  const code = track.language?.toLowerCase()
  let language = code
  if (code) {
    try {
      language = languageNames.of(languageCodes[code] ?? code)
    } catch {
      language = code
    }
  }
  const name = [track.title, language].filter(Boolean).join(' · ')
  return name || `Track ${track.index + 1}`
}

function qualityLabel(id: string, choices: VideoQualityChoice[] = []) {
  if (id === 'auto') return 'Auto'
  return choices.find((choice) => choice.id === id)?.label ?? (id === 'source' ? 'Source' : id)
}

export function CinemaSettings({
  information,
  local
}: {
  information?: VideoPlaybackInformation
  local: boolean
}) {
  const commands = useVideoPresentation((state) => state.commands)
  const available = useVideoPresentation((state) => state.controlsAvailable)
  const qualityLimits = useVideoPresentation((state) => state.qualityLimits)
  const sourceQualityAvailable = useVideoPresentation((state) => state.sourceQualityAvailable)
  const qualities = (information?.qualityChoices ?? []).filter((choice) =>
    (choice.id !== 'source' || sourceQualityAvailable) &&
    (!qualityLimits?.maxWidth || choice.width <= qualityLimits.maxWidth) &&
    (!qualityLimits?.maxHeight || choice.height <= qualityLimits.maxHeight)
  )
  const quality = useVideoPresentation((state) => state.quality)
  const pendingQuality = useVideoPresentation((state) => state.pendingQuality)
  const currentQuality = useVideoPresentation((state) => state.currentQuality)
  const subtitles = useVideoPresentation((state) => state.subtitles)
  const subtitle = useVideoPresentation((state) => state.subtitle)
  const subtitlePreparing = useVideoPresentation((state) => state.subtitlePreparing ?? false)
  const subtitleSize = useVideoPresentation((state) => state.subtitleSize ?? 'normal')
  const subtitleBackground = useVideoPresentation((state) => state.subtitleBackground ?? true)
  const subtitleOffset = useVideoPresentation((state) => state.subtitleOffsetMs)
  const audioIndex = useVideoPresentation((state) => state.audioStreamIndex)
  const audioOffset = useVideoPresentation((state) => state.audioOffsetMs)
  const pending = useVideoPresentation((state) => state.pendingAudio)
  const requestedAudioIndex = pending ? pending.audioStreamIndex : audioIndex
  const acceptedAudioTrack = information?.audioTracks.find(
    (track) => track.index === audioIndex
  )
  const acceptedAudioLabel = audioIndex === null || audioIndex === undefined
    ? 'Default audio'
    : acceptedAudioTrack
      ? audioTrackLabel(acceptedAudioTrack)
      : `Track ${audioIndex + 1}`
  const enabled = local && available && !!commands
  const selectedSubtitle = information?.subtitleTracks.find((track) => track.key === subtitle)
  const appearanceEnabled = enabled && subtitle !== 'off'
    && !['ass', 'ssa'].includes(selectedSubtitle?.codec.toLowerCase() ?? '')
  const reportPresentationError = (error: unknown) => {
    if (
      (error instanceof Error || error instanceof DOMException) &&
      error.name === 'AbortError'
    ) {
      return
    }
    useVideoPresentation.getState().reportError(error)
  }
  const changeAudio = (index: number | null, offset: number) => {
    if (!commands) return
    commands
      .setAudio(index, offset)
      .catch(reportPresentationError)
  }
  return (
    <Settings aria-label="Playback settings">
      {!enabled ? (
        <p>
          {local
            ? 'Track and quality controls are unavailable for this playback format.'
            : 'Track, quality and timing controls are available on the destination playing this movie.'}
        </p>
      ) : null}
      <label>
        Quality
        <Select
          value={pendingQuality ?? quality ?? 'auto'}
          disabled={!enabled}
          onValueChange={(id) => {
            commands
              ?.setQuality(id)
              .catch(reportPresentationError)
          }}
        >
          <SelectTrigger aria-label="Quality">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="auto">
              Auto{currentQuality ? ` · ${currentQuality}` : ''}
            </SelectItem>
            {qualities.map((item) => (
              <SelectItem key={item.id} value={item.id}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </label>
      {pendingQuality ? (
        <p role="status">
          Changing quality to{' '}
          {qualityLabel(pendingQuality, information?.qualityChoices)}…
        </p>
      ) : null}
      {pendingQuality ? <p>Accepted quality: {qualityLabel(quality ?? 'auto', information?.qualityChoices)}</p> : null}
      {currentQuality ? <p>Current output: {currentQuality}</p> : null}
      {enabled && !qualities.length ? (
        <p>
          No manual quality is available for this source and destination.
          Sources with unknown dimensions use Auto.
        </p>
      ) : null}
      <label>
        Audio track
        <Select
          value={
            requestedAudioIndex === null || requestedAudioIndex === undefined
              ? 'default'
              : String(requestedAudioIndex)
          }
          disabled={!enabled || !information?.audioTracks.length}
          onValueChange={(value) =>
            changeAudio(
              value === 'default' ? null : Number(value),
              pending?.audioOffsetMs ?? audioOffset ?? 0
            )
          }
        >
          <SelectTrigger aria-label="Audio track">
            <SelectValue placeholder="Default audio" />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="default">Default audio</SelectItem>
            {information?.audioTracks.map((track) => (
              <SelectItem key={track.index} value={String(track.index)}>
                {audioTrackLabel(track)}
                {track.codec ? ` · ${track.codec}` : ''}
                {track.channels > 0 ? ` · ${track.channels} channels` : ''}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </label>
      {pending ? (
        <>
          <p role="status">Changing audio…</p>
          <p>Accepted audio: {acceptedAudioLabel} · {audioOffset ?? 0} ms</p>
        </>
      ) : null}
      {information && !information.audioTracks.length ? (
        <p>This movie has no audio track.</p>
      ) : null}
      <CinemaTiming
        label="Audio timing"
        value={pending?.audioOffsetMs ?? audioOffset ?? 0}
        disabled={!enabled || !information?.audioTracks.length}
        onChange={(offset) =>
          changeAudio(
            pending ? pending.audioStreamIndex : (audioIndex ?? null),
            offset
          )
        }
      />
      <label>
        Subtitles
        <Select
          value={subtitle ?? 'off'}
          disabled={!enabled || !subtitles?.length}
          onValueChange={(id) => {
            commands?.setSubtitle(id)
          }}
        >
          <SelectTrigger aria-label="Subtitles">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="off">Off</SelectItem>
            {subtitles?.map((item) => (
              <SelectItem key={item.id} value={item.id}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </label>
      {subtitlePreparing ? (
        <p role="status">The subtitles are being prepared. They appear when they are ready.</p>
      ) : null}
      {!subtitles?.length ? (
        <p>
          No selectable subtitles are available.
        </p>
      ) : null}
      <label>
        Subtitle size
        <Select
          value={subtitleSize}
          disabled={!appearanceEnabled}
          onValueChange={(size) => {
            if (size === 'small' || size === 'normal' || size === 'large')
              commands?.setSubtitleAppearance?.(size, subtitleBackground)
          }}
        >
          <SelectTrigger aria-label="Subtitle size">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="small">Small</SelectItem>
            <SelectItem value="normal">Normal</SelectItem>
            <SelectItem value="large">Large</SelectItem>
          </SelectContent>
        </Select>
      </label>
      <label>
        Subtitle background
        <Select
          value={subtitleBackground ? 'on' : 'off'}
          disabled={!appearanceEnabled}
          onValueChange={(value) => commands?.setSubtitleAppearance?.(subtitleSize, value === 'on')}
        >
          <SelectTrigger aria-label="Subtitle background">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="on">On</SelectItem>
            <SelectItem value="off">Off</SelectItem>
          </SelectContent>
        </Select>
      </label>
      <CinemaTiming
        label="Subtitle timing"
        value={subtitleOffset ?? 0}
        disabled={!enabled || subtitle === 'off' || !subtitles?.length}
        onChange={(offset) => commands?.setSubtitleOffset(offset)}
      />
      <p>
        Space or K: play or pause. Left and Right: skip 10 seconds. Up and Down:
        volume. M: mute. F: fullscreen. Escape: close the panel or player.
      </p>
      <p>
        Earlier moves the sound or text earlier. Later delays it. Adjust in 0.1
        second steps, up to 10 seconds each way.
      </p>
    </Settings>
  )
}
