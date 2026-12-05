<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { Box, Clock, Info, Plug, Power, RotateCw, Server, ShieldAlert, SquareTerminal, Timer } from 'lucide-vue-next'
import { api, ApiError, errorMessage, unwrap } from '@/composables/useApi'
import { viewOnly } from '@/api/impersonation'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import {
  TERMINAL_SUBPROTOCOL, encodeInput, encodePing, encodeResize, formatRemaining, parseControl, phaseAfterSocketEnd, resolveWsUrl, type ClosedReason, type TerminalPhase,
} from './protocol'

/**
 * Web terminal (xterm.js, lazy chunk). The session comes from `POST …/terminal-sessions` (fresh confirmation); the socket
 * speaks `nexus.terminal.v1`: binary frames = PTY data, text frames = JSON control. A missing relay is a calm state, not an error.
 */
const props = defineProps<{ environmentId: string; serviceId?: string | null; canUse: boolean; /** operator with `content.access`: root INSIDE the cell, with a reason (audited, visible to the customer) */ asRoot?: boolean; reason?: string }>()
const { t, te } = useI18n()

const host = useTemplateRef<HTMLElement>('host')
const phase = ref<TerminalPhase>('idle')
const error = ref('')
const noShell = ref(false)
const session = ref<S['TerminalSession'] | null>(null)
const remaining = ref(0)
const warning = ref('')
const closedReason = ref<ClosedReason | null>(null)

const disabledByImpersonation = computed(() => viewOnly.value)
const active = computed(() => phase.value === 'connecting' || phase.value === 'connected')

let socket: WebSocket | null = null
let term: import('@xterm/xterm').Terminal | null = null
let fit: import('@xterm/addon-fit').FitAddon | null = null
let observer: ResizeObserver | null = null
let timers: ReturnType<typeof setInterval>[] = []
let connectTimeout: ReturnType<typeof setTimeout> | undefined
let opened = false
let gotClosed = false

function cssVar(el: Element, name: string, fallback: string) {
  return getComputedStyle(el).getPropertyValue(name).trim() || fallback
}

function cleanup(keepTerm = false) {
  timers.forEach(clearInterval)
  timers = []
  clearTimeout(connectTimeout)
  observer?.disconnect()
  observer = null
  if (socket) { socket.onopen = socket.onmessage = socket.onclose = socket.onerror = null; try { socket.close() } catch { /* already closed */ } socket = null }
  if (!keepTerm) { term?.dispose(); term = null; fit = null }
}

async function start() {
  if (!props.canUse || disabledByImpersonation.value) return
  cleanup()
  error.value = ''
  noShell.value = false
  warning.value = ''
  closedReason.value = null
  opened = false
  gotClosed = false
  phase.value = 'opening'
  try {
    session.value = await unwrap(api.POST('/environments/{environmentId}/terminal-sessions', {
      params: { path: { environmentId: props.environmentId } },
      body: { serviceId: props.serviceId ?? null, cols: 120, rows: 30, asRoot: props.asRoot === true, ...(props.asRoot ? { reason: (props.reason ?? '').trim() } : {}) },
    }))
  } catch (e) {
    const status = e instanceof ApiError ? e.problem.status : 0
    // 501/404: the terminal endpoint itself is not available yet
    if (status === 501 || status === 404) { phase.value = 'unavailable'; return }
    error.value = errorMessage(e)
    noShell.value = e instanceof ApiError && e.problem.code === 'terminal.no_shell'
    phase.value = status === 403 ? 'denied' : 'idle'
    return
  }
  phase.value = 'connecting'
  await connect(session.value)
}

async function connect(s: S['TerminalSession']) {
  const url = resolveWsUrl(s.wsUrl, window.location)
  if (!url) { phase.value = 'unavailable'; return }
  const [{ Terminal }, { FitAddon }] = await Promise.all([import('@xterm/xterm'), import('@xterm/addon-fit'), import('@xterm/xterm/css/xterm.css')])
  await nextTick()
  const el = host.value
  if (!el) return
  term = new Terminal({
    cursorBlink: true, fontFamily: cssVar(el, '--mono', 'monospace'), fontSize: 14, scrollback: 5000, allowProposedApi: false,
    theme: { background: cssVar(el, '--term-bg', '#0d1117'), foreground: cssVar(el, '--term-fg', '#e6edf3'), cursor: cssVar(el, '--accent', '#58a6ff') },
  })
  fit = new FitAddon()
  term.loadAddon(fit)
  term.open(el)
  fit.fit()

  const ws = new WebSocket(url, TERMINAL_SUBPROTOCOL)
  ws.binaryType = 'arraybuffer'
  socket = ws
  // No handshake within a few seconds (relay missing, firewall): calm "coming soon" instead of an endless spinner.
  connectTimeout = setTimeout(() => { if (!opened) endSocket() }, 8000)

  ws.onopen = () => {
    opened = true
    clearTimeout(connectTimeout)
    phase.value = 'connected'
    sendResize()
    term?.focus()
    const until = Date.parse(s.expiresAt)
    remaining.value = until - Date.now()
    timers.push(setInterval(() => { remaining.value = until - Date.now() }, 1000))
    timers.push(setInterval(() => { if (ws.readyState === WebSocket.OPEN) ws.send(encodePing()) }, 25_000))
  }
  ws.onmessage = (ev) => {
    if (typeof ev.data === 'string') {
      const m = parseControl(ev.data)
      if (!m) return
      if (m.type === 'warning') warning.value = te(m.key) ? t(m.key, (m.params ?? {}) as Record<string, unknown>) : t('terminal.warning_generic')
      else if (m.type === 'closed') { gotClosed = true; closedReason.value = m.reason }
    } else term?.write(new Uint8Array(ev.data as ArrayBuffer))
  }
  ws.onerror = () => { /* the close event follows; nothing to show twice */ }
  ws.onclose = () => endSocket()
  term.onData((d) => { if (ws.readyState === WebSocket.OPEN) ws.send(encodeInput(d)) })
  observer = new ResizeObserver(() => { fit?.fit(); sendResize() })
  observer.observe(el)
}

function sendResize() {
  if (socket?.readyState === WebSocket.OPEN && term) socket.send(encodeResize(term.cols, term.rows))
}

function endSocket() {
  phase.value = phaseAfterSocketEnd(opened, gotClosed)
  cleanup(phase.value === 'closed')
  // Host E2E 2026-11-28: a session whose socket ended (or never opened) still counted against the limit of 3 open sessions for its whole lifetime
  const s = session.value
  if (s) void api.DELETE('/environments/{environmentId}/terminal-sessions/{terminalSessionId}', { params: { path: { environmentId: props.environmentId, terminalSessionId: s.id } } }).catch(() => {})
}

async function stop() {
  const s = session.value
  cleanup()
  phase.value = 'closed'
  closedReason.value = 'closed_by_user'
  if (s) { try { await api.DELETE('/environments/{environmentId}/terminal-sessions/{terminalSessionId}', { params: { path: { environmentId: props.environmentId, terminalSessionId: s.id } } }) } catch { /* ends on its own at expiry */ } }
}

onBeforeUnmount(() => {
  const s = session.value
  const wasActive = active.value
  cleanup()
  if (s && wasActive) void api.DELETE('/environments/{environmentId}/terminal-sessions/{terminalSessionId}', { params: { path: { environmentId: props.environmentId, terminalSessionId: s.id } } }).catch(() => {})
})
</script>

<template>
  <div class="term">
    <p v-if="asRoot" class="notice root" role="alert"><ShieldAlert :size="18" aria-hidden="true" /> <span>{{ t('sysshell.cell_root_banner') }}</span></p>
    <p v-else class="notice" role="note"><ShieldAlert :size="18" aria-hidden="true" /> <span>{{ t('terminal.notice') }}</span></p>

    <Card v-if="disabledByImpersonation" :title="t('terminal.title')">
      <p class="muted"><Info :size="16" aria-hidden="true" /> {{ t('terminal.view_mode') }}</p>
    </Card>
    <Card v-else-if="!canUse" :title="t('terminal.title')">
      <p class="muted">{{ t('terminal.no_permission') }}</p>
    </Card>
    <template v-else>
      <div class="bar">
        <Button v-if="phase === 'idle' || phase === 'denied'" variant="primary" :icon="SquareTerminal" @click="start">{{ t('terminal.open') }}</Button>
        <Button v-if="phase === 'opening'" variant="primary" busy>{{ t('terminal.opening') }}</Button>
        <template v-if="active">
          <Badge :tone="phase === 'connected' ? 'ok' : 'info'" dot>{{ phase === 'connected' ? t('terminal.connected') : t('terminal.connecting') }}</Badge>
          <Badge v-if="phase === 'connected'" :icon="Timer">{{ t('terminal.remaining', { time: formatRemaining(remaining) }) }}</Badge>
          <Badge v-if="session?.recording" tone="warn" :icon="Clock">{{ t('terminal.recording') }}</Badge>
          <Badge v-if="session" :icon="session.target === 'service' ? Box : Server" data-test="terminal-target">{{ t(`terminal.target.${session.target}`) }}</Badge>
          <span class="grow" />
          <Button size="s" :icon="Power" @click="stop">{{ t('terminal.end') }}</Button>
        </template>
        <template v-if="phase === 'closed' || phase === 'unavailable'">
          <Button variant="primary" :icon="RotateCw" @click="start">{{ t('terminal.reconnect') }}</Button>
        </template>
      </div>

      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-if="noShell" class="muted" role="note" data-test="terminal-no-shell"><Info :size="16" aria-hidden="true" /> {{ t('terminal.no_shell.hint') }}</p>
      <p v-if="warning && active" class="warning" role="status">{{ warning }}</p>

      <div v-if="phase === 'unavailable'" class="soon" role="status">
        <Plug :size="22" aria-hidden="true" />
        <div>
          <strong>{{ t('terminal.soon_title') }}</strong>
          <p class="muted">{{ t('terminal.soon_text') }}</p>
        </div>
      </div>
      <p v-if="phase === 'closed'" class="muted" role="status">{{ t(`terminal.closed_${closedReason ?? 'policy'}`) }}</p>

      <div v-show="active || (phase === 'closed' && term)" ref="host" class="screen" :aria-label="t('terminal.screen')" />
      <p v-if="phase === 'idle'" class="muted hint">{{ t('terminal.open_hint', { minutes: 30 }) }}</p>
    </template>
  </div>
</template>

<style scoped>
.term { display: grid; gap: var(--sp-3); --term-bg: #0d1117; --term-fg: #e6edf3; }
.notice { margin: 0; display: flex; gap: var(--sp-2); align-items: flex-start; padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); border: 1px solid var(--info); background: var(--surface-2); }
.notice.root { border-color: #b00020; background: #b00020; color: #fff; }
.bar { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.grow { flex: 1; }
.screen { background: var(--term-bg); border-radius: var(--radius); padding: var(--sp-2); min-height: 22rem; height: clamp(22rem, 60vh, 44rem); overflow: hidden; border: 1px solid var(--border-strong); }
.screen :deep(.xterm) { height: 100%; }
.warning { margin: 0; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); border: 1px solid var(--warn); background: var(--surface-2); }
.soon { display: flex; gap: var(--sp-3); align-items: flex-start; padding: var(--sp-4); border: 1px dashed var(--border-strong); border-radius: var(--radius); background: var(--surface-2); }
.soon p { margin: var(--sp-1) 0 0; }
.hint { margin: 0; }
</style>
