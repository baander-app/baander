import { Check } from 'lucide-react'
import { CardLine } from '@/shared/components/media-cards'

export function FinishedMark() {
  return (
    <CardLine>
      <Check size={14} aria-hidden="true" />
      Finished
    </CardLine>
  )
}
