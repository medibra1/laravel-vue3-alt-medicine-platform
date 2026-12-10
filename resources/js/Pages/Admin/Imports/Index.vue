<script setup lang="ts">
import AppButton from '@/Components/App/AppButton.vue';
import AppCard from '@/Components/App/AppCard.vue';
import AppDataTable, { type AppDataTableColumn } from '@/Components/App/AppDataTable.vue';
import AppFileUpload from '@/Components/App/AppFileUpload.vue';
import AppPageHeader from '@/Components/App/AppPageHeader.vue';
import AppSelect from '@/Components/App/AppSelect.vue';
import ImportStatusChip from '@/Components/Imports/ImportStatusChip.vue';
import type { ImportBatch } from '@/Components/Imports/types';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatDate } from '@/lib/i18n';
import { handleNavClick } from '@/utils/inertiaNavClick';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    batches: { data: ImportBatch[]; meta?: { current_page: number; per_page: number; total: number }; current_page?: number; per_page?: number; total?: number };
    centers: { id: number; name: string }[];
    can: { create: boolean; direct: boolean };
}>();

const { t, locale } = useI18n();
const page = usePage();
const isGlobalAdmin = computed(() => page.props.auth.is_global_admin);

const files = ref<File[]>([]);
const form = useForm({ file: null as File | null, center_id: null as number | null });

// One workbook at a time: the last chosen file wins.
watch(files, (value) => {
    if (value.length > 1) {
        files.value = value.slice(-1);
    }
    form.file = files.value[0] ?? null;
});

const pagination = computed(() => props.batches.meta ?? {
    current_page: props.batches.current_page ?? 1,
    per_page: props.batches.per_page ?? 20,
    total: props.batches.total ?? props.batches.data.length,
});

const columns = computed<AppDataTableColumn[]>(() => [
    { field: 'original_name', header: t('imports.columns.file') },
    ...(isGlobalAdmin.value ? [{ field: 'center', header: t('imports.columns.center') }] : []),
    { field: 'created_by', header: t('imports.columns.author') },
    { field: 'created_at', header: t('imports.columns.date') },
    { field: 'content', header: t('imports.columns.content') },
    { field: 'status', header: t('imports.columns.status') },
    { field: 'actions', header: '' },
]);

const templateUrl = computed(() =>
    isGlobalAdmin.value
        ? form.center_id
            ? route('admin.imports.template', { center_id: form.center_id })
            : null
        : route('admin.imports.template'),
);

function downloadTemplate() {
    if (templateUrl.value) {
        window.location.href = templateUrl.value;
    }
}

function submit() {
    form.post(route('admin.imports.store'), {
        forceFormData: true,
        onSuccess: () => {
            files.value = [];
            form.reset();
        },
    });
}

function showUrl(batch: ImportBatch): string {
    return route('admin.imports.show', batch.id);
}

function onPage(pageNumber: number) {
    router.get(route('admin.imports.index'), pageNumber > 1 ? { page: pageNumber } : {}, { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <Head :title="t('imports.title')" />

    <AuthenticatedLayout>
        <AppPageHeader :title="t('imports.title')" :subtitle="t('imports.subtitle')" />

        <AppCard v-if="can.create" variant="flat" class="mb-6">
            <v-card-text>
                <div v-if="isGlobalAdmin" class="mb-4" style="max-width: 360px">
                    <AppSelect
                        v-model="form.center_id"
                        :options="centers"
                        option-label="name"
                        option-value="id"
                        :label="t('imports.center')"
                        searchable
                        :error="form.errors.center_id"
                    />
                </div>

                <v-row>
                    <v-col cols="12" md="4">
                        <div class="d-flex ga-3">
                            <v-avatar color="primary" variant="tonal" size="36" class="flex-shrink-0">1</v-avatar>
                            <div>
                                <div class="text-subtitle-1 font-weight-bold">{{ t('imports.steps.template') }}</div>
                                <p class="text-body-2 text-medium-emphasis mb-3">{{ t('imports.steps.templateHint') }}</p>
                                <AppButton
                                    icon="mdi-microsoft-excel"
                                    severity="secondary"
                                    :label="t('imports.downloadTemplate')"
                                    :disabled="!templateUrl"
                                    @click="downloadTemplate"
                                />
                                <p v-if="!templateUrl" class="text-caption text-medium-emphasis mt-1 mb-0">{{ t('imports.chooseCenter') }}</p>
                            </div>
                        </div>
                    </v-col>
                    <v-col cols="12" md="4">
                        <div class="d-flex ga-3">
                            <v-avatar color="primary" variant="tonal" size="36" class="flex-shrink-0">2</v-avatar>
                            <div>
                                <div class="text-subtitle-1 font-weight-bold">{{ t('imports.steps.fill') }}</div>
                                <p class="text-body-2 text-medium-emphasis mb-0">{{ t('imports.steps.fillHint') }}</p>
                            </div>
                        </div>
                    </v-col>
                    <v-col cols="12" md="4">
                        <div class="d-flex ga-3">
                            <v-avatar color="primary" variant="tonal" size="36" class="flex-shrink-0">3</v-avatar>
                            <div style="min-width: 0; flex: 1">
                                <div class="text-subtitle-1 font-weight-bold">{{ t('imports.steps.upload') }}</div>
                                <p class="text-body-2 text-medium-emphasis mb-3">{{ t('imports.steps.uploadHint') }}</p>
                                <form class="d-flex flex-column ga-3" @submit.prevent="submit">
                                    <AppFileUpload
                                        v-model="files"
                                        :camera="false"
                                        accept=".xlsx,.xls,.ods,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,application/vnd.oasis.opendocument.spreadsheet"
                                        :error="form.errors.file"
                                    />
                                    <div>
                                        <AppButton
                                            type="submit"
                                            icon="mdi-file-search-outline"
                                            :label="t('imports.analyze')"
                                            :loading="form.processing"
                                            :disabled="!form.file || (isGlobalAdmin && !form.center_id)"
                                        />
                                    </div>
                                </form>
                            </div>
                        </div>
                    </v-col>
                </v-row>

                <v-alert
                    :type="can.direct ? 'success' : 'info'"
                    variant="tonal"
                    density="compact"
                    class="mt-4"
                    :text="can.direct ? t('imports.directInfo') : t('imports.reviewInfo')"
                />
            </v-card-text>
        </AppCard>

        <h2 class="text-h6 mb-3">{{ t('imports.history') }}</h2>
        <AppCard variant="flat">
            <AppDataTable
                :value="batches.data"
                :columns="columns"
                :rows="pagination.per_page"
                :total-records="pagination.total"
                :page="pagination.current_page"
                :empty-text="t('imports.empty')"
                @page="onPage"
            >
                <template #column-original_name="{ item }">
                    <a :href="showUrl(item)" class="font-weight-medium text-primary" @click="handleNavClick($event, showUrl(item))">
                        {{ item.original_name }}
                    </a>
                </template>
                <template #column-center="{ item }">{{ item.center?.name }}</template>
                <template #column-created_at="{ item }">{{ formatDate(item.created_at, locale, { dateStyle: 'medium', timeStyle: 'short' }) }}</template>
                <template #column-content="{ item }">
                    <span class="text-body-2">
                        {{
                            t('imports.counts', {
                                patients: item.summary?.rows?.patients ?? 0,
                                treatments: item.summary?.rows?.treatments ?? 0,
                                sessions: item.summary?.rows?.sessions ?? 0,
                            })
                        }}
                    </span>
                </template>
                <template #column-status="{ item }"><ImportStatusChip :status="item.status" /></template>
                <template #column-actions="{ item }">
                    <AppButton size="small" severity="secondary" :label="t('imports.open')" @click="router.visit(showUrl(item))" />
                </template>
            </AppDataTable>
        </AppCard>
    </AuthenticatedLayout>
</template>
