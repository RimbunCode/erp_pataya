import React, { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import Form from "./Form";

// V-08: akun per cabang lewat FormTable asli.
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/Hooks/useBranchFieldAccess", () => ({
  default: () => ({ filters: {} }),
}));
let latest;
vi.mock("@/Pages/Core/FormPage", () => ({
  useFormPage: () => {
    const [data, setDataState] = useState({});
    latest = data;
    return {
      data,
      setData: (key, value) =>
        setDataState((prev) => ({ ...prev, [key]: value })),
    };
  },
  useFormPageMeta: () => null,
  FormPageContent: ({ children }) => <div>{children}</div>,
  FormChildren: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Components/FormInput", () => ({
  default: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Hooks/useCanUpdate", () => ({ default: () => true }));
vi.mock("@/Hooks/use-mobile", () => ({ useIsMobile: () => false }));
vi.mock("@/Components/ui/tooltip", () => ({
  Tooltip: ({ children }) => <>{children}</>,
  TooltipTrigger: ({ children }) => <>{children}</>,
  TooltipContent: () => null,
}));
vi.mock("@/Components/ui/checkbox", () => ({ FormCheckbox: () => null }));
vi.mock("@/Pages/Settings/Branches/BranchLinkModel", () => ({
  default: ({ onValueChange }) => (
    <button type="button" onClick={() => onValueChange({ id: "b1" })}>
      pilih-cabang
    </button>
  ),
}));
vi.mock("@/Pages/Finances/Accounts/AccountLinkModel", () => ({
  default: ({ name, onValueChange, filters }) => (
    <button
      type="button"
      data-filters={JSON.stringify(filters)}
      onClick={() => onValueChange({ id: name })}
    >
      akun-{name}
    </button>
  ),
}));

const wait = () => act(() => new Promise((r) => setTimeout(r, 100)));

describe("Asset Categories Form: akun per cabang", () => {
  it("mengisi cabang dan akun non-grup ke data.accounts", async () => {
    render(<Form />);

    fireEvent.click(screen.getAllByText("pilih-cabang")[0]);
    await wait();
    const account = screen.getAllByText("akun-fixed_asset_account")[0];
    expect(account.dataset.filters).toBe('{"is_group":false}');
    fireEvent.click(account);
    await wait();

    expect(latest.accounts).toHaveLength(1);
    expect(latest.accounts[0]).toMatchObject({
      branch: { id: "b1" },
      fixed_asset_account: { id: "fixed_asset_account" },
    });
  });
});
