<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import UtilizationPanel from '@/components/domain/UtilizationPanel.vue'
import LoadState from '@/components/domain/LoadState.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Card from '@/components/ui/Card.vue'
import NodeCapacityBars from './NodeCapacityBars.vue'

/** Whole server or one node: CPU, RAM, disk, network and load with range switch, big number, scrubbing and live values; below the capacity per node. */
const { t } = useI18n()
const nodes = useLoad(() => unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 50, sort: 'name' }) } })).then((r) => r.items))
const capacity = useLoad(() => unwrap(api.GET('/system/settings/{section}', { params: { path: { section: 'capacity' } } })).catch(() => null))
const warn = computed(() => Number((capacity.data.value as Record<string, unknown> | null)?.warnAtPct ?? 80))
const sel = ref('')
const ids = computed(() => (sel.value ? [sel.value] : (nodes.data.value ?? []).map((n) => n.id)))
const shown = computed(() => (nodes.data.value ?? []).filter((n) => !sel.value || n.id === sel.value))
</script>

<template>
  <LoadState :loading="nodes.loading.value" :error="nodes.error.value" :ready="!!nodes.data.value" :lines="6" @retry="nodes.reload()">
    <div class="stack">
      <SelectField v-model="sel" class="sel" :label="t('util.scope')" :hint="t('sysmon.node_hint')" :options="(nodes.data.value ?? []).map((n) => ({ value: n.id, label: n.name }))" :empty="t('util.all_nodes')" />
      <UtilizationPanel :key="sel" scope="node" :ids="ids" :warn-at="warn" with-load :height="260" />
      <Card :title="t('sysmon.capacity_title')">
        <p class="muted small intro">{{ t('sysmon.capacity_intro') }}</p>
        <div class="legend small" role="note">
          <span><i class="sw sys" />{{ t('cc.cap.system') }}</span><span><i class="sw alloc" />{{ t('cc.cap.allocated') }}</span><span><i class="sw free" />{{ t('cc.cap.free') }}</span><span><i class="sw mark" />{{ t('cc.cap.used') }}</span>
        </div>
        <div class="grid">
          <NodeCapacityBars v-for="n in shown" :key="n.id" :node-id="n.id" :name="n.name" />
        </div>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.sel { max-width: 22rem; }
.intro { margin-top: 0; }
.legend { display: flex; flex-wrap: wrap; gap: var(--sp-3) var(--sp-4); color: var(--text-2); margin-bottom: var(--sp-3); }
.legend span { display: inline-flex; align-items: center; gap: 6px; }
.sw { width: 16px; height: 8px; border-radius: 2px; display: inline-block; }
.sw.mark { width: 3px; height: 14px; background: var(--text); }
.sw.sys { background: repeating-linear-gradient(45deg, var(--surface-3), var(--surface-3) 3px, var(--border-strong) 3px, var(--border-strong) 4px); }
.sw.alloc { background: var(--series-1, var(--accent)); }
.sw.free { background: var(--viz-track); }
.grid { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 24rem), 1fr)); }
</style>
