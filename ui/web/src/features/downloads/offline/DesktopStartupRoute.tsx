import { useEffect, useRef } from 'react'
import { Outlet, useLocation, useNavigate } from 'react-router-dom'
import { probeServerLiveness } from '@/features/player/services/server-liveness'
import { DownloadsRuntime } from '../components/DownloadsRuntime'
import { getDownloadBridge } from '../services/download-bridge'

/**
 * The root of every route. In the desktop app it runs the member's download work, and a start with
 * no reachable server opens the downloads page, so that downloaded titles stay reachable while
 * signed out or offline. The browser never probes here.
 */
export function DesktopStartupRoute() {
  const bridge = getDownloadBridge()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const currentPath = useRef(pathname)
  const started = useRef(false)

  useEffect(() => {
    currentPath.current = pathname
  }, [pathname])

  useEffect(() => {
    if (!bridge || started.current) return
    started.current = true
    probeServerLiveness().then(liveness => {
      // The probe can take long enough for a download to have been opened meanwhile.
      if (liveness === 'up' || currentPath.current.startsWith('/downloads')) return
      navigate('/downloads', { replace: true })
    }).catch(() => undefined)
  }, [bridge, navigate])

  return (
    <>
      <DownloadsRuntime />
      <Outlet />
    </>
  )
}
