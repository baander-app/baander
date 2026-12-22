import { useEffect, useRef } from 'react'
import { Outlet, useLocation, useNavigate } from 'react-router-dom'
import { probeServerLiveness } from '@/features/player/services/server-liveness'
import { getDownloadBridge } from '../services/download-bridge'

/**
 * In the desktop app, a start with no reachable server opens the downloads page so downloaded
 * titles stay reachable while signed out or offline. The browser never probes here.
 */
export function DesktopStartupRoute() {
  const bridge = getDownloadBridge()
  const navigate = useNavigate()
  const location = useLocation()
  const started = useRef(false)

  useEffect(() => {
    if (!bridge || started.current) return
    started.current = true
    const initialPath = location.pathname
    probeServerLiveness().then(liveness => {
      if (liveness === 'up') return
      if (initialPath.startsWith('/downloads')) return
      navigate('/downloads', { replace: true })
    }).catch(() => undefined)
  }, [bridge, location.pathname, navigate])

  return <Outlet />
}
