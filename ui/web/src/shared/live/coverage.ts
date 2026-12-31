import { adminLiveCoverage } from '@/features/admin/live-coverage'
import { audiobookLiveCoverage } from '@/features/audiobooks/live-coverage'
import { authLiveCoverage } from '@/features/auth/live-coverage'
import { bookLiveCoverage } from '@/features/books/live-coverage'
import { catalogLiveCoverage } from '@/features/catalog/live-coverage'
import { downloadsLiveCoverage } from '@/features/downloads/live-coverage'
import { equalizerLiveCoverage } from '@/features/equalizer/live-coverage'
import { layoutLiveCoverage } from '@/features/layout/live-coverage'
import { libraryLiveCoverage } from '@/features/library/live-coverage'
import { notificationLiveCoverage } from '@/features/notification/live-coverage'
import { partyLiveCoverage } from '@/features/party/live-coverage'
import { playerLiveCoverage } from '@/features/player/live-coverage'
import { playlistLiveCoverage } from '@/features/playlist/live-coverage'
import { podcastLiveCoverage } from '@/features/podcasts/live-coverage'
import { radioLiveCoverage } from '@/features/radio/live-coverage'
import { readingLiveCoverage } from '@/features/reading/live-coverage'
import { sessionLiveCoverage } from '@/features/session/live-coverage'
import { settingsLiveCoverage } from '@/features/settings/live-coverage'
import { visualizerLiveCoverage } from '@/features/visualizer/live-coverage'
import { sharedLiveCoverage } from './coverage-assets'

export const LIVE_COVERAGE = [
  ...adminLiveCoverage,
  ...audiobookLiveCoverage,
  ...authLiveCoverage,
  ...bookLiveCoverage,
  ...catalogLiveCoverage,
  ...downloadsLiveCoverage,
  ...equalizerLiveCoverage,
  ...layoutLiveCoverage,
  ...libraryLiveCoverage,
  ...notificationLiveCoverage,
  ...partyLiveCoverage,
  ...playerLiveCoverage,
  ...playlistLiveCoverage,
  ...podcastLiveCoverage,
  ...radioLiveCoverage,
  ...readingLiveCoverage,
  ...sessionLiveCoverage,
  ...settingsLiveCoverage,
  ...visualizerLiveCoverage,
  ...sharedLiveCoverage,
] as const
