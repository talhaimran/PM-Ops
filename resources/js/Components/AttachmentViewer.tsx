import Modal from '@/Components/Modal';
import { AttachmentItem } from '@/types';
import { attachmentKind } from '@/uploadAttachment';
import { DialogTitle } from '@headlessui/react';
import { Download, X } from 'lucide-react';
import { useRef } from 'react';

/**
 * Spec 7.8: an image, a video or a PDF in a dialog (Headless UI: focus trap, Esc, focus returns to the row that opened it).
 * The PDF is the browser's own viewer in an iframe of the signed link, which the server answers without `sandbox` for that reason.
 */
export default function AttachmentViewer({ file, onClose }: { file: AttachmentItem | null; onClose: () => void }) {
    const close = useRef<HTMLButtonElement>(null);
    const kind = file ? attachmentKind(file.mime) : 'file';
    const control = 'flex h-control-h w-control-h items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text';

    return (
        <Modal show={file !== null} onClose={onClose} maxWidth="2xl" initialFocus={close}>
            {file && (
                <div>
                    <div className="flex items-center gap-2 border-b border-line px-4 py-2">
                        <DialogTitle className="min-w-0 flex-1 truncate text-lg text-text">{file.name}</DialogTitle>
                        <a href={file.url} download={file.name} className={control} aria-label={`Download ${file.name}`}>
                            <Download className="h-4 w-4" aria-hidden="true" />
                        </a>
                        <button ref={close} type="button" onClick={onClose} className={control} aria-label="Close">
                            <X className="h-4 w-4" aria-hidden="true" />
                        </button>
                    </div>
                    <div className="flex max-h-[75vh] items-center justify-center overflow-auto bg-card-2 p-2">
                        {kind === 'image' && <img src={file.url} alt={file.name} className="max-h-[70vh] max-w-full object-contain" />}
                        {kind === 'video' && <video src={file.url} controls className="max-h-[70vh] max-w-full" />}
                        {kind === 'pdf' && <iframe src={file.url} title={file.name} className="h-[70vh] w-full border-0 bg-card" />}
                    </div>
                </div>
            )}
        </Modal>
    );
}
