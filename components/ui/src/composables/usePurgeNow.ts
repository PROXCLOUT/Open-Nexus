import { api, unwrap, type ApprovalSpec, type ConfirmRequest } from './useApi'
import type { ApprovalTarget } from '@/api/gate'

/** "Endgültig löschen" (capability `system.purge`): what is purged, how the person confirms it and which signatures nexusd wants. */
export type PurgeKind = 'environment' | 'project' | 'subscription' | 'mailDomain' | 'mailbox'

export interface PurgeNowSpec {
  kind: PurgeKind
  id: string
  /** shown in the title and typed again by the person (mail domain: the domain, mailbox: the address) */
  name: string
  /** mailbox only */
  mailDomainId?: string
  onDone?: () => void
}

interface Reasoned { reason: string; confirmName: string }

/** The plan-and-confirm call of the operation of this kind (additive operations `purge*Now`). */
export function purgeNowRequest(spec: PurgeNowSpec, extra: Reasoned): ConfirmRequest {
  return (confirm, approval, approvals) => {
    const body = { confirm, ...(extra.reason ? { reason: extra.reason } : {}), confirmName: extra.confirmName, ...(approval ? { approval } : {}), ...(approvals ? { approvals } : {}) }
    switch (spec.kind) {
      case 'environment': return api.POST('/environments/{environmentId}/purge-now', { params: { path: { environmentId: spec.id } }, body })
      case 'project': return api.POST('/projects/{projectId}/purge-now', { params: { path: { projectId: spec.id } }, body })
      case 'subscription': return api.POST('/subscriptions/{subscriptionId}/purge-now', { params: { path: { subscriptionId: spec.id } }, body })
      case 'mailDomain': return api.POST('/mail/domains/{mailDomainId}/purge-now', { params: { path: { mailDomainId: spec.id } }, body })
      case 'mailbox': return api.POST('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/purge-now', { params: { path: { mailDomainId: spec.mailDomainId ?? '', mailboxId: spec.id } }, body })
    }
  }
}

/** Environments (= cells) of a project, each needs its own signature. */
async function cellsOfProject(projectId: string): Promise<ApprovalTarget[]> {
  const list = await unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId } } }))
  return list.items.map((e) => ({ type: 'environment' as const, id: e.id }))
}

/** Second signature: always over the own operation (`cell.purge_now`, `mail.purge_now`), never the one of the normal purge. */
export function purgeNowApproval(spec: PurgeNowSpec): ApprovalSpec {
  switch (spec.kind) {
    case 'environment': return { op: 'cell.purge_now', target: { type: 'environment', id: spec.id } }
    case 'project': return { op: 'cell.purge_now', target: { type: 'project', id: spec.id }, targets: () => cellsOfProject(spec.id) }
    case 'subscription': return {
      op: 'cell.purge_now',
      target: { type: 'subscription', id: spec.id },
      targets: async () => {
        const projects = await unwrap(api.GET('/subscriptions/{subscriptionId}/projects', { params: { path: { subscriptionId: spec.id } } }))
        return (await Promise.all(projects.items.map((p) => cellsOfProject(p.id)))).flat()
      },
    }
    case 'mailDomain': return { op: 'mail.purge_now', target: { type: 'mailDomain', id: spec.id } }
    case 'mailbox': return { op: 'mail.purge_now', target: { type: 'mailbox', id: spec.id } }
  }
}
