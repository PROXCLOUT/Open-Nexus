<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { BellOff, CheckCheck, Settings2, Check } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, query } from '@/composables/useApi'
import { useNotifications } from '@/composables/useNotifications'
import { useToasts } from '@/composables/useToasts'
import { eventText, safeLink } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import type { Notification } from '@/api/types'

/** Full notification list: filters (severity, category, unread), grouped by day, "alle als gelesen". */
const { t, d, locale } = useI18n()
const router = useRouter()
const { push } = useToasts()
const shared = useNotifications()

const severity = ref('')
const category = ref('')
const unreadOnly = ref(false)
const CATEGORIES = ['security', 'monitoring', 'updates', 'backups', 'services', 'account']

const list = useLoad(() => unwrap(api.GET('/notifications', { params: { query: query({ perPage: 100, sort: '-createdAt', severity: severity.value || undefined, category: category.value || undefined, unread: unreadOnly.value || undefined }) as never } })))
watch([severity, category, unreadOnly], () => void list.reload())
const items = computed<Notification[]>(() => list.data.value?.items ?? [])

const dayFmt = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: '2-digit', month: 'long' }))
const groups = computed(() => {
  const out: { day: string; rows: Notification[] }[] = []
  for (const n of items.value) {
    const day = dayFmt.value.format(new Date(n.createdAt))
    const g = out[out.length - 1]
    if (g && g.day === day) g.rows.push(n)
    else out.push({ day, rows: [n] })
  }
  return out
})
const tone = { info: 'info', warning: 'warn', critical: 'danger' } as const
const unreadCount = computed(() => items.value.filter((n) => !n.readAt).length)

async function markOne(n: Notification) {
  try {
    await shared.markRead(n.id)
    n.readAt = new Date().toISOString()
  } catch (e) { push(errorMessage(e), 'danger') }
}
async function open(n: Notification) {
  if (!n.readAt) await markOne(n)
  const link = safeLink(n.link)
  if (link) void router.push(link)
}
async function markAll() {
  try {
    await shared.markAll({ category: category.value || undefined, severity: severity.value || undefined })
    push(t('notifc.all_read'))
    void list.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}
</script>

<template>
  <PageHeader :title="t('notifc.title')" :subtitle="t('notifc.subtitle')">
    <Button :icon="CheckCheck" :disabled="!unreadCount" @click="markAll">{{ t('notifc.mark_all') }}</Button>
    <Button to="/settings/notifications" variant="ghost" :icon="Settings2">{{ t('notifc.preferences') }}</Button>
  </PageHeader>

  <div class="filters">
    <SelectField v-model="severity" :label="t('notifc.filter.severity')" :hint="t('notifc.filter.severity_hint')" :empty="t('notifc.filter.all')" :options="(['critical', 'warning', 'info'] as const).map((s) => ({ value: s, label: t(`notifications.severity.${s}`) }))" />
    <SelectField v-model="category" :label="t('notifc.filter.category')" :hint="t('notifc.filter.category_hint')" :empty="t('notifc.filter.all')" :options="CATEGORIES.map((c) => ({ value: c, label: t(`notifc.category.${c}`) }))" />
    <Switch v-model="unreadOnly" :label="t('notifc.filter.unread')" :hint="t('notifc.filter.unread_hint')" />
  </div>

  <LoadState :loading="list.loading.value && !list.data.value" :error="list.error.value" :ready="!!list.data.value" :lines="6" @retry="list.reload()">
    <EmptyState v-if="!items.length" :icon="BellOff" :title="t('notifc.empty')" :text="t('notifc.empty_hint')" />
    <div v-else class="stack">
      <Card v-for="g in groups" :key="g.day" :title="g.day">
        <ul class="plain rows">
          <li v-for="n in g.rows" :key="n.id" :class="{ read: n.readAt }">
            <Badge :tone="tone[n.severity]" dot>{{ t(`notifications.severity.${n.severity}`) }}</Badge>
            <Badge v-if="n.category" tone="neutral">{{ t(`notifc.category.${n.category}`) }}</Badge>
            <button type="button" class="txt" @click="open(n)">{{ eventText(n.key, n.params) }}</button>
            <time class="small faint nowrap" :datetime="n.createdAt">{{ d(new Date(n.createdAt), 'time') }}</time>
            <button v-if="!n.readAt" type="button" class="mark" :aria-label="t('notifications.mark_read')" :title="t('notifications.mark_read')" @click="markOne(n)"><Check :size="16" aria-hidden="true" /></button>
          </li>
        </ul>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.filters { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); align-items: start; max-width: 48rem; margin-bottom: var(--sp-4); }
.rows { display: grid; }
.rows li { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; padding: var(--sp-2) 0; border-bottom: 1px solid var(--border); }
.rows li:last-child { border-bottom: 0; }
.rows li.read { opacity: 0.65; }
.txt { all: unset; cursor: pointer; flex: 1; min-width: 12rem; overflow-wrap: anywhere; }
.txt:hover { text-decoration: underline; }
.txt:focus-visible { outline: 2px solid var(--focus); }
.mark { display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border: 0; background: transparent; border-radius: var(--radius); cursor: pointer; color: var(--text-2); }
.mark:hover { background: var(--surface-2); }
</style>
