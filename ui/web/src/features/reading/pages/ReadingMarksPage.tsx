import { useRef } from 'react'
import { useSearchParams } from 'react-router-dom'
import { BookMarks } from '@/features/books/components/BookMarks'
import { MAX_QUERY_LENGTH } from '@/features/reader/lib/search-words'
import { Page, PageHeader, PageTitle } from '@/shared/components/page-layout'
import { SearchForm } from '@/shared/components/search-form'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/shared/components/ui/tabs'
import { IssueMarks } from '../components/IssueMarks'
import { useReadingKinds } from '../hooks/use-reading-kinds'

/** The member's bookmarks and highlights, the last changed first. Those in books have a list of their own. */
export function ReadingMarksPage() {
  const [params, setParams] = useSearchParams()
  const kinds = useReadingKinds()
  const heading = useRef<HTMLHeadingElement>(null)
  const query = params.get('q') ?? ''
  const inBooks = kinds.books && (!kinds.issues || params.get('in') === 'books')
  const list = { query, onEmpty: () => heading.current?.focus() }

  /** Another list begins at its first page. */
  function show(words: string, of: string) {
    setParams({ ...(of === 'books' && kinds.issues && { in: 'books' }), ...(words !== '' && { q: words }) })
  }

  return (
    <Page>
      <PageHeader>
        <PageTitle ref={heading} tabIndex={-1}>Bookmarks</PageTitle>
        <SearchForm
          label="Search your bookmarks"
          field="Words in your notes and highlights"
          query={query}
          maxLength={MAX_QUERY_LENGTH}
          onSearch={words => show(words, inBooks ? 'books' : 'issues')}
        />
      </PageHeader>
      {kinds.books && kinds.issues ? (
        <Tabs value={inBooks ? 'books' : 'issues'} onValueChange={of => show(query, of)}>
          <TabsList variant="line" aria-label="Where the bookmarks are">
            <TabsTrigger value="issues">Issues</TabsTrigger>
            <TabsTrigger value="books">Books</TabsTrigger>
          </TabsList>
          <TabsContent value="issues"><IssueMarks {...list} /></TabsContent>
          <TabsContent value="books"><BookMarks {...list} /></TabsContent>
        </Tabs>
      ) : inBooks ? <BookMarks {...list} /> : <IssueMarks {...list} />}
    </Page>
  )
}
