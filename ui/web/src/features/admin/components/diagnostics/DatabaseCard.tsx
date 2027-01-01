import { KVRow } from '@/shared/components/kv-row'
import { useInterfaceLanguage } from '@/shared/i18n'
import type { DatabaseStats } from '../../api/server-stats-api'
import { formatDateTime } from '@/shared/utils/format-date-time'
import { DiagnosticsCard } from './DiagnosticsCard'

interface DatabaseCardProps {
  database: DatabaseStats
}

export function DatabaseCard({ database }: DatabaseCardProps) {
  const language = useInterfaceLanguage()

  if (!database.connected) {
    return (
      <DiagnosticsCard title="Database">
        <KVRow label="Status" value="Disconnected" muted />
        <KVRow label="Error" value={database.error} />
      </DiagnosticsCard>
    )
  }

  const { deadlocks, transactions, stats_reset: reset } = database

  return (
    <DiagnosticsCard title="Database">
      <KVRow label="Deadlocks" value={deadlocks.toLocaleString(language)} />
      <KVRow label="Transactions" value={transactions.toLocaleString(language)} />
      <KVRow
        label="Counting since"
        value={reset === null ? 'No reset recorded' : formatDateTime(reset, language)}
        muted={reset === null}
      />
    </DiagnosticsCard>
  )
}
