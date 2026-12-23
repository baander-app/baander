import { selectAwaitsVerification } from '@/features/auth/stores/auth-selectors'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useDownloadsRuntime } from '../hooks/use-downloads-runtime'
import { getDownloadBridge, type DownloadBridge } from '../services/download-bridge'

/** Runs the signed-in member's download work in the desktop app, for as long as the session lasts. */
export function DownloadsRuntime() {
  const bridge = getDownloadBridge()
  const userId = useAuthStore(state => (state.isAuthenticated ? state.user?.publicId ?? null : null))
  const awaitsVerification = useAuthStore(selectAwaitsVerification)
  if (!bridge || userId === null || awaitsVerification) return null
  return <MemberDownloads key={userId} bridge={bridge} userId={userId} />
}

function MemberDownloads({ bridge, userId }: { bridge: DownloadBridge; userId: string }) {
  useDownloadsRuntime(bridge, userId)
  return null
}
