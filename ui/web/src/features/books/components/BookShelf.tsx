import type { ReactNode } from 'react'
import { PageHeader, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'

interface BookShelfProps {
  id: string
  title: string
  all?: { label: string; route: string }
  children: ReactNode
}

export function BookShelf({ id, title, all, children }: BookShelfProps) {
  return (
    <Section aria-labelledby={id}>
      <PageHeader>
        <SectionTitle id={id}>{title}</SectionTitle>
        {all && <TextLink to={all.route}>{all.label}</TextLink>}
      </PageHeader>
      {children}
    </Section>
  )
}
