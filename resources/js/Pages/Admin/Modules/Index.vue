<script setup lang="ts">
import AppButton from '@/Components/App/AppButton.vue';
import AppCard from '@/Components/App/AppCard.vue';
import AppModulePicker from '@/Components/App/AppModulePicker.vue';
import AppPageHeader from '@/Components/App/AppPageHeader.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import type { AppModule } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    allModules: AppModule[];
    enabled: AppModule[];
}>();

const { t } = useI18n();

const form = useForm({ enabled: [...props.enabled] as AppModule[] });
const saved = ref(false);

function submit() {
    saved.value = false;
    form.put(route('admin.modules.update'), {
        preserveScroll: true,
        onSuccess: () => {
            saved.value = true;
        },
    });
}
</script>

<template>
    <Head :title="t('modules.globalTitle')" />

    <AuthenticatedLayout>
        <AppPageHeader
            :title="t('modules.globalTitle')"
            :breadcrumbs="[{ label: t('shell.nav.dashboard'), href: route('dashboard') }, { label: t('modules.globalTitle') }]"
        />

        <AppCard variant="elevated" elevation="1">
            <v-card-text>
                <p class="text-body-2 text-medium-emphasis mb-4">{{ t('modules.globalSubtitle') }}</p>

                <form class="d-flex flex-column ga-4" @submit.prevent="submit">
                    <AppModulePicker v-model="form.enabled" :available="allModules" />

                    <div class="d-flex align-center justify-end ga-3">
                        <span v-if="saved && !form.isDirty" class="text-body-2 text-success">{{ t('modules.saved') }}</span>
                        <AppButton type="submit" :label="t('common.save')" :loading="form.processing" />
                    </div>
                </form>
            </v-card-text>
        </AppCard>
    </AuthenticatedLayout>
</template>
