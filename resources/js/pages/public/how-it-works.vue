<!-- eslint-disable vue/html-self-closing -->
<template>
    <main class="w-full mt-6">
        <div class="flex flex-col lg:flex-row gap-6">
            <!-- Left Sidebar -->
            <div
                class="lg:w-64 shrink-0 bg-white rounded-2xl shadow-md overflow-hidden lg:sticky lg:top-6 lg:h-fit"
            >
                <div class="bg-linear-to-r from-indigo-600 to-purple-600 py-3 px-4 text-center">
                    <span class="font-bold text-white tracking-wide">{{
                        t('howItWorks.steps')
                    }}</span>
                </div>
                <nav class="py-2">
                    <button
                        v-for="(step, index) in displaySteps"
                        :key="index"
                        class="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-indigo-50 transition"
                        :class="
                            activeSection === `step-${index}`
                                ? 'bg-indigo-50 text-indigo-600 border-r-2 border-indigo-600'
                                : 'text-gray-600'
                        "
                        @click="scrollToSection(`step-${index}`)"
                    >
                        <span
                            class="shrink-0 w-8 h-8 rounded-full bg-linear-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white text-sm font-bold"
                        >
                            {{ index + 1 }}
                        </span>
                        <span class="text-sm font-medium">
                            {{ step.title }}
                        </span>
                    </button>
                </nav>
            </div>

            <!-- Content -->
            <div class="flex-1 bg-white rounded-2xl shadow-md overflow-hidden">
                <!-- Hero Section -->
                <div class="bg-linear-to-r from-indigo-600 to-purple-600 py-12 px-6 text-center">
                    <h1 class="text-xl sm:text-3xl md:text-4xl font-extrabold text-white mb-4">
                        {{ t('howItWorks.heroTitle') }}
                    </h1>
                    <p class="text-lg sm:text-xl text-indigo-100 max-w-2xl mx-auto">
                        {{ t('howItWorks.heroSubtitle') }}
                    </p>
                </div>

                <!-- Steps Section -->
                <div class="p-6 sm:p-10">
                    <!-- Step Details -->
                    <div class="space-y-12">
                        <div
                            v-for="(step, index) in displaySteps"
                            :id="`step-${index}`"
                            :key="index"
                            class="flex flex-col md:flex-row items-center gap-6 md:gap-10 scroll-mt-6"
                        >
                            <!-- Icon -->
                            <div
                                class="shrink-0 w-24 h-24 rounded-full bg-indigo-50 flex items-center justify-center"
                            >
                                <font-awesome-icon
                                    :icon="step.icon"
                                    class="w-10 h-10 text-indigo-600"
                                />
                            </div>

                            <!-- Content -->
                            <div class="flex-1 text-center md:text-left">
                                <h2 class="text-xl sm:text-xl font-bold text-gray-900 mb-2">
                                    {{ step.title }}
                                </h2>
                                <p class="text-gray-600 text-base sm:text-lg">
                                    <template
                                        v-for="(seg, segIdx) in step.description"
                                        :key="segIdx"
                                    >
                                        <span v-if="seg.type === 'text'">{{ seg.value }}</span>
                                        <button
                                            v-else
                                            class="text-indigo-600 font-medium focus:outline-none"
                                            @click="
                                                router.push(
                                                    '/article?title=' +
                                                        encodeURIComponent(seg.value),
                                                )
                                            "
                                        >
                                            &nbsp;
                                            {{ seg.value }}
                                            &nbsp;
                                        </button>
                                    </template>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
</template>

<script setup>
    import { useI18n } from 'vue-i18n'
    import { usePageContentTranslation } from '~/composables/usePageContentTranslation'
    import api from '~/config/apiConfig'

    const { t, locale } = useI18n()
    const router = useRouter()
    const activeSection = ref('step-0')
    const steps = ref([])
    const loading = ref(true)

    // Auto-translate the DB steps into the active language (Google, in-memory).
    const { translatedSteps } = usePageContentTranslation(steps, locale)
    const displaySteps = computed(() => translatedSteps.value || steps.value)

    const scrollToSection = (sectionId) => {
        const element = document.getElementById(sectionId)
        if (element) {
            activeSection.value = sectionId
            element.scrollIntoView({ behavior: 'smooth', block: 'start' })
        }
    }

    onMounted(async () => {
        try {
            const res = await api.get('/page-contents/how-it-works')
            if (res.success) {
                steps.value = res.data.content
            }
        } catch {
            steps.value = []
        } finally {
            loading.value = false
        }
    })
</script>
