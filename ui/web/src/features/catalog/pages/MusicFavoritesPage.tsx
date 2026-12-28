import type { ReactNode } from 'react'
import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import {
  useGetLovedAlbums,
  useGetLovedArtists,
  useGetLovedSongs,
  type ArtistResource,
  type PaginatedResponseMeta,
  type SongResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/shared/components/ui/tabs'
import { textRole } from '@/shared/theme'
import { AlbumGridItem } from '../components/AlbumGridItem'
import { ArtistGridItem } from '../components/ArtistGridItem'
import { ListRow, type ListSongData } from '../components/ListRow'
import { asAlbums } from '../utils/api-adapters'

const TABS = ['songs', 'albums', 'artists'] as const

type FavoritesTab = (typeof TABS)[number]

const PAGE_SIZE = 48

const ROW_HEIGHT = 32

const PageContainer = styled.div`
  height: 100%;
  overflow-y: auto;
  padding: var(--space-lg);
  display: flex;
  flex-direction: column;
  gap: var(--space-lg);
  min-width: 0;
`

const PageTitle = styled.h1`
  ${textRole('title-lg')}
  margin: 0;
`

const Panel = styled(TabsContent)`
  display: flex;
  flex-direction: column;
  gap: var(--space-lg);
  padding-top: var(--space-md);
  min-width: 0;
`

const CardGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: var(--space-md);
  min-width: 0;
`

const SongRows = styled.div`
  position: relative;
  width: 100%;
`

const Muted = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
  margin: 0;
`

const PageInfo = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Pages = styled.nav`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
`

function favoritesTab(value: string | null): FavoritesTab {
  return TABS.find(tab => tab === value) ?? 'songs'
}

function listSong(song: SongResource, index: number): ListSongData {
  return {
    publicId: song.publicId,
    title: song.title,
    available: song.available,
    artistName: song.artistName ?? undefined,
    albumName: song.albumName ?? undefined,
    albumLanguage: song.albumLanguage ?? undefined,
    year: song.year ?? undefined,
    duration: song.length ?? undefined,
    bitrate: song.bitrate ?? undefined,
    createdAt: song.createdAt,
    albumId: song.albumId,
    albumPublicId: song.albumId,
    index,
  }
}

interface FavoritesListProps {
  label: string
  loading: boolean
  failed: boolean
  retry: () => unknown
  meta?: PaginatedResponseMeta
  emptyText: string
  onPage: (page: number) => void
  children: ReactNode
}

function FavoritesList({ label, loading, failed, retry, meta, emptyText, onPage, children }: FavoritesListProps) {
  const [search] = useSearchParams()
  if (loading) {
    return <Skeleton role="status" aria-label={`Loading favorite ${label}`} style={{ width: '100%', height: '12rem' }} />
  }
  if (failed) {
    return (
      <div role="alert">
        <Muted>Could not load your favorite {label}.</Muted>
        <Button variant="ghost" onClick={() => retry()}>Retry</Button>
      </div>
    )
  }
  if (meta === undefined || meta.total === 0) {
    return <Muted>{emptyText}</Muted>
  }
  if (meta.current_page > meta.last_page) {
    const params = new URLSearchParams(search)
    params.set('page', String(meta.last_page))
    return <Navigate to={{ search: params.toString() }} replace />
  }
  return (
    <>
      {children}
      {meta.last_page > 1 && (
        <Pages aria-label={`Favorite ${label} pages`}>
          <Button variant="ghost" size="sm" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>
            <ChevronLeft size={14} />
            Previous
          </Button>
          <PageInfo>{meta.current_page} / {meta.last_page}</PageInfo>
          <Button variant="ghost" size="sm" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>
            Next
            <ChevronRight size={14} />
          </Button>
        </Pages>
      )}
    </>
  )
}

interface FavoritesTabProps {
  page: number
  onPage: (page: number) => void
}

function FavoriteSongs({ page, onPage }: FavoritesTabProps) {
  const query = useGetLovedSongs({ page, limit: PAGE_SIZE })
  // The generated page type intersects `unknown[]` with the item list; the declaration narrows it.
  const loved: SongResource[] = query.data?.data ?? []
  const songs = loved.map((song, index) => listSong(song, (page - 1) * PAGE_SIZE + index + 1))
  return (
    <FavoritesList
      label="songs"
      loading={query.isPending}
      failed={query.isError}
      retry={query.refetch}
      meta={query.data?.meta}
      emptyText="Favorite a song from its menu to find it here."
      onPage={onPage}
    >
      <SongRows style={{ height: songs.length * ROW_HEIGHT }}>
        {songs.map((song, index) => (
          <ListRow
            key={song.publicId}
            song={song}
            allSongs={songs}
            style={{ height: ROW_HEIGHT, transform: `translateY(${index * ROW_HEIGHT}px)` }}
          />
        ))}
      </SongRows>
    </FavoritesList>
  )
}

function FavoriteAlbums({ page, onPage }: FavoritesTabProps) {
  const query = useGetLovedAlbums({ page, limit: PAGE_SIZE })
  return (
    <FavoritesList
      label="albums"
      loading={query.isPending}
      failed={query.isError}
      retry={query.refetch}
      meta={query.data?.meta}
      emptyText="Favorite an album from its menu or page to find it here."
      onPage={onPage}
    >
      <CardGrid>
        {asAlbums(query.data).map(album => (
          <AlbumGridItem
            key={album.publicId}
            publicId={album.publicId}
            title={album.title}
            language={album.language}
            artistName={album.artists[0]?.name}
            artistPublicId={album.artists[0]?.publicId}
            imageUrl={album.coverImage?.url}
          />
        ))}
      </CardGrid>
    </FavoritesList>
  )
}

function FavoriteArtists({ page, onPage }: FavoritesTabProps) {
  const query = useGetLovedArtists({ page, limit: PAGE_SIZE })
  const artists: ArtistResource[] = query.data?.data ?? []
  return (
    <FavoritesList
      label="artists"
      loading={query.isPending}
      failed={query.isError}
      retry={query.refetch}
      meta={query.data?.meta}
      emptyText="Favorite an artist from its menu or page to find it here."
      onPage={onPage}
    >
      <CardGrid>
        {artists.map(artist => (
          <ArtistGridItem key={artist.publicId} publicId={artist.publicId} name={artist.name} />
        ))}
      </CardGrid>
    </FavoritesList>
  )
}

/** The member's favorite songs, albums and artists, one tab each; the tab and page live in the URL. */
export function MusicFavoritesPage() {
  const [search, setSearch] = useSearchParams()
  const tab = favoritesTab(search.get('tab'))
  const page = Math.max(1, Math.trunc(Number(search.get('page'))) || 1)
  const showPage = (next: number) => setSearch({ tab, page: String(next) })

  return (
    <PageContainer>
      <PageTitle>Favorites</PageTitle>
      <Tabs value={tab} onValueChange={value => setSearch({ tab: value })}>
        <TabsList variant="line">
          <TabsTrigger value="songs">Songs</TabsTrigger>
          <TabsTrigger value="albums">Albums</TabsTrigger>
          <TabsTrigger value="artists">Artists</TabsTrigger>
        </TabsList>
        <Panel value="songs">
          <FavoriteSongs page={page} onPage={showPage} />
        </Panel>
        <Panel value="albums">
          <FavoriteAlbums page={page} onPage={showPage} />
        </Panel>
        <Panel value="artists">
          <FavoriteArtists page={page} onPage={showPage} />
        </Panel>
      </Tabs>
    </PageContainer>
  )
}
