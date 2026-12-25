import styled, { css } from 'styled-components'
import { useRef, useCallback } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import { Play } from 'lucide-react'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { useSelectionStore } from '../stores/selection-store'
import { SongContextMenu } from './menus/SongContextMenu'
import { formatDuration } from '@/shared/utils/format-duration'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const EmptyContainer = styled.div`
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
`

const EmptyText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ScrollContainer = styled.div`
  flex: 1;
  overflow-y: auto;
`

const TrackRow = styled.div<{ $isPlaying: boolean }>`
  position: absolute;
  top: 0;
  left: 0;
  display: flex;
  width: 100%;
  cursor: default;
  align-items: center;
  padding: 0 1rem;

  ${({ $isPlaying }) =>
    $isPlaying
      ? css`color: var(--color-foreground);`
      : css`
        color: color-mix(in srgb, var(--color-foreground) 80%, transparent);
        &:hover {
          background-color: color-mix(in srgb, var(--color-highlight) 40%, transparent);
        }
      `}
`

const TrackNumber = styled.span`
  position: relative;
  width: 2.5rem;
  flex-shrink: 0;
  text-align: right;
  ${textRole('caption')}
  font-variant-numeric: tabular-nums;
  color: var(--color-muted-foreground);
`

/** The track number or the playing mark, which gives way to the Play button. */
const TrackMark = styled.span`
  ${TrackRow}:hover &,
  ${TrackNumber}:has(:focus-visible) & {
    visibility: hidden;
  }
`

const PlayIconButton = styled.button`
  ${focusVisibleRing}
  position: absolute;
  inset-block: 0;
  right: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0 0.25rem;
  border: none;
  border-radius: var(--radius-sm);
  background: none;
  cursor: pointer;
  color: var(--color-foreground);
  opacity: 0;

  ${TrackRow}:hover &,
  &:focus-visible {
    opacity: 1;
  }
`

const TrackTitle = styled.span`
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 0 0.5rem;
  ${textRole('body-sm')}
`

const TrackTitleText = styled(ContentText)`
  font-weight: 500;
`

const TrackArtist = styled(ContentText)`
  width: 25%;
  flex-shrink: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 0 0.5rem;
  color: var(--color-muted-foreground);
`

const TrackDuration = styled.span`
  width: 4rem;
  flex-shrink: 0;
  text-align: right;
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const EqualizerSvg = styled.svg`
  fill: currentColor;
  display: inline-block;
  color: var(--accent-derived-foreground, var(--color-accent-text));
`

const EqualizerBar = styled.rect`
  animation: equalizer-bar 0.6s ease-out infinite;
`

interface AlbumTrackListProps {
  songs: Record<string, unknown>[]
  albumTitle: string
  /** The album's stored release language, which its songs inherit. */
  albumLanguage?: string | null
  albumPublicId?: string
}

const ROW_HEIGHT = 32

function EqualizerIcon() {
  return (
    <EqualizerSvg width="14" height="14" viewBox="0 0 14 14">
      <EqualizerBar x="1" y="8" width="2.5" height="5" rx="1" style={{ animationDelay: '0s' }} />
      <EqualizerBar x="5.5" y="4" width="2.5" height="9" rx="1" style={{ animationDelay: '0.15s' }} />
      <EqualizerBar x="10" y="6" width="2.5" height="7" rx="1" style={{ animationDelay: '0.3s' }} />
    </EqualizerSvg>
  )
}

export function AlbumTrackList({ songs, albumTitle, albumLanguage, albumPublicId }: AlbumTrackListProps) {
  const parentRef = useRef<HTMLDivElement>(null)
  const currentTrack = usePlayerStore((s) => s.currentTrack)
  const playTrack = usePlayerStore((s) => s.playTrack)
  const select = useSelectionStore((s) => s.select)

  const virtualizer = useVirtualizer({
    count: songs.length,
    getScrollElement: () => parentRef.current,
    estimateSize: () => ROW_HEIGHT,
    overscan: 30,
    getItemKey: (i) => String(songs[i]?.publicId ?? i),
  })

  const buildTracks = useCallback((): Track[] => {
    return songs.map((s: Record<string, unknown>) => ({
      publicId: String(s.publicId ?? ''),
      available: s.available === true,
      title: String(s.title ?? ''),
      artistName: s.artistName ? String(s.artistName) : undefined,
      albumName: albumTitle,
      albumLanguage: albumLanguage ?? undefined,
      albumPublicId,
      duration: typeof s.length === 'number' ? s.length : (typeof s.duration === 'number' ? s.duration : undefined),
    }))
  }, [songs, albumTitle, albumLanguage, albumPublicId])

  const handlePlayTrack = useCallback(
    (index: number) => {
      if (songs[index]?.available !== true) return
      const tracks = buildTracks()
      if (tracks[index]) {
        playTrack(tracks[index], tracks.filter((track) => track.available === true))
      }
    },
    [buildTracks, playTrack, songs],
  )

  if (songs.length === 0) {
    return (
      <EmptyContainer>
        <EmptyText>No songs</EmptyText>
      </EmptyContainer>
    )
  }

  return (
    <ScrollContainer ref={parentRef}>
      <div
        style={{
          height: `${virtualizer.getTotalSize()}px`,
          width: '100%',
          position: 'relative',
        }}
      >
        {virtualizer.getVirtualItems().map((virtualRow) => {
          const song = songs[virtualRow.index]
          const publicId = String(song.publicId ?? '')
          const title = String(song.title ?? '')
          const artistName = song.artistName ? String(song.artistName) : undefined
          const duration = typeof song.length === 'number' ? song.length : (typeof song.duration === 'number' ? song.duration : undefined)
          const trackNumber = typeof song.track === 'number' ? song.track : virtualRow.index + 1
          const isPlaying = currentTrack?.publicId === publicId

          return (
            <SongContextMenu
              key={publicId}
              song={{
                publicId,
                available: song.available === true,
                title,
                artistName,
                albumName: albumTitle,
                albumLanguage: albumLanguage ?? undefined,
                duration,
                albumId: song.albumId ? String(song.albumId) : undefined,
                artistId: song.artistId ? String(song.artistId) : undefined,
              }}
            >
              <TrackRow
                $isPlaying={isPlaying}
                style={{
                  height: `${virtualRow.size}px`,
                  transform: `translateY(${virtualRow.start}px)`,
                }}
                onClick={() => select(publicId, 'song')}
                onDoubleClick={() => handlePlayTrack(virtualRow.index)}
              >
                <TrackNumber>
                  <TrackMark>{isPlaying ? <EqualizerIcon /> : trackNumber}</TrackMark>
                  <PlayIconButton
                    type="button"
                    onClick={(e) => {
                      e.stopPropagation()
                      handlePlayTrack(virtualRow.index)
                    }}
                    disabled={song.available !== true}
                    aria-label={`Play ${title}`}
                  >
                    <Play size={10} fill="currentColor" />
                  </PlayIconButton>
                </TrackNumber>

                {/* Title */}
                <TrackTitle>
                  <TrackTitleText textRole="body-sm" text={title} language={albumLanguage} />
                  {song.available === false && <span> · Unavailable</span>}
                </TrackTitle>

                {/* Artist (for compilations) */}
                <TrackArtist textRole="body-sm" text={artistName ?? ''} />

                {/* Duration */}
                <TrackDuration>
                  {duration !== undefined ? formatDuration(duration) : '\u2014'}
                </TrackDuration>
              </TrackRow>
            </SongContextMenu>
          )
        })}
      </div>
    </ScrollContainer>
  )
}
