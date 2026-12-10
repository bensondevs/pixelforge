<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import { Toaster } from '@/components/ui/sonner';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <!-- Every page takes its inset from here, and from nowhere else: the panel stays unpadded so
                 the header row can keep a full-bleed border, and this wrapper uses the same px as that row
                 so no page can start left of the breadcrumb it sits under. -->
            <div class="flex min-w-0 flex-1 flex-col px-4 py-6 md:px-6">
                <slot />
            </div>
        </AppContent>
        <Toaster />
    </AppShell>
</template>
