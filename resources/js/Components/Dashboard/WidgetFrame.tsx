import { Step } from '@/dashboardGrid';
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/react';
import { ArrowDown, ArrowLeft, ArrowRight, ArrowUp, ChevronsDownUp, ChevronsLeftRight, ChevronsRightLeft, ChevronsUpDown, Ellipsis, GripVertical, Trash2 } from 'lucide-react';
import { HTMLAttributes, ReactNode, Ref } from 'react';

const steps: [Step, string, typeof ArrowUp][] = [
    ['left', 'Move left', ArrowLeft],
    ['right', 'Move right', ArrowRight],
    ['up', 'Move up', ArrowUp],
    ['down', 'Move down', ArrowDown],
    ['wider', 'Wider', ChevronsLeftRight],
    ['narrower', 'Narrower', ChevronsRightLeft],
    ['taller', 'Taller', ChevronsUpDown],
    ['shorter', 'Shorter', ChevronsDownUp],
];

const item = 'flex w-full items-center gap-2 px-3 py-1.5 text-start text-sm text-text data-[focus]:bg-card-2 data-[disabled]:opacity-50';

/**
 * Design system dashboard widget: a head (title, one-line scope, menu) and one body. With `edit`, the menu moves and
 * resizes it (the keyboard path) or removes it, and the grip and corner drag it. Numbers update in place.
 */
export default function WidgetFrame({
    title,
    subtitle,
    edit,
    can,
    onStep,
    onRemove,
    frameRef,
    frameProps,
    gripProps,
    resizeProps,
    children,
}: {
    title: string;
    subtitle: string | null;
    edit: boolean;
    can: (s: Step) => boolean;
    onStep: (s: Step) => void;
    onRemove: () => void;
    frameRef?: Ref<HTMLElement>;
    frameProps?: HTMLAttributes<HTMLElement>;
    gripProps?: HTMLAttributes<HTMLButtonElement> & { ref?: Ref<HTMLButtonElement> };
    resizeProps?: HTMLAttributes<HTMLButtonElement> & { ref?: Ref<HTMLButtonElement> };
    children: ReactNode;
}) {
    return (
        <article ref={frameRef} {...frameProps} aria-label={title} className={`relative flex min-h-0 flex-col gap-3 rounded-card border border-line bg-card px-5 py-4 shadow ${frameProps?.className ?? ''}`}>
            <header className="flex items-start gap-2">
                {edit && (
                    <button type="button" aria-label={`Drag ${title} to move it`} {...gripProps} className="-ms-2 hidden h-control-h-sm w-6 cursor-grab touch-none items-center justify-center rounded-ctl text-muted hover:bg-card-2 md:inline-flex">
                        <GripVertical className="h-4 w-4" aria-hidden="true" />
                    </button>
                )}
                <div className="min-w-0 flex-1">
                    <h2 className="truncate text-md font-semibold text-text">{title}</h2>
                    {subtitle && <p className="truncate text-sm text-muted">{subtitle}</p>}
                </div>
                {edit && (
                    <Menu as="div" className="relative">
                        <MenuButton aria-label={`${title} menu`} className="inline-flex h-control-h-sm w-8 items-center justify-center rounded-ctl text-muted hover:bg-card-2">
                            <Ellipsis className="h-4 w-4" aria-hidden="true" />
                        </MenuButton>
                        <MenuItems anchor="bottom end" className="z-30 w-44 rounded-card border border-line bg-card py-1 shadow">
                            {steps.map(([s, label, Icon]) => (
                                <MenuItem key={s} disabled={!can(s)}>
                                    <button type="button" className={item} onClick={() => onStep(s)}>
                                        <Icon className="h-4 w-4" aria-hidden="true" />
                                        {label}
                                    </button>
                                </MenuItem>
                            ))}
                            <MenuItem>
                                <button type="button" className={`${item} border-t border-line text-t-bad`} onClick={onRemove}>
                                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    Remove
                                </button>
                            </MenuItem>
                        </MenuItems>
                    </Menu>
                )}
            </header>
            <div className="min-h-0 flex-1 overflow-auto">{children}</div>
            {edit && <button type="button" aria-label={`Drag to resize ${title}`} {...resizeProps} className="absolute bottom-1 end-1 hidden h-4 w-4 cursor-nwse-resize touch-none rounded-xs border-b-2 border-e-2 border-line-2 md:block" />}
        </article>
    );
}
