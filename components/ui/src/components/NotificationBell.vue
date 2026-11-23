<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotifications } from '@/composables/useNotifications'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { errorMessage } from '@/composables/useApi'
import Badge from './Badge.vue'
import Button from './Button.vue'
import type { Notification } from '@/api/types'

const { t, te, d } = useI18n()
const { items, unread, refresh, markRead } = useNotifications()
const { push } = useToasts()
const open = ref(false)

// A failed poll keeps the last known list; the next tick retries.
usePolling(() => refresh().catch(() => {}), 60_000)

function text(n: Notification) {
  // Timestamps (maintenance window start) are shown in the user's language and time zone
  const params = { ...n.params }
  if (typeof params.start === 'string' && !Number.isNaN(Date.parse(params.start))) params.start = d(new Date(params.start), 'long')
  return te(n.key) ? t(n.key, params) : n.key
}
const tone = { info: 'info', warning: 'warn', critical: 'danger' } as const

// Only in-app paths; never follow absolute URLs from the server.
function safeLink(link?: string | null) {
  return link?.startsWith('/') && !link.startsWith('//') ? link : undefined
}

async function read(id: string) {
  try { await markRead(id) } catch (e) { push(errorMessage(e), 'danger') }
}
</script>

<template>
  <div class="bell" @keydown.esc="open = false">
    <button type="button" class="btn ghost" :aria-expanded="open" aria-controls="notif-panel" @click="open = !open">
      <span aria-hidden="true">&#128276;</span>
      <span class="sr-only">{{ t('notifications.title') }}</span>
      <span v-if="unread.length" class="count">{{ unread.length }}<span class="sr-only"> {{ t('notifications.unread') }}</span></span>
    </button>
    <section v-if="open" id="notif-panel" class="panel card stack" :aria-label="t('notifications.title')">
      <h2>{{ t('notifications.title') }}</h2>
      <p v-if="!items.length" class="muted">{{ t('notifications.empty') }}</p>
      <ul class="list">
        <li v-for="n in items.slice(0, 20)" :key="n.id" :class="{ read: n.readAt }">
          <div class="row">
            <Badge :tone="tone[n.severity]">{{ t(`notifications.severity.${n.severity}`) }}</Badge>
            <span class="muted">{{ d(new Date(n.createdAt), 'long') }}</span>
          </div>
          <p>{{ text(n) }}</p>
          <div class="row">
            <Button v-if="safeLink(n.link)" :to="safeLink(n.link)" @click="open = false">{{ t('notifications.open') }}</Button>
            <Button v-if="!n.readAt" variant="ghost" @click="read(n.id)">{{ t('notifications.mark_read') }}</Button>
          </div>
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped>
.bell { position: relative; }
.count { background: var(--danger); color: var(--surface); border-radius: 999px; padding: 0 .45rem; font-size: .8em; }
.panel { position: absolute; right: 0; top: calc(100% + .25rem); width: min(24rem, calc(100vw - 2rem)); max-height: 70vh; overflow: auto; z-index: 20; box-shadow: 0 8px 24px rgb(0 0 0 / .2); }
.read { opacity: .65; }
li p { margin: .25rem 0 .5rem; }
</style>
