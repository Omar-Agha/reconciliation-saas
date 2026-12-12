<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import FormField from '../../components/FormField.vue';
import PublicLayout from '../../components/PublicLayout.vue';
import { links, useCopy, type SharedPageProps } from '../../public';

const user = usePage<SharedPageProps>().props.auth.user;
const copy = useCopy();
const profile = useForm({
    name: user?.name ?? '',
    email: user?.email ?? '',
    current_password: '',
});
const password = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

function saveProfile() {
    profile.patch(links.account, {
        onFinish: () => profile.reset('current_password'),
    });
}

function changePassword() {
    password.put(links.changePassword, { onFinish: () => password.reset() });
}
</script>

<template>
    <Head :title="copy.account" />
    <PublicLayout>
        <div class="mx-auto max-w-2xl space-y-6 py-10 sm:py-14">
            <div>
                <h1 class="text-3xl font-bold tracking-tight">
                    {{ copy.account }}
                </h1>
                <p class="mt-2 text-sm text-slate-600">
                    {{ copy.accountHelp }}
                </p>
            </div>
            <section class="form-card" aria-labelledby="profile-details">
                <h2 id="profile-details" class="text-lg font-semibold">
                    {{ copy.profileDetails }}
                </h2>
                <form class="mt-4 space-y-4" @submit.prevent="saveProfile">
                    <FormField
                        id="name"
                        v-model="profile.name"
                        :label="copy.name"
                        autocomplete="name"
                        :error="profile.errors.name"
                    />
                    <FormField
                        id="email"
                        v-model="profile.email"
                        :label="copy.email"
                        type="email"
                        autocomplete="email"
                        :error="profile.errors.email"
                    />
                    <FormField
                        id="email-current-password"
                        v-model="profile.current_password"
                        name="current_password"
                        :label="copy.currentPassword"
                        type="password"
                        autocomplete="current-password"
                        :required="false"
                        :error="profile.errors.current_password"
                        :hint="copy.emailChangeHelp"
                    />
                    <button
                        type="submit"
                        class="button button-primary"
                        :disabled="profile.processing"
                    >
                        {{ copy.saveProfile }}
                    </button>
                </form>
            </section>
            <section class="form-card" aria-labelledby="password-details">
                <h2 id="password-details" class="text-lg font-semibold">
                    {{ copy.changePassword }}
                </h2>
                <p class="mt-1 text-sm text-slate-600">
                    {{ copy.changePasswordHelp }}
                </p>
                <form class="mt-4 space-y-4" @submit.prevent="changePassword">
                    <FormField
                        id="current_password"
                        v-model="password.current_password"
                        :label="copy.currentPassword"
                        type="password"
                        autocomplete="current-password"
                        :error="password.errors.current_password"
                    />
                    <FormField
                        id="password"
                        v-model="password.password"
                        :label="copy.newPassword"
                        type="password"
                        autocomplete="new-password"
                        :error="password.errors.password"
                        :hint="copy.passwordHint"
                    />
                    <FormField
                        id="password_confirmation"
                        v-model="password.password_confirmation"
                        :label="copy.confirmPassword"
                        type="password"
                        autocomplete="new-password"
                        :error="password.errors.password_confirmation"
                    />
                    <button
                        type="submit"
                        class="button button-primary"
                        :disabled="password.processing"
                    >
                        {{ copy.changePassword }}
                    </button>
                </form>
            </section>
        </div>
    </PublicLayout>
</template>
