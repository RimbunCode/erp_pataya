import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { TooltipProvider } from "@/Components/ui/tooltip";

const mocks = vi.hoisted(() => ({
  context: {},
  can: vi.fn(),
  put: vi.fn(),
}));

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));
vi.mock("@inertiajs/react", () => ({ router: { put: mocks.put } }));
vi.mock("@/Hooks/usePermission", () => ({
  default: () => ({ can: mocks.can }),
}));
vi.mock("@/Pages/Core/FormPage", () => ({
  useFormPage: () => mocks.context,
  useFormPageMeta: () => undefined,
  FormPageContext: {},
}));
vi.mock("@/Components/FormInput", () => ({
  default: ({ label, name, description, children }) => (
    <div data-testid={`forminput-${name}`}>
      <span>{label}</span>
      {children}
      {description}
    </div>
  ),
}));
vi.mock("@/Components/Select", () => ({
  default: ({ value, onValueChange, options, readOnly }) => (
    <select
      aria-label="kategori"
      disabled={readOnly}
      value={value ?? ""}
      onChange={(e) => onValueChange?.(e.target.value)}
    >
      <option value="" />
      {options.map((option) => (
        <option key={option} value={option}>
          {option}
        </option>
      ))}
    </select>
  ),
}));

import CashFlowCategoryField from "./CashFlowCategoryField";

const SAVE = "finances.account.cash_flow.save";
const USE = "finances.account.cash_flow.use_suggestion";
const SUGGESTION = "finances.account.cash_flow.suggestion";

const account = (overrides = {}) => ({
  id: "acc-1",
  report_type: "balance_sheet",
  account_type: "bank",
  cash_flow_category: null,
  have_transactions: true,
  ...overrides,
});

function renderField() {
  return render(
    <TooltipProvider>
      <CashFlowCategoryField />
    </TooltipProvider>,
  );
}

// Akun yang sudah punya transaksi: `Show.jsx` menonaktifkan seluruh form.
const locked = (overrides) => {
  const data = account(overrides);
  mocks.context = {
    data,
    defaultData: data,
    disabled: true,
    setData: vi.fn(),
  };
};

const editable = (overrides) => {
  mocks.context = {
    data: account({ have_transactions: false, ...overrides }),
    defaultData: undefined,
    disabled: false,
    setData: vi.fn(),
  };
};

describe("CashFlowCategoryField", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.can.mockReturnValue(true);
    window.route = (name, params) => `${name}/${params}`;
    globalThis.route = window.route;
  });

  it("tidak tampil untuk akun laba rugi tanpa kategori", () => {
    editable({ report_type: "profit_and_loss" });
    const { container } = renderField();

    expect(container).toBeEmptyDOMElement();
  });

  it("tetap tampil untuk akun laba rugi yang terlanjur punya nilai", () => {
    editable({
      report_type: "profit_and_loss",
      cash_flow_category: "operating",
    });
    renderField();

    expect(screen.getByRole("combobox", { name: "kategori" })).toHaveValue(
      "operating",
    );
  });

  it("menyarankan kas untuk akun bank tanpa pernah mengisinya sendiri", async () => {
    editable();
    renderField();

    expect(screen.getByText(SUGGESTION)).toBeInTheDocument();
    expect(mocks.context.setData).not.toHaveBeenCalled();
    expect(screen.getByRole("combobox", { name: "kategori" })).toHaveValue("");

    await userEvent.click(screen.getByRole("button", { name: USE }));
    expect(mocks.context.setData).toHaveBeenCalledWith(
      "cash_flow_category",
      "cash",
    );
  });

  it("tidak menyarankan apa pun untuk jenis akun lain atau yang sudah berkategori", () => {
    editable({ account_type: "receivable" });
    const { unmount } = renderField();
    expect(screen.queryByText(SUGGESTION)).not.toBeInTheDocument();
    unmount();

    editable({ cash_flow_category: "none" });
    renderField();
    expect(screen.queryByText(SUGGESTION)).not.toBeInTheDocument();
  });

  it("mengisi data form saat form masih dapat diubah, tanpa tombol simpan sendiri", async () => {
    editable();
    renderField();

    await userEvent.selectOptions(
      screen.getByRole("combobox", { name: "kategori" }),
      "investing",
    );

    expect(mocks.context.setData).toHaveBeenCalledWith(
      "cash_flow_category",
      "investing",
    );
    expect(
      screen.queryByRole("button", { name: SAVE }),
    ).not.toBeInTheDocument();
  });

  it("tetap dapat diubah dan disimpan pada akun yang sudah punya transaksi", async () => {
    locked();
    renderField();
    const select = screen.getByRole("combobox", { name: "kategori" });
    const save = screen.getByRole("button", { name: SAVE });

    expect(select).toBeEnabled();
    expect(save).toBeDisabled();

    await userEvent.selectOptions(select, "cash");
    await userEvent.click(save);

    expect(mocks.put).toHaveBeenCalledTimes(1);
    expect(mocks.put.mock.calls[0].slice(0, 2)).toEqual([
      "accounts.cashFlowCategory/acc-1",
      { cash_flow_category: "cash" },
    ]);
    expect(mocks.context.setData).not.toHaveBeenCalled();
  });

  it("mengirim null saat kategori dikosongkan dan menampilkan galat dari server", async () => {
    locked({ cash_flow_category: "operating" });
    renderField();

    await userEvent.selectOptions(
      screen.getByRole("combobox", { name: "kategori" }),
      "",
    );
    await userEvent.click(screen.getByRole("button", { name: SAVE }));

    expect(mocks.put.mock.calls[0][1]).toEqual({ cash_flow_category: null });
    act(() =>
      mocks.put.mock.calls[0][2].onError({ cash_flow_category: "ditolak" }),
    );
    expect(screen.getByText("ditolak")).toBeInTheDocument();
  });

  it("hanya baca tanpa izin ubah Akun", () => {
    mocks.can.mockReturnValue(false);
    locked();
    renderField();

    expect(screen.getByRole("combobox", { name: "kategori" })).toBeDisabled();
    expect(
      screen.queryByRole("button", { name: SAVE }),
    ).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: USE })).not.toBeInTheDocument();
  });
});
