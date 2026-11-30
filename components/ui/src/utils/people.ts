/** A row of the people list of a customer or the team of a subscription. */
export interface PersonRow { userId: string; email: string; name: string | null; role: string; status: 'active' | 'invited' | 'disabled'; createdAt: string }

/** Deactivating and reactivating applies to people who have signed up; an open invitation is only withdrawn (removed). */
export const canToggle = (row: Pick<PersonRow, 'status'>): boolean => row.status !== 'invited'
