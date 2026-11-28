/**
 * The reason an operator gave in a destructive plan dialog (deletion policy, `settings.deletion.requireReason`). The confirming request of every
 * delete, reset and purge carries it as `reason`: instead of threading one more parameter through every dialog, the HTTP client adds it to the
 * JSON body of the call that confirms (`confirm: true`) while the dialog executes. A body that has its own `reason` (purge now) is left alone.
 */
let pending: string | null = null

/** Runs `fn` with `reason` added to every confirming request made meanwhile. */
export async function withReason<T>(reason: string, fn: () => Promise<T>): Promise<T> {
  const before = pending
  pending = reason.trim() === '' ? null : reason.trim()
  try {
    return await fn()
  } finally {
    pending = before
  }
}

/** The request with the reason in its body when one is pending and the request confirms something; else the request itself. */
export async function addReason(request: Request): Promise<Request> {
  if (pending === null || !['POST', 'DELETE', 'PUT', 'PATCH'].includes(request.method)) return request
  try {
    const body = (await request.clone().json()) as Record<string, unknown>
    if (body && typeof body === 'object' && !Array.isArray(body) && body.confirm === true && body.reason === undefined) {
      const headers = new Headers(request.headers)
      headers.delete('content-length')
      return new Request(request, { body: JSON.stringify({ ...body, reason: pending }), headers })
    }
  } catch { /* no JSON body: nothing to add */ }
  return request
}
