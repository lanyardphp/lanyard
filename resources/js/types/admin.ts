/** An admin role the signed-in admin may take, and until when it's active (null: it isn't). */
export type AdminRoleTag = {
    role: string;
    /** The group or app it's narrowed to, or null for everything. */
    scope: string | null;
    activeUntil: string | null;
};

/** An owner activated from the shell (lanyard:break-glass), while it lasts. */
export type BreakGlass = {
    name: string;
    activeUntil: string;
};
