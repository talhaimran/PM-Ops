import IssueView, { IssueViewData } from '@/Components/IssueView';
import { ProjectHeader } from '@/Components/ProjectNav';
import { issueUrl } from '@/issueUrl';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ActivityEntry } from '@/types';
import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import { useLiveReload, useProjectChannel } from '@/useLiveReload';

const LINK_REFRESH_MS = 5 * 60_000;

/** The full issue page, the canonical view of an issue. The peek drawer shows the same IssueView in less room. */
export default function Show({
    issue,
    project,
    activity,
    history_limited,
    options,
    can,
}: IssueViewData & { project: { id: number; key: string; name: string }; activity: ActivityEntry[]; history_limited: boolean }) {
    // 3-R15: comments, reactions and fields others change appear; an open editor keeps its text (its own state).
    useLiveReload(useProjectChannel(project.id), ['issue', 'activity', 'history_limited']);
    // Attachment links expire after pm.attachment_link_minutes (10); an idle page with live events never reloads, so refresh them sooner.
    useEffect(() => {
        const timer = setInterval(() => router.reload({ only: ['issue'] }), LINK_REFRESH_MS);
        return () => clearInterval(timer);
    }, []);
    // 9-R12: the ancestors the reader can see, top-down (Initiative › Epic › Story); a hidden one ends the list.
    const crumbs = (issue.ancestors ?? []).map((a) => ({ label: a.key, href: issueUrl(a.key) }));

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} crumbs={[...crumbs, { label: issue.key, href: issueUrl(issue.key) }]} />}>
            <Head title={`${issue.key} ${issue.title}`} />
            <div className="px-4 pb-12 pt-2 md:px-8">
                <IssueView key={issue.key} issue={issue} options={options} can={can} activity={activity} historyLimited={history_limited} full />
            </div>
        </AuthenticatedLayout>
    );
}
