<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import PublicLayout from '../components/PublicLayout.vue';
import { links, useCopy, type SharedPageProps } from '../public';

const page = usePage<SharedPageProps>();
const copy = useCopy();
</script>

<template>
    <Head :title="copy.homeTitle" />
    <PublicLayout>
        <section class="max-w-3xl py-16 sm:py-28">
            <h1
                class="max-w-[18ch] text-4xl leading-[1.14] font-bold tracking-tight sm:text-6xl"
            >
                {{ copy.homeTitle }}
            </h1>
            <p class="mt-5 max-w-xl text-lg leading-8 text-slate-600">
                {{ copy.homeDescription }}
            </p>
            <div class="mt-8">
                <a
                    v-if="page.props.auth.user?.verified"
                    :href="links.workspace"
                    class="button button-primary"
                    >{{ copy.workspace }}</a
                >
                <Link
                    v-else-if="page.props.auth.user"
                    :href="links.verifyEmail"
                    class="button button-primary"
                    >{{ copy.verifyEmail }}</Link
                >
                <Link
                    v-else
                    :href="links.register"
                    class="button button-primary"
                    >{{ copy.register }}</Link
                >
            </div>
        </section>
    </PublicLayout>
</template>
