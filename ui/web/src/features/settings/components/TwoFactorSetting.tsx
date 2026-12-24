import { useState } from 'react'
import styled from 'styled-components'
import { toast } from 'sonner'
import { readCurrentUser } from '@/features/auth/lib/current-user'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import {
  postTotpDisable,
  postTotpSetup,
  type PostTotpSetup200Data,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { StepUpDialog, type StepUpCredentials } from './StepUpDialog'
import { TwoFactorEnableDialog } from './TwoFactorEnableDialog'

const Container = styled.div`
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 1rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
`

const Heading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Subheading = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

/** Turns two-factor sign-in with an authenticator app on and off. */
export function TwoFactorSetting() {
  const { t } = useTranslation()
  const enabled = useAuthStore((s) => s.user?.totpEnabled === true)
  const updateUser = useAuthStore((s) => s.updateUser)
  const [confirming, setConfirming] = useState<'setUp' | 'turnOff' | null>(null)
  const [setup, setSetup] = useState<PostTotpSetup200Data | null>(null)

  const changed = async (totpEnabled: boolean) => {
    toast.success(t(totpEnabled ? 'auth.twoFactor.turnedOn' : 'auth.twoFactor.turnedOff'))
    try {
      await readCurrentUser()
    } catch {
      // The change succeeded whatever the read answered.
      updateUser({ totpEnabled })
    }
  }

  const startSetup = async (stepUp: StepUpCredentials) => {
    const answer = await postTotpSetup(stepUp)
    if (!answer.data) throw new Error('The two-factor setup answer carried no secret')
    setSetup(answer.data)

    return true
  }

  const turnOff = async (stepUp: StepUpCredentials) => {
    await postTotpDisable(stepUp)
    await changed(false)

    return true
  }

  return (
    <Container>
      <div>
        <Heading>{t('auth.twoFactor.title')}</Heading>
        <Subheading>{t(enabled ? 'auth.twoFactor.on' : 'auth.twoFactor.off')}</Subheading>
      </div>
      <Button size="sm" variant="outline" onClick={() => setConfirming(enabled ? 'turnOff' : 'setUp')}>
        {t(enabled ? 'auth.twoFactor.turnOff' : 'auth.twoFactor.setUp')}
      </Button>

      <StepUpDialog
        open={confirming === 'setUp'}
        onOpenChange={(open) => setConfirming(open ? 'setUp' : null)}
        title={t('auth.twoFactor.setUpTitle')}
        description={t('auth.twoFactor.setUpDescription')}
        submitLabel={t('auth.twoFactor.continue')}
        fallbackError={t('auth.twoFactor.setUpFailed')}
        onConfirm={startSetup}
      />
      <StepUpDialog
        open={confirming === 'turnOff'}
        onOpenChange={(open) => setConfirming(open ? 'turnOff' : null)}
        title={t('auth.twoFactor.turnOffTitle')}
        description={
          <>
            {t('auth.twoFactor.turnOffDescription')} {t('auth.stepUp.signsOutOtherSessions')}
          </>
        }
        submitLabel={t('auth.twoFactor.turnOff')}
        submitVariant="destructive"
        fallbackError={t('auth.twoFactor.turnOffFailed')}
        onConfirm={turnOff}
      />
      <TwoFactorEnableDialog
        setup={setup}
        onClose={() => setSetup(null)}
        onEnabled={() => changed(true)}
      />
    </Container>
  )
}
