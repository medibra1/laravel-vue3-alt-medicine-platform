<script setup lang="ts">
import type { AppModule } from '@/types';
import { useI18n } from 'vue-i18n';

const props = withDefaults(
    defineProps<{
        modelValue: AppModule[];
        /** Modules that can be picked at all (a user's choice is capped by the center's). */
        available: AppModule[];
        disabled?: boolean;
        /** Shown but not switchable: modules off for the whole application. */
        locked?: AppModule[];
    }>(),
    { disabled: false, locked: () => [] },
);

const emit = defineEmits<{ 'update:modelValue': [value: AppModule[]] }>();

const { t } = useI18n();

const ICONS: Record<AppModule, string> = {
    patients: 'mdi-account-heart-outline',
    documents: 'mdi-file-document-multiple-outline',
    consents: 'mdi-file-sign',
    treatments: 'mdi-medical-bag',
    measurements: 'mdi-heart-pulse',
    scheduling: 'mdi-calendar-month-outline',
    reminders: 'mdi-bell-ring-outline',
    practitioners: 'mdi-account-tie-outline',
    billing: 'mdi-receipt-text-outline',
    accounting: 'mdi-calculator-variant-outline',
    imports: 'mdi-file-upload-outline',
};

// Mirrors App\Domains\Core\Support\Modules::dependencies().
const REQUIRES: Partial<Record<AppModule, AppModule[]>> = {
    documents: ['patients'],
    consents: ['patients'],
    treatments: ['patients'],
    billing: ['patients'],
    accounting: ['billing'],
    reminders: ['scheduling'],
    measurements: ['treatments'],
    imports: ['patients', 'treatments'],
};

// A locked module shows off: it does not run, whatever the stored choice.
function isOn(module: AppModule): boolean {
    return props.modelValue.includes(module) && !props.locked.includes(module);
}

function toggle(module: AppModule) {
    if (props.disabled || props.locked.includes(module)) {
        return;
    }

    const turnedOff = props.modelValue.includes(module);
    let next = turnedOff ? props.modelValue.filter((value) => value !== module) : [...props.modelValue, module];

    // Repeated until stable so it also follows chains (patients →
    // treatments → measurements).
    let changed = true;
    while (changed) {
        changed = false;
        for (const [dependent, required] of Object.entries(REQUIRES) as [AppModule, AppModule[]][]) {
            if (!next.includes(dependent)) {
                continue;
            }
            const missing = required.filter((value) => !next.includes(value));
            if (!missing.length) {
                continue;
            }
            // Switching a module off drops whatever depends on it;
            // switching one on pulls what it needs.
            next = turnedOff ? next.filter((value) => value !== dependent) : [...next, ...missing];
            changed = true;
        }
    }

    emit('update:modelValue', props.available.filter((value) => next.includes(value)));
}
</script>

<template>
    <div class="module-grid">
        <button
            v-for="module in available"
            :key="module"
            type="button"
            class="module-card"
            :class="{ 'module-card--on': isOn(module), 'module-card--disabled': disabled || locked.includes(module) }"
            :aria-pressed="modelValue.includes(module)"
            :disabled="disabled || locked.includes(module)"
            @click="toggle(module)"
        >
            <v-avatar :color="isOn(module) ? 'primary' : 'secondary'" variant="tonal" rounded="lg" size="40">
                <v-icon :icon="ICONS[module]" size="20" />
            </v-avatar>
            <span class="module-card__text">
                <span class="font-weight-bold">{{ t(`modules.items.${module}.name`) }}</span>
                <span class="text-caption text-medium-emphasis">{{ t(`modules.items.${module}.description`) }}</span>
                <span v-if="REQUIRES[module]" class="text-caption text-medium-emphasis">
                    {{ t('modules.requires', { modules: REQUIRES[module]!.map((value) => t(`modules.items.${value}.name`)).join(', ') }) }}
                </span>
                <span v-if="locked.includes(module)" class="text-caption text-warning">
                    <v-icon icon="mdi-lock-outline" size="14" /> {{ t('modules.lockedGlobally') }}
                </span>
            </span>
            <v-icon :icon="isOn(module) ? 'mdi-toggle-switch' : 'mdi-toggle-switch-off-outline'" :color="isOn(module) ? 'primary' : undefined" size="30" />
        </button>
    </div>
</template>

<style scoped>
.module-grid {
    display: grid;
    gap: 12px;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
}

.module-card {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 16px;
    border-radius: 14px;
    border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 1.5));
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    text-align: start;
    cursor: pointer;
    transition: border-color 0.15s, background-color 0.15s;
}

.module-card:hover:not(:disabled),
.module-card:focus-visible {
    border-color: rgb(var(--v-theme-primary));
    outline: none;
}

.module-card--on {
    border-color: rgba(var(--v-theme-primary), 0.55);
    background: rgba(var(--v-theme-primary), 0.05);
}

.module-card--disabled {
    cursor: default;
    opacity: 0.7;
}

.module-card__text {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    line-height: 1.35;
}
</style>
