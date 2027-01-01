import { useLayoutEffect, useRef, useState, type FormEvent } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useNavigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { assertCurrentOwnership, captureOwnership } from '@/shared/live/ownership'
import { invalidateMovieViews } from '../movie-queries'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { useMovieRead, type MovieFranchiseGroup, type MoviePageResponse, type PersonalMovieCollection, type PersonalMovieCollectionDetail } from '../api/movies-api'
import { MovieGroupCard, MoviePage, MoviePagination, MovieReadState } from '../components/MoviePage'
import { MovieActions, MovieDescription, MovieGroupGrid, MovieSectionTitle } from '../components/movie-page-styles'

const CreateForm = styled.form`
  margin-top: var(--space-md);
`

export function MoviesCollectionsPage() {
  const [name, setName] = useState('')
  const [search, setSearch] = useSearchParams()
  const query = search.get('q') ?? ''
  const page = Math.max(1, Number(search.get('page')) || 1)
  const franchisePage = Math.max(1, Number(search.get('franchisePage')) || 1)
  const franchiseSection = useRef<HTMLElement>(null)
  const collections = useMovieRead<MoviePageResponse<PersonalMovieCollection>>('/api/movies/collections', { q: query, page, limit: 24 })
  const franchises = useMovieRead<MoviePageResponse<MovieFranchiseGroup>>('/api/movies/franchises', { q: query, page: franchisePage, limit: 24 })
  const client = useQueryClient()
  const navigate = useNavigate()
  const create = useMutation({
    mutationFn: async (collectionName: string) => {
      const owner = captureOwnership()
      const response = await AXIOS_INSTANCE.post<{ data: PersonalMovieCollectionDetail }>('/api/movies/collections', { name: collectionName })
      assertCurrentOwnership(owner)
      await invalidateMovieViews(client)
      assertCurrentOwnership(owner)
      return response.data.data.publicId
    },
  })

  useLayoutEffect(() => {
    if (search.get('section') === 'franchises' && franchises.data) {
      franchiseSection.current?.scrollIntoView?.()
    }
  }, [search, franchises.data])

  function changePage(key: string, next: number) {
    setSearch(previous => {
      const updated = new URLSearchParams(previous)
      updated.set(key, String(next))
      return updated
    })
  }

  function findCollections(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const value = String(new FormData(event.currentTarget).get('q') ?? '').trim()
    setSearch(value ? { q: value } : {})
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!name.trim()) return
    create.mutate(name.trim(), {
      onSuccess: publicId => navigate(`/movies/collections/${publicId}`),
    })
  }

  return (
    <MoviePage title="Collections">
      <form onSubmit={findCollections}>
        <MovieActions>
          <Input key={query} name="q" aria-label="Search collections" placeholder="Search collections" defaultValue={query} style={{ maxWidth: '24rem' }} />
          <Button type="submit" variant="outline">Search</Button>
        </MovieActions>
      </form>
      <section>
        <MovieSectionTitle>Your collections</MovieSectionTitle>
        <MovieDescription>Keep movies together for a mood, a theme, or your next movie night.</MovieDescription>
        <CreateForm onSubmit={submit}>
          <MovieActions>
            <Input
              aria-label="Collection name"
              placeholder="Collection name"
              value={name}
              onChange={event => setName(event.target.value)}
              maxLength={255}
              style={{ maxWidth: '24rem' }}
            />
            <Button type="submit" disabled={!name.trim() || create.isPending}>Create collection</Button>
          </MovieActions>
        </CreateForm>
        {create.isError ? <MovieDescription role="alert">Could not create the collection. Try again.</MovieDescription> : null}
      </section>
      <MovieReadState
        loading={collections.isPending}
        failed={collections.isError}
        empty={collections.data?.data.length === 0}
        retry={collections.refetch}
        emptyText={query ? 'No personal collections match this search.' : 'Create your first collection, then add movies from their menus.'}
      />
      <MovieGroupGrid>
        {collections.data?.data.map(collection => <MovieGroupCard key={collection.publicId} {...collection} to={`/movies/collections/${collection.publicId}`} />)}
      </MovieGroupGrid>
      <MoviePagination meta={collections.data?.meta} onPage={next => changePage('page', next)} />
      <section ref={franchiseSection}>
        <MovieSectionTitle>Franchises</MovieSectionTitle>
        <MovieReadState
          loading={franchises.isPending}
          failed={franchises.isError}
          empty={franchises.data?.data.length === 0}
          retry={franchises.refetch}
          emptyText={query ? 'No franchises match this search.' : 'Franchises appear when your movie metadata connects related films.'}
        />
        <MovieGroupGrid>
          {franchises.data?.data.map(franchise => <MovieGroupCard key={franchise.collectionId} {...franchise} to={`/movies/franchises/${franchise.collectionId}`} />)}
        </MovieGroupGrid>
        <MoviePagination meta={franchises.data?.meta} onPage={next => changePage('franchisePage', next)} />
      </section>
    </MoviePage>
  )
}
