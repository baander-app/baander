import { PageLoadError } from './components/PageLoadError'
import { PageLoading } from './components/PageLoading'
import { RouteTitle } from './components/RouteTitle'
import { PageCodeError } from './page-code-error'
import { BOOK_READER_PATH, ISSUE_READER_PATH } from '@/features/reader/lib/reader-paths'
import { createLogger } from '@/shared/lib/logger'
import { ParamRedirect } from './components/route-elements'
import type { ComponentType } from 'react'
import { type RouteObject, Navigate } from 'react-router-dom'
import { AppShell } from './components/AppShell'
import { ProtectedRoute } from '../auth/components/ProtectedRoute'
import { AdminRoute } from '../admin/components/layout/AdminRoute'
import { SuperAdminRoute } from '../admin/components/layout/SuperAdminRoute'
import { LoginPage } from '../auth/pages/LoginPage'
import { RegisterPage } from '../auth/pages/RegisterPage'
import { ForgotPasswordPage } from '../auth/pages/ForgotPasswordPage'
import { ResetPasswordPage } from '../auth/pages/ResetPasswordPage'
import { VerifyEmailPage } from '../auth/pages/VerifyEmailPage'
import { GuestSetupPage } from '../auth/pages/GuestSetupPage'
import { DeviceAuthorizationPage } from '../auth/pages/DeviceAuthorizationPage'
import { OAuthConsentPage } from '../auth/pages/OAuthConsentPage'
import { AlbumsPage } from '../catalog/pages/AlbumsPage'
import { AlbumDetailPage } from '../catalog/pages/AlbumDetailPage'
import { ArtistDetailPage } from '../catalog/pages/ArtistDetailPage'
import { ArtistsPage } from '../catalog/pages/ArtistsPage'
import { SongsPage } from '../catalog/pages/SongsPage'
import { SongDetailPage } from '../catalog/pages/SongDetailPage'
import { CatalogShell } from '../catalog/CatalogShell'
import { GenresPage } from '../catalog/pages/GenresPage'
import { SearchPage } from '../catalog/pages/SearchPage'
import { HomePage } from '../catalog/pages/HomePage'
import { MusicFavoritesPage } from '../catalog/pages/MusicFavoritesPage'
import { MoviesPeoplePage } from '../movies/pages/MoviesPeoplePage'
import { MovieGenresPage } from '../movies/pages/MovieGenresPage'
import { MoviesCollectionsPage } from '../movies/pages/MoviesCollectionsPage'
import { MovieCollectionPage } from '../movies/pages/MovieCollectionPage'
import { MovieFranchisePage } from '../movies/pages/MovieFranchisePage'
import { MovieFavoritesPage } from '../movies/pages/MovieFavoritesPage'
import { MoviesRecentlyWatchedPage } from '../movies/pages/MoviesRecentlyWatchedPage'
import { MoviesHomePage } from '../movies/pages/MoviesHomePage'
import { MoviesBrowsePage } from '../catalog/pages/MoviesBrowsePage'
import { MovieDetailPage } from '../catalog/pages/MovieDetailPage'
import { DirectorsPage } from '../catalog/pages/DirectorsPage'
import { DirectorDetailPage } from '../catalog/pages/DirectorDetailPage'
import { TVSeriesPage } from '../tv/pages/TVSeriesPage'
import { TVSeriesDetailPage, TVEpisodeDetailPage } from '../tv/pages/TVDetailPage'
import { PeoplePage } from '../catalog/pages/PeoplePage'
import { PersonDetailPage } from '../catalog/pages/PersonDetailPage'
import { ConcertsHomePage } from '../concerts/pages/ConcertsHomePage'
import { PlaylistsPage } from '../playlist/pages/PlaylistsPage'
import { PlaylistDetailPage } from '../playlist/pages/PlaylistDetailPage'
import { EqualizerPage } from '../equalizer/pages/EqualizerPage'
import { NotificationPage } from '../notification/pages/NotificationPage'
import { SettingsPage } from '../settings/pages/SettingsPage'
import { RadioPage } from '../radio/pages/RadioPage'
import { PartyLinkPage } from '../party/pages/PartyLinkPage'
import { PartyInvitationsPage } from '../party/pages/PartyInvitationsPage'
import { PartyRoomPage } from '../party/pages/PartyRoomPage'
import { PartyRoomsPage } from '../party/pages/PartyRoomsPage'
import { DownloadsPage } from '../downloads/pages/DownloadsPage'
import { OfflinePlayerPage } from '../downloads/offline/OfflinePlayerPage'
import { DesktopStartupRoute } from '../downloads/offline/DesktopStartupRoute'

const logger = createLogger('Routes')

/** Opens the components of an area, whose code loads with the first of its pages. */
function pagesOf<Name extends string>(what: string, load: () => Promise<Record<Name, ComponentType>>) {
  return (name: Name) => async () => {
    try {
      const area = await load()

      return { Component: area[name] }
    } catch (cause) {
      logger.error(`Loading ${what} failed:`, cause)
      throw new PageCodeError(cause)
    }
  }
}

const adminArea = pagesOf('the admin area', () => import('@/features/admin/admin-area'))
const listeningArea = pagesOf('podcasts and audiobooks', () => import('@/features/spoken-audio/listening-area'))
const readingArea = pagesOf('magazines and books', () => import('@/features/reading/reading-area'))

/** The reader's code loads with the first issue that is opened. */
async function issueReader() {
  try {
    const { IssueReaderPage } = await import('../reading/pages/IssueReaderPage')

    return { Component: IssueReaderPage }
  } catch (cause) {
    logger.error('Loading the reader failed:', cause)
    throw new PageCodeError(cause)
  }
}

/** The same for the first book, with the engine that lays its text out. */
async function bookReader() {
  try {
    const { BookReaderPage } = await import('../books/pages/BookReaderPage')

    return { Component: BookReaderPage }
  } catch (cause) {
    logger.error('Loading the reader of books failed:', cause)
    throw new PageCodeError(cause)
  }
}

export const publicRoutes: RouteObject[] = [
  { path: '/login', handle: { title: 'Sign in' }, element: <LoginPage /> },
  { path: '/downloads', handle: { title: 'Downloads' }, element: <DownloadsPage /> },
  { path: '/downloads/play/:downloadId', handle: { title: 'Download' }, element: <OfflinePlayerPage /> },
  { path: '/register', handle: { title: 'Create account' }, element: <RegisterPage /> },
  { path: '/forgot-password', handle: { title: 'Reset your password' }, element: <ForgotPasswordPage /> },
  { path: '/reset-password', handle: { title: 'Choose a new password' }, element: <ResetPasswordPage /> },
  { path: '/verify-email', handle: { title: 'Verify your email' }, element: <VerifyEmailPage /> },
  { path: '/guest-setup', handle: { title: 'Set up your account' }, element: <GuestSetupPage /> },
]

export const protectedRoutes: RouteObject[] = [
  {
    element: <ProtectedRoute />,
    children: [
      {
        element: <AppShell />,
        children: [
          // Root redirect
          { path: '/', element: <Navigate to="/music" replace /> },

          // -- Music routes --
          { path: '/music', handle: { title: 'Music' }, element: <HomePage /> },
          { path: '/music/albums', handle: { title: 'Albums' }, element: <AlbumsPage /> },
          { path: '/music/albums/:publicId', handle: { title: 'Album' }, element: <AlbumDetailPage /> },
          { path: '/music/artists', handle: { title: 'Artists' }, element: <ArtistsPage /> },
          { path: '/music/artists/:publicId', handle: { title: 'Artist' }, element: <ArtistDetailPage /> },
          { path: '/music/songs', handle: { title: 'Songs' }, element: <SongsPage /> },
          { path: '/music/songs/:publicId', handle: { title: 'Song' }, element: <SongDetailPage /> },
          { path: '/music/genres', handle: { title: 'Genres' }, element: <GenresPage /> },
          { path: '/music/browse', handle: { title: 'Browse' }, element: <CatalogShell /> },
          { path: '/music/playlists', handle: { title: 'Playlists' }, element: <PlaylistsPage /> },
          { path: '/music/playlists/:publicId', handle: { title: 'Playlist' }, element: <PlaylistDetailPage /> },
          { path: '/music/favorites', handle: { title: 'Favorite music' }, element: <MusicFavoritesPage /> },
          { path: '/music/radio', handle: { title: 'Radio' }, element: <RadioPage /> },

          // -- Movies routes --
          { path: '/movies', handle: { title: 'Movies' }, element: <MoviesHomePage /> },
          { path: '/movies/browse', handle: { title: 'All movies' }, element: <MoviesBrowsePage /> },
          { path: '/movies/genres', handle: { title: 'Movie genres' }, element: <MovieGenresPage /> },
          { path: '/movies/people', handle: { title: 'Movie people' }, element: <MoviesPeoplePage /> },
          { path: '/movies/collections', handle: { title: 'Movie collections' }, element: <MoviesCollectionsPage /> },
          { path: '/movies/collections/:publicId', handle: { title: 'Movie collection' }, element: <MovieCollectionPage /> },
          { path: '/movies/franchises/:collectionId', handle: { title: 'Franchise' }, element: <MovieFranchisePage /> },
          { path: '/movies/favorites', handle: { title: 'Favorite movies' }, element: <MovieFavoritesPage /> },
          { path: '/movies/recent', handle: { title: 'Recently watched' }, element: <MoviesRecentlyWatchedPage /> },
          { path: '/movies/directors', handle: { title: 'Directors' }, element: <DirectorsPage /> },
          { path: '/movies/directors/:publicId', handle: { title: 'Director' }, element: <DirectorDetailPage /> },
          { path: '/movies/:publicId', handle: { title: 'Movie' }, element: <MovieDetailPage /> },

          // -- TV routes --
          { path: '/tv', handle: { title: 'TV shows' }, element: <TVSeriesPage /> },
          { path: '/tv/shows', handle: { title: 'TV shows' }, element: <TVSeriesPage /> },
          { path: '/tv/series/:publicId', handle: { title: 'TV show' }, element: <TVSeriesDetailPage /> },
          { path: '/tv/episodes/:publicId', handle: { title: 'Episode' }, element: <TVEpisodeDetailPage /> },
          { path: '/tv/browse', handle: { title: 'TV shows' }, element: <TVSeriesPage /> },

          // -- Podcast and audiobook routes --
          {
            // The router shows an error element only on a route that has no code of its own to load.
            errorElement: <PageLoadError inShell />,
            children: [
              { path: '/podcasts', handle: { title: 'Podcasts' }, lazy: listeningArea('PodcastsHomePage') },
              { path: '/podcasts/shows', handle: { title: 'All shows' }, lazy: listeningArea('ShowsPage') },
              { path: '/podcasts/shows/:showId', handle: { title: 'Podcast' }, lazy: listeningArea('ShowPage') },
              { path: '/podcasts/episodes/:episodeId', handle: { title: 'Episode' }, lazy: listeningArea('EpisodePage') },
              { path: '/audiobooks', handle: { title: 'Audiobooks' }, lazy: listeningArea('AudiobooksHomePage') },
              { path: '/audiobooks/books', handle: { title: 'All audiobooks' }, lazy: listeningArea('BooksPage') },
              { path: '/audiobooks/books/:bookId', handle: { title: 'Audiobook' }, lazy: listeningArea('BookPage') },
              { path: '/audiobooks/authors', handle: { title: 'Authors of audiobooks' }, lazy: listeningArea('AuthorsPage') },
              { path: '/audiobooks/authors/:name', handle: { title: 'Author' }, lazy: listeningArea('AuthorPage') },
              { path: '/audiobooks/series', handle: { title: 'Series of audiobooks' }, lazy: listeningArea('BookSeriesPage') },
              { path: '/audiobooks/series/:name', handle: { title: 'Series' }, lazy: listeningArea('SeriesPage') },
            ],
          },

          // -- Concerts routes --
          { path: '/concerts', handle: { title: 'Concerts' }, element: <ConcertsHomePage /> },

          // -- Reading routes --
          {
            errorElement: <PageLoadError inShell />,
            children: [
              { path: '/reading', handle: { title: 'Reading' }, lazy: readingArea('ReadingHomePage') },
              { path: '/reading/publications', handle: { title: 'All titles' }, lazy: readingArea('PublicationsPage') },
              { path: '/reading/publications/:publicationId', handle: { title: 'Title' }, lazy: readingArea('PublicationPage') },
              { path: '/reading/bookmarks', handle: { title: 'Bookmarks' }, lazy: readingArea('ReadingMarksPage') },
              { path: '/reading/books', handle: { title: 'Books' }, lazy: readingArea('BookShelvesPage') },
              { path: '/reading/books/authors', handle: { title: 'Authors of books' }, lazy: readingArea('BookAuthorsPage') },
              { path: '/reading/books/authors/:name', handle: { title: 'Author' }, lazy: readingArea('BookAuthorPage') },
              { path: '/reading/books/series', handle: { title: 'Series of books' }, lazy: readingArea('BookSeriesListPage') },
              { path: '/reading/books/series/:name', handle: { title: 'Series' }, lazy: readingArea('BooksOfSeriesPage') },
              { path: '/reading/books/:bookId', handle: { title: 'Book' }, lazy: readingArea('BookDetailPage') },
              { path: ISSUE_READER_PATH, handle: { title: 'Issue' }, lazy: issueReader },
              { path: BOOK_READER_PATH, handle: { title: 'Book' }, lazy: bookReader },
            ],
          },

          // -- Global routes --
          { path: '/people', handle: { title: 'People' }, element: <PeoplePage /> },
          { path: '/people/:publicId', handle: { title: 'Person' }, element: <PersonDetailPage /> },
          { path: '/search', handle: { title: 'Search' }, element: <SearchPage /> },
          { path: '/equalizer', handle: { title: 'Equalizer' }, element: <EqualizerPage /> },
          { path: '/settings', handle: { title: 'Settings' }, element: <SettingsPage /> },
          { path: '/notifications/:notificationId', handle: { title: 'Message' }, element: <NotificationPage /> },

          // -- Party routes: the party link, the invitations a guest lands on after setup, and party rooms --
          { path: '/party/invitations', handle: { title: 'Party invitations' }, element: <PartyInvitationsPage /> },
          { path: '/party/rooms', handle: { title: 'Party rooms' }, element: <PartyRoomsPage /> },
          { path: '/party/rooms/:publicId', handle: { title: 'Party room' }, element: <PartyRoomPage /> },
          { path: '/party/:publicId', handle: { title: 'Party' }, element: <PartyLinkPage /> },

          // -- Backward-compat redirects --
          { path: '/albums', element: <Navigate to="/music/albums" replace /> },
          { path: '/albums/:publicId', element: <ParamRedirect to="/music/albums/:publicId" /> },
          { path: '/artists', element: <Navigate to="/music/artists" replace /> },
          { path: '/artists/:publicId', element: <ParamRedirect to="/music/artists/:publicId" /> },
          { path: '/songs', element: <Navigate to="/music/songs" replace /> },
          { path: '/genres', element: <Navigate to="/music/genres" replace /> },
          { path: '/browse', element: <Navigate to="/music/browse" replace /> },
          { path: '/playlists', element: <Navigate to="/music/playlists" replace /> },
          { path: '/radio', element: <Navigate to="/music/radio" replace /> },

          // Catch-all
          { path: '*', element: <Navigate to="/music" replace /> },
        ],
      },
      // -- OAuth pages: signed in, outside the app shell --
      {
        children: [
          { path: '/device', handle: { title: 'Connect a device' }, element: <DeviceAuthorizationPage /> },
          { path: '/oauth/authorize', handle: { title: 'Allow access' }, element: <OAuthConsentPage /> },
        ],
      },
      {
        element: <AdminRoute />,
        // The router shows an error element only on a route that has no code of its own to load.
        errorElement: <PageLoadError />,
        children: [
          {
            lazy: adminArea('AdminShell'),
            children: [
              { path: '/admin', handle: { title: 'Overview, Admin' }, lazy: adminArea('AdminOverviewPage') },
              { path: '/admin/library', handle: { title: 'Library, Admin' }, lazy: adminArea('AdminLibraryPage') },
              { path: '/admin/library/:id', handle: { title: 'Library, Admin' }, lazy: adminArea('LibraryDetailPage') },
              { path: '/admin/security', handle: { title: 'Security, Admin' }, lazy: adminArea('AdminSecurityPage') },
              { path: '/admin/media', handle: { title: 'Media, Admin' }, lazy: adminArea('AdminMediaPage') },
              { path: '/admin/radio', handle: { title: 'Radio, Admin' }, lazy: adminArea('RadioAdminPage') },
              { path: '/admin/analytics', handle: { title: 'Analytics, Admin' }, lazy: adminArea('AdminAnalyticsPage') },
              { path: '/admin/settings', handle: { title: 'Settings, Admin' }, lazy: adminArea('AdminSettingsPage') },
              { path: '/admin/logs', handle: { title: 'Logs, Admin' }, lazy: adminArea('LogsPage') },
              { path: '/admin/spans', handle: { title: 'Spans, Admin' }, lazy: adminArea('SpansPage') },
              {
                element: <SuperAdminRoute />,
                children: [
                  { path: '/admin/parties', handle: { title: 'Parties, Admin' }, lazy: adminArea('AdminPartiesPage') },
                ],
              },

              // Backward-compat redirects
              { path: '/admin/monitor', element: <Navigate to="/admin?tab=jobs" replace /> },
              { path: '/admin/scheduler', element: <Navigate to="/admin?tab=scheduler" replace /> },
              { path: '/admin/rate-limiters', element: <Navigate to="/admin?tab=rate-limits" replace /> },
              { path: '/admin/diagnostics', element: <Navigate to="/admin?tab=diagnostics" replace /> },
              { path: '/admin/configuration', element: <Navigate to="/admin/settings?tab=config-health" replace /> },
              { path: '/admin/libraries', element: <Navigate to="/admin/library" replace /> },
              { path: '/admin/users', element: <Navigate to="/admin/security?tab=users" replace /> },
              { path: '/admin/metadata', element: <Navigate to="/admin/library?tab=metadata" replace /> },
              { path: '/admin/genres', element: <Navigate to="/admin/library?tab=genres" replace /> },
              { path: '/admin/duplicates', element: <Navigate to="/admin/library?tab=duplicates" replace /> },
              { path: '/admin/lyrics', element: <Navigate to="/admin/library?tab=lyrics" replace /> },
              { path: '/admin/transcode', element: <Navigate to="/admin/media?tab=transcode" replace /> },
              { path: '/admin/activity', element: <Navigate to="/admin/analytics?tab=activity" replace /> },
              { path: '/admin/recommendations', element: <Navigate to="/admin/analytics?tab=recommendations" replace /> },
              { path: '/admin/login-blocks', element: <Navigate to="/admin/security?tab=login-blocks" replace /> },
              { path: '/admin/media-storage', element: <Navigate to="/admin/media?tab=storage" replace /> },
            ],
          },
        ],
      },
    ],
  },
]

export const routes: RouteObject[] = [...publicRoutes, ...protectedRoutes]

export const appRoutes: RouteObject[] = [
  {
    element: (
      <>
        <RouteTitle />
        <DesktopStartupRoute />
      </>
    ),
    hydrateFallbackElement: <PageLoading />,
    children: routes,
  },
]
