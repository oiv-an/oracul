import type { Persona, Sphere } from '../../shared/api/types'

/** Pseudo-sphere: everybody. */
export const ALL_SPHERE_ID = 'all'

const MIN_SEATS = 2
const MAX_SEATS = 8

function shuffled<T>(items: T[]): T[] {
  const copy = [...items]
  for (let i = copy.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1))
    ;[copy[i], copy[j]] = [copy[j], copy[i]]
  }
  return copy
}

/** Presets that fit a sphere (all presets for the pseudo-sphere «Все»). */
export function sphereCandidates(sphereId: string, spheres: Sphere[], presets: Persona[]): Persona[] {
  if (sphereId === ALL_SPHERE_ID) return presets
  const sphere = spheres.find((s) => s.id === sphereId)
  if (!sphere) return presets
  const byId = new Map(presets.map((p) => [p.id, p]))
  return sphere.people.map((id) => byId.get(id)).filter((p): p is Persona => p !== undefined)
}

/**
 * Picks `count` random people for a sphere. Tries not to repeat the current table
 * (so every shuffle visibly changes the faces) and usually keeps a woman when the pool has any.
 */
export function pickSphereCouncil(
  sphereId: string,
  spheres: Sphere[],
  presets: Persona[],
  count: number,
  avoidIds: string[] = []
): Persona[] {
  const pool = sphereCandidates(sphereId, spheres, presets)
  const avoid = new Set(avoidIds)
  const fresh = shuffled(pool.filter((p) => !avoid.has(p.id)))
  const repeats = shuffled(pool.filter((p) => avoid.has(p.id)))
  const chosen = [...fresh, ...repeats].slice(0, Math.min(count, pool.length))

  // Fill up from all presets when the sphere is smaller than the table
  if (chosen.length < count) {
    const taken = new Set(chosen.map((p) => p.id))
    for (const p of shuffled(presets)) {
      if (chosen.length >= count) break
      if (!taken.has(p.id)) chosen.push(p)
    }
  }

  const hasWoman = chosen.some((p) => p.gender === 'female')
  const woman = pool.find((p) => p.gender === 'female' && !chosen.some((c) => c.id === p.id))
  if (!hasWoman && woman && chosen.length >= 3 && Math.random() < 0.7) {
    chosen[chosen.length - 1] = woman
  }

  return shuffled(chosen)
}

/** 🎲: the first press keeps the table size, every next press also rolls a new size. */
export function nextShuffleCount(current: number, shuffleStreak: number): number {
  if (shuffleStreak === 0) return current
  let next = current
  // Make the change noticeable: a different count when possible
  for (let i = 0; i < 6 && next === current; i++) {
    next = MIN_SEATS + Math.floor(Math.random() * (MAX_SEATS - MIN_SEATS + 1))
  }
  return next
}
