<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, BadgeCheck, Box, ShieldAlert, ShieldCheck, SquareTerminal } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import type { Service } from '@/api/types'
import { imageOf } from './workload'

/**
 * The container of an image service (ADR-0028): pinned image, trust level, volumes, ports, limits. All texts come from a template of the operator but describe
 * a stranger's image, so they are shown as text only. The terminal opens a shell INSIDE the instance (target `service`), never on the host.
 */
const props = defineProps<{ service: Service }>()
const { t } = useI18n()
const { can } = useAuth()

const spec = computed(() => imageOf(props.service))
const trust = computed(() => (spec.value?.image?.trust === 'official' || spec.value?.image?.trust === 'verified' ? spec.value.image.trust : 'community'))
const tone = computed(() => (trust.value === 'official' ? 'ok' : trust.value === 'verified' ? 'info' : 'warn'))
const icon = computed(() => (trust.value === 'official' ? ShieldCheck : trust.value === 'verified' ? BadgeCheck : ShieldAlert))
const portNumber = (p: NonNullable<ReturnType<typeof imageOf>>['ports'] extends (infer P)[] | undefined ? P : never) =>
  (p as { containerPort?: number; containerPortFrom?: number; containerPortTo?: number }).containerPort ?? `${(p as { containerPortFrom?: number }).containerPortFrom}–${(p as { containerPortTo?: number }).containerPortTo}`
const publicPorts = computed(() => (spec.value?.ports ?? []).filter((p) => p.public))
const terminalTo = computed(() => `/services/${props.service.id}/terminal`)
</script>

<template>
  <Card v-if="spec" :title="t('service.image.title')" data-test="image-card">
    <div class="stack">
      <p class="row">
        <Box :size="16" aria-hidden="true" />
        <code>{{ spec.image?.name }}<template v-if="spec.image?.tag">:{{ spec.image.tag }}</template></code>
        <Badge :tone="tone" :icon="icon" data-test="image-card-trust">{{ t(`storeadmin.image.trust.${trust}`) }}</Badge>
      </p>
      <p v-if="trust === 'community'" class="warn row" role="note"><AlertTriangle :size="16" aria-hidden="true" /> <span>{{ t('service.image.community_warning') }}</span></p>
      <dl class="kv">
        <dt>{{ t('service.image.digest') }}</dt><dd><code class="small" data-test="image-card-digest">{{ spec.image?.digest }}</code></dd>
        <template v-if="spec.resources">
          <dt>{{ t('service.image.limits') }}</dt><dd>{{ t('service.image.limits_value', { cpu: spec.resources.cpu ?? 0, memoryMB: spec.resources.memoryMB ?? 0, diskGB: spec.resources.diskGB ?? 0 }) }}</dd>
        </template>
        <template v-if="spec.volumes?.length">
          <dt>{{ t('service.image.volumes') }}</dt>
          <dd><ul class="plain"><li v-for="v in spec.volumes" :key="v.name"><code>{{ v.path }}</code> · {{ v.name }} · {{ t('service.image.volume_size', { gb: v.sizeGB }) }}</li></ul></dd>
        </template>
        <template v-if="publicPorts.length">
          <dt>{{ t('service.image.ports_public') }}</dt>
          <dd><ul class="plain"><li v-for="p in publicPorts" :key="p.name">{{ p.name }} · <code>{{ portNumber(p) }}/{{ p.proto }}</code></li></ul></dd>
        </template>
        <template v-if="spec.network?.egress?.length">
          <dt>{{ t('service.image.egress') }}</dt><dd><code class="small">{{ spec.network.egress.join(', ') }}</code></dd>
        </template>
      </dl>
      <p v-if="spec.tlsInsecureInternal" class="warn row" role="note" data-test="image-card-tls"><ShieldAlert :size="16" aria-hidden="true" /> <span>{{ t('service.image.tls_warning') }}</span></p>
      <p class="warn row" role="note" data-test="image-card-no-backup"><ShieldAlert :size="16" aria-hidden="true" /> <span>{{ t('service.image.no_backup') }}</span></p>
      <div v-if="can('terminal.use')" class="row">
        <Button variant="secondary" :icon="SquareTerminal" :to="terminalTo" data-test="image-terminal">{{ t('service.image.terminal') }}</Button>
        <span class="small faint">{{ t('service.image.terminal_hint') }}</span>
      </div>
    </div>
  </Card>
</template>

<style scoped>
.warn { margin: 0; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--warn); border-radius: var(--radius); background: var(--surface-2); align-items: flex-start; }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; overflow-wrap: anywhere; }
</style>
