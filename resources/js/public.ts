import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export interface SharedPageProps {
    [key: string]: unknown;
    locale: string;
    auth: {
        user: {
            name: string;
            email: string;
            verified: boolean;
            canAccessPlatform: boolean;
        } | null;
    };
    status: string | null;
}

export const links = {
    home: '/',
    login: '/login',
    register: '/register',
    logout: '/logout',
    forgotPassword: '/forgot-password',
    resetPassword: '/reset-password',
    verifyEmail: '/email/verify',
    resendVerification: '/email/verification-notification',
    account: '/account',
    changePassword: '/account/password',
    onboarding: '/onboarding',
    invitationCapture: '/invitations/capture',
    invitationAccept: '/invitations/accept',
    workspace: '/app',
    platform: '/admin',
};

const english = {
    productName: 'Financial Reconciliation',
    navigation: 'Main navigation',
    skipToContent: 'Skip to content',
    login: 'Sign in',
    register: 'Create account',
    logout: 'Sign out',
    workspace: 'Workspace',
    platform: 'Platform administration',
    account: 'Account',
    name: 'Full name',
    email: 'Email address',
    password: 'Password',
    currentPassword: 'Current password',
    newPassword: 'New password',
    confirmPassword: 'Confirm password',
    passwordHint: 'Use at least 12 characters.',
    working: 'Please wait…',
    homeTitle: 'Reconcile financial records with a clear audit trail',
    homeDescription:
        'Compare records from independent systems, review discrepancies, and track how they were resolved in one workspace.',
    loginHelp: 'Sign in to your organization’s workspace.',
    registerHelp: 'Create an account to start or join an organization.',
    forgotPassword: 'Forgot your password?',
    rememberMe: 'Keep me signed in',
    needAccount: 'New here?',
    haveAccount: 'Already have an account?',
    resetPassword: 'Reset your password',
    resetLinkHelp: 'Enter the email address you use to sign in.',
    sendResetLink: 'Send reset link',
    backToLogin: 'Back to sign in',
    resetFormHelp: 'Choose a new password for your account.',
    setPassword: 'Set new password',
    verifyEmail: 'Verify your email address',
    verificationInstructions: 'Open the link we sent to',
    verificationNext: 'to continue to your workspace.',
    resendVerification: 'Send a new verification link',
    changeEmail: 'Update email address',
    accountHelp: 'Manage your contact details and sign-in credentials.',
    profileDetails: 'Contact details',
    emailChangeHelp:
        'Enter your current password to change your email address. We’ll ask you to verify the new address.',
    saveProfile: 'Save details',
    changePassword: 'Change password',
    changePasswordHelp: 'Changing your password signs out your other sessions.',
    createOrganization: 'Create an organization',
    onboardingHelp:
        'An organization is the workspace where you and your team manage reconciliation.',
    organizationName: 'Organization name',
    openInvitation: 'Organization invitation',
    openingInvitation: 'Opening your invitation…',
    invalidInvitation:
        'Open the full invitation link from your email to continue.',
    invitationHelp: 'You’ve been invited to join',
    invitationRole: 'Role',
    acceptInvitation: 'Accept invitation',
    roles: {
        owner: 'Owner',
        admin: 'Admin',
        analyst: 'Analyst',
        viewer: 'Viewer',
    },
};

const messages: Record<string, typeof english> = { en: english };

export function useCopy() {
    const page = usePage<SharedPageProps>();

    return computed(() => messages[page.props.locale] ?? english);
}
