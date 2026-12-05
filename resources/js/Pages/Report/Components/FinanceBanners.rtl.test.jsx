import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, replace) =>
      replace ? `${key} ${Object.values(replace).join(" ")}` : key,
  }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: {
      report: { key: "trial_balance", name: "Neraca Saldo" },
      filters: { Cabang: "Utara" },
      preferences: { default_number_format: "#.###,##" },
    },
  }),
  Link: ({ href, children }) => <a href={href}>{children}</a>,
}));

import FinanceBanners from "./FinanceBanners";

const check = (status, extra = {}) => ({
  key: "tb_movement",
  name: "Debit sama dengan kredit",
  expected: "1000.0000",
  actual: "900.0000",
  detail: null,
  status,
  ...extra,
});

describe("FinanceBanners", () => {
  beforeEach(() => {
    window.route = (name) => name;
    axios.post.mockReset();
  });

  it("pemeriksaan yang sesuai tidak menjadi peringatan", () => {
    render(<FinanceBanners checks={[check("ok")]} />);

    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
    expect(
      screen.getByText("report.finance.check.status.ok"),
    ).toBeInTheDocument();
  });

  it("pemeriksaan yang gagal menampilkan selisih dan dapat dilaporkan", async () => {
    const user = userEvent.setup();
    axios.post.mockResolvedValue({ data: { ticketCode: "T-1" } });
    render(<FinanceBanners checks={[check("failed")]} rowCount={8} />);

    expect(screen.getByRole("alert")).toHaveTextContent(
      "report.finance.check.difference 1.000,00 900,00",
    );
    await user.click(
      screen.getByRole("button", { name: "report.finance.page.report_issue" }),
    );

    expect(axios.post).toHaveBeenCalledWith(
      "reports.issues.store",
      expect.objectContaining({
        report: "trial_balance",
        check: "tb_movement",
        kpi_rows: 8,
        table_rows: 8,
        filter: { Cabang: "Utara" },
      }),
    );
    expect(
      await screen.findByText("report.finance.page.report_issue_done T-1"),
    ).toBeInTheDocument();
  });

  it("memberi tahu bila Ticket gagal dibuat", async () => {
    const user = userEvent.setup();
    axios.post.mockRejectedValue(new Error("500"));
    render(<FinanceBanners checks={[check("failed")]} />);

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.report_issue" }),
    );

    expect(
      await screen.findByText("report.finance.page.report_issue_failed"),
    ).toBeInTheDocument();
  });
});
