<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { Power, ShieldAlert, Timer } from 'lucide-vue-next'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import {
  TERMINAL_SUBPROTOCOL, encodeInput, encodePing, encodeResize, formatRemaining, parseControl, resolveWsUrl, type ClosedReason,
} from '@/views/terminal/protocol'
import { endTime } from './systemshell'

/**
 * The system terminal (root shell on the host, ADR-0027): the same socket protocol as the cell terminal, but with an unmissable red banner,
 * the hard end time and a countdown. Ending it closes the socket; nexusd then ends the shell and closes the recording.
 */
const props = defineProps<{ session: S['SystemShellSession'] }>()
const emit = defineEmits<{ ended: [reason: ClosedReason | 'unavailable'] }>()
const { t } = useI18n()

const host = useTemplateRef<HTMLElement>('host')
const remaining = ref(Math.max(0, Date.parse(props.session.endsAt) - Date.now()))
const connected = ref(false)
const warning = ref('')

let socket: WebSocket | null = null
let term: import('@xterm/xterm').Terminal | null = null
let fit: import('@xterm/addon-fit').FitAddon | null = null
let observer: ResizeObserver | null = null
let timers: ReturnType<typeof setInterval>[] = []
let connectTimeout: ReturnType<typeof setTimeout> | undefined
let opened = false
let closed: ClosedReason | null = null
let finished = false

function cleanup() {
  timers.forEach(clearInterval)
  timers = []
  clearTimeout(connectTimeout)
  observer?.disconnect()
  observer = null
  if (socket) { socket.onopen = socket.onmessage = socket.onclose = socket.onerror = null; try { socket.close() } catch { /* already closed */ } socket = null }
  term?.dispose()
  term = null
  fit = null
}

function finish(reason: ClosedReason | 'unavailable') {
  if (finished) return
  finished = true
  cleanup()
  emit('ended', reason)
}

function sendResize() {
  if (socket?.readyState === WebSocket.OPEN && term) socket.send(encodeResize(term.cols, term.rows))
}

onMounted(async () => {
  const url = resolveWsUrl(props.session.wsUrl, window.location)
  if (!url) return finish('unavailable')
  const [{ Terminal }, { FitAddon }] = await Promise.all([import('@xterm/xterm'), import('@xterm/addon-fit'), import('@xterm/xterm/css/xterm.css')])
  await nextTick()
  const el = host.value
  if (!el || finished) return
  term = new Terminal({
    cursorBlink: true, fontFamily: getComputedStyle(el).getPropertyValue('--mono').trim() || 'monospace', fontSize: 14, scrollback: 5000, allowProposedApi: false,
    theme: { background: '#0d1117', foreground: '#e6edf3', cursor: '#ff6b6b' },
  })
  fit = new FitAddon()
  term.loadAddon(fit)
  term.open(el)
  fit.fit()
  const ws = new WebSocket(url, TERMINAL_SUBPROTOCOL)
  ws.binaryType = 'arraybuffer'
  socket = ws
  connectTimeout = setTimeout(() => { if (!opened) finish('unavailable') }, 8000)
  ws.onopen = () => {
    opened = true
    clearTimeout(connectTimeout)
    connected.value = true
    sendResize()
    term?.focus()
    const until = Date.parse(props.session.endsAt)
    timers.push(setInterval(() => { remaining.value = until - Date.now() }, 1000))
    timers.push(setInterval(() => { if (ws.readyState === WebSocket.OPEN) ws.send(encodePing()) }, 25_000))
  }
  ws.onmessage = (ev) => {
    if (typeof ev.data === 'string') {
      const m = parseControl(ev.data)
      if (!m) return
      if (m.type === 'warning') warning.value = t('sysshell.idle_warning', (m.params ?? {}) as Record<string, unknown>)
      else if (m.type === 'closed') closed = m.reason
    } else term?.write(new Uint8Array(ev.data as ArrayBuffer))
  }
  ws.onerror = () => { /* the close event follows */ }
  ws.onclose = () => finish(opened ? (closed ?? 'node_offline') : 'unavailable')
  term.onData((d) => { if (ws.readyState === WebSocket.OPEN) ws.send(encodeInput(d)) })
  observer = new ResizeObserver(() => { fit?.fit(); sendResize() })
  observer.observe(el)
})

function end() { finish('closed_by_user') }

onBeforeUnmount(() => { finished = true; cleanup() })
</script>

<template>
  <div class="shell">
    <div class="banner" role="alert">
      <ShieldAlert :size="20" aria-hidden="true" />
      <strong>{{ t('sysshell.banner', { time: endTime(session.endsAt) }) }}</strong>
    </div>
    <div class="bar">
      <Badge :tone="connected ? 'ok' : 'info'" dot>{{ connected ? t('terminal.connected') : t('terminal.connecting') }}</Badge>
      <Badge :icon="Timer" tone="danger">{{ t('sysshell.countdown', { time: formatRemaining(remaining) }) }}</Badge>
      <span class="reason muted">{{ t('sysshell.reason_shown', { reason: session.reason }) }}</span>
      <span class="grow" />
      <Button size="s" variant="danger" :icon="Power" @click="end">{{ t('sysshell.end') }}</Button>
    </div>
    <p v-if="warning" class="warning" role="status">{{ warning }}</p>
    <div ref="host" class="screen" :aria-label="t('sysshell.screen')" />
  </div>
</template>

<style scoped>
.shell { display: grid; gap: var(--sp-3); }
.banner { display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); background: #b00020; color: #fff; }
.bar { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.grow { flex: 1; }
.reason { font-size: var(--fs-s, 0.875rem); overflow-wrap: anywhere; }
.screen { background: #0d1117; border-radius: var(--radius); padding: var(--sp-2); min-height: 22rem; height: clamp(22rem, 60vh, 44rem); overflow: hidden; border: 2px solid #b00020; }
.screen :deep(.xterm) { height: 100%; }
.warning { margin: 0; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); border: 1px solid var(--warn); background: var(--surface-2); }
</style>
