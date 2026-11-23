<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeft } from 'lucide-vue-next'
import { useContextNav } from '@/composables/useContextNav'
import { sectionPath, type ObjectRef } from '@/navContext'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import NavLink from './NavLink.vue'

/** Object level: "← Zurück zu <Eltern>", the object (name + status) and its sections instead of tabs. */
const props = defineProps<{ object: ObjectRef; collapsed?: boolean; large?: boolean }>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()
const { context, config, sections, current, back, backLabel, object } = useContextNav(() => props.object)
const kind = computed(() => (config.value ? t(config.value.kind) : ''))
</script>

<template>
  <nav v-if="context && config && back" :aria-label="t('nav.ctx.sections', { name: object?.name ?? kind })" class="ctx" :class="{ collapsed, large }">
    <RouterLink :to="back.to" class="back" :title="collapsed ? backLabel : undefined" @click="emit('navigate')">
      <ArrowLeft :size="large ? 22 : 18" aria-hidden="true" />
      <span :class="{ 'sr-only': collapsed }">{{ backLabel }}</span>
    </RouterLink>

    <header v-if="!collapsed" class="obj">
      <span class="kind">{{ kind }}</span>
      <strong class="name">{{ object?.name ?? t('common.loading') }}</strong>
      <span v-if="object?.status" class="st">
        <ProjectBadge v-if="object.status.badge === 'project'" :family="object.status.kind as 'project'" :value="object.status.value" />
        <StatusBadge v-else :kind="object.status.kind" :value="object.status.value" />
      </span>
    </header>

    <ul class="plain list">
      <li v-for="s in sections" :key="s.id">
        <NavLink
          :to="sectionPath(context.type, context.id, s.id)" :icon="s.icon" :label="t(`${config.labelPrefix}.${s.id}`)" :active="current === s.id" :collapsed="collapsed"
          :count="object?.counts?.[s.id]" :dot="object?.dots?.[s.id]" @navigate="emit('navigate')"
        />
      </li>
    </ul>
  </nav>
</template>

<style scoped>
.ctx { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--sp-3); padding: var(--sp-3) var(--sp-3) var(--sp-2); align-content: start; }
.back { display: flex; align-items: center; gap: var(--sp-2); min-height: 2.5rem; padding: 0.4rem var(--sp-3); border-radius: var(--radius); color: var(--text-2); font-weight: 600; text-decoration: none; background: var(--surface-2); transition: background var(--ease), color var(--ease); }
.back:hover { background: var(--surface-3); color: var(--text); }
.back span { min-width: 0; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; line-height: 1.25; overflow-wrap: anywhere; }
.large .back { min-height: 3.25rem; font-size: var(--fs-l); background: var(--accent-soft); color: var(--accent); }
.collapsed .back { justify-content: center; padding: 0; min-height: var(--touch); }
.obj { display: grid; gap: 0.15rem; padding: var(--sp-2) var(--sp-3) var(--sp-3); border-bottom: 1px solid var(--border); justify-items: start; }
.kind { font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); font-weight: 650; }
.name { font-size: var(--fs-l); line-height: 1.25; overflow-wrap: anywhere; letter-spacing: -0.01em; }
.st { margin-top: 0.25rem; }
.list { display: grid; gap: 2px; }
</style>
