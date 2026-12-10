import { Link, usePage } from '@inertiajs/react';
import {
    AppWindow,
    BookOpen,
    FolderGit2,
    Gauge,
    Fence,
    Globe,
    Inbox,
    Laptop,
    LayoutGrid,
    ListChecks,
    PackageCheck,
    ScrollText,
    ShieldCheck,
    Usb,
    UsersRound,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as applicationsIndex } from '@/routes/applications';
import { index as auditIndex } from '@/routes/audit';
import { index as computersIndex } from '@/routes/computers';
import { index as groupsIndex } from '@/routes/groups';
import { index as hardeningIndex } from '@/routes/hardening';
import { index as releasesIndex } from '@/routes/releases';
import { index as ringfenceIndex } from '@/routes/ringfence';
import { index as storageIndex } from '@/routes/storage';
import { index as webIndex } from '@/routes/web';
import { index as policiesIndex } from '@/routes/policies';
import { index as requestsIndex } from '@/routes/requests';
import { index as softwareIndex } from '@/routes/software';
import type { NavItem } from '@/types';

const footerNavItems: NavItem[] = [
    {
        title: 'Source code',
        href: 'https://github.com/codebumble/gatekin',
        icon: FolderGit2,
    },
    {
        title: 'Documentation',
        href: 'https://github.com/codebumble/gatekin/tree/main/docs',
        icon: BookOpen,
    },
];

export function AppSidebar() {
    const { pendingRequests } = usePage<{ pendingRequests: number }>().props;

    const operate: NavItem[] = [
        { title: 'Overview', href: dashboard(), icon: Gauge },
        {
            title: 'Requests',
            href: requestsIndex(),
            icon: Inbox,
            badge: pendingRequests,
        },
        { title: 'Computers', href: computersIndex(), icon: Laptop },
        { title: 'Software', href: softwareIndex(), icon: LayoutGrid },
        { title: 'Hardening', href: hardeningIndex(), icon: ShieldCheck },
    ];

    const configure: NavItem[] = [
        { title: 'Groups', href: groupsIndex(), icon: UsersRound },
        {
            title: 'Applications',
            href: applicationsIndex(),
            icon: AppWindow,
        },
        { title: 'Policies', href: policiesIndex(), icon: ListChecks },
        { title: 'Ringfencing', href: ringfenceIndex(), icon: Fence },
        { title: 'Storage', href: storageIndex(), icon: Usb },
        { title: 'Web', href: webIndex(), icon: Globe },
        { title: 'Agent releases', href: releasesIndex(), icon: PackageCheck },
        { title: 'Audit log', href: auditIndex(), icon: ScrollText },
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain label="Operate" items={operate} />
                <NavMain label="Configure" items={configure} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
