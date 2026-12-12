<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import { links, useCopy, type SharedPageProps } from '../../public';

const page = usePage<SharedPageProps>();
const copy = useCopy();
const form = useForm({});
</script>

<template>
    <FormCard :title="copy.verifyEmail">
        <p class="text-sm leading-6 text-slate-600">
            {{ copy.verificationInstructions }}
            <bdi class="font-semibold text-ink">{{
                page.props.auth.user?.email
            }}</bdi>
            {{ copy.verificationNext }}
        </p>
        <form
            class="mt-5"
            @submit.prevent="form.post(links.resendVerification)"
        >
            <button
                type="submit"
                class="button button-primary"
                :disabled="form.processing"
            >
                {{ form.processing ? copy.working : copy.resendVerification }}
            </button>
        </form>
        <p class="mt-5 text-sm">
            <Link :href="links.account" class="text-link">{{
                copy.changeEmail
            }}</Link>
        </p>
    </FormCard>
</template>
