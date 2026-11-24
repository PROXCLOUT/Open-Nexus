import { computed, ref } from 'vue'
import { api, unwrap, query } from './useApi'
import type { Notification } from '@/api/types'

const items = ref<Notification[]>([])
const unread = computed(() => items.value.filter((n) => !n.readAt))

async function refresh() {
  const page = await unwrap(api.GET('/notifications', { params: { query: query({ perPage: 20, sort: '-createdAt' }) } }))
  items.value = page.items
}

async function markRead(id: string) {
  await unwrap(api.POST('/notifications/{notificationId}/read', { params: { path: { notificationId: id } } }))
  const now = new Date().toISOString()
  items.value = items.value.map((n) => (n.id === id ? { ...n, readAt: now } : n))
}

async function markAll(filters: { category?: string; severity?: string } = {}) {
  await unwrap(api.POST('/notifications/read-all', { params: { query: query(filters) as never } }))
  const now = new Date().toISOString()
  items.value = items.value.map((n) => ((!filters.category || n.category === filters.category) && (!filters.severity || n.severity === filters.severity) && !n.readAt ? { ...n, readAt: now } : n))
}

function clear() { items.value = [] }

export function useNotifications() {
  return { items, unread, refresh, markRead, markAll, clear }
}
