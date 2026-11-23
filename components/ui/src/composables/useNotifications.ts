import { computed, ref } from 'vue'
import { api, unwrap } from './useApi'
import type { Notification } from '@/api/types'

const items = ref<Notification[]>([])
const unread = computed(() => items.value.filter((n) => !n.readAt))

async function refresh() {
  items.value = await unwrap(api.GET('/notifications'))
}

async function markRead(id: string) {
  await unwrap(api.POST('/notifications/{notificationId}/read', { params: { path: { notificationId: id } } }))
  const now = new Date().toISOString()
  items.value = items.value.map((n) => (n.id === id ? { ...n, readAt: now } : n))
}

function clear() { items.value = [] }

export function useNotifications() {
  return { items, unread, refresh, markRead, clear }
}
