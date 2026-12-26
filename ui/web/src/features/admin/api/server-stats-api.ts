import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

/** Memory figures in MB. */
export interface MemoryStats {
  usage: number
  peak: number
  real: number
  real_peak: number
}

export interface ProcessStats {
  pid: number
  uid: number
  gid: number
  user: string
  /** Seconds since the worker started. */
  uptime: number
}

export interface WorkerCoroutineCounts {
  coroutine_num: number | null
  coroutine_peak_num: number | null
}

export interface ConnectionPoolStats {
  /** Process-local identity; compare with the owning worker PID. */
  id: number
  active: number
  free: number
  limit: number
}

/** One HTTP worker's answer to the diagnostics fan-out. */
export interface WorkerSnapshot {
  worker_id: number
  memory: MemoryStats
  process: ProcessStats
  swoole: Record<string, unknown> | null
  coroutines: WorkerCoroutineCounts
  pools: ConnectionPoolStats[]
}

export interface WorkerError {
  worker_id: number
  error: string
}

export interface RedisStats {
  connected: boolean
  ping?: boolean
  db_size?: number
  connected_clients?: number
  used_memory?: number
  maxmemory?: number
  error?: string
}

/** PostgreSQL's own counters for the application's database. */
export type DatabaseStats =
  | { connected: false; error: string }
  | {
      connected: true
      deadlocks: number
      /** Commits and rollbacks. */
      transactions: number
      /** Null when PostgreSQL has recorded no reset. */
      stats_reset: string | null
    }

export interface ServerStats {
  /** One snapshot per HTTP worker that answered, sorted by worker ID. */
  workers: WorkerSnapshot[]
  /** Workers that did not answer in time. */
  missing_workers: number[]
  worker_errors: WorkerError[]
  redis: RedisStats
  database: DatabaseStats
}

export async function getServerStats(signal?: AbortSignal): Promise<ServerStats> {
  const { data } = await AXIOS_INSTANCE.get<{ data: ServerStats }>('/api/debug/stats', { signal })
  return data.data
}
