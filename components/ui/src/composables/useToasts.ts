import { ref } from 'vue'

export interface Toast { id: number; message: string; tone: 'ok' | 'danger' | 'info' }

const toasts = ref<Toast[]>([])
let nextId = 1

export function useToasts() {
  function push(message: string, tone: Toast['tone'] = 'ok') {
    const id = nextId++
    toasts.value.push({ id, message, tone })
    setTimeout(() => dismiss(id), tone === 'danger' ? 9000 : 5000)
  }
  function dismiss(id: number) { toasts.value = toasts.value.filter((t) => t.id !== id) }
  return { toasts, push, dismiss }
}
