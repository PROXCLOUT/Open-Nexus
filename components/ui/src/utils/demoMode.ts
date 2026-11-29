/**
 * Demo data in the world view (`?demo=1`) is a development tool for the dev stack on the FAKE nexusd. It is off in production builds
 * and also in a dev server that talks to a real nexusd: `scripts/dev.sh` sets `VITE_NEXUS_DEMO=1` only when `NEXUS_REAL_NEXUSD` is not 1.
 */
export function demoModeAllowed(env: { DEV?: boolean; VITE_NEXUS_DEMO?: string } = import.meta.env): boolean {
  return env.DEV === true && env.VITE_NEXUS_DEMO === '1'
}
