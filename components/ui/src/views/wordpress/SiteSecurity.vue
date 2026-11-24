<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, HelpCircle, ShieldAlert, ShieldCheck, XCircle } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { hardeningCounts, vulnerabilityCount, type WpInstall } from '@/utils/wordpress'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'

/** Hardening checklist (what is open, in plain words, what applying changes and how to undo it) and the known vulnerabilities of core and plugins. */
const props = defineProps<{ site: WpInstall; environmentId: string; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const counts = computed(() => hardeningCounts(props.site))
const total = computed(() => vulnerabilityCount(props.site))
const tone = (s: string) => (s === 'ok' ? 'ok' : s === 'fail' ? 'danger' : 'neutral')
const icon = (s: string) => (s === 'ok' ? CheckCircle2 : s === 'fail' ? XCircle : HelpCircle)
const vulns = computed(() => (props.site.plugins ?? []).flatMap((c) => (c.vulnerabilities ?? []).map((v) => ({ ...v, component: c.name, version: c.version }))))

function apply(checks: string[]) {
  confirmPlan({
    title: t('wordpress.harden_title'),
    request: (confirm) => api.POST('/environments/{environmentId}/wordpress/{installId}/hardening', {
      params: { path: { environmentId: props.environmentId, installId: props.site.id } }, body: { checks, confirm } as never,
    }),
    onDone: () => { push(t('wordpress.harden_done')); emit('changed') },
  })
}
const label = (key: string) => t(`wordpress.hardening.${key}`)
</script>

<template>
  <div class="stack" role="tabpanel">
    <Card :title="t('wordpress.hardening_title')">
      <template #actions>
        <Button v-if="manage && counts.open > 0" variant="primary" :icon="ShieldCheck" @click="apply([])">{{ t('wordpress.harden_all') }}</Button>
      </template>
      <p>{{ counts.open === 0 ? t('wordpress.hardening_all_ok') : t('wordpress.hardening_open_count', { count: counts.open }) }}</p>
      <ul class="plain checks">
        <li v-for="h in site.hardening" :key="h.id" class="check">
          <div class="head">
            <component :is="icon(h.status)" :size="18" aria-hidden="true" />
            <strong>{{ label(`${h.id}.title`) }}</strong>
            <Badge :tone="tone(h.status)">{{ t(`wordpress.hardening.status.${h.status}`) }}</Badge>
            <Button v-if="manage && h.fixable && h.status !== 'ok'" size="s" @click="apply([h.id])">{{ t('wordpress.harden_one') }}</Button>
          </div>
          <p class="small">{{ label(simple ? `${h.id}.what.simple` : `${h.id}.what`) }}</p>
          <p class="small muted">{{ h.fixable ? label(simple ? `${h.id}.fix.simple` : `${h.id}.fix`) : t('wordpress.hardening_advice_only') }}</p>
        </li>
      </ul>
    </Card>
    <Card :title="t('wordpress.vulns_title')">
      <p v-if="total === 0" class="ok-line"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('wordpress.vulns_none') }}</p>
      <template v-else>
        <p><ShieldAlert :size="18" aria-hidden="true" /> {{ simple ? t('wordpress.vulns_help.simple') : t('wordpress.vulns_help') }}</p>
        <table v-if="vulns.length">
          <caption class="sr-only">{{ t('wordpress.vulns_title') }}</caption>
          <thead><tr><th scope="col">{{ t('wordpress.plugin') }}</th><th scope="col">{{ t('wordpress.vuln_id') }}</th><th scope="col">{{ t('wordpress.vuln_severity') }}</th><th scope="col">{{ t('wordpress.vuln_fix') }}</th></tr></thead>
          <tbody>
            <tr v-for="v in vulns" :key="`${v.component}${v.id}`">
              <th scope="row">{{ v.component }} <span class="muted small">{{ v.version }}</span></th>
              <td><RouterLink :to="`/vulnerabilities/${v.id}`">{{ v.id }}</RouterLink> <Badge v-if="v.kev" tone="danger">{{ t('wordpress.kev') }}</Badge></td>
              <td><Badge :tone="v.severity === 'critical' || v.severity === 'high' ? 'danger' : 'warn'">{{ t(`vulnerability.severity.${v.severity}`) }}</Badge></td>
              <td>{{ v.fixedIn ? t('wordpress.fixed_in', { v: v.fixedIn }) : t('wordpress.no_fix') }}</td>
            </tr>
          </tbody>
        </table>
        <p v-if="total > vulns.length" class="small muted">{{ t('wordpress.vulns_core_hint') }}</p>
      </template>
    </Card>
    <Card :title="t('wordpress.files_check')">
      <p class="small">{{ t(`wordpress.checksums.${site.checksums ?? 'unknown'}`) }}. {{ simple ? t('wordpress.files_check_help.simple') : t('wordpress.files_check_help') }}</p>
    </Card>
  </div>
</template>

<style scoped>
.checks { display: grid; gap: var(--sp-3); }
.check { padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.head { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.check p { margin: var(--sp-1) 0 0; }
.ok-line { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
</style>
