import { useState } from 'react'
import styled from 'styled-components'
import { Switch } from '@/shared/components/ui/switch'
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
  const set = useSetShowMessages(publicId)
  // Rendered before the next press. The mutation reports its `variables` a task later, so a quick second press would
  // turn the old state once more.
  const [wanted, setWanted] = useState<boolean | null>(null)

  function change(notify: boolean) {
    setWanted(notify)
    set.mutate(notify, { onSettled: () => setWanted(null) })
  }

  return (
    <Choice>
      Tell me about new episodes
      <Switch checked={wanted ?? choice.notify} onCheckedChange={change} />
    </Choice>
  )
}
