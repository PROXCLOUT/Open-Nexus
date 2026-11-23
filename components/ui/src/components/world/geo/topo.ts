import topo from './countries-110m.json'
import { project } from './projection'

interface Topology { transform: { scale: [number, number]; translate: [number, number] }; arcs: number[][][]; objects: { countries: { geometries: Geo[] } } }
interface Geo { type: 'Polygon' | 'MultiPolygon'; arcs: number[][] | number[][][]; id?: string; properties: { name: string } }
export interface CountryShape { id: string; name: string; d: string }

/** Decodes the delta-encoded arcs of a quantized TopoJSON topology into lon/lat lines. */
export function decodeArcs(t: Pick<Topology, 'transform' | 'arcs'>): [number, number][][] {
  const [sx, sy] = t.transform.scale
  const [tx, ty] = t.transform.translate
  return t.arcs.map((arc) => {
    let x = 0, y = 0
    return arc.map(([dx, dy]) => { x += dx!; y += dy!; return [x * sx + tx, y * sy + ty] as [number, number] })
  })
}

function ring(arcs: number[], decoded: [number, number][][]): [number, number][] {
  const pts: [number, number][] = []
  for (const a of arcs) {
    const line = a >= 0 ? decoded[a]! : [...decoded[~a]!].reverse()
    pts.push(...(pts.length ? line.slice(1) : line))
  }
  return pts
}

/** SVG path of a ring in map coordinates. A jump across the antimeridian starts a new subpath so no stroke spans the map. */
function ringPath(pts: [number, number][]): string {
  let d = ''
  let prevLon = 0
  pts.forEach(([lon, lat], i) => {
    const [x, y] = project(lon, lat)
    const jump = i > 0 && Math.abs(lon - prevLon) > 180
    d += `${i === 0 || jump ? 'M' : 'L'}${x.toFixed(1)} ${y.toFixed(1)}`
    prevLon = lon
  })
  return `${d}Z`
}

let cache: CountryShape[] | null = null
/** All countries as SVG paths in the projected plane (computed once). Antarctica is left out (no origins there). */
export function countryShapes(): CountryShape[] {
  if (cache) return cache
  const t = topo as unknown as Topology
  const decoded = decodeArcs(t)
  cache = t.objects.countries.geometries
    .filter((g) => g.properties.name !== 'Antarctica')
    .map((g) => {
      const polys = g.type === 'Polygon' ? [g.arcs as number[][]] : (g.arcs as number[][][])
      const d = polys.map((p) => p.map((r) => ringPath(ring(r, decoded))).join('')).join('')
      return { id: g.id ?? g.properties.name, name: g.properties.name, d }
    })
  return cache
}
