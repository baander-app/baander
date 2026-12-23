import type { ReactNode } from 'react'
import styled from 'styled-components'
import { TitleBar } from '@/features/layout/components/TitleBar'

const Frame = styled.div`
  display: flex;
  flex-direction: column;
  min-height: 100vh;

  & > :last-child {
    flex: 1;
  }
`

/** The desktop window around the download pages, which open without the app shell and its title bar. */
export function DownloadsFrame({ children }: { children: ReactNode }) {
  return (
    <Frame>
      <TitleBar />
      {children}
    </Frame>
  )
}
