import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

const can = vi.fn();
vi.mock("@/Hooks/usePermission", () => ({ default: () => ({ can }) }));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import CompleteDataButton from "./CompleteDataButton";

describe("CompleteDataButton", () => {
  it("tampil bila boleh write", () => {
    can.mockReturnValue(true);
    render(<CompleteDataButton asset={{ id: "a" }} onClick={() => {}} />);
    expect(screen.getByRole("button")).toBeInTheDocument();
  });

  it("disembunyikan tanpa izin write", () => {
    can.mockReturnValue(false);
    render(<CompleteDataButton asset={{ id: "a" }} onClick={() => {}} />);
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
  });
});
