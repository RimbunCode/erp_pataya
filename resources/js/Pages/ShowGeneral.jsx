import React, { Suspense, useMemo } from "react";

import { FormPage } from "./Core/FormPage";
import LoadingIcon from "@/Components/LoadingIcon";
import { useLaravelReactI18n } from "laravel-react-i18n";

export default function ShowGeneral({
  name,
  title,
  formPathname,
  settings,
  isCreate = false,
}) {
  const { t } = useLaravelReactI18n();
  // Menggunakan useMemo untuk memuat komponen hanya ketika namefile berubah
  const FormComponent = useMemo(() => {
    // Gunakan import.meta.glob untuk daftar semua Form
    let modules = import.meta.glob([
      `./**/*.jsx`,
      `!./**/*.test.jsx`,
      `!./**/*.rtl.test.jsx`,
    ]);
    if (Object.keys(modules).length <= 0) return null;
    const module = modules[`./${formPathname}.jsx`];
    if (typeof module === "undefined") {
      return null;
    }

    // Lazy load komponen
    return React.lazy(module);
  }, [formPathname]);

  return (
    <FormPage name={name} title={title} isCreate={isCreate} {...settings}>
      {FormComponent ? (
        <Suspense
          fallback={
            <div className="flex justify-center py-6 text-sm font-normal text-center text-foreground gap-x-4">
              <LoadingIcon className="size-4" />
              <span>{t("core.form.loading")} ...</span>
            </div>
          }
        >
          <FormComponent isCreate={isCreate} />
        </Suspense>
      ) : (
        <div>{t("core.form.form_not_found")}</div>
      )}
    </FormPage>
  );
}
