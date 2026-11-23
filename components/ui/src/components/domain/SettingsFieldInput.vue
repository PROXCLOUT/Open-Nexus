<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Lock, Info } from 'lucide-vue-next'
import { LOCALES } from '@/i18n'
import { linesToList, listToLines } from '@/utils/settingsForm'
import Field from '@/components/ui/Field.vue'
import Switch from '@/components/ui/Switch.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import JsonField from '@/components/ui/JsonField.vue'
import type { S } from '@/api/types'

/**
 * One field of the global settings, rendered from its `SettingsField` schema entry. Texts come from the keys the API
 * delivers (`labelKey`, `hintKey`, `helpKey`, `exampleKey`); each field shows label, one-line hint, "Was ist das?" and an example.
 */
const props = defineProps<{ field: S['SettingsField']; modelValue: unknown; secretSet?: boolean; disabled?: boolean; error?: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: unknown] }>()
const { t, te } = useI18n()

const tx = (key: string, fallback = '') => (te(key) ? t(key) : fallback)
const label = computed(() => tx(props.field.labelKey, props.field.path))
const hint = computed(() => tx(props.field.hintKey))
const help = computed(() => tx(props.field.helpKey))
const example = computed(() => tx(props.field.exampleKey))
const options = computed(() => (props.field.options ?? []).map((o) => ({ value: o.value, label: tx(o.labelKey, o.value) })))
const localeOptions = LOCALES.map((l) => ({ value: l, label: t(`lang.${l}`) }))
const colorSample = '#2563EB'
const zones = typeof Intl !== 'undefined' && 'supportedValuesOf' in Intl ? (Intl as unknown as { supportedValuesOf: (k: string) => string[] }).supportedValuesOf('timeZone') : []

const str = computed(() => (props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue)))
const inputType = computed(() => ({ integer: 'number', number: 'number', time: 'time', email: 'email', url: 'url', secret: 'password' } as Record<string, string>)[props.field.type] ?? 'text')

function onText(e: Event) {
  const v = (e.target as HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement).value
  const type = props.field.type
  if (type === 'integer' || type === 'number') emit('update:modelValue', v === '' ? null : Number(v))
  else if (type === 'list' || type === 'cidr_list') emit('update:modelValue', linesToList(v))
  else if (type === 'secret') emit('update:modelValue', v === '' ? undefined : v)
  else emit('update:modelValue', v === '' && !props.field.required ? null : v)
}
const isMulti = computed(() => ['text', 'list', 'cidr_list'].includes(props.field.type))
const multiValue = computed(() => (props.field.type === 'text' ? str.value : listToLines(props.modelValue)))
const secretCleared = computed(() => props.modelValue === '')
const shownForSelect = computed(() => (props.field.type === 'locale' ? localeOptions : options.value))
</script>

<template>
  <div class="sf" :data-path="field.path">
    <Switch v-if="field.type === 'boolean'" :model-value="!!modelValue" :label="label" :hint="hint" :help="help" :example="example" :disabled="disabled" @update:model-value="emit('update:modelValue', $event)" />
    <JsonField v-else-if="field.type === 'object_list'" :model-value="modelValue" :label="label" :hint="hint" :help="help" :example="example" :rows="6" @update:model-value="emit('update:modelValue', $event ?? [])" />
    <Field v-else v-slot="{ id, describedby, invalid }" :label="label" :hint="hint" :help="help" :example="example" :error="error" :required="field.required">
      <select
        v-if="field.type === 'enum' || field.type === 'locale'" :id="id" class="control" :value="str" :disabled="disabled" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @change="onText"
      >
        <option v-if="!field.required" value="">{{ t('settings.unset') }}</option>
        <option v-for="o in shownForSelect" :key="o.value" :value="o.value">{{ o.label }}</option>
      </select>
      <div v-else-if="field.type === 'color'" class="color">
        <input type="color" class="swatch" :value="str || '#2563eb'" :disabled="disabled" :aria-label="label" @input="onText" />
        <input :id="id" class="control mono" :value="str" maxlength="7" :placeholder="colorSample" :disabled="disabled" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onText" />
      </div>
      <textarea
        v-else-if="isMulti" :id="id" class="control" :class="{ mono: field.type !== 'text' }" :rows="field.type === 'text' ? 4 : 3" :value="multiValue" :disabled="disabled"
        :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onText"
      />
      <div v-else-if="field.type === 'secret'" class="secret">
        <input
          :id="id" class="control" type="password" autocomplete="new-password" :value="typeof modelValue === 'string' ? modelValue : ''" :disabled="disabled || secretCleared"
          :placeholder="secretCleared ? t('settings.secret_cleared') : secretSet ? t('settings.secret_set') : t('settings.secret_unset')" :aria-describedby="describedby" @input="onText"
        />
        <Button v-if="secretSet && !disabled" size="s" variant="ghost" @click="emit('update:modelValue', secretCleared ? undefined : '')">{{ secretCleared ? t('settings.secret_keep') : t('settings.secret_clear') }}</Button>
      </div>
      <template v-else>
        <input
          :id="id" class="control" :class="{ mono: ['hostname', 'url'].includes(field.type) }" :type="inputType" :value="str" :disabled="disabled" :min="field.min ?? undefined" :max="field.max ?? undefined"
          :list="field.type === 'timezone' ? `${id}-tz` : undefined" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onText"
        />
        <datalist v-if="field.type === 'timezone'" :id="`${id}-tz`"><option v-for="z in zones" :key="z" :value="z" /></datalist>
      </template>
    </Field>
    <p v-if="field.reauth || field.appliesTo === 'new_only' || (error && field.type === 'boolean')" class="flags">
      <Badge v-if="field.reauth" :icon="Lock" tone="info">{{ t('settings.flag.reauth') }}</Badge>
      <Badge v-if="field.appliesTo === 'new_only'" :icon="Info">{{ t('settings.flag.new_only') }}</Badge>
      <span v-if="error && field.type === 'boolean'" class="err" role="alert">{{ error }}</span>
    </p>
  </div>
</template>

<style scoped>
.sf { display: grid; gap: var(--sp-1); min-width: 0; }
.flags { margin: 0; display: flex; gap: var(--sp-2); flex-wrap: wrap; align-items: center; }
.color { display: flex; gap: var(--sp-2); align-items: center; }
.swatch { width: 2.75rem; height: var(--control-h); padding: 2px; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); cursor: pointer; }
.secret { display: flex; gap: var(--sp-2); align-items: center; }
.secret .control { flex: 1; }
</style>
