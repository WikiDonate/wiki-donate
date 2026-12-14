<template>{{ displayText }}</template>

<script setup>
    import { computed, toRef } from 'vue'
    import { useI18n } from 'vue-i18n'
    import { useTextTranslation } from '~/composables/useTextTranslation'

    const props = defineProps({
        text: {
            type: String,
            default: '',
        },
    })

    const { locale } = useI18n()
    const { translatedText } = useTextTranslation(toRef(props, 'text'), locale)
    const displayText = computed(() => translatedText.value || props.text || '')
</script>
