import styled, { css } from 'styled-components'
import { Card, CardContent } from '@/shared/components/ui/card'
import { noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import type { Library } from '../api/library-api'
import { formatRelativeTime } from '@/shared/utils/format-relative-time'

interface LibraryCardProps {
  library: Library
  isScanning: boolean
  onEdit: (library: Library) => void
  onDelete: (library: Library) => void
  onScan: (library: Library) => void
  onViewDetail: (library: Library) => void
}

const ScanStatusStyles = {
  scanning: css`
    background-color: var(--color-secondary);
    color: var(--color-info);
  `,
  completed: css`
    background-color: var(--color-secondary);
    color: var(--color-success);
  `,
  failed: css`
    background-color: var(--color-secondary);
    color: var(--color-destructive);
  `,
}

const Badge = styled.span<{ $variant?: string }>`
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  border-radius: 9999px;
  padding: 0.125rem 0.5rem;
  ${textRole('caption', { dense: true })}
  font-weight: 500;

  ${(p) => {
    const variant = p.$variant ?? 'default'
    if (variant in ScanStatusStyles) return ScanStatusStyles[variant as keyof typeof ScanStatusStyles]
    return css`
      background-color: var(--color-muted);
      color: var(--color-muted-foreground);
    `
  }}
`

const SpinIcon = styled.svg`
  height: 0.75rem;
  width: 0.75rem;
  animation: spin 1s linear infinite;

  @keyframes spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
  }
`

const TypeBadgeWrapper = styled.span`
  flex-shrink: 0;
  border-radius: 9999px;
  background-color: var(--color-secondary);
  padding: 0.125rem 0.5rem;
  ${textRole('label', { dense: true })}
  color: var(--color-muted-foreground);
`

const HeaderRow = styled.div`
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.5rem;
`

const InfoArea = styled.div`
  ${noTextSelection}
  min-width: 0;
  flex: 1;
  cursor: pointer;
`

const NameRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const LibraryName = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;

  &:hover {
    text-decoration: underline;
  }
`

const PathText = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const MetaRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const SlugText = styled.span`
  ${textRole('mono-sm')}
`

const ActionsRow = styled.div`
  display: flex;
  gap: 0.5rem;
`

const ActionButton = styled.button<{ $variant?: 'primary' | 'secondary' | 'destructive' }>`
  border-radius: var(--radius-md);
  padding: 0.375rem 0.75rem;
  ${textRole('body-sm')}
  font-weight: 500;
  transition: background-color 0.15s, opacity 0.15s;
  border: none;
  cursor: pointer;

  ${(p) => {
    switch (p.$variant) {
      case 'primary':
        return css`
          background-color: color-mix(in srgb, var(--color-highlight) 10%, transparent);
          color: var(--color-accent-text);
          &:hover { background-color: color-mix(in srgb, var(--color-highlight) 20%, transparent); }
        `
      case 'destructive':
        return css`
          background-color: transparent;
          color: var(--color-destructive);
          &:hover { background-color: var(--color-secondary); }
        `
      default:
        return css`
          background-color: var(--color-secondary);
          color: inherit;
          &:hover { background-color: var(--color-secondary); opacity: 0.8; }
        `
    }
  }}

  &:disabled {
    opacity: 0.5;
  }
`

function ScanStatusBadge({ status }: { status: string | null }) {
  if (!status) return null
  const labels: Record<string, string> = {
    scanning: 'Scanning',
    completed: 'Completed',
    failed: 'Failed',
  }
  return (
    <Badge $variant={status}>
      {status === 'scanning' && (
        <SpinIcon viewBox="0 0 24 24" fill="none">
          <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" style={{ opacity: 0.25 }} />
          <path d="M4 12a8 8 0 018-8" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
        </SpinIcon>
      )}
      {labels[status] ?? status}
    </Badge>
  )
}

function TypeBadge({ type }: { type: string }) {
  return (
    <TypeBadgeWrapper>
      {type.replace('_', ' ')}
    </TypeBadgeWrapper>
  )
}

export function LibraryCard({ library, isScanning, onEdit, onDelete, onScan, onViewDetail }: LibraryCardProps) {
  return (
    <Card size="sm">
      <CardContent style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
        <HeaderRow>
          <InfoArea onClick={() => onViewDetail(library)}>
            <NameRow>
              <LibraryName textRole="body" text={library.name} element="p" />
              <ScanStatusBadge status={library.scanStatus} />
            </NameRow>
            <PathText textRole="mono-sm" text={library.path ?? ''} element="p" />
          </InfoArea>
          <TypeBadge type={library.type} />
        </HeaderRow>

        <MetaRow>
          <span>Last scan: {library.lastScan ? formatRelativeTime(library.lastScan) : 'Never'}</span>
          <SlugText>/{library.slug}</SlugText>
        </MetaRow>

        <ActionsRow>
          <ActionButton $variant="primary" onClick={() => onScan(library)} disabled={isScanning}>
            {isScanning ? 'Scanning...' : 'Scan'}
          </ActionButton>
          <ActionButton onClick={() => onViewDetail(library)}>
            Detail
          </ActionButton>
          <ActionButton onClick={() => onEdit(library)}>
            Edit
          </ActionButton>
          <ActionButton $variant="destructive" onClick={() => onDelete(library)}>
            Delete
          </ActionButton>
        </ActionsRow>
      </CardContent>
    </Card>
  )
}
