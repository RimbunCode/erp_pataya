import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  router: { get: vi.fn() },
  Head: () => null,
  Link: ({ href, children, ...props }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div>{children}</div>,
}));

import TrialBalance from "./TrialBalance";

const row = (id, parentId, level, number, name, hasChildren, closing) => ({
  id,
  parentId,
  level,
  number,
  name,
  hasChildren,
  balanceType: "debit",
  opening: "0.0000",
  debit: closing,
  credit: "0.0000",
  closing,
});

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "trial_balance", name: "Neraca Saldo" },
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [
        {
          key: "debit",
          label: "Mutasi Debit",
          value: "1500.0000",
          type: "amount",
        },
      ],
      rows: [
        row("a", null, 0, "1000", "Aset", true, "1500.0000"),
        row("b", "a", 1, "1200", "Aset Tetap", true, "500.0000"),
        row("c", "b", 2, "1251.1", "Peralatan", false, "500.0000"),
        row("d", "a", 1, "1100", "Kas", false, "1000.0000"),
      ],
      totals: { debit: "1500.0000", credit: "1500.0000" },
      checks: [],
      notices: [],
      ledgerQuery: { date_from: "2026-02-01", account_id: "" },
      ...props,
    },
  });

describe("Report/TrialBalance", () => {
  beforeEach(() => {
    window.route = (name, params) =>
      `/${name}?${new URLSearchParams(params ?? {}).toString()}`;
    setProps();
  });

  it("menampilkan pohon akun, total, KPI, dan tombol unduh", () => {
    render(<TrialBalance />);

    expect(
      screen.getByRole("heading", { name: "Neraca Saldo" }),
    ).toBeInTheDocument();
    expect(screen.getByText("1000 - Aset")).toBeInTheDocument();
    expect(screen.getByText("1251.1 - Peralatan")).toBeInTheDocument();
    expect(screen.getByText("Mutasi Debit")).toBeInTheDocument();
    expect(screen.getAllByText("1.500,00").length).toBeGreaterThan(2);
    expect(screen.getByRole("link", { name: "Unduh CSV" })).toHaveAttribute(
      "href",
      expect.stringContaining("reports.export"),
    );
  });

  it("akun tanpa anak menaut ke Buku Besar dengan rentang yang sama", () => {
    render(<TrialBalance />);

    expect(screen.getByRole("link", { name: "1100 - Kas" })).toHaveAttribute(
      "href",
      "/reports.generalLedger?date_from=2026-02-01&account_id=d",
    );
    expect(
      screen.queryByRole("link", { name: "1000 - Aset" }),
    ).not.toBeInTheDocument();
  });

  it("menciutkan induk menyembunyikan seluruh turunannya", async () => {
    const user = userEvent.setup();
    render(<TrialBalance />);
    const toggle = screen.getAllByRole("button", {
      name: "report.finance.page.toggle",
    })[0];

    await user.click(toggle);

    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByText("1200 - Aset Tetap")).not.toBeInTheDocument();
    expect(screen.queryByText("1251.1 - Peralatan")).not.toBeInTheDocument();
    expect(screen.queryByText("1100 - Kas")).not.toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.expand_all" }),
    );
    expect(screen.getByText("1251.1 - Peralatan")).toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.collapse_all" }),
    );
    expect(screen.getByText("1000 - Aset")).toBeInTheDocument();
    expect(screen.queryByText("1100 - Kas")).not.toBeInTheDocument();
  });

  it("menampilkan banner posting lag beserta tautan monitoring", () => {
    setProps({
      notices: [
        {
          key: "posting_lag",
          message: "Ada 2 posting",
          url: "/gl-posting-statuses",
          linkLabel: "Buka monitoring",
        },
      ],
    });
    render(<TrialBalance />);

    const banner = screen.getByRole("status");
    expect(banner).toHaveTextContent("Ada 2 posting");
    expect(
      within(banner).getByRole("link", { name: "Buka monitoring" }),
    ).toHaveAttribute("href", "/gl-posting-statuses");
  });

  it("menampilkan keadaan kosong", () => {
    setProps({ rows: [] });
    render(<TrialBalance />);

    expect(screen.getByText("report.finance.page.empty")).toBeInTheDocument();
  });
});
