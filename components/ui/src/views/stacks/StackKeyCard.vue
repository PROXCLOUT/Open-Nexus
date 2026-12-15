<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ExternalLink, KeyRound, RefreshCw, ShieldCheck, Trash2, TerminalSquare } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import CopyField from '@/components/ui/CopyField.vue'
import type { StackKey } from '@/api/types'

/**
 * Deploy key of a stack and the approval on the server. Only the PUBLIC key is shown; the private half never leaves the server.
 * Order: key into GitHub first (read only), then approve on the server (the command reads the fingerprint from the server's key file).
 */
const props = defineProps<{ stackKey: StackKey; canManage?: boolean; /** the stack was never deployed: the key may still be removed */ canDelete?: boolean; busy?: boolean }>()
const emit = defineEmits<{ rotate: []; remove: []; recheck: [] }>()
const { t } = useI18n()

const approval = computed(() => props.stackKey.approval)
const tone = computed<Tone>(() => ({ approved: 'ok', pending: 'info', mismatch: 'warn', insecure: 'danger', unknown: 'neutral' }[approval.value.state] as Tone))
// only the GitHub page is linked; any other address from the server is ignored
const github = computed(() => (props.stackKey.githubUrl?.startsWith('https://github.com/') ? props.stackKey.githubUrl : undefined))
const pending = computed(() => props.stackKey.pending)
</script>

<template>
  <Card :title="t('stacks.key.title')" data-test="stack-key-card">
    <div class="stack">
      <p class="small muted">{{ t('stacks.key.intro') }}</p>

      <section class="stack" :aria-label="t('stacks.key.step_github')">
        <h3 class="sec"><KeyRound :size="16" aria-hidden="true" /> {{ t('stacks.key.step_github') }}</h3>
        <CopyField :label="t('stacks.key.public_key')" :value="stackKey.publicKey" multiline data-test="stack-key-public" />
        <dl class="kv">
          <dt>{{ t('stacks.key.fingerprint') }}</dt><dd><code data-test="stack-key-fingerprint">{{ stackKey.fingerprint }}</code></dd>
          <dt>{{ t('stacks.key.repository') }}</dt><dd><code>{{ stackKey.repo }}</code> <span class="muted">({{ stackKey.ref }})</span></dd>
          <dt>{{ t('stacks.key.host_key') }}</dt><dd><ShieldCheck :size="14" aria-hidden="true" /> <code class="small" data-test="stack-key-hostkey">{{ stackKey.hostKeyFingerprint }}</code></dd>
        </dl>
        <ol class="steps" data-test="stack-key-steps">
          <li>{{ t('stacks.key.github_path') }}</li>
          <li>{{ t('stacks.key.github_paste') }}</li>
          <li><strong>{{ t('stacks.key.github_readonly') }}</strong></li>
        </ol>
        <div v-if="github" class="row"><Button variant="secondary" :icon="ExternalLink" :href="github" data-test="stack-key-github">{{ t('stacks.key.github_open') }}</Button></div>
      </section>

      <section class="stack approval" :aria-label="t('stacks.approval.title')" data-test="stack-approval">
        <h3 class="sec"><TerminalSquare :size="16" aria-hidden="true" /> {{ t('stacks.approval.title') }} <Badge :tone="tone" data-test="stack-approval-state">{{ t(`stacks.approval.state.${approval.state}`) }}</Badge></h3>
        <p class="small muted">{{ t(`stacks.approval.text.${approval.state}`) }}</p>
        <p v-if="approval.differs?.length" class="small" role="status" data-test="stack-approval-differs">{{ t('stacks.approval.differs', { what: approval.differs.map((d) => t(`stacks.approval.diff.${d}`)).join(', ') }) }}</p>
        <template v-if="approval.state !== 'approved'">
          <p class="small"><strong>{{ t('stacks.approval.order') }}</strong></p>
          <CopyField :label="t('stacks.approval.command')" :value="approval.command" multiline data-test="stack-approval-command" />
          <div class="row"><Button size="s" :icon="RefreshCw" :busy="busy" data-test="stack-approval-recheck" @click="emit('recheck')">{{ t('stacks.approval.recheck') }}</Button></div>
        </template>
      </section>

      <section v-if="pending" class="stack pend" :aria-label="t('stacks.key.pending_title')" data-test="stack-key-pending">
        <h3 class="sec"><RefreshCw :size="16" aria-hidden="true" /> {{ t('stacks.key.pending_title') }}</h3>
        <p class="small">{{ t('stacks.key.pending_text') }}</p>
        <CopyField :label="t('stacks.key.public_key')" :value="pending.publicKey ?? ''" multiline />
        <p v-if="pending.fingerprint" class="small">{{ t('stacks.key.fingerprint') }}: <code>{{ pending.fingerprint }}</code></p>
      </section>

      <div v-if="canManage" class="row">
        <Button variant="secondary" :icon="RefreshCw" :busy="busy" data-test="stack-key-rotate" @click="emit('rotate')">{{ pending ? t('stacks.key.rotate_promote') : t('stacks.key.rotate_prepare') }}</Button>
        <Button v-if="canDelete" variant="danger" :icon="Trash2" data-test="stack-key-delete" @click="emit('remove')">{{ t('stacks.key.delete') }}</Button>
      </div>
      <p v-if="canManage" class="small faint">{{ t('stacks.key.rotate_help') }}</p>
    </div>
  </Card>
</template>

<style scoped>
.sec { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0; font-size: var(--fs); }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; overflow-wrap: anywhere; }
.steps { margin: 0; padding-inline-start: var(--sp-5); display: grid; gap: var(--sp-1); }
.approval, .pend { padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
</style>
