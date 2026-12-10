<script setup lang="ts">
import { tr } from '@/lib/i18n';
import AppButton from '@/Components/App/AppButton.vue';
import AppCard from '@/Components/App/AppCard.vue';
import AppCheckbox from '@/Components/App/AppCheckbox.vue';
import AppDataTable, {
    type AppDataTableColumn,
    type AppDataTableSortEvent,
} from '@/Components/App/AppDataTable.vue';
import AppDatePicker from '@/Components/App/AppDatePicker.vue';
import AppDialog from '@/Components/App/AppDialog.vue';
import AppInputNumber from '@/Components/App/AppInputNumber.vue';
import AppInputText from '@/Components/App/AppInputText.vue';
import AppPageHeader from '@/Components/App/AppPageHeader.vue';
import AppSelect from '@/Components/App/AppSelect.vue';
import AccountModulesDialog from '@/Components/Auth/AccountModulesDialog.vue';
import type { AppModule } from '@/types';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { fromLocalDateString, toLocalDateString } from '@/utils/date';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

// Account whose module access is being edited (managers do it for the
// practitioners of their center).
const modulesAccount = ref<PractitionerAccount | null>(null);

function dateBinding(form: { hired_at: string | null }) {
    return computed<Date | null>({
        get: () => fromLocalDateString(form.hired_at),
        set: (value) => {
            form.hired_at = value ? toLocalDateString(value) : null;
        },
    });
}

interface PractitionerAccount {
    id: number;
    name: string;
    modules: AppModule[] | null;
    import_direct: boolean;
    can_manage_modules: boolean;
}

interface Center {
    id: number;
    name: string;
    code: string;
}

interface Grade {
    id: number;
    label: string;
    coefficient: number;
}

interface Practitioner {
    id: number;
    first_name: string;
    last_name: string;
    full_code: string;
    matricule: string;
    center_id: number;
    grade_id: number | null;
    level: number | null;
    hired_at: string | null;
    phone: string | null;
    address: string | null;
    email: string | null;
    user_id: number | null;
    account: PractitionerAccount | null;
    center?: { id: number; name: string };
    grade?: { id: number; label: string } | null;
}

const props = defineProps<{
    practitioners: {
        data: Practitioner[];
        current_page: number;
        per_page: number;
        total: number;
    };
    filters: { filter?: Record<string, string>; sort?: string };
    centers: Center[];
    grades: Grade[];
}>();

const search = reactive({
    search: props.filters.filter?.search ?? '',
});

const currentSort = ref(props.filters.sort ?? '-created_at');

function reload(extra: Record<string, unknown> = {}) {
    router.get(
        route('admin.practitioners.index'),
        { filter: { ...search }, sort: currentSort.value, ...extra },
        { preserveState: true, replace: true },
    );
}

function onPage(page: number) {
    reload({ page });
}

function onSort(event: AppDataTableSortEvent) {
    if (!event.sortField) {
        return;
    }

    currentSort.value =
        event.sortOrder === -1 ? `-${event.sortField}` : `${event.sortField}`;
    reload();
}

const columns: AppDataTableColumn[] = [
    { field: 'name', header: tr('ui.nom') },
    { field: 'full_code', header: tr('ui.code'), sortable: true },
    { field: 'matricule', header: tr('ui.matricule'), sortable: true },
    { field: 'center', header: tr('ui.centre') },
    { field: 'grade', header: tr('ui.grade') },
    { field: 'access', header: tr('ui.acces') },
    { field: 'phone', header: tr('ui.telephone') },
    { field: 'hired_at', header: tr('ui.embaucheLe'), sortable: true },
    { field: 'actions', header: tr('ui.actions') },
];

const isCreating = ref(false);
const editingPractitioner = ref<Practitioner | null>(null);

const createForm = useForm({
    first_name: '',
    last_name: '',
    center_id: null as number | null,
    matricule: '',
    grade_id: null as number | null,
    level: null as number | null,
    hired_at: null as string | null,
    phone: '',
    address: '',
    email: '',
    grant_access: false,
    creation_mode: 'invite' as 'direct' | 'invite',
    password: '',
    password_confirmation: '',
});
const createHiredAt = dateBinding(createForm);

// --- "grant access" email check (debounced), drives the rest of the
// create dialog once grant_access is toggled on. Mirrors what
// StorePractitionerRequest re-validates authoritatively on submit —
// this is only a live preview so the manager isn't surprised at submit.
type AccountStatus = 'idle' | 'checking' | 'new' | 'existing' | 'taken';
const accountStatus = ref<AccountStatus>('idle');
const accountPractitionerName = ref<string | null>(null);
const accountCurrentCenters = ref<string[]>([]);
let checkAccountTimeout: ReturnType<typeof setTimeout> | undefined;

function scheduleAccountCheck() {
    clearTimeout(checkAccountTimeout);

    if (!createForm.grant_access || !createForm.email) {
        accountStatus.value = 'idle';
        return;
    }

    accountStatus.value = 'checking';
    checkAccountTimeout = setTimeout(async () => {
        const response = await fetch(
            route('admin.practitioners.check-account', { email: createForm.email }),
            { headers: { Accept: 'application/json' } },
        );

        if (!response.ok) {
            accountStatus.value = 'idle';
            return;
        }

        const data = await response.json();
        accountStatus.value = data.status;
        accountPractitionerName.value = data.practitioner_name;
        accountCurrentCenters.value = data.current_centers ?? [];
    }, 400);
}

watch(() => [createForm.grant_access, createForm.email], scheduleAccountCheck);

const isJoiningExisting = computed(() => createForm.grant_access && accountStatus.value === 'existing');

// Inertia's useForm() always submits every field, even ones hidden
// behind v-if — masking these fields visually was not enough,
// StorePractitionerRequest's 'prohibited' rule on matricule/
// creation_mode/etc. rejected the leftover values from whatever was
// last typed, and the resulting redirect-back looked like a false
// success (302 to the same index URL as a real create) rather than a
// visible error. Clearing them here keeps what's actually submitted in
// sync with what's actually shown.
watch(isJoiningExisting, (joining) => {
    if (!joining) {
        return;
    }

    createForm.first_name = '';
    createForm.last_name = '';
    createForm.matricule = '';
    createForm.grade_id = null;
    createForm.level = null;
    createForm.hired_at = null;
    createForm.phone = '';
    createForm.address = '';
    createForm.creation_mode = 'invite';
    createForm.password = '';
    createForm.password_confirmation = '';
});

// AppDialog's underlying v-dialog keeps its content mounted between
// opens (no real unmount) — createForm.reset() alone can leave Vuetify
// fields (in particular AppCheckbox's v-checkbox) visually out of sync
// with the reset state on a second open. Bumped on every openCreate()
// to force a real remount, same fix already used for
// TreatmentWizardDialog (see CLAUDE.md).
const createDialogKey = ref(0);

// Auto-suggested next matricule for the target center — the field
// stays editable, this only pre-fills it (see PractitionerCodeGenerator
// ::suggestNextMatricule()). Never applies when auto-joining an
// existing practitioner to this center — no new Practitioner row is
// created there, so a matricule is meaningless (and StorePractitionerRequest
// rejects it outright — see the isJoiningExisting watch above).
// center_id is omitted from the query for a manager (no center select
// to read it from) — the endpoint already falls back to
// managedCenterId() server-side for a non-super_admin, see
// PractitionerController::nextMatricule().
async function suggestMatricule(centerId?: number | null) {
    if (createForm.matricule || isJoiningExisting.value) {
        return;
    }

    if (props.centers.length && !centerId) {
        return;
    }

    const response = await fetch(
        route('admin.practitioners.next-matricule', centerId ? { center_id: centerId } : {}),
        { headers: { Accept: 'application/json' } },
    );

    if (response.ok) {
        const data = await response.json();
        createForm.matricule = data.matricule;
    }
}

function openCreate() {
    createForm.reset();
    accountStatus.value = 'idle';
    createDialogKey.value++;
    isCreating.value = true;

    // A super_admin picks the center from a select (triggers the watch
    // below once they do). A manager never sees that select at all —
    // their center is forced server-side — so createForm.center_id
    // stays null forever and the watch alone would never fire, leaving
    // matricule empty and 'required' silently failing validation (a 302
    // redirect-back that looks identical to a real success, no visible
    // error, found via manual testing after this feature shipped).
    // Suggest it directly for a manager instead of waiting on a
    // center_id change that will never happen.
    if (!props.centers.length) {
        suggestMatricule();
    }
}

watch(() => createForm.center_id, (centerId) => suggestMatricule(centerId));

function submitCreate() {
    createForm.post(route('admin.practitioners.store'), {
        onSuccess: () => {
            isCreating.value = false;
            // Inertia recalibrates form.reset()'s target onto whatever
            // was just successfully submitted (unless defaults() is
            // called during onSuccess) — without this, reopening the
            // dialog for a second practitioner would start pre-filled
            // with the previous one's data instead of blank fields.
            // Calling reset() here (before Inertia's own post-success
            // setDefaults() runs) captures a blank state as the new
            // baseline instead.
            createForm.reset();
        },
    });
}

const editForm = useForm({
    first_name: '',
    last_name: '',
    matricule: '',
    grade_id: null as number | null,
    level: null as number | null,
    hired_at: null as string | null,
    phone: '',
    address: '',
    email: '',
});
const editHiredAt = dateBinding(editForm);

function openEdit(practitioner: Practitioner) {
    editingPractitioner.value = practitioner;
    editForm.reset();
    editForm.first_name = practitioner.first_name;
    editForm.last_name = practitioner.last_name;
    editForm.matricule = practitioner.matricule;
    editForm.grade_id = practitioner.grade_id;
    editForm.level = practitioner.level;
    editForm.hired_at = practitioner.hired_at;
    editForm.phone = practitioner.phone ?? '';
    editForm.address = practitioner.address ?? '';
    editForm.email = practitioner.email ?? '';
}

function submitEdit() {
    if (!editingPractitioner.value) {
        return;
    }

    editForm.put(
        route('admin.practitioners.update', editingPractitioner.value.id),
        { onSuccess: () => (editingPractitioner.value = null) },
    );
}

function destroy(practitioner: Practitioner) {
    if (!confirm(tr('misc.confirmDeleteNamed', { name: `${practitioner.first_name} ${practitioner.last_name} (${practitioner.full_code})` }))) {
        return;
    }

    router.delete(route('admin.practitioners.destroy', practitioner.id));
}
</script>

<template>
    <Head :title="$t('ui.praticiens')" />

    <AuthenticatedLayout>
        <AppPageHeader :title="$t('ui.praticiens')" :breadcrumbs="[{ label: $t('shell.nav.dashboard'), href: route('dashboard') }, { label: $t('ui.praticiens') }]">
            <template #actions>
                <AppButton :label="$t('ui.nouveauPraticien')" icon="mdi-plus" @click="openCreate" />
            </template>
        </AppPageHeader>

        <div class="d-flex flex-column ga-4">
            <AppCard variant="elevated" elevation="1">
                <v-card-text class="d-flex flex-wrap align-end ga-3">
                    <AppInputText
                        id="filter-search"
                        v-model="search.search"
                        :label="$t('ui.rechercherNomCodeMatricule')"
                        prepend-inner-icon="mdi-magnify"
                        @keyup.enter="reload()"
                    />
                    <AppButton :label="$t('ui.filtrer')" severity="secondary" @click="reload()" />
                </v-card-text>
            </AppCard>

            <AppCard variant="elevated" elevation="1">
                <AppDataTable
                    :value="practitioners.data"
                    :columns="columns"
                    :rows="practitioners.per_page"
                    :total-records="practitioners.total"
                    :page="practitioners.current_page"
                    @page="onPage"
                    @sort="onSort"
                >
                    <template #column-name="{ item }">{{ item.first_name }} {{ item.last_name }}</template>
                    <template #column-center="{ item }">{{ item.center?.name }}</template>
                    <template #column-grade="{ item }">{{ item.grade?.label ?? '—' }}</template>
                    <template #column-access="{ item }">
                        <v-chip size="small" :color="item.user_id ? 'success' : undefined" variant="tonal">
                            {{ item.user_id ? $t('misc.withAccess') : $t('misc.withoutAccess') }}
                        </v-chip>
                    </template>
                    <template #actions="{ item }">
                        <div class="d-flex ga-2">
                            <AppButton
                                v-if="item.account?.can_manage_modules"
                                :label="$t('users.manageModules')"
                                icon="mdi-view-grid-plus-outline"
                                severity="secondary"
                                size="small"
                                @click="modulesAccount = item.account"
                            />
                            <AppButton
                                :label="$t('ui.modifier')"
                                severity="secondary"
                                size="small"
                                @click="openEdit(item)"
                            />
                            <AppButton
                                :label="$t('ui.supprimer')"
                                severity="danger"
                                size="small"
                                @click="destroy(item)"
                            />
                        </div>
                    </template>
                </AppDataTable>
            </AppCard>
        </div>

        <AccountModulesDialog :account="modulesAccount" :available="$page.props.auth.modules" @close="modulesAccount = null" />

        <AppDialog :key="createDialogKey" v-model:visible="isCreating" :header="$t('ui.nouveauPraticien')">
            <form class="d-flex flex-column ga-4" @submit.prevent="submitCreate">
                <AppCheckbox
                    v-model="createForm.grant_access"
                    :label="$t('ui.donnerUnAccesALApplication')"
                />

                <template v-if="createForm.grant_access">
                    <AppInputText
                        v-model="createForm.email"
                        :label="$t('ui.email')"
                        type="email"
                        :error="createForm.errors.email"
                    />

                    <v-alert v-if="accountStatus === 'checking'" type="info" variant="tonal" density="compact">
                        {{ $t('ui.verification') }}
                    </v-alert>

                    <v-alert v-else-if="accountStatus === 'existing'" type="info" variant="tonal" density="compact">
                        {{ $t('misc.joinExisting', { name: accountPractitionerName, centers: accountCurrentCenters.join(', ') }) }}
                    </v-alert>

                    <v-alert v-else-if="accountStatus === 'taken'" type="error" variant="tonal" density="compact">
                        {{ $t('ui.cetEmailEstDejaUtilisePar') }}
                    </v-alert>
                </template>

                <template v-if="!isJoiningExisting">
                    <AppInputText v-model="createForm.first_name" :label="$t('ui.prenom')" :error="createForm.errors.first_name" />
                    <AppInputText v-model="createForm.last_name" :label="$t('ui.nom')" :error="createForm.errors.last_name" />

                    <AppSelect
                        v-if="centers.length"
                        v-model="createForm.center_id"
                        :options="centers"
                        option-label="name"
                        option-value="id"
                        :label="$t('ui.centre')"
                        :placeholder="$t('ui.choisirUnCentre')"
                        :error="createForm.errors.center_id"
                    />

                    <AppInputText
                        v-model="createForm.matricule"
                        :label="$t('ui.matricule3ChiffresSuggereAutomatiquement')"
                        :maxlength="3"
                        :error="createForm.errors.matricule"
                    />

                    <AppSelect
                        v-model="createForm.grade_id"
                        :options="grades"
                        option-label="label"
                        option-value="id"
                        :label="$t('ui.grade')"
                        show-clear
                        :placeholder="$t('ui.aucun')"
                    />

                    <AppInputNumber v-model="createForm.level" :label="$t('ui.niveau')" :min="0" />

                    <AppDatePicker v-model="createHiredAt" :label="$t('ui.dateDEmbauche')" />

                    <AppInputText v-model="createForm.phone" :label="$t('ui.telephone')" :error="createForm.errors.phone" />
                    <AppInputText v-model="createForm.address" :label="$t('ui.adresse')" :error="createForm.errors.address" />
                </template>

                <template v-else>
                    <!-- Auto-join: center comes from context (the manager's
                         active center), no new Practitioner fields needed. -->
                    <AppSelect
                        v-if="centers.length"
                        v-model="createForm.center_id"
                        :options="centers"
                        option-label="name"
                        option-value="id"
                        :label="$t('ui.centre')"
                        :placeholder="$t('ui.choisirUnCentre')"
                        :error="createForm.errors.center_id"
                    />
                </template>

                <template v-if="createForm.grant_access && !isJoiningExisting && accountStatus !== 'taken'">
                    <AppSelect
                        v-model="createForm.creation_mode"
                        :options="[
                            { value: 'invite', label: $t('users.modeInvite') },
                            { value: 'direct', label: $t('users.modeDirect') },
                        ]"
                        option-label="label"
                        option-value="value"
                        :label="$t('ui.modeDeCreationDuCompte')"
                    />

                    <template v-if="createForm.creation_mode === 'direct'">
                        <AppInputText
                            v-model="createForm.password"
                            :label="$t('ui.motDePasse')"
                            type="password"
                            :error="createForm.errors.password"
                        />
                        <AppInputText
                            v-model="createForm.password_confirmation"
                            :label="$t('ui.confirmerLeMotDePasse')"
                            type="password"
                        />
                    </template>
                </template>

                <div class="d-flex justify-end ga-2">
                    <AppButton
                        type="button"
                        :label="$t('ui.annuler')"
                        severity="secondary"
                        @click="isCreating = false"
                    />
                    <AppButton
                        type="submit"
                        :label="$t('ui.creer')"
                        :loading="createForm.processing"
                        :disabled="accountStatus === 'taken'"
                    />
                </div>
            </form>
        </AppDialog>

        <AppDialog
            :visible="editingPractitioner !== null"
            :header="$t('ui.modifierLePraticien')"
            @update:visible="editingPractitioner = null"
        >
            <form class="d-flex flex-column ga-4" @submit.prevent="submitEdit">
                <AppInputText v-model="editForm.first_name" :label="$t('ui.prenom')" :error="editForm.errors.first_name" />
                <AppInputText v-model="editForm.last_name" :label="$t('ui.nom')" :error="editForm.errors.last_name" />

                <AppInputText
                    v-model="editForm.matricule"
                    :label="$t('ui.matricule3Chiffres')"
                    :maxlength="3"
                    :error="editForm.errors.matricule"
                />

                <AppSelect
                    v-model="editForm.grade_id"
                    :options="grades"
                    option-label="label"
                    option-value="id"
                    :label="$t('ui.grade')"
                    show-clear
                    :placeholder="$t('ui.aucun')"
                />

                <AppInputNumber v-model="editForm.level" :label="$t('ui.niveau')" :min="0" />

                <AppDatePicker v-model="editHiredAt" :label="$t('ui.dateDEmbauche')" />

                <AppInputText v-model="editForm.phone" :label="$t('ui.telephone')" :error="editForm.errors.phone" />
                <AppInputText v-model="editForm.address" :label="$t('ui.adresse')" :error="editForm.errors.address" />
                <AppInputText v-model="editForm.email" :label="$t('ui.email')" :error="editForm.errors.email" />

                <div class="d-flex justify-end ga-2">
                    <AppButton
                        type="button"
                        :label="$t('ui.annuler')"
                        severity="secondary"
                        @click="editingPractitioner = null"
                    />
                    <AppButton type="submit" :label="$t('ui.enregistrer')" :loading="editForm.processing" />
                </div>
            </form>
        </AppDialog>
    </AuthenticatedLayout>
</template>
