/** Whether this browser can show push messages, here or in the app on the Home Screen alone. */
export type PushSupport = 'supported' | 'needs-home-screen' | 'unsupported'

export function pushSupport(): PushSupport {
  if (!window.isSecureContext) return 'unsupported'
  if ('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window) return 'supported'

  // Browsers on an iPhone or iPad alone have `standalone`. It is false outside an app on the Home Screen.
  return Reflect.get(navigator, 'standalone') === false ? 'needs-home-screen' : 'unsupported'
}
