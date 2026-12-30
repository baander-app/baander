import { ChevronLeft } from 'lucide-react'
import { useLocation, useNavigate } from 'react-router-dom'
import { Button } from '@/shared/components/ui/button'

/** Leads to the page before, or to `home` from the first page of a visit, which has none before it. */
export function BackButton({ home }: { home: string }) {
  const { key } = useLocation()
  const navigate = useNavigate()

  return (
    <Button
      type="button"
      variant="ghost"
      size="icon"
      aria-label="Back"
      onClick={() => key === 'default' ? navigate(home) : navigate(-1)}
    >
      <ChevronLeft size={16} aria-hidden="true" />
    </Button>
  )
}
