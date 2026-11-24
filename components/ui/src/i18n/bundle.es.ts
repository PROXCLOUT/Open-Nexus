// Eigener Chunk je Sprache: Basisdatei plus alle Teildateien (parts/<bereich>.es.json); Schlüssel sind eindeutig.
import base from './es.json'

const parts = import.meta.glob('./parts/*.es.json', { eager: true, import: 'default' }) as Record<string, Record<string, string>>

export default Object.assign({}, base as Record<string, string>, ...Object.values(parts)) as Record<string, string>
