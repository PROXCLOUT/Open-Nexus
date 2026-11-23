<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Ban, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { demoIp } from '../data/demo'
import { countryName } from '../geo/countries'
import type { IpDetail } from '../data/model'

/**
 * IP drill-down (operators, `security.ip.read`): reason is mandatory, the call is audited (`security.ip.viewed`) and needs a fresh
 * confirmation of the identity (the global re-auth dialog appears on 403). Ban / unban use the normal operations.
 */
const props = defineProps<{ ip: string; reason: string; demo?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const toasts = useToasts()
const detail = ref<IpDetail>()
const error = ref('')
const busy = ref(false)
const banReason = ref('')
const hours = ref('24')

onMounted(async () => {
  if (props.demo) { detail.value = demoIp(props.ip); return }
  try { detail.value = await unwrap(api.GET('/security/ip/{ip}', { params: { path: { ip: props.ip }, query: query({ reason: props.reason, range: '7d' }) } })) } catch (e) { error.value = errorMessage(e) }
})

const can = (id: string) => detail.value?.actions.find((a) => a.id === id)?.available !== false
const activeBans = computed(() => (detail.value?.bans ?? []).filter((b) => b.active))

async function ban() {
  if (banReason.value.trim().length < 5) { error.value = t('cc.act.reason_short'); return }
  if (props.demo) { toasts.push(t('cc.act.demo_noop'), 'info'); return }
  busy.value = true; error.value = ''
  try {
    await unwrap(api.POST('/system/intrusion-prevention/decisions', { body: { target: props.ip, durationSeconds: Number(hours.value) * 3600, reason: banReason.value.trim() } as never }))
    toasts.push(t('cc.act.ip.banned'))
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function unban(id: string) {
  if (props.demo) { toasts.push(t('cc.act.demo_noop'), 'info'); return }
  busy.value = true; error.value = ''
  try {
    await unwrap(api.DELETE('/system/intrusion-prevention/decisions/{decisionId}', { params: { path: { decisionId: id } } }))
    toasts.push(t('cc.act.ip.unbanned'))
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <Dialog :title="t('cc.act.ip.title')" @close="emit('close')">
    <Skeleton v-if="!detail && !error" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="detail">
      <p class="ip mono">{{ detail.ip }}</p>
      <dl class="facts">
        <dt>{{ t('cc.act.ip.origin') }}</dt><dd>{{ countryName(detail.country, locale) }} <span class="mono">{{ detail.asn ? `AS${detail.asn}` : '' }}</span> {{ detail.asnName }}</dd>
        <dt>{{ t('cc.act.ip.class') }}</dt><dd>{{ t(`cc.act.ip.class.${detail.classification ?? 'unknown'}`) }}</dd>
        <dt>{{ t('cc.act.ip.logins') }}</dt><dd class="mono">{{ detail.loginFailures ?? 0 }}</dd>
        <dt>{{ t('cc.act.ip.waf') }}</dt><dd class="mono">{{ detail.wafHits?.length ?? 0 }}</dd>
        <dt>{{ t('cc.act.ip.seen') }}</dt><dd class="mono">{{ detail.firstSeenAt ? new Date(detail.firstSeenAt).toLocaleDateString(locale) : '–' }} – {{ detail.lastSeenAt ? new Date(detail.lastSeenAt).toLocaleString(locale) : '–' }}</dd>
      </dl>
      <p class="audit small">{{ t('cc.act.ip.audit') }}</p>
      <div v-if="activeBans.length" class="bans">
        <div v-for="b in activeBans" :key="b.id" class="row">
          <ShieldCheck :size="16" aria-hidden="true" /> <span>{{ t('cc.act.ip.active_ban', { origin: b.origin }) }}</span>
          <Button size="s" variant="secondary" :busy="busy" @click="unban(b.id)">{{ t('cc.act.ip.unban') }}</Button>
        </div>
      </div>
      <div v-if="can('ban')" class="banform">
        <TextField v-model="banReason" :label="t('cc.act.reason')" :hint="t('cc.act.ip.ban_hint')" />
        <label class="dur">{{ t('cc.act.ip.duration') }}
          <select v-model="hours"><option value="1">1 h</option><option value="24">24 h</option><option value="168">7 d</option><option value="720">30 d</option></select>
        </label>
        <Button variant="danger" :busy="busy" :icon="Ban" @click="ban">{{ t('cc.act.ip.ban') }}</Button>
      </div>
    </template>
    <template #footer><Button variant="ghost" @click="emit('close')">{{ t('common.close') }}</Button></template>
  </Dialog>
</template>

<style scoped>
.ip { font-size: var(--fs-l); margin: 0 0 var(--sp-3); }
.mono { font-family: var(--mono); }
.facts { display: grid; grid-template-columns: auto 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; font-size: var(--fs-s); }
.facts dt { color: var(--text-2); } .facts dd { margin: 0; }
.audit { color: var(--text-2); margin: var(--sp-3) 0; } .small { font-size: var(--fs-xs); }
.row { display: flex; align-items: center; gap: var(--sp-2); margin-bottom: var(--sp-2); }
.banform { display: grid; gap: var(--sp-2); border-top: 1px solid var(--border); padding-top: var(--sp-3); }
.dur { display: grid; gap: var(--sp-1); font-size: var(--fs-s); color: var(--text-2); }
.dur select { min-height: var(--control-h); background: var(--surface-2); color: var(--text); border: 1px solid var(--border-strong); border-radius: var(--radius); padding: 0 var(--sp-2); font: inherit; }
.err { color: var(--danger); }
</style>
