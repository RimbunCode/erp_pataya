import { Avatar, AvatarFallback, AvatarImage } from "@/Components/ui/avatar";
import { Dialog, DialogTrigger } from "@/Components/ui/dialog";
import { FormPage, FormPageDialog } from "@/Pages/Core/FormPage";
import React, { useMemo, useRef, useState } from "react";
import {
  Tooltip,
  TooltipContent,
  TooltipTrigger,
} from "@/Components/ui/tooltip";
import {
  Link2,
  MailIcon,
  Trash2,
  UploadIcon,
  UserCheck,
  UserX,
} from "lucide-react";

import ActionConfirmDialog from "@/Components/Table/RowActions/ActionConfirmDialog";
import { Button } from "@/Components/ui/button";
import Form from "./Form";
import FormChangePassword from "./FormChangePassword";
import SignatureField from "./SignatureField";
import UploadDialog from "@/Pages/Core/Components/UploadDialog";
import { cn, resolveImageSrc } from "@/lib/utils";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import usePermission from "@/Hooks/usePermission";
import { router, usePage } from "@inertiajs/react";

export default function Show({ user, hasPassword = true }) {
  const { t } = useLaravelReactI18n();
  const changePasswordDialogRef = useRef();
  const { user: authUser } = usePage().props.auth;
  const [openAttachment, setOpenAttachment] = useState(false);
  const { can: canUser } = usePermission("App\\Models\\User\\User");
  const resendInvitation = () => {
    router.post(
      route("users.resendInvitation", user.id),
      {},
      {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => toast.success(t("user.user.invitation.resent")),
        onError: (errors) => toast.error(errors.invitation),
      },
    );
  };
  const isInactive = user.status === "inactive";
  const activeAction = isInactive ? "activate" : "deactivate";
  const [confirmActive, setConfirmActive] = useState(false);
  const [savingActive, setSavingActive] = useState(false);
  const toggleActive = () => {
    router.put(
      route("users.setActive", user.id),
      { active: isInactive },
      {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setSavingActive(true),
        onSuccess: () => toast.success(t(`user.user.active.${activeAction}d`)),
        onError: (errors) => toast.error(Object.values(errors)[0]),
        onFinish: () => {
          setSavingActive(false);
          setConfirmActive(false);
        },
      },
    );
  };
  const passwordTitle = hasPassword
    ? "user.user.manage_password.change_password"
    : "user.user.manage_password.create_password";
  const currentPath = window.location.pathname.replace(/\/$/, "");
  const currentQueryString = window.location.search;
  const basePath = `${currentPath}/image`;
  const alias = user.name
    .split(" ")
    .slice(0, 2)
    .map((n) => n.charAt(0))
    .join("");

  const avatar = useMemo(() => {
    if (!user.picture) return null;
    return (
      <AvatarImage
        src={resolveImageSrc(user.picture)}
        alt={user.name}
        className={cn(
          "transition-[filter]",
          authUser.id === user.id && "group-hover:blur-sm",
        )}
      />
    );
  }, [user.picture, authUser.id]);
  return (
    <>
      <FormPage
        isCreate={!user}
        name="user"
        sidebarContent={(defaultComp) => (
          <>
            <Dialog open={openAttachment} onOpenChange={setOpenAttachment}>
              <Avatar className="relative w-full h-auto border rounded-xl aspect-square max-w-64 group">
                {avatar}
                <AvatarFallback className="rounded-lg">
                  <p className="w-full font-semibold text-center text-muted-foreground text-9xl transition-[filter]">
                    {alias}
                  </p>
                </AvatarFallback>
                {authUser.id === user.id && (
                  <div className="absolute flex items-center justify-center w-full h-full transition-opacity border opacity-0 cursor-pointer group-hover:opacity-100 bg-background/25 rounded-xl gap-x-4">
                    <Tooltip>
                      <TooltipTrigger asChild>
                        <DialogTrigger asChild>
                          <Button variant="default" size="icon">
                            <UploadIcon className="size-5!" />
                          </Button>
                        </DialogTrigger>
                      </TooltipTrigger>
                      <TooltipContent align="center">
                        {t("user.user.columns.image.upload")}
                      </TooltipContent>
                    </Tooltip>
                    {user.image && (
                      <Tooltip>
                        <TooltipTrigger asChild>
                          <Button
                            variant="destructive"
                            size="icon"
                            type="button"
                            onClick={() => {
                              router.delete(
                                `${basePath}${currentQueryString}`,
                                {
                                  reset: ["user", "auth"],
                                  preserveScroll: true,
                                  preserveState: true,
                                },
                              );
                            }}
                          >
                            <Trash2 className="size-5!" />
                          </Button>
                        </TooltipTrigger>
                        <TooltipContent align="center">
                          {t("user.user.columns.image.remove")}
                        </TooltipContent>
                      </Tooltip>
                    )}
                  </div>
                )}
              </Avatar>
              <UploadDialog
                open={openAttachment}
                imageOnly
                options={{
                  route: `${basePath}${currentQueryString}`,
                  reset: ["user", "auth"],
                }}
                onClose={() => {
                  setOpenAttachment(false);
                }}
              />
            </Dialog>
            <SignatureField user={user} canEdit={authUser.id === user.id} />
            {defaultComp}
          </>
        )}
        usePasswordConfirmationForDelete
        controls={() => {
          if (user.status === "invited" && canUser("create")) {
            return (
              <Button
                type="button"
                variant="outline"
                onClick={resendInvitation}
              >
                <MailIcon />
                {t("user.user.invitation.resend")}
              </Button>
            );
          }

          if (authUser.id !== user.id) {
            return (
              !["invited", "pre_registered"].includes(user.status) &&
              canUser("write") && (
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setConfirmActive(true)}
                >
                  {isInactive ? <UserCheck /> : <UserX />}
                  {t(`user.user.active.${activeAction}`)}
                </Button>
              )
            );
          }

          return (
            <>
              <Button type="button" variant="outline" asChild>
                <a href={route("users.connect-provider", [user.id, "google"])}>
                  <Link2 />
                  {t("user.user.connect_provider.connect_google")}
                </a>
              </Button>
              <Button
                type="button"
                variant="primary"
                onClick={() => changePasswordDialogRef.current?.open()}
              >
                {t(passwordTitle)}
              </Button>
            </>
          );
        }}
      >
        <Form />
      </FormPage>
      <ActionConfirmDialog
        open={confirmActive}
        title={t(`user.user.active.${activeAction}_title`)}
        description={t(`user.user.active.${activeAction}_description`, {
          name: user.name,
        })}
        confirmLabel={t(`user.user.active.${activeAction}`)}
        destructive={!isInactive}
        processing={savingActive}
        onConfirm={toggleActive}
        onOpenChange={setConfirmActive}
      />
      <FormPageDialog
        ref={changePasswordDialogRef}
        name="change_password"
        ignoreDraft
        method="put"
        routeName="password.update"
        title={t(passwordTitle)}
      >
        <FormChangePassword hasPassword={hasPassword} />
      </FormPageDialog>
    </>
  );
}
