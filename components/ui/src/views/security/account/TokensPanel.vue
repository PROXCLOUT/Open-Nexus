<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, Plus, Ban } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** API tokens for scripts and tools: short-lived, limited to chosen capabilities; the value is shown exactly once. */
const { t } = useI18n()
const { capabilities } = useAuth()
const { push } = useToasts()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/me/tokens', { params: { query: query({ perPage: 50 }) } })).then((r) => r.items))
const creating = ref(false)
const form = reactive({ name: '', days: '30', caps: [] as string[] })
const busy = ref(false)
const formError = ref('')
const created = ref<string | null>(null)
const revoking = ref<S['ApiToken'] | null>(null)
const choices = computed(() => [...capabilities.value].filter((c) => c !== 'authenticated').sort())
const days = computed(() => Number(form.days))
const valid = computed(() => form.name.trim() && form.caps.length > 0 && days.value >= 1 && days.value <= 90)

function open() { Object.assign(form, { name: '', days: '30', caps: [] }); formError.value = ''; creating.value = true }
async function create() {
  busy.value = true
  formError.value = ''
  try {
    const res = await unwrap(api.POST('/me/tokens', { body: { name: form.name.trim(), capabilities: form.caps, expiresInDays: days.value } }))
    created.value = res.token
    creating.value = false
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
const revoke = (tk: S['ApiToken']) => async () => {
  await unwrap(api.DELETE('/me/tokens/{tokenId}', { params: { path: { tokenId: tk.id } } }))
  push(t('token.revoked'))
  void reload()
}
</script>

<template>
  <Card :title="t('token.title')">
    <template #actions><Button variant="primary" :icon="Plus" @click="open">{{ t('token.create') }}</Button></template>
    <p class="muted">{{ t('token.intro.simple') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="2" @retry="reload">
      <p v-if="data && !data.length" class="muted">{{ t('token.empty') }}</p>
      <ul v-else-if="data" class="plain list">
        <li v-for="tk in data" :key="tk.id">
          <KeyRound :size="20" aria-hidden="true" />
          <div class="grow">
            <strong>{{ tk.name }}</strong> <code class="small">{{ tk.prefix }}…</code> <Badge :tone="tk.status === 'active' ? 'ok' : 'neutral'">{{ t(`status.common.${tk.status === 'active' ? 'active' : tk.status}`) }}</Badge>
            <div class="small muted">{{ t('token.expires', { when: formatDate(tk.expiresAt, 'short') }) }} · {{ tk.lastUsedAt ? t('token.last_used', { when: formatDate(tk.lastUsedAt, 'short') }) : t('token.never_used') }} · {{ t('token.caps', { count: tk.capabilities.length }) }}</div>
          </div>
          <Button v-if="tk.status === 'active'" size="s" variant="ghost" :icon="Ban" @click="revoking = tk">{{ t('token.revoke') }}</Button>
        </li>
      </ul>
    </LoadState>
  </Card>

  <FormDialog v-if="creating" :title="t('token.create')" :busy="busy" :error="formError" :disabled="!valid" :submit-label="t('token.create')" size="l" @close="creating = false" @submit="create">
    <StepIntro :what="t('token.what')" :next="t('token.next')" />
    <TextField v-model="form.name" required :label="t('token.name')" :hint="t('token.name_hint')" :help="t('token.name_help')" :example="t('token.name_example')" />
    <TextField v-model="form.days" type="number" :min="1" :max="90" required :label="t('token.days')" :hint="t('token.days_hint')" :help="t('token.days_help')" :example="t('token.days_example')" />
    <fieldset class="caps">
      <legend>{{ t('token.caps_label') }}</legend>
      <p class="small muted">{{ t('token.caps_hint') }}</p>
      <label v-for="c in choices" :key="c" class="cap"><input v-model="form.caps" type="checkbox" :value="c" /> <code>{{ c }}</code></label>
    </fieldset>
  </FormDialog>
  <SecretDialog v-if="created" :title="t('token.created_title')" :secrets="{ [t('token.value')]: created }" :text="t('token.once')" @close="created = null" />
  <ConfirmDialog v-if="revoking" :title="t('token.revoke')" :text="t('token.revoke_text', { name: revoking.name })" :confirm-label="t('token.revoke')" danger :action="revoke(revoking)" @close="revoking = null" @done="revoking = null" />
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); }
.list li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.grow { flex: 1; min-width: 0; }
.caps { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); max-height: 14rem; overflow: auto; display: grid; gap: var(--sp-1); }
.caps legend { font-weight: 600; padding-inline: var(--sp-1); }
.cap { display: flex; gap: var(--sp-2); align-items: center; min-height: 2rem; }
p { margin-block: 0 var(--sp-2); }
</style>
