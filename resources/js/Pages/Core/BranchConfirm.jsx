import { Head, router } from "@inertiajs/react";
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card";

import AppLayout from "@/Layouts/AppLayout";
import { Button } from "@/Components/ui/button";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { useState } from "react";

/**
 * Konfirmasi pindah cabang sebelum membuka dokumen yang ada di cabang lain
 * (SEC-10): pengguna tidak dipindahkan tanpa disadari. Halaman ini hanya
 * ditampilkan untuk cabang yang boleh dipakai pengguna; persetujuan memanggil
 * `branch.switch` dengan tujuan pengalihan berupa path internal dokumen.
 * @param {{
 *   documentBranch: {id: string, name: string},
 *   currentBranch: {id: string, name: string},
 *   redirect: string|null,
 *   useAppLayout?: boolean,
 * }} props
 * @returns {React.JSX.Element}
 */
export default function BranchConfirm({
  documentBranch,
  currentBranch,
  redirect = null,
  useAppLayout = true,
}) {
  const { t } = useLaravelReactI18n();
  const [processing, setProcessing] = useState(false);

  const confirm = () => {
    setProcessing(true);
    router.put(
      window.route("branch.switch", documentBranch.id),
      { redirect },
      {
        preserveScroll: false,
        preserveState: false,
        onFinish: () => setProcessing(false),
      },
    );
  };

  const cancel = () => {
    if (window.history.length > 1) {
      window.history.back();
      return;
    }
    router.visit(window.route("dashboard"));
  };

  const title = t("core.form.branchConfirmTitle");
  const content = (
    <>
      <Head title={title} />
      <div className="flex min-h-[60vh] items-center justify-center">
        <Card className="w-full max-w-lg">
          <CardHeader>
            <CardTitle>{title}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-6">
            <p className="text-sm text-muted-foreground">
              {t("core.form.branchConfirmMessage", {
                target: documentBranch.name,
                current: currentBranch.name,
              })}
            </p>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={cancel} disabled={processing}>
                {t("core.form.branchConfirmCancel")}
              </Button>
              <Button onClick={confirm} disabled={processing}>
                {t("core.form.branchConfirmSwitch")}
              </Button>
            </div>
          </CardContent>
        </Card>
      </div>
    </>
  );

  if (!useAppLayout) {
    return content;
  }

  return <AppLayout className="justify-center">{content}</AppLayout>;
}
