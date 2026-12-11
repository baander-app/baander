import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { toast } from 'sonner'
import { ActiveVideoOverlay } from '@/features/catalog/components/ActiveVideoOverlay'
import { useVideoDetailPlayback } from '@/features/catalog/components/use-video-detail-playback'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getMovieShow } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/shared/components/ui/dialog'
import { captureOwnership, isCurrentOwnership, type OwnershipStamp } from '@/shared/live/ownership'
import { MovieActionContext, type MovieCardData } from '../movie-action-context'
import { invalidateMovieViews } from '../movie-queries'

const CollectionOptions = styled.div`
  display: grid;
  gap: var(--space-xs);
  max-height: min(40vh, 24rem);
  overflow-y: auto;

  button {
    justify-content: flex-start;
  }
`

const Pagination = styled.div`
  display: flex;
  justify-content: space-between;
  gap: var(--space-sm);
`

interface CollectionPage {
  data: { publicId: string; name: string }[]
  meta: { last_page: number }
}

interface CollectionTarget {
  movie: MovieCardData
  owner: OwnershipStamp
}

function AddToCollection({ target, onClose }: { target: CollectionTarget; onClose: () => void }) {
  const [page, setPage] = useState(1)
  const [saving, setSaving] = useState(false)
  const client = useQueryClient()
  const collections = useQuery({
    queryKey: ['/api/movies/collections', { page, limit: 20 }],
    queryFn: ({ signal }) => AXIOS_INSTANCE.get<CollectionPage>('/api/movies/collections', {
      params: { page, limit: 20 },
      signal,
    }).then(response => response.data),
  })

  async function add(collectionId: string) {
    if (!isCurrentOwnership(target.owner)) return
    setSaving(true)
    try {
      await AXIOS_INSTANCE.put(apiPath`/api/movies/collections/${collectionId}/movies/${target.movie.publicId}`)
      if (!isCurrentOwnership(target.owner)) return
      await invalidateMovieViews(client)
      if (isCurrentOwnership(target.owner)) onClose()
    } catch {
      if (isCurrentOwnership(target.owner)) toast.error('Could not add the movie. Try again.')
    } finally {
      if (isCurrentOwnership(target.owner)) setSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={open => { if (!open) onClose() }}>
      <DialogContent>
        <DialogTitle>Add to collection</DialogTitle>
        <DialogDescription>{target.movie.title}</DialogDescription>
        {collections.isPending && <p role="status">Loading collections…</p>}
        {collections.isError && (
          <Button variant="ghost" onClick={() => collections.refetch()}>Retry loading collections</Button>
        )}
        <CollectionOptions>
          {collections.data?.data.map(collection => (
            <Button
              key={collection.publicId}
              variant="ghost"
              disabled={saving}
              onClick={() => { add(collection.publicId).catch(() => undefined) }}
            >
              {collection.name}
            </Button>
          ))}
        </CollectionOptions>
        {!!collections.data && collections.data.meta.last_page > 1 && (
          <Pagination>
            <Button variant="ghost" disabled={saving || page === 1} onClick={() => setPage(page - 1)}>Previous</Button>
            <Button variant="ghost" disabled={saving || page >= collections.data.meta.last_page} onClick={() => setPage(page + 1)}>Next</Button>
          </Pagination>
        )}
        {!collections.isPending && !collections.isError && collections.data?.data.length === 0 && (
          <Link to="/movies/collections" onClick={onClose}>Create a collection</Link>
        )}
      </DialogContent>
    </Dialog>
  )
}

export function MovieActionProvider({ children }: { children: ReactNode }) {
  const playback = useVideoDetailPlayback()
  const [target, setTarget] = useState<CollectionTarget | null>(null)
  const playbackIntent = useRef(0)

  function play(movie: MovieCardData) {
    const owner = captureOwnership()
    const intent = ++playbackIntent.current
    const resolve = movie.videos && movie.defaultVideoPublicId
      ? Promise.resolve(movie)
      : getMovieShow(movie.publicId).then(response => response.data)

    resolve.then(details => {
      if (!isCurrentOwnership(owner) || intent !== playbackIntent.current) return
      const video = details?.videos?.find(item => item.publicId === details.defaultVideoPublicId)
      if (!video) {
        toast.error('This movie is unavailable for playback.')
        return
      }
      playback.play({
        titleKind: 'movie',
        titleId: movie.publicId,
        videoId: video.publicId,
        title: movie.title,
        startSeconds: video.positionSeconds ?? 0,
        duration: video.duration ?? null,
        // Movie list rows and the movie's own answer carry the backdrop; the card type leaves it out.
        artwork: details && 'backdropUrl' in details ? details.backdropUrl : null,
      })
    }).catch(() => {
      if (isCurrentOwnership(owner) && intent === playbackIntent.current) toast.error('Could not play the movie. Try again.')
    })
  }

  return (
    <MovieActionContext.Provider value={{
      play,
      chooseCollection: movie => setTarget({ movie, owner: captureOwnership() }),
    }}>
      {children}
      {target && isCurrentOwnership(target.owner) && (
        <AddToCollection target={target} onClose={() => setTarget(current => current === target ? null : current)} />
      )}
      {playback.error && <p role="alert">{playback.error}</p>}
      <ActiveVideoOverlay active={playback.active} onClose={playback.close} onLeave={playback.leave} />
    </MovieActionContext.Provider>
  )
}
