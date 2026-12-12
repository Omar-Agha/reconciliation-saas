<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import FormCard from '../../components/FormCard.vue';
import { links, useCopy } from '../../public';

const props = defineProps<{
    invitation: {
        id: string;
        organization: string;
        role: 'owner' | 'admin' | 'analyst' | 'viewer';
    } | null;
}>();
const copy = useCopy();
const opening = ref(false);
const form = useForm({ invitation_id: props.invitation?.id });

onMounted(() => {
    if (props.invitation) {
        return;
    }

    const token = window.location.hash.slice(1);
    window.history.replaceState(
        window.history.state,
        '',
        `${window.location.pathname}${window.location.search}`
    );

    if (!/^[a-f0-9]{64}$/.test(token)) {
        return;
    }

    opening.value = true;
    router.post(
        links.invitationCapture,
        { token },
        {
            replace: true,
            onFinish: () => {
                opening.value = false;
            },
        }
    );
});
</script>

<template>
    <FormCard :title="copy.openInvitation">
        <template v-if="invitation">
            <p class="text-sm leading-6 text-slate-600">
                {{ copy.invitationHelp }}
                <bdi class="font-semibold text-ink">{{
                    invitation.organization
                }}</bdi>.
            </p>
            <dl class="mt-3 flex flex-wrap gap-x-3 text-sm">
                <dt class="text-slate-600">{{ copy.invitationRole }}</dt>
                <dd class="font-medium">{{ copy.roles[invitation.role] }}</dd>
            </dl>
            <form
                class="mt-5"
                @submit.prevent="form.post(links.invitationAccept)"
            >
                <button
                    type="submit"
                    class="button button-primary"
                    :disabled="form.processing"
                >
                    {{ form.processing ? copy.working : copy.acceptInvitation }}
                </button>
            </form>
        </template>
        <p v-else role="status" class="text-sm text-slate-600">
            {{ opening ? copy.openingInvitation : copy.invalidInvitation }}
        </p>
    </FormCard>
</template>
