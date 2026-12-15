<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, CheckCircle2, XCircle } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import { formatDate } from '@/utils/format'
import { shortCommit, unapprovedImages, violationLines, warningKey } from './stacks'
import type { StackInspection } from '@/api/types'

/** Result of "Ref prüfen": what the Compose file at the commit asks for, and what is still missing before it may run. Changes nothing. */
const props = defineProps<{ inspection: StackInspection; /** `readiness.imagesCommand` */ imagesCommand?: string | null }>()
const { t, te } = useI18n()

const violations = computed(() => violationLines(props.inspection))
const open = computed(() => unapprovedImages(props.inspection))
const ruleText = (rule: string) => (te(`stacks.rule.${rule}`) ? t(`stacks.rule.${rule}`) : rule)
const list = (v?: (string | number)[]) => (v?.length ? v.join(', ') : '–')
</script>

<template>
  <Card :title="t('stacks.inspect.title')" data-test="stack-inspection">
    <div class="stack">
      <dl class="kv">
        <dt>{{ t('stacks.inspect.commit') }}</dt><dd><code data-test="stack-inspect-commit">{{ shortCommit(inspection.commit) }}</code> <span v-if="inspection.ref" class="muted">({{ inspection.ref }})</span></dd>
        <template v-if="inspection.at"><dt>{{ t('stacks.inspect.at') }}</dt><dd>{{ formatDate(inspection.at) }}</dd></template>
      </dl>

      <section v-if="violations.length" class="viol" role="alert" data-test="stack-violations">
        <h3 class="sec"><XCircle :size="16" aria-hidden="true" /> {{ t('stacks.inspect.violations') }}</h3>
        <p class="small">{{ t('stacks.inspect.violations_text') }}</p>
        <ul class="plain">
          <li v-for="v in violations" :key="v.rule"><strong>{{ ruleText(v.rule) }}</strong> <code class="small">{{ v.rule }}</code><span v-if="v.where.length" class="muted"> {{ v.where.join('; ') }}</span></li>
        </ul>
      </section>
      <p v-else class="ok row"><CheckCircle2 :size="16" aria-hidden="true" /> {{ t('stacks.inspect.no_violations') }}</p>

      <section v-if="inspection.warnings.length" class="warn" data-test="stack-warnings">
        <h3 class="sec"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('stacks.inspect.warnings') }}</h3>
        <ul class="plain">
          <li v-for="w in inspection.warnings" :key="w"><template v-if="warningKey(w)">{{ t(warningKey(w)) }}</template><code v-else>{{ w }}</code></li>
        </ul>
        <p v-if="inspection.ignored?.length" class="small muted">{{ t('stacks.inspect.ignored', { keys: inspection.ignored.join(', ') }) }}</p>
      </section>

      <section class="stack">
        <h3 class="sec">{{ t('stacks.inspect.services') }}</h3>
        <div class="scroll">
          <table class="tbl" data-test="stack-inspect-services">
            <caption class="sr-only">{{ t('stacks.inspect.services') }}</caption>
            <thead><tr><th scope="col">{{ t('stacks.col.service') }}</th><th scope="col">{{ t('stacks.inspect.source') }}</th><th scope="col">{{ t('stacks.col.ports') }}</th><th scope="col">{{ t('stacks.col.volumes') }}</th><th scope="col">{{ t('stacks.inspect.depends_on') }}</th></tr></thead>
            <tbody>
              <tr v-for="s in inspection.services" :key="s.name">
                <th scope="row">{{ s.name }}</th>
                <td><Badge v-if="s.build" tone="info">{{ t('stacks.inspect.build') }}</Badge><code v-else class="small">{{ s.image }}</code></td>
                <td>{{ list(s.ports) }}</td>
                <td>{{ list(s.volumes) }}</td>
                <td>{{ list(s.dependsOn) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section v-if="inspection.images.length" class="stack">
        <h3 class="sec">{{ t('stacks.inspect.images') }}</h3>
        <div class="scroll">
          <table class="tbl" data-test="stack-inspect-images">
            <caption class="sr-only">{{ t('stacks.inspect.images') }}</caption>
            <thead><tr><th scope="col">{{ t('stacks.col.service') }}</th><th scope="col">{{ t('stacks.inspect.image') }}</th><th scope="col">{{ t('stacks.inspect.approved') }}</th></tr></thead>
            <tbody>
              <tr v-for="i in inspection.images" :key="`${i.service}-${i.key}`">
                <th scope="row">{{ i.service }}</th>
                <td><code class="small">{{ i.key }}</code><div class="small muted">{{ i.ref }}</div></td>
                <td><Badge :tone="i.approved ? 'ok' : 'warn'" :icon="i.approved ? CheckCircle2 : AlertTriangle">{{ i.approved ? t('stacks.yes') : t('stacks.no') }}</Badge></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="open.length" class="stack" data-test="stack-images-open">
          <p class="small">{{ t('stacks.inspect.images_open', { count: open.length }) }}</p>
          <CopyField v-if="imagesCommand" :label="t('stacks.inspect.images_command')" :value="imagesCommand" multiline data-test="stack-images-command" />
          <p class="small muted">{{ t('stacks.inspect.images_again') }}</p>
        </div>
      </section>

      <section v-if="inspection.builds.length" class="stack">
        <h3 class="sec">{{ t('stacks.inspect.builds') }}</h3>
        <ul class="plain" data-test="stack-inspect-builds">
          <li v-for="b in inspection.builds" :key="b.service"><strong>{{ b.service }}</strong> <code class="small">{{ b.context }}<template v-if="b.dockerfile"> · {{ b.dockerfile }}</template></code></li>
        </ul>
        <p class="small muted">{{ t('stacks.inspect.builds_hint') }}</p>
      </section>

      <section v-if="inspection.volumes.length" class="stack">
        <h3 class="sec">{{ t('stacks.inspect.volumes') }}</h3>
        <ul class="plain">
          <li v-for="v in inspection.volumes" :key="v.name"><strong>{{ v.name }}</strong> <span class="muted">{{ v.usedBy }}</span><span v-if="v.sizeGB"> {{ t('stacks.inspect.volume_size', { gb: v.sizeGB }) }}</span></li>
        </ul>
      </section>
    </div>
  </Card>
</template>

<style scoped>
.sec { display: flex; gap: var(--sp-2); align-items: center; margin: 0; font-size: var(--fs); }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; }
.viol, .warn { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); }
.viol { border: 1px solid var(--danger); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
.viol .sec { color: var(--danger); }
.warn { border: 1px solid var(--warn); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.ok { color: var(--ok); margin: 0; }
.plain { margin: 0; padding: 0; list-style: none; display: grid; gap: var(--sp-1); }
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: top; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
</style>
