import { matchPath } from 'react-router-dom'

export const ISSUE_READER_PATH = '/reading/issues/:issueId'
export const BOOK_READER_PATH = '/reading/books/:bookId/read'

/** Whether an issue or a book is open at a path of the application. */
export function isReaderPath(pathname: string): boolean {
  return [ISSUE_READER_PATH, BOOK_READER_PATH].some(pattern => matchPath(pattern, pathname) !== null)
}
