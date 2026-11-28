import type { S } from '@/api/types'

export type JobLogData = S['JobLog']
export type JobLogEntry = S['JobLogEntry']

/** "850 ms", "12.4 s", "3 min 05 s": the duration of a step (empty while it runs). */
export function formatDuration(ms: number | null | undefined): string {
  if (ms === null || ms === undefined) return ''
  if (ms < 1000) return `${ms} ms`
  if (ms < 60_000) return `${(ms / 1000).toFixed(1)} s`
  const s = Math.round(ms / 1000)
  return `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s`
}

/** Elapsed milliseconds of a running step. */
export function elapsedMs(entry: JobLogEntry, now: number): number {
  return Math.max(0, now - Date.parse(entry.startedAt))
}

/** True while the log can still change (a step runs, or the job has not ended). */
export function isLive(log: JobLogData): boolean {
  return log.status === 'queued' || log.status === 'running' || log.entries.some((e) => e.status === 'running')
}

/** The log as plain text for copy and download (same shape as `GET /jobs/{id}/log?format=text`). */
export function logToText(log: JobLogData): string {
  const out = [`Job ${log.jobId} - ${log.status}`, '='.repeat(60)]
  for (const e of log.entries) {
    const attempt = e.attempt > 1 ? ` (attempt ${e.attempt})` : ''
    const took = e.status === 'running' || e.durationMs == null ? '' : ` ${formatDuration(e.durationMs)}`
    out.push(`[${e.startedAt}] ${e.status.toUpperCase().padEnd(7)} ${e.step}${e.op ? ` (${e.op})` : ''}${took}${attempt}`)
    if (e.detail) out.push(`    ${e.detail}`)
    if (e.error) {
      const msg = e.error.message && e.error.message !== e.error.code ? ` - ${e.error.message}` : ''
      out.push(`    error: ${e.error.code}${e.error.httpStatus > 0 ? ` (HTTP ${e.error.httpStatus})` : ''}${msg}`)
    }
    if (e.run) {
      out.push(`    exit code ${e.run.exitCode}${e.run.timedOut ? ', timed out' : ''}${e.run.truncated ? ', output truncated' : ''}`)
      if (e.run.stdout) out.push('    --- stdout ---', e.run.stdout.trimEnd())
      if (e.run.stderr) out.push('    --- stderr ---', e.run.stderr.trimEnd())
    }
  }
  if (log.truncated) out.push('(log truncated: older entries were left out)')
  return out.join('\n') + '\n'
}
