import DataTable2 from "@/Pages/Core/DataTable2";
import Form from "./Show";
import Link from "@/Components/Link";

export default function Index() {
  const route = window.route;
  return (
    <DataTable2
      classNameDialog="max-w-(--breakpoint-lg)!"
      form={<Form />}
      templateItem={({ dataRow }) => (
        <div className="flex items-center justify-between p-4 border-b gap-x-4 border-muted-foreground/25">
          <Link
            as="button"
            href={route("assetMaintenances.show", dataRow.id)}
            className=""
          >
            <p className="text-base font-medium text-left">
              {dataRow.asset?.asset_name}
            </p>
            <p className="text-sm text-left text-muted-foreground">
              {dataRow.maintenance_team?.team_name}
            </p>
          </Link>
        </div>
      )}
    />
  );
}
