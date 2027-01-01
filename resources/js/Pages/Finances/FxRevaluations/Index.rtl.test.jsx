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
let httpHandler = null;
vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <title>{title}</title>,
  router: {
    get: (...args) => routerGetMock(...args),
    on: (event, handler) => {
      if (event === "httpException") {
        httpHandler = handler;
      }

      return () => {
        httpHandler = null;
      };
    },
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

vi.mock("@/Components/Link", () => ({
  default: ({ children, href, ...rest }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

window.route = (name, params) =>
  params !== undefined ? `${name}/${params}` : name;

import Index from "./Index";

const years = [
  {
    id: "y26",
    name: "2026",
    periods: [
      {
        id: "p1",
        name: "2026-01",
        start_date: "2026-01-01",
        end_date: "2026-01-31",
        status: "open",
      },
      {
        id: "p2",
        name: "2026-02",
        start_date: "2026-02-01",
        end_date: "2026-02-28",
        status: "open",
      },
    ],
  },
];

const position = (overrides = {}) => ({
  key: "doc:1",
  kind: "receivable",
  account: "1200 - Piutang Usaha",
  party: "<b>PT Contoh</b>",
  document: "SI-001",
  currency: "USD",
  foreign_amount: "1000.0000",
  carrying_base: "15500000.0000",
  target_base: "15700000.0000",
  adjustment: "200000.0000",
  rate: "15700.00000000",
  rate_date: "2026-01-31",
  ...overrides,
});

const previewOf = (overrides = {}) => ({
  period: { id: "p1", name: "2026-01", status: "open" },
  as_of: "2026-01-31",
  rate_type: "closing",
  base_currency: "IDR",
  reverse_on: "2026-02-01",
  next_period: "2026-02",
  blockers: [],
  unmapped_roles: [],
  missing_currencies: [],
  rate_max_age_days: 7,
  rate_dates: { USD: "2026-01-31" },
  stale_rates: {},
  skipped_advances: 0,
  total_gain: "200000.0000",
  total_loss: "0.0000",
  count: 1,
  complete: false,
  can_post: true,
  fingerprint: "a".repeat(64),
  summary: [
    {
      kind: "receivable",
      currency: "USD",
      count: 1,
      adjustment: "200000.0000",
    },
  ],
  detail_visible: true,
  positions: [position()],
  non_revaluable: [],
  ...overrides,
});

const historyRow = (overrides = {}) => ({
  id: "r1",
  period: "2026-01",
  as_of_date: "2026-01-31",
  status: "posted",
  reverse_on: "2026-02-01",
  total_gain: "200000.0000",
  total_loss: "0.0000",
  journal: "JV-0001",
  reversal: null,
  created_by: "Rina",
  ...overrides,
});

const renderPage = (props = {}) =>
  render(
    <Index
      fiscalYears={years}
      selectedId="p1"
      preview={previewOf()}
      history={[]}
      canPreview
      canPost
      {...props}
    />,
  );

beforeEach(() => {
  routerGetMock.mockReset();
  formSubmitMock.mockReset();
  pageErrors = {};
  formErrors = {};
  httpHandler = null;
});

describe("Finances/FxRevaluations/Index", () => {
  it("shows the preview totals and detail rows as plain text", () => {
    renderPage();

    expect(screen.getByTestId("total-gain")).toHaveTextContent("200,000.00");
    expect(screen.getByTestId("total-count")).toHaveTextContent("1");
    const row = screen.getByTestId("position-row");
    expect(within(row).getByText("<b>PT Contoh</b>")).toBeInTheDocument();
    expect(row.querySelector("b")).toBeNull();
    expect(within(row).getByText("SI-001")).toBeInTheDocument();
    expect(screen.getByTestId("summary-row")).toBeInTheDocument();
  });

  it("selects a period through the query string", async () => {
    renderPage();

    await userEvent.click(
      screen.getByRole("button", {
        name: 'finances.fxRevaluation.periods.select|{"period":"2026-02"}',
      }),
    );

    expect(routerGetMock).toHaveBeenCalledWith(
      "fxRevaluations.index",
      { period: "p2" },
      expect.any(Object),
    );
  });

  it("hides per-document detail when the user is branch limited but keeps the summary", () => {
    renderPage({
      preview: previewOf({ detail_visible: false, positions: null }),
    });

    expect(screen.getByTestId("detail-hidden")).toBeInTheDocument();
    expect(screen.queryByTestId("position-row")).toBeNull();
    expect(screen.getByTestId("summary-row")).toBeInTheDocument();
  });

  it("shows a neutral placeholder when the document code or party is withheld", () => {
    renderPage({
      preview: previewOf({
        positions: [position({ document: null, party: null })],
      }),
    });

    const cells = within(screen.getByTestId("position-row")).getAllByRole(
      "cell",
    );
    expect(cells[2]).toHaveTextContent("-");
    expect(cells[3]).toHaveTextContent("-");
    expect(screen.getByTestId("position-row")).not.toHaveTextContent("SI-001");
  });

  it("shows the rate date and no warning when the rate is dated the period end", () => {
    renderPage({ preview: previewOf() });

    expect(screen.getByTestId("position-rate-date")).toHaveTextContent(
      "Jan 31, 2026",
    );
    expect(screen.queryByTestId("stale-rates")).not.toBeInTheDocument();
  });

  it("warns which earlier-dated closing rate is used for the period end", () => {
    renderPage({
      preview: previewOf({
        rate_dates: { USD: "2026-01-30" },
        stale_rates: { USD: "2026-01-30" },
        positions: [position({ rate_date: "2026-01-30" })],
      }),
    });

    const warning = screen.getByTestId("stale-rates");
    expect(warning).toHaveTextContent(
      "finances.fxRevaluation.preview.stale_rates",
    );
    expect(warning).toHaveTextContent("USD (Jan 30, 2026)");
    expect(warning).toHaveTextContent("Jan 31, 2026");
    expect(screen.getByTestId("position-rate-date")).toHaveTextContent(
      "Jan 30, 2026",
    );
  });

  it("explains blockers and missing rates and disables posting", () => {
    renderPage({
      preview: previewOf({
        blockers: ["next_period_missing", "role_unmapped"],
        unmapped_roles: ["unrealized_fx_gain"],
        missing_currencies: ["USD"],
      }),
    });

    expect(screen.getByTestId("blockers")).toHaveTextContent(
      "finances.fxRevaluation.preview.blockers.next_period_missing",
    );
    expect(screen.getByTestId("blockers")).toHaveTextContent(
      "unrealized_fx_gain",
    );
    expect(screen.getByTestId("missing-rates")).toHaveTextContent("USD");
    expect(
      screen.getByRole("link", {
        name: "finances.fxRevaluation.preview.missing_link",
      }),
    ).toHaveAttribute("href", "exchangeRates.index");
    expect(
      screen.getByRole("button", {
        name: "finances.fxRevaluation.actions.post",
      }),
    ).toBeDisabled();
  });

  it("posts the previewed fingerprint after confirmation", async () => {
    renderPage();

    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.fxRevaluation.actions.post",
      }),
    );
    await userEvent.click(
      screen.getByRole("button", {
        name: "finances.fxRevaluation.dialogs.post.confirm",
      }),
    );

    expect(formSubmitMock).toHaveBeenCalledWith(
      "post",
      "fxRevaluations.post/p1",
      { fingerprint: "a".repeat(64) },
      expect.any(Object),
    );
  });

  it("does not offer posting without the post permission", () => {
    renderPage({ canPost: false });

    expect(screen.queryByTestId("actions")).toBeNull();
  });

  it("shows the empty state of the preview when the user may not preview", () => {
    renderPage({ canPreview: false, preview: null });

    expect(screen.getByTestId("no-permission")).toBeInTheDocument();
  });

  it("lists the history and requires a reason for a manual reversal", async () => {
    renderPage({
      history: [
        historyRow(),
        historyRow({ id: "r2", status: "reversed", reversal: "JV-0002" }),
      ],
    });

    const rows = screen.getAllByTestId("history-row");
    expect(rows).toHaveLength(2);
    expect(
      within(rows[1]).queryByRole("button", {
        name: "finances.fxRevaluation.actions.reverse",
      }),
    ).toBeNull();

    await userEvent.click(
      within(rows[0]).getByRole("button", {
        name: "finances.fxRevaluation.actions.reverse",
      }),
    );
    const confirm = screen.getByRole("button", {
      name: "finances.fxRevaluation.dialogs.reverse.confirm",
    });
    expect(confirm).toBeDisabled();

    await userEvent.type(
      screen.getByLabelText("finances.fxRevaluation.dialogs.reverse.reason"),
      "koreksi kurs",
    );
    await userEvent.click(confirm);

    expect(formSubmitMock).toHaveBeenCalledWith(
      "post",
      "fxRevaluations.reverse/r1",
      { reason: "koreksi kurs" },
      expect.any(Object),
    );
  });

  it("shows a forbidden response inline", () => {
    renderPage();
    const event = {
      detail: { response: { status: 403 } },
      preventDefault: vi.fn(),
    };

    act(() => httpHandler(event));

    expect(event.preventDefault).toHaveBeenCalled();
    expect(screen.getByTestId("http-error")).toHaveTextContent(
      "finances.fxRevaluation.http.forbidden",
    );
  });
});
