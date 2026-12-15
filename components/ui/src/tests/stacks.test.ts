import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import { moduleOfPath, visibleNav } from '../nav'
import StackErrorBox from '../views/stacks/StackErrorBox.vue'
import StackKeyCard from '../views/stacks/StackKeyCard.vue'
import StackVariableRows from '../views/stacks/StackVariableRows.vue'
import {
  canDeploy, deleteConfirmed, egressProblem, guideSteps, hostProblem, limitProblems, parseLines, readinessChecks, refProblem, relabelRollback, repoProblem, routeChoices,
  stackError, variableNameValid, variableRows, violationLines,
} from '../views/stacks/stacks'
import type { ComposeStack, StackKey, StackVariablesView } from '../api/types'

const PARTS = join(__dirname, '..', 'i18n', 'parts')
const part = (l: string): Record<string, string> => JSON.parse(readFileSync(join(PARTS, `stacks.${l}.json`), 'utf8'))

async function render(component: Component, props: Record<string, unknown>) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

const stack = (over: Partial<ComposeStack> = {}): ComposeStack => ({ id: 's1', stackId: 'st-1', name: 'portal', repo: 'ssh://git@github.com/o/r.git', ref: 'refs/heads/main', status: 'draft', environmentId: 'e1', createdAt: '2026-01-01T00:00:00Z', ...over })
const COMMAND = 'sudo opennexus stacks approve st-1 --repo ssh://git@github.com/o/r.git --ref refs/heads/main'
const key = (state: StackKey['approval']['state'] = 'pending'): StackKey => ({
  publicKey: 'ssh-ed25519 AAAATEST opennexus-st-1', fingerprint: 'SHA256:abc', repo: 'ssh://git@github.com/o/r.git', ref: 'refs/heads/main', hostKeyFingerprint: 'SHA256:github',
  githubUrl: 'https://github.com/o/r/settings/keys/new', approval: { state, command: COMMAND },
})

describe('navigation and module switch', () => {
  it('is visible only with stack.read and while the module is not off', () => {
    const ids = (caps: string[], modules?: Record<string, boolean>) => visibleNav(caps, { modules }).map((i) => i.id)
    expect(ids(['stack.read'])).toContain('stacks')
    expect(ids(['system.read'])).not.toContain('stacks')
    expect(ids(['stack.read'], { stacks: false })).not.toContain('stacks')
    expect(ids(['stack.read'], { stacks: true })).toContain('stacks')
  })
  it('maps the pages to the module', () => {
    expect(moduleOfPath('/stacks')).toBe('stacks')
    expect(moduleOfPath('/stacks/abc')).toBe('stacks')
    expect(moduleOfPath('/stacksx')).toBeNull()
  })
})

describe('translations', () => {
  const de = part('de')
  it('have the same keys in all four languages', () => {
    for (const l of ['en', 'fr', 'es']) expect(Object.keys(part(l)).sort()).toEqual(Object.keys(de).sort())
  })
  it('have a German text for every backend code and plan step', () => {
    const codes = ['stack.repo_invalid', 'stack.ref_invalid', 'stack.exists', 'stack.not_found', 'stackrevision.not_found', 'stack.not_inspected', 'stack.has_violations', 'stack.key_missing', 'stack.key_in_use', 'stack.variables_missing', 'stack.commit_changed', 'stack.revision_not_restorable', 'stack.not_deployed', 'stack.busy', 'stack.deleting', 'stack.config_invalid', 'stack.confirm_name', 'stack.ref_concrete_needed', 'stack.ref_not_matching', 'stack.variable_invalid', 'stack.not_approved', 'stack.ref_not_allowed', 'stack.image_not_approved', 'stack.host_key_mismatch', 'stack.fetch_failed', 'stack.fetch_too_large', 'stack.commit_unsigned', 'stack.build_failed', 'stack.build_timeout', 'stack.build_oom', 'stack.build_queue_full', 'stack.image_too_large', 'stack.image_registry_forbidden', 'stack.image_pull_failed', 'stack.image_digest_mismatch', 'stack.policy_violation', 'stack.host_not_ready', 'stack.oci_unsupported', 'stack.volume_invalid', 'stack.ports_forbidden', 'stack.not_configured', 'stack.build_still_running', 'stack.rolled_back', 'stack.revision_not_found']
    const plans = ['plan.stack_deploy', 'plan.stack_build', 'plan.stack_route', 'plan.stack_replace', 'plan.stack_quota', 'plan.stack_quota_over', 'plan.stack_rollback_data', 'plan.stack_delete', 'plan.stack_delete_keep', 'plan.stack_delete_purge', 'plan.stack_delete_github', 'plan.stack_revision_rollback']
    const jobs = ['stacks.inspect', 'stacks.deploy', 'stacks.control', 'stacks.delete', 'stacks.route'].map((j) => `job.type.${j}`)
    expect([...codes, ...plans, ...jobs].filter((k) => !de[k])).toEqual([])
    expect(de['stack.not_approved']).toContain('{command}')
  })
})

describe('pure helpers', () => {
  it('reads errors of a diagnosis and collects images and command', () => {
    const e = stackError({ code: 'stack.image_not_approved', params: { images: 'a@sha256:1, b@sha256:2', command: 'sudo opennexus images approve x' }, images: ['a@sha256:1', 'b@sha256:2'] })!
    expect(e.images).toHaveLength(2)
    expect(e.command).toBe('sudo opennexus images approve x')
    expect(stackError({ code: 'stack.variables_missing', params: { variables: 'web.A, web.B' } })!.variables).toEqual(['web.A', 'web.B'])
    expect(stackError(null)).toBeNull()
    expect(stackError({})).toBeNull()
  })
  it('builds the readiness checklist and the deploy gate', () => {
    const s = stack({ readiness: { key: true, inspected: true, violations: 0, missingVariables: ['web.A'], unapprovedImages: [], route: true, ready: false } })
    const by = Object.fromEntries(readinessChecks(s, 'approved').map((c) => [c.id, c]))
    expect(by.key.ok).toBe(true)
    expect(by.approved.ok).toBe(true)
    expect(by.variables.ok).toBe(false)
    expect(by.variables.items).toEqual(['web.A'])
    expect(canDeploy(s)).toBe(false)
    expect(canDeploy(stack({ readiness: { ...s.readiness!, missingVariables: [], ready: true } }))).toBe(true)
    expect(canDeploy(stack({ status: 'deploying', readiness: { ...s.readiness!, ready: true } }))).toBe(false)
  })
  it('guides a new stack through key, approval and inspection', () => {
    expect(guideSteps(stack(), 'pending').map((s) => s.done)).toEqual([false, false, false])
    expect(guideSteps(stack({ readiness: { key: true, inspected: true, violations: 0, missingVariables: [], unapprovedImages: [], route: false, ready: false } }), 'approved').map((s) => s.done)).toEqual([true, true, true])
  })
  it('checks repo, ref, egress, hosts, limits, names', () => {
    expect(repoProblem('git@github.com:o/r.git')).toBeNull()
    expect(repoProblem('ssh://git@github.com/o/r.git')).toBeNull()
    expect(repoProblem('https://github.com/o/r')).toBe('invalid')
    expect(refProblem('refs/tags/v*')).toBeNull()
    expect(refProblem('a b')).toBe('invalid')
    expect(egressProblem('api.stripe.com:443')).toBeNull()
    expect(egressProblem('*.stripe.com:443')).toBe('wildcard')
    expect(egressProblem('smtp.example.com:25')).toBe('port25')
    expect(egressProblem('example.com')).toBe('format')
    expect(hostProblem('registry.npmjs.org')).toBeNull()
    expect(hostProblem('*.x.org')).toBe('wildcard')
    expect(limitProblems({ cpu: 0, memoryMB: 512, diskGB: 1 })).toEqual(['cpu'])
    expect(limitProblems({ cpu: 2, memoryMB: 63, diskGB: 20000 })).toEqual(['memoryMB', 'diskGB'])
    expect(variableNameValid('DB_URL')).toBe(true)
    expect(variableNameValid('1A')).toBe(false)
    expect(parseLines('a:1\n b:2,a:1')).toEqual(['a:1', 'b:2'])
    expect(deleteConfirmed(true, 'x', 'portal')).toBe(false)
    expect(deleteConfirmed(true, 'portal', 'portal')).toBe(true)
    expect(deleteConfirmed(false, '', 'portal')).toBe(true)
  })
  it('groups violations and offers routable services', () => {
    const insp = { commit: 'c', composeSha256: 'x', services: [{ name: 'web', ports: [8080, 80] }, { name: 'db' }], volumes: [], images: [], builds: [], warnings: [], required: [], violations: [{ rule: 'compose.replicas', service: 'web' }, { rule: 'compose.replicas', service: 'db' }] }
    expect(violationLines(insp)).toEqual([{ rule: 'compose.replicas', where: ['web', 'db'] }])
    expect(routeChoices(insp)).toEqual([{ service: 'web', ports: [80, 8080] }])
  })
  it('gives the compose rollback its own plan text', () => {
    const plan = relabelRollback({ action: 'stack.rollback', steps: [{ key: 'plan.stack_rollback', params: { stack: 's', number: 2, commit: 'c' } }, { key: 'plan.stack_rollback' }], destructive: true } as never)
    expect(plan.steps.map((s) => s.key)).toEqual(['plan.stack_revision_rollback', 'plan.stack_rollback'])
  })
  it('marks missing required variables first and never carries a secret value', () => {
    const view: StackVariablesView = {
      items: [{ service: 'web', name: 'TOKEN', secret: true, value: null, updatedAt: 'x' }, { service: 'web', name: 'MODE', secret: false, value: 'prod', updatedAt: 'x' }],
      required: [{ service: 'web', name: 'DB_URL', set: false }, { service: 'web', name: 'MODE', set: true }], services: ['web'], dirty: false, missing: ['web.DB_URL'],
    }
    const rows = variableRows(view, 'web')
    expect(rows.map((r) => r.name)).toEqual(['DB_URL', 'MODE', 'TOKEN'])
    expect(rows[0].missing).toBe(true)
    expect(rows.find((r) => r.name === 'TOKEN')!.value).toBeNull()
  })
})

describe('components', () => {
  beforeAll(async () => { await setLocale('de') })

  it('key card shows the exact approve command, a copy button and the read-only hint', async () => {
    const html = await render(StackKeyCard, { stackKey: key(), canManage: true, canDelete: true })
    expect(html).toContain(COMMAND.replace(/&/g, '&amp;'))
    expect(html).toContain('data-test="stack-approval-command"')
    expect(html).toContain('aria-label="Kopieren"')
    expect(html).toContain('SHA256:abc')
    expect(html).toContain('SHA256:github')
    expect(html).toContain('Allow write access')
    expect(html).toContain('Deploy keys')
    expect(html).toContain('https://github.com/o/r/settings/keys/new')
  })
  it('key card of an approved stack needs no command', async () => {
    expect(await render(StackKeyCard, { stackKey: key('approved') })).not.toContain('data-test="stack-approval-command"')
  })

  const rowsView = (): StackVariablesView => ({
    items: [{ service: 'web', name: 'TOKEN', secret: true, value: 'LEAKED-VALUE', updatedAt: 'x' }, { service: 'web', name: 'MODE', secret: false, value: 'production', updatedAt: 'x' }],
    required: [{ service: 'web', name: 'DB_URL', set: false }], services: ['web'], dirty: false, missing: ['web.DB_URL'],
  })
  it('a secret variable never renders a value', async () => {
    const html = await render(StackVariableRows, { rows: variableRows(rowsView(), 'web'), service: 'web', canManage: true })
    expect(html).not.toContain('LEAKED-VALUE')
    expect(html).toContain('data-test="stack-var-secret"')
    expect(html).toContain('production')
  })
  it('highlights a required variable that is missing', async () => {
    const html = await render(StackVariableRows, { rows: variableRows(rowsView(), 'web'), service: 'web' })
    expect(html).toContain('data-variable="DB_URL" data-missing="true"')
    expect(html).toContain('data-test="stack-var-missing"')
    expect(html).toContain('data-variable="MODE" data-missing="false"')
  })

  it('image_not_approved shows the images and the copyable command', async () => {
    const error = stackError({ code: 'stack.image_not_approved', params: { images: 'docker.io/library/redis@sha256:aa', count: 1, command: 'sudo opennexus images approve docker.io/library/redis@sha256:aa' }, images: ['docker.io/library/redis@sha256:aa'] })
    const html = await render(StackErrorBox, { error })
    expect(html).toContain('role="alert"')
    expect(html).toContain('data-test="stack-error-images"')
    expect(html).toContain('data-test="stack-error-command"')
    expect(html).toContain('sudo opennexus images approve docker.io/library/redis@sha256:aa')
  })
  it('not_approved names the exact command in the sentence', async () => {
    const html = await render(StackErrorBox, { error: stackError({ code: 'stack.not_approved', params: { reason: 'not_listed', command: COMMAND } }) })
    expect(html).toContain('Der Server hat diesen Stack nicht freigegeben')
    expect(html).toContain('sudo opennexus stacks approve st-1')
  })
  it('variables_missing lists the variables', async () => {
    const html = await render(StackErrorBox, { error: stackError({ code: 'stack.variables_missing', params: { variables: 'web.A, web.B', count: 2 } }) })
    expect(html).toContain('data-test="stack-error-variables"')
    expect(html).toContain('web.B')
  })
})
