<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Network, Plus, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { parsePortField, portAddress } from '@/utils/ports'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import CopyField from '@/components/ui/CopyField.vue'
import Dialog from '@/components/ui/Dialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import type { components } from '@/api/schema'

type PortList = components['schemas']['ServicePortList']
type Port = components['schemas']['ServicePort']

/**
 * "Öffentliche Ports" of a service (game servers and similar): a TCP or UDP port of the node leads to a port inside the service.
 * Customers pick a number inside the operator's range or leave it empty; operators may use any non-reserved number. The server
 * enforces everything (limit `maxPublicPorts`, range, conflicts); this panel only explains and shows the result.
 */
const props = defineProps<{ serviceId: string; disabled?: boolean }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const manage = computed(() => !props.disabled && can('service.manage'))

const list = ref<PortList | null>(null)
const loadError = ref('')
const adding = ref(false)
const removing = ref<Port | null>(null)

async function load() {
  try {
    list.value = await unwrap(api.GET('/services/{serviceId}/ports', { params: { path: { serviceId: props.serviceId } } }))
    loadError.value = ''
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}
onMounted(load)
watch(() => props.serviceId, load)

const off = computed(() => list.value !== null && list.value.max === 0)
const full = computed(() => list.value !== null && list.value.used >= list.value.max)

// ---- add form
const protocol = ref<'tcp' | 'udp'>('tcp')
const target = ref('')
const publicPort = ref('')
const name = ref('')
const busy = ref(false)
const formError = ref('')
const targetParsed = computed(() => parsePortField(target.value, true))
const publicParsed = computed(() => parsePortField(publicPort.value, false))
const targetError = computed(() => (target.value.trim() !== '' && targetParsed.value.error ? t('ports.target_invalid') : ''))
const publicError = computed(() => (publicParsed.value.error ? t('ports.public_invalid') : ''))
const canSave = computed(() => targetParsed.value.error === null && targetParsed.value.value !== null && publicParsed.value.error === null && !busy.value)

function openForm() {
  protocol.value = 'tcp'
  target.value = ''
  publicPort.value = ''
  name.value = ''
  formError.value = ''
  adding.value = true
}

async function save() {
  busy.value = true
  formError.value = ''
  try {
    await unwrap(api.POST('/services/{serviceId}/ports', {
      params: { path: { serviceId: props.serviceId } },
      body: { protocol: protocol.value, targetPort: targetParsed.value.value!, ...(publicParsed.value.value !== null ? { publicPort: publicParsed.value.value } : {}), ...(name.value.trim() ? { name: name.value.trim() } : {}) },
    }))
    adding.value = false
    push(t('ports.opened'))
    await load()
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function removed() {
  push(t('ports.closed'))
  void load()
}
</script>

<template>
  <section class="ports" :aria-label="t('ports.title')">
    <h3 class="h"><Network :size="16" aria-hidden="true" /> {{ t('ports.title') }}</h3>
    <p v-if="loadError" class="small muted" role="alert">{{ loadError }}</p>

    <template v-else-if="list">
      <p class="small muted">{{ t('ports.subtitle') }}</p>
      <p v-if="off && list.items.length === 0" class="small muted">{{ t('ports.off') }}</p>

      <template v-else>
        <p v-if="list.items.length === 0" class="small muted">{{ t('ports.empty') }}</p>
        <div v-else class="wrap">
          <table>
            <caption class="sr-only">{{ t('ports.title') }}</caption>
            <thead>
              <tr>
                <th scope="col">{{ t('ports.col_name') }}</th>
                <th scope="col">{{ t('ports.col_protocol') }}</th>
                <th scope="col">{{ t('ports.col_address') }}</th>
                <th scope="col">{{ t('ports.col_target') }}</th>
                <th scope="col"><span class="sr-only">{{ t('common.actions') }}</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in list.items" :key="p.id">
                <th scope="row">{{ p.name || '–' }}</th>
                <td><Badge tone="neutral">{{ p.protocol.toUpperCase() }}</Badge></td>
                <td><CopyField :value="portAddress(p)" /></td>
                <td><code>{{ p.targetPort }}</code></td>
                <td class="end">
                  <Button v-if="manage" size="s" variant="ghost" :icon="Trash2" @click="removing = p">{{ t('ports.remove') }}</Button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="list.items.length > 0 && !list.host" class="small muted" role="note">{{ t('ports.no_host') }}</p>

        <div class="row">
          <Button v-if="manage" variant="primary" :icon="Plus" :disabled="full" @click="openForm">{{ t('ports.add') }}</Button>
          <span class="small muted">{{ t('ports.usage', { used: list.used, max: list.max }) }}</span>
        </div>
        <p class="small muted">{{ t('ports.listen_note') }}</p>
      </template>
    </template>

    <Dialog v-if="adding && list" :title="t('ports.add_title')" @close="adding = false">
      <form class="form" @submit.prevent="save">
        <SelectField
          v-model="protocol" :label="t('ports.protocol')"
          :options="[{ value: 'tcp', label: 'TCP' }, { value: 'udp', label: 'UDP' }]"
        />
        <TextField v-model="target" :label="t('ports.target')" :hint="t('ports.target_hint')" type="number" :min="1" :max="65535" mono required :error="targetError || undefined" />
        <TextField
          v-model="publicPort" :label="t('ports.public')" type="number" :min="1" :max="65535" mono :error="publicError || undefined"
          :hint="list.anyPort ? t('ports.public_hint_any') : t('ports.public_hint', { min: list.rangeMin, max: list.rangeMax })"
        />
        <TextField v-model="name" :label="t('ports.name')" :example="t('ports.name_example')" />
        <p v-if="formError" class="small error" role="alert">{{ formError }}</p>
        <div class="row end">
          <Button @click="adding = false">{{ t('common.cancel') }}</Button>
          <Button type="submit" variant="primary" :busy="busy" :disabled="!canSave">{{ t('ports.add') }}</Button>
        </div>
      </form>
    </Dialog>

    <ConfirmDialog
      v-if="removing" :title="t('ports.remove_title', { port: removing.publicPort })" :text="t('ports.remove_text')" :confirm-label="t('ports.remove')" danger
      :action="() => unwrap(api.DELETE('/services/{serviceId}/ports/{portId}', { params: { path: { serviceId, portId: removing!.id } } }))"
      @close="removing = null" @done="removed"
    />
  </section>
</template>

<style scoped>
.ports { display: grid; gap: var(--sp-3); }
.h { margin: 0; font-size: var(--fs-m); display: flex; align-items: center; gap: var(--sp-2); }
.row { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.row.end { justify-content: flex-end; }
.form { display: grid; gap: var(--sp-3); }
.wrap { overflow-x: auto; }
.error { color: var(--danger); }
</style>
