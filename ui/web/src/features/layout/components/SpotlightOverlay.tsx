import styled from 'styled-components'
import { useState, useCallback, useEffect } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAudiobooks } from '@/features/audiobooks/api/hooks'
import { bookRoute as audiobookRoute } from '@/features/audiobooks/lib/audiobook-routes'
import { useBooks } from '@/features/books/api/hooks'
import { bookRoute } from '@/features/books/lib/book-routes'
import { useOfferedMediaTypes } from '@/features/layout/hooks/use-offered-media-types'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import type { MediaType } from '@/features/layout/stores/media-mode-store'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { useEpisodes, useShows } from '@/features/podcasts/api/hooks'
import { episodeRoute, showRoute } from '@/features/podcasts/lib/podcast-routes'
import { useIssuesNamed, usePublications } from '@/features/reading/api/hooks'
import { IssueName } from '@/features/reading/components/IssueName'
import { useReadingKinds } from '@/features/reading/hooks/use-reading-kinds'
import { issueRoute, openPublicationRoute } from '@/features/reading/lib/reading-routes'
import { useGetAlbumIndex, useGetArtistIndex, useGetSongIndex } from '@/shared/api-client/gen/endpoints'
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
import { ContentText, ContentTextList } from '@/shared/typography'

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

/** What the field promises to find, by the media types that the member has. */
function searchInvitation(offered: readonly MediaType[], reads: ReturnType<typeof useReadingKinds>): string {
  const things = [
    'albums',
    'artists',
    'songs',
    ...(offered.includes('podcasts') ? ['podcasts'] : []),
    ...(offered.includes('audiobooks') ? ['audiobooks'] : []),
    ...(offered.includes('ebooks') && reads.issues ? ['magazines', 'comics'] : []),
    ...(offered.includes('ebooks') && reads.books ? ['books'] : []),
  ]

  return `Search ${things.join(', ')}...`
}

function asString(val: unknown): string {
  return (val ?? '') as string
}

export function SpotlightOverlay() {
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const playTrack = usePlayerStore((s) => s.playTrack)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const offered = useOfferedMediaTypes()
  const reads = useReadingKinds()
  const navigate = useNavigate()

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
  const searches = (type: MediaType) => offered.includes(type) && debouncedQuery !== ''
  const shows = useShows({ q: debouncedQuery, limit: 3 }, searches('podcasts')).data?.data ?? []
  const episodes = useEpisodes({ q: debouncedQuery, limit: 5 }, searches('podcasts')).data?.data ?? []
  const audiobooks = useAudiobooks({ q: debouncedQuery, limit: 5 }, searches('audiobooks')).data?.data ?? []
  const books = useBooks({ q: debouncedQuery, limit: 5 }, searches('ebooks') && reads.books).data?.data ?? []
  const titles = usePublications({ q: debouncedQuery, limit: 5 }, searches('ebooks') && reads.issues).data?.data ?? []
  const issues = useIssuesNamed({ q: debouncedQuery, limit: 5 }, searches('ebooks') && reads.issues).data?.data ?? []
  const hasResults = [albums, artists, songs, shows, episodes, audiobooks, books, titles, issues].some((results) => results.length > 0)

  const openPage = (route: string) => {
    navigate(route)
    setOpen(false)
  }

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
        placeholder={searchInvitation(offered, reads)}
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
                <ItemLabel>
                  <ContentText textRole="body" text={asString(song.title)} language={song.albumLanguage} />
                  {song.available === false && <span> · Unavailable</span>}
                </ItemLabel>
                <ItemMeta><ContentText textRole="caption" text={asString(song.artistName)} /></ItemMeta>
              </CommandItem>
            ))}
          </CommandGroup>
        )}

        {/* The server matches narrators, months and spellings that the text of an item does not hold, so its keywords are the query. */}
        {(shows.length > 0 || episodes.length > 0) && (
          <>
            <CommandSeparator />
            <CommandGroup heading="Podcasts">
              {shows.map((show) => (
                <CommandItem
                  key={show.publicId}
                  value={`show-${show.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(showRoute(show.publicId))}
                >
                  <ItemLabel><ContentText textRole="body" text={show.title} /></ItemLabel>
                  <ItemMeta>Show</ItemMeta>
                </CommandItem>
              ))}
              {episodes.map((episode) => (
                <CommandItem
                  key={episode.publicId}
                  value={`episode-${episode.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(episodeRoute(episode.publicId))}
                >
                  <ItemLabel><ContentText textRole="body" text={episode.title} /></ItemLabel>
                  <ItemMeta><ContentText textRole="caption" text={episode.show.title} /></ItemMeta>
                </CommandItem>
              ))}
            </CommandGroup>
          </>
        )}

        {audiobooks.length > 0 && (
          <>
            <CommandSeparator />
            <CommandGroup heading="Audiobooks">
              {audiobooks.map((book) => (
                <CommandItem
                  key={book.publicId}
                  value={`audiobook-${book.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(audiobookRoute(book.publicId))}
                >
                  <ItemLabel><ContentText textRole="body" text={book.title} /></ItemLabel>
                  <ItemMeta><ContentTextList textRole="caption" names={book.authors} /></ItemMeta>
                </CommandItem>
              ))}
            </CommandGroup>
          </>
        )}

        {books.length > 0 && (
          <>
            <CommandSeparator />
            <CommandGroup heading="Books">
              {books.map((book) => (
                <CommandItem
                  key={book.publicId}
                  value={`book-${book.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(bookRoute(book.publicId))}
                >
                  <ItemLabel><ContentText textRole="body" text={book.title} language={book.language} /></ItemLabel>
                  <ItemMeta><ContentTextList textRole="caption" names={book.authors} /></ItemMeta>
                </CommandItem>
              ))}
            </CommandGroup>
          </>
        )}

        {titles.length > 0 && (
          <>
            <CommandSeparator />
            <CommandGroup heading="Titles">
              {titles.map((title) => (
                <CommandItem
                  key={title.publicId}
                  value={`title-${title.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(openPublicationRoute(title))}
                >
                  <ItemLabel><ContentText textRole="body" text={title.title} /></ItemLabel>
                </CommandItem>
              ))}
            </CommandGroup>
          </>
        )}

        {issues.length > 0 && (
          <>
            <CommandSeparator />
            <CommandGroup heading="Issues">
              {issues.map((issue) => (
                <CommandItem
                  key={issue.publicId}
                  value={`issue-${issue.publicId}`}
                  keywords={[query]}
                  onSelect={() => openPage(issueRoute(issue.publicId))}
                >
                  <ItemLabel><ContentText textRole="body" text={issue.publication.title} /></ItemLabel>
                  <ItemMeta><IssueName issue={issue} textRole="caption" withStory /></ItemMeta>
                </CommandItem>
              ))}
            </CommandGroup>
          </>
        )}
      </CommandList>
      </Command>
    </CommandDialog>
  )
}
