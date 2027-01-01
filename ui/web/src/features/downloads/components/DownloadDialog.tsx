import { useEffect, useMemo, useRef, useState, type Dispatch, type SetStateAction } from 'react'
import styled from 'styled-components'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  postDownloadChoices,
  type DownloadChoicesResource,
  type DownloadDeviceCapabilities,
  type DownloadPresetChoicesRequest,
  type DownloadPresetResource,
  type DownloadSelectionRequest,
} from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import { Checkbox } from '@/shared/components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/shared/components/ui/select'
import { textRole } from '@/shared/theme'
import { formatBytes } from '@/shared/utils/format-human'
import { useDownloadDevice } from '../hooks/use-download-device'
import { useDownloadEstimate } from '../hooks/use-download-estimate'
import { probeDownloadDeviceCapabilities } from '../services/capability-probe'
import { downloadAccount, getDownloadBridge } from '../services/download-bridge'
import {
  choiceReasonText,
  codecLabel,
  serverReasonText,
  subtitleTrackText,
} from '../services/download-presentation'
import {
  defaultAudioStreams,
  inFileOrder,
  isTextTrack,
  presetTracks,
  resolvePreset,
  type TrackSelection,
} from '../services/download-selection'
import { errorStatus } from '../services/server-answer'
import { startDownload as requestDownload } from '../services/start-download'
import { PresetPicker } from './PresetPicker'

const Form = styled.div`
  display: grid;
  gap: var(--space-md);
  max-height: min(58vh, 34rem);
  position: relative;
  overflow-y: auto;
  padding-inline-end: var(--space-xs);
`

const Field = styled.div`
  display: grid;
  gap: var(--space-xs);
`

const FieldLabel = styled.p`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const OptionRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-xs);
`

const CodecOption = styled.div`
  display: grid;
  gap: 0.125rem;
  min-width: 6rem;
`

const Reason = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Helper = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const Warning = styled.p`
  ${textRole('body-sm')}
  color: var(--color-warning);
`

const ChoiceList = styled.div`
  display: grid;
  gap: var(--space-xs);
`

const TrackOption = styled.label`
  display: flex;
  align-items: flex-start;
  gap: var(--space-xs);
  ${textRole('body-sm')}
`

const TrackText = styled.span`
  display: grid;
  gap: 0.125rem;
`

const InlineControls = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: var(--space-sm);
`

const RateValueField = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 10rem;
`

const Section = styled.div`
  display: grid;
  gap: var(--space-xs);
  border-top: 1px solid var(--color-border);
  padding-top: var(--space-sm);
`

const QUALITY_LEVELS = [
  { value: '1', label: '1 — lowest' },
  { value: '2', label: '2 — low' },
  { value: '3', label: '3 — standard' },
  { value: '4', label: '4 — high' },
  { value: '5', label: '5 — highest' },
] as const

const RATE_MODE_LABELS: Record<'quality' | 'bitrate' | 'size', string> = {
  quality: 'Quality',
  bitrate: 'Average bitrate',
  size: 'Target size',
}

function resolutionLabel(choice: DownloadChoicesResource['resolutions'][number]): string {
  const size = `${choice.width} × ${choice.height}`
  return choice.id === 'source' ? `Source (${size})` : `${choice.id} (${size})`
}

/** The dialog's choices as a preset, which names a language where the dialog names a track. */
function presetChoicesFor(
  choices: DownloadChoicesResource,
  selection: DownloadSelectionRequest,
  tracks: TrackSelection,
): DownloadPresetChoicesRequest | null {
  const { resolution, videoCodec, rateMode, rateValue, keepHdr } = selection
  if (selection.original || !resolution || !videoCodec || !rateMode || !rateValue) return null
  return { resolution, videoCodec, rateMode, rateValue, ...presetTracks(tracks, choices), keepHdr }
}

const NO_BURN_IN = 'none'

/** The largest rates the server takes: 1 000 000 000 bits per second and 1 TB. */
const HIGHEST_MBPS = 1_000
const LARGEST_GB = 1_024

interface DownloadDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  videoPublicId: string
  title: string
  initialReason?: string | null
}

export function DownloadDialog(props: DownloadDialogProps) {
  if (!getDownloadBridge()) return null
  return <DownloadDialogContent {...props} />
}

function DownloadDialogContent({
  open,
  onOpenChange,
  videoPublicId,
  title,
  initialReason,
}: DownloadDialogProps) {
  const bridge = getDownloadBridge()
  const client = useQueryClient()
  const userId = useAuthStore(state => state.user?.publicId ?? null)
  const account = useMemo(() => downloadAccount(userId), [userId])
  const { deviceId, ensureDeviceId } = useDownloadDevice()
  const [capabilities, setCapabilities] = useState<DownloadDeviceCapabilities | null>(null)
  const [probeError, setProbeError] = useState<string | null>(null)
  const [original, setOriginal] = useState(false)
  const [resolution, setResolution] = useState('')
  const [videoCodec, setVideoCodec] = useState('')
  const [rateMode, setRateMode] = useState<'quality' | 'bitrate' | 'size'>('quality')
  const [qualityLevel, setQualityLevel] = useState(3)
  const [bitrateMbps, setBitrateMbps] = useState(8)
  const [sizeGb, setSizeGb] = useState(2)
  const [keepHdr, setKeepHdr] = useState(false)
  const [audioStreams, setAudioStreams] = useState<number[]>([])
  const [subtitles, setSubtitles] = useState<string[]>([])
  const [burnInSubtitle, setBurnInSubtitle] = useState<string | null>(null)
  /** Whether the choices are a preset's, which starts without waiting for its measured size. */
  const [presetApplied, setPresetApplied] = useState(false)
  const [estimateAttempt, setEstimateAttempt] = useState(0)
  const [startError, setStartError] = useState<string | null>(
    initialReason ? serverReasonText(initialReason) : null,
  )
  const [freeBytes, setFreeBytes] = useState<number | null>(null)
  const initializedVideo = useRef<string | null>(null)

  useEffect(() => {
    if (!bridge || !open) return undefined
    let active = true
    const run = async () => {
      setCapabilities(null)
      setProbeError(null)
      try {
        const result = await probeDownloadDeviceCapabilities()
        if (active) setCapabilities(result)
      } catch {
        if (active) setProbeError('Could not inspect this device’s video support.')
      }
    }
    run().catch(() => undefined)
    return () => {
      active = false
    }
  }, [bridge, open])

  useEffect(() => {
    if (!bridge) return undefined
    let active = true
    Promise.resolve(bridge.list(account)).then(result => {
      if (active) setFreeBytes(result.freeBytes)
    }).catch(() => undefined)
    return () => {
      active = false
    }
  }, [bridge, account])

  const choicesQuery = useQuery({
    queryKey: ['/api/downloads/choices', videoPublicId],
    enabled: Boolean(bridge && open && capabilities && videoPublicId !== ''),
    retry: false,
    staleTime: 60_000,
    queryFn: ({ signal }) => {
      if (!capabilities) throw new Error('Device capabilities are not ready.')
      return postDownloadChoices({ video: videoPublicId, device: capabilities }, { signal })
    },
  })

  const choices = choicesQuery.data?.data ?? null

  useEffect(() => {
    if (!choices || initializedVideo.current === choices.video) return
    initializedVideo.current = choices.video
    const availableResolutions = choices.resolutions.filter(item => item.available)
    const preferredResolution = availableResolutions.find(item => item.id === '1080p')
      ?? availableResolutions.find(item => item.id === 'source')
      ?? availableResolutions.at(-1)
      ?? choices.resolutions[0]
    setResolution(preferredResolution?.id ?? '')
    const availableCodec = choices.codecs.find(item => item.available) ?? choices.codecs[0]
    setVideoCodec(availableCodec?.codec ?? '')
    const availableModes = (availableCodec?.rateModes ?? []).filter(item => item.available)
    const preferredMode = availableModes.find(item => item.mode === 'quality')?.mode
      ?? availableModes[0]?.mode
      ?? availableCodec?.rateModes[0]?.mode
      ?? 'quality'
    setRateMode(preferredMode)
    setAudioStreams(defaultAudioStreams(choices))
    setOriginal(false)
    setKeepHdr(false)
    setSubtitles([])
    setBurnInSubtitle(null)
    setPresetApplied(false)
  }, [choices])

  const selectedCodec = choices?.codecs.find(item => item.codec === videoCodec) ?? null
  const rateModeChoices = selectedCodec
    ? (keepHdr ? selectedCodec.hdr.rateModes : selectedCodec.rateModes)
    : []
  const effectiveRateMode = rateModeChoices.some(item => item.mode === rateMode && item.available)
    ? rateMode
    : rateModeChoices.find(item => item.available)?.mode
      ?? rateMode

  const rateValue = effectiveRateMode === 'quality'
    ? qualityLevel
    : effectiveRateMode === 'bitrate'
      ? Math.round(bitrateMbps * 1_000_000)
      : Math.round(sizeGb * 1024 ** 3)

  let rateError: string | null = null
  if (effectiveRateMode === 'bitrate' && !(bitrateMbps > 0 && bitrateMbps <= HIGHEST_MBPS)) {
    rateError = `Enter a bitrate above 0 and up to ${HIGHEST_MBPS} Mbps.`
  } else if (effectiveRateMode === 'size' && !(sizeGb > 0 && sizeGb <= LARGEST_GB)) {
    rateError = `Enter a size above 0 and up to ${LARGEST_GB} GB.`
  }

  // Choices that were read again may no longer offer a chosen track.
  const tracks: TrackSelection = {
    audioStreams: audioStreams.filter(stream => choices?.audioTracks.some(track => track.streamIndex === stream)),
    subtitles: subtitles.filter(key => choices?.subtitleTracks.some(track => track.key === key && isTextTrack(track))),
    burnInSubtitle: choices?.subtitleTracks.some(track => track.key === burnInSubtitle) ? burnInSubtitle : null,
  }

  let selection: DownloadSelectionRequest | null = null
  if (original) {
    selection = { original: true }
  } else if (choices && resolution && videoCodec && rateError === null) {
    selection = {
      original: false,
      resolution,
      videoCodec,
      rateMode: effectiveRateMode,
      rateValue: Math.max(1, rateValue),
      audioStreams: tracks.audioStreams,
      keepHdr,
    }
  }
  // Subtitles change neither the measured samples nor the size that comes from them.
  const estimateKey = original || selection === null ? null : JSON.stringify(selection)
  const estimate = useDownloadEstimate(
    Boolean(bridge && open && capabilities && choices && estimateKey),
    videoPublicId,
    capabilities,
    estimateKey,
    estimateAttempt,
  )

  const presetChoices = choices && selection ? presetChoicesFor(choices, selection, tracks) : null

  const silentByChoice = choices !== null && choices.audioTracks.length > 0 && tracks.audioStreams.length === 0
  const estimateMissing = effectiveRateMode === 'quality' && estimate.status !== 'ready' && !presetApplied
  const startDisabled = original
    ? !choices?.original.available
    : selection === null || silentByChoice || estimateMissing

  const startDownload = useMutation({
    mutationFn: async (request: { selection: DownloadSelectionRequest; device: DownloadDeviceCapabilities }) =>
      requestDownload({ video: videoPublicId, deviceId: await ensureDeviceId(), ...request }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
      onOpenChange(false)
    },
    onError: (error) => {
      const reason = apiErrorReason(error)
      setStartError(reason === null
        ? parseApiError(error, 'Could not start the download. Try again.').message
        : choiceReasonText(reason))
      if (errorStatus(error) === 409) choicesQuery.refetch().catch(() => undefined)
    },
  })

  function start() {
    if (!capabilities || !selection || startDownload.isPending) return
    setStartError(null)
    startDownload.mutate({
      selection: original
        ? selection
        : { ...selection, subtitles: tracks.subtitles, burnInSubtitle: tracks.burnInSubtitle },
      device: capabilities,
    })
  }

  /** Sets what the member chose, after which the choices are no longer the preset's. */
  function choose<Value>(set: Dispatch<SetStateAction<Value>>, value: SetStateAction<Value>) {
    set(value)
    setPresetApplied(false)
  }

  function applyPreset({ choices: preset }: DownloadPresetResource) {
    if (!choices) return
    const resolved = resolvePreset(preset, choices)
    setOriginal(false)
    setResolution(resolved.resolution)
    setVideoCodec(preset.videoCodec)
    setRateMode(preset.rateMode)
    if (preset.rateMode === 'quality') setQualityLevel(preset.rateValue)
    else if (preset.rateMode === 'bitrate') setBitrateMbps(preset.rateValue / 1_000_000)
    else setSizeGb(preset.rateValue / 1024 ** 3)
    setKeepHdr(resolved.keepHdr)
    setAudioStreams(resolved.audioStreams)
    setSubtitles(resolved.subtitles)
    setBurnInSubtitle(resolved.burnInSubtitle)
    setPresetApplied(true)
    setStartError(null)
  }

  function toggleAudio(streamIndex: number, checked: boolean) {
    if (!choices) return
    const chosen = checked ? [...audioStreams, streamIndex] : audioStreams.filter(item => item !== streamIndex)
    choose(setAudioStreams, inFileOrder(choices.audioTracks, track => track.streamIndex, chosen))
  }

  function toggleSubtitle(key: string, checked: boolean) {
    if (!choices) return
    const chosen = checked ? [...subtitles, key] : subtitles.filter(item => item !== key)
    choose(setSubtitles, inFileOrder(choices.subtitleTracks, track => track.key, chosen))
    // The file carries a track or has it in the picture, not both.
    if (checked && key === burnInSubtitle) setBurnInSubtitle(null)
  }

  function burnIn(value: string) {
    choose(setBurnInSubtitle, value === NO_BURN_IN ? null : value)
    setSubtitles(current => current.filter(key => key !== value))
  }

  if (!bridge) return null

  const textTracks = choices?.subtitleTracks.filter(isTextTrack) ?? []
  const imageTracks = choices?.subtitleTracks.filter(track => !isTextTrack(track)) ?? []
  const quality = estimate.estimate?.quality ?? null
  const estimatedBytes = estimate.estimate?.estimatedBytes ?? null
  const exceedsFreeSpace = estimate.status === 'ready'
    && estimatedBytes !== null
    && freeBytes !== null
    && estimatedBytes > freeBytes

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="wide">
        <DialogHeader>
          <DialogTitle>Download {title}</DialogTitle>
          <DialogDescription>
            Choose the resolution, codec and rate for this device.
          </DialogDescription>
        </DialogHeader>

        {probeError ? <ErrorText role="alert">{probeError}</ErrorText> : null}
        {!capabilities && !probeError ? <Helper role="status">Checking this device’s video support…</Helper> : null}
        {choicesQuery.isPending && capabilities ? <Helper role="status">Loading download choices…</Helper> : null}
        {choicesQuery.isError ? (
          <div>
            <ErrorText role="alert">Could not load the download choices.</ErrorText>
            <Button variant="ghost" size="sm" onClick={() => choicesQuery.refetch()}>Retry</Button>
          </div>
        ) : null}

        {choices ? (
          <Form>
            <Field>
              <OptionRow>
                <Checkbox
                  checked={original}
                  disabled={!choices.original.available}
                  onCheckedChange={checked => choose(setOriginal, checked === true)}
                  aria-label="Original (source file)"
                />
                <span>Original (source file)</span>
              </OptionRow>
              {!choices.original.available ? (
                <Reason>{choiceReasonText(choices.original.reason)}</Reason>
              ) : (
                <Helper>Downloads the source file untouched, with all of its tracks.</Helper>
              )}
            </Field>

            <Section aria-disabled={original}>
              <Field>
                <FieldLabel>Resolution</FieldLabel>
                <Select
                  value={resolution}
                  onValueChange={value => choose(setResolution, value)}
                  disabled={original}
                >
                  <SelectTrigger aria-label="Resolution">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {choices.resolutions.map(item => (
                      <SelectItem key={item.id} value={item.id} disabled={!item.available}>
                        {resolutionLabel(item)}
                        {!item.available ? ` — ${choiceReasonText(item.reason)}` : ''}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {choices.resolutions.filter(item => !item.available).length > 0 ? (
                  <ChoiceList>
                    {choices.resolutions.filter(item => !item.available).map(item => (
                      <Reason key={item.id}>{resolutionLabel(item)}: {choiceReasonText(item.reason)}</Reason>
                    ))}
                  </ChoiceList>
                ) : null}
              </Field>

              <Field>
                <FieldLabel>Video codec</FieldLabel>
                <OptionRow role="radiogroup" aria-label="Video codec">
                  {choices.codecs.map(codec => (
                    <CodecOption key={codec.codec}>
                      <Button
                        type="button"
                        size="sm"
                        variant={videoCodec === codec.codec && codec.available ? 'default' : 'outline'}
                        aria-pressed={videoCodec === codec.codec}
                        disabled={!codec.available || original}
                        onClick={() => {
                          choose<string>(setVideoCodec, codec.codec)
                          setKeepHdr(false)
                        }}
                      >
                        {codecLabel(codec.codec)}
                      </Button>
                      {!codec.available ? (
                        <Reason>{choiceReasonText(codec.reason, codec.codec)}</Reason>
                      ) : null}
                    </CodecOption>
                  ))}
                </OptionRow>
              </Field>

              <Field>
                <FieldLabel>Rate mode</FieldLabel>
                <OptionRow role="radiogroup" aria-label="Rate mode">
                  {(['quality', 'bitrate', 'size'] as const).map(mode => {
                    const modeChoice = rateModeChoices.find(item => item.mode === mode)
                    const available = modeChoice?.available === true
                    return (
                      <CodecOption key={mode}>
                        <Button
                          type="button"
                          size="sm"
                          variant={effectiveRateMode === mode && available ? 'default' : 'outline'}
                          aria-pressed={effectiveRateMode === mode}
                          disabled={!available || original}
                          onClick={() => choose(setRateMode, mode)}
                        >
                          {RATE_MODE_LABELS[mode]}
                        </Button>
                        {!available ? (
                          <Reason>{choiceReasonText(modeChoice?.reason)}</Reason>
                        ) : null}
                      </CodecOption>
                    )
                  })}
                </OptionRow>
              </Field>

              <InlineControls>
                {effectiveRateMode === 'quality' ? (
                  <RateValueField>
                    <FieldLabel>Quality level</FieldLabel>
                    <Select
                      value={String(qualityLevel)}
                      onValueChange={value => choose(setQualityLevel, Number(value))}
                      disabled={original}
                    >
                      <SelectTrigger aria-label="Quality level">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        {QUALITY_LEVELS.map(level => (
                          <SelectItem key={level.value} value={level.value}>{level.label}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </RateValueField>
                ) : null}
                {effectiveRateMode === 'bitrate' ? (
                  <RateValueField>
                    <FieldLabel>Average bitrate (Mbps)</FieldLabel>
                    <Input
                      type="number"
                      min={0.1}
                      max={HIGHEST_MBPS}
                      step={0.1}
                      aria-label="Average bitrate (Mbps)"
                      value={bitrateMbps}
                      disabled={original}
                      aria-invalid={rateError !== null}
                      onChange={event => choose(setBitrateMbps, Number(event.target.value))}
                    />
                  </RateValueField>
                ) : null}
                {effectiveRateMode === 'size' ? (
                  <RateValueField>
                    <FieldLabel>Target size (GB)</FieldLabel>
                    <Input
                      type="number"
                      min={0.01}
                      max={LARGEST_GB}
                      step={0.1}
                      aria-label="Target size (GB)"
                      value={sizeGb}
                      disabled={original}
                      aria-invalid={rateError !== null}
                      onChange={event => choose(setSizeGb, Number(event.target.value))}
                    />
                  </RateValueField>
                ) : null}
              </InlineControls>
              {rateError && !original ? <ErrorText role="alert">{rateError}</ErrorText> : null}

              <Field>
                <OptionRow>
                  <Checkbox
                    checked={keepHdr}
                    disabled={original || (!keepHdr && !selectedCodec?.hdr.available)}
                    onCheckedChange={checked => choose(setKeepHdr, checked === true)}
                    aria-label="Keep HDR"
                  />
                  <span>Keep HDR</span>
                </OptionRow>
                {selectedCodec && !selectedCodec.hdr.available ? (
                  <Reason>{choiceReasonText(selectedCodec.hdr.reason, selectedCodec.codec)}</Reason>
                ) : null}
              </Field>
            </Section>

            <Section>
              <Field>
                <FieldLabel>Audio</FieldLabel>
                <ChoiceList role="group" aria-label="Audio tracks">
                  {choices.audioTracks.map(track => (
                    <TrackOption key={track.streamIndex}>
                      <Checkbox
                        checked={tracks.audioStreams.includes(track.streamIndex)}
                        disabled={original}
                        onCheckedChange={checked => toggleAudio(track.streamIndex, checked === true)}
                        aria-label={`Audio track ${track.streamIndex + 1}`}
                      />
                      <TrackText>
                        <span>
                          {track.title || track.language || `Track ${track.streamIndex + 1}`}
                          {` · ${track.codec ?? 'unknown codec'}`}
                          {track.channels ? ` · ${track.channels} channels` : ''}
                          {` · ${track.action === 'copy' ? 'copy' : 'convert to AAC'}`}
                          {track.default ? ' · default' : ''}
                        </span>
                      </TrackText>
                    </TrackOption>
                  ))}
                </ChoiceList>
                {choices.audioTracks.length === 0 ? <Helper>No audio tracks are listed.</Helper> : null}
              </Field>

              <Field>
                <FieldLabel>Subtitles in the file</FieldLabel>
                {textTracks.length > 0 ? (
                  <ChoiceList role="group" aria-label="Subtitle tracks">
                    {textTracks.map(track => (
                      <TrackOption key={track.key}>
                        <Checkbox
                          checked={tracks.subtitles.includes(track.key)}
                          disabled={original}
                          onCheckedChange={checked => toggleSubtitle(track.key, checked === true)}
                          aria-label={`Subtitles ${subtitleTrackText(track)}`}
                        />
                        <span>
                          {subtitleTrackText(track)}
                          {track.default ? ' · default' : ''}
                        </span>
                      </TrackOption>
                    ))}
                  </ChoiceList>
                ) : <Helper>This video has no text subtitles.</Helper>}
              </Field>

              {choices.subtitleTracks.length > 0 ? (
                <Field>
                  <FieldLabel>Subtitles burned into the picture</FieldLabel>
                  <Select value={tracks.burnInSubtitle ?? NO_BURN_IN} onValueChange={burnIn} disabled={original}>
                    <SelectTrigger aria-label="Burned-in subtitles">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value={NO_BURN_IN}>None</SelectItem>
                      {choices.subtitleTracks.map(track => (
                        <SelectItem key={track.key} value={track.key}>{subtitleTrackText(track)}</SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  {imageTracks.length > 0 ? (
                    <Reason>
                      {imageTracks.map(subtitleTrackText).join(', ')}: {choiceReasonText('image_subtitle')}
                    </Reason>
                  ) : null}
                </Field>
              ) : null}
            </Section>

            {!original ? (
              <Section aria-label="Download estimate">
                {estimate.status === 'loading' ? (
                  <Helper role="status">Requesting a size estimate…</Helper>
                ) : null}
                {estimate.status === 'queued' ? (
                  <Helper role="status">
                    Waiting for a slot… position {estimate.estimate?.queuePosition ?? 1}
                  </Helper>
                ) : null}
                {estimate.status === 'running' ? (
                  <Helper role="status">
                    Measuring sample encodes… {estimate.estimate?.progressPercent ?? 0}%
                  </Helper>
                ) : null}
                {estimate.status === 'ready' && estimatedBytes !== null ? (
                  <ChoiceList>
                    <span>Estimated size: {formatBytes(estimatedBytes)}</span>
                    {quality ? (
                      <span>
                        Quality score: {quality.meanScore.toFixed(1)}
                        {' '}(5th percentile {quality.lowScore.toFixed(1)}, {quality.model})
                      </span>
                    ) : null}
                    {quality?.basis === 'sdr_approximation' ? (
                      <Helper>HDR quality score is an SDR approximation.</Helper>
                    ) : null}
                  </ChoiceList>
                ) : null}
                {estimate.status === 'failed' ? (
                  <div role="alert">
                    <ErrorText>Estimate failed: {estimate.error ?? 'Try again.'}</ErrorText>
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => setEstimateAttempt(current => current + 1)}
                    >
                      Retry
                    </Button>
                  </div>
                ) : null}
                {exceedsFreeSpace ? (
                  <Warning role="alert">
                    This download is larger than the free space in the downloads folder ({formatBytes(freeBytes ?? 0)}).
                  </Warning>
                ) : null}
              </Section>
            ) : null}

            {startError ? <ErrorText role="alert">{startError}</ErrorText> : null}

            <PresetPicker
              deviceId={deviceId}
              choicesForPreset={presetChoices}
              onApplyPreset={applyPreset}
            />
          </Form>
        ) : null}

        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button
            disabled={startDisabled || startDownload.isPending || !choices}
            onClick={start}
          >
            {startDownload.isPending ? 'Starting…' : 'Start'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
