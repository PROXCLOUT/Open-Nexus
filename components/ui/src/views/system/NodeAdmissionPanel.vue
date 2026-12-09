<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Fingerprint, ShieldCheck, ShieldOff, ShieldAlert, KeyRound, RefreshCw } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Button from '@/components/ui/Button.vue'
import { fingerprintBlocks } from './fingerprint'
import NodeRevokeChecklist from './NodeRevokeChecklist.vue'
import type { NexusNode } from '@/api/types'

/**
 * A worker's join state, admission and baseline (ADR-0029). Admission = compare the fingerprints with the installer output, tick the box, then the
 * normal second-signature flow (`node.admit`). Revoking needs no second signature (it only closes a door).
 */
const props = defineProps<{ node: NexusNode }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const blocks = fingerprintBlocks
const stateKey = computed(() => (['joining', 'pending_approval', 'online', 'offline', 'revoked'].includes(props.node.status) ? `servers.state.${props.node.status}` : ''))

const matches = ref(false)
const baseline = computed(() => props.node.baseline)
const baselineRed = computed(() => baseline.value != null && !baseline.value.ok)
const canAdmit = computed(() => props.node.status === 'pending_approval' && !baselineRed.value)
const canRevoke = computed(() => !props.node.local && props.node.status !== 'revoked' && props.node.status !== 'joining')
// MN-31: after `opennexus node rekey` the server is unknown (offline, key mismatch) until its old identity vouches for the new key
const canRekey = computed(() => !props.node.local && ['online', 'offline', 'draining', 'quarantined'].includes(props.node.status))
// MN-32: workers follow the main server, one by one
const canUpdate = computed(() => !props.node.local && props.node.status === 'online')

function admit() {
  confirmPlan({
    title: t('servers.admit.dialog', { name: props.node.name }),
    approval: { op: 'node.admit', target: { type: 'node', id: props.node.id } },
    request: (confirm, approval) => api.POST('/system/nodes/{nodeId}/approve', { params: { path: { nodeId: props.node.id } }, body: { confirm, ...(approval ? { approval } : {}) } }),
    onDone: () => { matches.value = false; push(t('servers.admit.done')); emit('changed') },
  })
}
function rekey() {
  confirmPlan({
    title: t('servers.rekey.dialog', { name: props.node.name }),
    request: (confirm) => api.POST('/system/nodes/{nodeId}/rekey', { params: { path: { nodeId: props.node.id } }, body: { confirm } }),
    onDone: () => { push(t('servers.rekey.done')); emit('changed') },
  })
}
function update() {
  confirmPlan({
    title: t('servers.update.dialog', { name: props.node.name }),
    request: (confirm) => api.POST('/system/nodes/{nodeId}/update', { params: { path: { nodeId: props.node.id } }, body: { confirm } }),
    onDone: () => { push(t('servers.update.done')); emit('changed') },
  })
}
function revoke() {
  confirmPlan({
    title: t('servers.revoke_node_title', { name: props.node.name }),
    request: (confirm) => api.POST('/system/nodes/{nodeId}/revoke', { params: { path: { nodeId: props.node.id } }, body: { confirm } }),
    onDone: () => { push(t('servers.revoked')); emit('changed') },
  })
}
</script>

<template>
  <section v-if="!node.local" class="panel" data-test="node-admission" :aria-label="t('servers.state.title')">
    <p v-if="stateKey" class="state" data-test="node-state">{{ t(stateKey) }}</p>

    <div v-if="node.fingerprint" class="fps">
      <dl>
        <dt><Fingerprint :size="14" aria-hidden="true" /> {{ t('servers.admit.fp_node') }}</dt>
        <dd><code data-test="fp-node">{{ blocks(node.fingerprint) }}</code></dd>
        <template v-if="node.panelFingerprint">
          <dt><Fingerprint :size="14" aria-hidden="true" /> {{ t('servers.admit.fp_panel') }}</dt>
          <dd><code data-test="fp-panel">{{ blocks(node.panelFingerprint) }}</code></dd>
        </template>
      </dl>
    </div>

    <div v-if="node.status === 'pending_approval'" class="admit stack">
      <p class="muted">{{ t('servers.admit.intro') }}</p>
      <label class="chk"><input v-model="matches" type="checkbox" data-test="fp-match" /><span>{{ t('servers.admit.matches') }}</span></label>
      <p class="small muted">{{ t('servers.admit.mismatch_hint') }}</p>
      <p v-if="baselineRed" class="err small" role="alert">{{ t('servers.admit.baseline_blocked') }}</p>
      <div><Button variant="primary" :icon="ShieldCheck" :disabled="!matches || !canAdmit" data-test="admit" @click="admit">{{ t('servers.admit.button') }}</Button></div>
    </div>

    <div class="base">
      <h3 class="h">{{ t('servers.baseline.title') }}</h3>
      <p v-if="!baseline" class="small muted">{{ t('servers.baseline.none') }}</p>
      <template v-else>
        <p :class="['small', baseline.ok ? 'okline' : 'err']" data-test="baseline-state">
          <component :is="baseline.ok ? ShieldCheck : ShieldAlert" :size="14" aria-hidden="true" />
          {{ t(baseline.ok ? 'servers.baseline.ok' : 'servers.baseline.red', { date: formatDate(baseline.checkedAt, 'short') }) }}
        </p>
        <ul v-if="baseline.failed.length" class="fails" data-test="baseline-failed">
          <li v-for="id in baseline.failed" :key="id"><code>{{ id }}</code> {{ $te(`servers.check.${id}`) ? t(`servers.check.${id}`) : '' }}</li>
        </ul>
      </template>
      <p v-if="node.apiLevel != null" class="small muted">{{ t('servers.api_level') }}: {{ node.apiLevel }}</p>
    </div>

    <p v-if="node.status !== 'revoked' && node.status !== 'joining' && node.status !== 'pending_approval'" class="small muted" data-test="images-hint">{{ t('servers.images_hint') }}</p>

    <div v-if="canUpdate" class="stack">
      <p class="small muted">{{ t('servers.update.hint') }}</p>
      <div><Button :icon="RefreshCw" data-test="update" @click="update">{{ t('servers.update.button') }}</Button></div>
    </div>

    <div v-if="canRekey" class="stack">
      <p class="small muted">{{ t('servers.rekey.hint') }}</p>
      <div><Button :icon="KeyRound" data-test="rekey" @click="rekey">{{ t('servers.rekey.button') }}</Button></div>
    </div>

    <NodeRevokeChecklist v-if="node.status === 'revoked'" :node-id="node.id" />

    <div v-if="canRevoke" class="stack">
      <p class="small muted">{{ t('servers.revoke_node_hint') }}</p>
      <div><Button variant="danger" :icon="ShieldOff" data-test="revoke" @click="revoke">{{ t('servers.revoke_node') }}</Button></div>
    </div>
  </section>
</template>

<style scoped>
.panel { display: grid; gap: var(--sp-4); margin-bottom: var(--sp-5); }
.state { margin: 0; font-weight: 600; }
dl { display: grid; gap: var(--sp-1); margin: 0; }
dt { display: flex; gap: var(--sp-1); align-items: center; color: var(--muted); font-size: 0.85rem; margin-top: var(--sp-2); }
dd { margin: 0; }
code { font-size: 1.05rem; letter-spacing: 0.04em; }
.chk { display: flex; gap: var(--sp-2); align-items: flex-start; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; margin-top: 0.2rem; }
.h { font-size: 1rem; margin: 0 0 var(--sp-1); }
.okline { display: flex; gap: var(--sp-1); align-items: center; color: var(--ok); }
.fails { margin: var(--sp-1) 0 0; padding-left: 1.2rem; color: var(--danger); }
</style>
