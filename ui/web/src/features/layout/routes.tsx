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
import { PodcastsHomePage } from '../podcasts/pages/PodcastsHomePage'
import { ConcertsHomePage } from '../concerts/pages/ConcertsHomePage'
import { EbooksHomePage } from '../ebooks/pages/EbooksHomePage'
import { PlaylistsPage } from '../playlist/pages/PlaylistsPage'
import { PlaylistDetailPage } from '../playlist/pages/PlaylistDetailPage'
import { EqualizerPage } from '../equalizer/pages/EqualizerPage'
import { SettingsPage } from '../settings/pages/SettingsPage'
import { RadioPage } from '../radio/pages/RadioPage'
import { AdminShell } from '../admin/components/layout/AdminShell'
import { AdminOverviewPage } from '../admin/pages/AdminOverviewPage'
import { AdminLibraryPage } from '../admin/pages/AdminLibraryPage'
import { LibraryDetailPage } from '../library/pages/LibraryDetailPage'
import { AdminSecurityPage } from '../admin/pages/AdminSecurityPage'
import { AdminMediaPage } from '../admin/pages/AdminMediaPage'
import { RadioAdminPage } from '../admin/pages/RadioAdminPage'
import { AdminAnalyticsPage } from '../admin/pages/AdminAnalyticsPage'
import { LogsPage } from '../admin/pages/LogsPage'
import { SpansPage } from '../admin/pages/SpansPage'
import { AdminSettingsPage } from '../admin/pages/AdminSettingsPage'
import { AdminPartiesPage } from '../admin/pages/AdminPartiesPage'
import { PartyLinkPage } from '../party/pages/PartyLinkPage'
import { PartyInvitationsPage } from '../party/pages/PartyInvitationsPage'
import { PartyRoomPage } from '../party/pages/PartyRoomPage'
import { PartyRoomsPage } from '../party/pages/PartyRoomsPage'
import { DownloadsPage } from '../downloads/pages/DownloadsPage'
import { OfflinePlayerPage } from '../downloads/offline/OfflinePlayerPage'
import { DesktopStartupRoute } from '../downloads/offline/DesktopStartupRoute'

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

          // -- Concerts routes --
          { path: '/concerts', element: <ConcertsHomePage /> },

          // -- Ebooks routes --
          { path: '/ebooks', element: <EbooksHomePage /> },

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
        children: [
          {
            element: <AdminShell />,
            children: [
              { path: '/admin', element: <AdminOverviewPage /> },
              { path: '/admin/library', element: <AdminLibraryPage /> },
              { path: '/admin/library/:id', element: <LibraryDetailPage /> },
              { path: '/admin/security', element: <AdminSecurityPage /> },
              { path: '/admin/media', element: <AdminMediaPage /> },
              { path: '/admin/radio', element: <RadioAdminPage /> },
              { path: '/admin/analytics', element: <AdminAnalyticsPage /> },
              { path: '/admin/settings', element: <AdminSettingsPage /> },
              { path: '/admin/logs', element: <LogsPage /> },
              { path: '/admin/spans', element: <SpansPage /> },
              {
                element: <SuperAdminRoute />,
                children: [
                  { path: '/admin/parties', element: <AdminPartiesPage /> },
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
    children: routes,
  },
]
