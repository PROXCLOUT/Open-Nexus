<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Globe, Link2, Lock, Hourglass, TriangleAlert, Plus, Trash2, Pencil, Network } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { allServices } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import StateCard from './StateCard.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'
import DomainConnect from './DomainConnect.vue'
import DomainRenameDialog from '@/components/domain/DomainRenameDialog.vue'
import type { Domain } from '@/api/types'

/** Customer domains: cards with a sentence each; the connect flow replaces the list (full page, works on a phone). */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data, loading, error, reload } = useLoad(async () => (await unwrap(api.GET('/domains', { params: { query: query({ perPage: 100, sort: 'hostname' }) } }))).items)
const names = ref(new Map<string, string>())
onMounted(async () => { try { names.value = new Map((await allServices()).map((s) => [s.id, s.name])) } catch { /* targets show without names */ } })

const renaming = ref<Domain | null>(null)
const connecting = () => route.query.new === '1' || !!route.query.connect
function close() { void router.replace({ path: '/domains' }); void reload() }

function card(d: Domain) {
  if (d.verification.status === 'failed') return { tone: 'danger' as const, icon: TriangleAlert, title: t('cust.domain.s_failed', { name: d.hostname }), text: t('cust.domain.s_failed_hint') }
  if (d.verification.status === 'pending') return { tone: 'warn' as const, icon: Hourglass, title: t('cust.domain.s_waiting', { name: d.hostname }), text: t('cust.domain.s_waiting_hint') }
  if (d.certificate === 'active') return { tone: 'ok' as const, icon: Lock, title: t('cust.domain.s_ok', { name: d.hostname }), text: d.serviceId && names.value.get(d.serviceId) ? t('cust.domain.s_ok_target', { site: names.value.get(d.serviceId) }) : undefined }
  return { tone: 'info' as const, icon: Globe, title: t('cust.domain.s_securing', { name: d.hostname }), text: t('cust.domain.s_securing_hint') }
}
function remove(d: Domain) {
  confirmPlan({
    title: t('domains.delete_title', { hostname: d.hostname }),
    request: (confirm) => api.DELETE('/domains/{domainId}', { params: { path: { domainId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('domains.deleted')); void reload() },
  })
}
</script>

<template>
  <PageHeader :title="t('domains.title')" :subtitle="t('domains.subtitle.simple')">
    <Button v-if="!connecting() && can('domain.manage') && data?.length" variant="primary" :icon="Plus" to="/domains?new=1">{{ t('cust.domain.connect') }}</Button>
  </PageHeader>
  <DomainConnect v-if="connecting()" :key="String(route.query.connect ?? 'new')" :existing-id="route.query.connect ? String(route.query.connect) : undefined" @close="close" @changed="reload" />
  <LoadState v-else :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <FriendlyEmpty v-if="!data?.length" :icon="Globe" :accent="Link2" :title="t('cust.domain.empty')" :text="t('cust.domain.empty_hint')">
      <Button v-if="can('domain.manage')" variant="primary" :icon="Link2" to="/domains?new=1">{{ t('cust.domain.connect') }}</Button>
    </FriendlyEmpty>
    <ul v-else class="plain list">
      <li v-for="d in data" :key="d.id">
        <StateCard :tone="card(d).tone" :icon="card(d).icon" :title="card(d).title" :text="card(d).text">
          <div class="acts">
            <Button v-if="d.verification.status !== 'verified'" variant="primary" :to="`/domains?connect=${d.id}`">{{ t('cust.card.show_steps') }}</Button>
            <Button v-if="can('domain.manage')" variant="ghost" :icon="Pencil" @click="renaming = d">{{ t('cust.domain.rename') }}</Button>
            <Button v-if="can('dns.read')" variant="ghost" :icon="Network" :to="`/domains/${d.id}/dns`">{{ t('cust.domain.dns') }}</Button>
            <Button v-if="can('domain.manage')" variant="ghost" :icon="Trash2" :aria-label="t('cust.domain.remove', { name: d.hostname })" @click="remove(d)">{{ t('cust.domain.remove_short') }}</Button>
          </div>
        </StateCard>
      </li>
    </ul>
  </LoadState>
  <DomainRenameDialog v-if="renaming" :domain="renaming" simple @close="renaming = null" @renamed="reload" />
</template>

<style scoped>
.list { display: grid; gap: var(--sp-3); max-width: 62rem; }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
</style>
