<script setup lang="ts">
withDefaults(
    defineProps<{
        id: string;
        label: string;
        name?: string;
        type?: string;
        autocomplete?: string;
        required?: boolean;
        error?: string;
        hint?: string;
    }>(),
    { type: 'text', required: true }
);

const model = defineModel<string>({ required: true });
</script>

<template>
    <div>
        <label :for="id" class="mb-1.5 block text-sm font-semibold">{{
            label
        }}</label>
        <input
            :id="id"
            v-model="model"
            :name="name ?? id"
            :type="type"
            :autocomplete="autocomplete"
            :required="required"
            :aria-invalid="error ? 'true' : undefined"
            :aria-describedby="
                error ? `${id}-error` : hint ? `${id}-hint` : undefined
            "
            class="text-field"
        />
        <p
            v-if="error"
            :id="`${id}-error`"
            role="alert"
            class="mt-1.5 text-sm text-red-700"
        >
            {{ error }}
        </p>
        <p
            v-else-if="hint"
            :id="`${id}-hint`"
            class="mt-1.5 text-sm text-slate-600"
        >
            {{ hint }}
        </p>
    </div>
</template>
