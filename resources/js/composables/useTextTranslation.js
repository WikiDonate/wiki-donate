import { ref, watch } from 'vue'
import { translateText } from '~/utils/googleTranslate'

/**
 * Translate a reactive string into the active locale via Google's free endpoint.
 *
 * @param {import('vue').Ref<string>} sourceText - reactive source (English) text.
 * @param {import('vue').Ref<string>} locale - active vue-i18n locale code.
 * @returns {{ translatedText: import('vue').Ref<string>, isTranslating: import('vue').Ref<boolean> }}
 */
export function useTextTranslation(sourceText, locale) {
    const translatedText = ref('')
    const isTranslating = ref(false)
    let controller = null

    const translate = async (text, target) => {
        controller?.abort()
        controller = null

        // English (or empty source) needs no translation — show the original.
        if (!text || !target || target === 'en') {
            translatedText.value = text || ''
            isTranslating.value = false
            return
        }

        const activeController = new AbortController()
        controller = activeController
        isTranslating.value = true

        try {
            const result = await translateText(text, target, activeController.signal)
            if (controller === activeController) {
                translatedText.value = result
            }
        } catch {
            // Aborts are expected on rapid locale/text changes; stay silent.
        } finally {
            if (controller === activeController) {
                controller = null
                isTranslating.value = false
            }
        }
    }

    watch([sourceText, locale], ([text, target]) => translate(text, target), {
        immediate: true,
    })

    return { translatedText, isTranslating }
}
