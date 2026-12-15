<script setup>
defineOptions({ inheritAttrs: false });

import { ref, useId, watch } from 'vue';
import AppIcon from './AppIcon.vue';
import AppTooltip from './AppTooltip.vue';

const model = defineModel({ type: [String, Number], default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, default: '' },
    icon: { type: String, default: 'payments' },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
    hideLabel: { type: Boolean, default: false },
    tooltip: { type: String, default: null },
    min: { type: Number, default: null },
    max: { type: Number, default: null },
    step: { type: Number, default: 1000 },
    allowDecimal: { type: Boolean, default: true },
    maxDecimals: { type: Number, default: 2 },
});

const generatedId = useId();
const inputId = props.id || generatedId;
const focused = ref(false);
const displayValue = ref('');

function normalizeMinus(value) {
    return value.replace(/^[\u2212\u2013\u2014]/, '-');
}

function formatCurrency(val, preserveNegative = false) {
    if (val === null || val === undefined || val === '') return '';

    let str = normalizeMinus(String(val).trim());

    // Number primitive dari JS native (mis. backend kirim 100000.5) → "100000.5".
    // Titik di sini = desimal JS, bukan ribuan. Normalisasi: kalau Number, kita
    // eksplisit tentukan format — integer tanpa desimal suffix, desimal dengan
    // koma (preserve digit count as-is, truncate ke maxDecimals kalau overflow).
    if (typeof val === 'number' && Number.isFinite(val)) {
        if (props.allowDecimal && !Number.isInteger(val)) {
            // Preserve digit count original (jangan pad ke maxDecimals). Pakai
            // String(val) untuk dapat representasi natural — mis. 100000.5 →
            // "100000.5", bukan "100000.50".
            str = String(val).replace('.', ',');
        } else {
            str = String(Math.trunc(val));
        }
    }

    const isNegative = str.startsWith('-');
    if (isNegative) str = str.slice(1);

    // id-ID invariant: koma = desimal, titik = ribuan. Pisah via koma pertama.
    const firstComma = str.indexOf(',');
    let intPartRaw;
    let decPartRaw;

    if (firstComma >= 0) {
        intPartRaw = str.substring(0, firstComma);
        decPartRaw = str.substring(firstComma + 1);
    } else {
        intPartRaw = str;
        decPartRaw = '';
    }

    // Bersihkan: intPart — hanya digit (titik ribuan auto-strip).
    const intDigits = intPartRaw.replace(/\D/g, '');
    // Bersihkan: decPart — hanya digit (koma tambahan diabaikan — user error).
    const decDigits = decPartRaw.replace(/\D/g, '');

    if (intDigits === '' && decDigits === '') return preserveNegative && isNegative ? '-' : '';

    const formattedInt = intDigits
        ? Number(intDigits).toLocaleString('id-ID')
        : '0';

    if (props.allowDecimal && decDigits !== '') {
        const slicedDec = decDigits.slice(0, props.maxDecimals);
        return `${isNegative ? '-' : ''}${formattedInt},${slicedDec}`;
    }

    return `${isNegative ? '-' : ''}${formattedInt}`;
}

function parseToNumber(val) {
    if (val === null || val === undefined || val === '') return null;
    let str = normalizeMinus(String(val).trim());
    const isNegative = str.startsWith('-');
    if (isNegative) str = str.slice(1);

    // id-ID invariant: koma = desimal, titik = ribuan. Pisah via koma pertama.
    const firstComma = str.indexOf(',');
    let intRaw;
    let decRaw;

    if (firstComma >= 0) {
        intRaw = str.substring(0, firstComma);
        decRaw = str.substring(firstComma + 1);
    } else {
        intRaw = str;
        decRaw = '';
    }

    // Strip semua non-digit. Titik ribuan di intRaw otomatis hilang.
    const intDigits = intRaw.replace(/\D/g, '');
    const decDigits = decRaw.replace(/\D/g, '');

    if (intDigits === '' && decDigits === '') return null;

    const intNum = intDigits === '' ? 0 : parseInt(intDigits, 10);
    if (decDigits === '') return isNegative ? -intNum : intNum;

    // Truncate ke maxDecimals, preserve nilai desimal via integer division.
    const slicedDec = decDigits.slice(0, props.maxDecimals);
    if (slicedDec === '') return isNegative ? -intNum : intNum;

    const fractionValue = parseInt(slicedDec, 10);
    const divisor = Math.pow(10, slicedDec.length);

    const number = intNum + fractionValue / divisor;
    return isNegative ? -number : number;
}

watch(model, (newVal) => {
    const currentNum = parseToNumber(displayValue.value);
    const modelNum = typeof newVal === 'number' ? newVal : parseToNumber(newVal);

    if (!focused.value || currentNum !== modelNum) {
        displayValue.value = formatCurrency(newVal);
    }
}, { immediate: true });

function onInput(event) {
    let raw = normalizeMinus(event.target.value);

    if (raw === '') {
        displayValue.value = '';
        model.value = '';
        return;
    }

    if (raw.trim() === '-') {
        displayValue.value = '-';
        model.value = '';
        return;
    }

    const isTypingDecimal = props.allowDecimal && (raw.endsWith(',') || raw.endsWith('.'));
    const isNegative = raw.trimStart().startsWith('-');

    let formatted = formatCurrency(raw, true);

    if (isTypingDecimal && !formatted.includes(',')) {
        formatted = formatted || (isNegative ? '-' : '');
        formatted += ',';
    }

    if (isNegative && formatted && !formatted.startsWith('-')) {
        formatted = `-${formatted}`;
    }

    displayValue.value = formatted;
    const num = parseToNumber(formatted);
    model.value = num ?? '';
}

function onFocus(event) {
    focused.value = true;
    if (!displayValue.value || displayValue.value === '0') {
        event.target.select();
    }
}

function onBlur() {
    focused.value = false;
    const num = parseToNumber(displayValue.value);

    if (num === null) {
        model.value = '';
        displayValue.value = '';
        return;
    }

    let finalNum = num;
    const typedNegative = displayValue.value.trim().startsWith('-') && finalNum < 0;
    const preservesNegative = typedNegative && (props.min === null || props.min >= 0);
    if (props.min !== null && finalNum < props.min && !preservesNegative) finalNum = props.min;
    if (props.max !== null && finalNum > props.max) finalNum = props.max;

    model.value = finalNum;
    displayValue.value = formatCurrency(finalNum);
}

watch(model, () => {
    if (focused.value) return;
    const number = parseToNumber(model.value);
    if (number !== null && props.min !== null && number < props.min) model.value = props.min;
});
</script>

<template>
    <div class="space-y-2">
        <div v-if="label && !hideLabel" class="ml-1 flex items-center gap-1.5">
            <label :for="inputId" class="block text-sm font-medium text-primary">{{ label }}</label>
            <AppTooltip v-if="tooltip" :id="`${inputId}-tooltip`" :text="tooltip" />
        </div>
        <label v-else-if="label" :for="inputId" class="sr-only">{{ label }}</label>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-lg text-outline" />
            <input
                :id="inputId"
                :value="displayValue"
                inputmode="decimal"
                :aria-label="label || placeholder || undefined"
                :aria-invalid="Boolean(error)"
                :aria-describedby="[
                    error && `${inputId}-error`,
                    tooltip && `${inputId}-tooltip`
                ].filter(Boolean).join(' ') || undefined"
                :readonly="readonly"
                :placeholder="readonly ? undefined : placeholder"
                class="h-10 w-full truncate rounded-lg border bg-surface-container-lowest px-3 pl-10 text-[13px] text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant"
                :class="error ? 'border-error' : 'border-outline-variant'"
                v-bind="$attrs"
                @input="onInput"
                @focus="onFocus"
                @blur="onBlur"
            >
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
