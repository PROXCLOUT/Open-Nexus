import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import {
  breadcrumbs, buildTargetBody, cronToFrequency, defaultPort, frequencyToCron, ftpProblems, joinPath, minimalPaths, missingFields, nextRuns, parentPath,
  parseCron, recoveryKeyFile, reducesRetention, restoreBody, retentionParts, type TargetForm,
} from '../utils/backupTargets'
import RetentionSentence from '../components/backup/RetentionSentence.vue'
import SchedulePreview from '../components/backup/SchedulePreview.vue'
import BackupTargetWizard from '../components/backup/BackupTargetWizard.vue'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

describe('Zeitplan', () => {
  it('rechnet Häufigkeit in Cron um und zurück', () => {
    expect(frequencyToCron({ frequency: 'daily', at: '02:30', weekday: 0, dayOfMonth: 1 })).toBe('30 2 * * *')
    expect(frequencyToCron({ frequency: 'hourly', at: '00:15', weekday: 0, dayOfMonth: 1 })).toBe('15 * * * *')
    expect(frequencyToCron({ frequency: 'weekly', at: '03:00', weekday: 0, dayOfMonth: 1 })).toBe('0 3 * * 0')
    expect(frequencyToCron({ frequency: 'monthly', at: '04:10', weekday: 0, dayOfMonth: 15 })).toBe('10 4 15 * *')
    expect(cronToFrequency('30 2 * * *')).toMatchObject({ frequency: 'daily', at: '02:30' })
    expect(cronToFrequency('0 3 * * 0')).toMatchObject({ frequency: 'weekly', weekday: 0 })
    expect(cronToFrequency('*/15 * * * *')).toBeNull()
  })

  it('prüft Cron und berechnet die nächsten Läufe', () => {
    expect(parseCron('30 2 * * *')).not.toBeNull()
    expect(parseCron('61 2 * * *')).toBeNull()
    expect(parseCron('a b c d e')).toBeNull()
    expect(parseCron('* * *')).toBeNull()
    const from = new Date(2026, 0, 1, 3, 0)
    const runs = nextRuns('30 2 * * *', from, 8)
    expect(runs).toHaveLength(8)
    expect(runs[0]).toEqual(new Date(2026, 0, 2, 2, 30))
    expect(runs[7]).toEqual(new Date(2026, 0, 9, 2, 30))
    expect(nextRuns('*/30 * * * *', from, 3).map((d) => d.getMinutes())).toEqual([30, 0, 30])
    expect(nextRuns('0 3 * * 1', from, 2).every((d) => d.getDay() === 1)).toBe(true)
    expect(nextRuns('nope', from)).toEqual([])
  })

  it('zeigt die Vorschau oder einen Fehler', async () => {
    expect(await render(SchedulePreview, { cron: '30 2 * * *', now: new Date(2026, 0, 1) })).toContain('<time')
    expect(await render(SchedulePreview, { cron: 'kaputt' })).toContain('role="alert"')
  })
})

beforeAll(async () => { await setLocale('de') })

describe('Aufbewahrung', () => {
  it('nennt nur Einheiten mit Anzahl und trennt Einzahl und Mehrzahl', async () => {
    expect(retentionParts({ hourly: 24, daily: 7, weekly: 4, monthly: 6, yearly: 0 }).map((p) => p.unit)).toEqual(['hourly', 'daily', 'weekly', 'monthly'])
    const html = await render(RetentionSentence, { parts: retentionParts({ daily: 7, monthly: 1 }) })
    expect(html).toContain('7 tägliche Sicherungen')
    expect(html).toContain('1 monatliche Sicherung')
    expect(await render(RetentionSentence, { parts: [] })).toContain('nichts behalten')
  })

  it('erkennt das Verkürzen', () => {
    expect(reducesRetention({ daily: 7 }, { daily: 3 })).toBe(true)
    expect(reducesRetention({ daily: 7 }, { daily: 14, weekly: 2 })).toBe(false)
  })
})

describe('Ziel hinzufügen: FTP', () => {
  const base: TargetForm = { type: 'ftp', name: 'Hoster', config: { host: 'ftp.example.com', username: 'u', ftpTls: 'explicit', port: 21 }, credentials: { password: 'x' }, customerSelectable: false, usage: 'primary', acknowledgeDeleteRisk: false }

  it('bietet nur FTPS an und verlangt die Kenntnisnahme zum Löschen', () => {
    expect(ftpProblems({ acknowledgeDeleteRisk: false })).toEqual(['delete_risk_unacknowledged'])
    expect(ftpProblems({ acknowledgeDeleteRisk: true })).toEqual([])
    expect(defaultPort('ftp', 'explicit')).toBe(21)
    expect(defaultPort('ftp', 'implicit')).toBe(990)
    expect(defaultPort('sftp')).toBe(22)
    expect(buildTargetBody({ ...base, config: { ...base.config, ftpTls: 'none' as never } }).config).toMatchObject({ ftpTls: 'explicit' })
    expect(JSON.stringify(buildTargetBody(base))).not.toContain('allowPlainFtp')
  })

  it('baut den Body ohne leere Felder und mit Zugangsdaten nur als write', () => {
    const body = buildTargetBody({ ...base, acknowledgeDeleteRisk: true }) as unknown as Record<string, unknown>
    expect(body.type).toBe('ftp')
    expect(body.credentials).toEqual({ write: { password: 'x' } })
    expect(body.acknowledgeDeleteRisk).toBe(true)
    expect(missingFields({ ...base, config: { ...base.config, host: '' } })).toContain('host')
    expect(missingFields(base)).toEqual([])
  })

  it('der Assistent zeigt TLS-Modi ohne Klartext-Option', async () => {
    const html = await render(BackupTargetWizard)
    expect(html).toContain('FTP / FTPS')
    expect(html).toContain('Empfohlen') // SFTP
    expect(html).not.toContain('Unverschlüsselt (Klartext-FTP)')
  })
})

describe('Notfallschlüssel', () => {
  it('liefert eine Textdatei mit dem Schlüssel', () => {
    const f = recoveryKeyFile('Hetzner Box #1', 'geheim123', new Date('2026-01-01T00:00:00Z'))
    expect(f.filename).toBe('notfallschluessel-hetzner-box-1.txt')
    expect(f.content).toContain('geheim123')
  })
})

describe('Dateibrowser und Wiederherstellung', () => {
  it('navigiert Pfade', () => {
    expect(joinPath('/', 'etc')).toBe('/etc')
    expect(joinPath('/var/www', 'index.php')).toBe('/var/www/index.php')
    expect(parentPath('/var/www')).toBe('/var')
    expect(parentPath('/var')).toBe('/')
    expect(breadcrumbs('/var/www').map((b) => b.path)).toEqual(['/', '/var', '/var/www'])
  })

  it('fasst Auswahl zusammen: ein Ordner deckt alles darunter ab', () => {
    expect(minimalPaths(['/var/www/a.txt', '/var/www', '/var/wwwx', '/var/www/a.txt'])).toEqual(['/var/www', '/var/wwwx'])
  })

  it('baut den Body je Modus', () => {
    expect(restoreBody({ mode: 'in_place', confirm: false })).toEqual({ confirm: false, mode: 'in_place' })
    expect(restoreBody({ mode: 'new_environment', confirm: true, newName: ' test ' })).toMatchObject({ targetEnvironmentName: 'test' })
    expect(restoreBody({ mode: 'files', confirm: true, paths: ['/a', '/a/b'], overwrite: false })).toMatchObject({ paths: ['/a'], overwrite: false })
    expect(restoreBody({ mode: 'databases', confirm: true, serviceIds: ['s1'], sourceTargetId: 't1' })).toMatchObject({ serviceIds: ['s1'], sourceTargetId: 't1' })
  })
})
