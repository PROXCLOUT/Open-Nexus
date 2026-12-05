<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Save, ShieldAlert, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import IconButton from '@/components/ui/IconButton.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import LoadState from '@/components/domain/LoadState.vue'
import type { S } from '@/api/types'

/**
 * Registries image templates may pull from (ADR-0028). **The allowlist is not a trust control**: a registry such as docker.io hosts anything, trust comes
 * from the curation of the template and its digest. Host names only, no credentials (phase 1: public images).
 */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/store/sources/registries')))
const rows = ref<S['StoreRegistry'][]>([])
const saved = ref('')
const newHost = ref('')
const saving = ref(false)
const saveError = ref('')

function adopt(list: S['StoreRegistry'][]) { rows.value = list.map((r) => ({ ...r })); saved.value = JSON.stringify(rows.value) }
const ready = computed(() => { if (data.value && saved.value === '') adopt(data.value.registries); return !!data.value })
const dirty = computed(() => JSON.stringify(rows.value) !== saved.value)
const hostError = computed(() => {
  const h = newHost.value.trim().toLowerCase()
  if (!h) return undefined
  if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(h) || /^\d+(\.\d+){3}$/.test(h) || /\.(local|localhost|internal|lan|home|corp)$/.test(h)) return t('settings.store.registries.host_invalid')
  return rows.value.some((r) => r.host === h) ? t('settings.store.registries.host_exists') : undefined
})
function add() {
  const h = newHost.value.trim().toLowerCase()
  if (!h || hostError.value) return
  rows.value.push({ host: h, allowed: true })
  newHost.value = ''
}
async function save() {
  saving.value = true
  saveError.value = ''
  try {
    adopt((await unwrap(api.PUT('/system/store/sources/registries', { body: { registries: rows.value } }))).registries)
    push(t('settings.store.registries.saved'))
  } catch (e) { saveError.value = errorMessage(e) } finally { saving.value = false }
}
</script>

<template>
  <Card v-if="can('storesource.read')" :title="t('settings.store.registries.title')" data-test="registries-card">
    <div class="stack">
      <p class="muted">{{ t('settings.store.registries.intro') }}</p>
      <p class="note row" role="note" data-test="registries-note"><ShieldAlert :size="16" aria-hidden="true" /> <strong>{{ t('settings.store.registries.allowlist_not_trust') }}</strong></p>
      <LoadState :loading="loading" :error="error" :ready="ready" :lines="3" @retry="reload">
        <ul class="plain list">
          <li v-for="(r, i) in rows" :key="r.host" class="row between">
            <code>{{ r.host }}</code>
            <span class="row">
              <Switch v-model="r.allowed" :label="t('settings.store.registries.allowed', { host: r.host })" :disabled="!can('storesource.manage')" />
              <IconButton v-if="can('storesource.manage')" :icon="Trash2" :label="t('settings.store.registries.remove', { host: r.host })" @click="rows.splice(i, 1)" />
            </span>
          </li>
        </ul>
        <form v-if="can('storesource.manage')" class="add" @submit.prevent="add">
          <TextField
            v-model="newHost" mono :label="t('settings.store.registries.host')" :error="hostError" :hint="t('settings.store.registries.host_hint')"
            :help="t('settings.store.registries.host_help')" example="registry.example.org"
          />
          <Button type="submit" :icon="Plus" :disabled="!newHost || !!hostError">{{ t('settings.store.registries.add') }}</Button>
        </form>
        <p v-if="saveError" class="err" role="alert">{{ saveError }}</p>
        <div v-if="can('storesource.manage')" class="row"><Button variant="primary" :icon="Save" :busy="saving" :disabled="!dirty" data-test="registries-save" @click="save">{{ t('common.save') }}</Button></div>
      </LoadState>
    </div>
  </Card>
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); }
.note { margin: 0; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--warn); border-radius: var(--radius); background: var(--surface-2); }
.add { display: grid; grid-template-columns: 1fr auto; gap: var(--sp-3); align-items: end; }
</style>
