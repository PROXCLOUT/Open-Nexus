<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { invalidateSubscriptions } from '@/api/lists'
import WebhookManager from '@/components/domain/WebhookManager.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import type { Subscription } from '@/api/types'

/** Settings: rename, plan change, limit overrides, move to another server, delete. Heavy actions run through plan/confirm. */
const props = defineProps<{ subscription: Subscription }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const router = useRouter()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const name = ref(props.subscription.name)
const savingName = ref(false)
const plans = ref<Option[]>([])
const nodes = ref<Option[]>([])
const planId = ref(props.subscription.planId)
const nodeId = ref('')
type LimitKey = 'cpu' | 'memoryMB' | 'diskGB' | 'maxServices' | 'maxDomains' | 'maxDatabases' | 'backupRetentionDays'
const limitKeys: LimitKey[] = ['cpu', 'memoryMB', 'diskGB', 'maxServices', 'maxDomains', 'maxDatabases', 'backupRetentionDays']
const overrides = reactive<Record<LimitKey, string>>(Object.fromEntries(limitKeys.map((k) => [k, props.subscription.limitOverrides[k] == null ? '' : String(props.subscription.limitOverrides[k])])) as Record<LimitKey, string>)

onMounted(async () => {
  if (!can('subscription.limits')) return
  try {
    plans.value = (await unwrap(api.GET('/plans', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items.map((p) => ({ value: p.id, label: p.name }))
    nodes.value = (await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100, role: 'web' }) } }))).items.filter((n) => n.id !== props.subscription.nodeId).map((n) => ({ value: n.id, label: n.name }))
  } catch { /* the sections stay empty; the error appears when a plan is requested */ }
})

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
function move() {
  confirmPlan({
    title: t('subscriptions.move_server'),
    request: (confirm) => api.POST('/subscriptions/{subscriptionId}/move', { params: id(), body: { confirm, nodeId: nodeId.value } }),
    onDone: done(t('subscriptions.moved')),
  })
}
function remove() {
  confirmPlan({
    title: t('subscriptions.delete_title', { name: props.subscription.name }),
    request: (confirm) => api.DELETE('/subscriptions/{subscriptionId}', { params: id(), body: { confirm } }),
    onDone: () => { invalidateSubscriptions(); push(t('subscriptions.deleted')); void router.push('/subscriptions') },
  })
}
</script>

<template>
  <div class="stack">
    <Card v-if="can('subscription.update')" :title="t('subscriptions.rename')">
      <form class="form row-form" @submit.prevent="rename">
        <TextField v-model="name" :label="t('subscriptions.name')" required class="grow" />
        <Button type="submit" variant="primary" :busy="savingName" :disabled="name === subscription.name || name.length < 2">{{ t('common.save') }}</Button>
      </form>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.change_plan')">
      <p class="muted">{{ t('subscriptions.change_plan_hint') }}</p>
      <div class="row-form">
        <SelectField v-model="planId" :label="t('subscriptions.plan')" :options="plans" class="grow" />
        <Button variant="primary" :disabled="planId === subscription.planId" @click="changePlan">{{ t('subscriptions.review_plan') }}</Button>
      </div>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.limit_overrides')">
      <p class="muted">{{ t('subscriptions.limit_overrides_hint') }}</p>
      <form class="form" @submit.prevent="applyOverrides">
        <div class="form-row">
          <TextField v-for="k in limitKeys" :key="k" v-model="overrides[k]" type="number" :min="0" :label="t(`limits.${k}`)" :placeholder="String(subscription.limits[k])" />
        </div>
        <div><Button type="submit" variant="primary">{{ t('subscriptions.review_plan') }}</Button></div>
      </form>
    </Card>

    <Card v-if="can('subscription.limits')" :title="t('subscriptions.move_server')">
      <p class="muted">{{ t('subscriptions.move_hint', { node: subscription.nodeName ?? subscription.nodeId }) }}</p>
      <div class="row-form">
        <SelectField v-model="nodeId" :label="t('subscriptions.server')" :options="nodes" :empty="t('common.choose')" class="grow" />
        <Button variant="primary" :disabled="!nodeId" @click="move">{{ t('subscriptions.review_plan') }}</Button>
      </div>
    </Card>

    <WebhookManager v-if="can('webhook.manage')" :subscription-id="subscription.id" editable />

    <Card v-if="can('subscription.delete')" :title="t('subscriptions.danger')" tone="danger">
      <p class="muted">{{ t('subscriptions.delete_hint') }}</p>
      <Button variant="danger" :icon="Trash2" @click="remove">{{ t('subscriptions.delete') }}</Button>
    </Card>
  </div>
</template>

<style scoped>
.row-form { display: flex; gap: var(--sp-3); align-items: end; flex-wrap: wrap; }
</style>
