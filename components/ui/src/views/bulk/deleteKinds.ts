/** What a list can offer for "Auswahl löschen" (`POST /system/bulk-delete`): the kinds of item and the capability of the single delete action. */
export type DeleteKind = 'service' | 'environment' | 'project' | 'subscription' | 'customer'
export type DeleteMode = 'delete' | 'purge_now'

/** Capability of the single "delete" action per kind (the server checks it per item; the UI only offers what the person could hold). */
export const DELETE_CAPABILITY: Record<DeleteKind, string> = {
  service: 'service.manage',
  environment: 'project.manage',
  project: 'project.delete',
  subscription: 'subscription.delete',
  customer: 'customer.delete',
}

export const PURGE_CAPABILITY = 'system.purge'

export const canBulkDelete = (kind: DeleteKind, can: (...caps: string[]) => boolean) => can(DELETE_CAPABILITY[kind])
export const canBulkPurgeNow = (can: (...caps: string[]) => boolean) => can(PURGE_CAPABILITY)
