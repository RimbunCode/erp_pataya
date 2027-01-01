import DataTable2 from "@/Pages/Core/DataTable2";
import Form from "./Form";
import BadgeStatus from "@/Components/BadgeStatus";
import { formatDateTime } from "@/lib/utils";
import Link from "@/Components/Link";
import { useLaravelReactI18n } from "laravel-react-i18n";

export default function Index() {
  const route = window.route;
  const { t, currentLocale } = useLaravelReactI18n();
  return (
    <DataTable2
      templateItem={({ dataRow }) => (
        <div className="flex items-center justify-between p-4 border-b gap-x-4 border-muted-foreground/25">
          <Link
            as="button"
            href={route("stockEntries.show", dataRow.id)}
            className=""
          >
            <p className="text-base font-medium text-left">{dataRow.code}</p>
            {dataRow.type && (
              <p className="text-sm text-left text-muted-foreground">
                {t(`inventory.stockEntry.types.${dataRow.type}`)}
              </p>
            )}
          </Link>
          <div className="flex flex-col items-end gap-1">
            <div className="flex flex-wrap justify-end gap-1">
              {(dataRow.status ?? []).map((status) => (
                <BadgeStatus key={status} status={status} />
              ))}
            </div>
            <p className="text-sm text-muted-foreground">
              {formatDateTime(dataRow.date, currentLocale?.(), "PP")}
            </p>
          </div>
        </div>
      )}
      classNameDialog="max-w-(--breakpoint-2xl)!"
      form={<Form />}
    />
  );
}
