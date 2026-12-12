<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import FormField from '../../components/FormField.vue';
import { links, useCopy } from '../../public';

const copy = useCopy();
const form = useForm({ email: '', password: '', remember: false });

function submit() {
    form.post(links.login, { onFinish: () => form.reset('password') });
}
</script>

<template>
    <FormCard :title="copy.login" :description="copy.loginHelp">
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
                :label="copy.password"
                type="password"
                autocomplete="current-password"
                :error="form.errors.password"
            />
            <div
                class="flex flex-wrap items-center justify-between gap-3 text-sm"
            >
                <label class="flex min-h-9 items-center gap-2">
                    <input
                        v-model="form.remember"
                        type="checkbox"
                        name="remember"
                        class="size-4 accent-brand"
                    />
                    {{ copy.rememberMe }}
                </label>
                <Link :href="links.forgotPassword" class="text-link">{{
                    copy.forgotPassword
                }}</Link>
            </div>
            <button
                type="submit"
                class="button button-primary w-full"
                :disabled="form.processing"
            >
                {{ form.processing ? copy.working : copy.login }}
            </button>
        </form>
        <p class="mt-5 text-sm text-slate-600">
            {{ copy.needAccount }}
            <Link :href="links.register" class="text-link">{{
                copy.register
            }}</Link>
        </p>
    </FormCard>
</template>
