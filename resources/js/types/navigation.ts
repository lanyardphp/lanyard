/** One link in the admin nav, with an optional count beside it. */
export type AdminNavItem = {
    title: string;
    href: string;
    count?: number | string;
};

/** A titled group of admin nav links (Directory, Apps, Access, …). */
export type AdminNavGroup = {
    title: string;
    items: AdminNavItem[];
};
