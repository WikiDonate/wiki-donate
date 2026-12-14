import { ref, watch } from 'vue'
import { translateText } from '~/utils/googleTranslate'

/**
 * Translate an article title into the active locale via Google's free endpoint.
 *
 * @param {import('vue').Ref<string>} sourceTitle - reactive source (English) title.
 * @param {import('vue').Ref<string>} locale - active vue-i18n locale code.
 * @returns {{ translatedTitle: import('vue').Ref<string>, isTranslating: import('vue').Ref<boolean> }}
 */
export function useArticleTitleTranslation(sourceTitle, locale) {
    const translatedTitle = ref('')
    const isTranslating = ref(false)
    let controller = null

    const translate = async (text, target) => {
        controller?.abort()
        controller = null

        // English (or empty source) needs no translation — show the original.
        if (!text || !target || target === 'en') {
            translatedTitle.value = ''
            isTranslating.value = false
            return
        }

        const activeController = new AbortController()
        controller = activeController
        isTranslating.value = true

        try {
            const result = await translateText(text, target, activeController.signal)
            if (controller === activeController) {
                translatedTitle.value = result
            }
        } catch {
            // Aborts are expected on rapid locale/title changes; stay silent.
        } finally {
            if (controller === activeController) {
                controller = null
                isTranslating.value = false
            }
        }
    }

    watch([sourceTitle, locale], ([text, target]) => translate(text, target), { immediate: true })

    return { translatedTitle, isTranslating }
}
