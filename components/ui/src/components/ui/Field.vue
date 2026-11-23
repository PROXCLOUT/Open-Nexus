<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import HelpDisclosure from './HelpDisclosure.vue'

/**
 * Label + explanation + error around any control; the control gets `id` and `describedby` from the slot scope.
 * `hint`: short text, always visible. `help`: longer explanation behind a "Was ist das?" button. `example`: shown as "Beispiel: …".
 */
defineProps<{ label: string; hint?: string; help?: string; example?: string; error?: string; required?: boolean }>()
const { t } = useI18n()
const id = useId()
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}<span v-if="required" class="req" aria-hidden="true"> *</span></label>
    <slot :id="id" :describedby="`${id}-d`" :invalid="!!error" />
    <div :id="`${id}-d`" class="d" :class="{ err: !!error }" :role="error ? 'alert' : undefined">
      <span v-if="error || hint">{{ error || hint }}</span>
      <span v-if="example && !error">{{ t('field.example') }} <code>{{ example }}</code></span>
    </div>
    <HelpDisclosure v-if="help" :text="help" />
  </div>
</template>

<style scoped>
.field { display: grid; gap: 0.3rem; align-content: start; min-width: 0; }
label { font-weight: 600; font-size: var(--fs-s); }
.req { color: var(--danger); }
.d { display: grid; gap: 2px; font-size: var(--fs-s); color: var(--text-2); }
.d:empty { display: none; }
code { font-size: 0.95em; background: var(--surface-2); border-radius: var(--radius-s); padding: 0 0.3em; color: var(--text); overflow-wrap: anywhere; }
.d.err { color: var(--danger); font-weight: 600; }
</style>
