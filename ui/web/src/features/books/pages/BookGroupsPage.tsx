import { Navigate, useSearchParams } from 'react-router-dom'
import { MAX_QUERY_LENGTH } from '@/features/reader/lib/search-words'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { Header, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SearchForm } from '@/shared/components/search-form'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useBookAuthors, useBookSeries } from '../api/hooks'
import { BookGroupCard } from '../components/BookGroupCard'
import { bookAuthorRoute, bookSeriesRoute, BOOKS_ROUTE } from '../lib/book-routes'
import type { GroupListParams } from '../query-keys'

/** The part of the list that the address asks for. */
function useListing(): GroupListParams {
  const [params] = useSearchParams()
  const { page } = usePageParam()
  const query = params.get('q') ?? ''

  return { page, limit: 50, ...(query !== '' && { q: query }) }
}

interface BookGroupsProps {
  title: string
  /** The groups in the words of a sentence, such as "authors". */
  things: string
  none: string
  groups: ReturnType<typeof useBookAuthors>
  routeOf: (name: string) => string
}

function BookGroups({ title, things, none, groups, routeOf }: BookGroupsProps) {
  const [params, setParams] = useSearchParams()
  const { changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const outside = beyond(groups.data?.meta)

  function renderGroups() {
    if (groups.isPending) return <LoadingCards label={`Loading ${things}`} />
    if (groups.isLoadingError) return <RetryNotice message={`The ${things} could not be loaded.`} retry={groups.refetch} />
    if (groups.data.data.length === 0) {
      return <PageMessage role="status">{query === '' ? none : `No ${things} have this name.`}</PageMessage>
    }

    return (
      <>
        <CardGrid>
          {groups.data.data.map(group => <BookGroupCard key={group.name} group={group} route={routeOf(group.name)} />)}
        </CardGrid>
        <Pager label={`Pages of ${things}`} meta={groups.data.meta} onPage={changePage} />
      </>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <Page>
      <Header>
        <BackButton home={BOOKS_ROUTE} />
        <Names><Title text={title} textRole="title" element="h1" /></Names>
      </Header>
      <SearchForm
        label={`Search ${things}`}
        field="Name"
        query={query}
        maxLength={MAX_QUERY_LENGTH}
        onSearch={words => setParams(words === '' ? {} : { q: words })}
      />
      {renderGroups()}
    </Page>
  )
}

export function BookAuthorsPage() {
  const authors = useBookAuthors(useListing())

  return (
    <BookGroups
      title="Authors of books"
      things="authors"
      none="No authors yet. They appear here with their books after a library scan."
      groups={authors}
      routeOf={bookAuthorRoute}
    />
  )
}

export function BookSeriesListPage() {
  const series = useBookSeries(useListing())

  return (
    <BookGroups
      title="Series of books"
      things="series"
      none="No series yet. A book belongs to one when its file names it."
      groups={series}
      routeOf={bookSeriesRoute}
    />
  )
}
