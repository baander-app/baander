import styled from 'styled-components'
import { BrowserPushSetting } from '@/features/notification/components/BrowserPushSetting'
import { MessageKinds } from '@/features/notification/components/MessageKinds'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { useSectionOfAddress } from '../hooks/use-section-of-address'
import { NOTIFICATIONS_SECTION } from '../settings-routes'

const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const SectionTitle = styled.h2`
  ${textRole('label')}
  color: var(--color-muted-foreground);
  scroll-margin-top: 0.5rem;

  /* The address sets the focus here for a screen reader; nothing can be pressed. */
  &:focus { outline: none; }
`

/** Which messages a member gets, and where. */
export function MessagesSection() {
  const { t } = useTranslation()
  const heading = useSectionOfAddress(NOTIFICATIONS_SECTION)

  return (
    <Section>
      <SectionTitle ref={heading} id={NOTIFICATIONS_SECTION} tabIndex={-1}>{t('settings.notifications.section')}</SectionTitle>
      <BrowserPushSetting />
      <MessageKinds />
    </Section>
  )
}
