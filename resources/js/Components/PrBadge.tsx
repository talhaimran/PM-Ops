import { GitPullRequest } from 'lucide-react';

/** 7-R19: the issue's most relevant PR on a card or row: "PR" (open or draft) or "Merged"; nothing otherwise. Icon plus text, never colour alone. */
export default function PrBadge({ pr }: { pr?: 'open' | 'merged' | null }) {
    if (!pr) return null;

    return (
        <span className={`flex items-center gap-1 ${pr === 'open' ? 'text-t-cobalt' : 'text-t-good'}`}>
            <GitPullRequest className="h-3.5 w-3.5" aria-hidden="true" />
            {pr === 'open' ? 'PR' : 'Merged'}
        </span>
    );
}
