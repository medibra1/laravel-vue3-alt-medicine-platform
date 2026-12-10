<script setup lang="ts">
import AppButton from '@/Components/App/AppButton.vue';
import AppCard from '@/Components/App/AppCard.vue';
import AppDialog from '@/Components/App/AppDialog.vue';
import AppPageHeader from '@/Components/App/AppPageHeader.vue';
import AppStatCard from '@/Components/App/AppStatCard.vue';
import AppTextarea from '@/Components/App/AppTextarea.vue';
import ImportRowCard from '@/Components/Imports/ImportRowCard.vue';
import ImportStatusChip from '@/Components/Imports/ImportStatusChip.vue';
import type { ImportBatch, ImportDecision, ImportRow } from '@/Components/Imports/types';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatDate } from '@/lib/i18n';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    batch: ImportBatch;
    rows: ImportRow[];
    can: { update: boolean; direct: boolean; submit: boolean; approve: boolean; undo: boolean; delete: boolean };
}>();

const { t, locale } = useI18n();
const page = usePage();
const flash = computed(() => page.props.flash as { success?: string | null; error?: string | null });

const summary = computed(() => props.batch.summary);
const busy = ref(false);
const PAGE_SIZE = 100;
const limit = ref(PAGE_SIZE);

type Filter = 'all' | 'errors' | 'warnings' | 'duplicates';
const filter = ref<Filter>(props.rows.some((row) => row.errors.length) ? 'errors' : 'all');

const counts = computed(() => ({
    all: props.rows.length,
    errors: props.rows.filter((row) => row.errors.length).length,
    warnings: props.rows.filter((row) => row.warnings.length).length,
    duplicates: props.rows.filter((row) => row.duplicate).length,
}));

const visibleRows = computed(() =>
    props.rows.filter((row) => {
        if (filter.value === 'errors') return row.errors.length > 0;
        if (filter.value === 'warnings') return row.warnings.length > 0;
        if (filter.value === 'duplicates') return row.duplicate !== null;

        return true;
    }),
);

// After the import, the counts describe what was created.
const createdKey = computed(() => (['imported', 'undone'].includes(props.batch.status) ? 'imports.summary.created' : 'imports.summary.toCreate'));

const canDecide = computed(() => props.can.update && ['analyzed', 'pending_review'].includes(props.batch.status));
const hasFileErrors = computed(() => props.batch.file_errors.length > 0);
const hasProblems = computed(() => (summary.value?.errors ?? 0) > 0 || (summary.value?.warnings ?? 0) > 0);

function when(value: string | null): string {
    return formatDate(value, locale.value, { dateStyle: 'medium', timeStyle: 'short' });
}

function post(routeName: string, confirmText?: string) {
    if (confirmText && !confirm(confirmText)) {
        return;
    }

    router.post(route(routeName, props.batch.id), {}, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
}

function decide(decisions: Record<number, ImportDecision>) {
    router.put(route('admin.imports.decide', props.batch.id), { decisions }, { preserveScroll: true, preserveState: true });
}

function decideAll(decision: ImportDecision) {
    decide(Object.fromEntries(props.rows.filter((row) => row.duplicate).map((row) => [row.id, decision])));
}

function discard() {
    if (!confirm(t('imports.confirmDiscard'))) {
        return;
    }

    router.delete(route('admin.imports.destroy', props.batch.id));
}

const rejecting = ref(false);
const rejectForm = useForm({ reason: '' as string | null });

function reject() {
    rejectForm.post(route('admin.imports.reject', props.batch.id), {
        preserveScroll: true,
        onSuccess: () => (rejecting.value = false),
    });
}

// A file download, not an Inertia visit.
function downloadAnnotated() {
    window.location.href = route('admin.imports.annotated', props.batch.id);
}
</script>

<template>
    <Head :title="batch.original_name" />

    <AuthenticatedLayout>
        <AppPageHeader
            :title="batch.original_name"
            :breadcrumbs="[{ label: t('imports.backToList'), href: route('admin.imports.index') }, { label: batch.original_name }]"
        >
            <template #title-suffix><ImportStatusChip :status="batch.status" /></template>
            <template #actions>
                <div class="d-flex flex-wrap ga-2">
                    <AppButton
                        v-if="can.delete && batch.status !== 'pending_review'"
                        severity="secondary"
                        icon="mdi-delete-outline"
                        :label="t('imports.actions.discard')"
                        @click="discard"
                    />
                    <AppButton
                        v-if="can.undo"
                        severity="danger"
                        icon="mdi-undo"
                        :label="t('imports.actions.undo')"
                        :loading="busy"
                        @click="post('admin.imports.undo', t('imports.confirmUndo'))"
                    />
                    <AppButton
                        v-if="can.approve"
                        severity="danger"
                        icon="mdi-close"
                        :label="t('imports.actions.reject')"
                        @click="rejecting = true"
                    />
                    <AppButton
                        v-if="can.approve"
                        icon="mdi-check"
                        :label="t('imports.actions.approve')"
                        :disabled="!batch.ready"
                        :loading="busy"
                        @click="post('admin.imports.approve', t('imports.confirmApprove'))"
                    />
                    <AppButton
                        v-if="can.submit"
                        icon="mdi-send"
                        :label="t('imports.actions.submit')"
                        :disabled="!batch.ready"
                        :loading="busy"
                        @click="post('admin.imports.submit')"
                    />
                    <AppButton
                        v-if="can.direct"
                        icon="mdi-database-import-outline"
                        :label="t('imports.actions.import')"
                        :disabled="!batch.ready"
                        :loading="busy"
                        @click="post('admin.imports.commit', t('imports.confirmImport'))"
                    />
                </div>
            </template>
        </AppPageHeader>

        <p class="text-body-2 text-medium-emphasis mt-n4 mb-4">
            <span v-if="batch.center">{{ batch.center.name }} · </span>
            {{ t('imports.uploadedBy', { name: batch.created_by ?? '—', date: when(batch.created_at) }) }}
            <template v-if="batch.reviewed_at && batch.status === 'rejected'">
                · {{ t('imports.rejectedBy', { name: batch.reviewed_by ?? '—', date: when(batch.reviewed_at) }) }}
            </template>
            <template v-else-if="batch.reviewed_at">
                · {{ t('imports.reviewedBy', { name: batch.reviewed_by ?? '—', date: when(batch.reviewed_at) }) }}
            </template>
            <template v-if="batch.imported_at">
                · {{ t('imports.importedBy', { name: batch.imported_by ?? '—', date: when(batch.imported_at) }) }}
            </template>
            <template v-if="batch.undone_at"> · {{ t('imports.undoneOn', { date: when(batch.undone_at) }) }}</template>
        </p>

        <div class="d-flex flex-column ga-3 mb-4">
            <v-alert v-if="flash.success" type="success" variant="tonal" density="compact" :text="flash.success" />
            <v-alert v-if="flash.error" type="error" variant="tonal" density="compact" :text="flash.error" />
            <v-alert v-if="batch.status === 'pending_review'" type="info" variant="tonal" density="compact" :text="t('imports.pendingInfo')" />
            <v-alert
                v-if="batch.status === 'rejected'"
                type="error"
                variant="tonal"
                density="compact"
                :text="t('imports.rejectedInfo', { reason: batch.rejection_reason || '—' })"
            />
            <v-alert v-if="can.undo" type="info" variant="tonal" density="compact" :text="t('imports.undoHint')" />

            <v-alert v-if="hasFileErrors" type="error" variant="tonal" :title="t('imports.fileErrors')">
                <ul class="ps-4 mt-1">
                    <li v-for="(error, index) in batch.file_errors" :key="index">{{ error.message }}</li>
                </ul>
                <AppButton
                    class="mt-3"
                    size="small"
                    icon="mdi-upload"
                    :label="t('imports.uploadAgain')"
                    @click="router.visit(route('admin.imports.index'))"
                />
            </v-alert>
            <v-alert v-if="batch.file_warnings.length" type="warning" variant="tonal" :title="t('imports.fileWarnings')">
                <ul class="ps-4 mt-1">
                    <li v-for="(warning, index) in batch.file_warnings" :key="index">{{ warning.message }}</li>
                </ul>
            </v-alert>

            <template v-if="!hasFileErrors && ['analyzed', 'pending_review'].includes(batch.status)">
                <v-alert v-if="batch.ready" type="success" variant="tonal" density="compact" :text="t('imports.ready')" />
                <v-alert v-else type="warning" variant="tonal" density="compact" :text="t('imports.notReady')" />
            </template>
        </div>

        <v-row v-if="summary && !hasFileErrors" class="mb-2">
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard
                    :label="t('imports.summary.patients')"
                    :value="summary.rows.patients"
                    icon="mdi-account-multiple-outline"
                    :hint="[
                        t(createdKey, { n: summary.create.patients }),
                        summary.create.linked ? t('imports.summary.linked', { n: summary.create.linked }) : null,
                        summary.skipped.patients ? t('imports.summary.skipped', { n: summary.skipped.patients }) : null,
                    ].filter(Boolean).join(' · ')"
                />
            </v-col>
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard
                    :label="t('imports.summary.treatments')"
                    :value="summary.rows.treatments"
                    icon="mdi-medical-bag"
                    :hint="[
                        t(createdKey, { n: summary.create.treatments }),
                        summary.skipped.treatments ? t('imports.summary.skipped', { n: summary.skipped.treatments }) : null,
                    ].filter(Boolean).join(' · ')"
                />
            </v-col>
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard
                    :label="t('imports.summary.sessions')"
                    :value="summary.rows.sessions"
                    icon="mdi-calendar-check-outline"
                    :hint="[
                        t(createdKey, { n: summary.create.sessions }),
                        summary.skipped.sessions ? t('imports.summary.skipped', { n: summary.skipped.sessions }) : null,
                    ].filter(Boolean).join(' · ')"
                />
            </v-col>
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard :label="t('imports.summary.errors')" :value="summary.errors" icon="mdi-alert-circle-outline" :color="summary.errors ? 'error' : 'success'" />
            </v-col>
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard :label="t('imports.summary.warnings')" :value="summary.warnings" icon="mdi-alert-outline" :color="summary.warnings ? 'warning' : 'success'" />
            </v-col>
            <v-col cols="12" sm="6" lg="4">
                <AppStatCard
                    :label="t('imports.summary.duplicates')"
                    :value="summary.pending_decisions"
                    icon="mdi-account-switch-outline"
                    :color="summary.pending_decisions ? 'warning' : 'success'"
                    :hint="summary.duplicates ? t('imports.summary.inFile', { n: summary.duplicates }) : undefined"
                />
            </v-col>
        </v-row>

        <AppCard v-if="!hasFileErrors && summary" variant="flat">
            <v-card-text>
                <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
                    <h2 class="text-h6 mb-0">{{ t('imports.issues') }}</h2>
                    <div class="d-flex flex-wrap ga-2">
                        <AppButton
                            v-if="hasProblems"
                            size="small"
                            severity="secondary"
                            icon="mdi-file-excel-outline"
                            :label="t('imports.downloadAnnotated')"
                            @click="downloadAnnotated"
                        />
                        <template v-if="canDecide && counts.duplicates > 1">
                            <AppButton size="small" severity="secondary" :label="t('imports.duplicate.allLink')" @click="decideAll('link')" />
                            <AppButton size="small" severity="secondary" :label="t('imports.duplicate.allCreate')" @click="decideAll('create')" />
                        </template>
                    </div>
                </div>

                <div v-if="rows.length" class="d-flex flex-wrap ga-2 mb-4">
                    <v-chip
                        v-for="key in (['all', 'errors', 'warnings', 'duplicates'] as const)"
                        :key="key"
                        :color="filter === key ? 'primary' : undefined"
                        :variant="filter === key ? 'flat' : 'tonal'"
                        size="small"
                        @click="filter = key; limit = PAGE_SIZE"
                    >
                        {{ t(`imports.filters.${key}`) }} ({{ counts[key] }})
                    </v-chip>
                </div>

                <p v-if="!rows.length" class="text-body-2 text-medium-emphasis mb-0">{{ t('imports.noIssue') }}</p>

                <div class="d-flex flex-column ga-3">
                    <ImportRowCard
                        v-for="row in visibleRows.slice(0, limit)"
                        :key="row.id"
                        :row="row"
                        :can-decide="canDecide"
                        @decide="(decision) => decide({ [row.id]: decision })"
                    />
                </div>

                <div v-if="visibleRows.length > limit" class="d-flex justify-center mt-4">
                    <AppButton severity="secondary" :label="`+ ${Math.min(PAGE_SIZE, visibleRows.length - limit)}`" @click="limit += PAGE_SIZE" />
                </div>
            </v-card-text>
        </AppCard>

        <AppDialog v-model:visible="rejecting" :header="t('imports.rejectTitle')">
            <form class="d-flex flex-column ga-4" @submit.prevent="reject">
                <AppTextarea v-model="rejectForm.reason" :label="t('imports.rejectReason')" :error="rejectForm.errors.reason" />
                <div class="d-flex justify-end ga-2">
                    <AppButton severity="secondary" :label="t('common.cancel')" @click="rejecting = false" />
                    <AppButton type="submit" severity="danger" :label="t('imports.actions.reject')" :loading="rejectForm.processing" />
                </div>
            </form>
        </AppDialog>
    </AuthenticatedLayout>
</template>
