import { apiPath } from '@/shared/api-client/api-path'
import { useRef, useState, type FormEvent } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useNavigate, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { ArrowDown, ArrowUp } from 'lucide-react'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { assertCurrentOwnership, captureOwnership } from '@/shared/live/ownership'
import { invalidateMovieViews } from '../movie-queries'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { MovieGridItem } from '@/features/catalog/components/MovieGridItem'
import { useMovieRead, type PersonalMovieCollectionDetail } from '../api/movies-api'
import { MoviePage, MovieReadState } from '../components/MoviePage'
import { MovieActions, MovieDescription, MovieGrid, MovieLink } from '../components/movie-page-styles'
import { useMovieBrowseOrigin } from '../hooks/use-movie-browse-origin'

const CollectionItem = styled.div`
  display: grid;
  gap: var(--space-sm);
  min-width: 0;
`

const OrderControls = styled.div`
  display: flex;
  justify-content: space-between;
  gap: var(--space-sm);
`

function CollectionContents({ collection, refetch }: {
  collection: PersonalMovieCollectionDetail
  refetch: () => Promise<{ isSuccess: boolean }>
}) {
  const [name, setName] = useState(collection.name)
  useDocumentTitle(collection.name)
  const [confirmDelete, setConfirmDelete] = useState(false)
  const [reloading, setReloading] = useState(false)
  const client = useQueryClient()
  const navigate = useNavigate()
  const contentRef = useRef<HTMLDivElement>(null)
  const { rememberMovie } = useMovieBrowseOrigin(contentRef, true)
  const path = apiPath`/api/movies/collections/${collection.publicId}`

  const write = useMutation({
    mutationFn: async (operation: { kind: 'rename'; name: string } | { kind: 'order'; movieIds: string[] } | { kind: 'delete' }) => {
      const owner = captureOwnership()
      if (operation.kind === 'rename') {
        await AXIOS_INSTANCE.patch(path, { name: operation.name })
      } else if (operation.kind === 'order') {
        await AXIOS_INSTANCE.put(`${path}/order`, { revision: collection.revision, movieIds: operation.movieIds })
      } else {
        await AXIOS_INSTANCE.delete(path)
      }
      assertCurrentOwnership(owner)
      await invalidateMovieViews(client)
      assertCurrentOwnership(owner)
    },
  })
  const conflict = (write.error as { response?: { status?: number } } | null)?.response?.status === 409

  function rename(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (name.trim()) write.mutate({ kind: 'rename', name: name.trim() })
  }

  async function reloadOrder() {
    setReloading(true)
    try {
      const result = await refetch()
      if (result.isSuccess) write.reset()
    } finally {
      setReloading(false)
    }
  }

  function move(index: number, delta: number) {
    const ids = collection.movies.map(movie => movie.publicId)
    const target = index + delta
    const current = ids[index]
    ids[index] = ids[target]
    ids[target] = current
    write.mutate({ kind: 'order', movieIds: ids })
  }

  return (
    <MoviePage
      title={collection.name}
      description={`${collection.count} ${collection.count === 1 ? 'movie' : 'movies'}`}
      contentRef={contentRef}
      actions={<MovieLink to="/movies/collections">All collections</MovieLink>}
    >
      <form onSubmit={rename}>
        <MovieActions>
          <Input aria-label="Collection name" value={name} onChange={event => setName(event.target.value)} maxLength={255} style={{ maxWidth: '24rem' }} />
          <Button type="submit" variant="outline" disabled={write.isPending || !name.trim() || name.trim() === collection.name}>Rename</Button>
          <Button type="button" variant="ghost" disabled={write.isPending} onClick={() => setConfirmDelete(true)}>Delete collection</Button>
        </MovieActions>
      </form>
      {confirmDelete ? (
        <div>
          <MovieDescription>Delete this collection? Its movies stay in your library.</MovieDescription>
          <MovieActions>
            <Button variant="destructive" disabled={write.isPending} onClick={() => write.mutate({ kind: 'delete' }, {
              onSuccess: () => navigate('/movies/collections'),
            })}>Confirm delete</Button>
            <Button variant="ghost" onClick={() => setConfirmDelete(false)}>Cancel</Button>
          </MovieActions>
        </div>
      ) : null}
      {write.isError ? (
        <div role="alert">
          <MovieDescription>{conflict ? 'This collection changed. Reload it before changing its order.' : 'Could not save the collection. Try again.'}</MovieDescription>
          {conflict ? (
            <Button disabled={reloading} onClick={() => reloadOrder().catch(() => undefined)}>
              {reloading ? 'Reloading collection' : 'Reload collection'}
            </Button>
          ) : null}
        </div>
      ) : null}
      {!collection.movies.length ? <MovieDescription>Add movies from their menus to start this collection.</MovieDescription> : null}
      <MovieGrid>
        {collection.movies.map((movie, index) => (
          <CollectionItem key={movie.publicId}>
            <MovieGridItem movie={movie} collectionId={collection.publicId} onOpen={rememberMovie} />
            <OrderControls>
              <Button
                variant="ghost"
                size="icon"
                aria-label={`Move ${movie.title} up`}
                disabled={index === 0 || write.isPending || conflict}
                onClick={() => move(index, -1)}
              >
                <ArrowUp aria-hidden="true" size={16} />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                aria-label={`Move ${movie.title} down`}
                disabled={index === collection.movies.length - 1 || write.isPending || conflict}
                onClick={() => move(index, 1)}
              >
                <ArrowDown aria-hidden="true" size={16} />
              </Button>
            </OrderControls>
          </CollectionItem>
        ))}
      </MovieGrid>
    </MoviePage>
  )
}

export function MovieCollectionPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  const collection = useMovieRead<{ data: PersonalMovieCollectionDetail }>(apiPath`/api/movies/collections/${publicId}`)
  if (collection.data?.data) return <CollectionContents key={`${publicId}:${collection.data.data.revision}`} collection={collection.data.data} refetch={collection.refetch} />
  return (
    <MoviePage title="Collection" actions={<MovieLink to="/movies/collections">All collections</MovieLink>}>
      <MovieReadState loading={collection.isPending} failed={collection.isError} empty={false} retry={collection.refetch} emptyText="" />
    </MoviePage>
  )
}
