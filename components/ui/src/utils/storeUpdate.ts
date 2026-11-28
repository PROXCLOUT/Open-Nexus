/** Logic of the update of a service from a Store template (ADR-0018, addendum Updates): what to offer, what to ask for, what to send. */

export interface UpdateInfo {
  updateAvailable: boolean
  blocked?: string | null
  replacedBy?: { id: string; name: string } | null
  lastFailure?: { backupId?: string | null; jobId?: string; toVersion?: string } | null
}

export interface AskField { key: string; required: boolean; stored: boolean }

/** `update`: in place; `reinstall`: the stack changed or there is no update script, the new version goes next to the old service; `none`: nothing to offer (up to date, or a successor runs already). */
export function updateAction(info: UpdateInfo | null | undefined): 'update' | 'reinstall' | 'none' {
  if (!info || !info.updateAvailable || info.replacedBy) return 'none'
  return info.blocked ? 'reinstall' : 'update'
}

/** Whether the card has anything to say at all (an update, the failure of the last one, or a successor). */
export function showCard(info: UpdateInfo | null | undefined): boolean {
  return !!info && (updateAction(info) !== 'none' || !!info.lastFailure || !!info.replacedBy)
}

/** Only what was typed: an empty field means "use the stored value", it is never sent. */
export function typedInputs(inputs: Record<string, string | undefined>): Record<string, string> {
  return Object.fromEntries(Object.entries(inputs).filter((e): e is [string, string] => typeof e[1] === 'string' && e[1].trim() !== ''))
}

/** Required fields filled, and the growth of rights consented to; a blocked plan cannot be confirmed at all. */
export function canConfirmUpdate(ask: AskField[], inputs: Record<string, string | undefined>, added: string[], consent: boolean, blocked: boolean): boolean {
  if (blocked) return false
  if (added.length > 0 && !consent) return false
  return ask.every((f) => !f.required || (inputs[f.key] ?? '').trim() !== '')
}

/** Body of `POST /services/{id}/store-update`. Secrets typed here are for this call only. */
export function updateBody(confirm: boolean, inputs: Record<string, string | undefined>, consent: boolean, added?: { permissions?: string[]; egress?: string[] } | null) {
  return {
    confirm, inputs: typedInputs(inputs),
    ...(consent ? { acceptPermissions: added?.permissions ?? [], acceptEgress: added?.egress ?? [] } : {}),
  }
}

export type OverviewTone = 'ok' | 'warn' | 'danger' | 'info'

/** The state column of the operator overview: which of the ways applies to a service. */
export function overviewState(row: UpdateInfo): { tone: OverviewTone; key: string; name?: string } {
  if (row.replacedBy) return { tone: 'info', key: 'storeupdate.overview.state_replaced', name: row.replacedBy.name }
  if (row.lastFailure) return { tone: 'danger', key: 'storeupdate.overview.state_failed' }
  if (row.blocked === 'stack_changed') return { tone: 'warn', key: 'storeupdate.overview.state_stack' }
  if (row.blocked === 'no_update_script') return { tone: 'warn', key: 'storeupdate.overview.state_script' }
  return { tone: 'ok', key: 'storeupdate.overview.state_ready' }
}
