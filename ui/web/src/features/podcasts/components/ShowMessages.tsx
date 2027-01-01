import styled from 'styled-components'
import { Switch } from '@/shared/components/ui/switch'
import { usePressedChoice } from '@/shared/hooks/use-pressed-choice'
import { textRole } from '@/shared/theme'
import { useSetShowMessages } from '../api/hooks'
import type { ShowDetail } from '../api/types'

/** As high as the buttons beside it, and with their space at both ends. */
const Choice = styled.label`
  ${textRole('body-sm')}
  display: inline-flex;
  align-items: center;
  gap: var(--space-sm);
  min-height: 1.75rem;
  padding: 0 0.625rem;
  font-weight: 500;
  cursor: pointer;
  user-select: none;
`

/** Whether the member gets a message when the show has new episodes. */
export function ShowMessages({ show: { publicId, choice } }: { show: ShowDetail }) {
  const [isOn, press] = usePressedChoice(choice.notify, useSetShowMessages(publicId))

  return (
    <Choice>
      Tell me about new episodes
      <Switch checked={isOn} onCheckedChange={press} />
    </Choice>
  )
}
