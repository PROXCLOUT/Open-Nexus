<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Table2, DatabaseZap } from 'lucide-vue-next'
import { useDbAdmin } from '@/composables/useDbAdmin'
import { toolForEngine } from '@/utils/dbadmin'
import Button from '@/components/ui/Button.vue'

/** Short form of the panel for lists of databases: opens the tool with full rights (read-only is chosen on the database page). */
const props = defineProps<{ serviceId: string; engine: string }>()
const { t } = useI18n()
const { busy, open } = useDbAdmin(() => props.serviceId)
const tool = computed(() => toolForEngine(props.engine))
const name = computed(() => (tool.value === 'adminer' ? 'Adminer' : 'phpMyAdmin'))
</script>

<template>
  <Button v-if="tool" size="s" variant="ghost" :icon="tool === 'adminer' ? DatabaseZap : Table2" :disabled="busy" @click.stop="open(false)">{{ t('services.dbadmin.open_short', { tool: name }) }}</Button>
</template>
