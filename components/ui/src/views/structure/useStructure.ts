import { api, query, unwrap } from '@/composables/useApi'
import type { S } from '@/api/types'

/** Subscription > Projekt > Umgebung > Service as one tree (the structure every page of the hosting follows). */
export interface ServiceNode { id: string; name: string; kind: S['Service']['kind']; status: S['Service']['status'] }
export interface EnvironmentNode { id: string; name: string; kind: S['Environment']['kind']; status: S['Environment']['status']; services: ServiceNode[] }
export interface ProjectNode { id: string; name: string; environments: EnvironmentNode[] }

/** Loads the tree of one subscription: at most 100 projects, 100 environments per project, 100 services per environment. */
export async function loadStructure(subscriptionId: string): Promise<ProjectNode[]> {
  const projects = (await unwrap(api.GET('/projects', { params: { query: query({ subscriptionId, perPage: 100, sort: 'name' }) } }))).items
  return Promise.all(projects.map(async (p) => {
    const envs = (await unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: p.id }, query: query({ perPage: 100 }) } }))).items
    const environments = await Promise.all(envs.map(async (e) => {
      let services: ServiceNode[] = []
      try {
        services = (await unwrap(api.GET('/services', { params: { query: query({ environmentId: e.id, perPage: 100, sort: 'name' }) } }))).items.map((s) => ({ id: s.id, name: s.name, kind: s.kind, status: s.status }))
      } catch { /* no right to see services: the environment stays without children */ }
      return { id: e.id, name: e.name, kind: e.kind, status: e.status, services }
    }))
    return { id: p.id, name: p.name, environments }
  }))
}
