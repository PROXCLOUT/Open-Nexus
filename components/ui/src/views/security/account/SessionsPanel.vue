<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Laptop, LogOut, ShieldCheck } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import type { S } from '@/api/types'

/** Where am I signed in? Ending a session works immediately; the current session is ended by signing out. */
const { t } = useI18n()
const { push } = useToasts()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/me/sessions', { params: { query: query({ perPage: 50 }) } })).then((r) => r.items))
const ending = ref<S['Session'] | null>(null)
const endingOthers = ref(false)
const device = (s: S['Session']) => [s.device.label ?? s.device.browser, s.device.os].filter(Boolean).join(' · ') || t('session.unknown_device')
const end = (s: S['Session']) => async () => {
  await unwrap(api.DELETE('/me/sessions/{sessionId}', { params: { path: { sessionId: s.id } } }))
  push(t('session.ended'))
  void reload()
}
async function endOthers() {
  await unwrap(api.POST('/me/sessions/revoke-others'))
  push(t('session.others_ended'))
  void reload()
}
</script>

<template>
  <Card :title="t('session.title')">
    <template #actions><Button :icon="LogOut" :disabled="(data?.length ?? 0) < 2" @click="endingOthers = true">{{ t('session.end_others') }}</Button></template>
    <p class="muted">{{ t('session.intro.simple') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="3" @retry="reload">
      <ul v-if="data" class="plain list">
        <li v-for="s in data" :key="s.id">
          <Laptop :size="20" aria-hidden="true" />
          <div class="grow">
            <strong>{{ device(s) }}</strong>
            <Badge v-if="s.current" tone="info">{{ t('session.this_device') }}</Badge>
            <Badge v-if="s.mfa" tone="ok" :icon="ShieldCheck">{{ t('session.mfa_checked') }}</Badge>
            <div class="small muted">{{ s.ip }}<template v-if="s.country"> · {{ s.country }}</template> · {{ t('session.last_seen', { when: formatDate(s.lastSeenAt) }) }}</div>
          </div>
          <Button v-if="!s.current" size="s" variant="ghost" :icon="LogOut" @click="ending = s">{{ t('session.end') }}</Button>
        </li>
      </ul>
    </LoadState>
  </Card>
  <ConfirmDialog v-if="ending" :title="t('session.end')" :text="t('session.end_text', { device: device(ending) })" :confirm-label="t('session.end')" danger :action="end(ending)" @close="ending = null" @done="ending = null" />
  <ConfirmDialog v-if="endingOthers" :title="t('session.end_others')" :text="t('session.end_others_text')" :confirm-label="t('session.end_others')" danger :action="endOthers" @close="endingOthers = false" @done="endingOthers = false" />
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); }
.list li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.grow { flex: 1; min-width: 0; display: flex; flex-wrap: wrap; gap: var(--sp-1) var(--sp-2); align-items: center; }
.grow > div { flex-basis: 100%; }
p { margin-block: 0 var(--sp-2); }
</style>
