/** Operator terminal into an environment of a customer: a root session needs a reason of at least 3 characters (server rule `terminal` with `asRoot`). */
export function rootReasonValid(reason: string): boolean {
  return reason.trim().length >= 3 && reason.trim().length <= 500
}
