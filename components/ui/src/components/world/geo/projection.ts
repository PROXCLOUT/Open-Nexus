/**
 * Equal Earth projection (Šavrič, Patterson, Jenny 2018), hand-written; no map library.
 * Output is a normalized plane of {@link MAP_W} x {@link MAP_H} units (x to the right, y down), centered at lon/lat 0,0.
 */
const A1 = 1.340264
const A2 = -0.081106
const A3 = 0.000893
const A4 = 0.003796
const M = Math.sqrt(3) / 2
const RAD = Math.PI / 180

/** Raw Equal Earth on the unit sphere (x right, y up). */
export function equalEarthRaw(lonDeg: number, latDeg: number): [number, number] {
  const l = lonDeg * RAD
  const th = Math.asin(M * Math.sin(latDeg * RAD))
  const t2 = th * th
  const t6 = t2 * t2 * t2
  const x = (l * Math.cos(th)) / (M * (A1 + 3 * A2 * t2 + t6 * (7 * A3 + 9 * A4 * t2)))
  const y = th * (A1 + A2 * t2 + t6 * (A3 + A4 * t2))
  return [x, y]
}

const X_MAX = equalEarthRaw(180, 0)[0]
const Y_MAX = equalEarthRaw(0, 90)[1]
export const MAP_W = 1000
export const MAP_H = Math.round((MAP_W * Y_MAX) / X_MAX)
const SCALE = MAP_W / (2 * X_MAX)

/** lon/lat (degrees) -> map plane. (0,0) is the center; lon 180 is the right edge. */
export function project(lon: number, lat: number): [number, number] {
  const [x, y] = equalEarthRaw(lon, lat)
  return [MAP_W / 2 + x * SCALE, MAP_H / 2 - y * SCALE]
}

/** Map plane -> lon/lat (Newton iteration for theta). */
export function unproject(px: number, py: number): [number, number] {
  const x = (px - MAP_W / 2) / SCALE
  const y = (MAP_H / 2 - py) / SCALE
  let th = y
  for (let i = 0; i < 12; i++) {
    const t2 = th * th
    const t6 = t2 * t2 * t2
    const f = th * (A1 + A2 * t2 + t6 * (A3 + A4 * t2)) - y
    th -= f / (A1 + 3 * A2 * t2 + t6 * (7 * A3 + 9 * A4 * t2))
  }
  const t2 = th * th
  const t6 = t2 * t2 * t2
  const lon = (x * M * (A1 + 3 * A2 * t2 + t6 * (7 * A3 + 9 * A4 * t2))) / Math.cos(th)
  const lat = Math.asin(Math.sin(th) / M)
  return [lon / RAD, lat / RAD]
}
