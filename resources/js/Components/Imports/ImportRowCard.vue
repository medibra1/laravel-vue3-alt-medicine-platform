<script setup lang="ts">
import AppButton from '@/Components/App/AppButton.vue';
import { formatDate } from '@/lib/i18n';
import { useI18n } from 'vue-i18n';
import type { ImportDecision, ImportRow } from './types';

/**
 * One spreadsheet row with something to look at: its errors and warnings
 * (column + message), and, for a probable duplicate, the existing
 * patient with the create / skip / link choice.
 */
defineProps<{ row: ImportRow; canDecide: boolean }>();

const emit = defineEmits<{ decide: [decision: ImportDecision] }>();

const { t, locale } = useI18n();

const decisions: { value: ImportDecision; icon: string }[] = [
    { value: 'link', icon: 'mdi-link-variant' },
    { value: 'create', icon: 'mdi-account-plus-outline' },
    { value: 'skip', icon: 'mdi-debug-step-over' },
];
</script>

<template>
    <div class="import-row pa-3" :class="{ 'import-row--error': row.errors.length }">
        <div class="d-flex flex-wrap align-center ga-2 mb-2">
            <v-chip size="x-small" variant="tonal">{{ t(`imports.sheet.${row.sheet}`) }}</v-chip>
            <span class="text-body-2 font-weight-bold">{{ t('imports.row', { n: row.row_number }) }}</span>
            <span v-if="row.reference" class="text-body-2 text-medium-emphasis">· {{ row.reference }}</span>
            <span v-if="row.label" class="text-body-2">— {{ row.label }}</span>
        </div>

        <ul class="import-row__messages">
            <li v-for="(error, index) in row.errors" :key="`e${index}`" class="text-body-2">
                <v-icon icon="mdi-alert-circle" color="error" size="16" class="me-1" />
                <span v-if="error.column" class="font-weight-medium">{{ error.column }} · </span>{{ error.message }}
            </li>
            <li v-for="(warning, index) in row.warnings" :key="`w${index}`" class="text-body-2">
                <v-icon icon="mdi-alert" color="warning" size="16" class="me-1" />
                <span v-if="warning.column" class="font-weight-medium">{{ warning.column }} · </span>{{ warning.message }}
            </li>
        </ul>

        <div v-if="row.duplicate" class="mt-3 pa-3 import-row__duplicate">
            <div class="text-body-2 font-weight-bold mb-1">{{ t('imports.duplicate.title') }}</div>
            <div class="text-body-2 text-medium-emphasis mb-3">
                {{ t('imports.duplicate.existing', { name: row.duplicate.name, number: row.duplicate.patient_number ?? '—' }) }}
                <span v-if="row.duplicate.phone"> · {{ row.duplicate.phone }}</span>
                <span v-if="row.duplicate.city"> · {{ row.duplicate.city }}</span>
                <span v-if="row.duplicate.birth_date"> · {{ formatDate(row.duplicate.birth_date, locale) }}</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
                <div v-for="option in decisions" :key="option.value" class="d-flex flex-column">
                    <AppButton
                        size="small"
                        :icon="option.icon"
                        :severity="row.decision === option.value ? 'primary' : 'secondary'"
                        :label="t(`imports.duplicate.${option.value}`)"
                        :disabled="!canDecide"
                        @click="emit('decide', option.value)"
                    />
                    <span class="text-caption text-medium-emphasis mt-1">{{ t(`imports.duplicate.${option.value}Hint`) }}</span>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.import-row {
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 10px;
}

.import-row--error {
    border-inline-start: 3px solid rgb(var(--v-theme-error));
}

.import-row__messages {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.import-row__duplicate {
    background: rgba(var(--v-theme-warning), 0.08);
    border-radius: 8px;
}
</style>
