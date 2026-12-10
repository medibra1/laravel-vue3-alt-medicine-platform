<script setup lang="ts">
import AppButton from '@/Components/App/AppButton.vue';
import AppCheckbox from '@/Components/App/AppCheckbox.vue';
import AppDialog from '@/Components/App/AppDialog.vue';
import AppModulePicker from '@/Components/App/AppModulePicker.vue';
import type { AppModule } from '@/types';
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { useI18n } from 'vue-i18n';

/**
 * A manager setting what one practitioner can do on the center being
 * worked on: which modules (null = every module of that center), and
 * whether their bulk imports go in without approval. The practitioner's
 * other centers are not affected.
 */
const props = defineProps<{
    account: { id: number; name: string; modules: AppModule[] | null; import_direct?: boolean } | null;
    /** Modules that can be granted at all: the ones the center has. */
    available: AppModule[];
}>();

const emit = defineEmits<{ close: [] }>();

const { t } = useI18n();
const form = useForm({ modules: null as AppModule[] | null, import_direct: false });

watch(
    () => props.account,
    (account) => {
        form.clearErrors();
        form.modules = account?.modules ? [...account.modules] : null;
        form.import_direct = account?.import_direct ?? false;
    },
    { immediate: true },
);

function submit() {
    if (!props.account) {
        return;
    }

    form.put(route('admin.users.center-modules.update', props.account.id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <AppDialog
        :visible="account !== null"
        :header="account ? t('users.accessFor', { name: account.name }) : ''"
        max-width="640px"
        @update:visible="emit('close')"
    >
        <form class="d-flex flex-column ga-4" @submit.prevent="submit">
            <div>
                <AppCheckbox
                    :model-value="form.modules !== null"
                    :label="t('users.restrict')"
                    @update:model-value="form.modules = $event ? [...available] : null"
                />
                <p class="text-caption text-medium-emphasis mb-3">{{ t('users.restrictCenterHint') }}</p>
                <AppModulePicker v-if="form.modules !== null" v-model="form.modules" :available="available" />
            </div>

            <v-divider v-if="available.includes('imports')" />

            <div v-if="available.includes('imports')">
                <AppCheckbox v-model="form.import_direct" :label="t('users.importDirect')" />
                <p class="text-caption text-medium-emphasis mb-0">{{ t('users.importDirectHint') }}</p>
            </div>

            <div class="d-flex justify-end ga-2">
                <AppButton type="button" :label="t('common.cancel')" severity="secondary" @click="emit('close')" />
                <AppButton type="submit" :label="t('common.save')" :loading="form.processing" />
            </div>
        </form>
    </AppDialog>
</template>
