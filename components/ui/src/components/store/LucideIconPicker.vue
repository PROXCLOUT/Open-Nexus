<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import { ICONS } from './storeAdmin'

/** Lucide icon choice for a Store entry: a radio group of a curated set (keyboard: arrow keys, one tab stop). `modelValue` is the icon name ('' = none). */
defineProps<{ modelValue: string; label: string; hint?: string; help?: string }>()
const emit = defineEmits<{ 'update:modelValue': [name: string] }>()
const { t } = useI18n()
const id = useId()
const names = Object.keys(ICONS)
</script>

<template>
  <div class="picker" role="radiogroup" :aria-labelledby="`${id}-l`" :aria-describedby="`${id}-h`">
    <span :id="`${id}-l`" class="lbl">{{ label }}</span>
    <div class="grid">
      <label class="none" :class="{ on: !modelValue }">
        <input type="radio" :name="id" value="" :checked="!modelValue" @change="emit('update:modelValue', '')" />
        <span>{{ t('storeadmin.icon.none') }}</span>
      </label>
      <label v-for="n in names" :key="n" class="ic" :class="{ on: modelValue === n }" :title="n">
        <input type="radio" :name="id" :value="n" :checked="modelValue === n" :aria-label="n" @change="emit('update:modelValue', n)" />
        <component :is="ICONS[n]" :size="20" aria-hidden="true" />
      </label>
    </div>
    <p :id="`${id}-h`" class="hint">{{ hint }}</p>
    <HelpDisclosure v-if="help" :text="help" />
  </div>
</template>

<style scoped>
.picker { display: grid; gap: 0.3rem; }
.lbl { font-weight: 600; font-size: var(--fs-s); }
.grid { display: flex; flex-wrap: wrap; gap: var(--sp-1); }
.ic, .none { position: relative; display: grid; place-items: center; min-width: var(--touch); min-height: var(--touch); padding: 0 var(--sp-2); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text-2); cursor: pointer; }
.ic:hover, .none:hover { border-color: var(--accent); color: var(--text); }
.on { border-color: var(--accent); color: var(--accent); background: color-mix(in srgb, var(--accent) 10%, var(--surface)); }
input { position: absolute; inset: 0; opacity: 0; cursor: pointer; margin: 0; }
.ic:has(input:focus-visible), .none:has(input:focus-visible) { outline: 2px solid var(--accent); outline-offset: 2px; }
.hint { margin: 0; font-size: var(--fs-s); color: var(--text-2); }
</style>
