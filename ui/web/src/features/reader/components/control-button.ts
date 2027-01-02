import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { iconControlOn, touchSize } from '@/shared/theme'

export const ControlButton = styled(Button)`
  position: relative;

  &[data-on='true'] { ${iconControlOn} }
  ${touchSize}
`
