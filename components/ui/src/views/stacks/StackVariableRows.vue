<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Lock, Pencil, Trash2 } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'
import IconButton from '@/components/ui/IconButton.vue'
import type { VariableRow } from './stacks'

/**
 * Variables of ONE Compose service. A secret never shows a value (the server never sends one); required variables that are missing are
 * highlighted, because a deploy is blocked until they are set.
 */
defineProps<{ rows: VariableRow[]; service: string; canManage?: boolean }>()
const emit = defineEmits<{ edit: [row: VariableRow]; remove: [row: VariableRow] }>()
const { t } = useI18n()
</script>

<template>
  <div class="scroll">
    <table class="tbl" :data-test="`stack-vars-${service}`">
      <caption class="sr-only">{{ t('stacks.variables.caption', { service }) }}</caption>
      <thead><tr>
        <th scope="col">{{ t('stacks.variables.name') }}</th><th scope="col">{{ t('stacks.variables.value') }}</th><th scope="col">{{ t('common.status') }}</th>
        <th v-if="canManage" scope="col" class="end">{{ t('common.actions') }}</th>
      </tr></thead>
      <tbody>
        <tr v-if="!rows.length"><td :colspan="canManage ? 4 : 3" class="muted">{{ t('stacks.variables.none') }}</td></tr>
        <tr v-for="r in rows" :key="r.name" :class="{ missing: r.missing }" :data-variable="r.name" :data-missing="r.missing">
          <th scope="row"><code>{{ r.name }}</code></th>
          <td>
            <span v-if="r.secret" class="secret" data-test="stack-var-secret"><Lock :size="13" aria-hidden="true" /> {{ t('stacks.variables.secret_hidden') }}</span>
            <code v-else-if="r.value !== null" class="val">{{ r.value }}</code>
            <span v-else class="muted">–</span>
          </td>
          <td>
            <div class="row tight">
              <Badge v-if="r.missing" tone="danger" data-test="stack-var-missing">{{ t('stacks.variables.missing') }}</Badge>
              <Badge v-else tone="ok">{{ t('stacks.variables.set') }}</Badge>
              <Badge v-if="r.required" tone="info">{{ t('stacks.variables.required') }}</Badge>
              <Badge v-if="r.secret" tone="neutral">{{ t('stacks.variables.is_secret') }}</Badge>
            </div>
          </td>
          <td v-if="canManage" class="end">
            <div class="row end tight">
              <IconButton :icon="Pencil" :label="t('stacks.variables.edit', { name: r.name })" @click="emit('edit', r)" />
              <IconButton v-if="r.set" :icon="Trash2" :label="t('stacks.variables.delete', { name: r.name })" @click="emit('remove', r)" />
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
.tbl tr.missing { background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
.end { text-align: end; }
.tight { gap: var(--sp-2); }
.secret { display: inline-flex; gap: var(--sp-1); align-items: center; color: var(--text-2); }
.val { overflow-wrap: anywhere; }
</style>
