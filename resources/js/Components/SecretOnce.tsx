import { DialogTitle } from '@headlessui/react';
import { KeyRound } from 'lucide-react';
import { ReactNode, useState } from 'react';
import Modal from './Modal';
import PrimaryButton from './PrimaryButton';
import SecondaryButton from './SecondaryButton';

/**
 * A secret the server shows once (a webhook's signing secret, a GitHub webhook secret): read-only field, Copy, and the
 * reminder that it won't be shown again. The parent renders it only while it holds the value and drops it in `onClose`.
 */
export default function SecretOnce({ title, value, help, onClose }: { title: string; value: string; help?: ReactNode; onClose: () => void }) {
    const [copied, setCopied] = useState(false);

    return (
        <Modal show onClose={onClose} maxWidth="md">
            <div className="space-y-4 p-6">
                <div className="flex items-start gap-3">
                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-tile tint-good">
                        <KeyRound className="h-5 w-5" aria-hidden="true" />
                    </span>
                    <DialogTitle className="pt-1.5 text-heading-2xl text-text">{title}</DialogTitle>
                </div>
                <p className="text-md text-text">Copy it now; you won&rsquo;t see it again.</p>
                <div className="flex gap-2">
                    <input
                        readOnly
                        aria-label={title}
                        value={value}
                        onFocus={(e) => e.target.select()}
                        className="h-control-h min-w-0 flex-1 rounded-ctl border-line-2 bg-bg font-mono text-sm text-text"
                    />
                    <SecondaryButton
                        onClick={async () => {
                            await navigator.clipboard.writeText(value);
                            setCopied(true);
                        }}
                    >
                        {copied ? 'Copied' : 'Copy'}
                    </SecondaryButton>
                </div>
                {help && <div className="text-sm text-muted">{help}</div>}
                <div className="flex justify-end">
                    <PrimaryButton type="button" onClick={onClose}>
                        Done
                    </PrimaryButton>
                </div>
            </div>
        </Modal>
    );
}
