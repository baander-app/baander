import { useTranslation } from '@/shared/i18n'
import { AuthPageLayout } from '../components/AuthPageLayout'
import { GuestSetupForm } from '../components/GuestSetupForm'
import { useFragmentToken } from '../hooks/use-fragment-token'

/**
 * Opened from the one-time setup link a super admin sends a friend. The token arrives in the URL
 * fragment; the page keeps it in memory and removes it from the address bar and history entry.
 * Opening the page spends nothing, so a chat app's link preview leaves the link working.
 */
export function GuestSetupPage() {
  const { t } = useTranslation()
  const token = useFragmentToken()

  return (
    <AuthPageLayout title={t('auth.guestSetup.title')}>
      <GuestSetupForm token={token} />
    </AuthPageLayout>
  )
}
