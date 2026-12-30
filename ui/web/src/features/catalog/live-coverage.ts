import type { LiveCoverageDescriptor } from '@/shared/live/coverage-types'

export const catalogLiveCoverage = [
  {
    id: 'catalog.viewing-rows',
    family: 'activity',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason: 'Personal resumes and series progress refresh after activity, catalog and library hints. Visible rows sample uncaptured television ordering and placement changes, and also refresh at their expiry boundary.'
    },
    audiences: ['user', 'library'],
    sourceTables: [
      'resume_positions',
      'watched_marks',
      'series_viewing_progress',
      'user_library_access',
      'videos',
      'video_placements',
      'movies',
      'library_disc_backups',
      'video_disc_titles'
    ],
    deploymentTables: [],
    sources: [
      '/api/user/continue-watching',
      '/api/user/up-next',
      'tv_series',
      'tv_episodes',
      'tv_seasons',
      'video_placement_episode'
    ],
    keyVariants: ["[path,{kind:upNext?undefined:kind,limit:20},member]"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/components/ViewingRows.tsx#useInfiniteQuery:[path,{kind:upNext?undefined:kind,limit:20},member]",
      'src/features/catalog/components/ViewingRows.tsx#getContinueWatching:generated',
      'src/features/catalog/components/ViewingRows.tsx#getUpNext:generated',
      'src/features/tv/hooks/use-episode-to-go-on-with.ts#useGetContinueWatching:generated',
      'src/features/tv/hooks/use-episode-to-go-on-with.ts#useGetUpNext:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/live-updates/viewing-rows.test.tsx',
        'src/features/catalog/components/__tests__/ViewingRows.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.episode-successor',
    family: 'activity',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason: 'The active player needs current episode order, watched eligibility, playable grants and revision-fenced credit evidence. Sampling covers analysis publication while catalog and library hints also invalidate its candidate.'
    },
    audiences: ['user', 'library'],
    sourceTables: ['watched_marks', 'user_library_access', 'videos', 'video_placements'],
    deploymentTables: [],
    sources: [
      '/api/tv/episodes/{episodeId}/videos/{videoId}/up-next',
      'tv_series',
      'tv_episodes',
      'tv_seasons',
      'video_placement_episode',
      'catalog_outro_decisions'
    ],
    keyVariants: ["['catalog','episode-successor',episodeId,videoId]"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-episode-successor.ts#useQuery:['catalog','episode-successor',episodeId,videoId]",
      'src/features/catalog/hooks/use-episode-successor.ts#getEpisodeSuccessor:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/viewing-rows.test.tsx']
    }
  },
  {
    id: 'catalog.catalog',
    family: 'catalog',
    policy: {
      kind: 'stored',
      reason:
        'Stored catalog metadata and relation changes affect lists, details, filters, covers and availability.'
    },
    audiences: ['library', 'user'],
    sourceTables: [
      'albums',
      'artists',
      'songs',
      'genres',
      'movies',
      'videos',
      'images',
      'artist_album',
      'artist_song',
      'genre_album',
      'genre_song',
      'genre_movie',
      'movie_video',
      'movie_collections',
      'watched_marks',
      'resume_positions',
      'library_disc_backups',
      'video_disc_titles'
    ],
    deploymentTables: [],
    sources: [
      'apiPath`/api/albums/${albumPublicId}/duplicates`',
      '[ `/api/albums/`, ...(params ? [params] : []) ]',
      '[ `/api/artists/`, ...(params ? [params] : []) ]',
      '[ `/api/songs/`, ...(params ? [params] : []) ]',
      '[ `/api/songs/${publicId}` ]',
      '[ `/api/albums/${publicId}` ]',
      '[ `/api/artists/${publicId}` ]',
      '[ `/api/genres/`, ...(params ? [params] : []) ]',
      '[ `/api/movies/${publicId}` ]',
      '[ `/api/movies/`, ...(params ? [params] : []) ]'
    ],
    keyVariants: [
      "['album-duplicates',albumPublicId]",
      '[ `/api/albums/`, ...(params ? [params] : []) ]',
      '[ `/api/artists/`, ...(params ? [params] : []) ]',
      '[ `/api/songs/`, ...(params ? [params] : []) ]',
      '[ `/api/songs/${publicId}` ]',
      '[ `/api/albums/${publicId}` ]',
      '[ `/api/artists/${publicId}` ]',
      '[ `/api/genres/`, ...(params ? [params] : []) ]',
      "[...getGetSongIndexQueryKey(params),'infinite']",
      '[ `/api/movies/${publicId}` ]',
      '[ `/api/movies/`, ...(params ? [params] : []) ]'
    ],
    dependentFamilies: [
      'activity',
      'playlists',
      'libraries',
      'recommendations',
      'lyrics'
    ],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/api/album-duplicates-api.ts#useQuery:['album-duplicates',albumPublicId]",
      'src/features/catalog/api/album-duplicates-api.ts#AXIOS_INSTANCE.get:apiPath`/api/albums/${albumPublicId}/duplicates`',
      'src/features/catalog/components/SearchResults.tsx#useGetAlbumIndex:generated',
      'src/features/catalog/components/SearchResults.tsx#useGetArtistIndex:generated',
      'src/features/catalog/components/SearchResults.tsx#useGetSongIndex:generated',
      'src/features/catalog/components/metadata/InfoPanel.tsx#useGetSongShow:generated',
      'src/features/catalog/pages/SongDetailPage.tsx#useGetSongShow:generated',
      'src/features/catalog/components/metadata/InfoPanel.tsx#useGetAlbumShow:generated',
      'src/features/catalog/components/metadata/InfoPanel.tsx#useGetArtistShow:generated',
      'src/features/catalog/components/panels/SongPreviewPanel.tsx#useGetSongShow:generated',
      'src/features/catalog/components/panels/SongPreviewPanel.tsx#useGetAlbumShow:generated',
      'src/features/catalog/hooks/use-artist-detail.ts#useGetArtistShow:generated',
      'src/features/catalog/hooks/use-artist-detail.ts#useGetAlbumIndex:generated',
      'src/features/catalog/hooks/use-column-browser.ts#useGetGenreIndex:generated',
      'src/features/catalog/hooks/use-column-browser.ts#useGetArtistIndex:generated',
      'src/features/catalog/hooks/use-column-browser.ts#useGetAlbumIndex:generated',
      'src/features/catalog/hooks/use-column-browser.ts#useGetSongIndex:generated',
      'src/features/catalog/hooks/use-grid-view-model.ts#useGetAlbumIndex:generated',
      "src/features/catalog/hooks/use-song-list.ts#useInfiniteQuery:[...getGetSongIndexQueryKey(params),'infinite']",
      'src/features/catalog/hooks/use-song-list.ts#getSongIndex:generated',
      'src/features/catalog/pages/AlbumDetailPage.tsx#useGetAlbumShow:generated',
      'src/features/catalog/pages/AlbumsPage.tsx#useGetGenreIndex:generated',
      'src/features/catalog/pages/AlbumsPage.tsx#useGetAlbumIndex:generated',
      'src/features/catalog/pages/ArtistsPage.tsx#useGetGenreIndex:generated',
      'src/features/catalog/pages/ArtistsPage.tsx#useGetArtistIndex:generated',
      'src/features/catalog/pages/GenresPage.tsx#useGetGenreIndex:generated',
      'src/features/catalog/pages/HomePage.tsx#useGetAlbumIndex:generated',
      'src/features/catalog/pages/MovieDetailPage.tsx#useGetMovieShow:generated',
      'src/features/catalog/views/GridView.tsx#useGetAlbumIndex:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/live-updates/catalog-consumers.test.tsx',
        'tests/live-updates/collections.test.tsx',
        'src/features/catalog/pages/__tests__/MovieDetailPage.test.tsx',
        'src/features/catalog/components/metadata/__tests__/InfoPanel.test.tsx',
        'src/features/catalog/components/metadata/__tests__/use-metadata-form.test.tsx',
        'src/shared/drafts/__tests__/use-draft.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.movies',
    family: 'catalog',
    policy: {
      kind: 'sampled',
      intervalMs: 30000,
      reason: 'Movie search samples uncaptured people and availability changes. Collection mutations invalidate the owner’s views through committed catalog hints.'
    },
    audiences: ['library', 'user'],
    sourceTables: [
      'movies', 'genres', 'genre_movie', 'movie_collections', 'videos', 'movie_video',
      'watched_marks', 'resume_positions', 'media_activities', 'user_library_access',
      'personal_movie_collections', 'library_disc_backups', 'video_disc_titles'
    ],
    deploymentTables: [],
    sources: [
      '/api/movies/', '/api/movies/discovery', '/api/movies/genres', '/api/movies/search',
      '/api/movies/search/people', '/api/movies/franchises', '/api/movies/collections',
      '/api/user/movies/recent'
    ],
    keyVariants: [
      "['/api/movies/',criteria]",
      "['/api/movies/genres',{page,limit}]",
      "['/api/movies/genres','all']",
      "['/api/movies/search',{q:query}]",
      "['/api/movies/search/people',{q:query,page,limit:50}]",
      '[path,params,ownership.generation]',
      "['/api/movies/collections',{page,limit:20}]",
      '[ `/api/movies/${publicId}` ]'
    ],
    dependentFamilies: ['activity'],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/movies/api/browse-api.ts#useQuery:['/api/movies/',criteria]",
      "src/features/movies/api/browse-api.ts#AXIOS_INSTANCE.get:'/api/movies/'",
      "src/features/movies/api/browse-api.ts#useQuery:['/api/movies/genres',{page,limit}]",
      "src/features/movies/api/browse-api.ts#useQuery:['/api/movies/genres','all']",
      "src/features/movies/api/browse-api.ts#AXIOS_INSTANCE.get:'/api/movies/genres'",
      "src/features/movies/api/browse-api.ts#useQuery:['/api/movies/search',{q:query}]",
      "src/features/movies/api/browse-api.ts#AXIOS_INSTANCE.get:'/api/movies/search'",
      "src/features/movies/api/browse-api.ts#useQuery:['/api/movies/search/people',{q:query,page,limit:50}]",
      "src/features/movies/api/browse-api.ts#AXIOS_INSTANCE.get:'/api/movies/search/people'",
      'src/features/movies/api/movies-api.ts#useQuery:[path,params,ownership.generation]',
      'src/features/movies/api/movies-api.ts#AXIOS_INSTANCE.get:path',
      "src/features/movies/components/MovieActionProvider.tsx#useQuery:['/api/movies/collections',{page,limit:20}]",
      "src/features/movies/components/MovieActionProvider.tsx#AXIOS_INSTANCE.get:'/api/movies/collections'",
      'src/features/movies/components/MovieActionProvider.tsx#getMovieShow:generated',
      'src/features/movies/components/MoviePreviewPanel.tsx#useGetMovieShow:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/catalog/pages/__tests__/MoviesBrowsePage.test.tsx',
        'src/features/movies/pages/__tests__/movie-destinations.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.people-and-tv',
    family: 'catalog',
    policy: {
      kind: 'sampled',
      intervalMs: 30000,
      reason:
        'Person identities, screen credits and TV titles refresh while visible and after catalog hints. Member hints also refresh watched state and resume positions.'
    },
    audiences: ['library', 'user'],
    sourceTables: ['movies', 'songs', 'albums', 'artists', 'user_library_access', 'watched_marks', 'resume_positions'],
    deploymentTables: [],
    sources: [
      '/api/people',
      '/api/people/{publicId}/credits',
      '/api/movies/{publicId}/credits',
      '/api/artists/{publicId}/person',
      '/api/tv/series',
      '/api/tv/series/{publicId}',
      '/api/tv/series/{publicId}/episodes',
      '/api/tv/episodes/{publicId}'
    ],
    keyVariants: ['Generated People and television query keys with filter and page parameters'],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/catalog/pages/PeoplePage.tsx#usePersonIndex:generated',
      'src/features/catalog/pages/PersonDetailPage.tsx#usePersonShow:generated',
      'src/features/catalog/pages/PersonDetailPage.tsx#usePersonCredits:generated',
      'src/features/catalog/components/WorkPeople.tsx#usePersonArtist:generated',
      'src/features/catalog/components/WorkPeople.tsx#useQuery:queries[kind](publicId,params,options)',
      'src/features/catalog/components/use-video-watched.ts#getTvSeriesShowQueryKey:generated',
      'src/features/catalog/components/use-video-watched.ts#getTvSeriesEpisodesQueryKey:generated',
      'src/features/catalog/components/use-video-watched.ts#getTvEpisodeShowQueryKey:generated',
      'src/features/tv/pages/TVSeriesPage.tsx#useTvSeriesIndex:generated',
      'src/features/tv/pages/TVDetailPage.tsx#useTvSeriesShow:generated',
      'src/features/tv/pages/TVDetailPage.tsx#useTvSeriesEpisodes:generated',
      'src/features/tv/pages/TVDetailPage.tsx#useTvEpisodeShow:generated',
      'src/features/catalog/components/MoviePlayerOverlay.tsx#useTvEpisodeShow:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/live-updates/people.test.tsx',
        'src/features/tv/pages/__tests__/TVDetailPage.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.directors',
    family: 'catalog',
    policy: {
      kind: 'sampled',
      intervalMs: 30000,
      reason:
        'Director identities and movie credits are stored without a live capture producer; visible director views refresh every thirty seconds and after catalog hints.'
    },
    audiences: ['library'],
    sourceTables: ['movies', 'movie_video', 'user_library_access'],
    deploymentTables: [],
    sources: [
      'Person identities and directing credits with accessible movies',
      '/api/movies/directors',
      '/api/movies/directors/{publicId}',
      '/api/movies/directors/{publicId}/movies'
    ],
    keyVariants: [
      '[ `/api/movies/directors`, ...(params ? [params] : []) ]',
      '[ `/api/movies/directors/${publicId}` ]',
      '[ `/api/movies/directors/${publicId}/movies`, ...(params ? [params] : []) ]'
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/catalog/pages/DirectorsPage.tsx#useGetMovieDirectorIndex:generated',
      'src/features/catalog/pages/DirectorDetailPage.tsx#useGetMovieDirectorShow:generated',
      'src/features/catalog/pages/DirectorDetailPage.tsx#useGetMovieDirectorMovies:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/directors.test.tsx']
    }
  },
  {
    id: 'catalog.video-intro-segments',
    family: 'catalog',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason: 'Intro analysis and manual corrections update the intervals of an open player.'
    },
    audiences: ['library'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      '/api/tv/episodes/{episodeId}/videos/{videoId}/intro-segments',
      'catalog_intro_decisions',
      'video_placement_episode',
      'video_placements',
      'videos',
      'library_file_index'
    ],
    keyVariants: ["['catalog','video-intro-segments',episodeId,videoId]"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-video-intro-segments.ts#useQuery:['catalog','video-intro-segments',episodeId,videoId]",
      'src/features/catalog/hooks/use-video-intro-segments.ts#AXIOS_INSTANCE.get:`/api/tv/episodes/${encodeURIComponent(episodeId!)}/videos/${encodeURIComponent(videoId)}/intro-segments`'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/video-intro-segments.test.tsx']
    }
  },
  {
    id: 'catalog.video-playback-information',
    family: 'catalog',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason:
        'Authorized video metadata includes preview preparation state, which changes without a stored catalog write.'
    },
    audiences: ['library'],
    sourceTables: ['videos', 'library_disc_backups', 'video_disc_titles'],
    deploymentTables: [],
    sources: ['/api/videos/{publicId}/playback-information'],
    keyVariants: [
      "['catalog','video-playback-information',videoId]",
      "['catalog','video-playback-information',videoId,party]"
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-video-playback-information.ts#useQuery:party===undefined?['catalog','video-playback-information',videoId]:['catalog','video-playback-information',videoId,party]",
      'src/features/catalog/hooks/use-video-playback-information.ts#AXIOS_INSTANCE.get:`/api/videos/${encodeURIComponent(videoId)}/playback-information`'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/video-playback-information.test.tsx']
    }
  },
  {
    id: 'catalog.subtitle-assets',
    family: 'catalog',
    policy: {
      kind: 'demand',
      reason: 'The player fetches revision-bound subtitle and font bytes for the current track selection.'
    },
    audiences: ['library'],
    sourceTables: ['videos'],
    deploymentTables: [],
    sources: ['/api/videos/{videoPublicId}/subtitle-assets/{key}'],
    keyVariants: [],
    dependentFamilies: [],
    mirrors: ['native cues and the current libass renderer'],
    responseCaches: [],
    consumers: ['src/features/catalog/hooks/subtitle-renderer.ts#fetch:url'],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['src/features/catalog/hooks/__tests__/subtitle-renderer.test.ts']
    }
  },
  {
    id: 'catalog.lyrics',
    family: 'lyrics',
    policy: {
      kind: 'stored',
      reason:
        'Stored lyrics and song metadata refresh open lyrics views; catalog references determine visibility.'
    },
    audiences: ['library'],
    sourceTables: ['lyrics', 'songs'],
    deploymentTables: [],
    sources: ['[ `/api/songs/${publicId}/lyrics` ]'],
    keyVariants: ['[ `/api/songs/${publicId}/lyrics` ]'],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/catalog/components/LyricsDialog.tsx#useGetLyricsSongLyrics:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/live-updates/catalog-consumers.test.tsx',
        'src/features/catalog/components/__tests__/LyricsDialog.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.lyrics-demand',
    family: 'lyrics',
    policy: {
      kind: 'demand',
      reason:
        'External provider search is an explicit administrator action and has no local durable change producer.'
    },
    audiences: ['admin'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      'LrclibClient external search',
      '[ `/api/lyrics/search`, ...(params ? [params] : []) ]'
    ],
    keyVariants: ['[ `/api/lyrics/search`, ...(params ? [params] : []) ]'],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: [],
    consumers: [
      'src/features/catalog/components/LyricsDialog.tsx#useGetLyricsSearch:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/collections.test.tsx']
    }
  },
  {
    id: 'catalog.musicbrainz-match-demand',
    family: 'admin-metadata',
    policy: {
      kind: 'demand',
      reason:
        'Candidate searches and comparisons ask MusicBrainz, which answers one request per second for the whole server; they run only when an admin opens, refines or reloads them.'
    },
    audiences: ['admin'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      'MusicBrainz candidate search and lookup',
      '[ `/api/admin/metadata/match/${type}/${publicId}/candidates`, ...(params ? [params] : []) ]',
      '[ `/api/admin/metadata/match/${type}/${publicId}/comparison`, ...(params ? [params] : []) ]'
    ],
    keyVariants: [
      '[ `/api/admin/metadata/match/${type}/${publicId}/candidates`, ...(params ? [params] : []) ]',
      '[ `/api/admin/metadata/match/${type}/${publicId}/comparison`, ...(params ? [params] : []) ]'
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: [],
    consumers: [
      'src/features/catalog/hooks/use-musicbrainz-match.ts#useGetAdminMetadataMatchCandidates:generated',
      'src/features/catalog/hooks/use-musicbrainz-match.ts#useGetAdminMetadataMatchComparison:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/live-updates/descriptors.test.ts',
        'src/features/catalog/components/metadata/__tests__/MusicBrainzMatchDialog.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.catalog-demand',
    family: 'catalog',
    policy: {
      kind: 'demand',
      reason:
        'Playback, queue hydration and context-menu actions read authoritative data when invoked; refreshing must never replay an action.'
    },
    audiences: ['library'],
    sourceTables: [
      'albums',
      'artists',
      'songs',
      'artist_album',
      'artist_song',
      'user_library_access'
    ],
    deploymentTables: [],
    sources: ['[ `/api/albums/${publicId}` ]', '[ `/api/songs/`, ...(params ? [params] : []) ]'],
    keyVariants: [],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/catalog/components/menus/AlbumContextMenu.tsx#getAlbumShow:generated',
      'src/features/catalog/hooks/use-play-album.ts#getAlbumShow:generated',
      'src/features/catalog/hooks/use-play-artist.tsx#getSongIndex:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/collections.test.tsx']
    }
  },
  {
    id: 'catalog.activity',
    family: 'activity',
    policy: {
      kind: 'stored',
      reason:
        'Playback records, Love state and catalog metadata affect mounted Recents, Favorites and paginated activity ordering.'
    },
    audiences: ['user', 'library'],
    sourceTables: [
      'media_activities',
      'song_loves',
      'album_loves',
      'artist_loves',
      'movie_loves',
      'albums',
      'artists',
      'songs',
      'movies'
    ],
    deploymentTables: [],
    sources: [
      '[ `/api/activity/history`, ...(params ? [params] : []) ]',
      '/api/user/movies/loved',
      '/api/user/movies/loved/state',
      '/api/user/songs/loved',
      '/api/user/songs/loved/state',
      '/api/user/albums/loved',
      '/api/user/albums/loved/state',
      '/api/user/artists/loved',
      '/api/user/artists/loved/state'
    ],
    keyVariants: [
      "[...getGetActivityHistoryQueryKey({limit}),'infinite']",
      '[ `/api/activity/history`, ...(params ? [params] : []) ]',
      "['/api/user/movies/loved/state',movie.publicId]",
      '[ `/api/user/songs/loved`, ...(params ? [params] : []) ]',
      '[ `/api/user/albums/loved`, ...(params ? [params] : []) ]',
      '[ `/api/user/artists/loved`, ...(params ? [params] : []) ]',
      'client.stateKey(publicId)'
    ],
    dependentFamilies: ['recommendations'],
    mirrors: ['Recents component state'],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-activity-view-model.ts#useInfiniteQuery:[...getGetActivityHistoryQueryKey({limit}),'infinite']",
      'src/features/catalog/hooks/use-activity-view-model.ts#getActivityHistory:generated',
      'src/features/catalog/pages/HomePage.tsx#useGetActivityHistory:generated',
      "src/features/movies/hooks/use-movie-item-actions.ts#useQuery:['/api/user/movies/loved/state',movie.publicId]",
      "src/features/movies/hooks/use-movie-item-actions.ts#AXIOS_INSTANCE.get:'/api/user/movies/loved/state'",
      'src/features/catalog/hooks/use-love-actions.ts#useQuery:client.stateKey(publicId)',
      'src/features/catalog/hooks/use-love-actions.ts#getSongLoveState:generated',
      'src/features/catalog/hooks/use-love-actions.ts#getAlbumLoveState:generated',
      'src/features/catalog/hooks/use-love-actions.ts#getArtistLoveState:generated',
      'src/features/catalog/pages/MusicFavoritesPage.tsx#useGetLovedSongs:generated',
      'src/features/catalog/pages/MusicFavoritesPage.tsx#useGetLovedAlbums:generated',
      'src/features/catalog/pages/MusicFavoritesPage.tsx#useGetLovedArtists:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'tests/features/layout/hooks/use-recent-items.test.tsx',
        'tests/features/player/services/activity-service.test.ts',
        'src/features/catalog/hooks/__tests__/use-activity-view-model.test.tsx',
        'src/features/movies/hooks/__tests__/use-movie-item-actions.test.tsx',
        'src/features/catalog/hooks/__tests__/use-love-actions.test.tsx',
        'src/features/catalog/pages/__tests__/MusicFavoritesPage.test.tsx'
      ]
    }
  },
  {
    id: 'catalog.recommendations',
    family: 'recommendations',
    policy: {
      kind: 'stored',
      reason:
        'Recommendation projections and their catalog/activity inputs affect discovery and For You views.'
    },
    audiences: ['user', 'library'],
    sourceTables: [
      'recommendations',
      'recommendation_jobs',
      'media_activities',
      'songs',
      'albums',
      'artists',
      'user_library_access'
    ],
    deploymentTables: [],
    sources: [
      '[ `/api/recommendations/`, ...(params ? [params] : []) ]',
      '[ `/api/recommendations/for-you`, ...(params ? [params] : []) ]'
    ],
    keyVariants: [
      '[ `/api/recommendations/`, ...(params ? [params] : []) ]',
      '[ `/api/recommendations/for-you`, ...(params ? [params] : []) ]'
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/catalog/hooks/use-discover-view-model.ts#useGetRecommendationIndex:generated',
      'src/features/catalog/hooks/use-for-you-view-model.ts#useGetRecommendationForYou:generated'
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/catalog-consumers.test.tsx']
    }
  },
  {
    id: 'catalog.radio-user',
    family: 'radio',
    policy: {
      kind: 'stored',
      reason:
        'Subscriptions, stars and current radio sessions are private to the authenticated user; joined station metadata also affects their presentation.'
    },
    audiences: ['user'],
    sourceTables: [
      'country_subscriptions',
      'starred_stations',
      'radio_sessions',
      'radio_stations'
    ],
    deploymentTables: [],
    sources: ["'/api/radio/starred'"],
    keyVariants: ["['catalog','starred-stations']"],
    dependentFamilies: [],
    mirrors: ['radio-store catalog starred-stations query'],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-starred-stations.ts#useQuery:['catalog','starred-stations']",
      "src/features/catalog/hooks/use-starred-stations.ts#AXIOS_INSTANCE.get:'/api/radio/starred'"
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['tests/live-updates/collections.test.tsx']
    }
  },
  {
    id: 'catalog.catalog-timeline',
    family: 'catalog',
    policy: {
      kind: 'stored',
      reason:
        'The mounted Timeline retains an all-page catalog walk that must refresh through a bounded adapter without replacing navigation or scroll state.'
    },
    audiences: ['library'],
    sourceTables: [
      'albums',
      'artist_album',
      'artists',
      'libraries',
      'user_library_access'
    ],
    deploymentTables: [],
    sources: ["'/api/albums/'"],
    keyVariants: ["['catalog','timeline']"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/catalog/hooks/use-timeline-view-model.ts#useQuery:['catalog','timeline']",
      "src/features/catalog/hooks/use-timeline-view-model.ts#AXIOS_INSTANCE.get:'/api/albums/'"
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/catalog/hooks/__tests__/use-timeline-view-model.test.ts'
      ]
    }
  },
  {
    id: 'catalog.disc-menu-session',
    family: 'sessions',
    policy: {
      kind: 'demand',
      reason:
        'A player\'s private disc menu session reaches it as `disc_menu.state` frames on the shared socket, with HTTP reads that keep the session alive and take over while the socket is down; the player reads the presentation videos and highlight images that session names. Nothing outlives the session, so there is nothing to refresh.'
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      '/api/disc-menus/{id}',
      '/api/disc-menus/{id}/presentations/{sequence}',
      '/api/disc-menus/{id}/overlays/{revision}',
      '/api/disc-menus/{id}/overlays/{revision}/action'
    ],
    keyVariants: [],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: ['src/features/catalog/api/disc-menu-api.ts#AXIOS_INSTANCE.get:path'],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['src/features/catalog/components/__tests__/DiscMenuOverlay.test.tsx']
    }
  }
] as const satisfies readonly LiveCoverageDescriptor[]
