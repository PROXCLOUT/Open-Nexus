/** Break-glass system terminal (ADR-0027): the rules the dialog applies before anything is sent (the server and nexusd check them again). */

export const SHELL_DURATIONS = [5, 15, 30, 60] as const
export const SHELL_REASON_MIN = 10
export const SHELL_REASON_MAX = 500

export interface ShellForm { nodeId: string; reason: string; durationMinutes: number }

/** Reason: 10-500 characters, no control characters (a line break would split the audit line). */
export function reasonProblem(reason: string): 'short' | 'long' | 'control' | null {
  const r = reason.trim()
  if ([...r].length < SHELL_REASON_MIN) return 'short'
  if ([...r].length > SHELL_REASON_MAX) return 'long'
  // eslint-disable-next-line no-control-regex
  return /[\u0000-\u001f\u007f]/.test(r) ? 'control' : null
}

export function formValid(f: ShellForm): boolean {
  return f.nodeId !== '' && reasonProblem(f.reason) === null && (SHELL_DURATIONS as readonly number[]).includes(f.durationMinutes)
}

/** The request body: the reason is trimmed; the approval is added by the caller after the person signed. */
export function sessionBody(f: ShellForm, cols: number, rows: number): { reason: string; durationMinutes: number; cols: number; rows: number } {
  return { reason: f.reason.trim(), durationMinutes: f.durationMinutes, cols: Math.min(500, Math.max(20, cols)), rows: Math.min(200, Math.max(5, rows)) }
}

/** "HH:MM" of the hard end in the local time of the browser (shown in the red banner). */
export function endTime(endsAt: string): string {
  const d = new Date(endsAt)
  return Number.isNaN(d.getTime()) ? '--:--' : `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

/** Seconds until the end, never negative. */
export function secondsLeft(endsAt: string, now = Date.now()): number {
  const t = Date.parse(endsAt)
  return Number.isNaN(t) ? 0 : Math.max(0, Math.floor((t - now) / 1000))
}

/** A cell terminal as root needs a reason of at least 3 characters (server rule `terminal` with `asRoot`). */
export function rootReasonValid(reason: string): boolean {
  return reason.trim().length >= 3 && reason.trim().length <= 500
}

/** Problem codes of `createSystemShellSession` that have their own, calm explanation. */
export const SHELL_PROBLEMS = ['hostshell.disabled', 'hostshell.busy', 'approval.required', 'approval.invalid', 'approval.no_approver', 'approval.node_unknown'] as const
export function problemKey(code: string | undefined): string | null {
  return code && (SHELL_PROBLEMS as readonly string[]).includes(code) ? `sysshell.problem.${code.replace('.', '_')}` : null
}
