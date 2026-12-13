import { Head, Link, usePage } from "@inertiajs/react";
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card";

import { Button } from "@/Components/ui/button";
import { useLaravelReactI18n } from "laravel-react-i18n";

/**
 * Pemberitahuan bagi pengguna yang semua cabangnya nonaktif atau terhapus:
 * data ber-cabang ditolak penuh (sisa SEC-19). Halaman dilempar sebelum
 * middleware desk dan tema, jadi memakai layout ringkas; keluar dan profil
 * sendiri tetap tersedia.
 * @returns {React.JSX.Element}
 */
export default function NoActiveBranch() {
  const { t } = useLaravelReactI18n();
  const { auth } = usePage().props;
  const title = t("core.form.noActiveBranchTitle");

  return (
    <>
      <Head title={title} />
      <div className="flex min-h-screen items-center justify-center bg-background p-4">
        <Card className="w-full max-w-lg">
          <CardHeader>
            <CardTitle>{title}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-6">
            <p className="text-sm text-muted-foreground">
              {t("core.form.noActiveBranchMessage")}
            </p>
            <div className="flex justify-end gap-2">
              {auth?.user?.id && (
                <Button variant="outline" asChild>
                  <Link href={window.route("users.show", auth.user.id)}>
                    {t("core.form.noActiveBranchProfile")}
                  </Link>
                </Button>
              )}
              <Button asChild>
                <Link href={window.route("logout")} method="post" as="button">
                  {t("core.form.noActiveBranchLogout")}
                </Link>
              </Button>
            </div>
          </CardContent>
        </Card>
      </div>
    </>
  );
}
