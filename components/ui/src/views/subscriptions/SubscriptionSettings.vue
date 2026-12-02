<script setup lang="ts">
import { LIMIT_KEYS, type LimitKey } from '@/utils/limits'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Trash2, Skull } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import { useToasts } from '@/composables/useToasts'
import { invalidateSubscriptions } from '@/api/lists'
import WebhookManager from '@/components/domain/WebhookManager.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import { ACCESS_KEYS, accessDefault, overrideState, overridesBody, type AccessKey, type OverrideState } from '@/utils/access'
import { forgetAccess } from '@/composables/useObjectContext'
import type { Subscription } from '@/api/types'

/** Settings: rename, plan change, limit overrides, move to another server, delete. Heavy actions run through plan/confirm. */
const props = defineProps<{ subscription: Subscription }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const router = useRouter()
const { can } = useAuth()
const { confirmPlan, openPurgeNow } = useDialogs()
const purgeSpec = (): PurgeNowSpec => ({ kind: 'subscription', id: props.subscription.id, name: props.subscription.name, onDone: () => { invalidateSubscriptions(); void router.push('/subscriptions') } })
const { push } = useToasts()

const name = ref(props.subscription.name)
const savingName = ref(false)
const plans = ref<Option[]>([])
const planItems = ref<Record<string, Record<string, number | null | undefined>>>({})
const planId = ref(props.subscription.planId)
const limitKeys: LimitKey[] = [...LIMIT_KEYS]
const overrides = reactive<Record<LimitKey, string>>(Object.fromEntries(limitKeys.map((k) => [k, props.subscription.limitOverrides[k] == null ? '' : String(props.subscription.limitOverrides[k])])) as Record<LimitKey, string>)

onMounted(async () => {
  if (!can('subscription.limits')) return
  try {
    const list = (await unwrap(api.GET('/plans', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items
    plans.value = list.map((p) => ({ value: p.id, label: p.name }))
    planItems.value = Object.fromEntries(list.map((p) => [p.id, p.limits as unknown as Record<string, number | null | undefined>]))
  } catch { /* the sections stay empty; the error appears when a plan is requested */ }
})

// Ceiling visualisation: usage (bar) against the plan ceiling (line) and an own limit (diamond).
const CEIL: { key: LimitKey; usage: (s: Subscription) => number }[] = [
  { key: 'memoryMB', usage: (s) => s.usage.memoryMB ?? 0 },
  { key: 'diskGB', usage: (s) => s.usage.diskGB ?? 0 },
  { key: 'maxServices', usage: (s) => s.usage.services ?? 0 },
  { key: 'maxDomains', usage: (s) => s.usage.domains ?? 0 },
  { key: 'maxDatabases', usage: (s) => s.usage.databases ?? 0 },
]
const ceilings = computed(() => CEIL.map(({ key, usage }) => {
  const plan = planItems.value[props.subscription.planId]?.[key] ?? undefined
  const own = overrides[key] === '' ? undefined : Number(overrides[key])
  const used = usage(props.subscription)
  const scale = Math.max(plan ?? 0, own ?? 0, used, 1) * 1.1
  const pct = (v: number) => `${Math.min(100, (v / scale) * 100)}%`
  return { key, plan, own, used, usedPct: pct(used), planPct: plan == null ? undefined : pct(plan), ownPct: own == null || Number.isNaN(own) ? undefined : pct(own) }
}))

async function rename() {
  savingName.value = true
  try {
    await unwrap(api.PATCH('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: props.subscription.id } }, body: { name: name.value } }))
    invalidateSubscriptions()
    push(t('subscriptions.renamed'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { savingName.value = false }
}
const done = (msg: string) => () => { push(msg); invalidateSubscriptions(); emit('changed') }
const id = () => ({ path: { subscriptionId: props.subscription.id } })

function changePlan() {
  confirmPlan({
    title: t('subscriptions.change_plan'),
    request: (confirm) => api.POST('/subscriptions/{subscriptionId}/change-plan', { params: id(), body: { confirm, planId: planId.value } }),
    onDone: done(t('subscriptions.plan_changed')),
  })
}
function applyOverrides() {
  const body = Object.fromEntries(limitKeys.filter((k) => overrides[k] !== '').map((k) => [k, Number(overrides[k])]))
  confirmPlan({
    title: t('subscriptions.limit_overrides'),
    request: (confirm) => api.PUT('/subscriptions/{subscriptionId}/limit-overrides', { params: id(), body: { confirm, overrides: body } }),
    onDone: done(t('subscriptions.limits_applied')),
  })
}
// Access switches: follow the plan or force on/off for this subscription (takes effect at once, no plan/confirm)
const accessForm = reactive(Object.fromEntries(ACCESS_KEYS.map((k) => [k, overrideState(props.subscription.accessOverrides, k)])) as Record<AccessKey, OverrideState>)
const savingAccess = ref(false)
const accessOptions = computed<Option[]>(() => [{ value: 'inherit', label: t('access.inherit') }, { value: 'on', label: t('access.on') }, { value: 'off', label: t('access.off') }])
async function saveAccess() {
  savingAccess.value = true
  try {
    await unwrap(api.PUT('/subscriptions/{subscriptionId}/access-overrides', { params: id(), body: { overrides: overridesBody(accessForm) } }))
    forgetAccess(props.subscription.id)
    push(t('access.saved'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { savingAccess.value = false }
}
function remove() {
  confirmPlan({
    title: t('subscriptions.delete_title', { name: props.subscription.name }),
    request: (confirm) => api.DELETE('/subscriptions/{subscriptionId}', { params: id(), body: { confirm } }),
    onDone: () => { invalidateSubscriptions(); push(t('subscriptions.deleted')); void router.push('/subscriptions') },
    purgeNow: purgeSpec(),
  })
}
</script>

<template>
  <div class="stack">
    <Card v-if="can('subscription.update')" :title="t('subscriptions.rename')">
      <form class="form row-form" @submit.prevent="rename">
        <TextField v-model="name" :label="t('subscriptions.name')" :example="t('subscriptions.name_example')" :hint="t('subscriptions.name_hint')" required class="grow" />
        <Button type="submit" variant="primary" :busy="savingName" :disabled="name === subscription.name || name.length < 2">{{ t('common.save') }}</Button>
      </form>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.change_plan')">
      <p class="muted">{{ t('subscriptions.change_plan_hint') }}</p>
      <div class="row-form">
        <SelectField v-model="planId" :label="t('subscriptions.plan')" :hint="t('subscriptions.plan_hint')" :help="t('subscriptions.plan_help')" :options="plans" class="grow" />
        <Button variant="primary" :disabled="planId === subscription.planId" @click="changePlan">{{ t('subscriptions.review_plan') }}</Button>
      </div>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.limit_overrides')">
      <p class="muted">{{ t('subscriptions.limit_overrides_hint') }}</p>
      <div class="ceil" role="group" :aria-label="t('limits.ceiling.title')">
        <ul class="legend plain">
          <li><span class="sw bar" aria-hidden="true" /> {{ t('limits.ceiling.usage') }}</li>
          <li><span class="sw line" aria-hidden="true" /> {{ t('limits.ceiling.plan') }}</li>
          <li><span class="sw dia" aria-hidden="true" /> {{ t('limits.ceiling.override') }}</li>
        </ul>
        <div v-for="c in ceilings" :key="c.key" class="crow">
          <span class="clabel">{{ t(`limits.${c.key}`) }}</span>
          <span class="track" aria-hidden="true">
            <span class="fill" :style="{ width: c.usedPct }" />
            <span v-if="c.planPct" class="tick" :style="{ left: c.planPct }" />
            <span v-if="c.ownPct" class="dia" :style="{ left: c.ownPct }" />
          </span>
          <span class="cval tabular">{{ c.used }} / {{ c.plan ?? '–' }}<template v-if="c.own != null"> ({{ c.own }})</template></span>
        </div>
        <p class="small muted">{{ t('limits.ceiling.hint') }}</p>
      </div>
      <form class="form" @submit.prevent="applyOverrides">
        <div class="form-row">
          <TextField v-for="k in limitKeys" :key="k" v-model="overrides[k]" type="number" :min="0" :label="t(`limits.${k}`)" :placeholder="String(subscription.limits[k])" :hint="t('limits.override_hint')" :help="k === 'cpu' ? t('limits.cpu_help') : undefined" />
        </div>
        <div><Button type="submit" variant="primary">{{ t('subscriptions.review_plan') }}</Button></div>
      </form>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('access.title')">
      <p class="muted">{{ t('access.override_hint') }}</p>
      <form class="form" @submit.prevent="saveAccess">
        <div class="form-row">
          <SelectField v-for="k in ACCESS_KEYS" :key="k" v-model="accessForm[k]" :label="t(`access.${k}`)" :options="accessOptions" :hint="t('access.current_effective', { state: (subscription.access?.[k] ?? accessDefault(k)) ? t('access.on') : t('access.off') })" :help="t(`access.${k}_help`)" />
        </div>
        <div><Button type="submit" variant="primary" :busy="savingAccess">{{ t('common.save') }}</Button></div>
      </form>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.move_server')">
      <p class="muted">{{ t('subscriptions.move_per_project') }}</p>
      <Button :to="`/projects?subscriptionId=${subscription.id}`">{{ t('subscriptions.to_projects') }}</Button>
    </Card>

    <WebhookManager v-if="can('webhook.manage')" :subscription-id="subscription.id" editable />

    <Card v-if="can('subscription.delete')" :title="t('subscriptions.danger')" tone="danger">
      <p class="muted">{{ t('subscriptions.delete_hint') }}</p>
      <div class="row">
        <Button variant="danger" :icon="Trash2" @click="remove">{{ t('subscriptions.delete') }}</Button>
        <Button v-if="can('system.purge')" :icon="Skull" @click="openPurgeNow(purgeSpec())">{{ t('purge.now') }}</Button>
      </div>
      <p v-if="can('system.purge')" class="muted small">{{ t('purge.now_hint') }}</p>
    </Card>
  </div>
</template>

<style scoped>
.row-form { display: flex; gap: var(--sp-3); align-items: end; flex-wrap: wrap; }
.ceil { display: grid; gap: var(--sp-2); margin: var(--sp-3) 0; }
.legend { display: flex; flex-wrap: wrap; gap: var(--sp-4); font-size: var(--fs-s); color: var(--text-2); }
.legend li { display: flex; align-items: center; gap: var(--sp-2); }
.sw.bar { width: 1.5rem; height: 6px; border-radius: 3px; background: var(--series-1); }
.sw.line { width: 2px; height: 1rem; background: var(--text); }
.sw.dia, .dia { width: 0.7rem; height: 0.7rem; background: var(--accent-fill); transform: rotate(45deg); border: 2px solid var(--surface); box-sizing: content-box; }
.crow { display: grid; grid-template-columns: minmax(6rem, 10rem) minmax(0, 1fr) minmax(6rem, auto); gap: var(--sp-3); align-items: center; font-size: var(--fs-s); }
.track { position: relative; height: 6px; border-radius: 3px; background: var(--viz-track); }
.fill { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 3px; background: var(--series-1); }
.tick { position: absolute; top: -5px; bottom: -5px; width: 2px; margin-left: -1px; background: var(--text); }
.track .dia { position: absolute; top: 50%; margin: -0.5rem 0 0 -0.5rem; }
.cval { text-align: right; font-weight: 600; }
@media (max-width: 520px) { .crow { grid-template-columns: 1fr auto; } .track { grid-column: 1 / -1; order: 3; } }
</style>
