import { Link, Route } from 'react-router-dom'
import { IssueReaderPage } from '@/features/reading/pages/IssueReaderPage'
import { PublicationPage } from '@/features/reading/pages/PublicationPage'
import { PublicationsPage } from '@/features/reading/pages/PublicationsPage'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { ReadingMarksPage } from '@/features/reading/pages/ReadingMarksPage'
import { startApplication } from './application'

await startApplication(
  <>
    <Route path="/" element={<Link to="/reading/issues/sampleIssue0000000001">Open the issue</Link>} />
    <Route path="/reading" element={<ReadingHomePage />} />
    <Route path="/reading/bookmarks" element={<ReadingMarksPage />} />
    <Route path="/reading/publications" element={<PublicationsPage />} />
    <Route path="/reading/publications/:publicationId" element={<PublicationPage />} />
    <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
  </>,
)
