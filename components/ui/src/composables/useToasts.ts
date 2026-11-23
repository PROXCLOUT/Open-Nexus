import { ref } from 'vue'

export interface Toast { id: number; message: string; tone: 'ok' | 'danger' }

const toasts = ref<Toast[]>([])
let nextId = 1

export function useToasts() {
  function push(message: string, tone: Toast['tone'] = 'ok') {
    const id = nextId++
    toasts.value.push({ id, message, tone })
    setTimeout(() => { toasts.value = toasts.value.filter((t) => t.id !== id) }, 6000)
  }
  return { toasts, push }
}
