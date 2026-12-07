import { useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

const stableT = (key, vars) =>
  vars && typeof vars === "object" ? `${key}|${JSON.stringify(vars)}` : key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const routerGetMock = vi.fn();
const formSubmitMock = vi.fn();
let pageErrors = {};
let formErrors = {};
vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <title>{title}</title>,
  router: {
    get: (...args) => routerGetMock(...args),
  },
  usePage: () => ({ props: { errors: pageErrors, preferences: {} } }),
  useForm: (initial) => {
    const [data, setData] = useState(initial);

    return {
      data,
      setData: (key, value) =>
        setData((current) => ({ ...current, [key]: value })),
      reset: vi.fn(),
      post: (url, options) => formSubmitMock("post", url, data, options),
      errors: formErrors,
      processing: false,
    };
  },
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div data-testid="app-layout">{children}</div>,
}));

window.route = (name, params) =>
  params !== undefined ? `${name}/${params}` : name;

import Index from "./Index";

const years = [
  {
    id: "y25",
    name: "2025",
    start_date: "2025-01-01",
    end_date: "2025-12-31",
    status: "closed",
  },
  {
    id: "y26",
    name: "2026",
    start_date: "2026-01-01",
    end_date: "2026-12-31",
    status: "open",
  },
];

const row = (overrides = {}) => ({
  account: "4000 - <b>Pendapatan</b>",
  debit: "0.00",
  credit: "1500.00",
  balance: "-1500.00",
  closing_debit: "1500.00",
  closing_credit: "0.00",
  ...overrides,
});

const previewOf = (overrides = {}) => ({
  year: { id: "y26", name: "2026", status: "open" },
  closing_date: "2026-12-31",
  already_closed: false,
  needs_journal: true,
  account_count: 2,
  retained_account: "3100 - Laba Ditahan",
  blockers: [],
  can_close: true,
  periods: [
    { id: "p1", name: "2026-01", status: "soft_closed" },
    { id: "p2", name: "2026-02", status: "soft_closed" },
  ],
  detail_visible: true,
  net_profit: "1100.00",
  rows: [
    row(),
    row({
      account: "5000 - Beban",
      debit: "400.00",
      credit: "0.00",
      balance: "400.00",
      closing_debit: "0.00",
      closing_credit: "400.00",
    }),
  ],
  fingerprint: "a".repeat(64),
  ...overrides,
});

const historyRow = (overrides = {}) => ({
  id: "y25",
  name: "2025",
  closed_at: "2026-01-05T03:00:00+00:00",
  closed_by: "Rina",
  journal: "JV-0009",
  ...overrides,
});

const renderPage = (props = {}) =>
  render(
    <Index
      fiscalYears={years}
      selectedId="y26"
      preview={previewOf()}
      history={[]}
      canPreview
      canClose
      canReopen
      {...props}
    />,
  );

beforeEach(() => {
  routerGetMock.mockReset();
  formSubmitMock.mockReset();
  pageErrors = {};
  formErrors = {};
});

describe("Finances/YearEndClosing/Index", () => {
  it("shows the preview figures and account rows as plain text", () => {
    renderPage();

    expect(screen.getByTestId("net-result")).toHaveTextContent("1,100.00");
    expect(screen.getByTestId("account-count")).toHaveTextContent("2");
    expect(screen.getByTestId("retained-account")).toHaveTextContent(
      "3100 - Laba Ditahan",
    );
    const rows = screen.getAllByTestId("account-row");
    expect(rows).toHaveLength(2);
    expect(
      within(rows[0]).getByText("4000 - <b>Pendapatan</b>"),
    ).toBeInTheDocument();
    expect(rows[0].querySelector("b")).toBeNull();
    expect(screen.getAllByTestId("period-item")).toHaveLength(2);
    expect(screen.getByTestId("ready")).toBeInTheDocument();
  });

  it("labels a loss and a zero result differently", () => {
    const { unmount } = renderPage({
      preview: previewOf({ net_profit: "-700.00" }),
    });
    expect(screen.getByTestId("net-result")).toHaveTextContent("700.00");
    expect(
      screen.getByText("finances.yearEndClosing.preview.net_loss"),
    ).toBeInTheDocument();
    unmount();

    renderPage({ preview: previewOf({ net_profit: "0.00" }) });
    expect(
      screen.getByText("finances.yearEndClosing.preview.net_zero"),
    ).toBeInTheDocument();
  });

  it("selects a fiscal year through the query string", async () => {
    renderPage();

    await userEvent.click(
      screen.getByRole("button", {
        name: 'finances.yearEndClosing.years.select|{"year":"2025"}',
      }),
    );

    expect(routerGetMock).toHaveBeenCalledWith(
      "yearEndClosings.index",
      { year: "y25" },
      expect.any(Object),
    );
  });

  it("hides figures for branch limited users but keeps the blockers", () => {
    renderPage({
      canClose: false,
      canReopen: false,
      preview: previewOf({
        detail_visible: false,
        net_profit: null,
        rows: null,
        fingerprint: null,
        account_count: null,
        retained_account: null,
        blockers: [{ code: "period_open", message: "Periode masih terbuka" }],
      }),
    });

    expect(screen.getByTestId("detail-hidden")).toBeInTheDocument();
    // Jumlah dan nomor akun mencakup semua cabang: tidak tampil (juga bukan "belum dipetakan").
    expect(screen.queryByTestId("account-count")).toBeNull();
    expect(screen.queryByTestId("retained-account")).toBeNull();
    expect(screen.queryByTestId("account-row")).toBeNull();
    expect(screen.queryByTestId("net-result")).toBeNull();
    expect(screen.queryByTestId("actions")).toBeNull();
    expect(screen.getByTestId("blockers")).toHaveTextContent(
      "Periode masih terbuka",
    );
  });

  it("explains blockers and disables closing", () => {
    renderPage({
      preview: previewOf({
        can_close: false,
        blockers: [
          { code: "role_unmapped", message: "<i>Belum dipetakan</i>" },
        ],
      }),
    });

    expect(screen.getByTestId("blockers")).toHaveTextContent(
      "<i>Belum dipetakan</i>",
    );
    expect(screen.getByTestId("blockers").querySelector("i")).toBeNull();
    expect(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    ).toBeDisabled();
    expect(screen.queryByTestId("ready")).toBeNull();
  });

  it("closes the year with the previewed fingerprint after confirmation", async () => {
    renderPage();

    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    );
    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.dialogs.close.confirm",
      }),
    );

    expect(formSubmitMock).toHaveBeenCalledWith(
      "post",
      "yearEndClosings.close/y26",
      { fingerprint: "a".repeat(64) },
      expect.any(Object),
    );
  });

  it("does not offer closing without the close permission or a fingerprint", () => {
    const { unmount } = renderPage({ canClose: false });
    expect(
      screen.queryByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    ).toBeNull();
    unmount();

    renderPage({ preview: previewOf({ fingerprint: null }) });
    expect(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    ).toBeDisabled();
  });

  it("offers reopening only for a closed year and requires a reason", async () => {
    renderPage({
      preview: previewOf({
        year: { id: "y25", name: "2025", status: "closed" },
        already_closed: true,
        fingerprint: null,
      }),
      history: [historyRow()],
    });

    expect(screen.getByTestId("already-closed")).toBeInTheDocument();
    expect(
      screen.queryByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    ).toBeNull();

    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.actions.reopen",
      }),
    );
    const confirm = screen.getByRole("button", {
      name: "finances.yearEndClosing.dialogs.reopen.confirm",
    });
    expect(confirm).toBeDisabled();

    await userEvent.type(
      screen.getByLabelText("finances.yearEndClosing.dialogs.reopen.reason"),
      "koreksi biaya",
    );
    await userEvent.click(confirm);

    expect(formSubmitMock).toHaveBeenCalledWith(
      "post",
      "yearEndClosings.reopen/y25",
      { reason: "koreksi biaya" },
      expect.any(Object),
    );
  });

  it("does not offer reopening without the reopen permission", () => {
    renderPage({
      canReopen: false,
      preview: previewOf({
        year: { id: "y25", name: "2025", status: "closed" },
        already_closed: true,
      }),
    });

    expect(
      screen.queryByRole("button", {
        name: "finances.yearEndClosing.actions.reopen",
      }),
    ).toBeNull();
  });

  it("lists the closed years and shows an empty state otherwise", () => {
    const { unmount } = renderPage({ history: [historyRow()] });
    const rows = screen.getAllByTestId("history-row");
    expect(rows).toHaveLength(1);
    expect(within(rows[0]).getByText("JV-0009")).toBeInTheDocument();
    unmount();

    renderPage();
    expect(screen.getByTestId("history-empty")).toBeInTheDocument();
  });

  it("shows the empty state of the preview when the user may not preview", () => {
    renderPage({ canPreview: false, preview: null });

    expect(screen.getByTestId("no-permission")).toBeInTheDocument();
  });

  it("shows a server error of the last action on the page", () => {
    pageErrors = { closing: "Angkanya berubah" };
    renderPage();

    expect(screen.getByTestId("action-error")).toHaveTextContent(
      "Angkanya berubah",
    );
  });

  it("shows 403 and 429 inline in the dialog through a per-visit handler", async () => {
    renderPage();

    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.actions.close",
      }),
    );
    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.yearEndClosing.dialogs.close.confirm",
      }),
    );
    const options = formSubmitMock.mock.calls[0][3];

    // Hanya 403 dan 429 dicegat (return false: tanpa modal dan tanpa toast ganda); status lain dibiarkan.
    expect(options.onHttpException({ status: 500 })).toBeUndefined();
    let result;
    act(() => {
      result = options.onHttpException({ status: 403 });
    });
    expect(result).toBe(false);
    expect(screen.getByTestId("http-error")).toHaveTextContent(
      "finances.yearEndClosing.http.forbidden",
    );

    act(() => {
      options.onHttpException({ status: 429 });
    });
    expect(screen.getByTestId("http-error")).toHaveTextContent(
      "finances.yearEndClosing.http.too_many",
    );
  });
});
