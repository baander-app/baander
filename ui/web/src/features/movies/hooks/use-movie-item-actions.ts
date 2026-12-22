import { useContext, useState, type KeyboardEvent, type MouseEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { useVideoWatched } from '@/features/catalog/components/use-video-watched'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { usePartyItemActions } from '@/features/party/hooks/use-party-item-actions'
import { useDownloadItemActions } from '@/features/downloads/hooks/use-download-item-actions'
import { MovieActionContext, type MovieCardData } from '../movie-action-context'
import { invalidateMovieViews } from '../movie-queries'

export interface MovieItemProps {
  movie: MovieCardData
  collectionId?: string
  onOpen?: (publicId: string) => void
}

export function useMovieItemActions({
  movie,
  collectionId,
  onOpen,
  inDetail = false,
  onPlay,
  playLabel,
  downloadVideoPublicId,
}: MovieItemProps & {
  inDetail?: boolean
  onPlay?: () => void
  playLabel?: 'Play' | 'Resume'
  downloadVideoPublicId?: string | null
}) {
  const [menuOpen, setMenuOpen] = useState(false)
  const [writing, setWriting] = useState(false)
  const navigate = useNavigate()
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'movie' && state.selectedId === movie.publicId)
  const provider = useContext(MovieActionContext)
  const client = useQueryClient()
  const watched = useVideoWatched()
  const partyActions = usePartyItemActions()
  const download = useDownloadItemActions({
    videoPublicId: downloadVideoPublicId ?? movie.defaultVideoPublicId ?? movie.videos?.[0]?.publicId ?? null,
    title: movie.title,
    titleMetadata: { titleKind: 'movie', titleId: movie.publicId },
  })
  const detailUrl = `/movies/${movie.publicId}`
  const favorite = useQuery({
    queryKey: ['/api/user/movies/loved/state', movie.publicId],
    enabled: menuOpen,
    queryFn: ({ signal }) => AXIOS_INSTANCE.get<{ data: Record<string, boolean> }>('/api/user/movies/loved/state', {
      params: { movieIds: movie.publicId },
      signal,
    }).then(response => response.data.data[movie.publicId] ?? false),
  })

  async function write(operation: () => Promise<unknown>, error: string) {
    const owner = captureOwnership()
    setWriting(true)
    try {
      await operation()
      if (isCurrentOwnership(owner)) await invalidateMovieViews(client)
    } catch {
      if (isCurrentOwnership(owner)) toast.error(error)
    } finally {
      setWriting(false)
    }
  }

  function openDetail() {
    onOpen?.(movie.publicId)
    navigate(detailUrl)
  }

  function selectMovie() {
    select(movie.publicId, 'movie')
  }

  function captureDetailLink(event: MouseEvent<HTMLAnchorElement>) {
    if (!event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) onOpen?.(movie.publicId)
  }

  function handlePreviewKey(event: KeyboardEvent<HTMLButtonElement>) {
    if (event.key !== 'Enter' && event.key !== ' ') return
    event.preventDefault()
    openDetail()
  }

  const favoritePath = apiPath`/api/user/movies/loved/${movie.publicId}`
  const actions = [
    ...(onPlay || (provider && !inDetail) ? [{
      label: playLabel ?? (movie.progress ? 'Resume' : 'Play'),
      disabled: movie.defaultVideoPublicId === null,
      run: onPlay ?? (() => provider?.play(movie)),
    }] : []),
    ...(!inDetail ? [{ label: 'Open details', run: openDetail }] : []),
    ...(movie.defaultVideoPublicId ? partyActions({ type: 'video', id: movie.defaultVideoPublicId }) : []),
    ...watched.actions({ kind: 'movie', publicId: movie.publicId }, movie.defaultVideoPublicId === null),
    ...download.downloadActions,
    {
      label: favorite.isError ? 'Favorite status unavailable' : favorite.data ? 'Remove from Favorites' : 'Add to Favorites',
      disabled: writing || favorite.data === undefined,
      run: () => {
        write(
          () => favorite.data ? AXIOS_INSTANCE.delete(favoritePath) : AXIOS_INSTANCE.put(favoritePath),
          'Could not update Favorites. Try again.',
        ).catch(() => undefined)
      },
    },
    ...(provider ? [{
      label: 'Add to collection',
      run: () => provider.chooseCollection(movie),
    }] : []),
    ...(collectionId ? [{
      label: 'Remove from this collection',
      disabled: writing,
      run: () => {
        write(
          () => AXIOS_INSTANCE.delete(apiPath`/api/movies/collections/${collectionId}/movies/${movie.publicId}`),
          'Could not remove the movie. Try again.',
        ).catch(() => undefined)
      },
    }] : []),
  ]

  return {
    actions,
    downloadDialog: download.downloadDialog,
    detailUrl,
    captureDetailLink,
    handlePreviewKey,
    selected,
    selectMovie,
    setMenuOpen,
    watched,
  }
}
