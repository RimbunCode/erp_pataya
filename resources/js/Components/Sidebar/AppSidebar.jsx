import * as React from "react";

import {
  Sidebar,
  SidebarContent,
  SidebarHeader,
  SidebarRail,
} from "@/Components/ui/sidebar";

import BranchSwitcher from "@/Components/Sidebar/BranchSwitcher";
import { NavMain } from "@/Components/Sidebar/NavMain";
import { resolveIcon, resolveMenuIcon } from "@/lib/deskIcons";
import { usePage } from "@inertiajs/react";
import { defaultLabel } from "@/lib/defaultLabel";
import { useLaravelReactI18n } from "laravel-react-i18n";

// Fallback inisial (feedback user) cuma relevan utk item TOP-LEVEL — NavMain
// memang tidak pernah render icon anak grup yang di-collapse (cuma label),
// jadi children tetap resolveIcon() biasa (null kalau kosong, aman, tidak
// terpakai visual).
function resolveMenuItems(items, t, isTopLevel = true) {
  return (items ?? []).map((item) => ({
    ...item,
    title: defaultLabel(t, item.title),
    icon: isTopLevel
      ? resolveMenuIcon(item.icon, item.title)
      : resolveIcon(item.icon),
    items: item.items ? resolveMenuItems(item.items, t, false) : undefined,
  }));
}

export default React.memo(function AppSidebar({ ...props }) {
  const { t } = useLaravelReactI18n();
  const { menuItems } = usePage().props;
  const resolvedItems = React.useMemo(
    () => resolveMenuItems(menuItems, t),
    [menuItems, t],
  );

  return (
    <Sidebar collapsible="icon" {...props}>
      <SidebarHeader>
        <BranchSwitcher />
      </SidebarHeader>
      <SidebarContent>
        <NavMain items={resolvedItems} />
      </SidebarContent>
      <SidebarRail />
    </Sidebar>
  );
});
