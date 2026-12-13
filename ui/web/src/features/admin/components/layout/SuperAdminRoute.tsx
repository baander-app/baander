import { Navigate, Outlet } from 'react-router-dom'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'

/** Admin pages only super admins may open; an ordinary administrator lands on the admin overview. */
export function SuperAdminRoute() {
  const { isSuperAdmin } = useAdminCheck()

  if (!isSuperAdmin) {
    return <Navigate to="/admin" replace />
  }

  return <Outlet />
}
