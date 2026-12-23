import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import FormChangePassword from "./FormChangePassword";

vi.mock("@/Pages/Core/FormPage", () => ({
  FormPageContent: ({ children }) => <div>{children}</div>,
  useFormPage: () => ({ data: { password: "" }, setData: vi.fn() }),
}));
vi.mock("@/Components/FormInput", () => ({
  default: ({ name, children }) => <div data-testid={name}>{children}</div>,
}));
vi.mock("@/Components/PasswordInput", () => ({ default: () => <input /> }));
vi.mock("@/Components/PasswordChecker", () => ({ default: () => null }));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

describe("FormChangePassword", () => {
  it("meminta kata sandi lama bila akun sudah punya", () => {
    render(<FormChangePassword />);
    expect(screen.getByTestId("current_password")).toBeTruthy();
    expect(screen.getByTestId("password")).toBeTruthy();
  });

  it("tidak meminta kata sandi lama bila akun belum punya", () => {
    render(<FormChangePassword hasPassword={false} />);
    expect(screen.queryByTestId("current_password")).toBeNull();
    expect(screen.getByTestId("password")).toBeTruthy();
  });
});
