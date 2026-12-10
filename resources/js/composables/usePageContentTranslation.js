import { ref, watch } from 'vue'

// Google's free dictionary endpoint — the same one useArticleTitleTranslation
// and scripts/translate_locales.py use. No API key, no DB table; results are
// kept in memory for the session only.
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

// Translate one string, reusing the memo. Falls back to the source on failure
// so a network hiccup never blanks the page.
async function translateText(text, target, signal) {
    if (!text || !target || target === 'en') return text

    const key = cacheKey(target, text)
    if (cache.has(key)) return cache.get(key)

    try {
        const result = await requestTranslation(text, target, signal)
        cache.set(key, result)
        return result
    } catch (error) {
        if (error.name !== 'AbortError' && import.meta.env.DEV) {
            console.error('[translate] Failed to translate page content:', error)
        }
        return text
    }
}

// A step is { title, icon, description: [{ type: 'text'|'link', value }] }.
// Only string fields are translated; icon and segment type are preserved.
async function translateStep(step, target, signal) {
    const title = await translateText(step.title, target, signal)
    const description = await Promise.all(
        (step.description || []).map(async (seg) => ({
            ...seg,
            value: await translateText(seg.value, target, signal),
        })),
    )

    return { ...step, title, description }
}

/**
 * Translate page-content steps into the active locale via Google's free endpoint.
 *
 * @param {import('vue').Ref<Array>} sourceSteps - reactive source (English) steps.
 * @param {import('vue').Ref<string>} locale - active vue-i18n locale code.
 * @returns {{ translatedSteps: import('vue').Ref<Array>, isTranslating: import('vue').Ref<boolean> }}
 */
export function usePageContentTranslation(sourceSteps, locale) {
    const translatedSteps = ref([])
    const isTranslating = ref(false)
    let controller = null

    const translate = async (steps, target) => {
        controller?.abort()
        controller = null

        // English (or nothing to translate) shows the source unchanged.
        if (!Array.isArray(steps) || steps.length === 0 || !target || target === 'en') {
            translatedSteps.value = steps || []
            isTranslating.value = false
            return
        }

        const activeController = new AbortController()
        controller = activeController
        isTranslating.value = true

        try {
            const result = await Promise.all(
                steps.map((step) => translateStep(step, target, activeController.signal)),
            )
            translatedSteps.value = result
        } catch (error) {
            // Aborts are expected on rapid locale changes; stay silent.
            if (error.name !== 'AbortError' && import.meta.env.DEV) {
                console.error('[translate] Failed to translate page content steps:', error)
            }
        } finally {
            if (controller === activeController) {
                controller = null
                isTranslating.value = false
            }
        }
    }

    watch(
        [sourceSteps, locale],
        ([steps, target]) => {
            translate(steps, target)
        },
        { immediate: true },
    )

    return { translatedSteps, isTranslating }
}
