<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import StateCard from '@/components/StateCard.vue'
import EmptyState from '@/components/EmptyState.vue'
import Button from '@/components/Button.vue'

const { t, d } = useI18n()

const { data, error, loading, reload } = useLoad(async () => {
  const projects = await unwrap(api.GET('/projects'))
  const sites = await Promise.all(
    projects.map((p) => unwrap(api.GET('/projects/{projectId}/sites', { params: { path: { projectId: p.id } } }))),
  )
  return { projects, sites: sites.flat() }
})

const siteTone = { online: 'ok', deploying: 'info', stopped: 'warn', error: 'danger' } as const
const allGood = computed(() => {
  const v = data.value
  return !!v && v.sites.every((s) => s.status === 'online') && v.projects.every((p) => p.summary?.lastRestoreTestAt)
})

function backup(p: { summary?: { lastSnapshotAt?: string | null; lastRestoreTestAt?: string | null } }) {
  const s = p.summary
  if (s?.lastRestoreTestAt) return { tone: 'ok' as const, text: t('studio.overview.backup_checked', { date: d(new Date(s.lastRestoreTestAt), 'short') }) }
  if (s?.lastSnapshotAt) return { tone: 'warn' as const, text: t('studio.overview.backup_unchecked', { date: d(new Date(s.lastSnapshotAt), 'short') }) }
  return { tone: 'warn' as const, text: t('studio.overview.backup_none') }
}
</script>

<template>
  <h1>{{ t('studio.overview.title') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }} <Button @click="reload">{{ t('common.retry') }}</Button></p>
  <template v-else-if="data">
    <EmptyState v-if="!data.projects.length" :title="t('studio.overview.empty')" :hint="t('studio.overview.empty_hint')">
      <Button variant="primary" to="/studio/websites/new">{{ t('studio.websites.create') }}</Button>
    </EmptyState>
    <template v-else>
      <p class="lead">{{ allGood ? t('studio.overview.all_good') : t('studio.overview.needs_attention') }}</p>
      <div class="grid">
        <StateCard v-for="s in data.sites" :key="s.id" :tone="siteTone[s.status]" :title="t(`studio.site.${s.status}`, { name: s.name })">
          <template #action>
            <Button v-if="s.status === 'online' && s.url" variant="primary" :href="s.url">{{ t('studio.site.open') }}</Button>
            <Button v-else-if="s.status === 'error'" variant="primary" to="/studio/help">{{ t('studio.site.get_help') }}</Button>
            <Button v-else variant="primary" to="/studio/websites">{{ t('studio.site.show') }}</Button>
          </template>
        </StateCard>
        <StateCard v-for="p in data.projects.filter((x) => x.status === 'provisioning')" :key="`prov-${p.id}`" tone="info" :title="t('studio.overview.provisioning', { name: p.name })">
          <template #action><Button variant="primary" @click="reload">{{ t('common.refresh') }}</Button></template>
        </StateCard>
        <StateCard v-for="p in data.projects.filter((x) => x.status === 'ready')" :key="`bk-${p.id}`" :tone="backup(p).tone" :title="backup(p).text">
          <template #action><Button variant="primary" to="/studio/restore">{{ t('studio.overview.time_travel') }}</Button></template>
        </StateCard>
        <StateCard v-if="!data.projects.some((p) => p.summary?.domains)" tone="info" :title="t('studio.overview.no_domain')">
          <template #action><Button variant="primary" to="/studio/domains/new">{{ t('studio.domains.connect') }}</Button></template>
        </StateCard>
      </div>
    </template>
  </template>
</template>

<style scoped>
.lead { font-size: 1.2em; }
.error { color: var(--danger); }
</style>
