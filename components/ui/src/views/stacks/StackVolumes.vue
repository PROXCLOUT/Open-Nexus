<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import { volumeSizeValid } from './stacks'
import type { ComposeStack } from '@/api/types'

/** Size of every volume of the stack. Volumes are kept when the stack is deleted (unless the data is purged on purpose). */
const props = defineProps<{ stack: ComposeStack; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const used = computed(() => new Map((props.stack.inspection?.volumes ?? []).map((v) => [v.name ?? '', v.usedBy ?? ''])))
const names = computed(() => [...new Set([...Object.keys(props.stack.config?.volumes ?? {}), ...used.value.keys()])].filter(Boolean))
const sizes = reactive<Record<string, number>>({})
function fill() { for (const n of names.value) sizes[n] = props.stack.config?.volumes?.[n]?.sizeGB ?? props.stack.inspection?.volumes.find((v) => v.name === n)?.sizeGB ?? 1 }
fill()
watch(() => [props.stack.config, props.stack.inspection], fill)

const invalid = computed(() => names.value.some((n) => !volumeSizeValid(sizes[n])))
const busy = ref(false)
const error = ref('')
async function save() {
  if (invalid.value) return
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.PUT('/stacks/{stackId}/config', { params: { path: { stackId: props.stack.id } }, body: { volumes: Object.fromEntries(names.value.map((n) => [n, { sizeGB: sizes[n] }])) } }))
    push(t('stacks.volumes.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <Card :title="t('stacks.volumes.title')" data-test="stack-volumes">
    <div class="stack">
      <p class="small muted">{{ t('stacks.volumes.intro') }}</p>
      <p v-if="!names.length" class="muted">{{ t('stacks.volumes.none') }}</p>
      <form v-else class="stack" @submit.prevent="save">
        <div class="scroll">
          <table class="tbl">
            <caption class="sr-only">{{ t('stacks.volumes.title') }}</caption>
            <thead><tr><th scope="col">{{ t('stacks.volumes.name') }}</th><th scope="col">{{ t('stacks.volumes.used_by') }}</th><th scope="col">{{ t('stacks.volumes.size') }}</th></tr></thead>
            <tbody>
              <tr v-for="n in names" :key="n">
                <th scope="row"><code>{{ n }}</code></th>
                <td>{{ used.get(n) || '–' }}</td>
                <td><input v-model.number="sizes[n]" class="num" type="number" min="1" max="4096" step="1" :disabled="!canManage" :aria-label="`${t('stacks.volumes.size')} ${n}`" /></td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="invalid" class="err" role="alert">{{ t('stacks.volumes.invalid') }}</p>
        <p class="small muted">{{ t('stacks.services.apply_hint') }}</p>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div v-if="canManage" class="row"><Button variant="primary" type="submit" :icon="Save" :busy="busy" :disabled="invalid" data-test="stack-volumes-save">{{ t('common.save') }}</Button></div>
      </form>
    </div>
  </Card>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
.num { width: 6rem; min-height: var(--control-h); padding: 0 var(--sp-2); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; }
.err { color: var(--danger); margin: 0; }
</style>
