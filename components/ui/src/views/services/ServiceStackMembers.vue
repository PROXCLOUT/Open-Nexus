<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Globe, Database, ExternalLink } from 'lucide-vue-next'
import Card from '@/components/ui/Card.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import type { Service } from '@/api/types'

/** What belongs to a stack application ("KIWI"): its website and its database, with status and a way in. The template service is just the carrier. */
defineProps<{ service: Service; website?: Service | null; database?: Service | null }>()
const { t } = useI18n()
</script>

<template>
  <Card :title="t('services.stack.members')" data-test="stack-members">
    <p class="muted small">{{ t('services.stack.members_intro', { name: service.name }) }}</p>
    <ul class="plain stack-s">
      <li v-if="website" class="row">
        <Globe :size="16" aria-hidden="true" />
        <RouterLink :to="`/services/${website.id}`" class="entity-link">{{ website.name }}</RouterLink>
        <span class="small muted">{{ t('services.stack.role_website') }}</span>
        <StatusBadge kind="service" :value="website.status" />
        <a v-if="website.url" :href="website.url" target="_blank" rel="noopener noreferrer" class="small">{{ website.url }} <ExternalLink :size="12" aria-hidden="true" /></a>
      </li>
      <li v-if="database" class="row">
        <Database :size="16" aria-hidden="true" />
        <RouterLink :to="`/services/${database.id}`" class="entity-link">{{ database.name }}</RouterLink>
        <span class="small muted">{{ t('services.stack.role_database') }}</span>
        <StatusBadge kind="service" :value="database.status" />
      </li>
    </ul>
  </Card>
</template>
