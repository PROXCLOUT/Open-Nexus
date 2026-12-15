<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Play, RotateCw, Save, Square } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { limitProblems, routeChoices, serviceStates, type Limits } from './stacks'
import type { StackActions } from './useStackActions'
import type { ComposeStack, StackRuntimeStatus } from '@/api/types'

/** Compose services: limits per service, THE routed service with its port, and the state of every service with start, stop and restart. */
const props = defineProps<{ stack: ComposeStack; canManage: boolean; actions: StackActions }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const status = ref<StackRuntimeStatus>()
const poll = usePolling(async () => {
  try { status.value = await unwrap(api.GET('/stacks/{stackId}/status', { params: { path: { stackId: props.stack.id } } })) } catch { /* the table stays as it was */ }
}, 5000)

const names = computed(() => [...new Set([...Object.keys(props.stack.config?.services ?? {}), ...(props.stack.inspection?.services ?? []).map((s) => s.name)])])
const states = computed(() => serviceStates(status.value))
const choices = computed(() => routeChoices(props.stack.inspection))
const portsOf = (service: string) => choices.value.find((c) => c.service === service)?.ports ?? []

const limits = reactive<Record<string, Limits>>({})
const route = reactive<{ service: string; port: number }>({ service: '', port: 0 })
function fill() {
  for (const n of names.value) limits[n] = { cpu: 1, memoryMB: 512, diskGB: 1, ...(props.stack.config?.services?.[n] ?? {}) }
  route.service = props.stack.config?.route?.service ?? ''
  route.port = props.stack.config?.route?.port ?? 0
}
fill()
watch(() => props.stack.config, fill)

const problems = computed(() => names.value.filter((n) => limits[n] && limitProblems(limits[n]).length > 0))
const saving = ref(false)
const error = ref('')
function pickRoute(service: string) { route.service = service; route.port = portsOf(service)[0] ?? 0 }

async function save() {
  saving.value = true
  error.value = ''
  try {
    const body = { services: Object.fromEntries(names.value.map((n) => [n, { ...limits[n] }])), route: route.service && route.port ? { service: route.service, port: route.port } : null }
    await unwrap(api.PUT('/stacks/{stackId}/config', { params: { path: { stackId: props.stack.id } }, body }))
    push(t('stacks.services.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}
async function control(action: 'start' | 'stop' | 'restart', service: string) { await props.actions.control(action, service); void poll.refresh() }
const running = (s: string) => states.value[s]?.state === 'running'
const busy = computed(() => props.stack.status === 'deploying' || !!props.actions.jobId.value)
</script>

<template>
  <Card :title="t('stacks.services.title')" data-test="stack-services">
    <div class="stack">
      <p class="small muted">{{ t('stacks.services.intro') }}</p>
      <p v-if="!names.length" class="muted">{{ t('stacks.services.none') }}</p>
      <form v-else class="stack" @submit.prevent="save">
        <div class="scroll">
          <table class="tbl">
            <caption class="sr-only">{{ t('stacks.services.title') }}</caption>
            <thead><tr>
              <th scope="col">{{ t('stacks.col.service') }}</th>
              <th scope="col">{{ t('stacks.services.cpu') }}</th><th scope="col">{{ t('stacks.services.memory') }}</th><th scope="col">{{ t('stacks.services.disk') }}</th>
              <th scope="col">{{ t('stacks.services.route') }}</th>
              <th scope="col">{{ t('stacks.services.state') }}</th>
              <th v-if="canManage" scope="col" class="end">{{ t('common.actions') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="n in names" :key="n" :data-service="n">
                <th scope="row">{{ n }}</th>
                <td><input v-model.number="limits[n].cpu" class="num" type="number" min="1" max="64" step="1" :disabled="!canManage" :aria-label="`${t('stacks.services.cpu')} ${n}`" /></td>
                <td><input v-model.number="limits[n].memoryMB" class="num wide" type="number" min="64" max="262144" step="64" :disabled="!canManage" :aria-label="`${t('stacks.services.memory')} ${n}`" /></td>
                <td><input v-model.number="limits[n].diskGB" class="num" type="number" min="1" max="16384" step="1" :disabled="!canManage" :aria-label="`${t('stacks.services.disk')} ${n}`" /></td>
                <td>
                  <template v-if="portsOf(n).length">
                    <label class="radio"><input type="radio" name="stack-route" :checked="route.service === n" :disabled="!canManage" :data-test="`stack-route-${n}`" @change="pickRoute(n)" /><span>{{ t('stacks.services.routed') }}</span></label>
                    <select v-if="route.service === n" v-model.number="route.port" class="port" :disabled="!canManage" :aria-label="`${t('stacks.services.port')} ${n}`">
                      <option v-for="p in portsOf(n)" :key="p" :value="p">{{ p }}</option>
                    </select>
                  </template>
                  <span v-else class="muted">–</span>
                </td>
                <td>
                  <div class="row tight">
                    <StatusBadge kind="stackruntime" :value="states[n]?.state ?? 'unknown'" />
                    <Badge v-if="states[n]?.restarts" tone="warn">{{ t('stacks.services.restarts', { n: states[n].restarts }) }}</Badge>
                  </div>
                  <span v-if="states[n]?.health && states[n].health !== 'unknown'" class="small muted">{{ t('stacks.services.health', { health: states[n].health }) }}</span>
                </td>
                <td v-if="canManage" class="end">
                  <div class="row end tight">
                    <Button v-if="!running(n)" size="s" variant="ghost" :icon="Play" :disabled="busy || !stack.currentRevision" :data-test="`stack-svc-start-${n}`" @click="control('start', n)">{{ t('stacks.action.start') }}</Button>
                    <Button v-if="running(n)" size="s" variant="ghost" :icon="Square" :disabled="busy" :data-test="`stack-svc-stop-${n}`" @click="control('stop', n)">{{ t('stacks.action.stop') }}</Button>
                    <Button size="s" variant="ghost" :icon="RotateCw" :disabled="busy || !stack.currentRevision" :data-test="`stack-svc-restart-${n}`" @click="control('restart', n)">{{ t('stacks.action.restart') }}</Button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="problems.length" class="err" role="alert">{{ t('stacks.services.limits_invalid', { services: problems.join(', ') }) }}</p>
        <p v-if="!choices.length" class="small muted">{{ t('stacks.services.no_ports') }}</p>
        <p class="small muted">{{ t('stacks.services.apply_hint') }}</p>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div v-if="canManage" class="row"><Button variant="primary" type="submit" :icon="Save" :busy="saving" :disabled="problems.length > 0" data-test="stack-services-save">{{ t('common.save') }}</Button></div>
      </form>
    </div>
  </Card>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: top; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
.end { text-align: end; }
.tight { gap: var(--sp-2); }
.num { width: 5.5rem; min-height: var(--control-h); padding: 0 var(--sp-2); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; }
.num.wide { width: 7.5rem; }
.port { margin-inline-start: var(--sp-2); min-height: var(--control-h); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; }
.radio { display: inline-flex; gap: var(--sp-2); align-items: center; cursor: pointer; }
.err { color: var(--danger); margin: 0; }
</style>
