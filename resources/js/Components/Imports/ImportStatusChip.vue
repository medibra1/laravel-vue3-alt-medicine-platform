<script setup lang="ts">
import { IMPORT_STATUS_COLORS, type ImportStatus } from './types';

defineProps<{ status: ImportStatus }>();
</script>

<template>
    <v-chip size="small" variant="tonal" :color="IMPORT_STATUS_COLORS[status]">{{ $t(`imports.status.${status}`) }}</v-chip>
</template>
