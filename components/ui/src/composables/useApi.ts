import { ref, shallowRef, watchEffect } from 'vue'
import { api } from '@/api/client'
import { i18n } from '@/i18n'
import type { Problem } from '@/api/types'
import type { ApprovalAssertion, ApprovalTarget } from '@/api/gate'

export { api }

export class ApiError extends Error {
  constructor(readonly problem: Problem) {
    super(problem.title)
  }
}

interface Result<T> { data?: T; error?: unknown; response: Response }

/** Plan-and-confirm call: `false` returns the Plan, `true` starts the Job. */
export type ConfirmRequest = (confirm: boolean, approval?: ApprovalAssertion, approvals?: ApprovalAssertion[]) => Promise<Result<unknown>>

/** Second signature (N5): for plans with the step `plan.second_signature` the dialog obtains this assertion before confirming. */
export interface ApprovalSpec { op: string; target: ApprovalTarget; /** several cells (project, subscription): one signature each; resolved when confirming */ targets?: () => Promise<ApprovalTarget[]> }

/** Returns the response body or throws ApiError / network error. */
export async function unwrap<T>(request: Promise<Result<T>>): Promise<T> {
  const { data, error, response } = await request
  if (error !== undefined || !response.ok) {
    const p = error as Partial<Problem> | undefined
    throw new ApiError({
      type: 'about:blank',
      status: response.status,
      title: p?.title ?? response.statusText,
      code: p?.code ?? 'error.unknown',
      params: p?.params,
    })
  }
  return data as T
}

/** True when the server answers 501: the feature exists in the contract but is not available yet. */
export const isNotImplemented = (e: unknown): boolean => e instanceof ApiError && e.problem.status === 501

/** The one shared "Bald verfügbar" text; `LoadState` shows it as a calm state instead of an error. */
export const soonMessage = (): string => i18n.global.t('soon.text')

/** Translated message: t(code, params), falling back to the server's title. A 501 is always the shared "soon" text. */
export function errorMessage(e: unknown): string {
  const { t, te } = i18n.global
  if (isNotImplemented(e)) return soonMessage()
  if (e instanceof ApiError) {
    const p = e.problem.params ?? {}
    // Validation errors name the field: say which one instead of a generic "input not valid"
    if (e.problem.code === 'validation.failed' && typeof p.field === 'string') {
      const field = te(`field.${p.field}`) ? t(`field.${p.field}`) : p.field
      return t('validation.failed_field', { field })
    }
    // A code with a status (`environment.not_ready` + `status: pending_deletion`) gets the text that says what is going on and what to do next
    if (typeof p.status === 'string' && te(`${e.problem.code}_${p.status}`)) return t(`${e.problem.code}_${p.status}`, p)
    return te(e.problem.code) ? t(e.problem.code, p) : e.problem.title
  }
  return t('error.network')
}

/** Runs `fn` now and whenever reactive values read before its first await change. */
export function useLoad<T>(fn: () => Promise<T>) {
  const data = shallowRef<T>()
  const error = ref('')
  const loading = ref(true)

  async function reload() {
    try {
      data.value = await fn()
      error.value = ''
    } catch (e) {
      error.value = errorMessage(e)
    } finally {
      loading.value = false
    }
  }
  watchEffect(reload)
  return { data, error, loading, reload }
}

/** Query object for filters the typed client does not list per endpoint; the server validates it. */
export const query = (p: object) => p as never
