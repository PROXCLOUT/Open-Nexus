<script setup lang="ts">
import { ref, useId } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Bell, BellOff, Check, CheckCheck, ArrowRight } from 'lucide-vue-next'
import { useNotifications } from '@/composables/useNotifications'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { errorMessage } from '@/composables/useApi'
import IconButton from '@/components/ui/IconButton.vue'
import Badge from '@/components/ui/Badge.vue'
import { eventText, safeLink } from '@/utils/format'
import type { Notification } from '@/api/types'

const { t, d } = useI18n()
const router = useRouter()
const { items, unread, refresh, markRead, markAll } = useNotifications()
const { push } = useToasts()
const open = ref(false)
const panelId = useId()

// A failed poll keeps the last known list; the next tick retries.
usePolling(() => refresh().catch(() => {}), 60_000)

const text = (n: Notification) => eventText(n.key, n.params)
const tone = { info: 'info', warning: 'warn', critical: 'danger' } as const

async function read(id: string) {
  try { await markRead(id) } catch (e) { push(errorMessage(e), 'danger') }
}
async function readAll() {
  try { await markAll() } catch (e) { push(errorMessage(e), 'danger') }
}
async function go(n: Notification) {
  const link = safeLink(n.link)
  await read(n.id)
  open.value = false
  if (link) void router.push(link)
}
</script>

<template>
  <div class="bell" @keydown.esc="open = false">
    <div @click="open = !open">
      <IconButton :icon="Bell" :label="t('notifications.title')" :badge="unread.length" :pressed="open" :aria-expanded="open" :aria-controls="panelId" />
    </div>
    <div v-if="open" :id="panelId" class="panel" role="region" :aria-label="t('notifications.title')">
      <header class="head"><h2>{{ t('notifications.title') }}</h2><span class="muted small">{{ t('notifications.unread_count', { count: unread.length }) }}</span></header>
      <div class="bar">
        <button type="button" class="lnk" :disabled="!unread.length" @click="readAll"><CheckCheck :size="14" aria-hidden="true" /> {{ t('notifc.mark_all') }}</button>
        <RouterLink to="/notifications" class="lnk" @click="open = false">{{ t('notifc.show_all') }} <ArrowRight :size="14" aria-hidden="true" /></RouterLink>
      </div>
      <p v-if="!items.length" class="none"><BellOff :size="20" aria-hidden="true" /> {{ t('notifications.empty') }}</p>
      <ul class="plain list">
        <li v-for="n in items" :key="n.id" :class="{ read: n.readAt }">
          <div class="msg">
            <Badge :tone="tone[n.severity]" dot>{{ t(`notifications.severity.${n.severity}`) }}</Badge>
            <button type="button" class="txt" @click="go(n)">{{ text(n) }}</button>
            <time class="small faint" :datetime="n.createdAt">{{ d(new Date(n.createdAt), 'long') }}</time>
          </div>
          <button v-if="!n.readAt" type="button" class="mark" :aria-label="t('notifications.mark_read')" :title="t('notifications.mark_read')" @click="read(n.id)"><Check :size="16" aria-hidden="true" /></button>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.bell { position: relative; }
.panel { position: absolute; right: 0; top: calc(100% + 0.4rem); z-index: 60; width: min(24rem, calc(100vw - 1rem)); max-height: 70vh; overflow: auto; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); }
.head { display: flex; justify-content: space-between; align-items: center; padding: var(--sp-3) var(--sp-4); border-bottom: 1px solid var(--border); position: sticky; top: 0; background: var(--surface); }
.bar { display: flex; justify-content: space-between; padding: var(--sp-1) var(--sp-3); border-bottom: 1px solid var(--border); }
.lnk { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 0.3rem; min-height: 2rem; font-size: var(--fs-s); font-weight: 600; color: var(--accent); }
.lnk:disabled { opacity: 0.45; cursor: default; }
.lnk:focus-visible { outline: 2px solid var(--focus); }
.none { display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-5); margin: 0; color: var(--text-2); }
li { display: flex; gap: var(--sp-2); justify-content: space-between; align-items: flex-start; padding: var(--sp-3) var(--sp-4); border-bottom: 1px solid var(--border); }
li.read { opacity: 0.7; }
.msg { display: grid; gap: 0.2rem; justify-items: start; min-width: 0; }
.txt { all: unset; cursor: pointer; text-align: left; overflow-wrap: anywhere; }
.txt:hover { text-decoration: underline; }
.txt:focus-visible { outline: 2px solid var(--focus); }
.mark { flex: none; display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border: 0; background: transparent; border-radius: var(--radius); cursor: pointer; color: var(--text-2); }
.mark:hover { background: var(--surface-2); }
</style>
