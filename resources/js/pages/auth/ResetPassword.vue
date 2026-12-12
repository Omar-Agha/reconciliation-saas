<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import FormField from '../../components/FormField.vue';
import { links, useCopy } from '../../public';

const props = defineProps<{ email: string; token: string }>();
const copy = useCopy();
const form = useForm({
    email: props.email,
    token: props.token,
    password: '',
    password_confirmation: '',
});

function submit() {
    form.post(links.resetPassword, {
        replace: true,
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <FormCard :title="copy.resetPassword" :description="copy.resetFormHelp">
        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="email"
                v-model="form.email"
                :label="copy.email"
                type="email"
                autocomplete="username"
                :error="form.errors.email"
            />
            <FormField
                id="password"
                v-model="form.password"
                :label="copy.newPassword"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                :hint="copy.passwordHint"
            />
            <FormField
                id="password_confirmation"
                v-model="form.password_confirmation"
                :label="copy.confirmPassword"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
            />
            <button
                type="submit"
                class="button button-primary w-full"
                :disabled="form.processing"
            >
                {{ form.processing ? copy.working : copy.setPassword }}
            </button>
        </form>
    </FormCard>
</template>
