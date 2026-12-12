<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { links, useCopy, type SharedPageProps } from '../public';

const page = usePage<SharedPageProps>();
const user = computed(() => page.props.auth.user);
const logout = useForm({});
const copy = useCopy();
</script>

<template>
    <a
        class="sr-only focus:not-sr-only focus:absolute focus:inset-s-4 focus:top-2 focus:z-10 focus:bg-white focus:px-4 focus:py-2"
        href="#content"
    >
        {{ copy.skipToContent }}
    </a>
    <header class="border-b border-slate-200 bg-white">
        <nav
            class="mx-auto flex min-h-16 max-w-6xl flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-3 sm:px-8"
            :aria-label="copy.navigation"
        >
            <Link
                :href="links.home"
                class="rounded-sm text-base font-semibold leading-tight tracking-tight sm:text-lg"
            >
                {{ copy.productName }}
            </Link>
            <div
                v-if="user"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm font-medium sm:gap-x-5"
            >
                <a
                    v-if="user.verified"
                    :href="links.workspace"
                    class="rounded-sm hover:text-brand"
                    >{{ copy.workspace }}</a
                >
                <a
                    v-if="user.canAccessPlatform"
                    :href="links.platform"
                    class="rounded-sm hover:text-brand"
                    >{{ copy.platform }}</a
                >
                <Link
                    :href="links.account"
                    class="rounded-sm hover:text-brand"
                    :aria-current="
                        page.url === links.account ? 'page' : undefined
                    "
                    >{{ copy.account }}</Link
                >
                <form @submit.prevent="logout.post(links.logout)">
                    <button
                        class="button button-secondary"
                        type="submit"
                        :disabled="logout.processing"
                    >
                        {{ copy.logout }}
                    </button>
                </form>
            </div>
            <div v-else class="flex items-center gap-3 sm:gap-5">
                <Link
                    :href="links.login"
                    class="rounded-sm text-sm font-semibold hover:text-brand"
                    >{{ copy.login }}</Link
                >
                <Link :href="links.register" class="button button-primary">{{
                    copy.register
                }}</Link>
            </div>
        </nav>
    </header>
    <main id="content" tabindex="-1" class="mx-auto max-w-6xl px-4 sm:px-8">
        <p
            v-if="page.props.status"
            role="status"
            class="mx-auto mt-6 max-w-2xl rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-brand-dark"
        >
            {{ page.props.status }}
        </p>
        <slot />
    </main>
</template>
