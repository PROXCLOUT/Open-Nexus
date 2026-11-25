<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Server } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import Button from '@/components/ui/Button.vue'

/**
 * "Es ist noch kein Mail-Server eingerichtet": operators get the button that sets up the local server
 * (POST /mail/servers/local, job `mail.server_create`), customers a hint to ask their operator.
 */
const emit = defineEmits<{ done: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { run } = useJobAction()
const busy = ref(false)

async function setup() {
  busy.value = true
  try {
    await run(() => unwrap(api.POST('/mail/servers/local', { body: {} })), t('mail.server.setup_started'), () => emit('done'))
  } finally { busy.value = false }
}
</script>

<template>
  <div class="notice" role="status">
    <Server :size="20" class="ic" aria-hidden="true" />
    <div class="body">
      <strong>{{ t('mail.no_server.title') }}</strong>
      <p class="muted">{{ can('mailserver.manage') ? t('mail.no_server.operator') : t('mail.no_server.customer') }}</p>
      <Button v-if="can('mailserver.manage')" variant="primary" :icon="Server" :disabled="busy" @click="setup">{{ t('mail.server.setup') }}</Button>
    </div>
  </div>
</template>

<style scoped>
.notice { display: flex; gap: var(--sp-3); padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-m, 8px); background: var(--surface-2, transparent); align-items: flex-start; }
.ic { color: var(--text-3); flex: none; margin-top: 2px; }
.body { display: grid; gap: var(--sp-2); justify-items: start; }
.body p { margin: 0; }
</style>
