<script setup>
import { router } from '@inertiajs/vue3';
import AppBadge from './AppBadge.vue';
import AppButton from './AppButton.vue';
import { useMoney } from '../composables/useMoney';

const props = defineProps({
    loan: { type: Object, required: true },
    stageLabel: { type: String, required: true },
    actions: { type: Array, default: () => [] },
});

defineEmits(['action']);

const { money } = useMoney();

function openDetail(event) {
    if (event?.target?.closest?.('a, button, input, select, textarea, [data-row-click-ignore]')) return;
    router.visit(`/lending/loans/${props.loan.row_id}`);
}
</script>

<template>
    <article
        draggable="true"
        class="cursor-grab rounded-xl border border-outline-variant bg-surface-container-lowest p-4 transition hover:border-primary"
        tabindex="0"
        role="link"
        @click="openDetail"
        @keydown.enter.prevent="openDetail"
        @keydown.space.prevent="openDetail"
    >
        <div class="flex items-start justify-between gap-2">
            <div>
                <p class="font-medium text-primary">{{ loan.loan_number || `#${loan.row_id}` }}</p>
                <p class="text-xs text-on-surface-variant">{{ loan.group_name }}</p>
            </div>
            <AppBadge tone="neutral">{{ stageLabel }}</AppBadge>
        </div>

        <p class="mt-2 text-sm font-medium tabular-nums text-primary">
            {{ money(loan.principal_amount || loan.proposed_amount || 0) }}
        </p>
        <p class="text-xs text-on-surface-variant">{{ (loan.beneficiaries ?? []).length }} pemanfaat</p>

        <div v-if="actions.length" class="mt-3 flex flex-wrap items-center gap-2">
            <AppButton
                v-for="action in actions"
                :key="action.key"
                variant="secondary"
                size="compact"
                @click="$emit('action', action.key)"
            >
                {{ action.label }}
            </AppButton>
        </div>
    </article>
</template>
