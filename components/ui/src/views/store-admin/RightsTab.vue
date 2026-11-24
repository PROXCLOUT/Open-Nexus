<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, X } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import TextField from '@/components/ui/TextField.vue'
import ExtensionPermissionList from '@/components/domain/ExtensionPermissionList.vue'
import { egressProblem, type Draft } from '@/components/store/storeAdmin'

/**
 * Tab "Rechte & Netz": the capabilities the extension needs, the network targets its scripts may reach (`host:port`; port 25 never, no private
 * addresses) and the resources. Customers see exactly this before they install, and growth needs their explicit consent on updates.
 */
const draft = defineModel<Draft>({ required: true })
const { t } = useI18n()

const newPermission = ref('')
const newEgress = ref('')
const egressError = computed(() => {
  const p = newEgress.value ? egressProblem(newEgress.value.trim()) : null
  return p ? t(`storeadmin.rights.egress_${p}`) : undefined
})
const permissionError = computed(() => (newPermission.value && !/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/.test(newPermission.value.trim()) ? t('storeadmin.rights.permission_invalid') : undefined))

function addPermission() {
  const v = newPermission.value.trim()
  if (!v || permissionError.value || draft.value.permissions.includes(v)) return
  draft.value.permissions.push(v)
  newPermission.value = ''
}
function addEgress() {
  const v = newEgress.value.trim()
  if (!v || egressError.value || draft.value.egress.includes(v)) return
  draft.value.egress.push(v)
  newEgress.value = ''
}
const num = (v: string) => Math.max(0, Number(v) || 0)
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.rights.intro') }}</p>

    <section class="stack-s">
      <h3>{{ t('storeadmin.rights.permissions') }}</h3>
      <form class="add" @submit.prevent="addPermission">
        <TextField
          v-model="newPermission" mono :label="t('storeadmin.rights.permission')" :error="permissionError" :hint="t('storeadmin.rights.permission_hint')"
          :help="t('storeadmin.rights.permission_help')" example="service.read"
        />
        <Button type="submit" :icon="Plus" :disabled="!newPermission || !!permissionError">{{ t('storeadmin.rights.add') }}</Button>
      </form>
      <ul v-if="draft.permissions.length" class="plain chips">
        <li v-for="(p, i) in draft.permissions" :key="p"><code>{{ p }}</code><IconButton :icon="X" :label="t('storeadmin.rights.remove', { name: p })" @click="draft.permissions.splice(i, 1)" /></li>
      </ul>
      <p v-else class="muted small">{{ t('storeadmin.rights.permissions_none') }}</p>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.rights.egress') }}</h3>
      <form class="add" @submit.prevent="addEgress">
        <TextField
          v-model="newEgress" mono :label="t('storeadmin.rights.egress_entry')" :error="egressError" :hint="t('storeadmin.rights.egress_hint')"
          :help="t('storeadmin.rights.egress_help')" example="registry.example.org:443"
        />
        <Button type="submit" :icon="Plus" :disabled="!newEgress || !!egressError">{{ t('storeadmin.rights.add') }}</Button>
      </form>
      <ul v-if="draft.egress.length" class="plain chips">
        <li v-for="(e, i) in draft.egress" :key="e"><code>{{ e }}</code><IconButton :icon="X" :label="t('storeadmin.rights.remove', { name: e })" @click="draft.egress.splice(i, 1)" /></li>
      </ul>
      <p v-else class="muted small">{{ t('storeadmin.rights.egress_none') }}</p>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.rights.resources') }}</h3>
      <div class="form-row">
        <TextField
          :model-value="draft.resources.memoryMB" type="number" :min="0" :label="t('storeadmin.rights.memory')" :hint="t('storeadmin.rights.memory_hint')"
          :help="t('storeadmin.rights.resources_help')" example="256" @update:model-value="draft.resources.memoryMB = num($event)"
        />
        <TextField
          :model-value="draft.resources.diskGB" type="number" :min="0" :label="t('storeadmin.rights.disk')" :hint="t('storeadmin.rights.disk_hint')"
          :help="t('storeadmin.rights.resources_help')" example="2" @update:model-value="draft.resources.diskGB = num($event)"
        />
        <TextField
          :model-value="draft.resources.cpu" type="number" :min="0" :label="t('storeadmin.rights.cpu')" :hint="t('storeadmin.rights.cpu_hint')"
          :help="t('storeadmin.rights.resources_help')" example="0.5" @update:model-value="draft.resources.cpu = num($event)"
        />
      </div>
    </section>

    <section v-if="draft.permissions.length || draft.egress.length" class="stack-s">
      <h3>{{ t('storeadmin.rights.preview') }}</h3>
      <p class="muted small">{{ t('storeadmin.rights.preview_hint') }}</p>
      <ExtensionPermissionList :permissions="draft.permissions" :egress="draft.egress" />
    </section>
  </div>
</template>

<style scoped>
h3 { margin: 0; }
.add { display: flex; gap: var(--sp-3); align-items: flex-end; flex-wrap: wrap; }
.add > :first-child { flex: 1 1 16rem; }
.chips { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.chips li { display: inline-flex; align-items: center; gap: var(--sp-1); padding: 0 0 0 var(--sp-3); border: 1px solid var(--border); border-radius: 999px; background: var(--surface); }
</style>
