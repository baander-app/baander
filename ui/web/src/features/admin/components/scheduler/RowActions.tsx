import type { ScheduledJob } from '../../api/scheduler-admin-api'
import {
  usePauseScheduledJob,
  useResumeScheduledJob,
  useTriggerScheduledJob,
  useEnableScheduledJob,
  useDisableScheduledJob,
} from '../../hooks/use-scheduler-admin'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { MoreHorizontal } from 'lucide-react'

export function RowActions({
  job,
  onEdit,
  onDelete,
}: {
  job: ScheduledJob
  onEdit: () => void
  onDelete: () => void
}) {
  const pauseJob = usePauseScheduledJob()
  const resumeJob = useResumeScheduledJob()
  const enableJob = useEnableScheduledJob()
  const disableJob = useDisableScheduledJob()
  const triggerJob = useTriggerScheduledJob()

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="icon-xs" aria-label={`Actions for ${job.name}`}>
          <MoreHorizontal size={14} />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem onSelect={onEdit}>
          Edit
        </DropdownMenuItem>
        {job.status === 'active' && (
          <DropdownMenuItem onSelect={() => pauseJob.mutate(job.publicId)}>
            Pause
          </DropdownMenuItem>
        )}
        {job.status === 'paused' && (
          <DropdownMenuItem onSelect={() => resumeJob.mutate(job.publicId)}>
            Resume
          </DropdownMenuItem>
        )}
        {(job.status === 'active' || job.status === 'paused') && (
          <DropdownMenuItem onSelect={() => disableJob.mutate(job.publicId)}>
            Disable
          </DropdownMenuItem>
        )}
        {job.status === 'disabled' && (
          <DropdownMenuItem onSelect={() => enableJob.mutate(job.publicId)}>
            Enable
          </DropdownMenuItem>
        )}
        <DropdownMenuItem onSelect={() => triggerJob.mutate(job.publicId)}>
          Trigger Now
        </DropdownMenuItem>
        <DropdownMenuSeparator />
        <DropdownMenuItem variant="destructive" onSelect={onDelete}>
          Delete
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
