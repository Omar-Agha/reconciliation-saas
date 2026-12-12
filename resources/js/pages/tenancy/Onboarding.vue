<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import FormCard from '../../components/FormCard.vue';
import FormField from '../../components/FormField.vue';
import { links, useCopy } from '../../public';

const copy = useCopy();
const form = useForm({ name: '' });
</script>

<template>
    <FormCard
        :title="copy.createOrganization"
        :description="copy.onboardingHelp"
    >
        <form class="space-y-4" @submit.prevent="form.post(links.onboarding)">
            <FormField
                id="name"
                v-model="form.name"
                :label="copy.organizationName"
                autocomplete="organization"
                :error="form.errors.name"
            />
            <button
                type="submit"
                class="button button-primary w-full"
                :disabled="form.processing"
            >
                {{ form.processing ? copy.working : copy.createOrganization }}
            </button>
        </form>
    </FormCard>
</template>
