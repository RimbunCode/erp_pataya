import React from "react";
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import { TooltipProvider } from "@/Components/ui/tooltip";

// Pesan galat `default_branch_id` (SEC-8) harus muncul di isiannya. Form.rtl.test.jsx
// men-stub FormInput, jadi di sini FormInput yang asli dirender.

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: { auth: { user: { id: 1 } }, branches: [] } }),
  router: { reload: vi.fn() },
  WhenVisible: ({ children }) => children,
}));

const errors = {};
vi.mock("@/Pages/Core/formPageContext", async (importOriginal) => ({
  ...(await importOriginal()),
  useFormPageMeta: () => ({ errors }),
}));
vi.mock("@/Pages/Core/FormPage", async () => {
  const { createContext } = await import("react");
  return {
    FormPageContext: createContext(undefined),
    useFormPageMeta: () => ({ errors }),
    useFormPage: () => ({
      data: { id: 2, branches: [], default_branch_id: "b1" },
      setData: vi.fn(),
      isCreate: false,
      disabled: false,
    }),
    FormPageContent: ({ children }) => <section>{children}</section>,
    FormPageContentTitle: ({ children }) => <div>{children}</div>,
    FormPageDialog: () => null,
  };
});

vi.mock("@/Components/Select", () => ({ default: () => <select /> }));
vi.mock("@/Components/DatetimePicker", () => ({ default: () => <input /> }));
vi.mock("@/Pages/Settings/Branches/Form", () => ({ default: () => null }));
vi.mock("@/Pages/Users/Roles/Form", () => ({ default: () => null }));
vi.mock("@/Hooks/usePermission", () => ({
  default: () => ({ can: (action) => action === "manage_branches" }),
}));

window.route = (name) => name;

import Form from "./Form";

function renderForm() {
  return render(
    <TooltipProvider>
      <Form />
    </TooltipProvider>,
  );
}

describe("Form (Users/ManageUsers): galat cabang bawaan", () => {
  it("menampilkan pesan galat di isian cabang bawaan", () => {
    errors.default_branch_id = "Cabang bawaan tidak boleh dipilih.";
    renderForm();

    const field = screen
      .getByText("user.user.default_branch")
      .closest('[role="forminput"]');
    expect(field).toHaveTextContent("Cabang bawaan tidak boleh dipilih.");
  });

  it("tidak menampilkan pesan bila tidak ada galat", () => {
    delete errors.default_branch_id;
    renderForm();

    expect(
      screen.queryByText("Cabang bawaan tidak boleh dipilih."),
    ).not.toBeInTheDocument();
  });
});
