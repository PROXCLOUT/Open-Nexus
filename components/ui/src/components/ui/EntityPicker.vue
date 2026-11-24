<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus } from 'lucide-vue-next'
import { errorMessage } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { NEW_VALUE, useEntityPicker } from '@/composables/useEntityPicker'
import SelectField, { type Option } from './SelectField.vue'
import Button from './Button.vue'
import { CREATE_CAPABILITY, CREATE_DIALOG, dialogProps, idOfCreated, loadEntities, type EntityKind } from './entityKinds'

/**
 * The one picker for Kunde, Abonnement, Projekt and Umgebung. It loads its own options, offers "+ Neu …" as last option
 * (only with the capability to create that kind) and opens the create dialog on top of the current dialog; after success the
 * new item is selected and nothing else on the page is touched. `createWith` swaps in another create dialog
 * (it must emit `created(id)` or `saved({ id })` and `close`).
 */
const props = defineProps<{
  kind: EntityKind
  modelValue: string
  label: string
  hint?: string
  help?: string
  example?: string
  required?: boolean
  disabled?: boolean
  /** Text of the empty option ("Bitte wählen"); without it there is no empty option */
  empty?: string
  customerId?: string
  subscriptionId?: string
  projectId?: string
  /** Narrows the loaded items (e.g. only active projects) */
  filter?: (item: never) => boolean
  labelOf?: (item: never) => string
  createWith?: Component
  /** Hides "+ Neu …" (e.g. read-only filters) */
  noCreate?: boolean
  /** Pick the first item when the current value is not in the list */
  autoSelect?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [id: string]; loaded: [items: unknown[]]; created: [id: string] }>()
const { t } = useI18n()
const { can } = useAuth()

const options = ref<Option[]>([])
const items = ref<unknown[]>([])
const loading = ref(true)
const loadError = ref('')

const scope = computed(() => ({ customerId: props.customerId, subscriptionId: props.subscriptionId, projectId: props.projectId }))
const allowed = computed(() => !props.noCreate && can(CREATE_CAPABILITY[props.kind]) && (props.kind !== 'environment' || !!props.projectId))

async function reload() {
  loading.value = true
  try {
    const res = await loadEntities(props.kind, scope.value, props.filter)
    items.value = res.items
    options.value = props.labelOf ? res.items.map((i) => ({ value: (i as { id: string }).id, label: props.labelOf!(i as never) })) : res.options
    loadError.value = ''
  } catch (e) {
    items.value = []
    options.value = []
    loadError.value = errorMessage(e)
  } finally {
    loading.value = false
  }
  if (props.autoSelect && props.modelValue && !options.value.some((o) => o.value === props.modelValue)) emit('update:modelValue', '')
  if (props.autoSelect && !props.modelValue && options.value.length) emit('update:modelValue', options.value[0].value)
  emit('loaded', items.value)
}

const picker = useEntityPicker({
  setModel: (v) => emit('update:modelValue', v),
  reload,
  canCreate: () => allowed.value,
})
const { creating, resetKey } = picker

const shown = computed<Option[]>(() => (allowed.value ? [...options.value, { value: NEW_VALUE, label: `+ ${t(`picker.new.${props.kind}`)}` }] : options.value))
const noneYet = computed(() => allowed.value && !loading.value && !options.value.length)

const asyncDialogs = new Map<EntityKind, Component>()
const dialog = computed<Component>(() => {
  if (props.createWith) return props.createWith
  let c = asyncDialogs.get(props.kind)
  if (!c) { c = defineAsyncComponent(CREATE_DIALOG[props.kind]); asyncDialogs.set(props.kind, c) }
  return c
})

async function onCreated(payload: unknown) {
  const id = idOfCreated(payload)
  await picker.created(id)
  emit('created', id)
}

watch(() => [props.customerId, props.subscriptionId, props.projectId], () => { void reload() })
onMounted(reload)
defineExpose({ reload })
</script>

<template>
  <div class="entity-picker">
    <SelectField
      :key="resetKey" :model-value="modelValue" :label="label" :options="shown" :disabled="disabled || loading" :required="required" :empty="empty"
      :hint="loadError || hint" :help="help" :example="example" :error="loadError || undefined" @update:model-value="picker.choose"
    />
    <p v-if="noneYet" class="none">
      <span class="muted">{{ t(`picker.none.${kind}`) }}</span>
      <Button size="s" variant="secondary" :icon="Plus" @click="picker.open()">{{ t(`picker.new.${kind}`) }}</Button>
    </p>
    <Teleport v-if="creating" to="body">
      <component
        :is="dialog" v-bind="dialogProps(kind, scope, onCreated)" @close="picker.close()" @created="onCreated" @saved="onCreated"
      />
    </Teleport>
  </div>
</template>

<style scoped>
.entity-picker { display: grid; gap: var(--sp-2); min-width: 0; }
.none { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0; font-size: var(--fs-s); }
</style>
