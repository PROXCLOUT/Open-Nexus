<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { FolderKanban, Layers, Server, Database, Globe } from 'lucide-vue-next'
import { MENTION_TYPES, type Mention, type MentionType } from '@/composables/assistantMentions'

/** The list that opens when the person types `@`: kinds as filter, results as a listbox (arrow keys and Enter are handled by the input). */
defineProps<{ items: Mention[]; active: number; loading: boolean; filter: MentionType | null }>()
const emit = defineEmits<{ pick: [Mention]; filter: [MentionType | null] }>()
const { t } = useI18n()
const icons = { project: FolderKanban, environment: Layers, service: Server, database: Database, domain: Globe } as const
</script>

<template>
  <div class="picker" role="presentation" @mousedown.prevent>
    <div class="kinds" role="group" :aria-label="t('assistant.mention_title', { at: '@' })">
      <button type="button" :class="{ on: filter === null }" :aria-pressed="filter === null" @click="emit('filter', null)">{{ t('assistant.mention_all') }}</button>
      <button v-for="k in MENTION_TYPES" :key="k" type="button" :class="{ on: filter === k }" :aria-pressed="filter === k" @click="emit('filter', k)">{{ t(`assistant.mention_type.${k}`) }}</button>
    </div>
    <ul id="asst-mentions" class="plain" role="listbox" :aria-label="t('assistant.mention_title', { at: '@' })">
      <li v-for="(m, i) in items" :id="`asst-mention-${i}`" :key="m.type + m.id" role="option" :aria-selected="i === active" :class="{ active: i === active }" @click="emit('pick', m)">
        <component :is="icons[m.type]" :size="14" aria-hidden="true" />
        <span class="name">{{ m.label }}</span>
        <span class="kind faint">{{ m.hint ? `${t(`assistant.mention_type.${m.type}`)} · ${m.hint}` : t(`assistant.mention_type.${m.type}`) }}</span>
      </li>
      <li v-if="!items.length" class="empty faint" role="option" aria-selected="false" aria-disabled="true">{{ loading ? t('common.loading') : t('assistant.mention_none') }}</li>
    </ul>
  </div>
</template>

<style scoped>
.picker { background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius); box-shadow: 0 -8px 24px rgb(0 0 0 / 0.22); overflow: hidden; }
.kinds { display: flex; gap: 2px; padding: var(--sp-1); border-bottom: 1px solid var(--border); overflow-x: auto; }
.kinds button { font: inherit; font-size: 0.8rem; white-space: nowrap; color: var(--text-2); background: transparent; border: 0; border-radius: var(--radius-s, 4px); padding: 0.2rem 0.5rem; cursor: pointer; }
.kinds button:hover { background: var(--surface-2); }
.kinds button.on { background: var(--accent-soft); color: var(--accent); }
ul { max-height: 13rem; overflow: auto; }
li { display: flex; align-items: center; gap: var(--sp-2); padding: 0.4rem var(--sp-3); cursor: pointer; min-height: 2.2rem; }
li.active, li:hover { background: var(--surface-2); }
li.active { box-shadow: inset 2px 0 0 var(--accent); }
li svg { flex: none; color: var(--text-3); }
.name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.kind { margin-left: auto; font-size: 0.75rem; white-space: nowrap; }
.empty { cursor: default; }
</style>
