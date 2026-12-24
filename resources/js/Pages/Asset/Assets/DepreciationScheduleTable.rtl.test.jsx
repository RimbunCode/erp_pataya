import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import DepreciationScheduleTable from "./DepreciationScheduleTable";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key) => key,
    currentLocale: () => "en",
  }),
}));
let props;
vi.mock("@inertiajs/react", () => ({ usePage: () => ({ props }) }));

describe("DepreciationScheduleTable (T-ASSET-7)", () => {
  it("menampilkan tanggal, nilai, akumulasi, dan status tiap jadwal", () => {
    props = {
      preferences: { default_number_format: "#,###.##" },
      depreciationSchedules: [
        {
          id: "1",
          schedule_date: "2026-01-31",
          depreciation_amount: 1500,
          accumulated: 2500,
          status: "posted",
        },
        {
          id: "2",
          schedule_date: "2026-02-28",
          depreciation_amount: 1500,
          accumulated: 4000,
          status: null,
        },
      ],
    };
    render(<DepreciationScheduleTable />);

    expect(screen.getByText("Jan 31, 2026")).toBeInTheDocument();
    expect(screen.getByText("4,000.00")).toBeInTheDocument();
    expect(screen.getByText("status.posted")).toBeInTheDocument();
    expect(
      screen.getByText("asset.asset.schedule.not_posted"),
    ).toBeInTheDocument();
  });

  it("tidak merender apa pun tanpa jadwal", () => {
    props = {};
    const { container } = render(<DepreciationScheduleTable />);

    expect(container).toBeEmptyDOMElement();
  });
});
