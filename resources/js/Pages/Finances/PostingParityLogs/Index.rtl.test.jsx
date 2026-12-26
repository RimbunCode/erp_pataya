import { beforeEach, describe, expect, it, vi } from "vitest";
import { render as rtlRender, screen, within } from "@testing-library/react";
import { TooltipProvider } from "@/Components/ui/tooltip";
import userEvent from "@testing-library/user-event";

const stableT = (key, vars) =>
  vars && typeof vars === "object" ? `${key}|${JSON.stringify(vars)}` : key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), pageProps: {} }));

vi.mock("@inertiajs/react", async () => {
  const React = await import("react");

  return {
    Head: ({ title }) => <title>{title}</title>,
    router: { get: mocks.get, put: mocks.put },
    usePage: () => ({ props: mocks.pageProps }),
    useForm: (initial) => {
      const [data, setDataState] = React.useState(initial);

      return {
        data,
        setData: (key, value) =>
          setDataState((current) =>
            typeof key === "string"
              ? { ...current, [key]: value }
              : { ...current, ...key },
          ),
        errors: {},
        processing: false,
      };
    },
  };
});

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div data-testid="app-layout">{children}</div>,
}));

window.route = (name, params) =>
  params !== undefined ? `${name}/${params}` : name;

import Index from "./Index";

const render = (ui, options) =>
  rtlRender(ui, { wrapper: TooltipProvider, ...options });

const documentTypes = ["sales_invoice", "stock_entry"];
const statuses = ["match", "mismatch"];

const logs = {
  total: 2,
  data: [
    {
      id: "l1",
      document_type: "sales_invoice",
      status: "mismatch",
      source_type: "SalesInvoice",
      source_id: "src-1",
      created_at: "2026-11-02T10:00:00+00:00",
      diff: { reason: "akun berbeda" },
    },
    {
      id: "l2",
      document_type: "stock_entry",
      status: "match",
      source_type: "StockEntry",
      source_id: "src-2",
      created_at: "2026-11-01T10:00:00+00:00",
      diff: null,
    },
  ],
};

const baseProps = {
  logs,
  documentTypes,
  statuses,
};

window.HTMLElement.prototype.scrollIntoView ??= () => {};

async function pick(user, label, option) {
  await user.click(screen.getByLabelText(label));
  await user.click(screen.getByRole("option", { name: option }));
}

describe("PostingParityLogs Index", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.pageProps = {};
  });

  it("daftar log dengan jenis dokumen dan status terjemahan", () => {
    render(<Index {...baseProps} />);

    const rows = screen.getAllByTestId("parity-log");
    expect(rows).toHaveLength(2);
    expect(rows[0]).toHaveTextContent(
      "finances.postingParityLog.columns.document_type.options.sales_invoice",
    );
    expect(rows[0]).toHaveTextContent(
      "finances.postingParityLog.columns.status.options.mismatch",
    );
    expect(rows[0]).toHaveTextContent("src-1");
  });

  it("filter dikirim sebagai query tanpa nilai kosong", async () => {
    const user = userEvent.setup();
    render(<Index {...baseProps} />);

    await pick(
      user,
      "finances.postingParityLog.filters.document_type",
      "finances.postingParityLog.columns.document_type.options.sales_invoice",
    );
    await pick(
      user,
      "finances.postingParityLog.filters.status",
      "finances.postingParityLog.columns.status.options.mismatch",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.postingParityLog.filters.apply",
      }),
    );

    expect(mocks.get).toHaveBeenCalledWith(
      "postingParityLogs.index",
      { document_type: "sales_invoice", status: "mismatch" },
      expect.any(Object),
    );
  });

  it("memilih Semua mengosongkan filter sehingga tidak ikut dikirim", async () => {
    const user = userEvent.setup();
    render(<Index {...baseProps} filters={{ status: "mismatch" }} />);

    await pick(
      user,
      "finances.postingParityLog.filters.status",
      "finances.postingParityLog.filters.all",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.postingParityLog.filters.apply",
      }),
    );

    expect(mocks.get).toHaveBeenCalledWith(
      "postingParityLogs.index",
      {},
      expect.any(Object),
    );
  });

  it("tanggal yang diketik dikirim sebagai yyyy-MM-dd", async () => {
    const user = userEvent.setup();
    render(<Index {...baseProps} />);

    await user.type(
      screen.getByLabelText("finances.postingParityLog.filters.date_from"),
      "2026-11-02{Enter}",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.postingParityLog.filters.apply",
      }),
    );

    expect(mocks.get).toHaveBeenCalledWith(
      "postingParityLogs.index",
      { date_from: "2026-11-02" },
      expect.any(Object),
    );
  });

  it("atur ulang filter memuat daftar tanpa query", async () => {
    const user = userEvent.setup();
    render(<Index {...baseProps} filters={{ status: "mismatch" }} />);

    await user.click(
      screen.getByRole("button", {
        name: "finances.postingParityLog.filters.reset",
      }),
    );

    expect(mocks.get).toHaveBeenCalledWith(
      "postingParityLogs.index",
      {},
      expect.any(Object),
    );
  });

  it("selisih hanya ditampilkan untuk log yang memilikinya", async () => {
    const user = userEvent.setup();
    render(<Index {...baseProps} />);

    const rows = screen.getAllByTestId("parity-log");
    expect(
      within(rows[1]).queryByRole("button", {
        name: "finances.postingParityLog.list.show_diff",
      }),
    ).toBeNull();

    await user.click(
      within(rows[0]).getByRole("button", {
        name: "finances.postingParityLog.list.show_diff",
      }),
    );
    expect(rows[0]).toHaveTextContent("akun berbeda");
  });

  it("tidak merender bagian atau kontrol mode meski prop lama dikirim", () => {
    render(
      <Index {...baseProps} modes={{ sales_invoice: "off" }} canSwitchMode />,
    );

    expect(screen.queryByTestId("mode-section")).toBeNull();
    expect(screen.queryAllByTestId("mode-row")).toHaveLength(0);
    expect(
      screen.queryByText("finances.postingParityLog.mode.title"),
    ).toBeNull();
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(mocks.put).not.toHaveBeenCalled();
  });

  it("menampilkan keadaan kosong bila tidak ada log", () => {
    render(<Index {...baseProps} logs={{ data: [], total: 0 }} />);

    expect(screen.getByTestId("empty-state")).toBeInTheDocument();
  });

  it("menampilkan galat validasi server (filter) dalam alert", () => {
    mocks.pageProps = {
      errors: {
        date_to: "Tanggal akhir sebelum tanggal awal",
        document_type: "Jenis dokumen tidak valid",
      },
    };
    render(<Index {...baseProps} />);

    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("Tanggal akhir sebelum tanggal awal");
    expect(alert).toHaveTextContent("Jenis dokumen tidak valid");
  });

  it("tanpa galat tidak ada alert", () => {
    render(<Index {...baseProps} />);

    expect(screen.queryByRole("alert")).toBeNull();
  });
});
