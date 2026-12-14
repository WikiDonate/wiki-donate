// Google's free dictionary endpoint — shared by the translation composables.
// It needs no API key and no DB table; results are kept in memory for the session.
const TRANSLATE_ENDPOINT = 'https://clients5.google.com/translate_a/t'

// Session-scoped memo so switching back to a locale never re-hits the network.
const cache = new Map()

const cacheKey = (target, text) => `${target}:${text}`

async function requestTranslation(text, target, signal) {
    const url =
        `${TRANSLATE_ENDPOINT}?client=dict-chrome-ex&sl=en&tl=${encodeURIComponent(target)}` +
        `&q=${encodeURIComponent(text)}`

    const response = await fetch(url, { signal })
    if (!response.ok) throw new Error(`[translate] HTTP ${response.status}`)

    const data = await response.json()
    // The endpoint returns ["translated"] or [["translated", ...]] depending on input.
    if (Array.isArray(data?.[0])) return data[0][0]
    if (typeof data?.[0] === 'string') return data[0]
    return text
}

/**
 * Translate one English string into the target locale, memoized per target+text.
 * Non-abort failures fall back to the source text so the page never goes blank;
 * abort errors are re-thrown so callers can ignore a superseded request.
 */
export async function translateText(text, target, signal) {
    if (!text || !target || target === 'en') return text

    const key = cacheKey(target, text)
    if (cache.has(key)) return cache.get(key)

    try {
        const result = await requestTranslation(text, target, signal)
        cache.set(key, result)
        return result
    } catch (error) {
        if (error.name === 'AbortError') throw error
        if (import.meta.env.DEV) {
            console.error('[translate] Failed to translate text:', error)
        }
        return text
    }
}
