import { DialogTitle } from '@headlessui/react';
import { router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import InputError from './InputError';
import InputLabel from './InputLabel';
import Modal from './Modal';
import PrimaryButton from './PrimaryButton';
import SecondaryButton from './SecondaryButton';
import SocialButtons from './SocialButtons';
import TextInput from './TextInput';

type Ways = { hasPassword: boolean; providers: string[] };

/**
 * Shown after the server refused to create lasting access (an agent token, an invitation, a webhook, an AI provider)
 * because the last sign-in or password check was too long ago (ConfirmAccess). The form underneath keeps its content.
 */
export default function ConfirmAccessDialog() {
    const { flash } = usePage().props as { flash?: { confirmAccess?: Ways | null } };
    const [ways, setWays] = useState<Ways | null>(null);
    const [open, setOpen] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const box = useRef<HTMLFormElement>(null);
    const form = useForm({ password: '', stay: true });

    useEffect(() => {
        if (!flash?.confirmAccess) return;
        setWays(flash.confirmAccess);
        setOpen(true);
        // Take it out of this history entry, or Back would open the dialog again.
        router.replace({ props: (props) => ({ ...props, flash: { ...(props.flash as object), confirmAccess: null } }), preserveScroll: true, preserveState: true });
    }, [flash?.confirmAccess]);

    // A confirm underneath (new token) closes a moment later and hands the focus to the button behind; keep it here.
    useEffect(() => {
        if (!open) return;
        const keep = (e: FocusEvent) => {
            if (!box.current?.contains(e.target as Node)) input.current?.focus();
        };
        document.addEventListener('focusin', keep);
        return () => document.removeEventListener('focusin', keep);
    }, [open]);

    const close = () => {
        setOpen(false);
        form.setData('password', '');
        form.clearErrors();
    };
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('password.confirm'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: close,
            onError: () => input.current?.focus(),
            // Not reset(): after a success Inertia keeps what was sent as the new defaults, the password included.
            onFinish: () => form.setData('password', ''),
        });
    };

    return (
        <Modal show={open} onClose={close} maxWidth="md" initialFocus={input}>
            <form ref={box} onSubmit={submit} className="space-y-4 p-6">
                <DialogTitle className="text-heading-2xl text-text">Confirm it’s you</DialogTitle>
                {ways?.hasPassword ? (
                    <>
                        <p className="text-md text-muted">
                            This gives lasting access, so enter your password first. Then press the button again: nothing was saved yet, and what you typed is still there.
                        </p>
                        <div>
                            <InputLabel htmlFor="confirm-access-password" value="Password" />
                            <TextInput
                                id="confirm-access-password"
                                ref={input}
                                type="password"
                                className="mt-1 block w-full"
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                                autoComplete="current-password"
                                aria-invalid={form.errors.password ? true : undefined}
                                aria-describedby={form.errors.password ? 'confirm-access-password-error' : undefined}
                                required
                            />
                            <InputError id="confirm-access-password-error" className="mt-1" message={form.errors.password} />
                        </div>
                    </>
                ) : (
                    <>
                        <p className="text-md text-muted">
                            This gives lasting access, and you have no password yet.{' '}
                            {ways?.providers.length ? 'Confirm with the account you sign in with, then come back and try again.' : 'Set one first: sign out and use “Forgot your password?”.'}
                        </p>
                        <SocialButtons providers={ways?.providers ?? []} />
                    </>
                )}
                <div className="flex justify-end gap-2">
                    <SecondaryButton onClick={close}>Cancel</SecondaryButton>
                    {ways?.hasPassword && <PrimaryButton disabled={form.processing}>Confirm</PrimaryButton>}
                </div>
            </form>
        </Modal>
    );
}
