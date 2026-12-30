<template>
    <main class="w-full mx-auto max-w-screen-2xl px-2 sm:px-4 lg:px-6 py-8">
        <!-- Top bartitle -->
        <PageTitle title="Preferences" />

        <!-- Message -->
        <AlertMessage
            v-if="showAlert"
            :variant="alertVariant"
            :message="alertMessage"
            @close="showAlert = false"
        />

        <!-- Tabs Section -->
        <section class="bg-white">
            <!-- Tabs -->
            <div class="flex border-b border-b-indigo-300 items-center mb-2 py-2">
                <div class="flex space-x-2 sm:space-x-4 text-sm shrink-0">
                    <button
                        class="px-3 py-1.5 rounded-full font-medium transition-all duration-200"
                        :class="
                            activeTab === 'profile'
                                ? 'bg-linear-to-r from-indigo-600 to-purple-600 text-white shadow-sm'
                                : 'text-gray-700 hover:text-indigo-600 hover:bg-indigo-50'
                        "
                        @click="activeTab = 'profile'"
                    >
                        {{ t('preferences.userProfile') }}
                    </button>

                    <!-- <button
                        class="px-3 py-1.5 rounded-full font-medium transition-all duration-200"
                        :class="
                            activeTab === 'notifications'
                                ? 'bg-linear-to-r from-indigo-600 to-purple-600 text-white shadow-sm'
                                : 'text-gray-700 hover:text-indigo-600 hover:bg-indigo-50'
                        "
                        @click="activeTab = 'notifications'"
                    >
                        Notifications
                    </button> -->
                </div>
            </div>

            <!-- Tab Content -->
            <div class="p-4 sm:p-5">
                <!-- User Profile Tab -->
                <div v-if="activeTab === 'profile'">
                    <h2 class="font-semibold text-lg text-gray-900 mb-4 border-b pb-2">
                        {{ t('preferences.basicInformation') }}
                    </h2>

                    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-4">
                        <div>
                            <dt class="text-sm text-gray-500">{{ t('preferences.username') }}</dt>
                            <dd class="font-medium text-gray-800">
                                {{ authStore.user.username }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500">{{ t('preferences.email') }}</dt>
                            <dd class="font-medium text-gray-800">
                                {{ authStore.user.email }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500">
                                {{ t('preferences.memberOfGroup') }}
                            </dt>
                            <dd class="font-medium text-gray-800">
                                {{ authStore.user.roles[0] }}
                            </dd>
                        </div>
                        <!-- <div>
                            <dt class="text-sm text-gray-500">
                                Number of Edits
                            </dt>
                            <dd class="font-medium text-gray-800">0</dd>
                        </div> -->
                        <div>
                            <dt class="text-sm text-gray-500">
                                {{ t('preferences.registrationTime') }}
                            </dt>
                            <dd class="font-medium text-gray-800">
                                {{ authStore.user.createdAt }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500">{{ t('preferences.password') }}</dt>
                            <dd>
                                <span
                                    class="text-indigo-600 font-semibold cursor-pointer hover:underline"
                                    @click="openModal"
                                    >{{ t('preferences.changePassword') }}</span
                                >
                            </dd>
                        </div>
                    </dl>
                </div>

                <!-- Notifications Tab -->
                <div v-if="activeTab === 'notifications'">
                    <h2 class="font-semibold text-lg text-gray-900 mb-4 border-b pb-2">
                        {{ t('preferences.notificationPreferences') }}
                    </h2>
                    <!-- loader -->
                    <div v-if="loading" class="flex items-center justify-center py-12">
                        <LoadingSpinner :text="t('preferences.loading')" />
                    </div>

                    <div v-else class="space-y-4">
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">
                                {{ t('preferences.editTalkPage') }}
                            </span>
                            <Checkbox v-model="editTalkPage" />
                        </div>
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">
                                {{ t('preferences.editUserPage') }}
                            </span>
                            <Checkbox v-model="editUserPage" />
                        </div>
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">{{
                                t('preferences.pageReview')
                            }}</span>
                            <Checkbox v-model="pageReview" />
                        </div>
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">
                                {{ t('preferences.emailFromOther') }}
                            </span>
                            <Checkbox v-model="emailFromOther" />
                        </div>
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">
                                {{ t('preferences.successfulMention') }}
                            </span>
                            <Checkbox v-model="successfulMention" />
                        </div>
                        <div class="flex items-center justify-between border-b pb-2">
                            <span class="text-gray-700 text-sm">
                                {{ t('preferences.formulaDonations') }}
                            </span>
                            <Checkbox v-model="formulaDonations" />
                        </div>

                        <div class="pt-4">
                            <FormSubmitButton
                                :text="
                                    submittingNotifications
                                        ? t('preferences.saving')
                                        : t('preferences.savePreferences')
                                "
                                :disabled="submittingNotifications"
                                class="w-full sm:w-[160px]"
                                @click="saveNotifications()"
                            />
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Modal for Changing Password (shared Modal component) -->
        <Modal
            :model-value="isModalOpen"
            :title="t('preferences.changePassword')"
            @update:model-value="isModalOpen = $event"
        >
            <form @submit.prevent="submitChangePassword">
                <AlertMessage
                    v-if="showAlertError"
                    variant="error"
                    :message="alertMessage"
                    class="mb-3"
                    @close="showAlertError = false"
                />

                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{
                        t('preferences.newPassword')
                    }}</label>
                    <FormInput
                        v-model="password"
                        type="password"
                        :placeholder="t('preferences.passwordPlaceholder')"
                        v-bind="passwordProps"
                        :error-message="errors['password']"
                    />
                </div>

                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{
                        t('preferences.confirmPassword')
                    }}</label>
                    <FormInput
                        v-model="confirmPassword"
                        type="password"
                        :placeholder="t('preferences.confirmPasswordPlaceholder')"
                        v-bind="confirmPasswordProps"
                        :error-message="errors['confirmPassword']"
                    />
                </div>

                <div class="flex justify-end space-x-2">
                    <button
                        type="button"
                        class="bg-gray-200 px-4 py-2 rounded-lg text-gray-700 hover:bg-gray-300 disabled:opacity-50 disabled:cursor-not-allowed"
                        :disabled="submittingPassword"
                        @click="closeModal"
                    >
                        {{ t('common.cancel') }}
                    </button>
                    <button
                        type="submit"
                        class="bg-linear-to-r from-indigo-600 to-purple-600 transition-all duration-300 text-white hover:bg-indigo-700 hover:from-indigo-500 hover:to-purple-500 px-4 py-2 rounded-lg disabled:opacity-50 disabled:cursor-not-allowed"
                        :disabled="submittingPassword"
                    >
                        {{ submittingPassword ? t('common.submitting') : t('common.submit') }}
                    </button>
                </div>
            </form>
        </Modal>
    </main>
</template>

<script setup>
    import { useForm } from 'vee-validate'
    import { ref } from 'vue'
    import { useI18n } from 'vue-i18n'
    import * as yup from 'yup'
    import { userService } from '~/services/userService'

    const { t } = useI18n()

    definePageMeta({
        middleware: 'auth',
    })
    const authStore = useAuthStore()

    // Active tab state
    const activeTab = ref('profile')
    // Alert state
    const showAlert = ref(false)
    const alertVariant = ref('success')
    const alertMessage = ref('')
    const showAlertError = ref(false)
    // Preferences state
    const editTalkPage = ref(false)
    const editUserPage = ref(false)
    const pageReview = ref(false)
    const emailFromOther = ref(false)
    const successfulMention = ref(false)
    const formulaDonations = ref(true)
    const loading = ref(false)
    const submittingNotifications = ref(false)

    // Modal state
    const isModalOpen = ref(false)
    const submittingPassword = ref(false)

    // Function to save preferences
    const saveNotifications = async () => {
        if (submittingNotifications.value) return
        submittingNotifications.value = true
        // Reset alert message
        showAlert.value = false
        try {
            const response = await userService.updateNotifications({
                editTalkPage: editTalkPage.value ? 1 : 0,
                editUserPage: editUserPage.value ? 1 : 0,
                pageReview: pageReview.value ? 1 : 0,
                emailFromOther: emailFromOther.value ? 1 : 0,
                successfulMention: successfulMention.value ? 1 : 0,
                formulaDonations: formulaDonations.value ? 1 : 0,
            })

            if (!response.success) {
                throw new Error(response.errors?.[0] || t('preferences.failedToSavePreferences'))
            }

            alertVariant.value = 'success'
            alertMessage.value = response.message
            showAlert.value = true
            await loadNotifications()
        } catch (error) {
            if (import.meta.env.DEV) console.error(error)
            alertVariant.value = 'error'
            alertMessage.value =
                error.errors[0] || error.message || t('preferences.unexpectedError')
            showAlert.value = true
        } finally {
            submittingNotifications.value = false
        }
    }

    // Function to load notification preferences
    const loadNotifications = async () => {
        loading.value = true
        try {
            const response = await userService.getNotifications()

            if (Object.keys(response.data).length > 0) {
                editTalkPage.value = response.data.editTalkPage === 1
                editUserPage.value = response.data.editUserPage === 1
                pageReview.value = response.data.pageReview === 1
                emailFromOther.value = response.data.emailFromOther === 1
                successfulMention.value = response.data.successfulMention === 1
                formulaDonations.value = response.data.formulaDonations === 1
            }
        } catch (error) {
            if (import.meta.env.DEV) console.error(error)
            alertVariant.value = 'error'
            alertMessage.value =
                error.errors[0] || error.message || t('preferences.unexpectedError')
            showAlert.value = true
        } finally {
            loading.value = false
        }
    }

    // Define validation schema
    const validationSchema = yup.object({
        password: yup
            .string()
            .required(t('preferences.passwordRequired'))
            .min(8, t('preferences.minChars', { n: 8 })),
        confirmPassword: yup
            .string()
            .required(t('preferences.confirmPasswordRequired'))
            .oneOf([yup.ref('password'), null], t('preferences.passwordsMustMatch')),
    })

    // Setup VeeValidate
    const { handleSubmit, defineField, resetForm, errors } = useForm({
        validationSchema,
    })

    // Define fields using defineField
    const [password, passwordProps] = defineField('password')
    const [confirmPassword, confirmPasswordProps] = defineField('confirmPassword')

    // Function to handle password change
    const submitChangePassword = handleSubmit(async (values) => {
        if (submittingPassword.value) return
        submittingPassword.value = true
        showAlert.value = false

        try {
            const response = await userService.changePassword({
                newPassword: values.password,
                confirmPassword: values.confirmPassword,
            })

            if (!response.success) {
                throw new Error(response.errors?.[0] || t('preferences.failedToChangePassword'))
            }

            alertVariant.value = 'success'
            alertMessage.value = response.message
            showAlert.value = true
            closeModal()
        } catch (error) {
            if (import.meta.env.DEV) console.error(error)
            alertVariant.value = 'error'
            alertMessage.value = error.errors?.[0] || error.message || 'Unexpected error'
            showAlertError.value = true
        } finally {
            submittingPassword.value = false
        }
    })

    // Function to open the modal
    const openModal = () => {
        resetForm()
        isModalOpen.value = true
    }

    // Function to close the modal
    const closeModal = () => {
        isModalOpen.value = false
        resetForm()
    }

    onMounted(() => {
        loadNotifications()
    })
</script>
