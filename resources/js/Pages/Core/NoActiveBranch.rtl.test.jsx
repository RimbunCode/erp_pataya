import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <div data-testid="head-title">{title}</div>,
  Link: ({ href, method, children, as: _as, ...rest }) => (
    <a href={href} data-method={method} {...rest}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { auth: { user: { id: "u-1" } } } }),
}));

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import NoActiveBranch from "./NoActiveBranch";

describe("NoActiveBranch", () => {
  beforeEach(() => {
    globalThis.route = (name, id) => `/${name}/${id ?? ""}`;
  });

  it("menampilkan pesan tidak ada cabang aktif", () => {
    render(<NoActiveBranch />);

    expect(
      screen.getByText("core.form.noActiveBranchMessage"),
    ).toBeInTheDocument();
  });

  it("menyediakan keluar lewat POST dan tautan profil sendiri", () => {
    render(<NoActiveBranch />);

    const logout = screen.getByRole("link", {
      name: "core.form.noActiveBranchLogout",
    });
    expect(logout).toHaveAttribute("href", "/logout/");
    expect(logout).toHaveAttribute("data-method", "post");
    expect(
      screen.getByRole("link", { name: "core.form.noActiveBranchProfile" }),
    ).toHaveAttribute("href", "/users.show/u-1");
  });
});
