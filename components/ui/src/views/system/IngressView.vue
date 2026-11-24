<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cable, CheckCircle2, LayoutGrid, RefreshCw, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import PageHeader from '@/components/domain/PageHeader.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import Dialog from '@/components/ui/Dialog.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import type { S } from '@/api/types'

/**
 * Cloudflare Tunnel (ingress): the tunnel token and the Cloudflare API token are write-only — they are sent once and then only
 * shown as "hinterlegt". Saving runs plan → confirm (with re-authentication, `x-reauth` on updateIngress).
 */
const { t } = useI18n()
const ingress = ref<S['Ingress'] | null>(null)
const loadError = ref('')
const form = reactive({ tunnelToken: '', apiToken: '', accountId: '', tunnelId: '' })
const busy = ref(false)
const error = ref('')
const plan = ref<S['Plan'] | null>(null)
const saved = ref(false)
const test = ref<S['IngressTestResult'] | null>(null)
const testing = ref(false)

async function load() {
  loadError.value = ''
  try {
    ingress.value = await unwrap(api.GET('/system/ingress'))
    form.accountId = ingress.value.accountId ?? ''
    form.tunnelId = ingress.value.tunnelId ?? ''
  } catch (e) { loadError.value = errorMessage(e) }
}
onMounted(load)

function body(confirm: boolean): S['IngressInput'] {
  return {
    mode: 'tunnel',
    ...(form.tunnelToken.trim() ? { tunnelToken: form.tunnelToken.trim() } : {}),
    ...(form.apiToken.trim() ? { apiToken: form.apiToken.trim() } : {}),
    accountId: form.accountId.trim() || null,
    tunnelId: form.tunnelId.trim() || null,
    confirm,
  }
}

async function preview() {
  busy.value = true; error.value = ''; saved.value = false
  try {
    const res = await unwrap(api.PUT('/system/ingress', { body: body(false) }))
    if ('steps' in res) plan.value = res as S['Plan']
    else { ingress.value = res as S['Ingress']; saved.value = true }
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function confirm() {
  busy.value = true; error.value = ''
  try {
    const res = await unwrap(api.PUT('/system/ingress', { body: body(true) }))
    plan.value = null
    if (!('steps' in res)) ingress.value = res as S['Ingress']
    form.tunnelToken = ''; form.apiToken = ''
    saved.value = true
    await load()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function runTest() {
  testing.value = true; error.value = ''
  try { test.value = await unwrap(api.POST('/system/ingress/test')) } catch (e) { error.value = errorMessage(e) } finally { testing.value = false }
}

const statusTone = computed(() => ({ connected: 'ok', connecting: 'info', degraded: 'warn', disconnected: 'danger', error: 'danger', unconfigured: 'neutral' } as const)[ingress.value?.status ?? 'unconfigured'])
const canSave = computed(() => !!form.accountId.trim() && !!form.tunnelId.trim() && (!!form.tunnelToken.trim() || !!ingress.value?.tokenSet) && (!!form.apiToken.trim() || !!ingress.value?.apiTokenSet))
</script>

<template>
  <PageHeader :title="t('ingress.title')" :subtitle="t('ingress.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>

  <p v-if="loadError" class="err" role="alert">{{ loadError }}</p>

  <Card v-if="ingress" :title="t('ingress.state')">
    <div class="state">
      <Badge :tone="statusTone">{{ t(`ingress.status.${ingress.status}`) }}</Badge>
      <span class="small muted">{{ t('ingress.token_state', { tunnel: ingress.tokenSet ? t('ingress.set') : t('ingress.not_set'), api: ingress.apiTokenSet ? t('ingress.set') : t('ingress.not_set') }) }}</span>
      <span v-if="ingress.connections != null" class="small muted">{{ t('ingress.connections', { n: ingress.connections }) }}</span>
      <Button size="s" :icon="RefreshCw" :busy="testing" @click="runTest">{{ t('ingress.test') }}</Button>
    </div>
    <ul v-if="test" class="checks">
      <li v-for="c in test.checks" :key="c.id">
        <CheckCircle2 v-if="c.ok" :size="16" class="ok" aria-hidden="true" /><XCircle v-else :size="16" class="bad" aria-hidden="true" />
        {{ t(`ingress.check.${c.id}`) }}
      </li>
    </ul>
    <ul v-if="ingress.hostnames.length" class="hosts small">
      <li v-for="h in ingress.hostnames" :key="h.hostname"><code>{{ h.hostname }}</code></li>
    </ul>
  </Card>

  <Card :title="t('ingress.form_title')">
    <ol class="howto small">
      <li>{{ t('ingress.howto_1') }}</li>
      <li>{{ t('ingress.howto_2') }}</li>
      <li>{{ t('ingress.howto_3') }}</li>
    </ol>
    <form class="grid" @submit.prevent="preview">
      <TextField v-model="form.tunnelToken" type="password" autocomplete="off" :label="t('ingress.tunnel_token')" :hint="ingress?.tokenSet ? t('ingress.keep_hint') : t('ingress.tunnel_token_hint')" :help="t('ingress.tunnel_token_help')" :example="t('ingress.tunnel_token_example')" />
      <TextField v-model="form.tunnelId" mono :label="t('ingress.tunnel_id')" :hint="t('ingress.tunnel_id_hint')" :help="t('ingress.tunnel_id_help')" :example="t('ingress.tunnel_id_example')" required />
      <TextField v-model="form.accountId" mono :label="t('ingress.account_id')" :hint="t('ingress.account_id_hint')" :help="t('ingress.account_id_help')" :example="t('ingress.account_id_example')" required />
      <TextField v-model="form.apiToken" type="password" autocomplete="off" :label="t('ingress.api_token')" :hint="ingress?.apiTokenSet ? t('ingress.keep_hint') : t('ingress.api_token_hint')" :help="t('ingress.api_token_help')" :example="t('ingress.api_token_example')" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-if="saved" class="okmsg" role="status">{{ t('ingress.saved') }}</p>
      <div><Button type="submit" variant="primary" :icon="Cable" :busy="busy" :disabled="!canSave">{{ t('ingress.save') }}</Button></div>
    </form>
  </Card>

  <Dialog v-if="plan" :title="t('ingress.plan_title')" @close="plan = null">
    <p class="muted">{{ t('plan.intro') }}</p>
    <PlanSteps :plan="plan" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="plan = null">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :busy="busy" @click="confirm">{{ t('plan.confirm') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.state { display: flex; flex-wrap: wrap; gap: var(--sp-3); align-items: center; }
.checks, .hosts { list-style: none; padding: 0; margin: var(--sp-3) 0 0; display: grid; gap: var(--sp-1); }
.checks li { display: flex; gap: var(--sp-2); align-items: center; }
.ok { color: var(--ok); } .bad { color: var(--danger); }
.howto { margin: 0 0 var(--sp-4); padding-left: 1.2rem; color: var(--text-2); display: grid; gap: var(--sp-1); }
.grid { display: grid; gap: var(--sp-4); max-width: 40rem; }
.err { color: var(--danger); margin: 0; }
.okmsg { color: var(--ok); margin: 0; }
</style>
