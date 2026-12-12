<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import FormField from '../../components/FormField.vue';
import { links, useCopy } from '../../public';

const copy = useCopy();
const form = useForm({ email: '' });
</script>

<template>
    <FormCard :title="copy.resetPassword" :description="copy.resetLinkHelp">
        <form
            class="space-y-4"
            @submit.prevent="form.post(links.forgotPassword)"
        >
            <FormField
                id="email"
                v-model="form.email"
                :label="copy.email"
                type="email"
                autocomplete="username"
                :error="form.errors.email"
            />
            <button
                type="submit"
                class="button button-primary w-full"
                :disabled="form.processing"
            >
                {{ form.processing ? copy.working : copy.sendResetLink }}
            </button>
        </form>
        <p class="mt-5 text-sm">
            <Link :href="links.login" class="text-link">{{
                copy.backToLogin
            }}</Link>
        </p>
    </FormCard>
</template>
