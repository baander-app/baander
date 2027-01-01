import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { formatDateTime } from '@/shared/utils/format-date-time'

const Badge = styled.span<{ $bg: string; $text: string }>`
  display: inline-flex;
  align-items: center;
  border-radius: 0.25rem;
  padding: 0.125rem 0.375rem;
  ${textRole('caption', { dense: true })}
  font-weight: 500;
  background-color: ${({ $bg }) => $bg};
  color: ${({ $text }) => $text};
`

export function RoleBadge({ role }: { role: string }) {
  const variant = role === 'ROLE_SUPER_ADMIN'
    ? { bg: 'var(--color-muted)', text: 'var(--color-warning)' }
    : role === 'ROLE_ADMIN'
      ? { bg: 'var(--color-muted)', text: 'var(--color-info)' }
      : { bg: 'var(--color-secondary)', text: 'var(--color-muted-foreground)' }

  const label = role.replace('ROLE_', '')

  return (
    <Badge $bg={variant.bg} $text={variant.text}>
      {label}
    </Badge>
  )
}

/** Marks a guest account, with when it is disabled. */
export function GuestBadge({ expiresAt }: { expiresAt: string | null }) {
  const { t } = useTranslation()
  const language = useInterfaceLanguage()

  return (
    <Badge $bg="var(--color-muted)" $text="var(--color-foreground)">
      {expiresAt === null
        ? t('admin.users.guestNoExpiry')
        : t('admin.users.guestUntil', { date: formatDateTime(expiresAt, language) })}
    </Badge>
  )
}
