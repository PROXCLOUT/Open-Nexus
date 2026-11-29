<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Flame, Trash2, X } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { availableActions } from '@/views/bulk/actions'
import type { BulkResource } from '@/composables/useBulk'
import type { Selection } from '@/composables/useSelection'
import { BULK_MAX } from '@/composables/useSelection'
import Button from '@/components/ui/Button.vue'
import { canBulkDelete, canBulkPurgeNow, type DeleteKind, type DeleteMode } from '@/views/bulk/deleteKinds'
import BulkFlow from './BulkFlow.vue'
import BulkDeleteDialog from './BulkDeleteDialog.vue'

/**
 * Action bar of a list with checkboxes. Appears as soon as something is selected; offers "alle N passenden" and the
 * actions the person may hold. `filter` is the current list filter (used for "alle passenden Filter").
 * `deleteKind`: the list also offers "Auswahl löschen" (with retention) and, with `system.purge`, "Sofort endgültig löschen" for its rows (`POST /system/bulk-delete`);
 * that needs an explicit selection (never "alle passenden").
 */
const props = defineProps<{ resource?: BulkResource; deleteKind?: DeleteKind; selection: Selection<never>; total: number; filter?: Record<string, string | number | boolean | undefined> }>()
const emit = defineEmits<{ done: [] }>()
const { t } = useI18n()
const { can } = useAuth()

const actions = computed(() => (props.resource ? availableActions(props.resource, can) : []))
const running = ref<string>()
const deleting = ref<DeleteMode>()
const deletable = computed(() => props.deleteKind !== undefined && canBulkDelete(props.deleteKind, can))
const purgeable = computed(() => props.deleteKind !== undefined && canBulkPurgeNow(can))
const explicit = computed(() => !sel.value.allMatching.value && !sel.value.tooMany.value)
const ids = computed(() => [...sel.value.picked.value])
const sel = computed(() => props.selection)

function finish() { running.value = undefined; deleting.value = undefined; sel.value.clear(); emit('done') }
</script>

<template>
  <div v-if="sel.count.value > 0 && (actions.length || deletable)" class="bar" role="region" :aria-label="t('bulk.bar_label')">
    <div class="lead">
      <strong role="status">{{ sel.allMatching.value ? t('bulk.all_matching_active', { total }) : t('bulk.selected', { count: sel.count.value }) }}</strong>
      <button v-if="sel.canSelectAllMatching.value" type="button" class="link" @click="sel.selectAllMatching()">{{ t('bulk.select_all_matching', { total }) }}</button>
      <button type="button" class="link" @click="sel.clear()"><X :size="14" aria-hidden="true" /> {{ t('bulk.clear') }}</button>
    </div>
    <p v-if="sel.tooMany.value" class="err small" role="alert">{{ t('bulk.too_many', { max: BULK_MAX }) }}</p>
    <div class="acts">
      <Button v-for="a in actions" :key="a.id" size="s" :variant="a.destructive ? 'danger' : 'secondary'" :disabled="sel.tooMany.value" @click="running = a.id">{{ t(`bulk.action.${resource}.${a.id}`) }}</Button>
      <Button v-if="deletable" size="s" variant="danger" :icon="Trash2" :disabled="!explicit" :title="explicit ? undefined : t('bulkdelete.needs_explicit')" data-test="bulk-delete" @click="deleting = 'delete'">{{ t('bulkdelete.action_delete') }}</Button>
      <Button v-if="purgeable" size="s" variant="danger" :icon="Flame" :disabled="!explicit" :title="explicit ? undefined : t('bulkdelete.needs_explicit')" data-test="bulk-purge-now" @click="deleting = 'purge_now'">{{ t('bulkdelete.action_purge') }}</Button>
    </div>
    <BulkDeleteDialog v-if="deleting && deleteKind" :items="ids.map((id) => ({ type: deleteKind!, id }))" :mode="deleting" @close="deleting = undefined" @done="finish" />
    <BulkFlow
      v-if="running && resource" :resource="resource" :action="running" :target="sel.target(filter)" :count="sel.count.value" @close="running = undefined" @done="finish"
    />
  </div>
</template>

<style scoped>
.bar { position: sticky; top: calc(var(--topbar-h) + var(--sp-2)); z-index: 5; display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-4); align-items: center; justify-content: space-between;
  padding: var(--sp-2) var(--sp-4); background: var(--accent-soft); border: 1px solid color-mix(in srgb, var(--accent) 35%, transparent); border-radius: var(--radius-l); box-shadow: var(--shadow-1); }
.lead { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.link { all: unset; cursor: pointer; color: var(--accent); font-weight: 600; font-size: var(--fs-s); display: inline-flex; align-items: center; gap: 0.25rem; min-height: 2rem; text-decoration: underline; text-underline-offset: 2px; }
.link:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: var(--radius-s); }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.err { margin: 0; flex-basis: 100%; }
</style>
