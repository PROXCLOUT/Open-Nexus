<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useObjectContext } from '@/composables/useObjectContext'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { useRouter } from 'vue-router'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import DomainRenameDialog from '@/components/domain/DomainRenameDialog.vue'
import DomainDnsPanel from '@/components/domain/DomainDnsPanel.vue'
import SiteWafCard from '@/components/security/waf/SiteWafCard.vue'
import PreviousHostnames from '@/components/domain/PreviousHostnames.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'

/** One domain: overview (status, target, former names, "Domain ändern") and, in the sidebar section "DNS", its DNS records. */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const { data: domain, loading, error, reload } = useLoad(() => unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: props.id } } })))
useObjectContext(computed(() => domain.value ? {
  name: domain.value.hostname,
  status: { badge: 'status' as const, kind: 'verification', value: domain.value.verification.status },
  parent: { type: 'project' as const, id: domain.value.projectId },
} : null))

const allowed = computed(() => ['overview', ...(can('dns.read') ? ['dns'] : [])])
const tab = useTabQuery(allowed)
const renaming = ref(false)
const manage = computed(() => can('domain.manage'))

function verify() { if (domain.value) void run(() => unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: props.id } } })), t('domains.verify_done'), () => reload()) }
function remove() {
  const d = domain.value
  if (!d) return
  confirmPlan({
    title: t('domains.delete_title', { hostname: d.hostname }),
    request: (confirm) => api.DELETE('/domains/{domainId}', { params: { path: { domainId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('domains.deleted')); void router.push('/domains') },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!domain" :lines="5" @retry="reload">
    <template v-if="domain">
      <PageHeader :title="domain.hostname" :subtitle="simple ? t('domains.detail.subtitle.simple') : t('domains.detail.subtitle')">
        <template #status><StatusBadge kind="verification" :value="domain.verification.status" /><StatusBadge kind="certificate" :value="domain.certificate" /></template>
        <Button v-if="manage" variant="primary" :icon="Pencil" @click="renaming = true">{{ t('domains.rename.action') }}</Button>
        <template v-if="manage" #more>
          <Button v-if="domain.verification.status !== 'verified'" variant="ghost" :icon="ShieldCheck" @click="verify">{{ t('domains.check_now') }}</Button>
          <Button variant="ghost" :icon="Trash2" @click="remove">{{ t('common.delete') }}</Button>
        </template>
      </PageHeader>

      <template v-if="tab === 'overview'">
        <div class="layout-side">
          <div class="stack">
            <Card :title="t('domains.detail.facts')">
              <dl class="kv">
                <dt>{{ t('domains.hostname') }}</dt><dd><strong>{{ domain.hostname }}</strong></dd>
                <dt>{{ t('domains.service') }}</dt>
                <dd><RouterLink v-if="domain.serviceId" :to="`/services/${domain.serviceId}`">{{ t('domains.detail.open_service') }}</RouterLink><span v-else class="muted">{{ t('domains.no_service') }}</span></dd>
                <dt>{{ t('domains.verification') }}</dt><dd><StatusBadge kind="verification" :value="domain.verification.status" /></dd>
                <dt>{{ t('domains.certificate') }}</dt><dd><StatusBadge kind="certificate" :value="domain.certificate" /></dd>
                <template v-if="!simple">
                  <dt>{{ t('domains.detail.target') }}</dt><dd><code>{{ domain.dnsTarget.type }} {{ domain.dnsTarget.value }}</code></dd>
                </template>
                <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(domain.createdAt) }}</dd>
              </dl>
            </Card>
            <SiteWafCard v-if="can('waf.read')" :domain-id="domain.id" :hostname="domain.hostname" />
            <Card v-if="domain.previousHostnames?.length" :title="t('domains.prev.title')">
              <p class="muted">{{ simple ? t('domains.prev.text.simple') : t('domains.prev.text') }}</p>
              <PreviousHostnames :items="domain.previousHostnames" />
            </Card>
          </div>
          <Card v-if="can('dns.read')" :title="t('domains.detail.dns_title')">
            <p>{{ domain.dnsZoneId ? (simple ? t('domains.detail.dns_managed.simple') : t('domains.detail.dns_managed')) : (simple ? t('domains.detail.dns_external.simple') : t('domains.detail.dns_external')) }}</p>
            <Button :to="`/domains/${domain.id}/dns`">{{ t('domains.detail.dns_open') }}</Button>
          </Card>
        </div>
      </template>
      <DomainDnsPanel v-else-if="tab === 'dns'" :domain="domain" @changed="reload" />

      <DomainRenameDialog v-if="renaming" :domain="domain" :simple="simple" @close="renaming = false" @renamed="reload" />
    </template>
  </LoadState>
</template>
