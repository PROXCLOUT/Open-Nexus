<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, ShieldAlert, ShieldOff, SlidersHorizontal, ShieldMinus, ListChecks } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import WafEvents from './WafEvents.vue'
import WafSiteDialog from './WafSiteDialog.vue'
import WafSiteExclusions from './WafSiteExclusions.vue'

/** Customer view of one website: "Geschützt – 1.240 abgewehrt". Change the mode and manage exclusions as far as the capability `waf.manage` allows. */
const props = defineProps<{ domainId: string; hostname: string }>()
const { t, te } = useI18n()
const { can, simple } = useAuth()
const manage = computed(() => can('waf.manage'))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/sites/{domainId}/waf', { params: { path: { domainId: props.domainId } } })))

const state = computed(() => data.value?.card.state ?? 'off')
const icon = computed(() => (state.value === 'protected' ? ShieldCheck : state.value === 'detect_only' ? ShieldAlert : ShieldOff))
const tone = computed(() => (state.value === 'protected' ? 'ok' : state.value === 'detect_only' ? 'warn' : 'danger'))
const headline = computed(() => {
  const c = data.value?.card
  if (!c) return ''
  return te(c.simpleKey) ? t(c.simpleKey, { count: c.blocked }) : t(`waf.card.${c.state}`, { count: c.blocked })
})
const editing = ref(false)
const section = ref<'' | 'exclusions' | 'events'>('')
const toggle = (s: 'exclusions' | 'events') => { section.value = section.value === s ? '' : s }
</script>

<template>
  <Card :title="t('secwaf.card.title')">
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="3" @retry="reload">
      <div v-if="data" class="stack">
        <div class="row head">
          <Badge :tone="tone" :icon="icon">{{ t(`secwaf.card.state.${state}`) }}</Badge>
          <strong class="line">{{ headline }}</strong>
        </div>
        <p class="muted">{{ t('secwaf.card.window', { hours: data.card.windowHours }) }} {{ simple ? t('secwaf.card.explain_simple') : t('secwaf.card.explain') }}</p>
        <dl v-if="!simple" class="kv">
          <dt>{{ t('secwaf.site.mode') }}</dt><dd>{{ t(`secwaf.mode.${data.effective.mode}`) }}</dd>
          <dt>{{ t('secwaf.site.paranoia') }}</dt><dd>{{ data.effective.paranoia }}</dd>
          <dt>{{ t('secwaf.site.crs') }}</dt><dd>{{ data.effective.crsVersion }}</dd>
          <dt>{{ t('secwaf.col.exclusions') }}</dt><dd>{{ data.exclusionCount ?? 0 }}</dd>
        </dl>
        <HelpDisclosure :text="t('secwaf.card.help')" />
        <div v-if="manage" class="row">
          <Button :icon="SlidersHorizontal" @click="editing = true">{{ t('secwaf.card.change') }}</Button>
          <Button variant="ghost" :icon="ShieldMinus" :aria-expanded="section === 'exclusions'" @click="toggle('exclusions')">{{ t('secwaf.card.exclusions') }}</Button>
          <Button variant="ghost" :icon="ListChecks" :aria-expanded="section === 'events'" @click="toggle('events')">{{ t('secwaf.card.request') }}</Button>
        </div>
        <WafSiteExclusions v-if="manage && section === 'exclusions'" :domain-id="domainId" @changed="reload" />
        <div v-if="manage && section === 'events'" class="stack">
          <p class="muted">{{ t('secwaf.card.request_help') }}</p>
          <WafEvents :domain-id="domainId" compact :per-page="10" @excluded="reload" />
        </div>
      </div>
    </LoadState>
    <WafSiteDialog v-if="editing && data" :domain-id="domainId" :hostname="hostname" :waf="data" @close="editing = false" @saved="reload" />
  </Card>
</template>

<style scoped>
.head { align-items: center; }
.line { font-size: var(--fs-l, 1.1rem); }
</style>
