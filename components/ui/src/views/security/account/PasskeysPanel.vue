<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Fingerprint, Plus, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { createCredential, webauthnSupported } from '@/utils/webauthn'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Passkeys: sign in without a password. Registering asks for confirmation again (automatic) and uses the browser's WebAuthn dialog. */
const { t } = useI18n()
const { fetchMe } = useAuth()
const { push } = useToasts()
const supported = webauthnSupported()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/me/passkeys', { params: { query: query({ perPage: 50 }) } })).then((r) => r.items))
const adding = ref(false)
const name = ref('')
const busy = ref(false)
const formError = ref('')
const removing = ref<S['Passkey'] | null>(null)

async function add() {
  busy.value = true
  formError.value = ''
  try {
    const options = await unwrap(api.POST('/me/passkeys/options'))
    const credential = await createCredential(options.publicKey)
    await unwrap(api.POST('/me/passkeys', { body: { optionsId: options.optionsId, name: name.value.trim(), credential } }))
    adding.value = false
    name.value = ''
    push(t('passkey.added'))
    void reload()
    void fetchMe()
  } catch (e) { formError.value = e instanceof DOMException ? t('passkey.failed') : errorMessage(e) } finally { busy.value = false }
}
const remove = (p: S['Passkey']) => async () => {
  await unwrap(api.DELETE('/me/passkeys/{passkeyId}', { params: { path: { passkeyId: p.id } } }))
  push(t('passkey.removed'))
  void reload()
  void fetchMe()
}
</script>

<template>
  <Card :title="t('passkey.title')">
    <template #actions><Button variant="primary" :icon="Plus" :disabled="!supported" @click="adding = true; name = ''; formError = ''">{{ t('passkey.add') }}</Button></template>
    <p class="muted">{{ t('passkey.intro.simple') }}</p>
    <p v-if="!supported" class="err" role="alert">{{ t('passkey.unsupported') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="2" @retry="reload">
      <p v-if="data && !data.length" class="muted">{{ t('passkey.empty') }}</p>
      <ul v-else-if="data" class="plain list">
        <li v-for="p in data" :key="p.id">
          <Fingerprint :size="20" aria-hidden="true" />
          <div class="grow"><strong>{{ p.name }}</strong><div class="small muted">{{ t('passkey.created', { when: formatDate(p.createdAt, 'short') }) }} · {{ p.lastUsedAt ? t('passkey.last_used', { when: formatDate(p.lastUsedAt, 'short') }) : t('passkey.never_used') }}</div></div>
          <Button size="s" variant="ghost" :icon="Trash2" @click="removing = p">{{ t('common.remove') }}</Button>
        </li>
      </ul>
    </LoadState>
  </Card>

  <FormDialog v-if="adding" :title="t('passkey.add')" :busy="busy" :error="formError" :submit-label="t('passkey.register')" :disabled="!name.trim()" @close="adding = false" @submit="add">
    <StepIntro :what="t('passkey.what')" :next="t('passkey.next')" />
    <TextField v-model="name" required :label="t('passkey.name')" :hint="t('passkey.name_hint')" :help="t('passkey.name_help')" :example="t('passkey.name_example')" />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('passkey.remove_title')" :text="t('passkey.remove_text', { name: removing.name })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" @done="removing = null" />
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); }
.list li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.grow { flex: 1; min-width: 0; }
p { margin-block: 0 var(--sp-2); }
</style>
