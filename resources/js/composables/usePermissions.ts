import { usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '@/types';

export function usePermissions() {
    const page = usePage<SharedPageProps>();

    function can(permission: string): boolean {
        const permissions = page.props.auth?.permissions ?? [];

        return permissions.includes('*') || permissions.includes(permission);
    }

    return { can };
}
