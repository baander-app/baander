import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import React from 'react';

const Header = styled.div`
  flex-wrap: wrap;
  gap: 1rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
`

const TitleGroup = styled.div`
  min-width: 0;
  overflow-wrap: anywhere;
`

const Title = styled.h1`
  ${textRole('title')}
`

const Subtitle = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

interface AdminPageHeaderProps {
  title: string
  subtitle?: string
  action?: React.ReactNode
}

export function AdminPageHeader({ title, subtitle, action }: AdminPageHeaderProps) {
  return (
    <Header>
      <TitleGroup>
        <Title>{title}</Title>
        {subtitle && <Subtitle>{subtitle}</Subtitle>}
      </TitleGroup>
      {action}
    </Header>
  )
}
