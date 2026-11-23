<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import Badge from '@/components/Badge.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t, n } = useI18n()
const { data: nodes, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/nodes')))
usePolling(reload, 10_000)

function uptime(seconds = 0) {
  const days = Math.floor(seconds / 86400)
  return days ? t('operator.nodes.days', { count: days }) : t('operator.nodes.hours', { count: Math.floor(seconds / 3600) })
}
</script>

<template>
  <h1>{{ t('operator.nav.nodes') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="nodes">
    <EmptyState v-if="!nodes.length" :title="t('operator.nodes.empty')" />
    <div class="grid">
      <article v-for="node in nodes" :key="node.name" class="card stack">
        <div class="row between">
          <h2>{{ node.name }}</h2>
          <Badge :tone="node.healthy ? 'ok' : 'danger'">{{ node.healthy ? t('operator.nodes.healthy') : t('operator.nodes.unhealthy') }}</Badge>
        </div>
        <dl>
          <dt>{{ t('operator.nodes.version') }}</dt><dd>{{ node.version }} <Badge v-if="node.channel">{{ t(`channel.${node.channel}`) }}</Badge></dd>
          <dt>{{ t('operator.nodes.cpu') }}</dt><dd>{{ n(node.cpuCount ?? 0) }}</dd>
          <dt>{{ t('operator.nodes.memory') }}</dt>
          <dd>
            <meter :value="node.memoryUsedMB ?? 0" :max="node.memoryTotalMB || 1" :aria-label="t('operator.nodes.memory')" />
            {{ t('operator.nodes.memory_of', { used: n((node.memoryUsedMB ?? 0) / 1024, 'decimal'), total: n((node.memoryTotalMB ?? 0) / 1024, 'decimal') }) }}
          </dd>
          <dt>{{ t('operator.nodes.cells') }}</dt><dd>{{ n(node.cells ?? 0) }}</dd>
        </dl>
        <section v-if="node.checks?.length" :aria-label="t('operator.nodes.checks')">
          <h3>{{ t('operator.nodes.checks') }}</h3>
          <ul class="list">
            <li v-for="c in node.checks" :key="c.name" class="row between">
              <span>{{ c.name }} <span class="muted">{{ c.detail }}</span></span>
              <Badge :tone="c.ok ? 'ok' : 'danger'">{{ c.ok ? t('common.ok') : t('common.failed') }}</Badge>
            </li>
          </ul>
        </section>
        <Advanced>
          <dl>
            <dt>{{ t('operator.nodes.backend') }}</dt><dd class="mono">{{ node.backend }}</dd>
            <dt>{{ t('operator.nodes.uptime') }}</dt><dd>{{ uptime(node.uptimeSeconds) }}</dd>
          </dl>
        </Advanced>
      </article>
    </div>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
h2 { margin: 0; }
dl { margin: 0; display: grid; grid-template-columns: auto 1fr; gap: .25rem 1rem; }
dt { color: var(--muted); }
dd { margin: 0; }
meter { width: 6rem; vertical-align: middle; }
</style>
