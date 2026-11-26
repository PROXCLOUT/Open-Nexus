<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LinksEditor from './LinksEditor.vue'
import { INPUT_TYPES, newInput, type InputField } from './storeAdmin'

/**
 * Form builder for the inputs a customer fills in when installing (ADR-0018). Each input becomes an environment variable `key` of the
 * scripts; `password` is a secret: stored encrypted, never logged, redacted in the output.
 */
const model = defineModel<InputField[]>({ required: true })
const { t } = useI18n()

const add = () => model.value.push(newInput())
const remove = (i: number) => model.value.splice(i, 1)
function move(i: number, d: -1 | 1) {
  const j = i + d
  if (j < 0 || j >= model.value.length) return
  const [x] = model.value.splice(i, 1)
  model.value.splice(j, 0, x)
}
const keyError = (f: InputField, i: number) => {
  if (!f.key) return t('storeadmin.inputs.key_required')
  if (!/^[A-Z][A-Z0-9_]{0,63}$/.test(f.key)) return t('storeadmin.inputs.key_invalid')
  return model.value.findIndex((o) => o.key === f.key) !== i ? t('storeadmin.inputs.key_duplicate') : undefined
}
const options = (f: InputField) => (f.options ?? []).join('\n')
const setOptions = (f: InputField, text: string) => { f.options = text.split('\n').map((s) => s.trim()).filter(Boolean) }
const setDefault = (f: InputField, v: string) => { f.default = v === '' ? null : f.type === 'number' ? v : v }
</script>

<template>
  <div class="stack">
    <EmptyState v-if="!model.length" :title="t('storeadmin.inputs.empty')" :text="t('storeadmin.inputs.empty_hint')">
      <Button variant="primary" :icon="Plus" @click="add">{{ t('storeadmin.inputs.add') }}</Button>
    </EmptyState>
    <fieldset v-for="(f, i) in model" :key="i" class="input">
      <legend>{{ f.label || f.key || t('storeadmin.inputs.new') }}</legend>
      <div class="bar">
        <IconButton :icon="ArrowUp" :label="t('storeadmin.inputs.up')" :disabled="i === 0" @click="move(i, -1)" />
        <IconButton :icon="ArrowDown" :label="t('storeadmin.inputs.down')" :disabled="i === model.length - 1" @click="move(i, 1)" />
        <IconButton :icon="Trash2" :label="t('storeadmin.inputs.remove')" @click="remove(i)" />
      </div>
      <div class="form-row">
        <TextField
          v-model="f.key" mono required :label="t('storeadmin.inputs.key')" :error="keyError(f, i)" :hint="t('storeadmin.inputs.key_hint')"
          :help="t('storeadmin.inputs.key_help')" example="SITE_TITLE"
        />
        <SelectField
          v-model="f.type" required :label="t('storeadmin.inputs.type')" :options="INPUT_TYPES.map((x) => ({ value: x, label: t(`storeadmin.inputs.type.${x}`) }))"
          :hint="t('storeadmin.inputs.type_hint')" :help="t('storeadmin.inputs.type_help')" :example="t('storeadmin.inputs.type_example')"
        />
      </div>
      <TextField
        v-model="f.label" required :label="t('storeadmin.inputs.label')" :hint="t('storeadmin.inputs.label_hint')" :help="t('storeadmin.inputs.label_help')"
        :example="t('storeadmin.inputs.label_example')"
      />
      <TextField
        :model-value="f.hint" :label="t('storeadmin.inputs.hint')" :hint="t('storeadmin.inputs.hint_hint')" :help="t('storeadmin.inputs.hint_help')"
        :example="t('storeadmin.inputs.hint_example')" @update:model-value="f.hint = $event"
      />
      <TextField
        :model-value="f.help" multiline :rows="2" :label="t('storeadmin.inputs.help')" :hint="t('storeadmin.inputs.help_hint')" :help="t('storeadmin.inputs.help_help')"
        :example="t('storeadmin.inputs.help_example')" @update:model-value="f.help = $event"
      />
      <LinksEditor v-model="f.links" />
      <TextField
        :model-value="f.example" :label="t('storeadmin.inputs.example')" :hint="t('storeadmin.inputs.example_hint')" :help="t('storeadmin.inputs.example_help')"
        :example="t('storeadmin.inputs.example_example')" @update:model-value="f.example = $event"
      />
      <TextField
        v-if="f.type === 'select'" :model-value="options(f)" multiline :rows="3" required :label="t('storeadmin.inputs.options')" :hint="t('storeadmin.inputs.options_hint')"
        :help="t('storeadmin.inputs.options_help')" :example="t('storeadmin.inputs.options_example')" @update:model-value="setOptions(f, $event)"
      />
      <div class="form-row">
        <Switch
          v-model="f.required" :label="t('storeadmin.inputs.required')" :hint="t('storeadmin.inputs.required_hint')" :help="t('storeadmin.inputs.required_help')"
          :example="t('storeadmin.inputs.required_example')"
        />
        <Switch
          v-if="f.type !== 'password' && f.default != null && f.default !== ''" :model-value="f.hidden === true" :label="t('storeadmin.inputs.hidden')" :hint="t('storeadmin.inputs.hidden_hint')"
          :help="t('storeadmin.inputs.hidden_help')" :example="t('storeadmin.inputs.hidden_example')" @update:model-value="f.hidden = $event"
        />
        <Switch
          v-if="f.type === 'bool'" :model-value="f.default === true" :label="t('storeadmin.inputs.default')" :hint="t('storeadmin.inputs.default_bool_hint')"
          @update:model-value="f.default = $event"
        />
        <TextField
          v-else-if="f.type !== 'password'" :model-value="f.default == null ? '' : String(f.default)" :type="f.type === 'number' ? 'number' : 'text'" :label="t('storeadmin.inputs.default')"
          :hint="t('storeadmin.inputs.default_hint')" :help="t('storeadmin.inputs.default_help')" :example="t('storeadmin.inputs.default_example')" @update:model-value="setDefault(f, $event)"
        />
        <p v-else class="muted small">{{ t('storeadmin.inputs.password_note') }}</p>
      </div>
    </fieldset>
    <div v-if="model.length"><Button :icon="Plus" @click="add">{{ t('storeadmin.inputs.add') }}</Button></div>
  </div>
</template>

<style scoped>
.input { display: grid; gap: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius-l); padding: var(--sp-4); margin: 0; min-width: 0; background: var(--surface); }
legend { font-weight: 700; padding: 0 var(--sp-2); }
.bar { display: flex; gap: var(--sp-1); justify-content: flex-end; }
</style>
