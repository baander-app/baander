import styled from 'styled-components'
import { useState, useCallback, useEffect } from 'react'
import { useGetAlbumIndex, useGetArtistIndex, useGetSongIndex } from '@/shared/api-client/gen/endpoints'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import {
  Command,
  CommandDialog,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
  CommandSeparator,
} from '@/shared/components/ui/command'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

/** Minimal shapes of the search-index list results. The orval-generated index
 *  responses type `data` as `unknown[]` (paginated), so these capture only the
 *  fields SpotlightOverlay actually reads, aligned to the catalog resources. */
interface AlbumSearchItem {
  publicId?: string
  title?: string
  artists?: readonly { name: string }[]
  language?: string | null
}
interface ArtistSearchItem {
  publicId?: string
  name?: string
}
interface SongSearchItem {
  available: boolean
  publicId?: string
  title?: string
  artistName?: string
  albumName?: string
  albumLanguage?: string | null
  /** Duration in seconds (song resource field name). */
  length?: number
  /** Alternate duration field some payloads use. */
  duration?: number
}

const IconSvg = styled.svg`
  color: var(--color-muted-foreground);
  flex-shrink: 0;
`

const ItemLabel = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const ItemMeta = styled.span`
  margin-left: auto;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

function asString(val: unknown): string {
  return (val ?? '') as string
}

export function SpotlightOverlay() {
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const playTrack = usePlayerStore((s) => s.playTrack)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)

  // Listen for Cmd+K
  useEffect(() => {
    function handleKeyDown(e: KeyboardEvent) {
      if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
        e.preventDefault()
        setOpen((o) => !o)
      }
    }
    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [])

  // Debounce query
  const [debouncedQuery, setDebouncedQuery] = useState('')
  useEffect(() => {
    const timer = setTimeout(() => setDebouncedQuery(query), 200)
    return () => clearTimeout(timer)
  }, [query])

  const { data: albumsData } = useGetAlbumIndex({ q: debouncedQuery, limit: 8 })
  const { data: artistsData } = useGetArtistIndex({ q: debouncedQuery, limit: 5 })
  const { data: songsData } = useGetSongIndex({ q: debouncedQuery, limit: 8 })

  const albums = (albumsData as { data?: AlbumSearchItem[] } | undefined)?.data ?? []
  const artists = (artistsData as { data?: ArtistSearchItem[] } | undefined)?.data ?? []
  const songs = (songsData as { data?: SongSearchItem[] } | undefined)?.data ?? []
  const hasResults = albums.length > 0 || artists.length > 0 || songs.length > 0

  const handleSelectAlbum = useCallback((album: AlbumSearchItem) => {
    setSelectedItem({ type: 'album', publicId: asString(album.publicId) })
    setOpen(false)
  }, [setSelectedItem])

  const handlePlaySong = useCallback((_song: SongSearchItem, songList: SongSearchItem[], index: number) => {
    if (_song.available !== true) {
      setSelectedItem({ type: 'song', publicId: asString(_song.publicId) })
      return
    }
    const tracks: Track[] = songList.map((s) => ({
      publicId: asString(s.publicId),
      available: s.available,
      title: asString(s.title),
      artistName: asString(s.artistName),
      albumName: asString(s.albumName),
      albumLanguage: s.albumLanguage ?? undefined,
      duration: typeof s.length === 'number' ? s.length : s.duration,
    }))
    playTrack(tracks[index], tracks.filter((track) => track.available === true))
    setOpen(false)
  }, [playTrack, setSelectedItem])

  return (
    <CommandDialog open={open} onOpenChange={setOpen}>
      <Command>
      <CommandInput
        placeholder="Search albums, artists, songs..."
        value={query}
        onValueChange={setQuery}
      />
      <CommandList>
        {!debouncedQuery && (
          <CommandEmpty>Start typing to search...</CommandEmpty>
        )}
        {debouncedQuery && !hasResults && (
          <CommandEmpty>No results for "<ContentText textRole="body" text={debouncedQuery} />"</CommandEmpty>
        )}

        {artists.length > 0 && (
          <>
            <CommandGroup heading="Artists">
              {artists.map((artist, i) => (
                <CommandItem
                  key={asString(artist.publicId) ?? `artist-${i}`}
                  value={`artist-${asString(artist.name)}`}
                  onSelect={() => {
                    setSelectedItem({ type: 'artist', publicId: asString(artist.publicId) })
                    setOpen(false)
                  }}
                >
                  <ArtistIcon />
                  <ItemLabel><ContentText textRole="body" text={asString(artist.name)} /></ItemLabel>
                </CommandItem>
              ))}
            </CommandGroup>
            <CommandSeparator />
          </>
        )}

        {albums.length > 0 && (
          <>
            <CommandGroup heading="Albums">
              {albums.map((album, i) => (
                <CommandItem
                  key={asString(album.publicId) ?? `album-${i}`}
                  value={`album-${asString(album.title)}`}
                  onSelect={() => handleSelectAlbum(album)}
                >
                  <DiscIcon />
                  <ItemLabel>
                    <ContentText textRole="body" text={asString(album.title)} language={album.language} />
                  </ItemLabel>
                  <ItemMeta><ContentText textRole="caption" text={album.artists?.map((artist) => artist.name).join(', ') ?? ''} /></ItemMeta>
                </CommandItem>
              ))}
            </CommandGroup>
            <CommandSeparator />
          </>
        )}

        {songs.length > 0 && (
          <CommandGroup heading="Songs">
            {songs.map((song, i) => (
              <CommandItem
                key={asString(song.publicId) ?? `song-${i}`}
                value={`song-${asString(song.title)}`}
                onSelect={() => handlePlaySong(song, songs, i)}
              >
                <MusicIcon />
                <ItemLabel>
                  <ContentText textRole="body" text={asString(song.title)} language={song.albumLanguage} />
                  {song.available === false && <span> · Unavailable</span>}
                </ItemLabel>
                <ItemMeta><ContentText textRole="caption" text={asString(song.artistName)} /></ItemMeta>
              </CommandItem>
            ))}
          </CommandGroup>
        )}
      </CommandList>
      </Command>
    </CommandDialog>
  )
}

function MusicIcon() {
  return (
    <IconSvg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
      <path d="M9 18V5l12-2v13" />
      <circle cx="6" cy="18" r="3" />
      <circle cx="18" cy="16" r="3" />
    </IconSvg>
  )
}

function DiscIcon() {
  return (
    <IconSvg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
      <circle cx="12" cy="12" r="10" />
      <circle cx="12" cy="12" r="3" />
    </IconSvg>
  )
}

function ArtistIcon() {
  return (
    <IconSvg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
      <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
      <circle cx="12" cy="7" r="4" />
    </IconSvg>
  )
}
