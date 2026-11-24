<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Table2, DatabaseZap, ExternalLink, Square } from 'lucide-vue-next'
import { useDbAdmin } from '@/composables/useDbAdmin'
import { formatDate } from '@/utils/format'
import { isSessionActive, toolForEngine } from '@/utils/dbadmin'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'

/** "Open in phpMyAdmin / Adminer": signs in by itself, the password is never shown; the session ends by itself or with "End session". */
const props = defineProps<{ serviceId: string; engine: string; disabled?: boolean }>()
const { t } = useI18n()
const { session, busy, open, stop } = useDbAdmin(() => props.serviceId)
const readOnly = ref(false)
const tool = computed(() => toolForEngine(props.engine))
const active = computed(() => isSessionActive(session.value) ? session.value : null)
const toolName = computed(() => (tool.value === 'adminer' ? 'Adminer' : 'phpMyAdmin'))
</script>

<template>
  <section v-if="tool" class="dbadmin" :aria-label="t('services.dbadmin.title', { tool: toolName })">
    <h3 class="h">{{ t('services.dbadmin.title', { tool: toolName }) }}</h3>
    <p class="small muted">{{ t('services.dbadmin.what', { tool: toolName }) }}</p>
    <ul class="small muted plain stack-s">
      <li>{{ t('services.dbadmin.login_auto') }}</li>
      <li>{{ t('services.dbadmin.password_never') }}</li>
      <li>{{ t('services.dbadmin.only_this') }}</li>
    </ul>
    <Switch v-model="readOnly" :label="t('services.dbadmin.read_only')" :hint="t('services.dbadmin.read_only_hint')" :example="t('services.dbadmin.read_only_example')" :disabled="busy || disabled" />
    <div class="row">
      <Button variant="primary" :icon="tool === 'adminer' ? DatabaseZap : Table2" :disabled="busy || disabled" @click="open(readOnly)">{{ t('services.dbadmin.open', { tool: toolName }) }}</Button>
    </div>
    <div v-if="active" class="row session" role="status">
      <span>{{ t('services.dbadmin.active_until', { date: formatDate(active.expiresAt, 'long') }) }}<template v-if="active.readOnly"> · {{ t('services.dbadmin.read_only_badge') }}</template></span>
      <a :href="active.url" target="_blank" rel="noopener noreferrer">{{ t('services.dbadmin.reopen') }} <ExternalLink :size="12" aria-hidden="true" /></a>
      <Button size="s" variant="ghost" :icon="Square" :disabled="busy" @click="stop()">{{ t('services.dbadmin.end') }}</Button>
    </div>
  </section>
</template>

<style scoped>
.dbadmin { display: grid; gap: var(--sp-3); margin-top: var(--sp-4); padding-top: var(--sp-4); border-top: 1px solid var(--border); }
.h { margin: 0; font-size: var(--fs-m); }
.session { gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
</style>
