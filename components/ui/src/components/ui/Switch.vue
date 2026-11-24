<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import HelpDisclosure from './HelpDisclosure.vue'

defineProps<{ modelValue: boolean; label: string; hint?: string; help?: string; example?: string; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()
const { t } = useI18n()
const id = useId()
</script>

<template>
  <div class="sw">
    <button :id="id" type="button" role="switch" class="track" :aria-checked="modelValue" :aria-describedby="hint || example ? `${id}-h` : undefined" :disabled="disabled" @click="emit('update:modelValue', !modelValue)">
      <span class="thumb" />
    </button>
    <label :for="id" class="lbl">{{ label }}</label>
    <p v-if="hint || example" :id="`${id}-h`" class="hint">{{ hint }} <span v-if="example">{{ t('field.example') }} <code>{{ example }}</code></span></p>
    <div v-if="help" class="help"><HelpDisclosure :text="help" /></div>
  </div>
</template>

<style scoped>
.sw { display: grid; grid-template-columns: auto 1fr; column-gap: var(--sp-3); align-items: center; min-height: var(--touch); }
.track { position: relative; width: 2.5rem; height: 1.5rem; min-height: 0; /* simple mode raises every button to the touch size; the label is the larger tap target */ border-radius: 999px; border: 1px solid var(--border-strong); background: var(--surface-3); cursor: pointer; padding: 0; transition: background 0.12s; }
.track[aria-checked="true"] { background: var(--accent-fill); border-color: var(--accent-fill); }
.thumb { position: absolute; top: 2px; left: 2px; width: 1.1rem; height: 1.1rem; border-radius: 50%; background: #fff; box-shadow: var(--shadow-1); transition: transform 0.12s; }
.track[aria-checked="true"] .thumb { transform: translateX(1rem); }
.track:disabled { opacity: 0.5; cursor: not-allowed; }
.lbl { font-weight: 600; cursor: pointer; }
.help { grid-column: 2; }
.hint { grid-column: 2; margin: 0; color: var(--text-2); font-size: var(--fs-s); }
</style>
