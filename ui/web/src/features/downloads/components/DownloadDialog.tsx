import { useEffect, useMemo, useRef, useState } from 'react'
import styled from 'styled-components'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  postDownloadChoices,
  postDownloadCreate,
  type DownloadChoicesResource,
  type DownloadDeviceCapabilities,
  type DownloadPresetChoicesRequest,
  type DownloadPresetResource,
  type DownloadResource,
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
import {
  downloadAccount,
  getDownloadBridge,
  newRequestId,
} from '../services/download-bridge'
import {
  choiceReasonText,
  codecLabel,
  serverReasonText,
} from '../services/download-presentation'
import { resolveDownloadDeviceId } from '../services/device-registration'
import { startTransferForDownload, type DownloadTitleMetadata } from '../services/download-transfer'
import { PresetPicker } from './PresetPicker'

const Form = styled.div`
  display: grid;
  gap: var(--space-md);
  max-height: min(58vh, 34rem);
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

function presetChoicesFor(
  choices: DownloadChoicesResource | null,
  selection: DownloadSelectionRequest | null,
  audioStreams: number[],
  subtitleKey: string,
  burnIn: boolean,
): DownloadPresetChoicesRequest | null {
  if (!choices || !selection || selection.original) return null
  if (!selection.resolution || !selection.videoCodec || !selection.rateMode || !selection.rateValue) return null
  const languages: string[] = []
  for (const stream of audioStreams) {
    const track = choices.audioTracks.find(item => item.streamIndex === stream)
    if (track?.language && !languages.includes(track.language)) languages.push(track.language)
  }
  const subtitle = choices.subtitleTracks.find(track => track.key === subtitleKey)
  return {
    resolution: selection.resolution,
    videoCodec: selection.videoCodec,
    rateMode: selection.rateMode,
    rateValue: selection.rateValue,
    audioLanguages: languages,
    subtitleLanguage: subtitle?.language ?? null,
    burnInSubtitles: burnIn,
    keepHdr: selection.keepHdr === true,
  }
}

interface DownloadDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  videoPublicId: string
  title: string
  titleMetadata?: DownloadTitleMetadata
  initialReason?: string | null
  onStarted?: (download: DownloadResource) => void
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
  titleMetadata,
  initialReason,
  onStarted,
}: DownloadDialogProps) {
  const bridge = getDownloadBridge()
  const client = useQueryClient()
  const userId = useAuthStore(state => state.user?.publicId ?? null)
  const account = useMemo(() => downloadAccount(userId), [userId])
  const { deviceId, refetch: refetchDevice } = useDownloadDevice()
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
  const [subtitleKey, setSubtitleKey] = useState('none')
  const [burnIn, setBurnIn] = useState(false)
  const [activePresetId, setActivePresetId] = useState<string | null>(null)
  const [estimateAttempt, setEstimateAttempt] = useState(0)
  const [startError, setStartError] = useState<string | null>(
    initialReason ? serverReasonText(initialReason) : null,
  )
  // Dialog hosts mount it only when open, so the initial reason above is the opening refusal.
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
    const defaultAudio = choices.audioTracks.filter(track => track.default)
    setAudioStreams(defaultAudio.length > 0
      ? defaultAudio.map(track => track.streamIndex)
      : choices.audioTracks.slice(0, 1).map(track => track.streamIndex))
    setOriginal(false)
    setKeepHdr(false)
    setSubtitleKey('none')
    setBurnIn(false)
    setActivePresetId(null)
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

  let selection: DownloadSelectionRequest | null = null
  if (choices && videoPublicId) {
    if (original) {
      selection = { original: true }
    } else if (resolution && videoCodec && Number.isFinite(rateValue) && rateValue >= 1) {
      selection = {
        original: false,
        resolution,
        videoCodec,
        rateMode: effectiveRateMode,
        rateValue: Math.max(1, Math.round(rateValue)),
        audioStreams: [...audioStreams].sort((left, right) => left - right),
        keepHdr,
      }
    }
  }
  const selectionKey = original || selection === null ? null : JSON.stringify(selection)

  const estimate = useDownloadEstimate(
    Boolean(bridge && open && capabilities && choices && !original && selection),
    videoPublicId,
    capabilities,
    selectionKey,
    estimateAttempt,
  )

  const presetChoices = presetChoicesFor(choices, selection, audioStreams, subtitleKey, burnIn)

  const selectedSubtitle = choices?.subtitleTracks.find(track => track.key === subtitleKey) ?? null
  const startDisabled = original
    ? !choices?.original.available
    : activePresetId === null && (
      !selection
      || (selection.audioStreams?.length ?? 0) === 0
      || (effectiveRateMode === 'quality' && estimate.status !== 'ready')
    )

  const startDownload = useMutation({
    mutationFn: (variables: StartVariables) => {
      if (!variables.presetId && !variables.selection) {
        throw new Error('Choose a download option first.')
      }
      return postDownloadCreate({
        requestId: variables.requestId,
        video: variables.video,
        deviceId: variables.deviceId,
        device: variables.capabilities,
        ...(variables.presetId !== null
          ? { presetId: variables.presetId }
          : { selection: variables.selection ?? undefined }),
      })
    },
    onSuccess: async (response) => {
      const download = response.data
      if (download && bridge) {
        Promise.resolve(startTransferForDownload(bridge, account, download, title, titleMetadata)).catch(() => undefined)
      }
      await client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
      onStarted?.(download)
      onOpenChange(false)
    },
    onError: (error) => {
      const status = (error as { response?: { status?: number } })?.response?.status
      const reason = apiErrorReason(error)
      if (status === 409 && reason) {
        setStartError(choiceReasonText(reason))
        choicesQuery.refetch().catch(() => undefined)
        return
      }
      setStartError(parseApiError(error, 'Could not start the download. Try again.').message)
    },
  })

  async function start() {
    if (!capabilities || startDownload.isPending) return
    setStartError(null)
    try {
      const startedDeviceId = deviceId ?? await resolveDownloadDeviceId()
      if (deviceId === null) refetchDevice().catch(() => undefined)
      startDownload.mutate({
        video: videoPublicId,
        capabilities,
        deviceId: startedDeviceId,
        requestId: newRequestId(),
        presetId: activePresetId,
        selection,
      })
    } catch {
      setStartError('Could not register this device for downloads. Try again.')
    }
  }

  function clearPreset() {
    setActivePresetId(null)
  }

  function updateOriginal(checked: boolean) {
    setOriginal(checked)
    clearPreset()
  }

  function applyPreset(preset: DownloadPresetResource) {
    const presetChoices = preset.choices
    setOriginal(false)
    setResolution(presetChoices.resolution)
    setVideoCodec(presetChoices.videoCodec)
    setRateMode(presetChoices.rateMode)
    if (presetChoices.rateMode === 'quality') setQualityLevel(presetChoices.rateValue)
    else if (presetChoices.rateMode === 'bitrate') setBitrateMbps(presetChoices.rateValue / 1_000_000)
    else setSizeGb(presetChoices.rateValue / 1024 ** 3)
    setKeepHdr(presetChoices.keepHdr)
    setBurnIn(presetChoices.burnInSubtitles)
    if (choices) {
      const matchedAudio = choices.audioTracks
        .filter(track => track.language !== null && presetChoices.audioLanguages.includes(track.language))
        .map(track => track.streamIndex)
      const fallbackAudio = choices.audioTracks.filter(track => track.default).map(track => track.streamIndex)
      setAudioStreams(matchedAudio.length > 0
        ? matchedAudio
        : fallbackAudio.length > 0
          ? fallbackAudio
          : choices.audioTracks.slice(0, 1).map(track => track.streamIndex))
      const matchedSubtitle = presetChoices.subtitleLanguage === null
        ? null
        : choices.subtitleTracks.find(track => track.language === presetChoices.subtitleLanguage)
      setSubtitleKey(matchedSubtitle?.key ?? 'none')
    }
    setActivePresetId(preset.id)
    setStartError(null)
  }

  function toggleAudio(streamIndex: number, checked: boolean) {
    clearPreset()
    setAudioStreams(current => {
      if (checked) return current.includes(streamIndex) ? current : [...current, streamIndex].sort((a, b) => a - b)
      return current.filter(item => item !== streamIndex)
    })
  }

  if (!bridge) return null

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
                  onCheckedChange={checked => updateOriginal(checked === true)}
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
                  onValueChange={value => {
                    setResolution(value)
                    clearPreset()
                  }}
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
                          setVideoCodec(codec.codec)
                          setKeepHdr(false)
                          clearPreset()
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
                          onClick={() => {
                            setRateMode(mode)
                            clearPreset()
                          }}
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
                      onValueChange={value => {
                        setQualityLevel(Number(value))
                        clearPreset()
                      }}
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
                      step={0.1}
                      aria-label="Average bitrate (Mbps)"
                      value={bitrateMbps}
                      disabled={original}
                      onChange={event => {
                        setBitrateMbps(Number(event.target.value))
                        clearPreset()
                      }}
                    />
                  </RateValueField>
                ) : null}
                {effectiveRateMode === 'size' ? (
                  <RateValueField>
                    <FieldLabel>Target size (GB)</FieldLabel>
                    <Input
                      type="number"
                      min={0.01}
                      step={0.1}
                      aria-label="Target size (GB)"
                      value={sizeGb}
                      disabled={original}
                      onChange={event => {
                        setSizeGb(Number(event.target.value))
                        clearPreset()
                      }}
                    />
                  </RateValueField>
                ) : null}
              </InlineControls>

              <Field>
                <OptionRow>
                  <Checkbox
                    checked={keepHdr}
                    disabled={original || !selectedCodec?.hdr.available}
                    onCheckedChange={checked => {
                      setKeepHdr(checked === true)
                      clearPreset()
                    }}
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
                <ChoiceList aria-label="Audio tracks">
                  {choices.audioTracks.map(track => (
                    <TrackOption key={track.streamIndex}>
                      <Checkbox
                        checked={audioStreams.includes(track.streamIndex)}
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
                <FieldLabel>Subtitle</FieldLabel>
                <Select
                  value={subtitleKey}
                  onValueChange={value => {
                    setSubtitleKey(value)
                    const track = choices.subtitleTracks.find(item => item.key === value)
                    if (!track) setBurnIn(false)
                    else if (track.delivery === 'burn_in') setBurnIn(true)
                    clearPreset()
                  }}
                  disabled={original}
                >
                  <SelectTrigger aria-label="Subtitle">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="none">None</SelectItem>
                    {choices.subtitleTracks.map(track => (
                      <SelectItem key={track.key} value={track.key}>
                        {track.language}
                        {track.title ? ` · ${track.title}` : ''}
                        {track.delivery === 'burn_in' ? ' (burn in only)' : ''}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {selectedSubtitle?.reason === 'image_subtitle' ? (
                  <Reason>{choiceReasonText(selectedSubtitle.reason)}</Reason>
                ) : null}
                <OptionRow>
                  <Checkbox
                    checked={burnIn}
                    disabled={original || subtitleKey === 'none'}
                    onCheckedChange={checked => {
                      setBurnIn(checked === true)
                      clearPreset()
                    }}
                    aria-label="Burn in subtitles"
                  />
                  <span>Burn in subtitles</span>
                </OptionRow>
              </Field>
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
              onSaved={preset => setActivePresetId(preset.id)}
              onDeleted={presetId => {
                if (activePresetId === presetId) setActivePresetId(null)
              }}
            />
          </Form>
        ) : null}

        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button
            disabled={startDisabled || startDownload.isPending || !choices}
            onClick={() => { start().catch(() => undefined) }}
          >
            {startDownload.isPending ? 'Starting…' : 'Start'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

interface StartVariables {
  video: string
  capabilities: DownloadDeviceCapabilities
  deviceId: string
  requestId: string
  presetId: string | null
  selection: DownloadSelectionRequest | null
}
