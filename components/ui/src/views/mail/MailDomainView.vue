<script setup lang="ts">
import { useCrumbTitle } from '@/composables/useCrumbs'
import { computed, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Activity, Inbox, Shuffle, Smartphone, ShieldAlert, Globe } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { ampelTone, domainStatusTone } from '@/utils/mail'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Tabs from '@/components/ui/Tabs.vue'
import DomainOverviewPanel from './panels/DomainOverviewPanel.vue'
import DomainMailboxesPanel from './panels/DomainMailboxesPanel.vue'
import DomainAliasesPanel from './panels/DomainAliasesPanel.vue'
import DomainClientSetupPanel from './panels/DomainClientSetupPanel.vue'
import DomainSpamPanel from './panels/DomainSpamPanel.vue'
import DomainWebmailPanel from './panels/DomainWebmailPanel.vue'

/** One mail domain: overview, mailboxes, aliases and catch-all, mail program setup, spam and viruses, Webmail. */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { data: domain, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}', { params: { path: { mailDomainId: props.id } } })))
useCrumbTitle(computed(() => domain.value?.domain))

const TABS: { id: string; icon: Component; component: Component }[] = [
  { id: 'overview', icon: Activity, component: DomainOverviewPanel },
  { id: 'mailboxes', icon: Inbox, component: DomainMailboxesPanel },
  { id: 'aliases', icon: Shuffle, component: DomainAliasesPanel },
  { id: 'setup', icon: Smartphone, component: DomainClientSetupPanel },
  { id: 'spam', icon: ShieldAlert, component: DomainSpamPanel },
  { id: 'webmail', icon: Globe, component: DomainWebmailPanel },
]
const allowed = computed(() => TABS.map((x) => x.id))
const tab = useTabQuery(allowed)
const active = computed(() => TABS.find((x) => x.id === tab.value))
const items = computed(() => TABS.map((x) => ({ id: x.id, icon: x.icon, label: t(`mail.tab.${x.id}`) })))
const canManage = computed(() => can('mail.manage') && !!domain.value && domain.value.status !== 'pending_deletion')
const ampel = (a: string) => (simple.value ? t(`mail.ampel.${a}.simple`) : t(`mail.ampel.${a}`))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!domain" :lines="6" @retry="reload">
    <template v-if="domain">
      <PageHeader :title="domain.domain" :subtitle="simple ? t('mail.domain.subtitle.simple') : t('mail.domain.subtitle')">
        <template #status>
          <Badge :tone="domainStatusTone(domain.status)">{{ t(`mail.domain.status.${domain.status}`) }}</Badge>
          <Badge :tone="ampelTone(domain.deliverability)">{{ ampel(domain.deliverability) }}</Badge>
        </template>
      </PageHeader>
      <Tabs :items="items" :model-value="tab" :label="t('mail.tab.label')" @update:model-value="tab = $event" />
      <div class="pane">
        <component :is="active.component" v-if="active" :key="active.id" :domain="domain" :can-manage="canManage" @changed="reload" />
      </div>
    </template>
  </LoadState>
</template>

<style scoped>
.pane { margin-top: var(--sp-4); }
</style>
