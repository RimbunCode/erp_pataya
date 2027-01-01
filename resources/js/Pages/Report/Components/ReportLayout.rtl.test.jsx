import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { renderToString } from "react-dom/server";
import axios from "axios";

vi.mock("axios", () => ({ default: { post: vi.fn(), get: vi.fn() } }));

const usePageMock = vi.fn();
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@inertiajs/react", () => ({ usePage: () => usePageMock() }));

import ReportLayout from "./ReportLayout";

describe("ReportLayout", () => {
  beforeEach(() => {
    window.history.replaceState(
      {},
      "",
      "/reports/stock-balance?warehouse_id=a",
    );
    window.route = (name, params) => `/${name}/${params?.format ?? ""}`;
    axios.post.mockReset();
    usePageMock.mockReturnValue({
      url: "/reports/stock-balance?warehouse_id=a",
      props: { report: { key: "stock_balance", name: "Stok Persediaan" } },
    });
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    window.history.replaceState({}, "", "/");
  });

  it("tautan unduh membawa filter pada alamat halaman", () => {
    render(<ReportLayout />);

    expect(
      screen.getByRole("link", { name: "report.page.download_csv" }),
    ).toHaveAttribute("href", "/reports.export/csv?warehouse_id=a");
  });

  it("menampilkan alasan ekspor ditolak", () => {
    usePageMock.mockReturnValue({
      url: "/reports/sales",
      props: { report: { key: "sales" }, errors: { export: "PDF dibatasi" } },
    });
    render(<ReportLayout />);

    expect(screen.getByRole("alert")).toHaveTextContent("PDF dibatasi");
  });

  it("melaporkan masalah dengan kunci laporan, bukan judulnya", async () => {
    const user = userEvent.setup();
    axios.post.mockResolvedValue({ data: { ticketCode: "T-1" } });
    render(
      <ReportLayout
        consistency={{
          reportName: "Stok Persediaan",
          kpiRows: 3,
          tableRows: 5,
          filter: {},
        }}
      />,
    );

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.report_issue" }),
    );

    expect(axios.post).toHaveBeenCalledWith(
      "/reports.issues.store/",
      expect.objectContaining({ report: "stock_balance" }),
    );
  });

  it("dapat dirender di server tanpa window", () => {
    vi.stubGlobal(
      "route",
      (name, params) => `/${name}/${params?.format ?? ""}`,
    );
    vi.stubGlobal("window", undefined);

    const html = renderToString(<ReportLayout />);

    expect(html).toContain('href="/reports.export/pdf?warehouse_id=a"');
  });
});
