<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUpCircle, Power, PowerOff, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { useAuth } from '@/composables/useAuth'
import { waitForJob, type WpComponent, type WpInstall } from '@/utils/wordpress'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

/** Plugins or themes of the site: version, state, known vulnerabilities, update; plugins can be switched off ("deactivate first"). */
const props = defineProps<{ kind: 'plugin' | 'theme'; site: WpInstall; environmentId: string; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { simple } = useAuth()
const { push } = useToasts()
const { confirmPlan } = useDialogs()

const rows = computed<WpComponent[]>(() => (props.kind === 'plugin' ? props.site.plugins : props.site.themes) ?? [])
const busy = ref('')
const base = computed(() => ({ environmentId: props.environmentId, installId: props.site.id }))

function update(c: WpComponent) {
  confirmPlan({
    title: t('wordpress.update_one_title', { name: c.name, to: c.updateVersion ?? '' }),
    request: (confirm) => api.POST('/environments/{environmentId}/wordpress/{installId}/updates', {
      params: { path: base.value }, body: { ...(props.kind === 'plugin' ? { plugins: [c.slug] } : { themes: [c.slug] }), acknowledgeBreaking: c.updateBreaking, confirm } as never,
    }),
    onDone: () => { push(t('wordpress.update_done', { name: c.name })); emit('changed') },
  })
}
async function toggle(c: WpComponent) {
  busy.value = c.slug
  try {
    const job = await unwrap(api.PATCH('/environments/{environmentId}/wordpress/{installId}/plugins/{pluginSlug}', { params: { path: { ...base.value, pluginSlug: c.slug } }, body: { active: !c.active } }))
    const done = await waitForJob(() => unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.id } } })))
    push(done.status === 'succeeded' ? t(c.active ? 'wordpress.plugin_off_done' : 'wordpress.plugin_on_done', { name: c.name }) : t('wordpress.action_failed'), done.status === 'succeeded' ? 'ok' : 'danger')
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = '' }
}
const severity = (c: WpComponent) => (c.vulnerabilities?.some((v) => v.severity === 'critical' || v.severity === 'high') ? 'danger' : 'warn')
</script>

<template>
  <Card flush role="tabpanel">
    <EmptyState v-if="rows.length === 0" :title="t(`wordpress.${kind}s_empty`)" :text="t(`wordpress.${kind}s_empty_text`)" />
    <template v-else>
      <p class="intro small muted">{{ simple ? t(`wordpress.${kind}s_help.simple`) : t(`wordpress.${kind}s_help`) }}</p>
      <div class="wrap">
        <table>
          <caption class="sr-only">{{ t(`wordpress.tab.${kind}s`) }}</caption>
          <thead>
            <tr>
              <th scope="col">{{ t(`wordpress.${kind}`) }}</th>
              <th scope="col">{{ t('wordpress.status') }}</th>
              <th scope="col" class="hide">{{ t('wordpress.version') }}</th>
              <th scope="col">{{ t('wordpress.update') }}</th>
              <th scope="col"><span class="sr-only">{{ t('common.actions') }}</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in rows" :key="c.slug">
              <th scope="row"><strong>{{ c.name }}</strong><br><code class="small">{{ c.slug }}</code></th>
              <td>
                <div class="stack-s">
                  <Badge :tone="c.active ? 'ok' : 'neutral'" dot>{{ c.active ? t('wordpress.active') : t('wordpress.inactive') }}</Badge>
                  <Badge v-if="c.vulnerabilities?.length" :tone="severity(c)" :icon="ShieldAlert">{{ t('wordpress.vulnerable', { count: c.vulnerabilities.length }) }}</Badge>
                </div>
              </td>
              <td class="hide">{{ c.version }}</td>
              <td>
                <span v-if="c.updateVersion">{{ c.version }} → {{ c.updateVersion }} <Badge v-if="c.updateBreaking" tone="warn">{{ t('wordpress.breaking') }}</Badge></span>
                <span v-else class="muted">{{ t('wordpress.current') }}</span>
                <span v-if="c.vulnerabilities?.[0]?.fixedIn" class="small muted"><br>{{ t('wordpress.fixed_in', { v: c.vulnerabilities[0].fixedIn }) }}</span>
              </td>
              <td class="end">
                <span class="rowact">
                  <Button v-if="manage && c.updateVersion" size="s" variant="primary" :icon="ArrowUpCircle" @click="update(c)">{{ t('wordpress.update_action') }}</Button>
                  <Button v-if="manage && kind === 'plugin'" size="s" variant="ghost" :icon="c.active ? PowerOff : Power" :busy="busy === c.slug" @click="toggle(c)">{{ c.active ? t('wordpress.deactivate') : t('wordpress.activate') }}</Button>
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </Card>
</template>

<style scoped>
.intro { margin: 0; padding: var(--sp-3) var(--sp-4); }
.wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
tbody tr:last-child > * { border-bottom: 0; }
.end { text-align: right; }
.rowact { display: inline-flex; gap: var(--sp-1); flex-wrap: wrap; justify-content: flex-end; }
@media (max-width: 720px) { .hide { display: none; } }
</style>
