<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle, Stethoscope } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import type { S } from '@/api/types'

/** Serverdetails (Adapter, Relay, PTR, Diagnose) und Funktionspruefung mit Einzelergebnissen. */
const props = defineProps<{ server: S['MailServer'] }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t, te } = useI18n()

const result = ref<S['MailServerCheck']>()
const busy = ref(false)
const error = ref('')

async function check() {
  busy.value = true
  error.value = ''
  try {
    result.value = await unwrap(api.POST('/mail/servers/{mailServerId}/check', { params: { path: { mailServerId: props.server.id } } }))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const checkLabel = (id: string) => (te(`mailadmin.check.${id}`) ? t(`mailadmin.check.${id}`) : id)
const diagnosis = () => result.value?.diagnosis ?? props.server.diagnosis ?? null
</script>

<template>
  <Dialog :title="server.name" size="l" @close="emit('close')">
    <dl class="info">
      <div><dt>{{ t('mailadmin.field.hostname') }}</dt><dd><code>{{ server.hostname }}</code></dd></div>
      <div><dt>{{ t('mailadmin.col.type') }}</dt><dd>{{ t(`mailadmin.type.${server.type}`) }}</dd></div>
      <div><dt>{{ t('mailadmin.detail.ip') }}</dt><dd>{{ server.publicIp ?? '–' }}</dd></div>
      <div><dt>{{ t('mailadmin.detail.engine') }}</dt><dd>{{ server.engine ? t(`mailadmin.engine.${server.engine}`) : '–' }}</dd></div>
      <div><dt>{{ t('mailadmin.field.relay_mode') }}</dt><dd>{{ t(`mailadmin.relay.${server.relay.mode}`) }}<template v-if="server.relay.host"> · {{ server.relay.host }}:{{ server.relay.port ?? '' }}</template></dd></div>
      <div><dt>{{ t('mailadmin.field.send_limit') }}</dt><dd>{{ server.sendLimitPerHour ?? '–' }}</dd></div>
      <div><dt>{{ t('mailadmin.col.ptr') }}</dt><dd>{{ server.ptr ? t(`mailadmin.ptr.${server.ptr.status}`) : '–' }}<template v-if="server.ptr?.found"> · {{ server.ptr.found }}</template></dd></div>
      <div><dt>{{ t('mailadmin.detail.created') }}</dt><dd>{{ formatDate(server.createdAt) }}</dd></div>
    </dl>
    <DiagnosisCard v-if="diagnosis()" :diagnosis="diagnosis()!" @done="emit('changed')" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <section v-if="result" :aria-label="t('mailadmin.check.title')">
      <h3>{{ t('mailadmin.check.title') }} <span class="small muted">{{ formatDate(result.checkedAt, 'short') }}</span></h3>
      <ul class="checks">
        <li v-for="c in result.checks" :key="c.id">
          <component :is="c.ok ? CheckCircle2 : XCircle" :size="16" :class="c.ok ? 'ok' : 'err'" aria-hidden="true" />
          <span><strong>{{ checkLabel(c.id) }}</strong> <span class="sr-only">{{ c.ok ? t('mailadmin.check.passed') : t('mailadmin.check.failed') }}</span>
            <span v-if="c.detail" class="small muted"> · {{ c.detail }}</span></span>
        </li>
      </ul>
    </section>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.close') }}</Button>
      <Button variant="primary" :icon="Stethoscope" :busy="busy" @click="check">{{ t('mailadmin.check.run') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.info { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--sp-3); margin: 0; }
.info dt { color: var(--text-2); font-size: var(--fs-s); }
.info dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
h3 { font-size: var(--fs); margin: 0 0 var(--sp-2); }
.checks { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.checks li { display: flex; gap: var(--sp-2); align-items: flex-start; }
.checks svg { flex: none; margin-top: 0.15rem; }
.ok { color: var(--ok); }
</style>
