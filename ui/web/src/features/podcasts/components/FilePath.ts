import styled from 'styled-components'
import { textRole } from '@/shared/theme'

/** Where a show or an episode lies below the folder of its library. */
export const FilePath = styled.p`
  ${textRole('mono-sm')}
  margin: 0;
  overflow-wrap: anywhere;
`
