import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

export const adminLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'catalog',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'admin-intro'),
  },
  {
    family: 'admin-runtime',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'admin', 'logs') && ['tail', 'sources-live'].includes(String(key[2])),
  },
  {
    family: 'admin-runtime',
    refreshPolicy: 'stored',
    matches: key => keyStartsWith(key, 'admin', 'logs', 'history'),
  },
  {
    family: 'admin-runtime',
    refreshPolicy: 'demand',
    matches: key => keyStartsWith(key, 'admin', 'logs') && !['tail', 'sources-live', 'history'].includes(String(key[2])),
  },
  {
    family: 'activity',
    sampleIntervalMs: 30000,
    matches: key => keyStartsWith(key, 'admin', 'activity')
      && ['summary', 'top-tracks', 'top-artists', 'engagement'].includes(String(key[2])),
  },
  {
    family: 'admin-metadata',
    matches: key => [
      'admin-album-duplicates',
      'admin-genres',
      'admin-metadata-match-reviews',
      'admin-metadata-providers',
    ].some(prefix => keyStartsWith(key, prefix)),
  },
  {
    family: 'admin-metadata',
    refreshPolicy: 'stored',
    matches: key => keyStartsWith(key, 'admin-video-matches', 'reviews')
      || (keyStartsWith(key, 'admin-video-matches', 'choices') && (key[4] === 'episodes' || key[4] === 'files'))
      || firstKeyMatches(key, /^\/api\/admin\/video-matches\/libraries\/[^/]+\/(provider-order|rematch-preview)$/),
  },
  {
    family: 'admin-metadata',
    refreshPolicy: 'demand',
    matches: key => keyStartsWith(key, 'admin-video-matches', 'candidates')
      || (keyStartsWith(key, 'admin-video-matches', 'choices') && key[4] === 'orderings'),
  },
  {
    family: 'admin-metadata',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'admin', 'recommendations')
      && (key[2] === 'jobs' || key[2] === 'job'),
  },
  {
    family: 'admin-metadata',
    sampleIntervalMs: 30000,
    matches: key => keyStartsWith(key, 'admin-metadata-sync-status')
      || (keyStartsWith(key, 'admin', 'lyrics') && (key[2] === 'coverage' || key[2] === 'sync-status'))
      || (keyStartsWith(key, 'admin', 'recommendations')
        && ['coverage', 'source-quality', 'freshness'].includes(String(key[2]))),
  },
  {
    family: 'deployment-definitions',
    deploymentFixed: true,
    matches: key => [
      'admin-scheduler-commands',
      '/api/admin/settings/definitions',
    ].some(prefix => keyStartsWith(key, prefix)),
  },
  {
    family: 'admin-runtime',
    sampleIntervalMs: 30000,
    matches: key => keyStartsWith(key, 'config-check'),
  },
  {
    family: 'admin-runtime',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'server-stats')
      || keyStartsWith(key, 'debug', 'coroutines')
      || keyStartsWith(key, 'debug', 'workers'),
  },
  {
    family: 'admin-runtime',
    sampleIntervalMs: 10000,
    matches: key => keyStartsWith(key, 'debug', 'spans'),
  },
  {
    // Party tables are excluded from live capture, so the running-party oversight list samples.
    family: 'admin-runtime',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, '/api/admin/parties'),
  },
  {
    // Party tables are excluded from live capture, so the party-room oversight list samples.
    family: 'admin-runtime',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, '/api/admin/party-rooms'),
  },
  {
    family: 'admin-jobs',
    sampleIntervalMs: 5000,
    matches: key => ['job-list', 'job-detail', 'status-overview'].some(prefix => keyStartsWith(key, prefix)),
  },
  {
    family: 'admin-jobs',
    sampleIntervalMs: 30000,
    matches: key => [
      'analytics-summary',
      'analytics-timing',
      'analytics-failures',
      'transport-status',
    ].some(prefix => keyStartsWith(key, prefix)),
  },
  {
    family: 'admin-jobs',
    matches: key => keyStartsWith(key, 'admin-scheduler'),
  },
  {
    family: 'admin-security',
    matches: key => keyStartsWith(key, 'admin-login-blocks'),
  },
  {
    family: 'admin-security',
    refreshPolicy: 'demand',
    matches: key => keyStartsWith(key, '/api/admin/actions'),
  },
  {
    family: 'admin-security',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'rate-limiters'),
  },
  {
    family: 'admin-media',
    sampleIntervalMs: 5000,
    matches: key => keyStartsWith(key, 'admin-media-storage-stats')
      || keyStartsWith(key, 'admin-transcode-sessions')
      || keyStartsWith(key, '/api/admin/downloads'),
  },
  {
    family: 'admin-media',
    refreshPolicy: 'demand',
    matches: key => keyStartsWith(key, 'admin-media-missing-check'),
  },
  {
    family: 'radio',
    matches: key => keyStartsWith(key, 'admin', 'radio')
      && ['stations', 'countries', 'sources'].includes(String(key[2])),
  },
  {
    family: 'admin-users',
    matches: key => [
      'admin-user-libraries',
      'admin-users',
      '/api/admin/oauth/clients',
    ].some(prefix => keyStartsWith(key, prefix))
      || firstKeyMatches(key, /^\/api\/admin\/users\/[^/]+\/settings$/),
  },
  {
    family: 'admin-alerts',
    matches: key => keyStartsWith(key, 'admin-alerts') || keyStartsWith(key, 'admin-notifications'),
  },
  {
    family: 'admin-settings',
    matches: key => keyStartsWith(key, '/api/admin/settings'),
  },
]
