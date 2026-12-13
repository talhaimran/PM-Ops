import { PageProps } from '@/types';
import { usePage } from '@inertiajs/react';
import {
    Bookmark,
    Bug,
    CornerDownRight,
    FileText,
    Flag,
    FlaskConical,
    Layers,
    Lightbulb,
    LucideIcon,
    Rocket,
    Shield,
    Siren,
    SquareCheck,
    Star,
    Target,
    Wrench,
    Zap,
} from 'lucide-react';

// 9-R4: IssueTypeService::ICONS and COLORS. Literal class names, so Tailwind keeps them.
export const typeIcons: Record<string, LucideIcon> = { SquareCheck, Bookmark, Bug, Zap, CornerDownRight, Flag, FlaskConical, Siren, Target, Layers, Rocket, Lightbulb, Wrench, FileText, Shield, Star };
export const typeTints: Record<string, string> = {
    slate: 'tint-slate',
    sky: 'tint-sky',
    amber: 'tint-amber',
    cobalt: 'tint-cobalt',
    coral: 'tint-coral',
    teal: 'tint-teal',
    sand: 'tint-sand',
    good: 'tint-good',
    bad: 'tint-bad',
};

/** Design system type chip: the workspace type's icon on its tint (shared `issue_types`). The label makes sure colour is never the only signal. */
export default function IssueTypeIcon({ type, className = '' }: { type: string; className?: string }) {
    const known = usePage<PageProps>().props.issue_types?.find((t) => t.name === type);
    // An unknown name gets Task's look with its own label.
    const Icon = typeIcons[known?.icon ?? 'SquareCheck'] ?? SquareCheck;
    const tint = typeTints[known?.color ?? 'slate'] ?? typeTints.slate;

    return (
        <span role="img" aria-label={type} title={type} className={`inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-xs ${tint} ${className}`}>
            <Icon className="h-3.5 w-3.5" aria-hidden="true" />
        </span>
    );
}
