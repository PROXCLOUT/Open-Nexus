<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, Plus, Power, RotateCcw, ShieldCheck, Terminal, Trash2, Info } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { formatDate } from '@/utils/format'
import type { S } from '@/api/types'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import SftpConnectionCard from './SftpConnectionCard.vue'
import SftpCreateDialog from './SftpCreateDialog.vue'
import { DEFAULT_SFTP_SETTINGS, type SftpSettings } from './sftpPayload'

/** FTP/SFTP access of one environment: users, connection card, new access, reset password, enable/disable, delete. */
const props = defineProps<{ environmentId: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { showSecrets, confirmPlan } = useDialogs()
const { push } = useToasts()

const path = computed(() => ({ environmentId: props.environmentId }))
const manage = computed(() => can('ssh.manage') && !viewOnly.value)
const { data: info, loading: infoLoading, error: infoError, reload: reloadInfo } = useLoad(() => unwrap(api.GET('/environments/{environmentId}/ssh', { params: { path: path.value } })))
const { data: users, loading: usersLoading, error: usersError, reload: reloadUsers } = useLoad(async () => (await unwrap(api.GET('/environments/{environmentId}/ssh-users', { params: { path: path.value, query: query({ perPage: 100, sort: 'username' }) } }))).items)
const { data: services } = useLoad(async () => {
  if (!can('service.read')) return [] as S['Service'][]
  try { return (await unwrap(api.GET('/services', { params: { query: query({ environmentId: props.environmentId, perPage: 100 }) } }))).items } catch { return [] as S['Service'][] }
})
// The operator settings (password rules) are readable by operators only; everyone else gets the contract defaults, the API enforces the real rules.
const { data: settings } = useLoad<SftpSettings>(async () => {
  if (!can('settings.read')) return DEFAULT_SFTP_SETTINGS
  try {
    const s = (await unwrap(api.GET('/system/settings'))).ssh
    return { allowPasswordAuth: s?.allowPasswordAuth ?? false, passwordMinLength: s?.passwordMinLength ?? 16, allowedKeyTypes: s?.allowedKeyTypes ?? DEFAULT_SFTP_SETTINGS.allowedKeyTypes }
  } catch { return DEFAULT_SFTP_SETTINGS }
})

const loading = computed(() => infoLoading.value || usersLoading.value)
const error = computed(() => infoError.value || usersError.value)
const reload = () => { void reloadInfo(); void reloadUsers() }
const creating = ref(false)
const serviceName = (id: string | null | undefined) => (id ? (services.value ?? []).find((s) => s.id === id)?.name ?? id : t('sftp.root_env'))
const tone = (s: S['SshUser']) => (s.status === 'active' ? 'ok' : s.status === 'error' ? 'danger' : s.status === 'provisioning' ? 'info' : 'neutral')

function created(u: S['SshUserCreated']) {
  creating.value = false
  if (u.generatedPassword) showSecrets({ title: t('sftp.secret_title', { name: u.username }), secrets: { [t('sftp.password')]: u.generatedPassword }, text: t('sftp.secret_text') })
  push(t('sftp.created'))
  reload()
}

async function resetPassword(u: S['SshUser']) {
  try {
    const r = await unwrap(api.POST('/environments/{environmentId}/ssh-users/{sshUserId}/password', { params: { path: { environmentId: props.environmentId, sshUserId: u.id } }, body: {} }))
    if (r.generatedPassword) showSecrets({ title: t('sftp.secret_title', { name: u.username }), secrets: { [t('sftp.password')]: r.generatedPassword }, text: t('sftp.secret_text') })
    reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

async function toggle(u: S['SshUser']) {
  try {
    await unwrap(api.PATCH('/environments/{environmentId}/ssh-users/{sshUserId}', { params: { path: { environmentId: props.environmentId, sshUserId: u.id } }, body: { enabled: !u.enabled } }))
    push(t(u.enabled ? 'sftp.disabled_done' : 'sftp.enabled_done'))
    reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

function remove(u: S['SshUser']) {
  confirmPlan({
    title: t('sftp.delete_title', { name: u.username }),
    request: (confirm) => api.DELETE('/environments/{environmentId}/ssh-users/{sshUserId}', { params: { path: { environmentId: props.environmentId, sshUserId: u.id } }, body: { confirm } }),
    onDone: () => { push(t('sftp.deleted')); reload() },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!info && !!users" :lines="6" @retry="reload">
    <div v-if="info && users" class="sftp">
      <Card :title="t('sftp.what_title')">
        <p class="lead">{{ simple ? t('sftp.what_text.simple') : t('sftp.what_text') }}</p>
        <ul class="compare">
          <li><strong>{{ t('sftp.ftp') }}</strong> {{ t('sftp.ftp_text') }}</li>
          <li><strong>{{ t('sftp.sftp') }}</strong> {{ t('sftp.sftp_text') }}</li>
        </ul>
        <HelpDisclosure :text="t('sftp.what_help')" />
        <p v-if="info.ftp.status === 'ftps'" class="muted"><Info :size="14" aria-hidden="true" /> {{ t('sftp.ftps_enabled') }}</p>
      </Card>

      <p v-if="!info.enabled" class="soon" role="status"><Info :size="18" aria-hidden="true" /> {{ t('sftp.gateway_off') }}</p>

      <SftpConnectionCard v-if="info.enabled" :info="info" :users="users" :simple="simple" />

      <Card :title="t('sftp.users_title')" flush>
        <template v-if="manage && info.enabled" #actions><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('sftp.new') }}</Button></template>
        <EmptyState v-if="users.length === 0" :icon="KeyRound" :title="t('sftp.empty_title')" :text="simple ? t('sftp.empty_text.simple') : t('sftp.empty_text')">
          <Button v-if="manage && info.enabled" variant="primary" :icon="Plus" @click="creating = true">{{ t('sftp.new') }}</Button>
        </EmptyState>
        <div v-else class="wrap">
          <table>
            <caption class="sr-only">{{ t('sftp.users_title') }}</caption>
            <thead>
              <tr>
                <th scope="col">{{ t('sftp.username') }}</th>
                <th scope="col">{{ t('sftp.access') }}</th>
                <th scope="col">{{ t('sftp.auth') }}</th>
                <th scope="col" class="hide">{{ t('sftp.root') }}</th>
                <th scope="col">{{ t('sftp.status') }}</th>
                <th scope="col" class="hide">{{ t('sftp.last_login') }}</th>
                <th scope="col"><span class="sr-only">{{ t('sftp.actions') }}</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="u in users" :key="u.id">
                <th scope="row" class="mono">{{ u.username }}</th>
                <td><Badge :icon="u.shell ? Terminal : ShieldCheck">{{ u.shell ? t('sftp.access_ssh_short') : t('sftp.access_sftp_short') }}</Badge></td>
                <td>
                  <span class="auth">
                    <Badge v-if="u.passwordAuth" :icon="KeyRound">{{ t('sftp.auth_password_short') }}</Badge>
                    <Badge v-if="u.publicKeys.length > 0">{{ t('sftp.auth_key_count', { count: u.publicKeys.length }) }}</Badge>
                  </span>
                </td>
                <td class="hide">{{ serviceName(u.serviceId) }}</td>
                <td><Badge :tone="tone(u)" dot>{{ t(`sftp.status_${u.enabled ? u.status : 'disabled'}`) }}</Badge></td>
                <td class="hide num">{{ formatDate(u.lastLoginAt) }}</td>
                <td class="end">
                  <span v-if="manage" class="rowact">
                    <Button v-if="settings?.allowPasswordAuth" size="s" variant="ghost" :icon="RotateCcw" @click="resetPassword(u)">{{ t('sftp.reset_password') }}</Button>
                    <Button size="s" variant="ghost" :icon="Power" @click="toggle(u)">{{ u.enabled ? t('sftp.disable') : t('sftp.enable') }}</Button>
                    <Button size="s" variant="ghost" :icon="Trash2" @click="remove(u)">{{ t('common.delete') }}</Button>
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </Card>
    </div>
    <SftpCreateDialog v-if="creating && settings" :environment-id="environmentId" :settings="settings" :services="services ?? []" :simple="simple" @close="creating = false" @created="created" />
  </LoadState>
</template>

<style scoped>
.sftp { display: grid; gap: var(--sp-4); }
.lead { margin: 0; }
.compare { margin: 0; padding-left: 1.2rem; display: grid; gap: var(--sp-1); }
.soon { margin: 0; display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); background: var(--surface-2); border: 1px solid var(--border); }
.wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); height: var(--row-h, 2.75rem); }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
tbody tr:last-child > * { border-bottom: 0; }
tbody th { font-weight: 600; }
.auth, .rowact { display: inline-flex; gap: var(--sp-1); flex-wrap: wrap; }
.end { text-align: right; }
.num { white-space: nowrap; }
@media (max-width: 760px) { .hide { display: none; } }
</style>
