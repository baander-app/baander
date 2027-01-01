import { useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { useEndSubscription, useSubscriptions } from '../api/hooks'
import type { ShowDetail } from '../api/types'
import { PODCASTS_HOME } from '../lib/podcast-routes'

/** As wide as its entries: the button that opens it is narrower than any of them. */
const Entries = styled(DropdownMenuContent)`
  width: max-content;
`

/** The menu of a show from a feed, for a member who can end the subscription to it. */
export function ShowMenu({ show: { publicId, title, libraryPublicId } }: { show: ShowDetail }) {
  const navigate = useNavigate()
  const [isAsking, setIsAsking] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  const libraries = useSubscriptions().data?.data.libraries
  const library = libraries?.find(({ publicId: id }) => id === libraryPublicId)?.name ?? 'its library'
  const end = useEndSubscription(publicId, () => navigate(PODCASTS_HOME, { replace: true }))

  function confirm() {
    setIsAsking(false)
    end.mutate()
  }

  return (
    <>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button ref={button} type="button" variant="ghost">More</Button>
        </DropdownMenuTrigger>
        <Entries align="end">
          <DropdownMenuItem disabled={end.isPending} onSelect={() => setIsAsking(true)}>End subscription</DropdownMenuItem>
        </Entries>
      </DropdownMenu>
      <ConfirmDialog
        open={isAsking}
        variant="destructive"
        title={`End the subscription to ${title}?`}
        description={`The podcast goes for everybody who can open ${library}, with its episodes, their files and everybody's places in them.`}
        confirmLabel="End subscription"
        cancelLabel="Keep it"
        onConfirm={confirm}
        onCancel={() => setIsAsking(false)}
        restoreFocus={() => button.current?.focus()}
      />
    </>
  )
}
