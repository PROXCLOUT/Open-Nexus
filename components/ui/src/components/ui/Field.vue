<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleHelp } from 'lucide-vue-next'

/** Label + hint + error around any control; the control gets `id` and `describedby` from the slot scope.
 *  `help` is a longer explanation behind a real toggle button ("Was ist das?"), `example` a short "Beispiel: …". */
defineProps<{ label: string; hint?: string; help?: string; example?: string; error?: string; required?: boolean }>()
const id = useId()
const open = ref(false)
const { t } = useI18n()
</script>

<template>
  <div class="field">
    <div class="lrow">
      <label :for="id">{{ label }}<span v-if="required" class="req" aria-hidden="true"> *</span></label>
      <button v-if="help" type="button" class="what" :aria-expanded="open" :aria-controls="`${id}-h`" @click="open = !open"><CircleHelp :size="14" aria-hidden="true" /> {{ t('cust.field.what_is_this') }}</button>
    </div>
    <p v-if="help" v-show="open" :id="`${id}-h`" class="help">{{ help }}</p>
    <slot :id="id" :describedby="`${id}-d`" :invalid="!!error" />
    <p :id="`${id}-d`" class="d" :class="{ err: !!error }" :role="error ? 'alert' : undefined">{{ error || hint }}</p>
    <p v-if="example && !error" class="ex">{{ t('cust.field.example', { text: example }) }}</p>
  </div>
</template>

<style scoped>
.field { display: grid; gap: 0.3rem; align-content: start; min-width: 0; }
label { font-weight: 600; font-size: var(--fs); }
.lrow { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); flex-wrap: wrap; }
.what { display: inline-flex; align-items: center; gap: 0.25rem; min-height: var(--touch); margin-block: calc(var(--sp-2) * -1); padding: 0 var(--sp-2); border: 0; background: transparent; color: var(--accent); font: inherit; font-size: var(--fs-s); font-weight: 600; cursor: pointer; border-radius: var(--radius-s); }
.what:hover { text-decoration: underline; }
.what:focus-visible { outline: 2px solid var(--focus); outline-offset: 1px; }
.help { margin: 0; padding: var(--sp-3); background: var(--accent-soft); border-radius: var(--radius); font-size: var(--fs-s); }
.req { color: var(--danger); }
.d { margin: 0; font-size: var(--fs-s); color: var(--text-2); }
.d:empty { display: none; }
.d.err { color: var(--danger); font-weight: 600; }
.ex { margin: 0; font-size: var(--fs-s); color: var(--text-2); font-style: italic; }
</style>
