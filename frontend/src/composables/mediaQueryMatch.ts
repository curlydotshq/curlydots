type MatchMedia = (query: string) => Pick<MediaQueryList, "matches">

/**
 * Reads the current media query match synchronously so layouts render in the right
 * mode on the first paint. Falls back to false where matchMedia is unavailable (SSR/tests).
 */
const readMediaQueryMatch = (query: string, matchMedia: MatchMedia | undefined = globalThis.matchMedia): boolean => {
  if (typeof matchMedia !== "function") {
    return false
  }

  return matchMedia.call(globalThis, query).matches
}

export type { MatchMedia }
export default readMediaQueryMatch
