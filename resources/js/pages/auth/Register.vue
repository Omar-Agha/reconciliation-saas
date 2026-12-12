<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import FormField from '../../components/FormField.vue';
import { links, useCopy } from '../../public';

const copy = useCopy();
const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

function submit() {
    form.post(links.register, {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <FormCard :title="copy.register" :description="copy.registerHelp">
        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="name"
                v-model="form.name"
                :label="copy.name"
                autocomplete="name"
                :error="form.errors.name"
            />
            <FormField
                id="email"
                v-model="form.email"
                :label="copy.email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
            />
            <FormField
                id="password"
                v-model="form.password"
                :label="copy.password"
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
                {{ form.processing ? copy.working : copy.register }}
            </button>
        </form>
        <p class="mt-5 text-sm text-slate-600">
            {{ copy.haveAccount }}
            <Link :href="links.login" class="text-link">{{ copy.login }}</Link>
        </p>
    </FormCard>
</template>
