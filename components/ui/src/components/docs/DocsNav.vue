<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import { groupPages, docsUrl, type DocPage, type DocStatus } from './docsData'

const props = defineProps<{ pages: DocPage[]; activeId: string }>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()

const groups = computed(() => groupPages(props.pages))
const TONE: Record<DocStatus, Tone> = { available: 'ok', wip: 'warn', planned: 'info', info: 'neutral' }
</script>

<template>
  <nav class="docs-nav" :aria-label="t('docs.nav.label')">
    <section v-for="g in groups" :key="g.id" class="group">
      <h2>{{ t(`docs.section.${g.id}`) }}</h2>
      <ul>
        <li v-for="p in g.pages" :key="p.id">
          <router-link :to="docsUrl(p.id)" class="item" :class="{ on: p.id === activeId }" :aria-current="p.id === activeId ? 'page' : undefined" @click="emit('navigate')">
            <span class="name">{{ p.title }}</span>
            <Badge v-if="p.status && p.status !== 'info'" :tone="TONE[p.status]" class="st">{{ t(`docs.status.${p.status}`) }}</Badge>
          </router-link>
        </li>
      </ul>
    </section>
  </nav>
</template>

<style scoped>
.group + .group { margin-top: var(--sp-4); }
h2 { margin: 0 0 var(--sp-1); padding: 0 var(--sp-3); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); }
ul { list-style: none; margin: 0; padding: 0; }
.item { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); min-height: 2.25rem; padding: var(--sp-1) var(--sp-3); border-radius: var(--radius-s); color: var(--text-2); text-decoration: none; font-size: var(--fs-s); }
.item:hover { background: var(--surface-2); color: var(--text); }
.item.on { background: var(--accent-soft); color: var(--accent); font-weight: 650; }
.item:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.name { overflow-wrap: anywhere; }
.st { flex: none; line-height: 1.25rem; }
</style>
