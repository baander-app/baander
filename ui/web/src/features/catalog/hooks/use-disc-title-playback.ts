import { useEffect, useEffectEvent, useRef } from 'react'
import type { DiscMenuTitle } from '../api/disc-menu-api'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { discTrackChoice } from '../utils/disc-tracks'
import { useVideoPlaybackInformation } from './use-video-playback-information'

/**
 * Follows this tab's playback of a title a disc menu started. Once the local player presents the
 * title and its track list is known, it selects the audio and subtitle the menu chose, once per
 * start of the title; a subtitle the player cannot select is left as it is. When playback of the
 * title reaches its end, it reports that end. The title is null between menu sessions, whose title
 * sequences each start from 1.
 *
 * The presentation store keeps a video's last player state until the player changes state again,
 * so an earlier title of the same video can still read `ended`. Both steps wait until the player
 * has been seen in another state since this start of the title.
 */
export function useDiscTitlePlayback(title: DiscMenuTitle | null, onEnded: () => void): void {
  const videoId = useVideoPresentation(state => state.videoId)
  const playerState = useVideoPresentation(state => state.state)
  const commands = useVideoPresentation(state => state.commands)
  const available = useVideoPresentation(state => state.controlsAvailable)
  const subtitles = useVideoPresentation(state => state.subtitles)
  const information = useVideoPlaybackInformation(title?.videoPublicId ?? '')
  const underway = useRef<number | null>(null)
  const audioApplied = useRef<number | null>(null)
  const subtitleApplied = useRef<number | null>(null)
  const reportEnd = useEffectEvent(onEnded)
  const presenting = title !== null && videoId === title.videoPublicId
  const playing = presenting && playerState !== null && playerState !== 'ended'
  const sequence = title?.sequence ?? null

  useEffect(() => {
    if (sequence === null) {
      // Sequences count per menu session, and a new session starts from 1 again.
      underway.current = null
      audioApplied.current = null
      subtitleApplied.current = null
    } else if (playing) {
      underway.current = sequence
    }
  }, [playing, sequence])

  useEffect(() => {
    if (!presenting || underway.current !== title.sequence || !available || !commands || !information.data) {
      return
    }

    const choice = discTrackChoice(information.data, title)
    const { audioStreamIndex, audioOffsetMs, subtitle, reportError } = useVideoPresentation.getState()

    if (audioApplied.current !== title.sequence) {
      audioApplied.current = title.sequence

      if (choice.audioIndex !== null && choice.audioIndex !== audioStreamIndex) {
        commands.setAudio(choice.audioIndex, audioOffsetMs).catch(reportError)
      }
    }

    // The selectable subtitles can arrive after the track list.
    const selectable = choice.subtitleKey === 'off' || subtitles.some(item => item.id === choice.subtitleKey)

    if (subtitleApplied.current !== title.sequence && choice.subtitleKey !== null && selectable) {
      subtitleApplied.current = title.sequence

      if (choice.subtitleKey !== subtitle) {
        commands.setSubtitle(choice.subtitleKey)
      }
    }
  }, [presenting, playing, available, commands, information.data, subtitles, title])

  useEffect(() => {
    if (presenting && playerState === 'ended' && underway.current === sequence) {
      reportEnd()
    }
  }, [presenting, playerState, sequence])
}
