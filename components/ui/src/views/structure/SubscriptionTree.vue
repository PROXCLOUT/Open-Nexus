<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Boxes, FolderKanban, Layers, Package } from 'lucide-vue-next'
import { useLoad } from '@/composables/useApi'
import LoadState from '@/components/domain/LoadState.vue'
import { loadStructure } from './useStructure'

/** Navigable tree Subscription > Projekt > Umgebung > Service: every node opens its page. */
const props = defineProps<{ subscriptionId: string; subscriptionName: string }>()
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => loadStructure(props.subscriptionId))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <ul class="plain tree" role="tree" :aria-label="t('structure.aria')">
      <li role="treeitem" aria-expanded="true">
        <span class="node here"><Package :size="16" aria-hidden="true" /> {{ subscriptionName }}</span>
        <p v-if="data && data.length === 0" class="muted small pad">{{ t('structure.no_projects') }}</p>
        <ul class="plain" role="group">
          <li v-for="p in data" :key="p.id" role="treeitem" aria-expanded="true">
            <RouterLink :to="`/projects/${p.id}`" class="node"><FolderKanban :size="16" aria-hidden="true" /> {{ p.name }}<span class="kind">{{ t('structure.project') }}</span></RouterLink>
            <ul class="plain" role="group">
              <li v-for="e in p.environments" :key="e.id" role="treeitem" aria-expanded="true">
                <RouterLink :to="`/environments/${e.id}`" class="node"><Layers :size="16" aria-hidden="true" /> {{ e.name }}<span class="kind">{{ t('structure.environment') }}</span></RouterLink>
                <ul class="plain" role="group">
                  <li v-for="s in e.services" :key="s.id" role="treeitem">
                    <RouterLink :to="`/services/${s.id}`" class="node"><Boxes :size="16" aria-hidden="true" /> {{ s.name }}<span class="kind">{{ t('structure.service') }}</span></RouterLink>
                  </li>
                </ul>
              </li>
            </ul>
          </li>
        </ul>
      </li>
    </ul>
  </LoadState>
</template>

<style scoped>
.tree, .tree ul { display: grid; gap: var(--sp-2); }
.tree ul { padding-left: var(--sp-3); margin-top: var(--sp-2); border-left: 2px solid var(--border-strong); margin-left: var(--sp-2); }
.node { display: flex; align-items: center; gap: var(--sp-2); min-height: 2.25rem; padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); text-decoration: none; font-weight: 600; }
a.node:hover { border-color: var(--accent); background: var(--accent-soft); }
a.node:focus-visible { outline: 2px solid var(--focus); }
.node.here { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
.kind { margin-left: auto; padding-left: var(--sp-2); flex: none; white-space: nowrap; font-size: var(--fs-xs); font-weight: 400; color: var(--text-2); }
.node { min-width: 0; overflow-wrap: anywhere; }
.pad { padding-left: var(--sp-5); margin: var(--sp-2) 0 0; }
</style>
