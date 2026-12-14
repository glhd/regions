/**
 * Loads one subdivision's locality data. The normalizer calls it once it has settled on a
 * subdivision, and stops there with `localities_unavailable` when it returns null.
 *
 * The TypeScript package doesn't ship locality data yet, so this shim loads nothing. Locality
 * support will replace it with a loader that fetches one shard per subdivision, which keeps
 * `normalize` async and its results unchanged for everything above the locality level.
 */
export async function loadLocalities(_subdivision: string): Promise<null> {
	return null
}
