import type { IssueTypeOption } from '@/types';

/** The form's default type, as the server's `defaultFor` picks it (9-R3): Task, else the first level 0 type, else the first offered. */
export const defaultType = (types: IssueTypeOption[]) => types.find((t) => t.key === 'task') ?? types.find((t) => t.level === 0) ?? types[0];
