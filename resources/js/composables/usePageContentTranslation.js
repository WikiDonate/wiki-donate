import { ref, watch } from 'vue'
import { translateText } from '~/utils/googleTranslate'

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
            if (controller === activeController) {
                translatedSteps.value = result
            }
        } catch {
            // Aborts are expected on rapid locale changes; stay silent.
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
