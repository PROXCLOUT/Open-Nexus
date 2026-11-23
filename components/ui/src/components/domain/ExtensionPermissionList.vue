<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { KeyRound, Globe } from 'lucide-vue-next'

/** Permissions and network targets of an extension in plain words; unknown permission names are shown as written. */
defineProps<{ permissions: string[]; egress?: string[]; highlight?: string[] }>()
const { t, te } = useI18n()
const text = (p: string) => (te(`extension.permission.${p}`) ? t(`extension.permission.${p}`) : p)
</script>

<template>
  <ul class="plain perms" :aria-label="t('extension.permissions')">
    <li v-for="p in permissions" :key="p" :class="{ added: highlight?.includes(p) }">
      <KeyRound :size="14" aria-hidden="true" /> <span>{{ text(p) }}</span> <code class="small">{{ p }}</code>
    </li>
    <li v-for="e in egress ?? []" :key="e" :class="{ added: highlight?.includes(e) }"><Globe :size="14" aria-hidden="true" /> <span>{{ t('extension.egress_to') }}</span> <code class="small">{{ e }}</code></li>
    <li v-if="!permissions.length && !(egress ?? []).length" class="muted">{{ t('extension.no_permissions') }}</li>
  </ul>
</template>

<style scoped>
.perms { display: grid; gap: var(--sp-2); }
.perms li { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.perms li.added { border-color: var(--warn); background: color-mix(in srgb, var(--warn) 8%, var(--surface)); }
.perms svg { color: var(--text-2); flex: none; }
code { margin-left: auto; color: var(--text-2); }
</style>
