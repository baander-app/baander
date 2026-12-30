import { Check } from 'lucide-react'
import { CardLine } from '@/shared/components/media-cards'

export function ReadMark() {
  return (
    <CardLine>
      <Check size={14} aria-hidden="true" />
      Read
    </CardLine>
  )
}
