import type { ContextType } from '@/navContext'

/** Starter questions above the input, by the page the person is on (i18n keys `assistant.sugg.*`; clicking one sends it). */
export function suggestionKeys(type: ContextType | null | undefined): string[] {
  switch (type) {
    case 'service': return ['service_slow', 'service_errors', 'service_logs']
    case 'project': return ['project_what', 'project_attention']
    case 'environment': return ['environment_what', 'project_attention']
    case 'domain': return ['domain_ok']
    case 'subscription': return ['subscription_what', 'global_count']
    default: return ['global_count', 'global_attention', 'global_can']
  }
}

/**
 * What the assistant really can do, as wired in the backend (`Assistant.php`, `ContextBuilder.php`). Nothing here is a tool the model calls:
 * the server reads the data first (as the person, with the person's rights) and puts it into the question. `needs` says which page or mention
 * provides the data, so the list never promises more than what is loaded.
 */
export interface AssistantAbility { id: string; needs: 'always' | 'service' | 'mention' | 'plan' }
export const ABILITIES: readonly AssistantAbility[] = [
  { id: 'overview', needs: 'always' },
  { id: 'mention', needs: 'mention' },
  { id: 'docs', needs: 'always' },
  { id: 'status', needs: 'service' },
  { id: 'logs', needs: 'service' },
  { id: 'plan', needs: 'plan' },
]
/** What the assistant can NOT do (listed as such, so nobody expects it). */
export const LIMITS: readonly string[] = ['no_actions', 'no_metrics', 'no_other']
