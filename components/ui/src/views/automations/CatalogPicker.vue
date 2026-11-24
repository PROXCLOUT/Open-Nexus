<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import { CATALOG, CATALOG_GROUPS, operationOf, type CatalogEntry } from './catalog'
import { STEP_ICONS } from './steps'

/**
 * The catalog: everything an automation may do, in plain language, in three groups (do something, tell someone, steer the flow).
 * Each entry says what it does and gives an example. Nothing else exists: there is no free code step.
 */
defineProps<{ platform?: boolean }>()
const emit = defineEmits<{ pick: [entry: CatalogEntry]; close: [] }>()
const { t } = useI18n()

const groups = computed(() => CATALOG_GROUPS.map((g) => ({ id: g, entries: CATALOG.filter((e) => e.group === g) })))
const icon = (e: CatalogEntry) => (e.operationId ? (operationOf(e.operationId)?.icon as typeof STEP_ICONS.api) : STEP_ICONS[e.type])
const needsApproval = (e: CatalogEntry) => !!(e.operationId && operationOf(e.operationId)?.needsApproval)
</script>

<template>
  <Dialog :title="t('automations.catalog.title')" size="l" @close="emit('close')">
    <p class="muted">{{ t('automations.catalog.intro') }}</p>
    <section v-for="g in groups" :key="g.id" class="grp" :aria-label="t(`automations.catalog.group.${g.id}`)">
      <h3>{{ t(`automations.catalog.group.${g.id}`) }}</h3>
      <p class="small muted">{{ t(`automations.catalog.group_hint.${g.id}`) }}</p>
      <ul class="plain cards">
        <li v-for="e in g.entries" :key="e.key">
          <button type="button" class="card" @click="emit('pick', e)">
            <span class="ic"><component :is="icon(e)" :size="18" aria-hidden="true" /></span>
            <span class="tx">
              <strong>{{ t(`automations.catalog.${e.key}.title`) }}</strong>
              <span class="small">{{ t(`automations.catalog.${e.key}.what`) }}</span>
              <span class="small muted">{{ t('automations.catalog.example', { text: t(`automations.catalog.${e.key}.example`) }) }}</span>
              <span v-if="needsApproval(e)" class="small warn">{{ t('automations.catalog.needs_approval') }}</span>
            </span>
          </button>
        </li>
      </ul>
    </section>
    <template #footer><Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button></template>
  </Dialog>
</template>

<style scoped>
.grp { margin-top: var(--sp-4); }
h3 { margin: 0; }
.cards { display: grid; gap: var(--sp-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 17rem), 1fr)); margin-top: var(--sp-2); }
.card { all: unset; box-sizing: border-box; display: flex; gap: var(--sp-3); width: 100%; height: 100%; padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); cursor: pointer; }
.card:hover { border-color: var(--accent); background: var(--surface-2); }
.card:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.ic { flex: none; display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border-radius: var(--radius-s); background: var(--accent-soft); color: var(--accent); }
.tx { display: grid; gap: var(--sp-1); min-width: 0; }
.warn { color: var(--warn); }
</style>
