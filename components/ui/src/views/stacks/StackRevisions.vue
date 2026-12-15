<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { History, Undo2 } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { formatDate } from '@/utils/format'
import StackErrorBox from './StackErrorBox.vue'
import { shortCommit, stackError } from './stacks'
import type { StackActions } from './useStackActions'
import type { ComposeStack } from '@/api/types'

/** History of deploys and rollbacks. A rollback brings the files and settings of an older revision back; the DATA is not rolled back. */
const props = defineProps<{ stack: ComposeStack; canManage: boolean; actions: StackActions; /** bump to read again */ version?: string }>()
const list = useLoad(() => { void props.version; void props.stack.status; return unwrap(api.GET('/stacks/{stackId}/revisions', { params: { path: { stackId: props.stack.id } } })) })
const { t } = useI18n()
const items = computed(() => list.data.value?.items ?? [])
</script>

<template>
  <Card :title="t('stacks.history.title')" data-test="stack-revisions">
    <div class="stack">
      <p class="small muted">{{ t('stacks.history.intro') }}</p>
      <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" :lines="4" @retry="list.reload">
        <EmptyState v-if="!items.length" :icon="History" :title="t('stacks.history.empty')" :text="t('stacks.history.empty_hint')" />
        <div v-else class="scroll">
          <table class="tbl">
            <caption class="sr-only">{{ t('stacks.history.title') }}</caption>
            <thead><tr>
              <th scope="col">{{ t('stacks.history.number') }}</th><th scope="col">{{ t('stacks.inspect.commit') }}</th><th scope="col">{{ t('common.status') }}</th>
              <th scope="col">{{ t('stacks.history.trigger') }}</th><th scope="col">{{ t('stacks.history.time') }}</th><th scope="col">{{ t('stacks.history.actor') }}</th>
              <th v-if="canManage" scope="col" class="end">{{ t('common.actions') }}</th>
            </tr></thead>
            <tbody>
              <template v-for="r in items" :key="r.id">
                <tr :data-revision="r.number">
                  <th scope="row">#{{ r.number }} <Badge v-if="r.current" tone="ok">{{ t('stacks.history.current') }}</Badge></th>
                  <td><code>{{ shortCommit(r.commit) }}</code></td>
                  <td><StatusBadge kind="stackrevision" :value="r.status" /></td>
                  <td>{{ t(`stacks.history.trigger_${r.trigger}`) }}</td>
                  <td>{{ formatDate(r.finishedAt ?? r.createdAt) }}</td>
                  <td>{{ r.actor ?? '' }}</td>
                  <td v-if="canManage" class="end"><Button v-if="r.rollbackTarget" size="s" variant="ghost" :icon="Undo2" :disabled="stack.status === 'deploying'" :data-test="`stack-rollback-${r.number}`" @click="actions.rollback(r)">{{ t('stacks.history.rollback') }}</Button></td>
                </tr>
                <tr v-if="stackError(r.error)" class="errrow"><td :colspan="canManage ? 7 : 6"><StackErrorBox :error="stackError(r.error)!" /></td></tr>
              </template>
            </tbody>
          </table>
        </div>
        <p class="small muted">{{ t('stacks.history.data_note') }}</p>
      </LoadState>
    </div>
  </Card>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
.end { text-align: end; }
.errrow td { padding-top: 0; }
</style>
