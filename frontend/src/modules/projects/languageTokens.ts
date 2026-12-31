type TokenFormality = "formal" | "informal" | null
type FormalitySelection = "neutral" | "formal" | "informal"

interface ParsedLanguageToken {
  languageTag: string
  formality: TokenFormality
}

const CUSTOM_LANGUAGE_TAG_PREFIX = "und-x-"
const LANGUAGE_TOKEN_LANGUAGE_TAG_KEY = "l"
const LANGUAGE_TOKEN_FORMALITY_KEY = "f"

const normalizeFormality = (value: string | null | undefined): TokenFormality => {
  if (!value) {
    return null
  }

  const normalized = value.trim().toLowerCase()
  if (normalized === "" || normalized === "neutral" || normalized === "null") {
    return null
  }

  if (normalized === "formal" || normalized === "informal") {
    return normalized
  }

  return null
}

const normalizeLanguageTagCase = (rawTag: string): string => {
  const trimmed = rawTag.trim()
  if (trimmed === "") {
    return ""
  }

  const customPrefixMatcher = /^und-x-/i
  if (customPrefixMatcher.test(trimmed)) {
    return `${CUSTOM_LANGUAGE_TAG_PREFIX}${trimmed.replace(customPrefixMatcher, "")}`
  }

  const normalizedTag = trimmed.replace(/_/g, "-")

  const parts = normalizedTag.split("-").filter((part: string) => part.length > 0)
  if (parts.length === 0) {
    return ""
  }

  const normalized: string[] = []
  let privateUseMode = false

  parts.forEach((part: string, index: number) => {
    const lower = part.toLowerCase()

    if (index === 0) {
      normalized.push(lower)
      return
    }

    if (privateUseMode) {
      normalized.push(lower)
      return
    }

    if (lower === "x") {
      normalized.push("x")
      privateUseMode = true
      return
    }

    const isScript = /^[a-z]{4}$/i.test(part)
    const isRegion = /^[a-z]{2}$/i.test(part) || /^[0-9]{3}$/.test(part)

    if (isScript) {
      normalized.push(`${lower.charAt(0).toUpperCase()}${lower.slice(1)}`)
      return
    }

    if (isRegion) {
      normalized.push(lower.toUpperCase())
      return
    }

    normalized.push(lower)
  })

  return normalized.join("-")
}

const normalizeCustomLanguageTag = (rawValue: string): string => {
  if (rawValue.trim() === "") {
    return `${CUSTOM_LANGUAGE_TAG_PREFIX}custom`
  }

  return `${CUSTOM_LANGUAGE_TAG_PREFIX}${rawValue}`
}

const normalizeCustomOrBcp47Tag = (rawValue: string): string => normalizeCustomLanguageTag(rawValue)

const buildLanguageToken = (languageTag: string, formality: FormalitySelection): string => {
  const normalizedTag = normalizeLanguageTagCase(languageTag)
  const normalizedFormality = normalizeFormality(formality)

  return JSON.stringify({
    [LANGUAGE_TOKEN_LANGUAGE_TAG_KEY]: normalizedTag,
    [LANGUAGE_TOKEN_FORMALITY_KEY]: normalizedFormality,
  })
}

const parseLanguageToken = (rawToken: string): ParsedLanguageToken | null => {
  const trimmed = rawToken.trim()
  if (trimmed === "") {
    return null
  }

  try {
    const decoded = JSON.parse(trimmed) as Record<string, unknown>
    const decodedLanguageTag = decoded[LANGUAGE_TOKEN_LANGUAGE_TAG_KEY]
    const decodedFormality = decoded[LANGUAGE_TOKEN_FORMALITY_KEY]

    if (typeof decodedLanguageTag === "string" && decodedLanguageTag.trim() !== "") {
      return {
        languageTag: normalizeLanguageTagCase(decodedLanguageTag),
        formality: normalizeFormality(typeof decodedFormality === "string" ? decodedFormality : null),
      }
    }
  } catch {}

  return {
    languageTag: normalizeLanguageTagCase(trimmed),
    formality: null,
  }
}

const formalitySelectionForToken = (token: string): FormalitySelection => {
  const parsed = parseLanguageToken(token)
  if (!parsed || parsed.formality === null) {
    return "neutral"
  }

  return parsed.formality
}

const extractCustomInput = (languageTag: string): string => {
  const trimmed = languageTag.trim()
  const customPrefixMatcher = /^und-x-/i

  if (!customPrefixMatcher.test(trimmed)) {
    return normalizeLanguageTagCase(trimmed)
  }

  return trimmed.replace(customPrefixMatcher, "")
}

const languageDisplayName = (
  tokenOrLanguage: string,
  languageNameByTag: Record<string, string> = {},
  includeFormality = true,
): string => {
  const parsed = parseLanguageToken(tokenOrLanguage)
  if (!parsed) {
    return tokenOrLanguage
  }

  const tag = parsed.languageTag
  let baseLabel = languageNameByTag[tag] ?? ""

  if (baseLabel === "") {
    if (tag.startsWith(CUSTOM_LANGUAGE_TAG_PREFIX)) {
      baseLabel = extractCustomInput(tag)
    } else if (typeof Intl.DisplayNames === "function") {
      const displayNames = new Intl.DisplayNames(
        [
          "en",
        ],
        {
          type: "language",
        },
      )
      baseLabel = displayNames.of(tag) ?? ""
    }
  }

  if (!baseLabel || baseLabel.toLowerCase().startsWith("unknown language")) {
    baseLabel = tag
  }

  if (!includeFormality || parsed.formality === null) {
    return baseLabel
  }

  return `${baseLabel} (${parsed.formality.charAt(0).toUpperCase()}${parsed.formality.slice(1)})`
}

export type { FormalitySelection, ParsedLanguageToken, TokenFormality }
export {
  buildLanguageToken,
  CUSTOM_LANGUAGE_TAG_PREFIX,
  extractCustomInput,
  formalitySelectionForToken,
  languageDisplayName,
  normalizeCustomLanguageTag,
  normalizeCustomOrBcp47Tag,
  normalizeLanguageTagCase,
  parseLanguageToken,
}
