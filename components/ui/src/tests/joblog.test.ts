import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import JobLogView from '../components/ui/JobLogView.vue'
import { elapsedMs, formatDuration, isLive, logToText, type JobLogData } from '../components/ui/jobLog'

const T0 = '2026-11-28T10:00:00Z'
const failed: JobLogData = {
  jobId: 'J1', status: 'failed', truncated: false,
  entries: [
    { seq: 1, attempt: 1, step: 'backup', status: 'ok', op: null, detail: null, startedAt: T0, finishedAt: '2026-11-28T10:00:02Z', durationMs: 2100, error: null, run: null },
    { seq: 2, attempt: 1, step: 'stack_website', status: 'failed', op: 'workload.deploy', detail: 'php 8.3 · extensions intl', startedAt: '2026-11-28T10:00:03Z', finishedAt: '2026-11-28T10:00:03Z', durationMs: 0,
      error: { code: 'op.invalid', httpStatus: 400, message: 'no runtime.install here' }, run: null },
    { seq: 3, attempt: 1, step: 'script_install', status: 'failed', op: 'store.script.run', detail: null, startedAt: '2026-11-28T10:00:04Z', finishedAt: '2026-11-28T10:01:04Z', durationMs: 60000, error: null,
      run: { phase: 'install', exitCode: 1, stdout: 'cloning ...\nTOKEN=***', stderr: 'fatal: repository not found', truncated: true, timedOut: false, durationMs: 59000 } },
    { seq: 4, attempt: 2, step: 'cleanup', status: 'skipped', op: null, detail: null, startedAt: T0, finishedAt: T0, durationMs: 0, error: null, run: null },
  ],
}
const running: JobLogData = {
  jobId: 'J2', status: 'running', truncated: false,
  entries: [{ seq: 1, attempt: 1, step: 'script_install', status: 'running', op: 'store.script.run', detail: null, startedAt: T0, finishedAt: null, durationMs: null, error: null, run: null }],
}

async function render(log: JobLogData, now?: number) {
  const app = createSSRApp({ render: () => h(JobLogView, { log, now }) })
  app.use(i18n)
  return renderToString(app)
}

describe('job log', () => {
  beforeAll(async () => { await setLocale('de') })

  it('formats durations and elapsed time', () => {
    expect(formatDuration(850)).toBe('850 ms')
    expect(formatDuration(12_400)).toBe('12.4 s')
    expect(formatDuration(185_000)).toBe('3 min 05 s')
    expect(formatDuration(null)).toBe('')
    expect(elapsedMs(running.entries[0], Date.parse(T0) + 7000)).toBe(7000)
  })

  it('knows while a log is live', () => {
    expect(isLive(running)).toBe(true)
    expect(isLive(failed)).toBe(false)
    expect(isLive({ ...failed, status: 'queued' })).toBe(true)
  })

  it('shows every step with status, op, nexusd message and the script output as text', async () => {
    const html = await render(failed)
    expect(html).toContain('Sicherung (Schnappschuss)')
    expect(html).toContain('Stack: Website einrichten')
    expect(html).toContain('workload.deploy')
    expect(html).toContain('op.invalid')
    expect(html).toContain('HTTP 400')
    expect(html).toContain('no runtime.install here')
    expect(html).toContain('TOKEN=***')
    expect(html).toContain('fatal: repository not found')
    expect(html).toContain('Ausgabe gekürzt')
    expect(html).toContain('Versuch 2')
    expect(html).toContain('2.1 s')
    expect(html).toContain('1 min 00 s')
    expect(html).toContain('s-failed')
    expect(html).toContain('s-skipped')
  })

  it('shows "läuft …" with the elapsed time for a running step and marks the log as live', async () => {
    const html = await render(running, Date.parse(T0) + 12_000)
    expect(html).toContain('läuft … 12.0 s')
    expect(html).toContain('s-running')
    expect(html).toContain('läuft')
  })

  it('never renders log content as HTML', async () => {
    const evil: JobLogData = { ...running, entries: [{ ...running.entries[0], status: 'failed', error: { code: 'x', httpStatus: 0, message: '<img src=x onerror=alert(1)>' } }] }
    const html = await render(evil)
    expect(html).not.toContain('<img')
    expect(html).toContain('&lt;img')
  })

  it('builds the download text with steps, errors and output', () => {
    const text = logToText(failed)
    expect(text).toContain('Job J1 - failed')
    expect(text).toContain('FAILED  stack_website (workload.deploy) 0 ms')
    expect(text).toContain('error: op.invalid (HTTP 400) - no runtime.install here')
    expect(text).toContain('--- stdout ---\ncloning ...')
    expect(text).toContain('--- stderr ---\nfatal: repository not found')
    expect(text).toContain('(attempt 2)')
  })
})
