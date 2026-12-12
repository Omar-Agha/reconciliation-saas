<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import PublicLayout from './PublicLayout.vue';

defineProps<{ title: string; description?: string }>();
</script>

<template>
    <Head :title="title" />
    <PublicLayout>
        <div class="mx-auto max-w-md py-10 sm:py-16">
            <section class="form-card" aria-labelledby="page-title">
                <h1 id="page-title" class="text-2xl font-bold tracking-tight">
                    {{ title }}
                </h1>
                <p
                    v-if="description"
                    class="mt-2 text-sm leading-6 text-slate-600"
                >
                    {{ description }}
                </p>
                <div class="mt-6">
                    <slot />
                </div>
            </section>
        </div>
    </PublicLayout>
</template>
