/** What the member allows this site. `default` also stands for a browser without notifications. */
export function currentPermission(): NotificationPermission {
  return 'Notification' in window ? Notification.permission : 'default'
}

/** Calls back when the member may have changed the permission in the browser itself. */
export function subscribeToPermission(listener: () => void): () => void {
  let status: PermissionStatus | undefined
  let isOver = false
  navigator.permissions?.query({ name: 'notifications' }).then(answer => {
    if (isOver) return
    status = answer
    status.addEventListener('change', listener)
  }, () => {
    // A browser that does not watch the permission still tells it when the page is seen again.
  })
  document.addEventListener('visibilitychange', listener)

  return () => {
    isOver = true
    status?.removeEventListener('change', listener)
    document.removeEventListener('visibilitychange', listener)
  }
}
