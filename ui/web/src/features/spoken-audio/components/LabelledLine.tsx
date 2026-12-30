import type { ReactNode } from 'react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'

const Line = styled.p`
  ${textRole('body-sm')}
`

/** A fact in words of the interface and of the library, such as "Read by" and a name. */
export function LabelledLine({ label, children }: { label: string; children: ReactNode }) {
  return <Line>{label} {children}</Line>
}
