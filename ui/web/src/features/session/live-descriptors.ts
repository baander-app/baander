import { keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

export const sessionLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'sessions',
    refreshPolicy: 'demand',
    matches: key => keyStartsWith(key, '/api/party/sessions/'),
  },
  {
    family: 'devices',
    matches: key => keyStartsWith(key, '/api/devices') || keyStartsWith(key, '/api/user/signed-in-devices'),
  },
  {
    family: 'sessions',
    matches: key => keyStartsWith(key, 'session', 'current'),
  },
]
