import { describe, expect, it, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { TooltipProvider } from "@/Components/ui/tooltip";

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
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

// Tabel akun per cabang punya tes sendiri (Form.accounts.rtl.test.jsx).
vi.mock("@/Components/FormTable", () => ({ default: () => null }));
vi.mock("@/Hooks/useBranchFieldAccess", () => ({
  default: () => ({ filters: {} }),
}));
vi.mock("@/Pages/Settings/Branches/BranchLinkModel", () => ({
  default: () => null,
}));
vi.mock("@/Pages/Finances/Accounts/AccountLinkModel", () => ({
  default: () => null,
}));

const renderForm = (ui) => render(<TooltipProvider>{ui}</TooltipProvider>);

import Form from "./Form";

describe("Asset Categories Form", () => {
  beforeEach(() => {
    formPageSeed = {};
  });

  it("mengetik category_name memanggil setData", async () => {
    const user = userEvent.setup({ delay: null });
    renderForm(<Form />);

    const input = screen
      .getByTestId("forminput-category_name")
      .querySelector("input");
    await user.type(input, "Kendaraan");

    expect(input).toHaveValue("Kendaraan");
  });

  it("checkbox non_depreciable_category toggle mengubah state", async () => {
    const user = userEvent.setup({ delay: null });
    formPageSeed = {
      non_depreciable_category: false,
    };
    renderForm(<Form />);

    const checkboxes = screen.getAllByRole("forminput");
    expect(checkboxes).toHaveLength(1);
    expect(checkboxes[0]).toHaveAttribute("data-state", "unchecked");

    await user.click(checkboxes[0]);

    expect(screen.getAllByRole("forminput")[0]).toHaveAttribute(
      "data-state",
      "checked",
    );
  });
});
