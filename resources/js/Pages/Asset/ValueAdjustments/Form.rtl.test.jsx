import { describe, expect, it, vi, beforeEach } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { TooltipProvider } from "@/Components/ui/tooltip";

vi.mock("@/Components/DatetimePicker", () => ({
  default: ({ value, onValueChange }) => (
    <input
      data-testid="datetime-picker"
      type="text"
      value={value ?? ""}
      onChange={(e) => onValueChange?.(e.target.value)}
    />
  ),
}));

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const usePageMock = vi.fn();
const routerReload = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  router: { reload: (...args) => routerReload(...args) },
}));

let formPageSeed = {};
vi.mock("@/Pages/Core/FormPage", async () => {
  const React = await import("react");
  return {
    useFormPage: () => {
      const [data, setDataState] = React.useState(formPageSeed);
      const setData = (keyOrFn, val) => {
        if (typeof keyOrFn === "function") {
          setDataState((prev) => keyOrFn(prev));
        } else if (typeof keyOrFn === "string") {
          setDataState((prev) => ({ ...prev, [keyOrFn]: val }));
        } else {
          setDataState((prev) => ({ ...prev, ...keyOrFn }));
        }
      };
      return { data, setData };
    },
    FormPageContent: ({ children }) => <div>{children}</div>,
  };
});

vi.mock("@/Components/FormInput", () => ({
  default: ({ name, label, children }) => (
    <div data-testid={`forminput-${name}`}>
      <label>{label}</label>
      {children}
    </div>
  ),
}));

vi.mock("@/Pages/Asset/Assets/AssetLinkModel", () => ({
  default: ({ value }) => (
    <div data-testid="asset-link-model">asset:{value?.name ?? "none"}</div>
  ),
}));

vi.mock("@/Pages/Finances/Accounts/AccountLinkModel", () => ({
  default: ({ value }) => (
    <div data-testid="account-link-model">account:{value?.name ?? "none"}</div>
  ),
}));

const renderForm = (ui) => render(<TooltipProvider>{ui}</TooltipProvider>);

import Form from "./Form";

describe("Asset ValueAdjustments Form", () => {
  beforeEach(() => {
    formPageSeed = {};
    usePageMock.mockReturnValue({ props: { preferences: {} } });
  });

  it("memilih asset menampilkan value terkini", () => {
    formPageSeed = {
      asset: { name: "Laptop A" },
    };
    renderForm(<Form />);

    expect(screen.getByTestId("asset-link-model")).toHaveTextContent(
      "asset:Laptop A",
    );
  });

  describe("akun dikelola engine (Q-P2-23, Task 12.3)", () => {
    it("selalu menyembunyikan field akun selisih", () => {
      formPageSeed = { difference_account: { name: "Loss on Revaluation" } };
      renderForm(<Form />);

      expect(
        screen.queryByTestId("forminput-difference_account"),
      ).not.toBeInTheDocument();
      expect(
        screen.queryByTestId("account-link-model"),
      ).not.toBeInTheDocument();
      expect(
        screen.getByTestId("forminput-new_asset_value"),
      ).toBeInTheDocument();
    });

    it("tidak membaca prop accountsManagedByEngine yang sudah dihapus", () => {
      usePageMock.mockReturnValue({
        props: { preferences: {}, accountsManagedByEngine: false },
      });
      renderForm(<Form />);

      expect(
        screen.queryByTestId("forminput-difference_account"),
      ).not.toBeInTheDocument();
    });
  });

  it("T-ASSET-10: aset baru dipilih memuat dan menampilkan nilai buku", () => {
    formPageSeed = { asset: { id: "a1", name: "Laptop" } };
    usePageMock.mockReturnValue({
      props: { preferences: {}, assetBookValue: { id: "a1", value: 4000 } },
    });
    renderForm(<Form />);

    expect(routerReload).toHaveBeenCalledWith({
      only: ["assetBookValue"],
      data: { book_value_asset: "a1" },
      preserveUrl: true,
    });
    expect(
      screen
        .getByTestId("forminput-current_asset_value")
        .querySelector("input"),
    ).toHaveValue("4,000.00");
  });

  it("T-ASSET-10: dokumen tersimpan memakai snapshot tanpa memuat ulang", () => {
    routerReload.mockClear();
    formPageSeed = {
      asset: { id: "a1" },
      asset_id: "a1",
      current_asset_value: 5000,
    };
    renderForm(<Form />);

    expect(routerReload).not.toHaveBeenCalled();
    expect(
      screen
        .getByTestId("forminput-current_asset_value")
        .querySelector("input"),
    ).toHaveValue("5,000.00");
  });

  it("current_asset_value selalu disabled (read-only)", () => {
    formPageSeed = { current_asset_value: 5000000 };
    renderForm(<Form />);

    const input = screen
      .getByTestId("forminput-current_asset_value")
      .querySelector("input");
    expect(input).toBeDisabled();
    expect(input).toHaveValue("5,000,000.00");
  });

  it("mengetik new_asset_value memanggil setData", async () => {
    const user = userEvent.setup({ delay: null });
    renderForm(<Form />);

    const input = screen
      .getByTestId("forminput-new_asset_value")
      .querySelector("input");
    await user.type(input, "1000");

    expect(input.value).not.toBe("");
  });

  it("mengetik date memanggil setData", async () => {
    const user = userEvent.setup({ delay: null });
    renderForm(<Form />);

    const wrapper = screen.getByTestId("forminput-date");
    const picker = within(wrapper).getByTestId("datetime-picker");
    await user.type(picker, "2026-01-15");

    expect(picker).toHaveValue("2026-01-15");
  });

  it("tetap kosong saat New Asset Value dikosongkan, lalu menerima ketikan baru apa adanya", async () => {
    const user = userEvent.setup();
    formPageSeed = { new_asset_value: 3800000 };
    renderForm(<Form />);
    const input = within(
      screen.getByTestId("forminput-new_asset_value"),
    ).getByRole("textbox");

    await user.clear(input);
    expect(input).toHaveValue("");
    await user.type(input, "3700000");
    await user.tab();
    expect(input).toHaveValue("3,700,000.00");
  });
});
