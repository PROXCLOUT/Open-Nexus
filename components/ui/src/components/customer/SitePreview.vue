<script setup lang="ts">
import { computed, type Component } from 'vue'
import { useI18n } from 'vue-i18n'

/** Live preview while typing: a small browser window with the site name, its type and the beginning of the address it will get. */
const props = defineProps<{ name: string; icon: Component; kind: string; parent?: string }>()
const { t } = useI18n()
const slug = computed(() => props.name.trim().toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, ''))
const address = computed(() => `https://${slug.value || t('cust.new.preview_placeholder')}${props.parent ? `.${props.parent}` : ''}…`)
</script>

<template>
  <figure class="prev" :aria-label="t('cust.new.preview_label')">
    <div class="bar" aria-hidden="true"><i /><i /><i /><span class="url">{{ address }}</span></div>
    <div class="page">
      <span class="ic" aria-hidden="true"><component :is="icon" :size="28" /></span>
      <strong class="nm">{{ name.trim() || t('cust.new.preview_name') }}</strong>
      <span class="kd">{{ kind }}</span>
    </div>
    <figcaption>{{ t('cust.new.preview_hint', { address }) }}</figcaption>
  </figure>
</template>

<style scoped>
.prev { margin: 0; border: 1px solid var(--border-strong); border-radius: var(--radius); overflow: hidden; background: var(--surface); }
.bar { display: flex; align-items: center; gap: 0.35rem; padding: var(--sp-2) var(--sp-3); background: var(--surface-3); }
.bar i { width: 0.6rem; height: 0.6rem; border-radius: 50%; background: var(--border-strong); flex: none; }
.url { margin-left: var(--sp-2); flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: 0.2rem var(--sp-3); border-radius: 999px; background: var(--surface); font-size: var(--fs-s); color: var(--text-2); }
.page { display: grid; justify-items: center; gap: var(--sp-1); padding: var(--sp-5) var(--sp-3); background: linear-gradient(160deg, var(--accent-soft), var(--surface)); text-align: center; }
.ic { display: grid; place-items: center; width: 3.5rem; height: 3.5rem; border-radius: 50%; background: var(--surface); color: var(--accent); }
.nm { font-size: var(--fs-l); overflow-wrap: anywhere; }
.kd { color: var(--text-2); font-size: var(--fs-s); }
figcaption { padding: var(--sp-2) var(--sp-3); font-size: var(--fs-s); color: var(--text-2); border-top: 1px solid var(--border); overflow-wrap: anywhere; }
</style>
