<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import Advanced from '@/components/Advanced.vue'
import PlanConfirm from '@/components/PlanConfirm.vue'
import MaintenanceSettings from '@/components/MaintenanceSettings.vue'
import type { Channel, UpdateStatus } from '@/api/types'

const { t, d, locale } = useI18n()
const { me } = useAuth()
const { push } = useToasts()

const { data: status, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/updates')))
const canUpdate = computed(() => me.value?.capabilities.includes('system.update') ?? false)
const channels: Channel[] = ['stable', 'candidate', 'edge']
const busy = ref(false)
const applying = ref(false)

// Release notes: user's language, then English, then German.
const notes = computed(() => {
  const n = status.value?.available?.notes
  return n ? (n[locale.value] ?? n.en ?? n.de ?? '') : ''
})

async function run(action: () => Promise<UpdateStatus>) {
  busy.value = true
  try { status.value = await action() } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
}
const check = () => run(() => unwrap(api.POST('/system/updates/check')))
const setChannel = (e: Event) => run(() => unwrap(api.PUT('/system/updates/channel', { body: { channel: (e.target as HTMLSelectElement).value as Channel } })))
function applied() {
  push(t('operator.updates.applied'))
  void reload()
}
</script>

<template>
  <h1>{{ t('operator.nav.updates') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="status">
    <section class="card stack" aria-labelledby="h-current">
      <h2 id="h-current">{{ t('operator.updates.current') }}</h2>
      <p class="version">{{ status.current }}</p>
      <div class="row">
        <label class="row">
          <span>{{ t('operator.updates.channel') }}</span>
          <select :value="status.channel" :disabled="busy || !canUpdate" @change="setChannel">
            <option v-for="c in channels" :key="c" :value="c">{{ t(`channel.${c}`) }}</option>
          </select>
        </label>
        <Button :busy="busy" @click="check">{{ t('operator.updates.check') }}</Button>
      </div>
      <p class="muted">{{ status.lastCheckedAt ? t('operator.updates.last_checked', { date: d(new Date(status.lastCheckedAt), 'long') }) : t('operator.updates.never_checked') }}</p>
      <p v-if="status.feedValid === false" class="banner tone-warn" role="alert">{{ t('update.feed_invalid') }}</p>
    </section>

    <section v-if="status.available" class="card stack" aria-labelledby="h-avail" :class="{ danger: status.available.security }">
      <div class="row between">
        <h2 id="h-avail">{{ t('operator.updates.available', { version: status.available.version }) }}</h2>
        <Badge v-if="status.available.security" tone="danger">{{ t('operator.updates.security') }}</Badge>
      </div>
      <p v-if="status.available.publishedAt" class="muted">{{ t('operator.updates.published', { date: d(new Date(status.available.publishedAt), 'short') }) }}</p>
      <div v-if="notes">
        <h3>{{ t('operator.updates.notes') }}</h3>
        <p class="notes">{{ notes }}</p>
      </div>
      <div class="row"><Button v-if="canUpdate" variant="primary" @click="applying = true">{{ t('operator.updates.apply') }}</Button></div>
    </section>
    <p v-else class="card" role="status">{{ t('operator.updates.up_to_date') }}</p>

    <MaintenanceSettings :editable="canUpdate" />

    <Advanced><pre class="mono">{{ JSON.stringify(status, null, 2) }}</pre></Advanced>
  </template>

  <PlanConfirm v-if="applying && status?.available" :title="t('operator.updates.apply_title')" :request="(confirm) => api.POST('/system/updates/apply', { body: { confirm, version: status!.available!.version } })" @close="applying = false" @done="applied" />
</template>

<style scoped>
.error { color: var(--danger); }
.version { font-size: 1.6em; font-weight: 700; margin: 0; }
.notes { white-space: pre-wrap; margin: 0; }
pre { overflow: auto; }
</style>
