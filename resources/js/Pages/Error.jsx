import AppLayout from "@/Layouts/AppLayout";
import { Head } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

const STATUSES = [403, 404, 500, 503];

export default function Error({ status, useAppLayout = false }) {
  const { t } = useLaravelReactI18n();
  const code = STATUSES.includes(status) ? status : 500;
  const page = {
    title: `${code}: ${t(`core.errors.page_title.${code}`)}`,
    description: t(`core.errors.http.${code}`),
  };

  const content = (
    <>
      <Head title={page.title} />
      <div className="flex min-h-[60vh] flex-col items-center justify-center gap-3 text-center">
        <h1 className="text-4xl font-semibold text-foreground">{page.title}</h1>
        <p className="max-w-xl text-sm text-muted-foreground">
          {page.description}
        </p>
      </div>
    </>
  );

  if (!useAppLayout) {
    return content;
  }

  return <AppLayout className="justify-center">{content}</AppLayout>;
}
