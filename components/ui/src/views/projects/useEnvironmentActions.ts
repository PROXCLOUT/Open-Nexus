import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { useAuth } from '@/composables/useAuth'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import type { S } from '@/api/types'

type Env = S['Environment']

/** Actions on one environment (promote, compose check, delete, undelete, purge) plus the state of the dialogs they open. */
export function useEnvironmentActions(onChanged: () => void) {
  const { t } = useI18n()
  const { confirmPlan, openPurgeNow } = useDialogs()
  const { push } = useToasts()
  const { can } = useAuth()
  const promoting = ref<Env | null>(null)
  const checking = ref<Env | null>(null)
  const creating = ref(false)

  const purgeSpec = (e: Env): PurgeNowSpec => ({ kind: 'environment', id: e.id, name: e.name, onDone: onChanged })
  const path = (e: Env) => ({ path: { environmentId: e.id } })

  function remove(e: Env) {
    confirmPlan({
      title: t('environment.delete_title', { name: e.name }),
      request: (confirm) => api.DELETE('/environments/{environmentId}', { params: path(e), body: { confirm } }),
      onDone: () => { push(t('environment.deleted')); onChanged() },
      purgeNow: purgeSpec(e),
    })
  }
  /** "Jetzt endgültig löschen": immediately, skipping the retention period (operators with `system.purge`) */
  function purgeNow(e: Env) { openPurgeNow(purgeSpec(e)) }
  async function undelete(e: Env) {
    try {
      await unwrap(api.POST('/environments/{environmentId}/undelete', { params: path(e) }))
      push(t('environment.undeleted'))
      onChanged()
    } catch (err) { push(errorMessage(err), 'danger') }
  }
  // Within the grace period the normal purge is refused (grace_period_active); an administrator who may purge now gets the
  // purge-now flow instead (operator wish: "als admin will ich alles endgültig löschen können")
  function purge(e: Env) {
    if (e.purgeAfter && Date.parse(e.purgeAfter) > Date.now()) {
      if (can('system.purge')) return purgeNow(e)
      push(t('purge.grace_running', { date: new Date(e.purgeAfter).toLocaleString() }), 'danger')
      return
    }
    confirmPlan({
      title: t('environment.purge_title', { name: e.name }),
      request: (confirm, approval) => api.POST('/environments/{environmentId}/purge', { params: path(e), body: { confirm, ...(approval ? { approval } : {}) } }),
      // Irreversible: the plan carries `plan.second_signature`, so the dialog asks for a passkey signature (N5).
      approval: { op: 'cell.purge', target: { type: 'environment', id: e.id } },
      onDone: () => { push(t('environment.purged')); onChanged() },
    })
  }
  return { promoting, checking, creating, remove, undelete, purge, purgeNow }
}
