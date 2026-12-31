import { PageLoadError } from './components/PageLoadError'
import { PageLoading } from './components/PageLoading'
import { PageCodeError } from './page-code-error'
import { createLogger } from '@/shared/lib/logger'
import { ParamRedirect } from './components/route-elements'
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
import { EpisodePage } from '../podcasts/pages/EpisodePage'
import { PodcastsHomePage } from '../podcasts/pages/PodcastsHomePage'
import { ShowPage } from '../podcasts/pages/ShowPage'
import { ShowsPage } from '../podcasts/pages/ShowsPage'
import { ConcertsHomePage } from '../concerts/pages/ConcertsHomePage'
import { AudiobooksHomePage } from '../audiobooks/pages/AudiobooksHomePage'
import { BooksPage } from '../audiobooks/pages/BooksPage'
import { BookPage } from '../audiobooks/pages/BookPage'
import { AuthorsPage, BookSeriesPage } from '../audiobooks/pages/BookGroupsPage'
import { AuthorPage, SeriesPage } from '../audiobooks/pages/BooksOfGroupPage'
import { BookDetailPage } from '../books/pages/BookDetailPage'
import { BookAuthorsPage, BookSeriesListPage } from '../books/pages/BookGroupsPage'
import { BookShelvesPage } from '../books/pages/BookShelvesPage'
import { BookAuthorPage, BooksOfSeriesPage } from '../books/pages/BooksOfGroupPage'
import { ReadingHomePage } from '../reading/pages/ReadingHomePage'
import { PublicationsPage } from '../reading/pages/PublicationsPage'
import { PublicationPage } from '../reading/pages/PublicationPage'
import { ReadingMarksPage } from '../reading/pages/ReadingMarksPage'
import { PlaylistsPage } from '../playlist/pages/PlaylistsPage'
import { PlaylistDetailPage } from '../playlist/pages/PlaylistDetailPage'
import { EqualizerPage } from '../equalizer/pages/EqualizerPage'
import { SettingsPage } from '../settings/pages/SettingsPage'
import { RadioPage } from '../radio/pages/RadioPage'
import { PartyLinkPage } from '../party/pages/PartyLinkPage'
import { PartyInvitationsPage } from '../party/pages/PartyInvitationsPage'
import { PartyRoomPage } from '../party/pages/PartyRoomPage'
import { PartyRoomsPage } from '../party/pages/PartyRoomsPage'
import { DownloadsPage } from '../downloads/pages/DownloadsPage'
import { OfflinePlayerPage } from '../downloads/offline/OfflinePlayerPage'
import { DesktopStartupRoute } from '../downloads/offline/DesktopStartupRoute'

type AdminArea = typeof import('@/features/admin/admin-area')

const logger = createLogger('Routes')

/** Opens a component of the admin area, whose code loads with the first of its pages. */
function adminArea(name: keyof AdminArea) {
  return async () => {
    try {
      const area = await import('@/features/admin/admin-area')

      return { Component: area[name] }
    } catch (cause) {
      logger.error('Loading the admin area failed:', cause)
      throw new PageCodeError(cause)
    }
  }
}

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
  { path: '/login', element: <LoginPage /> },
  { path: '/downloads', element: <DownloadsPage /> },
  { path: '/downloads/play/:downloadId', element: <OfflinePlayerPage /> },
  { path: '/register', element: <RegisterPage /> },
  { path: '/forgot-password', element: <ForgotPasswordPage /> },
  { path: '/reset-password', element: <ResetPasswordPage /> },
  { path: '/verify-email', element: <VerifyEmailPage /> },
  { path: '/guest-setup', element: <GuestSetupPage /> },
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
          { path: '/music', element: <HomePage /> },
          { path: '/music/albums', element: <AlbumsPage /> },
          { path: '/music/albums/:publicId', element: <AlbumDetailPage /> },
          { path: '/music/artists', element: <ArtistsPage /> },
          { path: '/music/artists/:publicId', element: <ArtistDetailPage /> },
          { path: '/music/songs', element: <SongsPage /> },
          { path: '/music/songs/:publicId', element: <SongDetailPage /> },
          { path: '/music/genres', element: <GenresPage /> },
          { path: '/music/browse', element: <CatalogShell /> },
          { path: '/music/playlists', element: <PlaylistsPage /> },
          { path: '/music/playlists/:publicId', element: <PlaylistDetailPage /> },
          { path: '/music/favorites', element: <MusicFavoritesPage /> },
          { path: '/music/radio', element: <RadioPage /> },

          // -- Movies routes --
          { path: '/movies', element: <MoviesHomePage /> },
          { path: '/movies/browse', element: <MoviesBrowsePage /> },
          { path: '/movies/genres', element: <MovieGenresPage /> },
          { path: '/movies/people', element: <MoviesPeoplePage /> },
          { path: '/movies/collections', element: <MoviesCollectionsPage /> },
          { path: '/movies/collections/:publicId', element: <MovieCollectionPage /> },
          { path: '/movies/franchises/:collectionId', element: <MovieFranchisePage /> },
          { path: '/movies/favorites', element: <MovieFavoritesPage /> },
          { path: '/movies/recent', element: <MoviesRecentlyWatchedPage /> },
          { path: '/movies/directors', element: <DirectorsPage /> },
          { path: '/movies/directors/:publicId', element: <DirectorDetailPage /> },
          { path: '/movies/:publicId', element: <MovieDetailPage /> },

          // -- TV routes --
          { path: '/tv', element: <TVSeriesPage /> },
          { path: '/tv/shows', element: <TVSeriesPage /> },
          { path: '/tv/series/:publicId', element: <TVSeriesDetailPage /> },
          { path: '/tv/episodes/:publicId', element: <TVEpisodeDetailPage /> },
          { path: '/tv/browse', element: <TVSeriesPage /> },

          // -- Podcasts routes --
          { path: '/podcasts', element: <PodcastsHomePage /> },
          { path: '/podcasts/shows', element: <ShowsPage /> },
          { path: '/podcasts/shows/:showId', element: <ShowPage /> },
          { path: '/podcasts/episodes/:episodeId', element: <EpisodePage /> },

          // -- Audiobook routes --
          { path: '/audiobooks', element: <AudiobooksHomePage /> },
          { path: '/audiobooks/books', element: <BooksPage /> },
          { path: '/audiobooks/books/:bookId', element: <BookPage /> },
          { path: '/audiobooks/authors', element: <AuthorsPage /> },
          { path: '/audiobooks/authors/:name', element: <AuthorPage /> },
          { path: '/audiobooks/series', element: <BookSeriesPage /> },
          { path: '/audiobooks/series/:name', element: <SeriesPage /> },

          // -- Concerts routes --
          { path: '/concerts', element: <ConcertsHomePage /> },

          // -- Reading routes --
          { path: '/reading', element: <ReadingHomePage /> },
          { path: '/reading/publications', element: <PublicationsPage /> },
          { path: '/reading/publications/:publicationId', element: <PublicationPage /> },
          { path: '/reading/bookmarks', element: <ReadingMarksPage /> },
          { path: '/reading/books', element: <BookShelvesPage /> },
          { path: '/reading/books/authors', element: <BookAuthorsPage /> },
          { path: '/reading/books/authors/:name', element: <BookAuthorPage /> },
          { path: '/reading/books/series', element: <BookSeriesListPage /> },
          { path: '/reading/books/series/:name', element: <BooksOfSeriesPage /> },
          { path: '/reading/books/:bookId', element: <BookDetailPage /> },
          {
            // The router shows an error element only on a route that has no code of its own to load.
            errorElement: <PageLoadError inShell />,
            children: [
              { path: '/reading/issues/:issueId', lazy: issueReader },
              { path: '/reading/books/:bookId/read', lazy: bookReader },
            ],
          },

          // -- Global routes --
          { path: '/people', element: <PeoplePage /> },
          { path: '/people/:publicId', element: <PersonDetailPage /> },
          { path: '/search', element: <SearchPage /> },
          { path: '/equalizer', element: <EqualizerPage /> },
          { path: '/settings', element: <SettingsPage /> },

          // -- Party routes: the party link, the invitations a guest lands on after setup, and party rooms --
          { path: '/party/invitations', element: <PartyInvitationsPage /> },
          { path: '/party/rooms', element: <PartyRoomsPage /> },
          { path: '/party/rooms/:publicId', element: <PartyRoomPage /> },
          { path: '/party/:publicId', element: <PartyLinkPage /> },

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
          { path: '/device', element: <DeviceAuthorizationPage /> },
          { path: '/oauth/authorize', element: <OAuthConsentPage /> },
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
              { path: '/admin', lazy: adminArea('AdminOverviewPage') },
              { path: '/admin/library', lazy: adminArea('AdminLibraryPage') },
              { path: '/admin/library/:id', lazy: adminArea('LibraryDetailPage') },
              { path: '/admin/security', lazy: adminArea('AdminSecurityPage') },
              { path: '/admin/media', lazy: adminArea('AdminMediaPage') },
              { path: '/admin/radio', lazy: adminArea('RadioAdminPage') },
              { path: '/admin/analytics', lazy: adminArea('AdminAnalyticsPage') },
              { path: '/admin/settings', lazy: adminArea('AdminSettingsPage') },
              { path: '/admin/logs', lazy: adminArea('LogsPage') },
              { path: '/admin/spans', lazy: adminArea('SpansPage') },
              {
                element: <SuperAdminRoute />,
                children: [
                  { path: '/admin/parties', lazy: adminArea('AdminPartiesPage') },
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
    element: <DesktopStartupRoute />,
    hydrateFallbackElement: <PageLoading />,
    children: routes,
  },
]
