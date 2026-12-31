import { Link, Route } from 'react-router-dom'
import { BookDetailPage } from '@/features/books/pages/BookDetailPage'
import { BookAuthorsPage, BookSeriesListPage } from '@/features/books/pages/BookGroupsPage'
import { BookReaderPage } from '@/features/books/pages/BookReaderPage'
import { BookShelvesPage } from '@/features/books/pages/BookShelvesPage'
import { BookAuthorPage, BooksOfSeriesPage } from '@/features/books/pages/BooksOfGroupPage'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { ReadingMarksPage } from '@/features/reading/pages/ReadingMarksPage'
import { startApplication } from '../reading/application'

await startApplication(
  <>
    <Route path="/" element={<Link to="/reading/books/sampleBook00000000001/read">Open the book</Link>} />
    <Route path="/reading" element={<ReadingHomePage />} />
    <Route path="/reading/bookmarks" element={<ReadingMarksPage />} />
    <Route path="/reading/books" element={<BookShelvesPage />} />
    <Route path="/reading/books/authors" element={<BookAuthorsPage />} />
    <Route path="/reading/books/authors/:name" element={<BookAuthorPage />} />
    <Route path="/reading/books/series" element={<BookSeriesListPage />} />
    <Route path="/reading/books/series/:name" element={<BooksOfSeriesPage />} />
    <Route path="/reading/books/:bookId" element={<BookDetailPage />} />
    <Route path="/reading/books/:bookId/read" element={<BookReaderPage />} />
  </>,
)
