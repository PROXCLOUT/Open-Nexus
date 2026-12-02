/** A row of the people list of a customer or the team of a subscription. */
export interface PersonRow { userId: string; email: string; name: string | null; role: string; status: 'active' | 'invited' | 'disabled'; createdAt: string }

/** Deactivating and reactivating applies to people who have signed up; an open invitation is only withdrawn (removed). */
export const canToggle = (row: Pick<PersonRow, 'status'>): boolean => row.status !== 'invited'

/** A row of the operator team (`Operator`): the part the protection rules need. */
export interface OperatorRow { id: string; status: 'active' | 'invited' | 'disabled'; role: { id: string } }

/**
 * Why an operator can be neither deactivated nor removed (the server decides too, `operator.self` / `operator.last_administrator`):
 * oneself, or the last active administrator. `null` = allowed.
 */
export function operatorGuard(row: OperatorRow, meId: string | undefined, all: OperatorRow[]): 'self' | 'last_admin' | null {
  if (row.id === meId) return 'self'
  const isActiveAdmin = (o: OperatorRow) => o.status === 'active' && o.role.id === 'administrator'
  return isActiveAdmin(row) && all.filter(isActiveAdmin).length <= 1 ? 'last_admin' : null
}

/**
 * Splits a bulk selection into the operators the action may run on and the protected ones. The action is simulated one row after the other,
 * so a selection of every administrator never takes the last one.
 */
export function planOperatorBulk<R extends OperatorRow>(picked: R[], all: R[], meId: string | undefined, action: 'disabled' | 'remove'): { run: R[]; skipped: R[] } {
  let state: OperatorRow[] = all.map((o) => ({ ...o }))
  const run: R[] = []
  const skipped: R[] = []
  for (const row of picked) {
    if ((row.status === 'invited' && action === 'disabled') || operatorGuard(row, meId, state) !== null) { skipped.push(row); continue }
    run.push(row)
    state = action === 'remove' ? state.filter((o) => o.id !== row.id) : state.map((o) => (o.id === row.id ? { ...o, status: 'disabled' } : o))
  }
  return { run, skipped }
}
